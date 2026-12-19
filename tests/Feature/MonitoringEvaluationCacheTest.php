<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Jobs\RebuildMonitoringEvaluations;
use App\Models\Awardee;
use App\Models\MonitoringRecord;
use App\Models\Order;
use App\Services\Monitoring\MonitoringEvaluation;
use App\Services\Monitoring\MonitoringEvaluator;
use App\Services\Parsers\AwardsParserService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

final class MonitoringEvaluationCacheTest extends TestCase
{
    use RefreshDatabase;

    public function test_reuses_persisted_evaluations_across_filtered_pages_and_match_options(): void
    {
        $order = Order::query()->create([
            'number' => '901/2026',
            'document_url' => 'https://example.com/order-901',
            'parsed_at' => now(),
        ]);

        Awardee::query()->create([
            'order_id' => $order->id,
            'full_name' => 'Кешування Олена Петрівна',
        ]);

        MonitoringRecord::query()->create(['full_name' => 'Кешування Олена Петрівна']);
        MonitoringRecord::query()->create(['full_name' => 'Друга Особа']);

        $awardeeSelectQueries = 0;
        DB::listen(function (QueryExecuted $query) use (&$awardeeSelectQueries): void {
            $sql = strtolower(ltrim($query->sql));

            if (str_starts_with($sql, 'select') && str_contains($sql, 'awardees')) {
                $awardeeSelectQueries++;
            }
        });

        $filteredPage = $this->getJson(route('monitoring.indexJson', [
            'q' => 'Друга',
            'perPage' => 1,
        ]));
        $filteredPage->assertOk();
        $filteredPage->assertJsonPath('pagination.total', 1);
        $filteredPage->assertJsonPath('data.0.full_name', 'Друга Особа');

        $matchOptions = $this->getJson(route('monitoring.distinctJson', [
            'column' => 'matches',
            'q' => 'Кешування',
        ]));
        $matchOptions->assertOk();
        $matchOptions->assertJsonPath('values', ['№901/2026', '__empty__']);

        $secondPage = $this->getJson(route('monitoring.indexJson', [
            'page' => 2,
            'perPage' => 1,
        ]));
        $secondPage->assertOk();
        $secondPage->assertJsonPath('pagination.total', 2);
        $secondPage->assertJsonPath('data.0.full_name', 'Друга Особа');

        $this->assertSame(1, $awardeeSelectQueries);
    }

    public function test_uses_database_pagination_after_evaluations_are_warm(): void
    {
        for ($index = 1; $index <= 20; $index++) {
            MonitoringRecord::query()->create(['full_name' => 'Особа '.$index]);
        }

        $this->getJson(route('monitoring.indexJson', ['perPage' => 5]))->assertOk();

        $recordQueries = [];
        DB::listen(function (QueryExecuted $query) use (&$recordQueries): void {
            $sql = strtolower(ltrim($query->sql));

            if (str_starts_with($sql, 'select')
                && str_contains($sql, 'from "monitoring_records"')
                && ! str_contains($sql, 'count(')) {
                $recordQueries[] = $sql;
            }
        });

        $this->getJson(route('monitoring.indexJson', ['page' => 1, 'perPage' => 5]))->assertOk();

        $this->assertNotEmpty($recordQueries);
        $this->assertStringContainsString('limit 5', (string) end($recordQueries));
    }

    public function test_queues_background_rebuild_and_marks_rows_pending(): void
    {
        config(['queue.default' => 'database']);
        Queue::fake();
        MonitoringRecord::query()->create(['full_name' => 'Pending Evaluation']);

        $this->getJson(route('monitoring.indexJson'))
            ->assertOk()
            ->assertJsonPath('evaluationsPending', true)
            ->assertJsonPath('data.0.evaluation_pending', true);

        Queue::assertPushedOn('monitoring', RebuildMonitoringEvaluations::class);
    }

