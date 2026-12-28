<?php

declare(strict_types=1);

namespace Oniva\GraphQL\Tests\Unit\Service;

use Exception;
use GraphQL\Error\Error;
use GraphQL\GraphQL;
use GraphQL\Language\Parser;
use GraphQL\Type\Definition\Argument;
use GraphQL\Type\Definition\EnumType;
use GraphQL\Type\Definition\EnumValueDefinition;
use GraphQL\Type\Definition\FieldDefinition;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\ScalarType;
use GraphQL\Type\Definition\Type;
use GraphQL\Validator\Rules\QueryComplexity;
use GraphQLTools\SchemaDirectiveVisitor;
use GraphQLTools\SchemaVisitor;
use Neos\Cache\Frontend\FrontendInterface;
use Neos\Flow\Tests\UnitTestCase;
use Oniva\GraphQL\Directive\CostDirective;
use Oniva\GraphQL\Service\DefaultFieldResolver;
use Oniva\GraphQL\Service\SchemaService;
use Oniva\GraphQL\Transform\FlowErrorTransform;

class SchemaServiceTest extends UnitTestCase
{
    private function createSchemaService(array $endpoints): SchemaService
    {
        $schemaService = new SchemaService();
        $cache = $this->createMock(FrontendInterface::class);
        $cache->method('get')->willReturn(false);
        $this->inject($schemaService, 'schemaCache', $cache);
        $this->inject($schemaService, 'endpoints', $endpoints);

        return $schemaService;
    }

    /**
     * @test
     */
    public function lazySchemaAppliesObjectAndFieldDirectives(): void
    {
        $guardDirective = new class () extends SchemaDirectiveVisitor {
            public function visitFieldDefinition(FieldDefinition $field, array $details): mixed
            {
                $resolve = $field->resolveFn ?? [DefaultFieldResolver::class, 'resolve'];
                $allow = $this->args['allow'] ?? false;
                $field->resolveFn = static function ($source, $args, $context, $info) use ($resolve, $allow) {
                    if (!$allow) {
                        throw new Error('Denied by guard');
                    }
                    return $resolve($source, $args, $context, $info);
                };

                return $field;
            }

            public function visitObject(ObjectType $object): mixed
            {
                foreach ($object->getFields() as $field) {
                    $this->visitFieldDefinition($field, ['objectType' => $object]);
                }

                return $object;
            }
        };

        $sdl = <<<'GRAPHQL'
            directive @guard(allow: Boolean = false) on OBJECT | FIELD_DEFINITION

            type SecretObject @guard(allow: false) {
                hidden: String
            }

            type Query {
                allowed: String @guard(allow: true)
                denied: String @guard(allow: false)
                secret: SecretObject
            }
        GRAPHQL;

        $service = $this->createSchemaService([]);
        $document = Parser::parse($sdl, ['noLocation' => true]);

        $schema = $this->callProtected($service, 'buildLazyExecutableSchema', [
            $document,
            [
                'Query' => [
                    'allowed' => static fn () => 'ok',
                    'denied' => static fn () => 'nope',
                    'secret' => static fn () => ['hidden' => 'top-secret'],
                ],
            ],
            ['guard' => $guardDirective],
            false,
        ]);

        $allowedResult = GraphQL::executeQuery($schema, '{ allowed }')->toArray();
        self::assertSame('ok', $allowedResult['data']['allowed']);
        self::assertArrayNotHasKey('errors', $allowedResult);

        $deniedResult = GraphQL::executeQuery($schema, '{ denied }')->toArray();
        self::assertNull($deniedResult['data']['denied']);
        self::assertSame('Denied by guard', $deniedResult['errors'][0]['message']);

        $objectDeniedResult = GraphQL::executeQuery($schema, '{ secret { hidden } }')->toArray();
        self::assertNull($objectDeniedResult['data']['secret']['hidden']);
        self::assertSame('Denied by guard', $objectDeniedResult['errors'][0]['message']);
    }

