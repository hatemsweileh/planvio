<?php

declare(strict_types=1);

namespace Tests\Feature\Mcp;

use App\Enums\AiRunStatus;
use App\Enums\AiTrigger;
use App\Enums\StatusCategory;
use App\Enums\WorkspaceRole;
use App\Livewire\App\Profile\Security;
use App\Models\AiRun;
use App\Models\Project;
use App\Models\Task;
use App\Models\TaskStatus;
use App\Models\Workspace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Test;
use Tests\Feature\Api\ApiTestCase;

final class McpServerTest extends ApiTestCase
{
    use RefreshDatabase;

    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = $this->makeWorkspace(['slug' => 'acme', 'timezone' => 'UTC']);
    }

    #[Test]
    public function the_description_is_public_and_a_call_without_a_token_is_refused(): void
    {
        $this->getJson('/api/mcp')
            ->assertOk()
            ->assertJsonPath('name', 'planvio')
            ->assertJsonPath('transport', 'streamable-http');

        $this->postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
        ])->assertUnauthorized();
    }

    #[Test]
    public function initialize_and_tools_list_name_the_product_tools(): void
    {
        $owner = $this->makeMember($this->workspace, WorkspaceRole::Owner);

        $init = $this->asToken($owner, $this->workspace)->postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => ['protocolVersion' => '2025-03-26', 'capabilities' => []],
        ]);

        $init->assertOk();
        $init->assertJsonPath('result.serverInfo.name', 'planvio');
        $init->assertJsonPath('result.protocolVersion', '2025-03-26');

        $list = $this->asToken($owner, $this->workspace)->postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'id' => 2,
            'method' => 'tools/list',
        ]);

        $list->assertOk();
        $names = array_column($list->json('result.tools'), 'name');
        $this->assertContains('create_task', $names);
        $this->assertContains('delete_project', $names);
        $this->assertContains('get_workspace_overview', $names);
    }

    #[Test]
    public function a_call_reads_the_workspace_and_a_write_creates_the_task(): void
    {
        $owner = $this->makeMember($this->workspace, WorkspaceRole::Owner);
        $project = $this->board($this->workspace);

        $overview = $this->asToken($owner)->postJson('/api/mcp?workspace=acme', [
            'jsonrpc' => '2.0',
            'id' => 'read-1',
            'method' => 'tools/call',
            'params' => [
                'name' => 'get_workspace_overview',
                'arguments' => [],
            ],
        ]);

        $overview->assertOk();
        $overview->assertJsonPath('id', 'read-1');
        $overview->assertJsonPath('result.isError', false);

        $created = $this->asToken($owner, $this->workspace)->postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'id' => 3,
            'method' => 'tools/call',
            'params' => [
                'name' => 'create_task',
                'arguments' => [
                    'project_id' => (int) $project->id,
                    'title' => 'Recover the campaign timeline',
                ],
            ],
        ]);

        $created->assertOk();
        $created->assertJsonPath('result.isError', false);

        $task = Task::withoutWorkspaceScope()->first();
        $this->assertInstanceOf(Task::class, $task);
        $this->assertSame('Recover the campaign timeline', $task->title);
        $this->assertSame((int) $owner->id, (int) $task->created_by);

        $run = AiRun::withoutWorkspaceScope()->where('trigger', AiTrigger::Mcp)->latest('id')->first();
        $this->assertInstanceOf(AiRun::class, $run);
        $this->assertSame(AiRunStatus::Succeeded, $run->status);
        $this->assertSame((int) $owner->id, (int) $run->user_id);
    }

    #[Test]
    public function a_member_cannot_delete_a_project_and_the_owner_can(): void
    {
        $owner = $this->makeMember($this->workspace, WorkspaceRole::Owner);
        $member = $this->makeMember($this->workspace, WorkspaceRole::Member);
        $project = $this->makeProject($this->workspace, [], ['name' => 'Website', 'key' => 'WEB']);

        $denied = $this->asToken($member, $this->workspace)->postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'id' => 4,
            'method' => 'tools/call',
            'params' => [
                'name' => 'delete_project',
                'arguments' => ['project_id' => (int) $project->id],
            ],
        ]);

        $denied->assertOk();
        $denied->assertJsonPath('result.isError', true);
        $this->assertNull($project->fresh()?->deleted_at);

        $allowed = $this->asToken($owner, $this->workspace)->postJson('/api/mcp', [
            'jsonrpc' => '2.0',
            'id' => 5,
            'method' => 'tools/call',
            'params' => [
                'name' => 'delete_project',
                'arguments' => ['project_id' => (int) $project->id],
            ],
        ]);

        $allowed->assertOk();
        $allowed->assertJsonPath('result.isError', false);
        $this->assertNotNull($project->fresh()?->deleted_at);
    }

    #[Test]
    public function an_unknown_workspace_is_not_confirmed(): void
    {
        $owner = $this->makeMember($this->workspace, WorkspaceRole::Owner);

        $response = $this->asToken($owner)->postJson('/api/mcp?workspace=someone-else', [
            'jsonrpc' => '2.0',
            'id' => 6,
            'method' => 'tools/call',
            'params' => ['name' => 'get_workspace_overview', 'arguments' => []],
        ]);

        $response->assertOk();
        $response->assertJsonPath('error.message', 'No such workspace.');
    }

    #[Test]
    public function the_security_page_mints_a_connection_config(): void
    {
        $owner = $this->makeMember($this->workspace, WorkspaceRole::Owner);
        $this->actingInWorkspace($owner, $this->workspace);

        Livewire::test(Security::class)
            ->set('mcpClient', 'cursor')
            ->call('createMcpConnection')
            ->assertHasNoErrors()
            ->assertSee('mcpServers', false)
            ->assertSee('/api/mcp?workspace=acme', false)
            ->assertSee('Authorization', false);

        $this->assertDatabaseHas('personal_access_tokens', [
            'tokenable_id' => $owner->id,
            'name' => 'MCP — Cursor',
        ]);
    }

    private function board(Workspace $workspace): Project
    {
        $project = $this->makeProject($workspace, [], ['key' => 'WEB', 'name' => 'Marketing']);

        TaskStatus::factory()->for($project)->inCategory(StatusCategory::Todo)->asDefault()->create(['name' => 'To Do']);
        TaskStatus::factory()->for($project)->inCategory(StatusCategory::InProgress)->create(['name' => 'In Progress']);
        TaskStatus::factory()->for($project)->inCategory(StatusCategory::Done)->create(['name' => 'Done']);

        return $project->fresh() ?? $project;
    }
}