    public function test_evaluates_awardees_in_bounded_batches(): void
    {
        $order = Order::query()->create([
            'number' => '900/2026',
            'document_url' => 'https://example.com/order-900',
            'parsed_at' => now(),
        ]);

        $awardees = [];

        for ($index = 1; $index <= 501; $index++) {
            $awardees[] = [
                'order_id' => $order->id,
                'full_name' => $index === 501 ? 'БАКАЛА Олександра Вікторовича' : 'Особа '.$index,
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }

        Awardee::query()->insert($awardees);
        $record = MonitoringRecord::query()->create(['full_name' => 'Бакал Олександр Вікторович']);
        $awardeeQueries = [];

        DB::listen(function (QueryExecuted $query) use (&$awardeeQueries): void {
            $sql = strtolower(ltrim($query->sql));

            if (str_starts_with($sql, 'select') && str_contains($sql, 'from "awardees"')) {
                $awardeeQueries[] = $sql;
            }
        });

        $evaluations = app(MonitoringEvaluator::class)->evaluateAll([$record]);

        $this->assertCount(2, $awardeeQueries);
        $this->assertStringContainsString('limit 500', $awardeeQueries[0]);
        $evaluation = $evaluations->first();
        $this->assertInstanceOf(MonitoringEvaluation::class, $evaluation);
        $this->assertSame(1, $evaluation->score);
        $this->assertSame('БАКАЛА Олександра Вікторовича', $evaluation->matches[0]->awardee->full_name);
    }

    public function test_refreshes_cached_evaluations_after_rss_parsing_creates_an_order(): void
    {
        MonitoringRecord::query()->create(['full_name' => 'БАКАЛ Олександр Вікторович']);

        $this->getJson(route('monitoring.indexJson'))
            ->assertOk()
            ->assertJsonPath('data.0.score', 0);

        $rss = <<<'XML'
<rss version="2.0"><channel><item>
    <title>УКАЗ ПРЕЗИДЕНТА УКРАЇНИ 425/2025</title>
    <link>https://example.com/decree</link>
    <description>Про відзначення державними нагородами України</description>
    <pubDate>Tue, 10 Feb 2026 15:58:05 +0200</pubDate>
</item></channel></rss>
XML;
        $decree = <<<'HTML'
<!DOCTYPE html>
<html><head><title>Указ № 425/2025</title></head><body>
<p>Нагородити орденом «За мужність» III ступеня БАКАЛА Олександра Вікторовича – солдата.</p>
</body></html>
HTML;

        Http::fake([
            'https://example.com/rss' => Http::response($rss, 200),
            'https://example.com/decree' => Http::response($decree, 200),
        ]);

        $summary = app(AwardsParserService::class)->parseRss('https://example.com/rss');

        $this->assertSame(1, $summary['orders_created']);
        $this->assertSame(1, $summary['awardees_created']);
        $this->getJson(route('monitoring.indexJson'))
            ->assertOk()
            ->assertJsonPath('data.0.score', 1);
    }

    public function test_refreshes_only_the_cached_evaluation_for_a_changed_monitoring_record(): void
    {
        $order = Order::query()->create([
            'number' => '905/2026',
            'document_url' => 'https://example.com/order-905',
            'parsed_at' => now(),
        ]);
        $changedAwardee = Awardee::query()->create([
            'order_id' => $order->id,
            'full_name' => 'Початкове Ім’я',
        ]);
        $remainingAwardee = Awardee::query()->create([
            'order_id' => $order->id,
            'full_name' => 'Особа Для Збереження',
        ]);
        $changedRecord = MonitoringRecord::query()->create(['full_name' => 'Початкове Ім’я']);
        $remainingRecord = MonitoringRecord::query()->create(['full_name' => 'Особа Для Збереження']);

        $this->getJson(route('monitoring.indexJson'))->assertOk();
        $generation = DB::table('monitoring_evaluation_states')->value('generation');
        $this->assertIsNumeric($generation);
        $generation = (int) $generation;

        Queue::fake();

        $this->put(route('monitoring.update', ['id' => $changedRecord->id]), [
            'full_name' => 'Оновлене Ім’я',
        ])->assertRedirect(route('monitoring.index'));

        Queue::assertNothingPushed();
        $currentGeneration = DB::table('monitoring_evaluation_states')->value('generation');
        $this->assertIsNumeric($currentGeneration);
        $this->assertSame($generation, (int) $currentGeneration);
        $this->assertDatabaseHas('monitoring_evaluations', [
            'monitoring_record_id' => $changedRecord->id,
            'generation' => $generation,
            'score' => 0,
        ]);
        $this->assertDatabaseHas('monitoring_evaluations', [
            'monitoring_record_id' => $remainingRecord->id,
            'generation' => $generation,
            'score' => 1,
        ]);
        $this->assertDatabaseMissing('monitoring_evaluation_matches', [
            'monitoring_record_id' => $changedRecord->id,
            'awardee_id' => $changedAwardee->id,
        ]);
        $this->assertDatabaseHas('monitoring_evaluation_matches', [
            'monitoring_record_id' => $remainingRecord->id,
            'awardee_id' => $remainingAwardee->id,
            'generation' => $generation,
        ]);

        $this->getJson(route('monitoring.indexJson'))
            ->assertOk()
            ->assertJsonPath('evaluationsPending', false);
    }

    public function test_creating_a_monitoring_record_preserves_the_other_cached_evaluations(): void
    {
        $order = Order::query()->create([
            'number' => '906/2026',
            'document_url' => 'https://example.com/order-906',
            'parsed_at' => now(),
        ]);
        $awardee = Awardee::query()->create([
            'order_id' => $order->id,
            'full_name' => 'Особа Для Збереження',
        ]);
        $remainingRecord = MonitoringRecord::query()->create(['full_name' => 'Особа Для Збереження']);

        $this->getJson(route('monitoring.indexJson'))->assertOk();
        $generation = DB::table('monitoring_evaluation_states')->value('generation');
        $this->assertIsNumeric($generation);
        $generation = (int) $generation;

        Queue::fake();

        $this->post(route('monitoring.store'), [
            'full_name' => 'Нова Особа',
        ])->assertRedirect(route('monitoring.index'));

        Queue::assertNothingPushed();
        $currentGeneration = DB::table('monitoring_evaluation_states')->value('generation');
        $this->assertIsNumeric($currentGeneration);
        $this->assertSame($generation, (int) $currentGeneration);
        $newRecord = MonitoringRecord::query()->where('full_name', 'Нова Особа')->firstOrFail();
        $this->assertDatabaseHas('monitoring_evaluations', [
            'monitoring_record_id' => $newRecord->id,
            'generation' => $generation,
            'score' => 0,
        ]);
        $this->assertDatabaseHas('monitoring_evaluations', [
            'monitoring_record_id' => $remainingRecord->id,
            'generation' => $generation,
            'score' => 1,
        ]);
        $this->assertDatabaseHas('monitoring_evaluation_matches', [
            'monitoring_record_id' => $remainingRecord->id,
            'awardee_id' => $awardee->id,
            'generation' => $generation,
        ]);

        $this->getJson(route('monitoring.indexJson'))
            ->assertOk()
            ->assertJsonPath('evaluationsPending', false);
    }

    public function test_saving_a_monitoring_record_queues_a_rebuild_when_evaluations_are_pending(): void
    {
        $record = MonitoringRecord::query()->create(['full_name' => 'Початкове Ім’я']);
        $generation = DB::table('monitoring_evaluation_states')->value('generation');
        $this->assertIsNumeric($generation);

        Queue::fake();

        $this->put(route('monitoring.update', ['id' => $record->id]), [
            'full_name' => 'Оновлене Ім’я',
        ])->assertRedirect(route('monitoring.index'));

        Queue::assertPushed(RebuildMonitoringEvaluations::class);
        $currentGeneration = DB::table('monitoring_evaluation_states')->value('generation');
        $this->assertIsNumeric($currentGeneration);
        $this->assertSame((int) $generation + 1, (int) $currentGeneration);
        $this->assertDatabaseHas('monitoring_evaluation_states', [
            'id' => 1,
            'job_queued' => true,
        ]);
    }

    public function test_deleting_a_record_preserves_the_other_cached_evaluations(): void
    {
        $order = Order::query()->create([
            'number' => '903/2026',
            'document_url' => 'https://example.com/order-903',
            'parsed_at' => now(),
        ]);
        $awardee = Awardee::query()->create([
            'order_id' => $order->id,
            'full_name' => 'Особа Для Кешу',
        ]);
        $deletedRecord = MonitoringRecord::query()->create(['full_name' => 'Особа Для Кешу']);
        $remainingRecord = MonitoringRecord::query()->create(['full_name' => 'Особа Для Кешу']);

        $this->getJson(route('monitoring.indexJson'))->assertOk();

        $generation = DB::table('monitoring_evaluation_states')->value('generation');
        $this->assertIsNumeric($generation);
        $generation = (int) $generation;
        $this->assertDatabaseCount('monitoring_evaluations', 2);
        $this->assertDatabaseCount('monitoring_evaluation_matches', 2);

        Queue::fake();

        $this->deleteJson(route('monitoring.destroy', $deletedRecord->id))
            ->assertOk()
            ->assertJson(['success' => true]);

        Queue::assertNothingPushed();
        $currentGeneration = DB::table('monitoring_evaluation_states')->value('generation');
        $this->assertIsNumeric($currentGeneration);
        $this->assertSame($generation, (int) $currentGeneration);
        $this->assertDatabaseMissing('monitoring_evaluations', ['monitoring_record_id' => $deletedRecord->id]);
        $this->assertDatabaseHas('monitoring_evaluations', ['monitoring_record_id' => $remainingRecord->id]);
        $this->assertDatabaseMissing('monitoring_evaluation_matches', [
            'monitoring_record_id' => $deletedRecord->id,
            'awardee_id' => $awardee->id,
        ]);
        $this->assertDatabaseHas('monitoring_evaluation_matches', [
            'monitoring_record_id' => $remainingRecord->id,
            'awardee_id' => $awardee->id,
        ]);

        $this->getJson(route('monitoring.indexJson'))
            ->assertOk()
            ->assertJsonPath('evaluationsPending', false)
            ->assertJsonPath('pagination.total', 1)
            ->assertJsonPath('data.0.id', $remainingRecord->id)
            ->assertJsonPath('data.0.score', 1);
    }

    public function test_deleting_a_record_keeps_a_rebuild_queued_when_evaluations_are_pending(): void
    {
        config(['queue.default' => 'database']);
        Queue::fake();
        $record = MonitoringRecord::query()->create(['full_name' => 'Видалити До Оцінювання']);
        MonitoringRecord::query()->create(['full_name' => 'Залишити До Оцінювання']);

        $this->getJson(route('monitoring.indexJson'))
            ->assertOk()
            ->assertJsonPath('evaluationsPending', true);

        $this->deleteJson(route('monitoring.destroy', $record->id))
            ->assertOk()
            ->assertJson(['success' => true]);

        Queue::assertPushed(RebuildMonitoringEvaluations::class, 1);
        $generation = DB::table('monitoring_evaluation_states')->value('generation');
        $this->assertIsNumeric($generation);
        $this->assertSame(2, (int) $generation);

        $completedGeneration = DB::table('monitoring_evaluation_states')->value('completed_generation');
        $this->assertIsNumeric($completedGeneration);
        $this->assertSame(0, (int) $completedGeneration);
        $this->assertTrue((bool) DB::table('monitoring_evaluation_states')->value('job_queued'));

        $this->getJson(route('monitoring.indexJson'))
            ->assertOk()
            ->assertJsonPath('evaluationsPending', true)
            ->assertJsonPath('data.0.evaluation_pending', true);
    }

    public function test_includes_manually_added_monitoring_records_after_the_cache_is_warmed(): void
    {
        MonitoringRecord::query()->create(['full_name' => 'Початкова Особа']);

        $this->getJson(route('monitoring.indexJson'))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1);

        $this->post(route('monitoring.store'), [
            'full_name' => 'Нова Особа',
        ])->assertRedirect(route('monitoring.index'));

        $this->getJson(route('monitoring.indexJson'))
            ->assertOk()
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonFragment(['full_name' => 'Нова Особа']);
    }

