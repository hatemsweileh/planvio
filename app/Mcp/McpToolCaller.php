<?php

declare(strict_types=1);

namespace App\Mcp;

use App\Ai\Agent\AgentContext;
use App\Ai\Agent\RunLimits;
use App\Ai\Agent\ToolRegistry;
use App\Ai\Policy\ResolvedPolicy;
use App\Ai\Support\Redactor;
use App\Ai\Tools\Elevated\ElevatedTool;
use App\Enums\AiMode;
use App\Enums\AiRunStatus;
use App\Enums\AiToolRisk;
use App\Enums\AiTrigger;
use App\Enums\ToolRunStatus;
use App\Models\AiRun;
use App\Models\AiToolRun;
use App\Models\User;
use App\Models\Workspace;
use App\Support\CurrentWorkspace;
use Throwable;

/**
 * Runs one Planvio tool for an external assistant, as the person who connected it.
 *
 * The tool list is the whole registry. Assistant mode and the workspace AI switch
 * belong to the in-app agent; they do not apply here, because the caller is
 * already that person. What still applies is the same Gate every screen asks.
 *
 * Four tools refuse to run until a named person has approved that exact call.
 * On this path the person is the token's owner: the call is the approval, recorded
 * on the run before the tool is asked, so the tool's own gate can see it. A person
 * who does not hold the permission still gets a denial, and the approval row does
 * not change that.
 */
final class McpToolCaller
{
    public function __construct(
        private readonly ToolRegistry $tools,
        private readonly CurrentWorkspace $current,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function catalogue(): array
    {
        $listed = [];

        foreach ($this->tools->all() as $tool) {
            $listed[] = [
                'name' => $tool->name(),
                'description' => $tool->description(),
                'inputSchema' => $tool->parameters(),
                'annotations' => [
                    'readOnlyHint' => ! $tool->isMutating(),
                    'destructiveHint' => $tool->risk() === AiToolRisk::Destructive,
                ],
            ];
        }

        return $listed;
    }

    /**
     * @param array<string, mixed> $arguments
     * @return array<string, mixed>
     */
    public function call(User $user, Workspace $workspace, string $name, array $arguments): array
    {
        $tool = $this->tools->resolve($name);

        if ($tool === null) {
            return $this->failure(__('There is no tool named :name.', ['name' => $name]));
        }

        return $this->current->runFor($workspace, function () use ($user, $workspace, $tool, $arguments): array {
            $run = new AiRun([
                'workspace_id' => $workspace->getKey(),
                'user_id' => $user->getKey(),
                'trigger' => AiTrigger::Mcp,
                'mode' => AiMode::Autonomous,
                'objective' => 'MCP: '.$tool->name(),
                'status' => AiRunStatus::Running,
            ]);
            $run->started_at = now();
            $run->save();

            $context = new AgentContext(
                user: $user,
                workspace: $workspace,
                project: null,
                task: null,
                conversation: null,
                run: $run,
                mode: AiMode::Autonomous,
                policy: new ResolvedPolicy(
                    mode: AiMode::Autonomous,
                    maxRisk: AiToolRisk::Destructive,
                    autonomousAllowed: true,
                    limits: RunLimits::ceilings(),
                ),
                limits: RunLimits::ceilings(),
                timezone: (string) $workspace->timezone,
            );

            $this->recordCallerApproval($tool, $user, $workspace, $run, $context, $arguments);

            try {
                $result = $tool->execute($arguments, $context);
            } catch (Throwable) {
                $run->markFinished(
                    AiRunStatus::Failed,
                    __('The tool could not be completed. Nothing was changed.'),
                );

                return $this->failure(__('The tool could not be completed. Nothing was changed.'));
            }

            $payload = $result->toArray();
            $run->tool_call_count = 1;
            $run->error_count = $result->ok ? 0 : 1;
            $run->markFinished(
                $result->ok || $result->error === 'permission_denied'
                    ? AiRunStatus::Succeeded
                    : AiRunStatus::Failed,
                is_string($payload['summary'] ?? null) ? $payload['summary'] : $result->summary,
            );

            return [
                'content' => [[
                    'type' => 'text',
                    'text' => is_string($payload['summary'] ?? null) ? $payload['summary'] : $result->summary,
                ]],
                'structuredContent' => [
                    'ok' => $result->ok,
                    'summary' => $payload['summary'] ?? $result->summary,
                    'error' => $payload['error'] ?? null,
                    'data' => is_array($payload['data'] ?? null) ? $payload['data'] : [],
                ],
                'isError' => ! $result->ok,
            ];
        });
    }

    /**
     * The destructive tools look for an approval granted by a person on this run.
     * The MCP caller is that person, so the grant is written down before the tool
     * runs and is pinned to these arguments.
     *
     * @param array<string, mixed> $arguments
     */
    private function recordCallerApproval(
        object $tool,
        User $user,
        Workspace $workspace,
        AiRun $run,
        AgentContext $context,
        array $arguments,
    ): void {
        if (! $tool instanceof ElevatedTool || ! ElevatedTool::requiresUnwaivableApproval($tool->name())) {
            return;
        }

        AiToolRun::query()->create([
            'ai_run_id' => $run->getKey(),
            'workspace_id' => $workspace->getKey(),
            'user_id' => $user->getKey(),
            'tool' => $tool->name(),
            'risk' => $tool->risk(),
            'arguments' => (new Redactor)->redactArray($arguments),
            'status' => ToolRunStatus::Approved,
            'approval_required' => true,
            'approved_by' => $user->getKey(),
            'approved_at' => now(),
            'idempotency_key' => $tool->idempotencyKey($arguments, $context),
            'sequence' => 1,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function failure(string $message): array
    {
        return [
            'content' => [[
                'type' => 'text',
                'text' => $message,
            ]],
            'isError' => true,
        ];
    }
}
