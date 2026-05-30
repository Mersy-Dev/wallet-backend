<?php

namespace App\Jobs;

use App\Services\SavingsService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class ProcessAutoSavings implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries   = 1;
    public int $timeout = 300;

    public function __construct(
        public readonly string $frequency,
    ) {}

    public function handle(SavingsService $savingsService): void
    {
        $results = $savingsService->processAutoSavings($this->frequency);

        Log::info("Auto-savings processed.", [
            'frequency'   => $this->frequency,
            'processed'   => $results['processed'],
            'failed'      => $results['failed'],
            'total_saved' => $results['total_saved'],
        ]);
    }
}