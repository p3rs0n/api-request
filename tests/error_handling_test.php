<?php

/**
 * Plain PHP regression script for ApiRequest::execute() error handling under Guzzle 8.
 *
 * Run: php tests/error_handling_test.php   (PHP 8.4+; exits non-zero if any case fails)
 */

declare(strict_types=1);

require __DIR__.'/../vendor/autoload.php';

use GuzzleHttp\Exception\ClientException;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\ServerException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use p3rs0n\ApiRequest\ApiConfig;
use p3rs0n\ApiRequest\ApiErrorHandlerInterface;
use p3rs0n\ApiRequest\ApiRequest;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\AbstractLogger;
use Psr\Log\LoggerInterface;

class TestConfig extends ApiConfig
{
}

class TestRequest extends ApiRequest
{
    public string $uri = '/things/{id}';
    public static ApiConfig $config;

    public function getApiConfig(): ApiConfig
    {
        return self::$config;
    }

    public function processResponse(?ResponseInterface $response): mixed
    {
        return json_decode((string) $response?->getBody(), true);
    }
}

class RecordingErrorHandler implements ApiErrorHandlerInterface
{
    public array $calls = [];

    public function handle(ApiRequest $apiRequest, Throwable $throwable, ?ResponseInterface $response = null): void
    {
        $this->calls[] = [$apiRequest, $throwable, $response];
    }
}

class HandledTestRequest extends TestRequest
{
    public static RecordingErrorHandler $handler;

    public function getErrorHandler(): ?ApiErrorHandlerInterface
    {
        return self::$handler;
    }
}

class LoggedTestRequest extends TestRequest
{
    public bool $shouldLog = true;
}

class ArrayLogger extends AbstractLogger
{
    public array $records = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = ['level' => $level, 'message' => (string) $message, 'context' => $context];
    }
}

/**
 * ApiClient pools Guzzle clients by md5 of the config class + clientConfiguration JSON, and the
 * handler stack serializes to nothing, so every case gets its own base_uri to get its own client.
 */
function useConfig(string $case, array $queue, ?LoggerInterface $logger = null): void
{
    TestRequest::$config = new TestConfig(
        ['base_uri' => "http://{$case}.test", 'handler' => HandlerStack::create(new MockHandler($queue))],
        logger: $logger,
    );
}

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException('Assertion failed: '.$message);
    }
}

function notFound(): Response
{
    return new Response(404, ['Content-Type' => 'application/json'], '{"error":"not found"}');
}

$cases = [];

$cases['1. 200 returns the processed response'] = function () {
    useConfig('case-1', [new Response(200, [], '{"id":7,"name":"thing"}')]);
    $result = TestRequest::make(route: ['id' => 7])->execute();
    check($result === ['id' => 7, 'name' => 'thing'], 'unexpected result '.var_export($result, true));
};

$cases['2a. 404 without error handler rethrows ClientException'] = function () {
    useConfig('case-2a', [notFound()]);
    try {
        TestRequest::make(route: ['id' => 7])->execute();
    } catch (ClientException $e) {
        check($e->getResponse()->getStatusCode() === 404, 'status is not 404');
        return;
    }
    check(false, 'nothing was thrown');
};

$cases['2b. 500 without error handler rethrows ServerException'] = function () {
    useConfig('case-2b', [new Response(500, [], 'boom')]);
    try {
        TestRequest::make(route: ['id' => 7])->execute();
    } catch (ServerException $e) {
        check($e->getResponse()->getStatusCode() === 500, 'status is not 500');
        return;
    }
    check(false, 'nothing was thrown');
};

$cases['3. 404 with withErrorHandler(): closure gets request, exception, 404 response'] = function () {
    useConfig('case-3', [notFound()]);
    $calls = [];
    $request = TestRequest::make(route: ['id' => 7])->withErrorHandler(
        function (...$args) use (&$calls) {
            $calls[] = $args;
        }
    );
    $thrown = null;
    try {
        $request->execute();
    } catch (Throwable $e) {
        $thrown = $e;
    }
    check(count($calls) === 1, 'closure called '.count($calls).' times'.($thrown ? ' ('.get_class($thrown).': '.$thrown->getMessage().')' : ''));
    [$receivedRequest, $receivedException, $receivedResponse] = $calls[0];
    check($receivedRequest === $request, 'closure did not receive the request');
    check($receivedException instanceof ClientException, 'closure got '.get_debug_type($receivedException));
    check($receivedResponse instanceof ResponseInterface, 'closure got response '.get_debug_type($receivedResponse));
    check($receivedResponse->getStatusCode() === 404, 'response status is not 404');
    check($thrown === $receivedException, 'original exception was not rethrown (no getErrorHandler())');
};

