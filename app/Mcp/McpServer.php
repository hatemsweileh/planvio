<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Http\Middleware\ApiWorkspace;
use App\Models\User;
use App\Models\Workspace;
use App\Models\WorkspaceMember;
use App\Support\Version;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\Response;

/**
 * Streamable HTTP MCP: one JSON-RPC message in, one JSON-RPC message out.
 *
 * Stateless on purpose. A session id would have to be stored somewhere, and a
 * client that reconnects from another network would then fail a call it is
 * allowed to make. The token and the workspace header are the whole of the
 * authority, and both travel with every request.
 */
final class McpServer
{
    public const PROTOCOL = '2025-03-26';

    public function __construct(private readonly McpToolCaller $tools) {}

    public function handle(Request $request, User $user): Response
    {
        $decoded = json_decode($request->getContent(), true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            return $this->json($this->error(null, -32700, 'Parse error'), Response::HTTP_BAD_REQUEST);
        }

        if (is_array($decoded) && array_is_list($decoded)) {
            $replies = [];

            foreach ($decoded as $message) {
                $reply = $this->dispatch($message, $request, $user);

                if ($reply !== null) {
                    $replies[] = $reply;
                }
            }

            if ($replies === []) {
                return response('', Response::HTTP_ACCEPTED);
            }

            return $this->json($replies);
        }

        $reply = $this->dispatch($decoded, $request, $user);

        if ($reply === null) {
            return response('', Response::HTTP_ACCEPTED);
        }

        return $this->json($reply);
    }

    /**
     * @return array<string, mixed>|null null when the message is a notification
     */
    private function dispatch(mixed $message, Request $request, User $user): ?array
    {
        if (! is_array($message) || ($message['jsonrpc'] ?? null) !== '2.0' || ! is_string($message['method'] ?? null)) {
            return $this->error($this->idOf($message), -32600, 'Invalid Request');
        }

        $id = $this->idOf($message);
        $method = $message['method'];
        $params = $message['params'] ?? [];

        if (! is_array($params)) {
            return $this->error($id, -32602, 'Invalid params');
        }

        $isNotification = ! array_key_exists('id', $message);

        $result = match ($method) {
            'initialize' => $this->initialize($params),
            'ping' => ['result' => (object) []],
            'tools/list' => ['result' => ['tools' => $this->tools->catalogue()]],
            'tools/call' => $this->call($request, $user, $params),
            'resources/list' => ['result' => ['resources' => []]],
            'resources/templates/list' => ['result' => ['resourceTemplates' => []]],
            'prompts/list' => ['result' => ['prompts' => []]],
            'notifications/initialized', 'notifications/cancelled' => ['notification' => true],
            default => ['error' => [-32601, 'Method not found']],
        };

        if (isset($result['notification']) || $isNotification) {
            return null;
        }

        if (isset($result['error'])) {
            return $this->error($id, $result['error'][0], $result['error'][1]);
        }

        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result['result'],
        ];
    }

    /**
     * @param array<string, mixed> $params
     * @return array{result: array<string, mixed>}
     */
    private function initialize(array $params): array
    {
        $requested = $params['protocolVersion'] ?? self::PROTOCOL;
        $version = is_string($requested) && $requested !== '' ? $requested : self::PROTOCOL;

        return ['result' => [
            'protocolVersion' => $version,
            'capabilities' => [
                'tools' => ['listChanged' => false],
            ],
            'serverInfo' => [
                'name' => 'planvio',
                'version' => Version::app(),
            ],
            'instructions' => 'You are connected to Planvio as the person who created this token. '
                .'Every tool does what that person can do in the named workspace, and nothing more. '
                .'Name the workspace with the X-Planvio-Workspace header or the workspace query parameter.',
        ]];
    }

    /**
     * @param array<string, mixed> $params
     * @return array{result: array<string, mixed>}|array{error: array{0: int, 1: string}}
     */
    private function call(Request $request, User $user, array $params): array
    {
        $name = $params['name'] ?? null;
        $arguments = $params['arguments'] ?? [];

        if (! is_string($name) || $name === '') {
            return ['error' => [-32602, 'Invalid params']];
        }

        // `{}` decodes as an empty list. That is a call with no arguments, which
        // most read tools are. A non-empty list is a JSON array, and the schema
        // wants an object.
        if (! is_array($arguments) || ($arguments !== [] && array_is_list($arguments))) {
            return ['error' => [-32602, 'Invalid params']];
        }

        $workspace = $this->workspace($request, $user);

        if (! $workspace instanceof Workspace) {
            return ['error' => [-32602, $workspace]];
        }

        /** @var array<string, mixed> $arguments */
        return ['result' => $this->tools->call($user, $workspace, $name, $arguments)];
    }

    private function workspace(Request $request, User $user): Workspace|string
    {
        if (! $user->is_active) {
            return __('This account cannot be used.');
        }

        $reference = trim((string) ($request->header(ApiWorkspace::HEADER) ?: $request->query('workspace', '')));
        $memberships = $this->memberships($user);

        if ($reference === '') {
            if ($memberships->count() === 1) {
                $only = $memberships->first();

                return $only instanceof Workspace ? $only : __('This account is not a member of a workspace.');
            }

            if ($memberships->isEmpty()) {
                return __('This account is not a member of a workspace.');
            }

            $slugs = $memberships->map(static fn (Workspace $workspace): string => (string) $workspace->slug)->implode(', ');

            return __('Send the :header header or the workspace query parameter. Workspaces: :slugs.', [
                'header' => ApiWorkspace::HEADER,
                'slugs' => $slugs,
            ]);
        }

        $workspace = ctype_digit($reference)
            ? Workspace::query()->whereKey((int) $reference)->first()
            : Workspace::query()->where('slug', $reference)->first();

        if (! $workspace instanceof Workspace || ! $memberships->contains(
            static fn (Workspace $member): bool => (int) $member->getKey() === (int) $workspace->getKey(),
        )) {
            return __('No such workspace.');
        }

        if ($workspace->is_suspended && ! $user->isPlatformAdmin()) {
            return __('This workspace has been suspended.');
        }

        return $workspace;
    }

    /**
     * @return Collection<int, Workspace>
     */
    private function memberships(User $user): Collection
    {
        $ids = WorkspaceMember::withoutWorkspaceScope()
            ->where('user_id', $user->getKey())
            ->pluck('workspace_id');

        return Workspace::query()->whereIn('id', $ids)->orderBy('slug')->get();
    }

    private function idOf(mixed $message): int|string|null
    {
        if (! is_array($message) || ! array_key_exists('id', $message)) {
            return null;
        }

        $id = $message['id'];

        return is_int($id) || is_string($id) ? $id : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function error(int|string|null $id, int $code, string $message): array
    {
        return [
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ];
    }

    /**
     * @param array<string, mixed>|list<array<string, mixed>> $body
     */
    private function json(array $body, int $status = Response::HTTP_OK): Response
    {
        return response()->json($body, $status, [
            'Content-Type' => 'application/json',
        ]);
    }
}
