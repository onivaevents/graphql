<?php

declare(strict_types=1);

namespace Oniva\GraphQL\Service;

use Exception;
use GraphQL\Executor\Values;
use GraphQL\Language\AST\DirectiveDefinitionNode;
use GraphQL\Language\AST\DirectiveNode;
use GraphQL\Language\AST\DocumentNode;
use GraphQL\Language\AST\EnumTypeDefinitionNode;
use GraphQL\Language\AST\FieldDefinitionNode;
use GraphQL\Language\AST\InputObjectTypeDefinitionNode;
use GraphQL\Language\AST\InterfaceTypeDefinitionNode;
use GraphQL\Language\AST\Node;
use GraphQL\Language\AST\ObjectTypeDefinitionNode;
use GraphQL\Language\AST\ScalarTypeDefinitionNode;
use GraphQL\Language\Parser;
use GraphQL\Language\VisitorRemoveNode;
use GraphQL\Type\Definition\Argument;
use GraphQL\Type\Definition\Directive;
use GraphQL\Type\Definition\EnumType;
use GraphQL\Type\Definition\EnumValueDefinition;
use GraphQL\Type\Definition\FieldDefinition;
use GraphQL\Type\Definition\InputObjectField;
use GraphQL\Type\Definition\InputObjectType;
use GraphQL\Type\Definition\InterfaceType;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Schema;
use GraphQL\Utils\AST;
use GraphQL\Utils\BuildSchema;
use GraphQLTools\Generate\ConcatenateTypeDefs;
use GraphQLTools\GraphQLTools;
use GraphQLTools\SchemaDirectiveVisitor;
use GraphQLTools\SchemaVisitor;
use GraphQLTools\Transforms\Transform;
use InvalidArgumentException;
use Neos\Cache\Frontend\FrontendInterface;
use Neos\Flow\Annotations as Flow;
use Neos\Flow\ObjectManagement\ObjectManagerInterface;
use Neos\Utility\Files;
use Neos\Utility\PositionalArraySorter;
use Oniva\GraphQL\Directive\CostDirective;
use Oniva\GraphQL\Resolvers;
use Oniva\GraphQL\SchemaEnvelopeInterface;
use Oniva\GraphQL\Transform\FlowErrorTransform;
use TypeError;

/**
 * @Flow\Scope("singleton")
 */
class SchemaService
{
    /**
     * @Flow\InjectConfiguration("endpoints")
     *
     * @var mixed[]
     */
    protected $endpoints;

    /**
     * @Flow\Inject
     *
     * @var ObjectManagerInterface
     */
    protected $objectManager;

    /**
     * @Flow\Inject
     *
     * @var FrontendInterface
     */
    protected $schemaCache;

    /**
     * @var Schema[]
     */
    protected $firstLevelCache = [];

    /**
     * Result-only transforms (e.g. FlowErrorTransform) applied directly to
     * ExecutionResult in GraphQLController instead of cloning the schema via
     * GraphQLTools::transformSchema() + DelegateToSchema.
     *
     * @var array<string, Transform[]>
     */
    protected array $resultTransforms = [];

    public function getSchemaForEndpoint(string $endpoint): Schema
    {
        if (isset($this->firstLevelCache[$endpoint])) {
            return $this->firstLevelCache[$endpoint];
        }

        $endpointConfiguration = $this->endpoints[$endpoint] ?? null;

        if (! $endpointConfiguration) {
            throw new InvalidArgumentException(sprintf('No schema found for endpoint "%s"', $endpoint));
        }

        if (isset($endpointConfiguration['schemas'])) {
            $schema = $this->getMergedSchemaFromConfigurations($endpointConfiguration, $endpoint);
        } else {
            $schema = $this->getMergedSchemaFromConfigurations([ 'schemas' => [$endpointConfiguration] ], $endpoint);
        }

        $this->firstLevelCache[$endpoint] = $schema;
        return $schema;
    }

    /**
     * @return Transform[]
     */
    public function getResultTransformsForEndpoint(string $endpoint): array
    {
        return $this->resultTransforms[$endpoint] ?? [];
    }

    /**
     * @return mixed[]
     */
    public function getEndpointConfiguration(string $endpoint): ?array
    {
        return $this->endpoints[$endpoint] ?? null;
    }