    public function test_includes_imported_monitoring_records_after_the_cache_is_warmed(): void
    {
        MonitoringRecord::query()->create(['full_name' => 'Початкова Особа']);

        $this->getJson(route('monitoring.indexJson'))
            ->assertOk()
            ->assertJsonPath('pagination.total', 1);

        $csvContent = <<<'CSV'
Аркуш,ПІБ,ІПН,Дата подання,Нагорода
1,Імпортована Особа,1234567890,2026-10-12,орден
CSV;
        $file = UploadedFile::fake()->createWithContent('monitoring.csv', $csvContent);

        $this->post(route('monitoring.import'), [
            'csv_file' => $file,
        ])->assertRedirect(route('monitoring.index'));

        $this->getJson(route('monitoring.indexJson'))
            ->assertOk()
            ->assertJsonPath('pagination.total', 2)
            ->assertJsonFragment(['full_name' => 'Імпортована Особа']);
    }

    public function test_refreshes_cached_evaluations_when_a_parsed_awardee_changes(): void
    {
        $order = Order::query()->create([
            'number' => '902/2026',
            'document_url' => 'https://example.com/order-902',
            'parsed_at' => now(),
        ]);

        $awardee = Awardee::query()->create([
            'order_id' => $order->id,
            'full_name' => 'Тестова Особа',
        ]);
        MonitoringRecord::query()->create(['full_name' => 'Тестова Особа']);

        $this->getJson(route('monitoring.indexJson'))
            ->assertOk()
            ->assertJsonPath('data.0.score', 1);

        $this->patchJson(route('awardees.update', ['awardee' => $awardee->id]), [
            'full_name' => 'Інша Особа',
        ])->assertOk();

        $this->getJson(route('monitoring.indexJson'))
            ->assertOk()
            ->assertJsonPath('data.0.score', 0);
    }

