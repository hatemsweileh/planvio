<?php

declare(strict_types=1);

namespace App\Ai\Queue;

use Illuminate\Support\Facades\Artisan;
use Throwable;

/**
 * Sends the AI request that was written to the queue.
 *
 * Planvio documents one cron line, `schedule:run`. The agent job is stored on the
 * `ai` queue, and nothing in that cron used to read it, so a run stayed `queued`
 * and the provider was never called. Two drains close that gap:
 *
 *   - the scheduler runs `queue:work` every minute, which is what mail, webhooks
 *     and automations also need;
 *   - the web request that queued a run drains one `ai` job after the response
 *     has been sent, so a person does not wait for the next minute.
 *
 * The kick is skipped in tests and on the sync driver, where the job has already
 * run, and it is skipped in console, where the scheduler drain would otherwise
 * start a worker from inside a worker.
 */
final class AiQueueDrain
{
    public static function connection(): string
    {
        $connection = config('ai.queue.connection', 'database');

        return is_string($connection) && $connection !== '' ? $connection : 'database';
    }

    public static function name(): string
    {
        $name = config('ai.queue.name', 'ai');

        return is_string($name) && $name !== '' ? $name : 'ai';
    }

    /**
     * Register a one-job drain to run after this HTTP response is flushed.
     */
    public static function kickAfterResponse(): void
    {
        if (app()->runningUnitTests() || app()->runningInConsole()) {
            return;
        }

        if (self::connection() === 'sync') {
            return;
        }

        static $armed = false;

        if ($armed) {
            return;
        }

        $armed = true;

        app()->terminating(static function (): void {
            try {
                self::once();
            } catch (Throwable) {
                // The minute cron drains whatever this request could not finish.
            }
        });
    }

    /**
     * Run a single AI job, if one is waiting. Returns the worker's exit code.
     */
    public static function once(): int
    {
        $seconds = config('ai.limits.max_run_seconds');
        $limit = (is_int($seconds) && $seconds > 0 ? $seconds : 180) + 30;

        if (function_exists('set_time_limit')) {
            set_time_limit($limit);
        }

        return Artisan::call('queue:work', [
            'connection' => self::connection(),
            '--queue' => self::name(),
            '--once' => true,
            '--stop-when-empty' => true,
            '--tries' => max(1, (int) config('ai.queue.tries', 2)),
        ]);
    }
}