    protected function getSchemaFromEnvelope(string $envelopeClassName): Schema
    {
        $envelope = $this->objectManager->get($envelopeClassName);
        if (! $envelope instanceof SchemaEnvelopeInterface) {
            throw new TypeError(sprintf('%s has to implement %s', $envelopeClassName, SchemaEnvelopeInterface::class));
        }

        return $envelope->getSchema();
    }

    /**
     * @param mixed[] $configuration
     *
     * @return mixed[]
     */
    protected function getSchemaFromConfiguration(array $configuration): array
    {
        $options = ['typeDefs' => ''];

        if (substr($configuration['typeDefs'], 0, 11) === 'resource://') {
            $options['typeDefs'] = Files::getFileContents($configuration['typeDefs']);
            if ($options['typeDefs'] === false) {
                throw new TypeError(sprintf('File "%s" does not exist', $configuration['typeDefs']));
            }
        } else {
            $options['typeDefs'] = $configuration['typeDefs'];
        }

        $resolvers = Resolvers::create();

        if (isset($configuration['resolverGenerator'])) {
            if ($this->objectManager->isRegistered($configuration['resolverGenerator'])) {
                $resolvers->withGenerator($configuration['resolverGenerator']);
            }
        }

        if (isset($configuration['resolverPathPattern'])) {
            $resolvers->withPathPattern($configuration['resolverPathPattern']);
        }

        if (isset($configuration['resolvers']) && is_array($configuration['resolvers'])) {
            foreach ($configuration['resolvers'] as $typeName => $resolverClass) {
                $resolvers->withType($typeName, $resolverClass);
            }
        }

        $options['resolvers'] = $resolvers;

        if (isset($configuration['schemaDirectives']) && is_array($configuration['schemaDirectives'])) {
            $options['schemaDirectives'] = [];
            foreach ($configuration['schemaDirectives'] as $directiveName => $schemaDirectiveVisitor) {
                $options['schemaDirectives'][$directiveName] = new $schemaDirectiveVisitor();
            }
        }

        if (isset($configuration['transforms']) && is_array($configuration['transforms'])) {
            $options['transforms'] = array_map(
                static function (string $transformClassName): Transform {
                    return new $transformClassName();
                },
                $configuration['transforms']
            );
        }

        return $options;
    }

