<?php

declare(strict_types=1);

namespace Oniva\GraphQL\Tests\Unit\Controller;

use Exception;
use GraphQL\Error\Error;
use GraphQL\Executor\ExecutionResult;
use GraphQLTools\Transforms\Transform;
use Neos\Flow\Log\ThrowableStorageInterface;
use Neos\Flow\Tests\UnitTestCase;
use Oniva\GraphQL\Controller\GraphQLController;
use Oniva\GraphQL\Log\RequestLoggerInterface;
use Oniva\GraphQL\Service\SchemaService;
use Oniva\GraphQL\Transform\FlowErrorTransform;
use PHPUnit\Framework\MockObject\MockObject;
use Psr\Log\LoggerInterface;

class GraphQLControllerTest extends UnitTestCase
{
    private GraphQLController $controller;

    private SchemaService&MockObject $schemaService;

    private RequestLoggerInterface&MockObject $requestLogger;

    protected function setUp(): void
    {
        parent::setUp();

        $this->controller = new GraphQLController();
        $this->schemaService = $this->createMock(SchemaService::class);
        $this->requestLogger = $this->createMock(RequestLoggerInterface::class);
        $this->inject($this->controller, 'schemaService', $this->schemaService);
        $this->inject($this->controller, 'requestLogger', $this->requestLogger);
    }

    private function createPassthroughTransform(): Transform
    {
        return new class () implements Transform {
            public function transformResult(ExecutionResult $result): ExecutionResult
            {
                return $result;
            }
        };
    }

    private function invokeApplyResultTransforms(ExecutionResult $result, string $endpoint = 'api/graphql'): ExecutionResult
    {
        $ref = new \ReflectionMethod($this->controller, 'applyResultTransforms');
        $ref->setAccessible(true);

        return $ref->invoke($this->controller, $result, $endpoint);
    }

    /**
     * @test
     */
    public function subfieldErrorUnderNonNullObjectRootIsDroppedAndLogged(): void
    {
        $this->schemaService->method('getResultTransformsForEndpoint')
            ->with('api/graphql')
            ->willReturn([$this->createPassthroughTransform()]);

        $this->requestLogger->expects(self::once())
            ->method('info')
            ->with(
                'Dropped subfield GraphQL errors under non-null root object',
                [
                    'endpoint' => 'api/graphql',
                    'errors' => [
                        ['message' => 'Not allowed', 'path' => ['viewer', 'dates']],
                    ],
                ]
            );

        $executionResult = new ExecutionResult(
            data: ['viewer' => ['dates' => null]],
            errors: [new Error('Not allowed', path: ['viewer', 'dates'])],
        );

        $result = $this->invokeApplyResultTransforms($executionResult);

        self::assertSame([], $result->errors);
        self::assertSame(['data' => ['viewer' => ['dates' => null]]], $result->toArray());
    }

    /**
     * @test
     */
    public function subfieldErrorUnderListRootIsPreserved(): void
    {
        $this->schemaService->method('getResultTransformsForEndpoint')
            ->willReturn([$this->createPassthroughTransform()]);

        $this->requestLogger->expects(self::never())->method('info');

        $executionResult = new ExecutionResult(
            data: ['items' => [null]],
            errors: [new Error('Item failed', path: ['items', 0])],
        );

        $result = $this->invokeApplyResultTransforms($executionResult);

        self::assertCount(1, $result->errors);
        self::assertSame('Item failed', $result->toArray()['errors'][0]['message']);
    }

    /**
     * @test
     */
    public function subfieldErrorUnderNullRootIsPreserved(): void
    {
        $this->schemaService->method('getResultTransformsForEndpoint')
            ->willReturn([$this->createPassthroughTransform()]);

        $this->requestLogger->expects(self::never())->method('info');

        $executionResult = new ExecutionResult(
            data: ['viewer' => null],
            errors: [new Error('Failed', path: ['viewer', 'event'])],
        );

        $result = $this->invokeApplyResultTransforms($executionResult);

        self::assertCount(1, $result->errors);
        self::assertSame('Failed', $result->toArray()['errors'][0]['message']);
    }

    /**
     * @test
     */
    public function rootLevelErrorIsPreservedAndTransformedByFlowErrorTransform(): void
    {
        $throwableStorage = $this->createMock(ThrowableStorageInterface::class);
        $throwableStorage->expects(self::once())
            ->method('logThrowable')
            ->willReturn('Boom - See also: 2026REF.txt');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())->method('error');

        $flowErrorTransform = new FlowErrorTransform();
        $this->inject($flowErrorTransform, 'throwableStorage', $throwableStorage);
        $this->inject($flowErrorTransform, 'logger', $logger);
        $this->inject($flowErrorTransform, 'includeExceptionMessageInOutput', false);

        $this->schemaService->method('getResultTransformsForEndpoint')
            ->willReturn([$flowErrorTransform]);

        $this->requestLogger->expects(self::never())->method('info');

        $executionResult = new ExecutionResult(
            data: ['viewer' => null],
            errors: [new Error('Boom', path: ['viewer'], previous: new Exception('Boom'))],
        );

        $result = $this->invokeApplyResultTransforms($executionResult);

        self::assertCount(1, $result->errors);
        self::assertSame('Internal error (2026REF)', $result->toArray()['errors'][0]['message']);
    }
}
