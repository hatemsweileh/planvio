<?php

declare(strict_types=1);

namespace App\Http\Controllers\Mcp;

use App\Http\Middleware\ApiWorkspace;
use App\Mcp\McpServer;
use App\Models\User;
use App\Support\Version;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The remote MCP endpoint external assistants connect to.
 *
 * GET is a description a person can open in a browser. POST is the protocol.
 * Both sit on `/api/mcp` so they inherit the install gate and the JSON error
 * handling of the API, and so a session cookie is never required.
 */
final class McpController
{
    public function __invoke(Request $request, McpServer $server): Response
    {
        $user = $request->user();

        abort_unless($user instanceof User, Response::HTTP_UNAUTHORIZED);

        return $server->handle($request, $user);
    }

    public function show(): JsonResponse
    {
        return response()->json([
            'name' => 'planvio',
            'protocol' => 'mcp',
            'protocolVersion' => McpServer::PROTOCOL,
            'transport' => 'streamable-http',
            'version' => Version::app(),
            'endpoint' => url('/api/mcp'),
            'authentication' => 'Authorization: Bearer <token>',
            'workspace' => ApiWorkspace::HEADER.' header, or ?workspace=<slug>',
        ]);
    }
}
