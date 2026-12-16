<?php

declare(strict_types=1);

use ExeQue\Lumberjack\Recorder;
use ExeQue\Lumberjack\Support\McpRequest;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\Middleware\ReorderJsonAccept;
use Laravel\Mcp\Server\Registrar;
use Laravel\Octane\Events\RequestReceived;
use Symfony\Component\Process\Process;
use Tests\Fixtures\Mcp\DemoServer;
use Tests\Support\CallsMcp;

require_once __DIR__.'/../Support/OctaneEvents.php';

covers(McpRequest::class);

uses(CallsMcp::class);

describe('a call to an MCP server', function () {
    beforeEach(function () {
        if (! class_exists(Registrar::class)) {
            $this->markTestSkipped('laravel/mcp is not installed.');
        }

        config()->set('app.debug', false);
        Mcp::web('/mcp', DemoServer::class);
    });

    it('is recorded and counted under the tool it called', function () {
        $this->mcpCall('tools/call', ['name' => 'get-timeline', 'arguments' => ['member' => 'secret-argument']])->assertOk();
        [$request, $count] = $this->recordedRequest();

        expect($request)->toMatchArray(['method' => 'POST', 'route' => '/mcp → get-timeline', 'status' => 200, 'kind' => 'mcp'])
            ->and($request['context'])->toBe(['mcp' => ['method' => 'tools/call', 'name' => 'get-timeline', 'failed' => false]])
            ->and($count)->toMatchArray(['route' => '/mcp → get-timeline', 'kind' => 'mcp', 'status' => 200, 'count' => 1, 'failed' => 0, 'unknown' => 0])
            ->and(json_encode($this->agent->payloads))->not->toContain('secret-argument')->not->toContain('secret-result');
    });

    it('counts a tool error apart, and leaves the request a 200', function (string $tool) {
        $this->mcpCall('tools/call', ['name' => $tool])->assertOk();
        [$request, $count] = $this->recordedRequest();

        expect($request)->toMatchArray(['route' => "/mcp → {$tool}", 'status' => 200])
            ->and($request['context']['mcp']['failed'])->toBeTrue()
            ->and($count)->toMatchArray(['status' => 200, 'count' => 1, 'failed' => 1, 'unknown' => 0])
            ->and(json_encode($this->agent->payloads))->not->toContain('secret-error');
    })->with(['an error answer' => 'failing-tool', 'an exception' => 'throwing-tool']);

    it('never makes a route of a name the client made up', function () {
        $this->mcpCall('tools/call', ['name' => 'made-up']);
        [$request, $count] = $this->recordedRequest();

        expect($request)->toMatchArray(['route' => '/mcp → (tools/call)', 'status' => 400])
            ->and($request['context']['mcp'])->toBe(['method' => 'tools/call', 'name' => null, 'failed' => true])
            ->and($count)->toMatchArray(['failed' => 1])
            ->and(json_encode($this->agent->payloads))->not->toContain('made-up');
    });

    it('names a route for the other methods', function (string $method, array $params, string $route, int $status, bool $failed) {
        $this->mcpCall($method, $params)->assertStatus($status);
        [$request] = $this->recordedRequest();

        expect($request['route'])->toBe($route)
            ->and($request['context']['mcp']['failed'])->toBe($failed)
            ->and(json_encode($this->agent->payloads))->not->toContain('secret-member');
    })->with([
        'the tool list' => ['tools/list', [], '/mcp → (tools/list)', 200, false],
        'a prompt' => ['prompts/get', ['name' => 'summary'], '/mcp → (prompts/get) summary', 200, false],
        'an unknown prompt' => ['prompts/get', ['name' => 'made-up'], '/mcp → (prompts/get)', 400, true],
        // laravel/mcp itself answers this one with an HTTP 500.
        'a prompt that throws' => ['prompts/get', ['name' => 'broken'], '/mcp → (prompts/get)', 500, true],
        'a resource, without its URI' => ['resources/read', ['uri' => 'members://secret-member'], '/mcp → (resources/read)', 200, false],
        'a method the client made up' => ['made/up', [], '/mcp → (other)', 404, true],
    ]);

    it('records a notification without the method it claims', function () {
        $this->postJson('/mcp', ['jsonrpc' => '2.0', 'method' => 'notifications/made-up'])->assertStatus(202);
        [$request, $count] = $this->recordedRequest();

        expect($request['route'])->toBe('/mcp → (notification)')
            ->and($request['context']['mcp'])->toBe(['method' => null, 'name' => null, 'failed' => null])
            ->and($count)->toMatchArray(['failed' => 0, 'unknown' => 1]);
    });

    it('keeps the tool of an answer too long to decode, its outcome unknown', function () {
        $this->mcpCall('tools/call', ['name' => 'get-timeline', 'arguments' => ['repeat' => 20_000]])->assertOk();
        [$request, $count] = $this->recordedRequest();

        expect($request['route'])->toBe('/mcp → get-timeline')
            ->and($request['context']['mcp']['failed'])->toBeNull()
            ->and($count)->toMatchArray(['failed' => 0, 'unknown' => 1]);
    });

    it('makes no route of a very long made-up name', function () {
        $this->mcpCall('tools/call', ['name' => str_repeat('x', McpRequest::MAX_DECODED)])->assertStatus(400);

        expect($this->recordedRequest()[0]['route'])->toBe('/mcp');
    });

    it('stays an ordinary request when middleware refused it or it was no JSON-RPC', function (Closure $refuse) {
        Route::aliasMiddleware('refuse', $refuse);
        Mcp::web('/guarded', DemoServer::class)->middleware('refuse');

        $this->mcpCall('tools/call', ['name' => 'get-timeline'], '/guarded');
        [$request, $count] = $this->recordedRequest();

        expect($request['route'])->toBe('/guarded')
            ->and($request)->not->toHaveKeys(['kind', 'context'])
            ->and($count)->not->toHaveKeys(['kind', 'failed', 'unknown']);
    })->with([
        'a wrong key' => [fn () => fn () => response()->json(['message' => 'Unauthenticated.'], 401)],
        'a throttled call answered as JSON-RPC' => [fn () => fn () => response()->json(['jsonrpc' => '2.0', 'id' => 1, 'error' => ['code' => -32000, 'message' => 'Slow down.']], 429)],
        'an error page' => [fn () => fn () => response('Broken', 500)],
    ]);

    it('counts a call that was not sampled, with its outcome', function () {
        $this->withConfig(['lumberjack.requests.sample_rate' => 0.0, 'lumberjack.requests.always_slower_than_ms' => 0]);
        Mcp::web('/mcp', DemoServer::class);

        $this->mcpCall('tools/call', ['name' => 'failing-tool']);

        expect($this->sentEvents('request'))->toBe([])
            ->and($this->sentEvents('request_counts')[0]['counts'][0])->toMatchArray(['route' => '/mcp → failing-tool', 'failed' => 1]);
    });

    it('keeps the key out of the address, and the arguments out of an exception\'s headers', function () {
        Mcp::web('/mcp/{key}', DemoServer::class);

        $this->mcpCall('tools/call', ['name' => 'throwing-tool'], '/mcp/secret-key?key=secret-key', ['Mcp-Param-Member' => 'secret-argument', 'Mcp-Name' => 'throwing-tool']);
        $exception = $this->sentEvents('exception')[0];

        expect($this->recordedRequest()[0]['url'])->toEndWith('/mcp/{key}')
            ->and($exception['context']['request']['url'])->toEndWith('/mcp/{key}')
            ->and(json_encode($this->agent->payloads))->not->toContain('secret-key')
            ->and($exception['context']['request']['headers'])->toMatchArray(['mcp-param-member' => '[filtered]', 'mcp-name' => '[filtered]']);
    });

    it('keeps the key out of the address of the GET and DELETE it refuses', function (string $method) {
        Mcp::web('/mcp/{key}', DemoServer::class);
        Route::get('/pages/{page}', fn () => 'ok');

        $this->call($method, '/mcp/secret-key?key=secret-key')->assertStatus(405);
        $this->get('/pages/about?tab=1');
        app(Recorder::class)->flush();

        expect(array_column($this->sentEvents('request'), 'url'))->toBe(['http://localhost/mcp/{key}', 'http://localhost/pages/about?tab=[filtered]']);
    })->with(['GET', 'DELETE']);

    it('keeps the key out of the address of a GET with cached routes', function () {
        Mcp::web('/mcp/{key}', DemoServer::class);
        Route::get('/pages', fn () => Registrar::class);
        $routes = Route::getRoutes();

        foreach ($routes as $route) {
            $route->prepareForSerialization();
        }

        Route::setCompiledRoutes($routes->compile());
        $this->get('/mcp/secret-key')->assertStatus(405);
        $this->get('/pages')->assertOk();
        app(Recorder::class)->flush();

        expect(array_column($this->sentEvents('request'), 'url'))->toBe(['http://localhost/mcp/{key}', 'http://localhost/pages']);
    });

    it('is recognized without the server in laravel/mcp\'s register, which is empty when routes are cached', function () {
        app()->instance(Registrar::class, new Registrar());

        $this->mcpCall('tools/call', ['name' => 'get-timeline']);

        expect(app(Registrar::class)->getWebServer('mcp'))->toBeNull()
            ->and($this->recordedRequest()[0]['route'])->toBe('/mcp → get-timeline');
    });

    it('adds only fields an older server ignores', function () {
        Route::post('/plain', fn () => 'ok');

        $this->post('/plain');
        $this->mcpCall('tools/call', ['name' => 'get-timeline']);
        [$plain, $call] = $this->sentEvents('request');
        [$plainCount, $callCount] = array_merge(...array_column($this->sentEvents('request_counts'), 'counts'));

        expect(array_values(array_diff(array_keys($call), array_keys($plain))))->toBe(['kind', 'context'])
            ->and(array_diff(array_keys($plain), array_keys($call)))->toBe([])
            ->and(array_values(array_diff(array_keys($callCount), array_keys($plainCount))))->toBe(['kind', 'failed', 'unknown']);
    });
});

