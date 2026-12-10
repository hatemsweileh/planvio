<?php

declare(strict_types=1);

namespace Tests\Feature\Ai;

use App\Ai\Automations\StartsAgentRuns;
use App\Ai\Queue\AiQueueDrain;
use App\Enums\AiMode;
use App\Enums\AiRunStatus;
use App\Jobs\Ai\RunAgentJob;
use App\Models\AiProvider;
use App\Models\AiRun;
use App\Models\AiSetting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A queued AI run has to leave the queue. The product's one cron is schedule:run,
 * and the job sits on the ai queue, so the scheduler has to drain it or the
 * provider is never called.
 */
final class AiQueueDrainTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_scheduler_drains_the_ai_queue_every_minute(): void
    {
        $drain = null;

        foreach (app(Schedule::class)->events() as $event) {
            if (str_contains((string) $event->command, 'queue:work')) {
                $drain = $event;
            }
        }

        $this->assertNotNull($drain);
        $this->assertSame('* * * * *', $drain->expression);
        $this->assertStringContainsString('queue:work database', (string) $drain->command);
        $this->assertStringContainsString('--queue=default,ai', (string) $drain->command);
        $this->assertStringContainsString('--stop-when-empty', (string) $drain->command);
    }

    #[Test]
    public function draining_the_queue_sends_the_provider_request(): void
    {
        config(['ai.enabled' => true]);

        $workspace = $this->makeWorkspace(['timezone' => 'UTC']);
        $actor = $this->makeMember($workspace);
        $provider = AiProvider::factory()->active()->create([
            'base_url' => 'https://api.openai.com/v1',
            'model' => 'gpt-4o-mini',
        ]);

        AiSetting::factory()->create([
            'workspace_id' => $workspace->id,
            'is_enabled' => true,
            'ai_provider_id' => $provider->id,
            'default_mode' => AiMode::Assistant,
        ]);

        $run = AiRun::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $actor->id,
            'trigger' => 'chat',
            'mode' => AiMode::Assistant,
            'status' => AiRunStatus::Queued,
            'objective' => 'What is overdue?',
        ]);

        Http::fake([
            'api.openai.com/*' => Http::response([
                'id' => 'chatcmpl-test',
                'object' => 'chat.completion',
                'model' => 'gpt-4o-mini',
                'choices' => [[
                    'index' => 0,
                    'message' => ['role' => 'assistant', 'content' => 'Nothing is overdue.'],
                    'finish_reason' => 'stop',
                ]],
                'usage' => ['prompt_tokens' => 20, 'completion_tokens' => 5],
            ]),
        ]);

        $this->app->make(StartsAgentRuns::class)->start($run);

        $this->assertSame(0, AiQueueDrain::once());
        $this->assertNotEmpty(Http::recorded());

        $finished = $run->fresh();
        $this->assertInstanceOf(AiRun::class, $finished);
        $this->assertNotSame(AiRunStatus::Queued, $finished->status);
        $this->assertSame(AiRunStatus::Succeeded, $finished->status);
    }

    #[Test]
    public function an_ai_job_is_allowed_longer_than_the_worker_default(): void
    {
        $job = new RunAgentJob(1, 'hello');

        $this->assertGreaterThan(60, $job->timeout);
    }
}
