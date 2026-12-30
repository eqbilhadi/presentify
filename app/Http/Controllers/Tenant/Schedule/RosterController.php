<?php

declare(strict_types=1);

namespace App\Http\Controllers\Tenant\Schedule;

use App\Http\Controllers\Controller;
use App\Http\Requests\Tenant\Schedule\AssignMemberScheduleRequest;
use App\Http\Requests\Tenant\Schedule\BulkAssignScheduleRequest;
use App\Http\Requests\Tenant\Schedule\CopyPreviousWeekRequest;
use App\Http\Requests\Tenant\Schedule\ImportRosterCsvRequest;
use App\Http\Requests\Tenant\Schedule\UpsertScheduleOverrideRequest;
use App\Models\Member;
use App\Models\MemberSchedule;
use App\Models\ScheduleOverride;
use App\Models\User;
use App\Services\Schedule\RosterManagementService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class RosterController extends Controller
{
    public function __construct(
        private readonly RosterManagementService $rosterManagementService,
    ) {}

    public function index(Request $request): Response
    {
        /** @var User $actor */
        $actor = $request->user();
        $weekStart = $request->string('week_start')->toString();
        $unitIdRaw = $request->input('unit_id');
        $unitId = is_numeric($unitIdRaw) ? (int) $unitIdRaw : null;
        $search = $request->string('search')->toString();

        $matrix = $this->rosterManagementService->getWeeklyMatrixData(
            actor: $actor,
            rawWeekStart: $weekStart !== '' ? $weekStart : null,
            unitId: $unitId,
            search: $search !== '' ? $search : null,
        );

        return Inertia::render('tenant/schedules/roster/index', [
            'scope' => $matrix['scope'],
            'scopeLabel' => $matrix['scope_label'],
            'canAssign' => $matrix['can_assign'],
            'weekStart' => $matrix['week_start'],
            'weekEnd' => $matrix['week_end'],
            'previousWeekStart' => $matrix['previous_week_start'],
            'nextWeekStart' => $matrix['next_week_start'],
            'days' => $matrix['days'],
            'rows' => $matrix['rows'],
            'summary' => $matrix['summary'],
            'unitOptions' => $matrix['unit_options'],
            'templateOptions' => $matrix['template_options'],
            'shiftOptions' => $matrix['shift_options'],
            'policyOptions' => $matrix['policy_options'],
            'defaultWeeklyDays' => $matrix['default_weekly_days'],
            'filters' => [
                'week_start' => $matrix['week_start'],
                'unit_id' => $unitId !== null ? (string) $unitId : 'all',
                'search' => $search,
            ],
        ]);
    }

    public function assignMemberSchedule(AssignMemberScheduleRequest $request): RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        /** @var array<string, mixed> $payload */
        $payload = $request->validated();

        /** @var Member $member */
        $member = Member::query()->findOrFail((int) $payload['member_id']);
        $this->rosterManagementService->assignMemberWeeklySchedule($actor, $member, $payload);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Jadwal mingguan untuk \"{$member->name}\" berhasil diperbarui.",
        ]);

        return $this->redirectToWeek($request->string('week_start')->toString());
    }

    public function destroyMemberSchedule(Request $request, MemberSchedule $memberSchedule): RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $this->rosterManagementService->deleteMemberWeeklySchedule($actor, $memberSchedule);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => 'Penetapan jadwal mingguan pegawai berhasil dibatalkan.',
        ]);

        return $this->redirectToWeek($request->string('week_start')->toString());
    }

    public function upsertOverride(UpsertScheduleOverrideRequest $request): RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        /** @var array<string, mixed> $payload */
        $payload = $request->validated();

        /** @var Member $member */
        $member = Member::query()->findOrFail((int) $payload['member_id']);
        $override = $this->rosterManagementService->upsertDateOverride($actor, $member, $payload);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Roster {$override->schedule_date->toDateString()} untuk \"{$member->name}\" berhasil disimpan.",
        ]);

        return $this->redirectToWeek($request->string('week_start')->toString());
    }

    public function destroyOverride(Request $request, ScheduleOverride $scheduleOverride): RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $dateString = $scheduleOverride->schedule_date->toDateString();

        $this->rosterManagementService->deleteDateOverride($actor, $scheduleOverride);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => "Roster tanggal {$dateString} berhasil direset ke jadwal bawaan.",
        ]);

        return $this->redirectToWeek($request->string('week_start')->toString());
    }

    public function bulkAssign(BulkAssignScheduleRequest $request): RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        /** @var array<string, mixed> $payload */
        $payload = $request->validated();

        $result = $this->rosterManagementService->bulkAssign($actor, $payload);

        if ($result['mode'] === 'clear_override') {
            Inertia::flash('toast', [
                'type' => $result['records_written'] > 0 ? 'success' : 'info',
                'message' => $result['records_written'] > 0
                    ? "{$result['records_written']} entri roster tanggal berhasil dibatalkan untuk {$result['affected_members']} pegawai."
                    : 'Tidak ada roster tanggal khusus yang ditemukan pada rentang tersebut.',
            ]);
        } else {
            Inertia::flash('toast', [
                'type' => 'success',
                'message' => "Penetapan massal berhasil diterapkan ke {$result['affected_members']} pegawai ({$result['records_written']} entri).",
            ]);
        }

        return $this->redirectToWeek($request->string('week_start')->toString());
    }

    public function copyPreviousWeek(CopyPreviousWeekRequest $request): RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        /** @var array<string, mixed> $payload */
        $payload = $request->validated();

        $unitId = isset($payload['unit_id']) && is_numeric($payload['unit_id'])
            ? (int) $payload['unit_id']
            : null;
        $overwriteExisting = (bool) ($payload['overwrite_existing'] ?? false);

        $result = $this->rosterManagementService->copyPreviousWeek(
            actor: $actor,
            rawTargetWeekStart: (string) $payload['week_start'],
            unitId: $unitId,
            overwriteExisting: $overwriteExisting,
        );

        Inertia::flash('toast', [
            'type' => $result['copied'] > 0 ? 'success' : 'info',
            'message' => $result['copied'] > 0
                ? "{$result['copied']} entri roster berhasil disalin dari minggu sebelumnya ({$result['skipped']} dilewati)."
                : "Tidak ada entri roster baru yang disalin dari minggu sebelumnya ({$result['skipped']} dilewati).",
        ]);

        return $this->redirectToWeek($result['target_week_start']);
    }

    public function exportCsv(Request $request): StreamedResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $weekStart = $request->string('week_start')->toString();
        $unitIdRaw = $request->input('unit_id');
        $unitId = is_numeric($unitIdRaw) ? (int) $unitIdRaw : null;
        $search = $request->string('search')->toString();
        $templateOnly = $request->boolean('template');

        return $this->rosterManagementService->exportWeeklyCsv(
            actor: $actor,
            rawWeekStart: $weekStart !== '' ? $weekStart : null,
            unitId: $unitId,
            search: $search !== '' ? $search : null,
            templateOnly: $templateOnly,
        );
    }

    public function importCsv(ImportRosterCsvRequest $request): RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        /** @var UploadedFile $file */
        $file = $request->file('file');

        $result = $this->rosterManagementService->importWeeklyCsv($actor, $file);

        Inertia::flash('rosterImportResult', $result);

        if ($result['errors'] !== []) {
            Inertia::flash('toast', [
                'type' => 'error',
                'message' => 'Impor CSV dibatalkan karena ditemukan '.count($result['errors']).' baris tidak valid. Tidak ada data yang disimpan.',
            ]);
        } else {
            Inertia::flash('toast', [
                'type' => 'success',
                'message' => "{$result['imported']} baris roster berhasil diimpor ({$result['skipped']} baris dilewati).",
            ]);
        }

        return $this->redirectToWeek($request->string('week_start')->toString());
    }

    private function redirectToWeek(string $weekStart): RedirectResponse
    {
        if ($weekStart !== '') {
            return to_route('tenant.schedules.roster.index', ['week_start' => $weekStart]);
        }

        return to_route('tenant.schedules.roster.index');
    }
}
