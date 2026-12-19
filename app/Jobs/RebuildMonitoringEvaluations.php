<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Services\Monitoring\MonitoringEvaluationStore;
use App\Services\Monitoring\MonitoringEvaluator;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Throwable;

#[Tries(3)]
#[Timeout(3600)]
final class RebuildMonitoringEvaluations implements ShouldQueue
{
    use Queueable;

    public function handle(MonitoringEvaluationStore $evaluationStore, MonitoringEvaluator $evaluator): void
    {
        $evaluationStore->rebuild($evaluator);
    }

    public function failed(Throwable $exception): void
    {
        app(MonitoringEvaluationStore::class)->releaseQueuedJob();
    }
}
