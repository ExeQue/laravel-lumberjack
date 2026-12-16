<?php

declare(strict_types=1);

namespace Tests\Fixtures\Mcp;

use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;
use RuntimeException;

class ThrowingTool extends Tool
{
    protected string $name = 'throwing-tool';

    public function handle(): Response
    {
        throw new RuntimeException('The tool broke');
    }
}
