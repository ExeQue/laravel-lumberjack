<?php

declare(strict_types=1);

namespace Tests\Fixtures\Mcp;

use Generator;
use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

class StreamingTool extends Tool
{
    protected string $name = 'streaming-tool';

    /** @return Generator<Response> */
    public function handle(): Generator
    {
        usleep(30_000);
        DB::select('select 2');

        yield Response::text('secret-result');
    }
}
