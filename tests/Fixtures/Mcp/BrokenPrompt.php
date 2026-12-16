<?php

declare(strict_types=1);

namespace Tests\Fixtures\Mcp;

use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Prompt;
use RuntimeException;

class BrokenPrompt extends Prompt
{
    protected string $name = 'broken';

    public function handle(): Response
    {
        throw new RuntimeException('The prompt broke');
    }
}
