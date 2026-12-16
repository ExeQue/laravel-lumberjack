<?php

declare(strict_types=1);

namespace Tests\Fixtures\Mcp;

use Laravel\Mcp\Server;

/** An MCP server with a tool, a prompt and a resource for every way a call can end. */
class DemoServer extends Server
{
    protected array $tools = [GetTimeline::class, FailingTool::class, ThrowingTool::class, StreamingTool::class];

    protected array $prompts = [SummaryPrompt::class, BrokenPrompt::class];

    protected array $resources = [MemberResource::class];
}
