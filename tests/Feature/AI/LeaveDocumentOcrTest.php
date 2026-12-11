<?php

declare(strict_types=1);

use App\Jobs\AI\ProcessLeaveDocumentOcrJob;
use App\Models\AiQuota;
use App\Models\AiUsageLog;
use App\Models\LeaveRequest;
use App\Models\Member;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\Unit;
use App\Models\User;
use App\Models\Workflow;
use App\Services\AI\Data\AiResponse;
use App\Services\AI\DocumentOcrService;
use App\Services\AI\Drivers\MockAiDriver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\PermissionRegistrar;
use Stancl\Tenancy\Middleware\ScopeSessions;

uses(RefreshDatabase::class);

/** @var array<int, Tenant> */
$createdTenants = [];

afterEach(function () use (&$createdTenants): void {
    MockAiDriver::resetFake();

    if (tenancy()->initialized) {
        tenancy()->end();
    }

    DB::purge('tenant');
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    foreach ($createdTenants as $tenant) {
        File::deleteDirectory(storage_path('tenant'.$tenant->getTenantKey()));
        $tenant->delete();
    }

    $createdTenants = [];
});

/**
 * @param  array<int, Tenant>  $createdTenants
 * @return array{
 *     tenant: Tenant,
 *     baseUrl: string,
 *     unit: Unit,
 *     leaderUser: User,
 *     leaderMember: Member,
 *     staffUser: User,
 *     staffMember: Member,
 *     otherStaffUser: User,
 *     otherStaffMember: Member,
 * }
 */
function setupOcrLeaveTenant(array &$createdTenants, string $prefix = 'ocr'): array
{
    $slug = $prefix.uniqid();
    $tenant = Tenant::create([
        'name' => 'Instansi '.$slug,
        'slug' => $slug,
        'is_active' => true,
        'contact_email' => 'kontak@'.$slug.'.go.id',
    ]);
    $tenant->domains()->create(['domain' => $slug]);
    $createdTenants[] = $tenant;

    $leaderUser = User::factory()->create(['name' => 'Kepala Bidang']);
    $staffUser = User::factory()->create(['name' => 'Pegawai Pemohon']);
    $otherStaffUser = User::factory()->create(['name' => 'Pegawai Lain']);

    foreach ([$leaderUser, $staffUser, $otherStaffUser] as $user) {
        TenantUser::create([
            'tenant_id' => $tenant->id,
            'user_id' => $user->id,
            'is_active' => true,
        ]);
    }

    tenancy()->initialize($tenant);

    $verifierRole = Role::query()->where('name', 'verifier')->where('guard_name', 'web')->firstOrFail();
    $memberRole = Role::query()->where('name', 'member')->where('guard_name', 'web')->firstOrFail();

    $leaderUser->assignRole($verifierRole);
    $staffUser->assignRole($memberRole);
    $otherStaffUser->assignRole($memberRole);

    $unit = Unit::query()->create([
        'name' => 'Bidang Pelayanan Publik',
        'code' => 'YLP',
        'is_active' => true,
    ]);

    $leaderMember = Member::query()->create([
        'global_user_id' => $leaderUser->id,
        'unit_id' => $unit->id,
        'nip' => 'LDR-OCR',
        'name' => $leaderUser->name,
        'status' => 'active',
        'is_active' => true,
    ]);
    $unit->update(['leader_member_id' => $leaderMember->id]);

    $staffMember = Member::query()->create([
        'global_user_id' => $staffUser->id,
        'unit_id' => $unit->id,
        'nip' => 'STF-OCR-1',
        'name' => $staffUser->name,
        'status' => 'active',
        'is_active' => true,
    ]);

    $otherStaffMember = Member::query()->create([
        'global_user_id' => $otherStaffUser->id,
        'unit_id' => $unit->id,
        'nip' => 'STF-OCR-2',
        'name' => $otherStaffUser->name,
        'status' => 'active',
        'is_active' => true,
    ]);

    Workflow::query()->create([
        'name' => 'Alur Persetujuan Izin OCR',
        'code' => 'WF-OCR',
        'target_type' => Workflow::TARGET_LEAVE_REQUEST,
        'steps_json' => [
            [
                'step' => 1,
                'name' => 'Persetujuan Atasan Unit',
                'approver_type' => Workflow::APPROVER_UNIT_LEADER,
                'allow_delegation' => true,
                'auto_skip_if_requester_is_approver' => true,
            ],
        ],
        'priority' => 10,
        'is_default' => true,
        'is_active' => true,
    ]);

    app(PermissionRegistrar::class)->forgetCachedPermissions();
    tenancy()->end();

    return [
        'tenant' => $tenant,
        'baseUrl' => "http://{$tenant->slug}.presentify.test",
        'unit' => $unit,
        'leaderUser' => $leaderUser,
        'leaderMember' => $leaderMember,
        'staffUser' => $staffUser,
        'staffMember' => $staffMember,
        'otherStaffUser' => $otherStaffUser,
        'otherStaffMember' => $otherStaffMember,
    ];
}