    /**
     * @param mixed[] $configuration
     *
     * @return mixed[]
     */
    protected function getMergedSchemaFromConfigurations(array $configuration, string $endpoint = ''): Schema
    {
        $schemaConfigurations = (new PositionalArraySorter($configuration['schemas']))->toArray();

        $executableSchemas = [];

        // Determine default error transformer
        if (array_key_exists('errorTransform', $configuration) && ! empty($configuration['errorTransform']) && class_exists($configuration['errorTransform'])) {
            $transforms = [new $configuration['errorTransform']()];
        } else {
            $transforms = [new FlowErrorTransform()];
        }

        $options = [
            'typeDefs' => [],
            'resolvers' => [],
            'schemaDirectives' => [],
            'resolverValidationOptions' => [
                'allowResolversNotInSchema' => $configuration['resolverValidationOptions']['allowResolversNotInSchema'] ?? true,
                'requireResolversForResolveType' => $configuration['resolverValidationOptions']['requireResolversForResolveType'] ?? null,
            ],
        ];

        foreach ($schemaConfigurations as $schemaConfiguration) {
            if (isset($schemaConfiguration['schemaEnvelope'])) {
                $executableSchemas[] = $this->getSchemaFromEnvelope($schemaConfiguration['schemaEnvelope']);
            } else {
                $schemaInfo = $this->getSchemaFromConfiguration($schemaConfiguration);
                $options['typeDefs'][] = $schemaInfo['typeDefs'];
                $options['resolvers'] = array_merge_recursive($options['resolvers'], $schemaInfo['resolvers']->toArray());
                $options['schemaDirectives'] = array_merge($options['schemaDirectives'], $schemaInfo['schemaDirectives'] ?? []);
                $transforms = array_merge($transforms, $schemaInfo['transforms'] ?? []);
            }
        }

        if (isset($configuration['schemaDirectives'])) {
            foreach ($configuration['schemaDirectives'] as $directiveName => $schemaDirectiveVisitorClassName) {
                $schemaDirectiveVisitor = new $schemaDirectiveVisitorClassName();

                if (! $schemaDirectiveVisitor instanceof SchemaDirectiveVisitor) {
                    throw new TypeError(sprintf('%s has to extend %s', $schemaDirectiveVisitorClassName, SchemaDirectiveVisitor::class));
                }

                $options['schemaDirectives'][$directiveName] = $schemaDirectiveVisitor;
            }
        }

        $schema = null;
        if (count($options['typeDefs']) > 0) {
            $cacheIdentifier = md5('v2:' . serialize($options['typeDefs']));
            $document = $this->schemaCache->get($cacheIdentifier);
            if ($document instanceof DocumentNode) {
                $assumeValidSDL = true; // already validated when first cached
            } else {
                $document = Parser::parse(ConcatenateTypeDefs::invoke($options['typeDefs']), ['noLocation' => true]);
                $assumeValidSDL = false;
            }

            if (
                count($executableSchemas) === 0
                && $this->canUseLazySchemaBuild(
                    $document,
                    $options['schemaDirectives'],
                    $options['resolverValidationOptions']
                )
            ) {
                $schema = $this->buildLazyExecutableSchema(
                    $document,
                    $options['resolvers'],
                    $options['schemaDirectives'],
                    $assumeValidSDL
                );
            } else {
                $builtSchema = BuildSchema::buildAST($document, null, ['assumeValidSDL' => $assumeValidSDL]);
                $schema = GraphQLTools::addResolveFunctionsToSchema([
                    'schema' => $builtSchema,
                    'resolvers' => $options['resolvers'],
                    'resolverValidationOptions' => $options['resolverValidationOptions'],
                ]);
                if (! empty($options['schemaDirectives'])) {
                    SchemaDirectiveVisitor::visitSchemaDirectives($schema, $options['schemaDirectives']);
                }
            }

            if (!$assumeValidSDL) {
                $this->schemaCache->set($cacheIdentifier, $document);
            }
        }

        if ($schema) {
            $executableSchemas[] = $schema;
        }

        if (count($executableSchemas) > 1) {
            $schema = GraphQLTools::mergeSchemas(['schemas' => $executableSchemas]);
        } else {
            $schema = $executableSchemas[0];
        }

        if (isset($configuration['transforms'])) {
            $transformConfiguration = (new PositionalArraySorter($configuration['transforms']))->toArray();

            foreach ($transformConfiguration as $transformClassName) {
                $transforms[] = new $transformClassName();
            }
        }

        if ($this->areAllResultOnlyTransforms($transforms)) {
            $this->resultTransforms[$endpoint] = $transforms;
            return $schema;
        }

        $this->resultTransforms[$endpoint] = [];
        return GraphQLTools::transformSchema($schema, $transforms);
    }

