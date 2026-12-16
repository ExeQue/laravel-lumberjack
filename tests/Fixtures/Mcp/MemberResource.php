<?php

declare(strict_types=1);

namespace Tests\Fixtures\Mcp;

use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Resource;

class MemberResource extends Resource
{
    protected string $uri = 'members://secret-member';

    public function handle(): Response
    {
        return Response::text('A member.');
    }
}