it('previews OCR extraction, detects date mismatches, enforces permissions, and handles quota limits', function () use (&$createdTenants): void {
    $ctx = setupOcrLeaveTenant($createdTenants, 'ocrp');

    // Central domain must return 404.
    $this->actingAs($ctx['staffUser'])
        ->postJson('http://presentify.test/leave-requests/ocr-preview', [
            'attachment' => UploadedFile::fake()->image('surat-dokter.jpg', 400, 300),
        ])
        ->assertNotFound();

    // Unsupported file type must fail validation.
    $this->actingAs($ctx['staffUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$ctx['baseUrl']}/leave-requests/ocr-preview", [
            'attachment' => UploadedFile::fake()->create('catatan.txt', 10, 'text/plain'),
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['attachment']);

    // Valid image preview via mock driver returns extracted metadata & logs central AI usage.
    $this->actingAs($ctx['staffUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$ctx['baseUrl']}/leave-requests/ocr-preview", [
            'attachment' => UploadedFile::fake()->image('surat-dokter.png', 400, 300),
            'request_type' => LeaveRequest::TYPE_SICK,
            'start_date' => '2026-12-11',
            'end_date' => '2026-12-12',
        ])
        ->assertOk()
        ->assertJsonPath('ocr.status', 'completed')
        ->assertJsonPath('ocr.document_type', 'sick_letter')
        ->assertJsonPath('ocr.suggested_request_type', LeaveRequest::TYPE_SICK)
        ->assertJsonPath('ocr.extracted_start_date', '2026-12-11')
        ->assertJsonPath('ocr.extracted_end_date', '2026-12-12')
        ->assertJsonPath('ocr.date_mismatch', false);

    $usageLog = AiUsageLog::query()
        ->where('tenant_id', $ctx['tenant']->id)
        ->where('feature', AiUsageLog::FEATURE_OCR_DOCUMENT)
        ->latest('id')
        ->first();

    expect($usageLog)->not->toBeNull()
        ->and($usageLog->status)->toBe(AiUsageLog::STATUS_SUCCESS)
        ->and($usageLog->user_id)->toBe($ctx['staffUser']->id);

    // Date mismatch detection when extracted document dates differ from form dates.
    MockAiDriver::fake(fn (): AiResponse => new AiResponse(
        text: '{"document_type":"official_travel_order","document_number":"SPT/09/2026","issuer_name":"Sekretariat Daerah","extracted_start_date":"2026-12-10","extracted_end_date":"2026-12-11","patient_or_employee_name":"Pegawai Pemohon","summary_reason":"Tugas luar kota","confidence":0.91}',
        json: [
            'document_type' => 'official_travel_order',
            'document_number' => 'SPT/09/2026',
            'issuer_name' => 'Sekretariat Daerah',
            'extracted_start_date' => '2026-12-10',
            'extracted_end_date' => '2026-12-11',
            'patient_or_employee_name' => 'Pegawai Pemohon',
            'summary_reason' => 'Tugas luar kota',
            'confidence' => 0.91,
        ],
        model: 'mock-ocr-mismatch',
        promptTokens: 50,
        completionTokens: 30,
    ));

    $this->actingAs($ctx['staffUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$ctx['baseUrl']}/leave-requests/ocr-preview", [
            'attachment' => UploadedFile::fake()->createWithContent('spt.pdf', '%PDF-1.4 Surat Perintah Tugas 2026-12-10 s.d. 2026-12-11'),
            'request_type' => LeaveRequest::TYPE_OFFICIAL_TRAVEL,
            'start_date' => '2026-12-14',
            'end_date' => '2026-12-15',
        ])
        ->assertOk()
        ->assertJsonPath('ocr.document_number', 'SPT/09/2026')
        ->assertJsonPath('ocr.date_mismatch', true);

    // Exhausted tenant AI quota must return 429 cleanly.
    AiQuota::query()->updateOrCreate(
        ['tenant_id' => $ctx['tenant']->id, 'period_month' => now()->format('Y-m')],
        ['monthly_token_limit' => 10, 'tokens_used' => 10, 'is_enabled' => true],
    );

    $this->actingAs($ctx['staffUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->postJson("{$ctx['baseUrl']}/leave-requests/ocr-preview", [
            'attachment' => UploadedFile::fake()->image('surat.webp', 300, 300),
        ])
        ->assertStatus(429);
});

it('uploads attachment to isolated tenant disk, dispatches OCR job, populates ocr_payload, and restricts attachment downloads', function () use (&$createdTenants): void {
    $ctxA = setupOcrLeaveTenant($createdTenants, 'ocra');
    $ctxB = setupOcrLeaveTenant($createdTenants, 'ocrb');

    Queue::fake([ProcessLeaveDocumentOcrJob::class]);

    $pdfFile = UploadedFile::fake()->createWithContent('surat-sakit.pdf', '%PDF-1.4 Surat Keterangan Dokter Klinik Pratama Sehat');

    $this->actingAs($ctxA['staffUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->post("{$ctxA['baseUrl']}/leave-requests", [
            'request_type' => LeaveRequest::TYPE_SICK,
            'start_date' => '2026-12-15',
            'end_date' => '2026-12-16',
            'reason' => 'Demam tinggi disertai surat keterangan dokter klinik.',
            'attachment' => $pdfFile,
        ])
        ->assertRedirect("{$ctxA['baseUrl']}/leave-requests");

    tenancy()->initialize($ctxA['tenant']);
    $leaveRequest = LeaveRequest::query()->firstOrFail();
    $attachmentPath = $leaveRequest->attachment_path;

    expect($attachmentPath)->not->toBeNull()
        ->and(Storage::disk('local')->exists((string) $attachmentPath))->toBeTrue();

    Queue::assertPushed(ProcessLeaveDocumentOcrJob::class, function (ProcessLeaveDocumentOcrJob $job) use ($leaveRequest, $ctxA): bool {
        return $job->leaveRequestId === $leaveRequest->id
            && $job->actorUserId === $ctxA['staffUser']->id
            && $job->tenantId === $ctxA['tenant']->id;
    });
    tenancy()->end();

    // Tenant B must NOT see Tenant A's attachment file on Tenant B's local disk.
    tenancy()->initialize($ctxB['tenant']);
    expect(Storage::disk('local')->exists((string) $attachmentPath))->toBeFalse();
    tenancy()->end();

    // Run ProcessLeaveDocumentOcrJob outside active tenancy (simulating async queue worker) with date mismatch.
    MockAiDriver::fake(fn (): AiResponse => new AiResponse(
        text: '{"document_type":"sick_letter","document_number":"SKD-778","issuer_name":"Klinik Pratama Sehat","extracted_start_date":"2026-12-15","extracted_end_date":"2026-12-18","patient_or_employee_name":"Pegawai Pemohon","summary_reason":"Istirahat 4 hari","confidence":0.89}',
        json: [
            'document_type' => 'sick_letter',
            'document_number' => 'SKD-778',
            'issuer_name' => 'Klinik Pratama Sehat',
            'extracted_start_date' => '2026-12-15',
            'extracted_end_date' => '2026-12-18',
            'patient_or_employee_name' => 'Pegawai Pemohon',
            'summary_reason' => 'Istirahat 4 hari',
            'confidence' => 0.89,
        ],
        model: 'mock-ocr-job',
        promptTokens: 60,
        completionTokens: 35,
    ));

    $job = new ProcessLeaveDocumentOcrJob(
        leaveRequestId: $leaveRequest->id,
        actorUserId: $ctxA['staffUser']->id,
        tenantId: $ctxA['tenant']->id,
    );
    $job->handle(app(DocumentOcrService::class));

    expect(tenancy()->initialized)->toBeFalse();

    tenancy()->initialize($ctxA['tenant']);
    $leaveRequest->refresh();
    expect($leaveRequest->ocr_payload)->toBeArray()
        ->and($leaveRequest->ocr_payload['status'] ?? null)->toBe('completed')
        ->and($leaveRequest->ocr_payload['document_number'] ?? null)->toBe('SKD-778')
        ->and($leaveRequest->ocr_payload['issuer_name'] ?? null)->toBe('Klinik Pratama Sehat')
        ->and($leaveRequest->ocr_payload['date_mismatch'] ?? null)->toBeTrue();
    tenancy()->end();

    // Requester sees attachment & OCR metadata on /leave-requests workspace.
    $this->actingAs($ctxA['staffUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->get("{$ctxA['baseUrl']}/leave-requests")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/attendance/leave-requests/index')
            ->where('leaveRequests.0.id', $leaveRequest->id)
            ->where('leaveRequests.0.has_attachment', true)
            ->where('leaveRequests.0.ocr_payload.status', 'completed')
            ->where('leaveRequests.0.ocr_payload.document_number', 'SKD-778')
            ->where('leaveRequests.0.ocr_payload.date_mismatch', true)
        );

    // Verifier sees attachment & OCR validation metadata on /approvals inbox.
    $this->actingAs($ctxA['leaderUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->get("{$ctxA['baseUrl']}/approvals")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('tenant/workflow/approvals/index')
            ->where('items.0.leave_request.id', $leaveRequest->id)
            ->where('items.0.leave_request.has_attachment', true)
            ->where('items.0.leave_request.ocr_payload.status', 'completed')
            ->where('items.0.leave_request.ocr_payload.document_number', 'SKD-778')
            ->where('items.0.leave_request.ocr_payload.date_mismatch', true)
        );

    // Requester can download their own attachment.
    $this->actingAs($ctxA['staffUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->get("{$ctxA['baseUrl']}/leave-requests/{$leaveRequest->id}/attachment")
        ->assertOk();

    // Assigned unit leader / verifier can also preview/download the attachment.
    $this->actingAs($ctxA['leaderUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->get("{$ctxA['baseUrl']}/leave-requests/{$leaveRequest->id}/attachment?inline=1")
        ->assertOk();

    // Unrelated colleague in same tenant is denied with 403.
    $this->actingAs($ctxA['otherStaffUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->get("{$ctxA['baseUrl']}/leave-requests/{$leaveRequest->id}/attachment")
        ->assertForbidden();

    // Tenant B user cannot access Tenant A's leave request ID on Tenant B subdomain (404).
    $this->actingAs($ctxB['leaderUser'])
        ->withoutMiddleware(ScopeSessions::class)
        ->get("{$ctxB['baseUrl']}/leave-requests/{$leaveRequest->id}/attachment")
        ->assertNotFound();
});
