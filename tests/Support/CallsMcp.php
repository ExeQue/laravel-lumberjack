<?php

declare(strict_types=1);

namespace Tests\Support;

use ExeQue\Lumberjack\Recorder;
use Illuminate\Testing\TestResponse;

/**
 * JSON-RPC messages to an MCP server over HTTP, and what was recorded of them.
 */
trait CallsMcp
{
    /**
     * @param  array<string, mixed>  $params
     * @param  array<string, string>  $headers
     */
    protected function mcpCall(string $method, array $params = [], string $uri = '/mcp', array $headers = []): TestResponse
    {
        return $this->postJson($uri, ['jsonrpc' => '2.0', 'id' => 1, 'method' => $method, 'params' => (object) $params], $headers);
    }

    /**
     * The one request recorded, with its row in the counts.
     *
     * @return array{array<string, mixed>, array<string, mixed>}
     */
    protected function recordedRequest(): array
    {
        app(Recorder::class)->flush();
        $requests = $this->sentEvents('request');
        $counts = array_merge(...array_column($this->sentEvents('request_counts'), 'counts'));

        expect($requests)->toHaveCount(1)->and($counts)->toHaveCount(1);

        return [$requests[0], $counts[0]];
    }
}
