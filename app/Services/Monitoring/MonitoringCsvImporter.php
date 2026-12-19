<?php

declare(strict_types=1);

namespace App\Services\Monitoring;

use App\Models\MonitoringRecord;
use DateTimeInterface;
use Illuminate\Http\UploadedFile;

final readonly class MonitoringCsvImporter
{
    private const int INSERT_BATCH_SIZE = 100;

    public function __construct(private MonitoringCsvParser $parser = new MonitoringCsvParser) {}

    /**
     * @return int Number of imported records
     */
    public function import(UploadedFile|string $fileOrContent): int
    {
        $content = $fileOrContent instanceof UploadedFile
            ? (string) file_get_contents($fileOrContent->getRealPath())
            : $fileOrContent;

        $records = $this->parser->parse($content);
        $timestamp = now()->toDateTimeString();

        foreach ($records as &$record) {
            $record['submission_date'] = $record['submission_date']?->format('Y-m-d');
            $record['created_at'] = $timestamp;
            $record['updated_at'] = $timestamp;
        }

        unset($record);

        foreach (array_chunk($records, self::INSERT_BATCH_SIZE) as $recordBatch) {
            MonitoringRecord::query()->insert($recordBatch);
        }

        return count($records);
    }

    /**
     * @param  list<string>|string|null  $rawDates
     */
    public function parseLatestDate(array|string|null $rawDates): ?DateTimeInterface
    {
        return $this->parser->parseLatestDate($rawDates);
    }
}
