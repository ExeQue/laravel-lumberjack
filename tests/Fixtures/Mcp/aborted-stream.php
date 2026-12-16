<?php

declare(strict_types=1);

use ExeQue\Lumberjack\LumberjackServiceProvider;
use ExeQue\LumberjackAgent\AgentClient;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Facades\Mcp;
use Laravel\Mcp\Server\McpServiceProvider;
use Orchestra\Testbench\Foundation\Application;
use Tests\Fixtures\Mcp\DemoServer;

/*
 * An app whose client hangs up while a tool streams. PHP then ends the script where it is, as
 * exit does here. Prints the type and route of what was sent.
 */

require __DIR__.'/../../../vendor/autoload.php';

$app = Application::create(
    resolvingCallback: function ($app): void {
        $app->extend(AgentClient::class, fn () => new class ('127.0.0.1', 0) extends AgentClient {
            public function send(array $payload): bool
            {
                echo json_encode(array_map(fn (array $event): array => [
                    'type' => $event['type'],
                    'route' => $event['route'] ?? $event['counts'][0]['route'] ?? null,
                ], $payload['events']));

                return true;
            }
        });
    },
    options: ['extra' => ['providers' => [McpServiceProvider::class, LumberjackServiceProvider::class]]],
);

Mcp::web('/mcp', DemoServer::class);

$response = $app->make(Kernel::class)->handle(Request::create('/mcp', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: (string) json_encode([
    'jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/call', 'params' => ['name' => 'streaming-tool'],
])));

// The tool runs a query as it streams.
DB::listen(fn () => exit);
$response->sendContent();
