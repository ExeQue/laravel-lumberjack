<?php

declare(strict_types=1);

namespace Tests\Fixtures\Mcp;

use Illuminate\Support\Facades\DB;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Tool;

class GetTimeline extends Tool
{
    protected string $name = 'get-timeline';

    public function handle(Request $request): Response
    {
        DB::select('select 1');

        return Response::text(str_repeat('"isError":true secret-result ', (int) $request->get('repeat', 1)));
    }
}
