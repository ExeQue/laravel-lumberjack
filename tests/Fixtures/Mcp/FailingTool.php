<?php

declare(strict_types=1);

namespace Tests\Fixtures\Mcp;

use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

class FailingTool extends Tool
{
    protected string $name = 'failing-tool';

    public function handle(): Response
    {
        return Response::error('secret-error');
    }
}
