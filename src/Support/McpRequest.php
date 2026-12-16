<?php

declare(strict_types=1);

namespace ExeQue\Lumberjack\Support;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use ReflectionFunction;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

/**
 * What a call to a laravel/mcp server was: the method, the tool or prompt and whether it
 * failed, read from the JSON-RPC message and its answer. Never the arguments, the result,
 * an error's text or a resource's URI, which can hold values.
 *
 * The client writes the message, so a name counts only once the answer proves the server
 * has it: a tool or prompt is looked up before it runs, and an unknown one is an error.
 */
final class McpRequest
{
    /** The methods told apart; a client can make up any other. */
    public const array METHODS = [
        'initialize', 'ping', 'server/discover', 'completion/complete', 'logging/setLevel', 'subscriptions/listen',
        'tools/list', 'tools/call', 'prompts/list', 'prompts/get',
        'resources/list', 'resources/read', 'resources/templates/list',
        'skills/list', 'skills/get',
    ];

    /** An answer longer than this (bytes) is not decoded, which could take many times its size in memory. */
    public const int MAX_DECODED = 262_144;

    /**
     * On every laravel/mcp web server's route and no other. The package's own register of its
     * servers is empty once the app's routes are cached.
     */
    private const string MIDDLEWARE = 'Laravel\\Mcp\\Server\\Middleware\\ReorderJsonAccept';

    /** Makes the routes of an MCP server. */
    private const string REGISTRAR = 'Laravel\\Mcp\\Server\\Registrar';

    /** What the server answers with; any other status comes from middleware before it. */
    private const array STATUSES = [200, 202, 400, 404, 500];

    public static function served(Request $request): bool
    {
        $route = $request->route();

        return $route instanceof Route && $request->isMethod('POST') && self::marked($route);
    }

    /**
     * The address of any request. An MCP server's can hold the caller's key, in its path or
     * its query string, so that one is sent as its route.
     */
    public static function url(Request $request): string
    {
        $route = $request->route();
        $path = $route instanceof Route && self::addresses($route) ? '/'.ltrim($route->uri(), '/') : null;

        try {
            return $path === null ? $request->fullUrl() : $request->getSchemeAndHttpHost().$path;
        } catch (Throwable) {
            return $path ?? '/'.ltrim($request->path(), '/');
        }
    }

    /**
     * Whether the route is an MCP server's, or one of the closures laravel/mcp's register answers
     * GET and DELETE with on the same address. Cached routes hold a closure serialized, with the
     * class it was made in.
     */
    private static function addresses(Route $route): bool
    {
        if (self::marked($route)) {
            return true;
        }

        $action = $route->getAction('uses');

        return match (true) {
            $action instanceof Closure => (new ReflectionFunction($action))->getClosureScopeClass()?->getName() === self::REGISTRAR,
            is_string($action) => str_contains($action, 's:5:"scope";'.serialize(self::REGISTRAR)),
            default => false,
        };
    }

    private static function marked(Route $route): bool
    {
        return in_array(self::MIDDLEWARE, $route->middleware(), true);
    }

    /**
     * Null when the server did not answer the message: middleware refused it, or it was no JSON-RPC.
     *
     * @return array{route: string, context: array{method: string|null, name: string|null, failed: bool|null}}|null
     */
    public static function describe(Request $request, Response $response, string $route): ?array
    {
        if (! self::served($request) || ! in_array($response->getStatusCode(), self::STATUSES, true)) {
            return null;
        }

        // Accepted without an answer, before the method was looked at.
        if ($response->getStatusCode() === 202) {
            return ['route' => $route.' → (notification)', 'context' => ['method' => null, 'name' => null, 'failed' => null]];
        }

        $answer = self::answer($response);

        if ($answer === null) {
            return null;
        }

        $message = $request->json()->all();
        $method = in_array($message['method'] ?? null, self::METHODS, true) ? $message['method'] : null;
        $name = $answer['ran'] && in_array($method, ['tools/call', 'prompts/get'], true) ? ($message['params']['name'] ?? null) : null;
        $name = is_string($name) && $name !== '' ? $name : null;

        return [
            'route' => $route.' → '.match (true) {
                $method === null => '(other)',
                $name === null => "({$method})",
                $method === 'tools/call' => $name,
                default => "({$method}) {$name}",
            },
            'context' => ['method' => $method, 'name' => $name, 'failed' => $answer['failed']],
        ];
    }

    /**
     * Whether what was called ran (the answer is a result, not an error), and whether it
     * failed: unknown for a stream, which is never read, and for a long answer.
     *
     * @return array{ran: bool, failed: bool|null}|null
     */
    private static function answer(Response $response): ?array
    {
        if ($response instanceof StreamedResponse) {
            return ['ran' => true, 'failed' => null];
        }

        $content = (string) $response->getContent();

        if (strlen($content) > self::MAX_DECODED) {
            // As laravel/mcp writes it. An error that long repeats what the client sent.
            return preg_match('/\A\{"jsonrpc":"2\.0","id":(?:-?\d+|"(?:[^"\\\\]|\\\\.){0,255}"),"result":/', substr($content, 0, 2048)) === 1
                ? ['ran' => true, 'failed' => null]
                : null;
        }

        $answer = json_decode($content, true);

        return match (true) {
            ! is_array($answer) || ! isset($answer['jsonrpc']) => null,
            isset($answer['error']) => ['ran' => false, 'failed' => true],
            isset($answer['result']) => ['ran' => true, 'failed' => ($answer['result']['isError'] ?? false) === true],
            default => null,
        };
    }
}
