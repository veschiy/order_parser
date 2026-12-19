<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Monitoring\MonitoringEvaluationStore;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('monitoring:evaluations:rebuild')]
#[Description('Queue a complete monitoring evaluation rebuild')]
final class RebuildMonitoringEvaluations extends Command
{
    public function handle(MonitoringEvaluationStore $evaluationStore): int
    {
        $evaluationStore->markStale();
        $this->info('Monitoring evaluation rebuild requested.');

        return self::SUCCESS;
    }
}
