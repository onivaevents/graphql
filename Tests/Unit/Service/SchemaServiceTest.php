<?php

declare(strict_types=1);

namespace Oniva\GraphQL\Tests\Unit\Service;

use Exception;
use GraphQL\Error\Error;
use GraphQL\GraphQL;
use GraphQL\Language\Parser;
use GraphQL\Type\Definition\FieldDefinition;
use GraphQL\Type\Definition\ObjectType;
use GraphQL\Type\Definition\ScalarType;
use GraphQL\Validator\Rules\QueryComplexity;
use GraphQLTools\SchemaDirectiveVisitor;
use Neos\Cache\Frontend\FrontendInterface;
use Neos\Flow\Tests\UnitTestCase;
use Oniva\GraphQL\Directive\CachedDirective;
use Oniva\GraphQL\Directive\CostDirective;
use Oniva\GraphQL\ResolveCacheInterface;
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
    public function cachedDirectiveUsesUnaliasedPathForCacheKey(): void
    {
        $storage = [];
        $cache = $this->createMock(ResolveCacheInterface::class);
        $cache->method('has')->willReturnCallback(static function (string $id) use (&$storage): bool {
            return array_key_exists($id, $storage);
        });
        $cache->method('get')->willReturnCallback(static function (string $id) use (&$storage) {
            return $storage[$id] ?? false;
        });
        $cache->method('set')->willReturnCallback(static function (string $id, $val) use (&$storage): void {
            $storage[$id] = $val;
        });

        $cachedDirective = new CachedDirective();
        $this->inject($cachedDirective, 'cache', $cache);

        $sdl = <<<'GRAPHQL'
            directive @cached(maxAge: Int = 60, tags: [String!] = []) on FIELD_DEFINITION
            type Query {
                app: String @cached(maxAge: 60)
            }
        GRAPHQL;

        $calls = 0;
        $service = $this->createSchemaService([]);
        $document = Parser::parse($sdl, ['noLocation' => true]);

        $schema = $this->callProtected($service, 'buildLazyExecutableSchema', [
            $document,
            [
                'Query' => [
                    'app' => static function () use (&$calls): string {
                        return 'value-' . (++$calls);
                    },
                ],
            ],
            ['cached' => $cachedDirective],
            false,
        ]);

        $first = GraphQL::executeQuery($schema, '{ app }')->toArray();
        $aliased = GraphQL::executeQuery($schema, '{ foo: app }')->toArray();

        self::assertSame('value-1', $first['data']['app']);
        self::assertSame('value-1', $aliased['data']['foo']);
        self::assertSame(1, $calls);
        self::assertCount(1, $storage);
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
