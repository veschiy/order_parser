<?php

declare(strict_types=1);

namespace App\Services\Monitoring;

use App\Exceptions\MonitoringEvaluationException;
use App\Models\MonitoringRecord;
use App\Services\PaginationResponse;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;

final readonly class MonitoringQueryService
{
    public function __construct(private MonitoringEvaluationStore $evaluationStore) {}

    /**
     * @param  list<string>  $filters
     * @return array{query: Builder<MonitoringRecord>, scoreFilter: int[]|null, matchesFilter: array{decreeDisplays: list<string>, hasNoMatches: bool}}
     */
    public function buildFilteredQuery(string $search, array $filters = [], ?string $sort = null, string $direction = 'asc'): array
    {
        $query = MonitoringRecord::query();

        if ($search !== '') {
            $pattern = '%'.mb_strtolower($search, 'UTF-8').'%';
            $query->where(function (Builder $builder) use ($pattern): void {
                $builder
                    ->whereRaw('mb_lower(full_name) like ?', [$pattern])
                    ->orWhereRaw("mb_lower(coalesce(tax_id, '')) like ?", [$pattern])
                    ->orWhereRaw("mb_lower(coalesce(award, '')) like ?", [$pattern])
                    ->orWhereRaw("mb_lower(coalesce(sheet, '')) like ?", [$pattern]);
            });
        }

        $scoreFilter = null;
        $matchesFilter = ['decreeDisplays' => [], 'hasNoMatches' => false];

        foreach ($filters as $filter) {
            $parts = explode(':', $filter, 2);
            if (count($parts) !== 2) {
                continue;
            }

            $column = $parts[0];
            $values = $parts[1] === '' ? [] : explode(',', $parts[1]);

            if ($column === 'score') {
                [, $scoreFilter] = $this->applyScoreFilter($query, $values);

                continue;
            }

            if ($column === 'matches') {
                $matchesFilter['hasNoMatches'] = in_array('__empty__', $values, true);
                $matchesFilter['decreeDisplays'] = array_values(array_filter($values, static fn (string $value): bool => $value !== '__empty__'));

                continue;
            }

            if (in_array($column, ['sheet', 'rank', 'full_name', 'submission_date', 'award'], true)) {
                $this->applyColumnFilter($query, $column, $values);
            }
        }

        $this->applySorting($query, $sort, $direction);

        return ['query' => $query, 'scoreFilter' => $scoreFilter, 'matchesFilter' => $matchesFilter];
    }

    /**
     * @param  list<string>  $filters
     * @return array{data: list<array<string, mixed>>, pagination: array<string, mixed>, totalCount: int, distinctMatches: list<string>, evaluationsPending: bool}
     */
    public function indexData(string $search, array $filters, ?string $sort, string $direction, int $page, int $perPage): array
    {
        $this->evaluationStore->ensureRebuildQueued();
        $generation = $this->evaluationStore->generation();
        ['query' => $query, 'scoreFilter' => $scoreFilter, 'matchesFilter' => $matchesFilter] = $this->buildFilteredQuery($search, $filters, $sort, $direction);
        $decreeDisplays = $this->buildDecreeDisplays($query, $generation);

        $query->leftJoin('monitoring_evaluations as evaluation', function (JoinClause $join) use ($generation): void {
            $join->on('evaluation.monitoring_record_id', '=', 'monitoring_records.id')
                ->where('evaluation.generation', '=', $generation);
        })->select('monitoring_records.*', 'evaluation.score as evaluation_score');

        if ($scoreFilter !== null) {
            $query->whereIn('evaluation.score', $scoreFilter);
        }

        $this->applyPersistedMatchesFilter($query, $matchesFilter, $generation);
        $this->applyEvaluationSorting($query, $sort, $direction, $generation);

        $records = $query->paginate(
            $perPage,
            ['monitoring_records.*', 'evaluation.score as evaluation_score'],
            'page',
            $page,
        );
        $recordIds = array_map(static fn (MonitoringRecord $record): int => (int) $record->id, $records->items());
        $matchesByRecord = $recordIds === []
            ? collect()
            : DB::table('monitoring_evaluation_matches')
                ->where('generation', $generation)
                ->whereIn('monitoring_record_id', $recordIds)
                ->orderBy('id')
                ->get()
                ->groupBy('monitoring_record_id');

        $data = [];
        foreach ($records->items() as $record) {
            $evaluationScore = filter_var($record->getAttribute('evaluation_score'), FILTER_VALIDATE_INT);
            $evaluationPending = $evaluationScore === false;
            $matches = $matchesByRecord->get($record->id, collect());
            $matchData = $matches->map(fn (stdClass $match): array => $this->matchToArray($match))->all();
            $decrees = $matches->map(fn (stdClass $match): string => $this->stringValue($match->decree_display))->all();
            $matchesSummary = $decrees === [] ? 'Не знайдено' : implode(', ', $decrees);
            if ($evaluationPending) {
                $matchesSummary = 'Оцінювання очікує на обробку';
            }

            $data[] = [
                'id' => $record->id,
                'sheet' => $record->sheet ?? '',
                'full_name' => $record->full_name,
                'submission_date' => $record->submission_date?->format('Y-m-d') ?? '',
                'submission_date_display' => $record->submission_date?->format('d.m.Y') ?? '—',
                'award' => $record->award ?? '',
                'rank' => $record->rank ?? '',
                'score' => $evaluationPending ? 0 : $evaluationScore,
                'evaluation_pending' => $evaluationPending,
                'matches' => $matchData,
                'matchesSummary' => $matchesSummary,
            ];
        }

        return [
            'data' => $data,
            'pagination' => PaginationResponse::fromValues($page, $records->total(), $perPage),
            'totalCount' => MonitoringRecord::query()->count(),
            'distinctMatches' => $decreeDisplays,
            'evaluationsPending' => $this->evaluationStore->hasPendingEvaluations(),
        ];
    }

    /**
     * Return distinct values for a filter dropdown.
     *
     * @return list<string>
     */
    public function distinctValues(?string $column, string $search): array
    {
        $formatValue = static function (mixed $value): string {
            if ($value instanceof Carbon) {
                return $value->format('Y-m-d');
            }

            if (is_string($value) || is_int($value)) {
                return (string) $value;
            }

            return '';
        };

        $allowedColumns = ['sheet', 'rank', 'full_name', 'submission_date', 'award'];
        $values = [];

        if ($column === 'score') {
            $values = ['0', '1', '2', '3', '4', '__empty__'];
        } elseif ($column === 'matches') {
            $this->evaluationStore->ensureRebuildQueued();
            $generation = $this->evaluationStore->generation();
            ['query' => $query] = $this->buildFilteredQuery($search);

            $values = $this->buildDecreeDisplays($query, $generation);
        } elseif (in_array($column, $allowedColumns, true)) {
            ['query' => $query] = $this->buildFilteredQuery($search);
            /** @var list<string> $values */
            $values = $query->distinct()->pluck($column)->filter()
                ->map($formatValue)
                ->sort()->values()->toArray();
            $values[] = '__empty__';
        }

        return $values;
    }

    /**
     * @param  Builder<MonitoringRecord>  $query
     * @param  list<string>  $values
     * @return array{Builder<MonitoringRecord>, int[]|null}
     */
    private function applyScoreFilter(Builder $query, array $values): array
    {
        if ($values === [] || $values === ['']) {
            $query->whereRaw('1 = 0');

            return [$query, null];
        }

        return [$query, array_map(intval(...), $values)];
    }

    /**
     * @param  Builder<MonitoringRecord>  $query
     * @param  array{decreeDisplays: list<string>, hasNoMatches: bool}  $matchesFilter
     */
    private function applyPersistedMatchesFilter(Builder $query, array $matchesFilter, int $generation): void
    {
        $decreeDisplays = $matchesFilter['decreeDisplays'];

        if ($matchesFilter['hasNoMatches']) {
            $query->where(function (Builder $builder) use ($decreeDisplays, $generation): void {
                $builder->whereNotExists($this->matchExistsQuery($generation));

                if ($decreeDisplays !== []) {
                    $builder->orWhereExists($this->matchExistsQuery($generation, $decreeDisplays));
                }
            });

            return;
        }

        if ($decreeDisplays !== []) {
            $query->whereExists($this->matchExistsQuery($generation, $decreeDisplays));
        }
    }

    /**
     * @param  list<string>  $decreeDisplays
     */
    private function matchExistsQuery(int $generation, array $decreeDisplays = []): Closure
    {
        return static function (QueryBuilder $query) use ($generation, $decreeDisplays): void {
            $query->selectRaw('1')
                ->from('monitoring_evaluation_matches as evaluation_match')
                ->whereColumn('evaluation_match.monitoring_record_id', 'monitoring_records.id')
                ->where('evaluation_match.generation', $generation);

            if ($decreeDisplays !== []) {
                $query->whereIn('evaluation_match.decree_display', $decreeDisplays);
            }
        };
    }

    /**
     * @param  Builder<MonitoringRecord>  $query
     * @return list<string>
     */
    private function buildDecreeDisplays(Builder $query, int $generation): array
    {
        $matchingRecordIds = (clone $query)
            ->reorder()
            ->select('monitoring_records.id');
        $decreeDisplays = array_values(array_map(
            $this->stringValue(...),
            DB::table('monitoring_evaluation_matches')
                ->where('generation', $generation)
                ->whereIn('monitoring_record_id', $matchingRecordIds)
                ->distinct()
                ->orderBy('decree_display')
                ->pluck('decree_display')
                ->all(),
        ));

        sort($decreeDisplays, SORT_NATURAL | SORT_FLAG_CASE);
        $decreeDisplays[] = '__empty__';

        return $decreeDisplays;
    }

    /**
     * @param  Builder<MonitoringRecord>  $query
     */
    private function applyEvaluationSorting(Builder $query, ?string $sort, string $direction, int $generation): void
    {
        $order = $direction === 'desc' ? 'desc' : 'asc';

        if ($sort === 'score') {
            $query->orderBy('evaluation.score', $order)->orderBy('monitoring_records.id');
        } elseif ($sort === 'matches') {
            $query->orderByRaw(
                '(select count(*) from monitoring_evaluation_matches as evaluation_match where evaluation_match.monitoring_record_id = monitoring_records.id and evaluation_match.generation = ?) '.$order,
                [$generation],
            )->orderBy('monitoring_records.id');
        }
    }

    /**
     * Apply a column filter, handling the '__empty__' sentinel for null/empty values.
     *
     * @param  Builder<MonitoringRecord>  $query
     * @param  list<string>  $values
     */
    private function applyColumnFilter(Builder $query, string $column, array $values): void
    {
        $hasEmpty = in_array('__empty__', $values, true);
        $nonEmptyValues = array_values(array_filter($values, static fn (string $value): bool => $value !== '__empty__'));

        if ($hasEmpty && $nonEmptyValues === []) {
            $query->where(function (Builder $builder) use ($column): void {
                $builder->whereNull($column)->orWhere($column, '');
            });

            return;
        }

        $query->where(function (Builder $builder) use ($column, $nonEmptyValues, $hasEmpty): void {
            $builder->whereIn($column, $nonEmptyValues);
            if ($hasEmpty) {
                $builder->orWhere(function (Builder $inner) use ($column): void {
                    $inner->whereNull($column)->orWhere($column, '');
                });
            }
        });
    }

    /**
     * @param  Builder<MonitoringRecord>  $query
     */
    private function applySorting(Builder $query, ?string $sort, string $direction): void
    {
        if ($sort === 'score' || $sort === 'matches') {
            return;
        }

        $sortableColumns = ['sheet', 'full_name', 'submission_date', 'award'];
        if ($sort !== null && in_array($sort, $sortableColumns, true)) {
            $query->orderBy($sort, $direction === 'desc' ? 'desc' : 'asc');

            return;
        }

        $query->orderBy('id');
    }

    /**
     * @return array{awardee_id: int, order_id: int, order_display: string, award: string, score: int, rankMatched: bool, awardMatched: bool, dateMatched: bool}
     */
    private function matchToArray(stdClass $match): array
    {
        $award = $match->award;
        if ($award !== null && ! is_string($award)) {
            throw new MonitoringEvaluationException('A monitoring evaluation match contains an invalid award.');
        }

        return [
            'awardee_id' => $this->integerValue($match->awardee_id),
            'order_id' => $this->integerValue($match->order_id),
            'order_display' => $this->stringValue($match->decree_display),
            'award' => $award ?? '—',
            'score' => $this->integerValue($match->score),
            'rankMatched' => $this->booleanValue($match->rank_matched),
            'awardMatched' => $this->booleanValue($match->award_matched),
            'dateMatched' => $this->booleanValue($match->date_matched),
        ];
    }

    private function integerValue(mixed $value): int
    {
        $integer = filter_var($value, FILTER_VALIDATE_INT);
        if ($integer === false) {
            throw new MonitoringEvaluationException('A monitoring evaluation match contains an invalid integer.');
        }

        return $integer;
    }

    private function booleanValue(mixed $value): bool
    {
        $boolean = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($boolean === null) {
            throw new MonitoringEvaluationException('A monitoring evaluation match contains an invalid boolean.');
        }

        return $boolean;
    }

    private function stringValue(mixed $value): string
    {
        if (! is_string($value)) {
            throw new MonitoringEvaluationException('A monitoring evaluation match contains an invalid string.');
        }

        return $value;
    }
}
