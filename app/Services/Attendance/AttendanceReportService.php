<?php

declare(strict_types=1);

namespace App\Services\Attendance;

use App\Models\Attendance;
use App\Models\AttendanceFraudAssessment;
use App\Models\AttendancePolicy;
use App\Models\Member;
use App\Models\Unit;
use App\Services\Organization\UnitHierarchyService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttendanceReportService
{
    /** @var array<string, string> */
    private const COLUMN_DEFINITIONS = [
        'attendance_date' => 'Tanggal',
        'member_name' => 'Nama Pegawai',
        'member_nip' => 'NIP / Identitas',
        'unit_name' => 'Unit Kerja',
        'policy_name' => 'Kebijakan',
        'status' => 'Status',
        'check_in_at' => 'Jam Masuk',
        'check_out_at' => 'Jam Pulang',
        'check_in_method' => 'Metode Masuk',
        'late_minutes' => 'Telat (Menit)',
        'early_leave_minutes' => 'Pulang Cepat (Menit)',
        'worked_minutes' => 'Durasi Kerja (Menit)',
        'overtime_minutes' => 'Lembur (Menit)',
        'fraud_score' => 'Skor Risiko',
        'is_offline_sync' => 'Sinkron Offline',
        'notes' => 'Catatan',
    ];

    /** @var array<int, string> */
    private const DEFAULT_COLUMNS = [
        'attendance_date',
        'member_name',
        'unit_name',
        'status',
        'check_in_at',
        'check_out_at',
        'check_in_method',
        'late_minutes',
        'worked_minutes',
        'overtime_minutes',
        'fraud_score',
    ];

    /** @var array<string, string> */
    private const STATUS_LABELS = [
        Attendance::STATUS_PRESENT => 'Hadir Tepat Waktu',
        Attendance::STATUS_LATE => 'Terlambat',
        Attendance::STATUS_EARLY_LEAVE => 'Pulang Cepat',
        Attendance::STATUS_ABSENT => 'Tanpa Keterangan',
        Attendance::STATUS_LEAVE => 'Izin / Cuti',
        Attendance::STATUS_HOLIDAY => 'Hari Libur',
    ];

    /** @var array<string, string> */
    private const METHOD_LABELS = [
        AttendancePolicy::METHOD_GPS_SELFIE => 'GPS + Selfie',
        AttendancePolicy::METHOD_WIFI_IP => 'WiFi / IP Kantor',
        AttendancePolicy::METHOD_QR_KIOSK => 'QR Kiosk',
        AttendancePolicy::METHOD_BROWSER_REMOTE => 'Browser Remote',
    ];

    public function __construct(
        private readonly UnitHierarchyService $unitHierarchyService,
        private readonly SimplePdfBuilder $pdfBuilder,
    ) {}

    /**
     * @param  array<string, mixed>  $filters
     * @return array{
     *     records: array<int, array<string, mixed>>,
     *     pagination: array{
     *         current_page: int,
     *         last_page: int,
     *         per_page: int,
     *         total: int,
     *         from: int|null,
     *         to: int|null,
     *     },
     *     summary: array{
     *         total_records: int,
     *         present_count: int,
     *         late_count: int,
     *         leave_count: int,
     *         absent_count: int,
     *         on_time_rate: float,
     *         total_late_minutes: int,
     *         average_worked_minutes: int,
     *     },
     *     unit_breakdown: array<int, array{
     *         unit_id: int|null,
     *         unit_name: string,
     *         total: int,
     *         present: int,
     *         late: int,
     *         leave_or_absent: int,
     *         total_late_minutes: int,
     *         on_time_rate: float,
     *     }>,
     *     unit_options: array<int, array{id: int, name: string, code: string|null, depth: int, path: string}>,
     *     member_options: array<int, array{id: int, name: string, nip: string|null}>,
     *     status_options: array<int, array{value: string, label: string}>,
     *     method_options: array<int, array{value: string, label: string}>,
     *     available_columns: array<int, array{key: string, label: string}>,
     *     selected_columns: array<int, string>,
     * }
     */
    public function getReportWorkspace(array $filters): array
    {
        $selectedColumns = $this->resolveSelectedColumns(
            is_array($filters['columns'] ?? null) ? $filters['columns'] : null,
        );

        $baseQuery = $this->buildFilteredQuery($filters);
        $summary = $this->computeSummary(clone $baseQuery);
        $unitBreakdown = $this->computeUnitBreakdown(clone $baseQuery);

        $perPage = is_numeric($filters['per_page'] ?? null) ? (int) $filters['per_page'] : 25;

        $paginator = $baseQuery
            ->with([
                'member:id,name,nip,position',
                'unit:id,name,code',
                'policy:id,name,code',
                'fraudAssessment.reviewedByMember:id,name,nip',
            ])
            ->orderByDesc('attendance_date')
            ->orderByDesc('check_in_at')
            ->orderByDesc('id')
            ->paginate(max(10, min(100, $perPage)))
            ->withQueryString();

        $records = collect($paginator->items())
            ->map(fn (Attendance $attendance): array => $this->formatRecord($attendance))
            ->values()
            ->all();

        $unitOptions = Unit::query()
            ->orderBy('path')
            ->orderBy('name')
            ->get(['id', 'name', 'code', 'depth', 'path'])
            ->map(static fn (Unit $unit): array => [
                'id' => $unit->id,
                'name' => $unit->name,
                'code' => $unit->code,
                'depth' => $unit->depth,
                'path' => $unit->path,
            ])
            ->values()
            ->all();

        $memberOptions = Member::query()
            ->orderBy('name')
            ->get(['id', 'name', 'nip'])
            ->map(static fn (Member $member): array => [
                'id' => $member->id,
                'name' => $member->name,
                'nip' => $member->nip,
            ])
            ->values()
            ->all();

        return [
            'records' => $records,
            'pagination' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
            'summary' => $summary,
            'unit_breakdown' => $unitBreakdown,
            'unit_options' => $unitOptions,
            'member_options' => $memberOptions,
            'status_options' => $this->statusOptions(),
            'method_options' => $this->methodOptions(),
            'available_columns' => $this->availableColumns(),
            'selected_columns' => $selectedColumns,
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function exportCsv(array $filters): StreamedResponse
    {
        $selectedColumns = $this->resolveSelectedColumns(
            is_array($filters['columns'] ?? null) ? $filters['columns'] : null,
        );

        /** @var Collection<int, Attendance> $rows */
        $rows = $this->buildFilteredQuery($filters)
            ->with(['member:id,name,nip', 'unit:id,name,code', 'policy:id,name,code', 'fraudAssessment.reviewedByMember:id,name,nip'])
            ->orderByDesc('attendance_date')
            ->orderByDesc('id')
            ->get();

        $filename = 'laporan-kehadiran-'.CarbonImmutable::now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($rows, $selectedColumns): void {
            $handle = fopen('php://output', 'wb');
            if ($handle === false) {
                return;
            }

            // UTF-8 BOM for Microsoft Excel compatibility.
            fwrite($handle, "\xEF\xBB\xBF");

            $headers = array_map(
                static fn (string $col): string => self::COLUMN_DEFINITIONS[$col] ?? $col,
                $selectedColumns,
            );
            fputcsv($handle, $headers);

            foreach ($rows as $attendance) {
                $formatted = $this->formatRecord($attendance);
                $line = array_map(
                    fn (string $col): string => $this->exportCellValue($formatted, $col),
                    $selectedColumns,
                );
                fputcsv($handle, $line);
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    public function exportPdf(array $filters, ?string $tenantName = null): Response
    {
        $selectedColumns = $this->resolveSelectedColumns(
            is_array($filters['columns'] ?? null) ? $filters['columns'] : null,
        );

        $baseQuery = $this->buildFilteredQuery($filters);
        $summary = $this->computeSummary(clone $baseQuery);

        /** @var Collection<int, Attendance> $rows */
        $rows = $baseQuery
            ->with(['member:id,name,nip', 'unit:id,name,code', 'policy:id,name,code', 'fraudAssessment.reviewedByMember:id,name,nip'])
            ->orderByDesc('attendance_date')
            ->orderByDesc('id')
            ->get();

        $headers = array_map(
            static fn (string $col): string => self::COLUMN_DEFINITIONS[$col] ?? $col,
            $selectedColumns,
        );

        $tableRows = $rows->map(function (Attendance $attendance) use ($selectedColumns): array {
            $formatted = $this->formatRecord($attendance);

            return array_map(
                fn (string $col): string => $this->exportCellValue($formatted, $col),
                $selectedColumns,
            );
        })->all();

        $fromLabel = is_string($filters['date_from'] ?? null) && $filters['date_from'] !== ''
            ? $filters['date_from']
            : 'Awal';
        $toLabel = is_string($filters['date_to'] ?? null) && $filters['date_to'] !== ''
            ? $filters['date_to']
            : 'Sekarang';

        $title = $tenantName !== null && $tenantName !== ''
            ? "Laporan Kehadiran - {$tenantName}"
            : 'Laporan Kehadiran Pegawai';

        $subtitle = sprintf(
            'Periode: %s s.d. %s | Dicetak: %s',
            $fromLabel,
            $toLabel,
            CarbonImmutable::now()->format('d/m/Y H:i'),
        );

        $summaryLine = sprintf(
            'Total: %d | Tepat Waktu: %d (%.1f%%) | Terlambat: %d (%d menit) | Izin/Cuti: %d | Alpa: %d',
            $summary['total_records'],
            $summary['present_count'],
            $summary['on_time_rate'],
            $summary['late_count'],
            $summary['total_late_minutes'],
            $summary['leave_count'],
            $summary['absent_count'],
        );

        $pdfBinary = $this->pdfBuilder->renderTableReport(
            $title,
            $subtitle,
            $summaryLine,
            $headers,
            $tableRows,
        );

        $filename = 'laporan-kehadiran-'.CarbonImmutable::now()->format('Ymd-His').'.pdf';

        return response($pdfBinary, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    /**
     * @param  array<int, mixed>|null  $requested
     * @return array<int, string>
     */
    public function resolveSelectedColumns(?array $requested): array
    {
        if ($requested === null || $requested === []) {
            return self::DEFAULT_COLUMNS;
        }

        $valid = [];
        foreach ($requested as $col) {
            if (is_string($col) && isset(self::COLUMN_DEFINITIONS[$col]) && ! in_array($col, $valid, true)) {
                $valid[] = $col;
            }
        }

        return $valid !== [] ? $valid : self::DEFAULT_COLUMNS;
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<Attendance>
     */
    private function buildFilteredQuery(array $filters): Builder
    {
        $query = Attendance::query();

        $dateFrom = is_string($filters['date_from'] ?? null) ? trim($filters['date_from']) : null;
        $dateTo = is_string($filters['date_to'] ?? null) ? trim($filters['date_to']) : null;
        $query->betweenDates($dateFrom, $dateTo);

        if (is_numeric($filters['unit_id'] ?? null)) {
            $unit = Unit::query()->find((int) $filters['unit_id']);
            if ($unit instanceof Unit) {
                $unitIds = $this->unitHierarchyService->descendantsOf($unit, true)->pluck('id')->all();
                $query->whereIn('unit_id', $unitIds);
            } else {
                $query->whereRaw('1 = 0');
            }
        }

        if (is_numeric($filters['member_id'] ?? null)) {
            $query->where('member_id', (int) $filters['member_id']);
        }

        $status = is_string($filters['status'] ?? null) ? trim($filters['status']) : null;
        if ($status !== null && $status !== '' && $status !== 'all') {
            $query->where('status', $status);
        }

        $method = is_string($filters['method'] ?? null) ? trim($filters['method']) : null;
        if ($method !== null && $method !== '' && $method !== 'all') {
            $query->where('check_in_method', $method);
        }

        $search = is_string($filters['search'] ?? null) ? trim($filters['search']) : null;
        if ($search !== null && $search !== '') {
            $term = '%'.strtolower($search).'%';
            $query->where(static function (Builder $sub) use ($term): void {
                $sub->whereHas('member', static function (Builder $memberQuery) use ($term): void {
                    $memberQuery->whereRaw('LOWER(name) like ?', [$term])
                        ->orWhereRaw('LOWER(COALESCE(nip, \'\')) like ?', [$term]);
                })->orWhereRaw('LOWER(COALESCE(notes, \'\')) like ?', [$term]);
            });
        }

        return $query;
    }

    /**
     * @param  Builder<Attendance>  $query
     * @return array{
     *     total_records: int,
     *     present_count: int,
     *     late_count: int,
     *     leave_count: int,
     *     absent_count: int,
     *     on_time_rate: float,
     *     total_late_minutes: int,
     *     average_worked_minutes: int,
     * }
     */
    private function computeSummary(Builder $query): array
    {
        $row = $query->select([
            DB::raw('COUNT(*) as total_records'),
            DB::raw("SUM(CASE WHEN status IN ('present', 'early_leave') THEN 1 ELSE 0 END) as present_count"),
            DB::raw("SUM(CASE WHEN status = 'late' THEN 1 ELSE 0 END) as late_count"),
            DB::raw("SUM(CASE WHEN status = 'leave' THEN 1 ELSE 0 END) as leave_count"),
            DB::raw("SUM(CASE WHEN status = 'absent' THEN 1 ELSE 0 END) as absent_count"),
            DB::raw('COALESCE(SUM(late_minutes), 0) as total_late_minutes'),
            DB::raw('COALESCE(AVG(worked_minutes), 0) as average_worked_minutes'),
        ])->first();

        $total = (int) ($row?->getAttribute('total_records') ?? 0);
        $present = (int) ($row?->getAttribute('present_count') ?? 0);
        $late = (int) ($row?->getAttribute('late_count') ?? 0);
        $leave = (int) ($row?->getAttribute('leave_count') ?? 0);
        $absent = (int) ($row?->getAttribute('absent_count') ?? 0);
        $totalLate = (int) ($row?->getAttribute('total_late_minutes') ?? 0);
        $avgWorked = (int) round((float) ($row?->getAttribute('average_worked_minutes') ?? 0));

        $attendedDenominator = $present + $late;
        $onTimeRate = $attendedDenominator > 0
            ? round(($present / $attendedDenominator) * 100, 1)
            : 0.0;

        return [
            'total_records' => $total,
            'present_count' => $present,
            'late_count' => $late,
            'leave_count' => $leave,
            'absent_count' => $absent,
            'on_time_rate' => $onTimeRate,
            'total_late_minutes' => $totalLate,
            'average_worked_minutes' => $avgWorked,
        ];
    }

    /**
     * @param  Builder<Attendance>  $query
     * @return array<int, array{
     *     unit_id: int|null,
     *     unit_name: string,
     *     total: int,
     *     present: int,
     *     late: int,
     *     leave_or_absent: int,
     *     total_late_minutes: int,
     *     on_time_rate: float,
     * }>
     */
    private function computeUnitBreakdown(Builder $query): array
    {
        $rows = $query
            ->select([
                'unit_id',
                DB::raw('COUNT(*) as total'),
                DB::raw("SUM(CASE WHEN status IN ('present', 'early_leave') THEN 1 ELSE 0 END) as present_count"),
                DB::raw("SUM(CASE WHEN status = 'late' THEN 1 ELSE 0 END) as late_count"),
                DB::raw("SUM(CASE WHEN status IN ('leave', 'absent') THEN 1 ELSE 0 END) as leave_or_absent_count"),
                DB::raw('COALESCE(SUM(late_minutes), 0) as total_late_minutes'),
            ])
            ->groupBy('unit_id')
            ->get();

        $unitNames = Unit::query()->pluck('name', 'id')->all();

        $breakdown = $rows->map(static function (Attendance $row) use ($unitNames): array {
            $unitId = $row->unit_id;
            $present = (int) ($row->getAttribute('present_count') ?? 0);
            $late = (int) ($row->getAttribute('late_count') ?? 0);
            $attended = $present + $late;

            return [
                'unit_id' => $unitId,
                'unit_name' => $unitId !== null ? ($unitNames[$unitId] ?? "Unit #{$unitId}") : 'Tanpa Unit',
                'total' => (int) ($row->getAttribute('total') ?? 0),
                'present' => $present,
                'late' => $late,
                'leave_or_absent' => (int) ($row->getAttribute('leave_or_absent_count') ?? 0),
                'total_late_minutes' => (int) ($row->getAttribute('total_late_minutes') ?? 0),
                'on_time_rate' => $attended > 0 ? round(($present / $attended) * 100, 1) : 0.0,
            ];
        })->all();

        usort($breakdown, static fn (array $a, array $b): int => $b['total'] <=> $a['total']);

        return $breakdown;
    }

    /**
     * @return array<string, mixed>
     */
    private function formatRecord(Attendance $attendance): array
    {
        $assessment = $attendance->fraudAssessment;

        return [
            'id' => $attendance->id,
            'attendance_date' => $attendance->attendance_date->toDateString(),
            'member_id' => $attendance->member_id,
            'member_name' => $attendance->member->name,
            'member_nip' => $attendance->member->nip,
            'unit_name' => $attendance->unit->name ?? 'Tanpa Unit',
            'policy_name' => $attendance->policy->name ?? '-',
            'work_pattern' => $attendance->work_pattern,
            'status' => $attendance->status,
            'status_label' => self::STATUS_LABELS[$attendance->status] ?? $attendance->status,
            'check_in_at' => $attendance->check_in_at?->format('H:i:s'),
            'check_out_at' => $attendance->check_out_at?->format('H:i:s'),
            'check_in_method' => $attendance->check_in_method,
            'check_in_method_label' => $attendance->check_in_method !== null
                ? (self::METHOD_LABELS[$attendance->check_in_method] ?? $attendance->check_in_method)
                : '-',
            'late_minutes' => $attendance->late_minutes,
            'early_leave_minutes' => $attendance->early_leave_minutes,
            'worked_minutes' => $attendance->worked_minutes,
            'overtime_minutes' => $this->resolveOvertimeMinutes($attendance),
            'fraud_score' => $attendance->fraud_score,
            'fraud_assessment' => $assessment instanceof AttendanceFraudAssessment ? [
                'id' => $assessment->id,
                'risk_score' => $assessment->risk_score,
                'risk_level' => $assessment->risk_level,
                'signals' => $assessment->signals_json ?? [],
                'model_name' => $assessment->model_name,
                'analyzed_at' => $assessment->analyzed_at?->toIso8601String(),
                'review_status' => $assessment->review_status,
                'reviewed_by_name' => $assessment->reviewedByMember?->name,
                'reviewed_at' => $assessment->reviewed_at?->toIso8601String(),
                'review_notes' => $assessment->review_notes,
            ] : null,
            'is_offline_sync' => $attendance->is_offline_sync,
            'notes' => $attendance->notes,
        ];
    }

    /**
     * @param  array<string, mixed>  $formatted
     */
    private function exportCellValue(array $formatted, string $column): string
    {
        return match ($column) {
            'status' => (string) ($formatted['status_label'] ?? '-'),
            'check_in_method' => (string) ($formatted['check_in_method_label'] ?? '-'),
            'fraud_score' => is_numeric($formatted['fraud_score'] ?? null)
                ? sprintf('%.1f / 100', (float) $formatted['fraud_score'])
                : '-',
            'is_offline_sync' => ($formatted['is_offline_sync'] ?? false) === true ? 'Ya' : 'Tidak',
            default => isset($formatted[$column]) && $formatted[$column] !== ''
                ? (string) $formatted[$column]
                : '-',
        };
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function statusOptions(): array
    {
        $options = [];
        foreach (self::STATUS_LABELS as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label];
        }

        return $options;
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function methodOptions(): array
    {
        $options = [];
        foreach (self::METHOD_LABELS as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label];
        }

        return $options;
    }

    /**
     * @return array<int, array{key: string, label: string}>
     */
    private function availableColumns(): array
    {
        $columns = [];
        foreach (self::COLUMN_DEFINITIONS as $key => $label) {
            $columns[] = ['key' => $key, 'label' => $label];
        }

        return $columns;
    }

    private function resolveOvertimeMinutes(Attendance $attendance): int
    {
        $flags = is_array($attendance->integrity_flags) ? $attendance->integrity_flags : [];
        $approvedOvertime = $flags['overtime_approval']['approved_minutes'] ?? null;

        if (is_numeric($approvedOvertime)) {
            return max(0, (int) $approvedOvertime);
        }

        $evaluatedOvertime = $flags['evaluation']['overtime_minutes'] ?? null;

        return is_numeric($evaluatedOvertime) ? max(0, (int) $evaluatedOvertime) : 0;
    }
}