    /**
     * @test
     */
    public function lazySchemaAppliesCostDirectiveOnObjectsAndFields(): void
    {
        $sdl = <<<'GRAPHQL'
            directive @cost(complexity: Int, multipliers: [String!] = []) on OBJECT | FIELD_DEFINITION

            type Expensive @cost(complexity: 5) {
                value1: String
                value2: String @cost(complexity: 3)
            }

            type Query {
                items(limit: Int!): [Expensive!]! @cost(multipliers: ["limit"])
            }
        GRAPHQL;

        $service = $this->createSchemaService([]);
        $document = Parser::parse($sdl, ['noLocation' => true]);

        $schema = $this->callProtected($service, 'buildLazyExecutableSchema', [
            $document,
            ['Query' => ['items' => static fn () => []]],
            ['cost' => new CostDirective()],
            false,
        ]);

        $result = GraphQL::executeQuery(
            $schema,
            '{ items(limit: 6) { value1 } }',
            null,
            null,
            null,
            null,
            null,
            [new QueryComplexity(10)]
        )->toArray();

        self::assertSame('Max query complexity should be 10 but got 36.', $result['errors'][0]['message']);

        $result2 = GraphQL::executeQuery(
            $schema,
            '{ items(limit: 6) { value2 } }',
            null,
            null,
            null,
            null,
            null,
            [new QueryComplexity(10)]
        )->toArray();

        self::assertSame('Max query complexity should be 10 but got 48.', $result2['errors'][0]['message']);
    }

    /**
     * @test
     */
    public function canUseLazySchemaBuildThrowsWhenDirectiveDoesNotImplementDeclaredLocation(): void
    {
        $incompleteDirective = new class () extends SchemaDirectiveVisitor {
            public function visitFieldDefinition(FieldDefinition $field, array $details): mixed
            {
                return $field;
            }
        };

        $sdl = <<<'GRAPHQL'
            directive @guard on FIELD_DEFINITION | INPUT_FIELD_DEFINITION
            type Query { ok: String }
        GRAPHQL;

        $service = $this->createSchemaService([]);
        $document = Parser::parse($sdl, ['noLocation' => true]);

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('SchemaDirectiveVisitor for @guard must implement visitInputFieldDefinition method');

        $this->callProtected($service, 'canUseLazySchemaBuild', [
            $document,
            ['guard' => $incompleteDirective],
            ['allowResolversNotInSchema' => true],
        ]);
    }

    /**
     * @test
     */
    public function canUseLazySchemaBuildReturnsFalseForUnsupportedVisitorMethods(): void
    {
        $scalarDirective = new class () extends SchemaDirectiveVisitor {
            public function visitScalar(ScalarType $scalar): mixed
            {
                return $scalar;
            }
        };

        $sdl = <<<'GRAPHQL'
            directive @customScalar on SCALAR
            scalar MyScalar @customScalar
            type Query { ok: MyScalar }
        GRAPHQL;

        $service = $this->createSchemaService([]);
        $document = Parser::parse($sdl, ['noLocation' => true]);

        $canUseLazy = $this->callProtected($service, 'canUseLazySchemaBuild', [
            $document,
            ['customScalar' => $scalarDirective],
            ['allowResolversNotInSchema' => true],
        ]);

        self::assertFalse($canUseLazy);
    }