    /**
     * @param Transform[] $transforms
     */
    protected function areAllResultOnlyTransforms(array $transforms): bool
    {
        foreach ($transforms as $transform) {
            if (is_callable([$transform, 'transformSchema']) || is_callable([$transform, 'transformRequest'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Validates directive visitor implementations against their declared SDL locations
     * (matching SchemaDirectiveVisitor::getDeclaredDirectives) and returns true only
     * when all configured directives and resolver validation options are supported by
     * buildLazyExecutableSchema().
     *
     * @param array<string, SchemaDirectiveVisitor> $schemaDirectives
     * @param array<string, mixed> $resolverValidationOptions
     */
    protected function canUseLazySchemaBuild(
        DocumentNode $document,
        array $schemaDirectives,
        array $resolverValidationOptions
    ): bool {
        if (($resolverValidationOptions['allowResolversNotInSchema'] ?? true) === false) {
            return false;
        }
        if (!empty($resolverValidationOptions['requireResolversForResolveType'])) {
            return false;
        }

        if ($schemaDirectives === []) {
            return true;
        }

        $supportedLocations = [
            'OBJECT' => true,
            'FIELD_DEFINITION' => true,
            'ARGUMENT_DEFINITION' => true,
            'INPUT_FIELD_DEFINITION' => true,
            'ENUM_VALUE' => true,
        ];
        $unsupportedMethods = [
            'visitSchema',
            'visitScalar',
            'visitInterface',
            'visitUnion',
            'visitEnum',
            'visitInputObject',
        ];

        $canUseLazy = true;

        /** @var array<string, string[]> $declaredLocations */
        $declaredLocations = [];
        foreach (Directive::getInternalDirectives() as $directive) {
            $declaredLocations[$directive->name] = $directive->locations;
        }
        foreach ($document->definitions as $definition) {
            if (!$definition instanceof DirectiveDefinitionNode) {
                continue;
            }
            $locations = [];
            foreach ($definition->locations as $location) {
                $locations[] = $location->value;
            }
            $declaredLocations[$definition->name->value] = $locations;
        }

        foreach ($schemaDirectives as $directiveName => $visitor) {
            foreach ($unsupportedMethods as $method) {
                if ($visitor::implementsVisitorMethod($method)) {
                    $canUseLazy = false;
                }
            }

            foreach ($declaredLocations[$directiveName] ?? [] as $location) {
                $visitorMethodName = $this->directiveLocationToVisitorMethodName($location);
                if (
                    SchemaVisitor::implementsVisitorMethod($visitorMethodName)
                    && !$visitor::implementsVisitorMethod($visitorMethodName)
                ) {
                    throw new Exception(
                        'SchemaDirectiveVisitor for @' . $directiveName . ' must implement ' . $visitorMethodName . ' method'
                    );
                }

                if (!isset($supportedLocations[$location]) && SchemaVisitor::implementsVisitorMethod($visitorMethodName)) {
                    $canUseLazy = false;
                }
            }
        }

        return $canUseLazy;
    }

    protected function directiveLocationToVisitorMethodName(string $location): string
    {
        preg_match_all('/([^_]*)_?/', $location, $matches);
        $methodName = 'visit';
        foreach ($matches[1] as $match) {
            if ($match === '') {
                continue;
            }
            $methodName .= strtoupper($match[0]) . strtolower(substr($match, 1));
        }

        return $methodName;
    }

    /**
     * Builds an executable Schema lazily via BuildSchema::buildAST() decorators
     * so only types and fields actually touched by a request are materialized.
     *
     * @param array<string, mixed> $resolvers
     * @param array<string, SchemaDirectiveVisitor> $schemaDirectives
     */
    protected function buildLazyExecutableSchema(
        DocumentNode $document,
        array $resolvers,
        array $schemaDirectives,
        bool $assumeValidSDL
    ): Schema {
        /** @var array<string, array<string, bool>> $capabilities */
        $capabilities = [];
        foreach ($schemaDirectives as $directiveName => $visitor) {
            $capabilities[$directiveName] = [
                'visitObject' => $visitor::implementsVisitorMethod('visitObject'),
                'visitFieldDefinition' => $visitor::implementsVisitorMethod('visitFieldDefinition'),
                'visitArgumentDefinition' => $visitor::implementsVisitorMethod('visitArgumentDefinition'),
                'visitInputFieldDefinition' => $visitor::implementsVisitorMethod('visitInputFieldDefinition'),
                'visitEnumValue' => $visitor::implementsVisitorMethod('visitEnumValue'),
            ];
        }

        /** @var array<string, DirectiveDefinitionNode> $directiveDefsByName */
        $directiveDefsByName = [];
        foreach ($document->definitions as $definition) {
            if ($definition instanceof DirectiveDefinitionNode) {
                $directiveDefsByName[$definition->name->value] = $definition;
            }
        }

        /** @var Schema|null $schemaRef */
        $schemaRef = null;

        $instantiateVisitor = static function (
            string $directiveName,
            DirectiveNode $directiveNode,
            mixed $visitedType
        ) use ($schemaDirectives, $directiveDefsByName, &$schemaRef): SchemaDirectiveVisitor {
            $visitorTemplate = $schemaDirectives[$directiveName];
            $decl = $schemaRef?->getDirective($directiveName);
            if ($decl !== null) {
                $args = Values::getArgumentValues($decl, $directiveNode);
            } else {
                $args = [];
                if (isset($directiveDefsByName[$directiveName])) {
                    foreach ($directiveDefsByName[$directiveName]->arguments as $argDef) {
                        if ($argDef->defaultValue !== null) {
                            $args[$argDef->name->value] = AST::valueFromASTUntyped($argDef->defaultValue);
                        }
                    }
                }
                foreach ($directiveNode->arguments as $arg) {
                    $args[$arg->name->value] = AST::valueFromASTUntyped($arg->value);
                }
            }

            $visitor = clone $visitorTemplate;
            $config = [
                'name' => $directiveName,
                'args' => $args,
                'visitedType' => $visitedType,
                'context' => [],
            ];
            if ($schemaRef !== null) {
                $config['schema'] = $schemaRef;
                $visitor->init($config);
            } else {
                $visitor->name = $directiveName;
                $visitor->args = $args;
                $visitor->visitedType = $visitedType;
                $visitor->context = [];
            }

            return $visitor;
        };

        $fieldConfigDecorator = static function (array $fieldConfig, FieldDefinitionNode $fieldNode, object $parentNode) use ($resolvers): array {
            $typeName = $parentNode->name->value;
            $fieldName = $fieldNode->name->value;
            $typeResolvers = $resolvers[$typeName] ?? null;

            if (is_array($typeResolvers) && isset($typeResolvers[$fieldName])) {
                $fieldResolve = $typeResolvers[$fieldName];
                if (is_callable($fieldResolve)) {
                    $fieldConfig['resolve'] = $fieldResolve;
                } elseif (is_array($fieldResolve)) {
                    foreach ($fieldResolve as $prop => $val) {
                        $fieldConfig[$prop] = $val;
                    }
                }
            }

            return $fieldConfig;
        };

        $typeConfigDecorator = static function (array $typeConfig, Node $typeDefNode) use (
            $resolvers,
            $schemaDirectives,
            $capabilities,
            $instantiateVisitor
        ): array {
            $typeName = $typeDefNode->getName()->value;
            $typeResolvers = $resolvers[$typeName] ?? null;

            if (is_array($typeResolvers)) {
                foreach ($typeResolvers as $fieldName => $resolverFn) {
                    if (str_starts_with((string)$fieldName, '__')) {
                        $typeConfig[substr((string)$fieldName, 2)] = $resolverFn;
                        continue;
                    }

                    if ($typeDefNode instanceof ScalarTypeDefinitionNode) {
                        if (in_array($fieldName, ['serialize', 'parseValue', 'parseLiteral'], true)) {
                            $typeConfig[$fieldName] = $resolverFn;
                        }
                        continue;
                    }

                    if ($typeDefNode instanceof EnumTypeDefinitionNode && isset($typeConfig['values'][$fieldName])) {
                        $typeConfig['values'][$fieldName]['value'] = $resolverFn;
                    }
                }
            }

            if ($schemaDirectives === []) {
                return $typeConfig;
            }

            if ($typeDefNode instanceof ObjectTypeDefinitionNode || $typeDefNode instanceof InterfaceTypeDefinitionNode) {
                // Collect object-level directives on this type and any type extensions
                $objectDirectiveNodes = [];
                if ($typeDefNode instanceof ObjectTypeDefinitionNode) {
                    $objectNodes = [$typeDefNode, ...($typeConfig['extensionASTNodes'] ?? [])];
                    foreach ($objectNodes as $objectNode) {
                        if ($objectNode->directives === null) {
                            continue;
                        }
                        foreach ($objectNode->directives as $directiveNode) {
                            $directiveName = $directiveNode->name->value;
                            if (isset($schemaDirectives[$directiveName]) && $capabilities[$directiveName]['visitObject']) {
                                $objectDirectiveNodes[] = $directiveNode;
                                // Populate CostDirective's objectComplexityMap immediately when the type is referenced,
                                // without materializing its fields.
                                if ($schemaDirectives[$directiveName] instanceof CostDirective) {
                                    $stub = new ObjectType(['name' => $typeName, 'fields' => []]);
                                    $visitor = $instantiateVisitor($directiveName, $directiveNode, $stub);
                                    $visitor->visitObject($stub);
                                }
                            }
                        }
                    }
                }

                $originalFieldsThunk = $typeConfig['fields'];
                $typeConfig['fields'] = static function () use (
                    $originalFieldsThunk,
                    $typeDefNode,
                    $typeName,
                    $objectDirectiveNodes,
                    $schemaDirectives,
                    $capabilities,
                    $instantiateVisitor
                ): array {
                    $fieldConfigs = is_callable($originalFieldsThunk) ? $originalFieldsThunk() : $originalFieldsThunk;
                    $fieldDefs = [];
                    foreach ($fieldConfigs as $fieldName => $fieldConfig) {
                        if ($fieldConfig instanceof FieldDefinition) {
                            $fieldDefs[$fieldName] = $fieldConfig;
                        } else {
                            $fieldConfig['name'] = $fieldName;
                            $fieldDefs[$fieldName] = new FieldDefinition($fieldConfig);
                        }
                    }

                    $proxyObject = null;
                    $getProxyParent = static function () use (&$proxyObject, &$fieldDefs, $typeDefNode, $typeName): ObjectType|InterfaceType {
                        if ($proxyObject !== null) {
                            return $proxyObject;
                        }
                        if ($typeDefNode instanceof InterfaceTypeDefinitionNode) {
                            return $proxyObject = new InterfaceType([
                                'name' => $typeName,
                                'fields' => $fieldDefs,
                                'astNode' => $typeDefNode,
                            ]);
                        }
                        return $proxyObject = new ObjectType([
                            'name' => $typeName,
                            'fields' => $fieldDefs,
                            'astNode' => $typeDefNode instanceof ObjectTypeDefinitionNode ? $typeDefNode : null,
                        ]);
                    };

                    if ($objectDirectiveNodes !== []) {
                        $parentObj = $getProxyParent();
                        foreach ($objectDirectiveNodes as $directiveNode) {
                            $directiveName = $directiveNode->name->value;
                            if ($schemaDirectives[$directiveName] instanceof CostDirective) {
                                continue;
                            }
                            $visitor = $instantiateVisitor($directiveName, $directiveNode, $parentObj);
                            $visited = $visitor->visitObject($parentObj);
                            if ($visited === false || $visited instanceof VisitorRemoveNode) {
                                return [];
                            }
                            if ($visited instanceof ObjectType && $visited !== $parentObj) {
                                $proxyObject = $visited;
                                $parentObj = $visited;
                                $fieldDefs = $proxyObject->getFields();
                            }
                        }
                    }

                    foreach (array_keys($fieldDefs) as $fieldName) {
                        $fieldDef = $fieldDefs[$fieldName];
                        $removed = false;
                        $fieldAstDirectives = $fieldDef->astNode?->directives;
                        if ($fieldAstDirectives !== null) {
                            foreach ($fieldAstDirectives as $directiveNode) {
                                $directiveName = $directiveNode->name->value;
                                if (!isset($schemaDirectives[$directiveName]) || !$capabilities[$directiveName]['visitFieldDefinition']) {
                                    continue;
                                }
                                $visitor = $instantiateVisitor($directiveName, $directiveNode, $fieldDef);
                                $visited = $visitor->visitFieldDefinition($fieldDef, ['objectType' => $getProxyParent()]);
                                if ($visited === false || $visited instanceof VisitorRemoveNode) {
                                    unset($fieldDefs[$fieldName]);
                                    $removed = true;
                                    break;
                                }
                                if ($visited instanceof FieldDefinition) {
                                    $fieldDef = $visited;
                                    $fieldDefs[$fieldName] = $visited;
                                }
                            }
                        }

                        if ($removed) {
                            continue;
                        }

                        if ($fieldDef->args !== []) {
                            $updatedArgs = [];
                            foreach ($fieldDef->args as $arg) {
                                $argRemoved = false;
                                $argAstDirectives = $arg->astNode?->directives;
                                if ($argAstDirectives !== null) {
                                    foreach ($argAstDirectives as $directiveNode) {
                                        $directiveName = $directiveNode->name->value;
                                        if (!isset($schemaDirectives[$directiveName]) || !$capabilities[$directiveName]['visitArgumentDefinition']) {
                                            continue;
                                        }
                                        $visitor = $instantiateVisitor($directiveName, $directiveNode, $arg);
                                        $visited = $visitor->visitArgumentDefinition($arg, ['field' => $fieldDef, 'objectType' => $getProxyParent()]);
                                        if ($visited === false || $visited instanceof VisitorRemoveNode) {
                                            $argRemoved = true;
                                            break;
                                        }
                                        if ($visited instanceof Argument) {
                                            $arg = $visited;
                                        }
                                    }
                                }
                                if (!$argRemoved) {
                                    $updatedArgs[] = $arg;
                                }
                            }
                            $fieldDef->args = $updatedArgs;
                        }
                    }

                    return $fieldDefs;
                };
            } elseif ($typeDefNode instanceof InputObjectTypeDefinitionNode) {
                $originalFieldsThunk = $typeConfig['fields'];
                $typeConfig['fields'] = static function () use (
                    $originalFieldsThunk,
                    $typeDefNode,
                    $typeName,
                    $schemaDirectives,
                    $capabilities,
                    $instantiateVisitor
                ): array {
                    $fieldConfigs = is_callable($originalFieldsThunk) ? $originalFieldsThunk() : $originalFieldsThunk;
                    $proxyInput = null;
                    foreach (array_keys($fieldConfigs) as $fieldName) {
                        $fieldConfig = $fieldConfigs[$fieldName];
                        $astDirectives = $fieldConfig instanceof InputObjectField
                            ? $fieldConfig->astNode?->directives
                            : ($fieldConfig['astNode']->directives ?? null);
                        if ($astDirectives === null) {
                            continue;
                        }
                        foreach ($astDirectives as $directiveNode) {
                            $directiveName = $directiveNode->name->value;
                            if (!isset($schemaDirectives[$directiveName]) || !$capabilities[$directiveName]['visitInputFieldDefinition']) {
                                continue;
                            }
                            if (!$fieldConfig instanceof InputObjectField) {
                                $fieldConfig['name'] = $fieldName;
                                $fieldConfig = new InputObjectField($fieldConfig);
                                $fieldConfigs[$fieldName] = $fieldConfig;
                            }
                            $proxyInput ??= new InputObjectType([
                                'name' => $typeName,
                                'fields' => [],
                                'astNode' => $typeDefNode,
                            ]);
                            $visitor = $instantiateVisitor($directiveName, $directiveNode, $fieldConfig);
                            $visited = $visitor->visitInputFieldDefinition($fieldConfig, ['objectType' => $proxyInput]);
                            if ($visited === false || $visited instanceof VisitorRemoveNode) {
                                unset($fieldConfigs[$fieldName]);
                                break;
                            }
                            if ($visited instanceof InputObjectField) {
                                $fieldConfig = $visited;
                                $fieldConfigs[$fieldName] = $visited;
                            }
                        }
                    }

                    return $fieldConfigs;
                };
            } elseif ($typeDefNode instanceof EnumTypeDefinitionNode && isset($typeConfig['values']) && is_array($typeConfig['values'])) {
                $proxyEnum = null;
                foreach (array_keys($typeConfig['values']) as $valueName) {
                    $valueConfig = $typeConfig['values'][$valueName];
                    $astDirectives = $valueConfig['astNode']->directives ?? null;
                    if ($astDirectives === null) {
                        continue;
                    }
                    $enumValueDef = null;
                    $enumRemoved = false;
                    foreach ($astDirectives as $directiveNode) {
                        $directiveName = $directiveNode->name->value;
                        if (!isset($schemaDirectives[$directiveName]) || !$capabilities[$directiveName]['visitEnumValue']) {
                            continue;
                        }
                        $enumValueDef ??= new EnumValueDefinition(['name' => $valueName] + $valueConfig + ['value' => $valueName]);
                        $proxyEnum ??= new EnumType([
                            'name' => $typeName,
                            'values' => $typeConfig['values'],
                            'astNode' => $typeDefNode,
                        ]);
                        $visitor = $instantiateVisitor($directiveName, $directiveNode, $enumValueDef);
                        $visited = $visitor->visitEnumValue($enumValueDef, ['enumType' => $proxyEnum]);
                        if ($visited === false || $visited instanceof VisitorRemoveNode) {
                            unset($typeConfig['values'][$valueName]);
                            $enumRemoved = true;
                            break;
                        }
                        if ($visited instanceof EnumValueDefinition) {
                            $enumValueDef = $visited;
                        }
                    }
                    if (!$enumRemoved && $enumValueDef !== null) {
                        $typeConfig['values'][$valueName] = [
                            'value' => $enumValueDef->value,
                            'description' => $enumValueDef->description,
                            'deprecationReason' => $enumValueDef->deprecationReason,
                            'astNode' => $enumValueDef->astNode,
                        ];
                    }
                }
            }

            return $typeConfig;
        };

        $schemaRef = BuildSchema::buildAST(
            $document,
            $typeConfigDecorator,
            ['assumeValidSDL' => $assumeValidSDL],
            $fieldConfigDecorator
        );

        return $schemaRef;
    }
}
