<?php

declare(strict_types=1);

namespace App\Services\Monitoring;

use App\Exceptions\MonitoringEvaluationException;
use App\Jobs\RebuildMonitoringEvaluations;
use App\Models\Awardee;
use App\Models\MonitoringRecord;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

final class MonitoringEvaluationStore
{
    private const int STATE_ID = 1;

    private const int INSERT_BATCH_SIZE = 500;

    public function markStale(): void
    {
        $shouldDispatch = DB::transaction(fn (): bool => $this->incrementGenerationAndQueue());

        if ($shouldDispatch) {
            $this->dispatchRebuild();
        }
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function saveRecord(MonitoringRecord $record, array $attributes, MonitoringEvaluator $evaluator): void
    {
        $shouldDispatch = DB::transaction(function () use ($record, $attributes, $evaluator): bool {
            $state = $this->lockedState();
            $cacheIsComplete = $this->cacheIsComplete($state);
            $generation = $this->integerValue($state->generation);

            $record->fill($attributes);
            $record->save();

            if ($cacheIsComplete) {
                $this->replaceRecordEvaluation($record, $generation, $evaluator);

                return false;
            }

            return $this->incrementGenerationAndQueue();
        });

        if ($shouldDispatch) {
            $this->dispatchRebuild();
        }
    }

    public function deleteRecord(MonitoringRecord $record): void
    {
        $shouldDispatch = DB::transaction(function () use ($record): bool {
            $state = $this->lockedState();
            $cacheIsComplete = $this->cacheIsComplete($state);

            $record->delete();

            if ($cacheIsComplete) {
                return false;
            }

            return $this->incrementGenerationAndQueue();
        });

        if ($shouldDispatch) {
            $this->dispatchRebuild();
        }
    }

    public function ensureRebuildQueued(): void
    {
        $shouldDispatch = DB::transaction(function (): bool {
            $state = $this->state();
            $generation = $this->integerValue($state->generation);
            $evaluationCount = DB::table('monitoring_evaluations')
                ->where('generation', $generation)
                ->count();

            if ($this->integerValue($state->completed_generation) === $generation
                && $evaluationCount === MonitoringRecord::query()->count()) {
                return false;
            }

            return DB::table('monitoring_evaluation_states')
                ->where('id', self::STATE_ID)
                ->where('job_queued', false)
                ->update(['job_queued' => true]) > 0;
        });

        if ($shouldDispatch) {
            $this->dispatchRebuild();
        }
    }

    public function hasPendingEvaluations(): bool
    {
        $state = $this->state();
        $generation = $this->integerValue($state->generation);

        return $this->integerValue($state->completed_generation) !== $generation
            || DB::table('monitoring_evaluations')->where('generation', $generation)->count()
                !== MonitoringRecord::query()->count();
    }

    public function generation(): int
    {
        return $this->integerValue($this->state()->generation);
    }

    public function rebuild(MonitoringEvaluator $evaluator): void
    {
        while (true) {
            $generation = $this->generation();
            $records = MonitoringRecord::query()->get();
            $evaluations = $evaluator->evaluateAll($records);

            if ($this->persistIfCurrent($generation, $evaluations)) {
                return;
            }
        }
    }

    public function releaseQueuedJob(): void
    {
        DB::table('monitoring_evaluation_states')
            ->where('id', self::STATE_ID)
            ->update(['job_queued' => false]);
    }

    /**
     * @param  Collection<int, MonitoringEvaluation>  $evaluations
     */
    private function persistIfCurrent(int $generation, Collection $evaluations): bool
    {
        return DB::transaction(function () use ($generation, $evaluations): bool {
            $state = DB::table('monitoring_evaluation_states')
                ->where('id', self::STATE_ID)
                ->lockForUpdate()
                ->first();

            if ($state === null || $this->integerValue($state->generation) !== $generation) {
                return false;
            }

            DB::table('monitoring_evaluation_matches')->delete();
            DB::table('monitoring_evaluations')->delete();

            $this->persistEvaluationRows($generation, $evaluations);

            DB::table('monitoring_evaluation_states')
                ->where('id', self::STATE_ID)
                ->update([
                    'completed_generation' => $generation,
                    'job_queued' => false,
                ]);

            return true;
        }) === true;
    }

    /**
     * @param  Collection<int, MonitoringEvaluation>  $evaluations
     */
    private function persistEvaluationRows(int $generation, Collection $evaluations): void
    {
        $evaluationRows = [];
        $matchRows = [];

        foreach ($evaluations as $evaluation) {
            $recordId = $this->modelId($evaluation->record);
            $evaluationRows[] = [
                'monitoring_record_id' => $recordId,
                'generation' => $generation,
                'score' => $evaluation->score,
            ];

            foreach ($evaluation->matches as $match) {
                $awardee = $match->awardee;
                $orderId = $this->integerValue($awardee->order_id);
                $matchRows[] = [
                    'monitoring_record_id' => $recordId,
                    'awardee_id' => $this->modelId($awardee),
                    'order_id' => $orderId,
                    'generation' => $generation,
                    'decree_display' => $awardee->order?->displayNumber() ?? 'Указ #'.$orderId,
                    'award' => is_string($awardee->award) ? $awardee->award : null,
                    'score' => $match->score,
                    'rank_matched' => $match->rankMatched,
                    'award_matched' => $match->awardMatched,
                    'date_matched' => $match->dateMatched,
                ];

                if (count($matchRows) >= self::INSERT_BATCH_SIZE) {
                    DB::table('monitoring_evaluation_matches')->insert($matchRows);
                    $matchRows = [];
                }
            }
        }

        $this->insertInBatches('monitoring_evaluations', $evaluationRows);
        $this->insertInBatches('monitoring_evaluation_matches', $matchRows);
    }

    private function replaceRecordEvaluation(MonitoringRecord $record, int $generation, MonitoringEvaluator $evaluator): void
    {
        $recordId = $this->modelId($record);
        DB::table('monitoring_evaluation_matches')->where('monitoring_record_id', $recordId)->delete();
        DB::table('monitoring_evaluations')->where('monitoring_record_id', $recordId)->delete();

        $this->persistEvaluationRows($generation, $evaluator->evaluateAll([$record]));
    }

    private function incrementGenerationAndQueue(): bool
    {
        DB::table('monitoring_evaluation_states')
            ->where('id', self::STATE_ID)
            ->increment('generation');

        return DB::table('monitoring_evaluation_states')
            ->where('id', self::STATE_ID)
            ->where('job_queued', false)
            ->update(['job_queued' => true]) > 0;
    }

    private function cacheIsComplete(stdClass $state): bool
    {
        $generation = $this->integerValue($state->generation);

        return $this->integerValue($state->completed_generation) === $generation
            && DB::table('monitoring_evaluations')->where('generation', $generation)->count()
                === MonitoringRecord::query()->count();
    }

    private function lockedState(): stdClass
    {
        $state = DB::table('monitoring_evaluation_states')
            ->where('id', self::STATE_ID)
            ->lockForUpdate()
            ->first();

        if ($state === null) {
            throw new MonitoringEvaluationException('Monitoring evaluation state has not been initialized.');
        }

        return $state;
    }

    /**
     * @param  list<array<string, int|string|bool|null>>  $rows
     */
    private function insertInBatches(string $table, array $rows): void
    {
        foreach (array_chunk($rows, self::INSERT_BATCH_SIZE) as $batch) {
            DB::table($table)->insert($batch);
        }
    }

    private function dispatchRebuild(): void
    {
        $queueConnection = config('queue.default');
        if (! is_string($queueConnection)) {
            throw new MonitoringEvaluationException('The configured queue connection must be a string.');
        }

        if ($queueConnection === 'database') {
            $queueConnection = 'monitoring';
        }

        $job = new RebuildMonitoringEvaluations;
        $job->onConnection($queueConnection);
        $job->onQueue('monitoring');

        dispatch($job);
    }

    private function state(): stdClass
    {
        $state = DB::table('monitoring_evaluation_states')
            ->where('id', self::STATE_ID)
            ->first();

        if ($state === null) {
            throw new MonitoringEvaluationException('Monitoring evaluation state has not been initialized.');
        }

        return $state;
    }

    private function modelId(MonitoringRecord|Awardee $model): int
    {
        return $this->integerValue($model->getKey());
    }

    private function integerValue(mixed $value): int
    {
        $integer = filter_var($value, FILTER_VALIDATE_INT);
        if ($integer === false) {
            throw new MonitoringEvaluationException('A monitoring evaluation value is not a valid integer.');
        }

        return $integer;
    }
}