    /**
     * @test
     */
    public function lazySchemaRespectsDirectiveRemovalsAndReplacements(): void
    {
        $removeDirective = new class () extends SchemaDirectiveVisitor {
            public function visitFieldDefinition(FieldDefinition $field, array $details): mixed
            {
                return SchemaVisitor::removeNode();
            }

            public function visitEnumValue(EnumValueDefinition $value, array $details): mixed
            {
                return SchemaVisitor::removeNode();
            }
        };

        $replaceDirective = new class () extends SchemaDirectiveVisitor {
            public function visitFieldDefinition(FieldDefinition $field, array $details): mixed
            {
                return new FieldDefinition([
                    'name' => $field->name,
                    'type' => Type::string(),
                    'resolve' => static fn () => 'REDACTED',
                ]);
            }

            public function visitEnumValue(EnumValueDefinition $value, array $details): mixed
            {
                return new EnumValueDefinition([
                    'name' => $value->name,
                    'value' => 'MODIFIED_VALUE',
                ]);
            }
        };

        $sdl = <<<'GRAPHQL'
            directive @remove on FIELD_DEFINITION | ENUM_VALUE
            directive @replace on FIELD_DEFINITION | ENUM_VALUE

            enum Status {
                ACTIVE @replace
                HIDDEN @remove
            }

            type Query {
                secret: String @remove
                redacted: String @replace
                status: Status
            }
        GRAPHQL;

        $service = $this->createSchemaService([]);
        $document = Parser::parse($sdl, ['noLocation' => true]);

        $schema = $this->callProtected($service, 'buildLazyExecutableSchema', [
            $document,
            [
                'Query' => [
                    'secret' => static fn () => 'SECRET',
                    'redacted' => static fn () => 'ORIGINAL',
                    'status' => static fn () => 'MODIFIED_VALUE',
                ],
            ],
            [
                'remove' => $removeDirective,
                'replace' => $replaceDirective,
            ],
            false,
        ]);

        $removedResult = GraphQL::executeQuery($schema, '{ secret }')->toArray();
        self::assertStringContainsString('Cannot query field "secret"', $removedResult['errors'][0]['message']);

        $replacedResult = GraphQL::executeQuery($schema, '{ redacted status }')->toArray();
        self::assertSame('REDACTED', $replacedResult['data']['redacted']);
        self::assertSame('ACTIVE', $replacedResult['data']['status']);

        $enumType = $schema->getType('Status');
        self::assertNull($enumType->getValue('HIDDEN'));
        self::assertSame('MODIFIED_VALUE', $enumType->getValue('ACTIVE')->value);
    }

    /**
     * @test
     */
    public function invalidSdlIsNotCached(): void
    {
        $cache = $this->createMock(FrontendInterface::class);
        $cache->method('get')->willReturn(false);
        $cache->expects(self::never())->method('set');

        $resolvers = $this->createMock(\Oniva\GraphQL\Resolvers::class);
        $resolvers->method('toArray')->willReturn([]);

        $service = new class ($resolvers) extends SchemaService {
            public function __construct(private \Oniva\GraphQL\Resolvers $mockResolvers)
            {
            }

            protected function getSchemaFromConfiguration(array $configuration): array
            {
                return [
                    'typeDefs' => $configuration['typeDefs'],
                    'resolvers' => $this->mockResolvers,
                ];
            }
        };
        $this->inject($service, 'schemaCache', $cache);
        $this->inject($service, 'endpoints', [
            'invalid' => [
                'typeDefs' => 'type Query { a: String } type Query { b: String }',
            ],
        ]);

        $this->expectException(Error::class);
        $service->getSchemaForEndpoint('invalid');
    }