    public function test_refreshes_cached_evaluations_when_parsed_data_is_cleared(): void
    {
        $order = Order::query()->create([
            'number' => '904/2026',
            'document_url' => 'https://example.com/order-904',
            'parsed_at' => now(),
        ]);

        Awardee::query()->create([
            'order_id' => $order->id,
            'full_name' => 'Очищена Особа',
        ]);
        MonitoringRecord::query()->create(['full_name' => 'Очищена Особа']);

        $this->getJson(route('monitoring.indexJson'))
            ->assertOk()
            ->assertJsonPath('data.0.score', 1);

        $this->delete(route('parse.clear'))
            ->assertRedirect(route('parse.index'));

        $this->getJson(route('monitoring.indexJson'))
            ->assertOk()
            ->assertJsonPath('data.0.score', 0);
    }

    public function test_refreshes_cached_evaluations_when_a_parsed_order_is_soft_deleted(): void
    {
        $order = Order::query()->create([
            'number' => '903/2026',
            'document_url' => 'https://example.com/order-903',
            'parsed_at' => now(),
        ]);

        Awardee::query()->create([
            'order_id' => $order->id,
            'full_name' => 'Іваненко Іван Іванович',
        ]);
        MonitoringRecord::query()->create(['full_name' => 'Іваненко Іван Іванович']);

        $this->getJson(route('monitoring.indexJson'))
            ->assertOk()
            ->assertJsonPath('data.0.score', 1);

        $this->delete(route('orders.destroy', ['id' => $order->id]))
            ->assertRedirect(route('orders.index'));

        $this->getJson(route('monitoring.indexJson'))
            ->assertOk()
            ->assertJsonPath('data.0.score', 0);

        $this->patch(route('orders.restore', ['id' => $order->id]))
            ->assertRedirect(route('orders.show', ['id' => $order->id]));

        $this->getJson(route('monitoring.indexJson'))
            ->assertOk()
            ->assertJsonPath('data.0.score', 1);
    }
}
