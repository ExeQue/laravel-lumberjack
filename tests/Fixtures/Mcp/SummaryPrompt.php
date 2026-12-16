<?php

declare(strict_types=1);

namespace Tests\Fixtures\Mcp;

use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Prompt;

class SummaryPrompt extends Prompt
{
    protected string $name = 'summary';

    public function handle(): Response
    {
        return Response::text('Summarize.');
    }
}