    /**
     * @test
     */
    public function enumValueDirectiveReturningUnchangedPreservesDefaultValueAndPassesDetails(): void
    {
        $capturedDetails = new \ArrayObject();
        $passthroughDirective = new class ($capturedDetails) extends SchemaDirectiveVisitor {
            public function __construct(private \ArrayObject $captured)
            {
            }

            public function visitFieldDefinition(FieldDefinition $field, array $details): mixed
            {
                $this->captured['fieldObjectType'] = $details['objectType'] ?? null;
                return $field;
            }

            public function visitArgumentDefinition(Argument $argument, array $details): mixed
            {
                $this->captured['argObjectType'] = $details['objectType'] ?? null;
                return $argument;
            }

            public function visitEnumValue(EnumValueDefinition $value, array $details): mixed
            {
                $this->captured['enumType'] = $details['enumType'] ?? null;
                return $value;
            }
        };

        $sdl = <<<'GRAPHQL'
            directive @d on FIELD_DEFINITION | ARGUMENT_DEFINITION | ENUM_VALUE

            enum E {
                A @d
                B
            }

            type Query {
                echo(e: E @d): E @d
            }
        GRAPHQL;

        $receivedArg = null;
        $service = $this->createSchemaService([]);
        $document = Parser::parse($sdl, ['noLocation' => true]);

        $schema = $this->callProtected($service, 'buildLazyExecutableSchema', [
            $document,
            [
                'Query' => [
                    'echo' => static function ($_, array $args) use (&$receivedArg) {
                        $receivedArg = $args['e'];
                        return $args['e'];
                    },
                ],
            ],
            ['d' => $passthroughDirective],
            false,
        ]);

        $result = GraphQL::executeQuery($schema, '{ echo(e: A) }')->toArray();

        self::assertArrayNotHasKey('errors', $result);
        self::assertSame('A', $receivedArg);
        self::assertSame('A', $result['data']['echo']);
        self::assertInstanceOf(ObjectType::class, $capturedDetails['fieldObjectType']);
        self::assertSame('Query', $capturedDetails['fieldObjectType']->name);
        self::assertInstanceOf(ObjectType::class, $capturedDetails['argObjectType']);
        self::assertSame('Query', $capturedDetails['argObjectType']->name);
        self::assertInstanceOf(EnumType::class, $capturedDetails['enumType']);
        self::assertSame('E', $capturedDetails['enumType']->name);
    }

    /**
     * @test
     */
    public function enumValueInPlaceMutationAndDirectiveDefaultsAreApplied(): void
    {
        $mutatingDirective = new class () extends SchemaDirectiveVisitor {
            public function visitEnumValue(EnumValueDefinition $value, array $details): mixed
            {
                $value->value = $this->args['mapped'] ?? 'MISSING_DEFAULT';
                return null;
            }
        };

        $sdl = <<<'GRAPHQL'
            directive @map(mapped: String = "DEFAULT_MAPPED") on ENUM_VALUE
            directive @uses(e: E) on FIELD_DEFINITION

            enum E {
                A @map
                B @map(mapped: "CUSTOM_MAPPED")
            }

            type Query {
                echo(e: E): String
            }
        GRAPHQL;

        $service = $this->createSchemaService([]);
        $document = Parser::parse($sdl, ['noLocation' => true]);

        $schema = $this->callProtected($service, 'buildLazyExecutableSchema', [
            $document,
            [
                'Query' => [
                    'echo' => static fn ($_, array $args): string => (string)$args['e'],
                ],
            ],
            ['map' => $mutatingDirective],
            false,
        ]);

        $resA = GraphQL::executeQuery($schema, '{ echo(e: A) }')->toArray();
        $resB = GraphQL::executeQuery($schema, '{ echo(e: B) }')->toArray();

        self::assertSame('DEFAULT_MAPPED', $resA['data']['echo']);
        self::assertSame('CUSTOM_MAPPED', $resB['data']['echo']);
    }

    /**
     * @test
     */
    public function resultOnlyTransformsAreDetectedCorrectly(): void
    {
        $service = $this->createSchemaService([]);

        self::assertTrue($this->callProtected($service, 'areAllResultOnlyTransforms', [[new FlowErrorTransform()]]));
        self::assertTrue($this->callProtected($service, 'areAllResultOnlyTransforms', [[]]));
    }

    /**
     * @param mixed[] $args
     */
    private function callProtected(object $object, string $method, array $args): mixed
    {
        $ref = new \ReflectionMethod($object, $method);
        $ref->setAccessible(true);

        return $ref->invokeArgs($object, $args);
    }
}
