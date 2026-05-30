<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\InsightService;
use App\Services\NotificationService;
use Illuminate\Bus\Batchable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;

class GenerateMonthlyInsights implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 3;
    public array $backoff = [30, 120];
    public int $timeout = 120;

    /**
     * Two modes:
     * - Pass a user_id to process a single user (used in batching)
     * - Pass null to dispatch batch jobs for ALL users (used by scheduler)
     */
    public function __construct(
        private ?int $userId = null
    ) {}

    // -----------------------------------------------
    // HANDLE
    // -----------------------------------------------

    public function handle(
        InsightService $insightService,
        NotificationService $notificationService,
    ): void {
        // -----------------------------------------------
        // BATCH MODE — dispatch one job per user
        // Called by the scheduler (no userId passed)
        // -----------------------------------------------
        if ($this->userId === null) {
            $this->dispatchForAllUsers();
            return;
        }

        // -----------------------------------------------
        // SINGLE USER MODE
        // -----------------------------------------------
        if ($this->batch()?->cancelled()) {
            Log::info("GenerateMonthlyInsights batch cancelled — skipping user {$this->userId}");
            return;
        }

        $user = User::find($this->userId);

        if (!$user) {
            Log::warning("GenerateMonthlyInsights — user {$this->userId} not found. Skipping.");
            return;
        }

        Log::info("GenerateMonthlyInsights — generating for user {$user->id}");

        try {
            $insightService->generateForUser($user);

            // Notify user that their monthly insights are ready
            $notificationService->createInApp($user, [
                'title'   => '📊 Your Monthly Insights Are Ready',
                'message' => 'Your spending summary and insights for ' .
                             now()->format('F Y') . ' are ready. Tap to view.',
                'type'    => 'system',
            ]);

            Log::info("GenerateMonthlyInsights — completed for user {$user->id}");

        } catch (\Exception $e) {
            Log::error("GenerateMonthlyInsights — failed for user {$user->id}: " . $e->getMessage());
            throw $e; // Re-throw so the job retries
        }
    }

    // -----------------------------------------------
    // DISPATCH A BATCH JOB FOR EVERY ACTIVE USER
    // Chunks users to avoid memory issues
    // -----------------------------------------------

    private function dispatchForAllUsers(): void
    {
        $period = now()->format('F Y');

        Log::info("GenerateMonthlyInsights — dispatching batch for all users. Period: {$period}");

        $jobs = [];

        // Chunk through users to avoid loading all into memory
        User::where('is_active', true)
            ->select('id')
            ->chunk(100, function ($users) use (&$jobs) {
                foreach ($users as $user) {
                    $jobs[] = new self($user->id);
                }
            });

        if (empty($jobs)) {
            Log::info("GenerateMonthlyInsights — no active users found.");
            return;
        }

        // Dispatch as a batch — Horizon will track progress
        Bus::batch($jobs)
            ->name("Monthly Insights — {$period}")
            ->allowFailures()  // One user failing doesn't stop others
            ->onQueue('insights')
            ->dispatch();

        Log::info("GenerateMonthlyInsights — batch dispatched", [
            'total_jobs' => count($jobs),
            'period'     => $period,
        ]);
    }

    // -----------------------------------------------
    // FAILED
    // -----------------------------------------------

    public function failed(\Throwable $exception): void
    {
        Log::error("GenerateMonthlyInsights permanently failed", [
            'user_id' => $this->userId,
            'error'   => $exception->getMessage(),
        ]);
    }
}