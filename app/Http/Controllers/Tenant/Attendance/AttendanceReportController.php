<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Attendance;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Attendance\AttendanceReportFilterRequest;
use App\Models\Tenant;
use App\Services\Attendance\AttendanceReportService;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttendanceReportController extends Controller
{
    public function __construct(
        private readonly AttendanceReportService $attendanceReportService,
    ) {}

    public function index(AttendanceReportFilterRequest $request): InertiaResponse
    {
        /** @var array<string, mixed> $filters */
        $filters = $request->validated();

        $workspace = $this->attendanceReportService->getReportWorkspace($filters);

        return Inertia::render('tenant/attendance/reports/index', [
            'records' => $workspace['records'],
            'pagination' => $workspace['pagination'],
            'summary' => $workspace['summary'],
            'unitBreakdown' => $workspace['unit_breakdown'],
            'unitOptions' => $workspace['unit_options'],
            'memberOptions' => $workspace['member_options'],
            'statusOptions' => $workspace['status_options'],
            'methodOptions' => $workspace['method_options'],
            'availableColumns' => $workspace['available_columns'],
            'selectedColumns' => $workspace['selected_columns'],
            'filters' => [
                'date_from' => $request->string('date_from')->toString(),
                'date_to' => $request->string('date_to')->toString(),
                'unit_id' => $request->string('unit_id')->toString(),
                'member_id' => $request->string('member_id')->toString(),
                'status' => $request->string('status')->toString() ?: 'all',
                'method' => $request->string('method')->toString() ?: 'all',
                'search' => $request->string('search')->toString(),
            ],
        ]);
    }

    public function export(AttendanceReportFilterRequest $request): StreamedResponse|HttpResponse
    {
        /** @var array<string, mixed> $filters */
        $filters = $request->validated();
        $format = (string) ($filters['format'] ?? 'csv');

        if ($format === 'pdf') {
            $tenant = tenancy()->initialized ? tenant() : null;
            $tenantName = $tenant instanceof Tenant ? $tenant->name : null;

            return $this->attendanceReportService->exportPdf($filters, $tenantName);
        }

        return $this->attendanceReportService->exportCsv($filters);
    }
}
