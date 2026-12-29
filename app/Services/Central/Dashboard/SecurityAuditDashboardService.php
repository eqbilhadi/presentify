<?php

declare(strict_types=1);

namespace App\Services\Central\Dashboard;

use App\Models\CentralAuditTrail;
use App\Models\OtpToken;
use App\Models\SsoToken;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Central\CentralAuditTrailService;
use App\Services\Dashboard\DashboardCacheService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class SecurityAuditDashboardService
{
    public const CACHE_SECTION = 'central.security_audit';

    public const RANGE_7D = '7d';

    public const RANGE_14D = '14d';

    public const RANGE_30D = '30d';

    /** @var array<string, int> */
    private const RANGE_DAYS = [
        self::RANGE_7D => 7,
        self::RANGE_14D => 14,
        self::RANGE_30D => 30,
    ];

    /** @var array<int, string> */
    private const SECURITY_ACTIONS = [
        CentralAuditTrail::ACTION_CENTRAL_USER_CREATED,
        CentralAuditTrail::ACTION_CENTRAL_USER_UPDATED,
        CentralAuditTrail::ACTION_CENTRAL_USER_DELETED,
        CentralAuditTrail::ACTION_CENTRAL_ROLE_CREATED,
        CentralAuditTrail::ACTION_CENTRAL_ROLE_UPDATED,
        CentralAuditTrail::ACTION_CENTRAL_ROLE_DELETED,
        CentralAuditTrail::ACTION_IMPERSONATION_STARTED,
    ];

    /** @var array<int, string> */
    private const QUEUE_ACTIONS = [
        CentralAuditTrail::ACTION_QUEUE_RETRIED,
        CentralAuditTrail::ACTION_QUEUE_DELETED,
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
        private readonly DashboardCacheService $dashboardCacheService,
    ) {}

    /**
     * @return '7d'|'14d'|'30d'
     */
    public function normalizeRange(?string $range): string
    {
        return match ($range) {
            self::RANGE_7D => self::RANGE_7D,
            self::RANGE_30D => self::RANGE_30D,
            default => self::RANGE_14D,
        };
    }

    /**
     * Aggregates Central audit logs, OTP/SSO token outcomes, and Central admin 2FA/Passkey posture.
     *
     * @return array{
     *     range: '7d'|'14d'|'30d',
     *     metrics: array{
     *         sensitive_actions_24h: int,
     *         audit_events_in_range: int,
     *         impersonation_sessions_in_range: int,
     *         otp_total: int,
     *         otp_verified: int,
     *         otp_expired_unused: int,
     *         otp_success_rate_percent: float|null,
     *         sso_total: int,
     *         sso_exchanged: int,
     *         sso_expired_unused: int,
     *         sso_impersonation_count: int,
     *         central_admins_total: int,
     *         admins_with_2fa: int,
     *         admins_with_passkeys: int,
     *         admins_with_mfa: int,
     *         mfa_adoption_percent: float,
     *     },
     *     audit_volume_series: array<int, array{
     *         date: string,
     *         label: string,
     *         tenant_ops: int,
     *         security_rbac: int,
     *         queue_ops: int,
     *         total: int,
     *     }>,
     *     auth_failures_series: array<int, array{
     *         date: string,
     *         label: string,
     *         otp_expired: int,
     *         sso_expired: int,
     *         otp_verified: int,
     *         sso_exchanged: int,
     *     }>,
     *     recent_audits: array<int, array{
     *         id: int,
     *         actor_name: string,
     *         actor_email: string|null,
     *         action: string,
     *         action_label: string,
     *         category: 'tenant'|'security'|'queue',
     *         tenant_name: string|null,
     *         summary: string|null,
     *         ip_address: string|null,
     *         created_at: string,
     *     }>,
     *     admin_security_posture: array<int, array{
     *         user_id: int,
     *         name: string,
     *         email: string,
     *         roles: array<int, string>,
     *         has_2fa: bool,
     *         two_factor_confirmed_at: string|null,
     *         passkeys_count: int,
     *         last_passkey_used_at: string|null,
     *         posture_status: 'strong'|'partial'|'at_risk',
     *         posture_label: string,
     *     }>,
     * }
     */
    public function getDashboardData(?string $range = null, bool $forceRefresh = false): array
    {
        $normalizedRange = $this->normalizeRange($range);

        return $this->dashboardCacheService->remember(
            section: self::CACHE_SECTION,
            params: ['range' => $normalizedRange],
            ttlSeconds: DashboardCacheService::TTL_ANALYTICS,
            resolver: fn (): array => $this->computeDashboardData($normalizedRange),
            forceRefresh: $forceRefresh,
            contextOverride: 'central',
        );
    }

    /**
     * @param  '7d'|'14d'|'30d'  $normalizedRange
     * @return array{
     *     range: '7d'|'14d'|'30d',
     *     metrics: array{
     *         sensitive_actions_24h: int,
     *         audit_events_in_range: int,
     *         impersonation_sessions_in_range: int,
     *         otp_total: int,
     *         otp_verified: int,
     *         otp_expired_unused: int,
     *         otp_success_rate_percent: float|null,
     *         sso_total: int,
     *         sso_exchanged: int,
     *         sso_expired_unused: int,
     *         sso_impersonation_count: int,
     *         central_admins_total: int,
     *         admins_with_2fa: int,
     *         admins_with_passkeys: int,
     *         admins_with_mfa: int,
     *         mfa_adoption_percent: float,
     *     },
     *     audit_volume_series: array<int, array{
     *         date: string,
     *         label: string,
     *         tenant_ops: int,
     *         security_rbac: int,
     *         queue_ops: int,
     *         total: int,
     *     }>,
     *     auth_failures_series: array<int, array{
     *         date: string,
     *         label: string,
     *         otp_expired: int,
     *         sso_expired: int,
     *         otp_verified: int,
     *         sso_exchanged: int,
     *     }>,
     *     recent_audits: array<int, array{
     *         id: int,
     *         actor_name: string,
     *         actor_email: string|null,
     *         action: string,
     *         action_label: string,
     *         category: 'tenant'|'security'|'queue',
     *         tenant_name: string|null,
     *         summary: string|null,
     *         ip_address: string|null,
     *         created_at: string,
     *     }>,
     *     admin_security_posture: array<int, array{
     *         user_id: int,
     *         name: string,
     *         email: string,
     *         roles: array<int, string>,
     *         has_2fa: bool,
     *         two_factor_confirmed_at: string|null,
     *         passkeys_count: int,
     *         last_passkey_used_at: string|null,
     *         posture_status: 'strong'|'partial'|'at_risk',
     *         posture_label: string,
     *     }>,
     * }
     */
    private function computeDashboardData(string $normalizedRange): array
    {
        $now = CarbonImmutable::now();
        $days = self::RANGE_DAYS[$normalizedRange];
        $rangeStart = $now->subDays($days - 1)->startOfDay();
        $rangeEnd = $now->endOfDay();
        $last24Hours = $now->subHours(24);

        /** @var array<string, array{date: string, label: string, tenant_ops: int, security_rbac: int, queue_ops: int, total: int}> $auditBuckets */
        $auditBuckets = [];
        /** @var array<string, array{date: string, label: string, otp_expired: int, sso_expired: int, otp_verified: int, sso_exchanged: int}> $authBuckets */
        $authBuckets = [];

        for ($i = $days - 1; $i >= 0; $i--) {
            $day = $now->subDays($i);
            $dateKey = $day->format('Y-m-d');
            $monthLabel = self::MONTH_SHORT_ID[$day->month] ?? $day->format('M');
            $label = $day->format('d').' '.$monthLabel;

            $auditBuckets[$dateKey] = [
                'date' => $dateKey,
                'label' => $label,
                'tenant_ops' => 0,
                'security_rbac' => 0,
                'queue_ops' => 0,
                'total' => 0,
            ];

            $authBuckets[$dateKey] = [
                'date' => $dateKey,
                'label' => $label,
                'otp_expired' => 0,
                'sso_expired' => 0,
                'otp_verified' => 0,
                'sso_exchanged' => 0,
            ];
        }

        $sensitiveActions24h = CentralAuditTrail::query()
            ->where('created_at', '>=', $last24Hours)
            ->count();

        $auditsInRange = CentralAuditTrail::query()
            ->with('tenant:id,name')
            ->whereBetween('created_at', [$rangeStart, $rangeEnd])
            ->orderByDesc('id')
            ->get();

        $auditEventsInRange = 0;
        $impersonationSessionsInRange = 0;
        $recentAudits = [];

        foreach ($auditsInRange as $entry) {
            $auditEventsInRange++;
            $category = $this->resolveAuditCategory($entry->action);

            if ($entry->action === CentralAuditTrail::ACTION_IMPERSONATION_STARTED) {
                $impersonationSessionsInRange++;
            }

            $dateKey = $entry->created_at->format('Y-m-d');
            if (isset($auditBuckets[$dateKey])) {
                $auditBuckets[$dateKey]['total']++;

                if ($category === 'security') {
                    $auditBuckets[$dateKey]['security_rbac']++;
                } elseif ($category === 'queue') {
                    $auditBuckets[$dateKey]['queue_ops']++;
                } else {
                    $auditBuckets[$dateKey]['tenant_ops']++;
                }
            }

            if (count($recentAudits) < 15) {
                $tenant = $entry->tenant;

                $recentAudits[] = [
                    'id' => (int) $entry->id,
                    'actor_name' => $entry->actor_name ?? 'Sistem',
                    'actor_email' => $entry->actor_email,
                    'action' => $entry->action,
                    'action_label' => CentralAuditTrailService::ACTION_LABELS[$entry->action] ?? $entry->action,
                    'category' => $category,
                    'tenant_name' => $tenant instanceof Tenant ? $tenant->name : null,
                    'summary' => $entry->summary,
                    'ip_address' => $entry->ip_address,
                    'created_at' => $entry->created_at->toIso8601String(),
                ];
            }
        }

        $otpTokens = OtpToken::query()
            ->whereBetween('created_at', [$rangeStart, $rangeEnd])
            ->get(['id', 'expires_at', 'used_at', 'created_at']);

        $otpTotal = 0;
        $otpVerified = 0;
        $otpExpiredUnused = 0;

        foreach ($otpTokens as $token) {
            $otpTotal++;
            $dateKey = $token->created_at?->format('Y-m-d');

            if ($token->used_at !== null) {
                $otpVerified++;
                if ($dateKey !== null && isset($authBuckets[$dateKey])) {
                    $authBuckets[$dateKey]['otp_verified']++;
                }
            } elseif ($token->expires_at->lte($now)) {
                $otpExpiredUnused++;
                if ($dateKey !== null && isset($authBuckets[$dateKey])) {
                    $authBuckets[$dateKey]['otp_expired']++;
                }
            }
        }

        $otpSuccessRatePercent = $otpTotal > 0
            ? round(($otpVerified / $otpTotal) * 100, 1)
            : null;

        $ssoTokens = SsoToken::query()
            ->whereBetween('created_at', [$rangeStart, $rangeEnd])
            ->get(['id', 'impersonated_by_user_id', 'expires_at', 'used_at', 'created_at']);

        $ssoTotal = 0;
        $ssoExchanged = 0;
        $ssoExpiredUnused = 0;
        $ssoImpersonationCount = 0;

        foreach ($ssoTokens as $token) {
            $ssoTotal++;
            $dateKey = $token->created_at?->format('Y-m-d');

            if ($token->impersonated_by_user_id !== null) {
                $ssoImpersonationCount++;
            }

            if ($token->used_at !== null) {
                $ssoExchanged++;
                if ($dateKey !== null && isset($authBuckets[$dateKey])) {
                    $authBuckets[$dateKey]['sso_exchanged']++;
                }
            } elseif ($token->expires_at->lte($now)) {
                $ssoExpiredUnused++;
                if ($dateKey !== null && isset($authBuckets[$dateKey])) {
                    $authBuckets[$dateKey]['sso_expired']++;
                }
            }
        }

        [
            'posture_rows' => $adminSecurityPosture,
            'total_admins' => $centralAdminsTotal,
            'admins_with_2fa' => $adminsWith2fa,
            'admins_with_passkeys' => $adminsWithPasskeys,
            'admins_with_mfa' => $adminsWithMfa,
        ] = $this->buildCentralAdminSecurityPosture();

        $mfaAdoptionPercent = $centralAdminsTotal > 0
            ? round(($adminsWithMfa / $centralAdminsTotal) * 100, 1)
            : 0.0;

        return [
            'range' => $normalizedRange,
            'metrics' => [
                'sensitive_actions_24h' => $sensitiveActions24h,
                'audit_events_in_range' => $auditEventsInRange,
                'impersonation_sessions_in_range' => $impersonationSessionsInRange,
                'otp_total' => $otpTotal,
                'otp_verified' => $otpVerified,
                'otp_expired_unused' => $otpExpiredUnused,
                'otp_success_rate_percent' => $otpSuccessRatePercent,
                'sso_total' => $ssoTotal,
                'sso_exchanged' => $ssoExchanged,
                'sso_expired_unused' => $ssoExpiredUnused,
                'sso_impersonation_count' => $ssoImpersonationCount,
                'central_admins_total' => $centralAdminsTotal,
                'admins_with_2fa' => $adminsWith2fa,
                'admins_with_passkeys' => $adminsWithPasskeys,
                'admins_with_mfa' => $adminsWithMfa,
                'mfa_adoption_percent' => $mfaAdoptionPercent,
            ],
            'audit_volume_series' => array_values($auditBuckets),
            'auth_failures_series' => array_values($authBuckets),
            'recent_audits' => $recentAudits,
            'admin_security_posture' => $adminSecurityPosture,
        ];
    }

    /**
     * @return 'tenant'|'security'|'queue'
     */
    private function resolveAuditCategory(string $action): string
    {
        if (in_array($action, self::SECURITY_ACTIONS, true)) {
            return 'security';
        }

        if (in_array($action, self::QUEUE_ACTIONS, true)) {
            return 'queue';
        }

        return 'tenant';
    }

    /**
     * Evaluates 2FA and Passkey adoption for every user holding a Central role.
     *
     * @return array{
     *     posture_rows: array<int, array{
     *         user_id: int,
     *         name: string,
     *         email: string,
     *         roles: array<int, string>,
     *         has_2fa: bool,
     *         two_factor_confirmed_at: string|null,
     *         passkeys_count: int,
     *         last_passkey_used_at: string|null,
     *         posture_status: 'strong'|'partial'|'at_risk',
     *         posture_label: string,
     *     }>,
     *     total_admins: int,
     *     admins_with_2fa: int,
     *     admins_with_passkeys: int,
     *     admins_with_mfa: int,
     * }
     */
    private function buildCentralAdminSecurityPosture(): array
    {
        $centralConnection = (string) config('tenancy.database.central_connection', config('database.default'));
        $modelHasRolesTable = (string) config('permission.table_names.model_has_roles', 'rbac_model_has_roles');
        $rolesTable = (string) config('permission.table_names.roles', 'rbac_roles');

        $roleAssignments = DB::connection($centralConnection)
            ->table($modelHasRolesTable)
            ->join($rolesTable, "{$rolesTable}.id", '=', "{$modelHasRolesTable}.role_id")
            ->where("{$modelHasRolesTable}.model_type", User::class)
            ->get([
                "{$modelHasRolesTable}.model_id as user_id",
                "{$rolesTable}.name as role_name",
            ]);

        /** @var array<int, array<int, string>> $rolesByUserId */
        $rolesByUserId = [];
        foreach ($roleAssignments as $assignment) {
            if (! isset($assignment->user_id, $assignment->role_name)) {
                continue;
            }

            $userId = (int) $assignment->user_id;
            $roleName = (string) $assignment->role_name;

            if (! isset($rolesByUserId[$userId])) {
                $rolesByUserId[$userId] = [];
            }

            if (! in_array($roleName, $rolesByUserId[$userId], true)) {
                $rolesByUserId[$userId][] = $roleName;
            }
        }

        $adminUserIds = array_keys($rolesByUserId);
        if ($adminUserIds === []) {
            return [
                'posture_rows' => [],
                'total_admins' => 0,
                'admins_with_2fa' => 0,
                'admins_with_passkeys' => 0,
                'admins_with_mfa' => 0,
            ];
        }

        /** @var array<int, array{count: int, last_used_at: string|null}> $passkeysByUserId */
        $passkeysByUserId = [];
        if (Schema::connection($centralConnection)->hasTable('passkeys')) {
            $passkeyRows = DB::connection($centralConnection)
                ->table('passkeys')
                ->whereIn('user_id', $adminUserIds)
                ->get(['user_id', 'last_used_at']);

            foreach ($passkeyRows as $passkeyRow) {
                if (! isset($passkeyRow->user_id)) {
                    continue;
                }

                $userId = (int) $passkeyRow->user_id;
                if (! isset($passkeysByUserId[$userId])) {
                    $passkeysByUserId[$userId] = [
                        'count' => 0,
                        'last_used_at' => null,
                    ];
                }

                $passkeysByUserId[$userId]['count']++;

                if (isset($passkeyRow->last_used_at) && is_string($passkeyRow->last_used_at)) {
                    $usedIso = CarbonImmutable::parse($passkeyRow->last_used_at)->toIso8601String();
                    $currentLast = $passkeysByUserId[$userId]['last_used_at'];
                    if ($currentLast === null || $usedIso > $currentLast) {
                        $passkeysByUserId[$userId]['last_used_at'] = $usedIso;
                    }
                }
            }
        }

        $adminUsers = User::query()
            ->whereIn('id', $adminUserIds)
            ->orderBy('name')
            ->get([
                'id',
                'name',
                'email',
                'two_factor_secret',
                'two_factor_confirmed_at',
            ]);

        $postureRows = [];
        $adminsWith2fa = 0;
        $adminsWithPasskeys = 0;
        $adminsWithMfa = 0;

        foreach ($adminUsers as $adminUser) {
            $userId = (int) $adminUser->id;
            $has2fa = $adminUser->two_factor_secret !== null
                && $adminUser->two_factor_confirmed_at !== null;
            $passkeysCount = $passkeysByUserId[$userId]['count'] ?? 0;
            $lastPasskeyUsedAt = $passkeysByUserId[$userId]['last_used_at'] ?? null;

            if ($has2fa) {
                $adminsWith2fa++;
            }

            if ($passkeysCount > 0) {
                $adminsWithPasskeys++;
            }

            if ($has2fa || $passkeysCount > 0) {
                $adminsWithMfa++;
            }

            if ($has2fa && $passkeysCount > 0) {
                $postureStatus = 'strong';
                $postureLabel = '2FA + Passkey';
            } elseif ($has2fa) {
                $postureStatus = 'partial';
                $postureLabel = '2FA Aktif';
            } elseif ($passkeysCount > 0) {
                $postureStatus = 'partial';
                $postureLabel = 'Passkey Aktif';
            } else {
                $postureStatus = 'at_risk';
                $postureLabel = 'Belum Terlindungi';
            }

            $roles = $rolesByUserId[$userId] ?? [];
            sort($roles);

            $postureRows[] = [
                'user_id' => $userId,
                'name' => $adminUser->name,
                'email' => $adminUser->email,
                'roles' => $roles,
                'has_2fa' => $has2fa,
                'two_factor_confirmed_at' => $adminUser->two_factor_confirmed_at?->toIso8601String(),
                'passkeys_count' => $passkeysCount,
                'last_passkey_used_at' => $lastPasskeyUsedAt,
                'posture_status' => $postureStatus,
                'posture_label' => $postureLabel,
            ];
        }

        // Surface unprotected admin accounts first so operators can prioritize MFA enforcement.
        usort($postureRows, static function (array $a, array $b): int {
            $priority = ['at_risk' => 0, 'partial' => 1, 'strong' => 2];
            $diff = $priority[$a['posture_status']] <=> $priority[$b['posture_status']];
            if ($diff !== 0) {
                return $diff;
            }

            return strcasecmp($a['name'], $b['name']);
        });

        return [
            'posture_rows' => $postureRows,
            'total_admins' => count($postureRows),
            'admins_with_2fa' => $adminsWith2fa,
            'admins_with_passkeys' => $adminsWithPasskeys,
            'admins_with_mfa' => $adminsWithMfa,
        ];
    }
}
