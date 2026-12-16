<?php

declare(strict_types=1);

namespace App\Services\Central\Dashboard;

use App\Models\AiUsageLog;
use App\Services\Central\QueueMonitorService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SystemHealthDashboardService
{
    public const RANGE_24H = '24h';

    public const RANGE_7D = '7d';

    /** @var array<string, string> */
    private const DRIVER_LABELS = [
        'gemini' => 'Google Gemini',
        'openai_compatible' => 'OpenAI-Compatible',
        'mock' => 'Mock Deterministik',
    ];

    /** @var array<int, string> */
    private const MONTH_SHORT_ID = [
        1 => 'Jan',
        2 => 'Feb',
        3 => 'Mar',
        4 => 'Apr',
        5 => 'Mei',
        6 => 'Jun',
        7 => 'Jul',
        8 => 'Agu',
        9 => 'Sep',
        10 => 'Okt',
        11 => 'Nov',
        12 => 'Des',
    ];

    public function __construct(
        private readonly QueueMonitorService $queueMonitorService,
    ) {}

    /**
     * @return '24h'|'7d'
     */
    public function normalizeRange(?string $range): string
    {
        return $range === self::RANGE_7D ? self::RANGE_7D : self::RANGE_24H;
    }

    /**
     * Aggregates Central queue health, job type backlog, throughput vs failures, and failed job queue.
     *
     * @return array{
     *     range: '24h'|'7d',
     *     metrics: array{
     *         pending_jobs_count: int,
     *         reserved_jobs_count: int,
     *         failed_jobs_total: int,
     *         failed_jobs_24h: int,
     *         queues_count: int,
     *         ai_jobs_completed_24h: int,
     *         active_ai_driver: string,
     *         active_ai_driver_label: string,
     *         queue_driver: string,
     *         cache_driver: string,
     *     },
     *     throughput_vs_failures_series: array<int, array{
     *         bucket: string,
     *         label: string,
     *         queued_or_processed: int,
     *         failed: int,
     *     }>,
     *     backlog_by_job_type: array<int, array{
     *         job_type: string,
     *         pending_count: int,
     *         failed_count: int,
     *         total_count: int,
     *         queues: array<int, string>,
     *     }>,
     *     backlog_by_queue: array<int, array{
     *         queue: string,
     *         pending_count: int,
     *         reserved_count: int,
     *         failed_count: int,
     *     }>,
     *     failed_jobs: array<int, array{
     *         id: int,
     *         uuid: string,
     *         connection: string,
     *         queue: string,
     *         display_name: string,
     *         short_name: string,
     *         tenant_id: string|null,
     *         tenant_name: string|null,
     *         exception_summary: string,
     *         exception_full: string,
     *         failed_at: string,
     *     }>,
     * }
     */
    public function getDashboardData(?string $range = null): array
    {
        $now = CarbonImmutable::now();
        $normalizedRange = $this->normalizeRange($range);
        $last24Hours = $now->subHours(24);

        $workspace = $this->queueMonitorService->getWorkspaceData(limit: 200);
        $summary = $workspace['summary'];

        $connection = $this->centralConnection();
        $failedTable = (string) config('queue.failed.table', 'failed_jobs');
        $hasFailedTable = Schema::connection($connection)->hasTable($failedTable);

        $failedJobs24h = $hasFailedTable
            ? DB::connection($connection)
                ->table($failedTable)
                ->where('failed_at', '>=', $last24Hours)
                ->count()
            : 0;

        $aiJobsCompleted24h = AiUsageLog::query()
            ->whereIn('feature', [
                AiUsageLog::FEATURE_OCR_DOCUMENT,
                AiUsageLog::FEATURE_FRAUD_SCORING,
            ])
            ->where('status', AiUsageLog::STATUS_SUCCESS)
            ->where('created_at', '>=', $last24Hours)
            ->count();

        $activeAiDriver = strtolower(trim((string) config('ai.default', 'mock')));
        $cacheDriver = (string) config('cache.default', 'database');

        /** @var array<string, array{pending: int, failed: int, queues: array<string, true>}> $jobTypeStats */
        $jobTypeStats = [];
        /** @var array<string, array{pending: int, reserved: int, failed: int}> $queueStats */
        $queueStats = [];

        foreach ($workspace['pending_jobs'] as $job) {
            $jobType = $job['short_name'];
            $queueName = $job['queue'];

            if (! isset($jobTypeStats[$jobType])) {
                $jobTypeStats[$jobType] = [
                    'pending' => 0,
                    'failed' => 0,
                    'queues' => [],
                ];
            }
            $jobTypeStats[$jobType]['pending']++;
            $jobTypeStats[$jobType]['queues'][$queueName] = true;

            if (! isset($queueStats[$queueName])) {
                $queueStats[$queueName] = [
                    'pending' => 0,
                    'reserved' => 0,
                    'failed' => 0,
                ];
            }
            $queueStats[$queueName]['pending']++;
            if ($job['is_reserved']) {
                $queueStats[$queueName]['reserved']++;
            }
        }

        foreach ($workspace['failed_jobs'] as $failedJob) {
            $jobType = $failedJob['short_name'];
            $queueName = $failedJob['queue'];

            if (! isset($jobTypeStats[$jobType])) {
                $jobTypeStats[$jobType] = [
                    'pending' => 0,
                    'failed' => 0,
                    'queues' => [],
                ];
            }
            $jobTypeStats[$jobType]['failed']++;
            $jobTypeStats[$jobType]['queues'][$queueName] = true;

            if (! isset($queueStats[$queueName])) {
                $queueStats[$queueName] = [
                    'pending' => 0,
                    'reserved' => 0,
                    'failed' => 0,
                ];
            }
            $queueStats[$queueName]['failed']++;
        }

        $backlogByJobType = [];
        foreach ($jobTypeStats as $jobType => $stat) {
            $queues = array_keys($stat['queues']);
            sort($queues);

            $backlogByJobType[] = [
                'job_type' => $jobType,
                'pending_count' => $stat['pending'],
                'failed_count' => $stat['failed'],
                'total_count' => $stat['pending'] + $stat['failed'],
                'queues' => $queues,
            ];
        }

        usort($backlogByJobType, static function (array $a, array $b): int {
            if ($a['total_count'] !== $b['total_count']) {
                return $b['total_count'] <=> $a['total_count'];
            }

            if ($a['failed_count'] !== $b['failed_count']) {
                return $b['failed_count'] <=> $a['failed_count'];
            }

            return strcasecmp($a['job_type'], $b['job_type']);
        });
        $backlogByJobType = array_slice($backlogByJobType, 0, 10);

        $backlogByQueue = [];
        foreach ($queueStats as $queueName => $stat) {
            $backlogByQueue[] = [
                'queue' => $queueName,
                'pending_count' => $stat['pending'],
                'reserved_count' => $stat['reserved'],
                'failed_count' => $stat['failed'],
            ];
        }

        usort($backlogByQueue, static function (array $a, array $b): int {
            $totalA = $a['pending_count'] + $a['failed_count'];
            $totalB = $b['pending_count'] + $b['failed_count'];

            if ($totalA !== $totalB) {
                return $totalB <=> $totalA;
            }

            return strcasecmp($a['queue'], $b['queue']);
        });

        $failedJobsList = array_map(
            static fn (array $item): array => [
                'id' => $item['id'],
                'uuid' => $item['uuid'],
                'connection' => $item['connection'],
                'queue' => $item['queue'],
                'display_name' => $item['display_name'],
                'short_name' => $item['short_name'],
                'tenant_id' => $item['tenant_id'],
                'tenant_name' => $item['tenant_name'],
                'exception_summary' => $item['exception_summary'],
                'exception_full' => $item['exception_full'],
                'failed_at' => $item['failed_at'],
            ],
            array_slice($workspace['failed_jobs'], 0, 25),
        );

        return [
            'range' => $normalizedRange,
            'metrics' => [
                'pending_jobs_count' => $summary['pending_count'],
                'reserved_jobs_count' => $summary['reserved_count'],
                'failed_jobs_total' => $summary['failed_count'],
                'failed_jobs_24h' => $failedJobs24h,
                'queues_count' => $summary['queues_count'],
                'ai_jobs_completed_24h' => $aiJobsCompleted24h,
                'active_ai_driver' => $activeAiDriver,
                'active_ai_driver_label' => self::DRIVER_LABELS[$activeAiDriver] ?? $activeAiDriver,
                'queue_driver' => $summary['queue_driver'],
                'cache_driver' => $cacheDriver,
            ],
            'throughput_vs_failures_series' => $this->buildThroughputVsFailuresSeries(
                range: $normalizedRange,
                now: $now,
                pendingJobs: $workspace['pending_jobs'],
                failedJobs: $workspace['failed_jobs'],
            ),
            'backlog_by_job_type' => $backlogByJobType,
            'backlog_by_queue' => $backlogByQueue,
            'failed_jobs' => $failedJobsList,
        ];
    }

    /**
     * @param  '24h'|'7d'  $range
     * @param  array<int, array{created_at: string}>  $pendingJobs
     * @param  array<int, array{failed_at: string}>  $failedJobs
     * @return array<int, array{
     *     bucket: string,
     *     label: string,
     *     queued_or_processed: int,
     *     failed: int,
     * }>
     */
    private function buildThroughputVsFailuresSeries(
        string $range,
        CarbonImmutable $now,
        array $pendingJobs,
        array $failedJobs,
    ): array {
        /** @var array<string, array{bucket: string, label: string, queued_or_processed: int, failed: int}> $buckets */
        $buckets = [];

        if ($range === self::RANGE_7D) {
            $rangeStart = $now->subDays(6)->startOfDay();
            $format = 'Y-m-d';

            for ($i = 6; $i >= 0; $i--) {
                $day = $now->subDays($i);
                $key = $day->format($format);
                $monthLabel = self::MONTH_SHORT_ID[$day->month] ?? $day->format('M');

                $buckets[$key] = [
                    'bucket' => $key,
                    'label' => $day->format('d').' '.$monthLabel,
                    'queued_or_processed' => 0,
                    'failed' => 0,
                ];
            }
        } else {
            $rangeStart = $now->subHours(23)->startOfHour();
            $format = 'Y-m-d H';

            for ($i = 23; $i >= 0; $i--) {
                $hour = $now->subHours($i)->startOfHour();
                $key = $hour->format($format);

                $buckets[$key] = [
                    'bucket' => $key,
                    'label' => $hour->format('H:00'),
                    'queued_or_processed' => 0,
                    'failed' => 0,
                ];
            }
        }

        foreach ($pendingJobs as $job) {
            $createdAt = CarbonImmutable::parse($job['created_at']);
            if ($createdAt->lt($rangeStart)) {
                continue;
            }

            $key = $createdAt->format($format);
            if (isset($buckets[$key])) {
                $buckets[$key]['queued_or_processed']++;
            }
        }

        $processedAiJobs = AiUsageLog::query()
            ->whereIn('feature', [
                AiUsageLog::FEATURE_OCR_DOCUMENT,
                AiUsageLog::FEATURE_FRAUD_SCORING,
            ])
            ->where('status', AiUsageLog::STATUS_SUCCESS)
            ->where('created_at', '>=', $rangeStart)
            ->get(['created_at']);

        foreach ($processedAiJobs as $log) {
            $key = $log->created_at?->format($format);
            if ($key !== null && isset($buckets[$key])) {
                $buckets[$key]['queued_or_processed']++;
            }
        }

        foreach ($failedJobs as $failedJob) {
            $failedAt = CarbonImmutable::parse($failedJob['failed_at']);
            if ($failedAt->lt($rangeStart)) {
                continue;
            }

            $key = $failedAt->format($format);
            if (isset($buckets[$key])) {
                $buckets[$key]['failed']++;
            }
        }

        return array_values($buckets);
    }

    private function centralConnection(): string
    {
        return (string) config('tenancy.database.central_connection', config('database.default'));
    }
}