describe('a tool that streams its answer', function () {
    beforeEach(function () {
        if (! class_exists(Registrar::class)) {
            $this->markTestSkipped('laravel/mcp is not installed.');
        }

        Mcp::web('/mcp', DemoServer::class);
        $this->request = Request::create('/mcp', 'POST', server: ['CONTENT_TYPE' => 'application/json', 'REQUEST_TIME_FLOAT' => microtime(true)], content: (string) json_encode(['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'streaming-tool']]));
        // laravel/mcp flushes the output buffers as it streams.
        $this->streamed = function ($response): string {
            $output = '';
            ob_start(function (string $part) use (&$output): string {
                $output .= $part;

                return '';
            });

            try {
                $response->sendContent();
            } finally {
                ob_end_clean();
            }

            return $output;
        };
    });

    it('is recorded once, when the stream ends, with its time and its queries', function () {
        $kernel = app(Kernel::class);
        $response = $kernel->handle($this->request);

        expect($this->sentEvents('request'))->toBe([]);

        $output = ($this->streamed)($response);
        $kernel->terminate($this->request, $response);
        [$request, $count] = $this->recordedRequest();

        expect($output)->toContain('secret-result')
            ->and($request)->toMatchArray(['route' => '/mcp → streaming-tool', 'status' => 200])
            ->and($request['duration_ms'])->toBeGreaterThanOrEqual(30.0)
            ->and($request['context']['mcp'])->toBe(['method' => 'tools/call', 'name' => 'streaming-tool', 'failed' => null])
            ->and($count)->toMatchArray(['count' => 1, 'failed' => 0, 'unknown' => 1])
            ->and(array_column($this->sentEvents('query'), 'trace_id'))->toBe([$request['trace_id']])
            ->and(json_encode($this->agent->payloads))->not->toContain('secret-result');
    });

    it('is recorded once when the stream breaks, which the app still sees', function () {
        Route::post('/broken', fn () => response()->stream(fn () => throw new RuntimeException('The stream broke')))->middleware(ReorderJsonAccept::class);
        $response = app(Kernel::class)->handle(Request::create('/broken', 'POST'));

        expect(fn () => ($this->streamed)($response))->toThrow(RuntimeException::class, 'The stream broke')
            ->and($this->recordedRequest()[0]['route'])->toBe('/broken → (other)');
    });

    it('is recorded and sent when the client hangs up, which ends the script', function () {
        $process = new Process([PHP_BINARY, __DIR__.'/../Fixtures/Mcp/aborted-stream.php']);
        $process->mustRun();

        expect(json_decode($process->getOutput(), true))->toBe([
            ['type' => 'query', 'route' => null],
            ['type' => 'request', 'route' => '/mcp → streaming-tool'],
            ['type' => 'request_counts', 'route' => '/mcp → streaming-tool'],
        ]);
    });

    it('is recorded once when the answer is never sent', function (Closure $end) {
        $response = app(Kernel::class)->handle($this->request);
        $end($this, $response);
        ($this->streamed)($response);

        expect($this->recordedRequest()[0]['route'])->toBe('/mcp → streaming-tool');
    })->with([
        'the app terminates' => [fn () => fn ($test, $response) => app(Kernel::class)->terminate($test->request, $response)],
        'an Octane worker gets its next request' => [fn () => fn () => event(new RequestReceived(app(), app(), Request::create('/next')))],
    ]);
});

describe('recorded as an ordinary request', function () {
    it('when the switch is off, a stream untouched', function () {
        if (! class_exists(Registrar::class)) {
            $this->markTestSkipped('laravel/mcp is not installed.');
        }

        $this->withConfig(['lumberjack.requests.mcp' => false]);
        Mcp::web('/mcp', DemoServer::class);

        $this->mcpCall('tools/call', ['name' => 'streaming-tool']);
        $this->mcpCall('tools/call', ['name' => 'failing-tool']);

        expect(array_column($this->sentEvents('request'), 'route'))->toBe(['/mcp', '/mcp'])
            ->and($this->sentEvents('request')[0])->not->toHaveKeys(['kind', 'context']);
    });

    // Also runs in CI's job without laravel/mcp.
    it('when the route is not laravel/mcp\'s, whatever the client sends', function () {
        Route::post('/mcp', fn () => response()->json(['jsonrpc' => '2.0', 'id' => 1, 'result' => ['isError' => true]]));

        $this->mcpCall('tools/call', ['name' => 'made-up'])->assertOk();
        app(Recorder::class)->flush();

        expect($this->sentEvents('request')[0])->toMatchArray(['route' => '/mcp', 'status' => 200])->not->toHaveKeys(['kind', 'context']);
    });
});