$cases['4. 404 with getErrorHandler(): handle() gets the response, execute() returns null'] = function () {
    useConfig('case-4', [notFound()]);
    HandledTestRequest::$handler = new RecordingErrorHandler();
    $request = HandledTestRequest::make(route: ['id' => 7]);
    $result = $request->execute();
    check($result === null, 'execute() returned '.var_export($result, true));
    check(count(HandledTestRequest::$handler->calls) === 1, 'handle() not called exactly once');
    [$receivedRequest, $receivedException, $receivedResponse] = HandledTestRequest::$handler->calls[0];
    check($receivedRequest === $request, 'handle() did not receive the request');
    check($receivedException instanceof ClientException, 'handle() got '.get_debug_type($receivedException));
    check($receivedResponse?->getStatusCode() === 404, 'handle() response status is not 404');
    check((string) $receivedResponse->getBody() === '{"error":"not found"}', 'handle() response body mismatch');
};

$cases['5. ConnectException (no response): handlers get null, nothing fatals'] = function () {
    $connectException = fn () => new ConnectException('Connection refused', new Request('GET', 'http://case-5.test/things/7'));

    useConfig('case-5a', [$connectException()]);
    $calls = [];
    $thrown = null;
    try {
        TestRequest::make(route: ['id' => 7])
            ->withErrorHandler(function (...$args) use (&$calls) {
                $calls[] = $args;
            })
            ->execute();
    } catch (Throwable $e) {
        $thrown = $e;
    }
    check($thrown instanceof ConnectException, 'rethrown '.get_debug_type($thrown).($thrown ? ': '.$thrown->getMessage() : ''));
    check(count($calls) === 1, 'closure not called exactly once');
    check($calls[0][1] === $thrown, 'closure did not receive the ConnectException');
    check($calls[0][2] === null, 'closure response is not null');

    useConfig('case-5b', [$connectException()]);
    HandledTestRequest::$handler = new RecordingErrorHandler();
    $result = HandledTestRequest::make(route: ['id' => 7])->execute();
    check($result === null, 'execute() did not return null');
    check(count(HandledTestRequest::$handler->calls) === 1, 'handle() not called exactly once');
    check(HandledTestRequest::$handler->calls[0][1] instanceof ConnectException, 'handle() did not receive the ConnectException');
    check(HandledTestRequest::$handler->calls[0][2] === null, 'handle() response is not null');
};

$cases['6. shouldLog + logger: logError() records 404 status code and body'] = function () {
    $logger = new ArrayLogger();
    useConfig('case-6', [notFound()], $logger);
    $handlerResponse = null;
    $thrown = null;
    try {
        LoggedTestRequest::make(route: ['id' => 7])
            ->withErrorHandler(function ($request, $e, $response) use (&$handlerResponse) {
                $handlerResponse = $response;
            })
            ->execute();
    } catch (Throwable $e) {
        $thrown = $e;
    }
    check(count($logger->records) === 1, count($logger->records).' log records'.($thrown ? ' ('.get_class($thrown).': '.$thrown->getMessage().')' : ''));
    $record = $logger->records[0];
    check($record['level'] === 'error', 'log level is '.$record['level']);
    check($record['context']['response']['status_code'] === 404, 'logged status_code is '.var_export($record['context']['response']['status_code'], true));
    check($record['context']['response']['body'] === '{"error":"not found"}', 'logged body is '.var_export($record['context']['response']['body'], true));
    check($record['context']['request']['uri'] === '/things/7', 'logged uri mismatch');
    check($thrown instanceof ClientException, 'rethrown '.get_debug_type($thrown));
    check((string) $handlerResponse?->getBody()->getContents() === '{"error":"not found"}', 'body was not rewound after logging');
};

$failed = 0;
foreach ($cases as $name => $case) {
    try {
        $case();
        echo "PASS  {$name}\n";
    } catch (Throwable $e) {
        $failed++;
        echo "FAIL  {$name}\n      ".get_class($e).': '.$e->getMessage()."\n";
    }
}

echo "\n".(count($cases) - $failed).'/'.count($cases)." passed\n";
exit($failed ? 1 : 0);
