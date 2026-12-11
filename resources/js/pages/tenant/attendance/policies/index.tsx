import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import {
    AlertCircle,
    AlertTriangle,
    BookOpen,
    ListPlus,
    MapPin,
    Pencil,
    Plus,
    Power,
    Search,
    Trash2,
    X,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import InputError from '@/components/input-error';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { usePermission } from '@/hooks/use-permission';
import { useTerminology } from '@/hooks/use-terminology';
import {
    AI_POLICY_DRAFT_READY_EVENT,
    consumePendingAiPolicyDraft,
} from '@/lib/ai-policy-draft';
import {
    destroy as destroyPolicyRoute,
    index as policiesIndexRoute,
    store as storePolicyRoute,
    toggleStatus as togglePolicyStatusRoute,
    update as updatePolicyRoute,
} from '@/routes/tenant/policies';
import { edit as editCustomFieldsRoute } from '@/routes/tenant/policies/custom-fields';
import type {
    AiPolicyDraftPayload,
    AttendanceMethod,
    AttendancePolicyItem,
    AttendancePolicyRules,
    AttendancePolicySummary,
    AttendanceWorkPattern,
    MemberUnitOption,
    PolicyOptionItem,
    ShiftScheduleRule,
    StoredAiPolicyDraft,
    TenancyState,
} from '@/types';

type Props = {
    policies: AttendancePolicyItem[];
    summary: AttendancePolicySummary;
    unitOptions: MemberUnitOption[];
    patternOptions: PolicyOptionItem[];
    methodOptions: PolicyOptionItem[];
    timezoneOptions: Array<{ value: string; label: string }>;
    defaultRulesTemplate: AttendancePolicyRules;
    filters: {
        search: string;
        pattern: string;
        status: string;
    };
};

type PolicyFormState = {
    name: string;
    code: string;
    description: string;
    unit_id: string;
    target_position: string;
    work_pattern: AttendanceWorkPattern;
    timezone: string;
    priority: string;
    is_default: boolean;
    is_active: boolean;
    allowed_methods: AttendanceMethod[];
    working_days: number[];
    late_tolerance_minutes: string;
    monthly_late_tolerance_minutes: string;
    fixed_start_time: string;
    fixed_end_time: string;
    fixed_break_minutes: string;
    shifts: ShiftScheduleRule[];
    flexi_required_daily_minutes: string;
    flexi_earliest_check_in: string;
    flexi_latest_check_in: string;
    geofence_enabled: boolean;
    geofence_latitude: string;
    geofence_longitude: string;
    geofence_radius_meters: string;
    allowed_ips_text: string;
};

const WEEK_DAYS: Array<{ value: number; label: string }> = [
    { value: 1, label: 'Sen' },
    { value: 2, label: 'Sel' },
    { value: 3, label: 'Rab' },
    { value: 4, label: 'Kam' },
    { value: 5, label: 'Jum' },
    { value: 6, label: 'Sab' },
    { value: 7, label: 'Min' },
];

const PATTERN_LABELS: Record<AttendanceWorkPattern, string> = {
    fixed: 'Jam Tetap',
    shift: 'Shift Bergilir',
    flexi: 'Flexi-Time',
};

const METHOD_LABELS: Record<AttendanceMethod, string> = {
    gps_selfie: 'GPS + Selfie',
    wifi_ip: 'WiFi / IP',
    qr_kiosk: 'QR Kiosk',
    browser_remote: 'Browser Remote',
};

function summarizeSchedule(policy: AttendancePolicyItem): string {
    if (policy.work_pattern === 'fixed' && policy.rules_json.fixed) {
        return `${policy.rules_json.fixed.start_time} s.d. ${policy.rules_json.fixed.end_time}`;
    }

    if (policy.work_pattern === 'shift') {
        const count = policy.rules_json.shifts?.length ?? 0;

        return `${count} jadwal shift`;
    }

    if (policy.work_pattern === 'flexi' && policy.rules_json.flexi) {
        return `${policy.rules_json.flexi.required_daily_minutes} menit/hari (${policy.rules_json.flexi.earliest_check_in} s.d. ${policy.rules_json.flexi.latest_check_in})`;
    }

    return 'Terjadwal';
}

function formatTimezoneShort(timezone?: string): string {
    switch (timezone) {
        case 'Asia/Makassar':
            return 'WITA';
        case 'Asia/Jayapura':
            return 'WIT';
        case 'Asia/Jakarta':
        case undefined:
        case '':
            return 'WIB';
        default:
            return timezone;
    }
}

export default function AttendancePolicyIndex({
    policies,
    summary,
    unitOptions,
    patternOptions,
    methodOptions,
    timezoneOptions,
    defaultRulesTemplate,
    filters,
}: Props) {
    const { props: sharedProps } = usePage<{ tenancy?: TenancyState }>();
    const tenantSlug = sharedProps.tenancy?.current?.slug ?? null;
    const { can } = usePermission();
    const canCreate = can('policies.create');
    const canUpdate = can('policies.update');
    const canDelete = can('policies.delete');

    const unitLabel = useTerminology('unit', 'Unit Kerja');
    const attendanceLabel = useTerminology('attendance', 'Presensi');

    const [search, setSearch] = useState(filters.search);
    const [patternFilter, setPatternFilter] = useState(
        filters.pattern || 'all',
    );
    const [statusFilter, setStatusFilter] = useState(filters.status || 'all');
    const [isFiltering, setIsFiltering] = useState(false);
    const [togglingId, setTogglingId] = useState<number | null>(null);

    const [formDialogOpen, setFormDialogOpen] = useState(false);
    const [editingPolicy, setEditingPolicy] =
        useState<AttendancePolicyItem | null>(null);
    const [aiDraftNotice, setAiDraftNotice] = useState<Pick<
        StoredAiPolicyDraft,
        'summary' | 'warnings'
    > | null>(null);

    const buildInitialForm = (
        policy: AttendancePolicyItem | AiPolicyDraftPayload | null,
    ): PolicyFormState => {
        const rules = policy?.rules_json ?? defaultRulesTemplate;

        return {
            name: policy?.name ?? '',
            code: policy?.code ?? '',
            description: policy?.description ?? '',
            unit_id:
                policy?.unit_id !== null && policy?.unit_id !== undefined
                    ? String(policy.unit_id)
                    : 'none',
            target_position: policy?.target_position ?? '',
            work_pattern: policy?.work_pattern ?? 'fixed',
            timezone:
                rules.timezone ??
                defaultRulesTemplate.timezone ??
                'Asia/Jakarta',
            priority: String(policy?.priority ?? 100),
            is_default: policy?.is_default ?? false,
            is_active: policy?.is_active ?? true,
            allowed_methods: [
                ...(rules.allowed_methods ??
                    defaultRulesTemplate.allowed_methods),
            ],
            working_days: [
                ...(rules.working_days ?? defaultRulesTemplate.working_days),
            ],
            late_tolerance_minutes: String(
                rules.late_tolerance_minutes ??
                    defaultRulesTemplate.late_tolerance_minutes,
            ),
            monthly_late_tolerance_minutes: String(
                rules.monthly_late_tolerance_minutes ??
                    defaultRulesTemplate.monthly_late_tolerance_minutes,
            ),
            fixed_start_time:
                rules.fixed?.start_time ??
                defaultRulesTemplate.fixed?.start_time ??
                '08:00',
            fixed_end_time:
                rules.fixed?.end_time ??
                defaultRulesTemplate.fixed?.end_time ??
                '16:30',
            fixed_break_minutes: String(
                rules.fixed?.break_minutes ??
                    defaultRulesTemplate.fixed?.break_minutes ??
                    60,
            ),
            shifts:
                rules.shifts && rules.shifts.length > 0
                    ? rules.shifts.map((shift) => ({ ...shift }))
                    : (defaultRulesTemplate.shifts ?? []).map((shift) => ({
                          ...shift,
                      })),
            flexi_required_daily_minutes: String(
                rules.flexi?.required_daily_minutes ??
                    defaultRulesTemplate.flexi?.required_daily_minutes ??
                    480,
            ),
            flexi_earliest_check_in:
                rules.flexi?.earliest_check_in ??
                defaultRulesTemplate.flexi?.earliest_check_in ??
                '06:30',
            flexi_latest_check_in:
                rules.flexi?.latest_check_in ??
                defaultRulesTemplate.flexi?.latest_check_in ??
                '10:30',
            geofence_enabled: rules.geofence?.enabled ?? false,
            geofence_latitude:
                rules.geofence?.latitude !== null &&
                rules.geofence?.latitude !== undefined
                    ? String(rules.geofence.latitude)
                    : '',
            geofence_longitude:
                rules.geofence?.longitude !== null &&
                rules.geofence?.longitude !== undefined
                    ? String(rules.geofence.longitude)
                    : '',
            geofence_radius_meters: String(
                rules.geofence?.radius_meters ?? 150,
            ),
            allowed_ips_text: (rules.allowed_ips ?? []).join(', '),
        };
    };

    const policyForm = useForm<PolicyFormState>(buildInitialForm(null));

    const [deletingPolicy, setDeletingPolicy] =
        useState<AttendancePolicyItem | null>(null);
    const [deleting, setDeleting] = useState(false);
    const [actionError, setActionError] = useState<string | null>(null);
    const [geoCapturing, setGeoCapturing] = useState(false);
    const [geoCaptureError, setGeoCaptureError] = useState<string | null>(null);

    useEffect(() => {
        if (!canCreate || !tenantSlug) {
            return;
        }

        const loadPendingDraft = () => {
            const pending = consumePendingAiPolicyDraft(tenantSlug);
            if (!pending) {
                return;
            }

            setEditingPolicy(null);
            setGeoCaptureError(null);
            policyForm.clearErrors();
            policyForm.setData(buildInitialForm(pending.draft));
            setAiDraftNotice({
                summary: pending.summary,
                warnings: pending.warnings,
            });
            setFormDialogOpen(true);
        };

        loadPendingDraft();
        window.addEventListener(AI_POLICY_DRAFT_READY_EVENT, loadPendingDraft);

        return () =>
            window.removeEventListener(
                AI_POLICY_DRAFT_READY_EVENT,
                loadPendingDraft,
            );
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [canCreate, tenantSlug]);

    const hasActiveFilter =
        filters.search.trim() !== '' ||
        filters.pattern !== 'all' ||
        filters.status !== 'all';

    function applyFilters(
        nextSearch: string,
        nextPattern: string,
        nextStatus: string,
    ) {
        setIsFiltering(true);
        router.get(
            policiesIndexRoute.url({
                query: {
                    ...(nextSearch.trim() !== ''
                        ? { search: nextSearch.trim() }
                        : {}),
                    ...(nextPattern !== 'all' ? { pattern: nextPattern } : {}),
                    ...(nextStatus !== 'all' ? { status: nextStatus } : {}),
                },
            }),
            {},
            {
                preserveState: true,
                replace: true,
                onFinish: () => setIsFiltering(false),
            },
        );
    }

    function handleSearchSubmit(event: React.FormEvent) {
        event.preventDefault();
        applyFilters(search, patternFilter, statusFilter);
    }

    function handleResetFilters() {
        setSearch('');
        setPatternFilter('all');
        setStatusFilter('all');
        applyFilters('', 'all', 'all');
    }

    function openCreateDialog() {
        setEditingPolicy(null);
        setAiDraftNotice(null);
        setGeoCaptureError(null);
        policyForm.clearErrors();
        policyForm.setData(buildInitialForm(null));
        setFormDialogOpen(true);
    }

    function openEditDialog(policy: AttendancePolicyItem) {
        setEditingPolicy(policy);
        setAiDraftNotice(null);
        setGeoCaptureError(null);
        policyForm.clearErrors();
        policyForm.setData(buildInitialForm(policy));
        setFormDialogOpen(true);
    }

    function captureCurrentOfficeLocation() {
        if (typeof navigator === 'undefined' || !('geolocation' in navigator)) {
            setGeoCaptureError(
                'Browser tidak mendukung Geolocation API untuk mengambil koordinat.',
            );
            return;
        }

        setGeoCapturing(true);
        setGeoCaptureError(null);

        navigator.geolocation.getCurrentPosition(
            (position) => {
                policyForm.setData((prev) => ({
                    ...prev,
                    geofence_enabled: true,
                    geofence_latitude: position.coords.latitude.toFixed(6),
                    geofence_longitude: position.coords.longitude.toFixed(6),
                }));
                setGeoCapturing(false);
            },
            (err) => {
                if (err.code === err.PERMISSION_DENIED) {
                    setGeoCaptureError(
                        'Izin lokasi ditolak browser. Anda dapat mengisi Latitude dan Longitude secara manual.',
                    );
                } else {
                    setGeoCaptureError(
                        'Gagal membaca koordinat GPS saat ini. Silakan isi manual atau coba lagi.',
                    );
                }
                setGeoCapturing(false);
            },
            {
                enableHighAccuracy: true,
                timeout: 12000,
                maximumAge: 15000,
            },
        );
    }

    function toggleMethod(method: AttendanceMethod, checked: boolean) {
        const next = checked
            ? Array.from(new Set([...policyForm.data.allowed_methods, method]))
            : policyForm.data.allowed_methods.filter((item) => item !== method);

        policyForm.setData('allowed_methods', next);
    }

    function toggleDay(day: number, checked: boolean) {
        const next = checked
            ? Array.from(new Set([...policyForm.data.working_days, day])).sort(
                  (a, b) => a - b,
              )
            : policyForm.data.working_days.filter((item) => item !== day);

        policyForm.setData('working_days', next);
    }

    function updateShiftRow(index: number, patch: Partial<ShiftScheduleRule>) {
        const next = policyForm.data.shifts.map((row, idx) =>
            idx === index ? { ...row, ...patch } : row,
        );
        policyForm.setData('shifts', next);
    }

    function addShiftRow() {
        const nextIndex = policyForm.data.shifts.length + 1;
        policyForm.setData('shifts', [
            ...policyForm.data.shifts,
            {
                code: `SHIFT-${nextIndex}`,
                name: `Shift ${nextIndex}`,
                start_time: '08:00',
                end_time: '16:00',
                crosses_midnight: false,
            },
        ]);
    }

    function removeShiftRow(index: number) {
        if (policyForm.data.shifts.length <= 1) {
            return;
        }

        policyForm.setData(
            'shifts',
            policyForm.data.shifts.filter((_, idx) => idx !== index),
        );
    }

    function submitPolicyForm(event: React.FormEvent) {
        event.preventDefault();

        policyForm.transform((data) => {
            const allowedIps = data.allowed_ips_text
                .split(',')
                .map((ip) => ip.trim())
                .filter((ip) => ip !== '');

            const rulesJson: Record<string, unknown> = {
                timezone: data.timezone,
                allowed_methods: data.allowed_methods,
                working_days: data.working_days,
                late_tolerance_minutes: Number(
                    data.late_tolerance_minutes || 0,
                ),
                monthly_late_tolerance_minutes: Number(
                    data.monthly_late_tolerance_minutes || 0,
                ),
                geofence: {
                    enabled: data.geofence_enabled,
                    latitude:
                        data.geofence_latitude.trim() !== ''
                            ? Number(data.geofence_latitude)
                            : null,
                    longitude:
                        data.geofence_longitude.trim() !== ''
                            ? Number(data.geofence_longitude)
                            : null,
                    radius_meters: Number(data.geofence_radius_meters || 150),
                },
                allowed_ips: allowedIps,
            };

            if (data.work_pattern === 'fixed') {
                rulesJson.fixed = {
                    start_time: data.fixed_start_time,
                    end_time: data.fixed_end_time,
                    break_minutes: Number(data.fixed_break_minutes || 0),
                };
            } else if (data.work_pattern === 'shift') {
                rulesJson.shifts = data.shifts;
            } else if (data.work_pattern === 'flexi') {
                rulesJson.flexi = {
                    required_daily_minutes: Number(
                        data.flexi_required_daily_minutes || 480,
                    ),
                    earliest_check_in: data.flexi_earliest_check_in,
                    latest_check_in: data.flexi_latest_check_in,
                };
            }

            return {
                name: data.name,
                code: data.code.trim() === '' ? null : data.code,
                description:
                    data.description.trim() === '' ? null : data.description,
                unit_id: data.unit_id === 'none' ? null : Number(data.unit_id),
                target_position:
                    data.target_position.trim() === ''
                        ? null
                        : data.target_position,
                work_pattern: data.work_pattern,
                priority: Number(data.priority || 100),
                is_default: data.is_default,
                is_active: data.is_active,
                rules_json: rulesJson,
            };
        });

        if (editingPolicy) {
            policyForm.put(updatePolicyRoute.url(editingPolicy.id), {
                preserveScroll: true,
                onSuccess: () => setFormDialogOpen(false),
            });

            return;
        }

        policyForm.post(storePolicyRoute.url(), {
            preserveScroll: true,
            onSuccess: () => {
                setAiDraftNotice(null);
                setFormDialogOpen(false);
            },
        });
    }

    function handleToggleStatus(policy: AttendancePolicyItem) {
        if (!canUpdate || togglingId !== null) {
            return;
        }

        setActionError(null);
        setTogglingId(policy.id);
        router.patch(
            togglePolicyStatusRoute.url(policy.id),
            {},
            {
                preserveScroll: true,
                onError: (errors) => {
                    setActionError(
                        (errors.policy as string | undefined) ??
                            'Gagal mengubah status kebijakan.',
                    );
                },
                onFinish: () => setTogglingId(null),
            },
        );
    }

    function confirmDeletePolicy() {
        if (!deletingPolicy || deleting) {
            return;
        }

        setDeleting(true);
        setActionError(null);
        router.delete(destroyPolicyRoute.url(deletingPolicy.id), {
            preserveScroll: true,
            onSuccess: () => setDeletingPolicy(null),
            onError: (errors) => {
                setActionError(
                    (errors.policy as string | undefined) ??
                        'Gagal menghapus kebijakan presensi.',
                );
                setDeletingPolicy(null);
            },
            onFinish: () => setDeleting(false),
        });
    }

    const errorMap = policyForm.errors as Record<string, string | undefined>;

    return (
        <>
            <Head title={`Kebijakan ${attendanceLabel}`} />

            <div className="mx-auto flex w-full max-w-6xl flex-col gap-5 px-4 py-6 sm:px-6">
                <header className="flex flex-col gap-4 border-b pb-5 sm:flex-row sm:items-end sm:justify-between">
                    <div className="space-y-1">
                        <h1 className="text-2xl font-semibold tracking-tight">
                            Kebijakan {attendanceLabel}
                        </h1>
                        <p className="text-sm text-muted-foreground">
                            Konfigurasikan metode check-in, pola jam kerja (jam
                            tetap, shift, atau flexi-time), serta toleransi
                            keterlambatan per {unitLabel.toLowerCase()} atau
                            jabatan.
                        </p>
                    </div>

                    {canCreate && (
                        <Button
                            type="button"
                            size="sm"
                            onClick={openCreateDialog}
                            className="min-h-11 sm:min-h-9"
                        >
                            <Plus className="size-4" aria-hidden="true" />
                            Tambah Kebijakan
                        </Button>
                    )}
                </header>

                <div className="flex flex-wrap items-center gap-x-6 gap-y-2 rounded-lg border bg-muted/25 px-4 py-2.5 text-sm">
                    <div className="flex items-center gap-2">
                        <span className="text-muted-foreground">Total:</span>
                        <span className="font-semibold tabular-nums">
                            {summary.total}
                        </span>
                    </div>
                    <div className="flex items-center gap-2">
                        <span className="text-muted-foreground">Aktif:</span>
                        <span className="font-semibold tabular-nums">
                            {summary.active}
                        </span>
                    </div>
                    <div className="flex items-center gap-2">
                        <span className="text-muted-foreground">
                            Kebijakan Default:
                        </span>
                        <span className="font-semibold tabular-nums">
                            {summary.default_count}
                        </span>
                    </div>
                    <div className="flex items-center gap-2">
                        <span className="text-muted-foreground">
                            Spesifik {unitLabel}:
                        </span>
                        <span className="font-semibold tabular-nums">
                            {summary.unit_scoped}
                        </span>
                    </div>
                </div>

                {actionError && (
                    <Alert variant="destructive">
                        <AlertCircle className="size-4" aria-hidden="true" />
                        <AlertDescription>{actionError}</AlertDescription>
                    </Alert>
                )}

                <form
                    onSubmit={handleSearchSubmit}
                    className="flex flex-col gap-3 lg:flex-row lg:items-center"
                >
                    <div className="relative flex-1">
                        <Search
                            className="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <label htmlFor="policy-search" className="sr-only">
                            Cari kebijakan presensi
                        </label>
                        <Input
                            id="policy-search"
                            value={search}
                            onChange={(event) => setSearch(event.target.value)}
                            placeholder={`Cari nama kebijakan, kode, ${unitLabel.toLowerCase()}, atau jabatan...`}
                            className="pl-9"
                        />
                    </div>

                    <div className="flex flex-wrap items-center gap-2">
                        <Select
                            value={patternFilter}
                            onValueChange={(value) => {
                                setPatternFilter(value);
                                applyFilters(search, value, statusFilter);
                            }}
                        >
                            <SelectTrigger
                                className="min-h-11 w-44 sm:min-h-9"
                                aria-label="Filter pola kerja"
                            >
                                <SelectValue placeholder="Semua Pola" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">Semua Pola</SelectItem>
                                {patternOptions.map((option) => (
                                    <SelectItem
                                        key={option.value}
                                        value={option.value}
                                    >
                                        {option.label}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>

                        <Select
                            value={statusFilter}
                            onValueChange={(value) => {
                                setStatusFilter(value);
                                applyFilters(search, patternFilter, value);
                            }}
                        >
                            <SelectTrigger
                                className="min-h-11 w-40 sm:min-h-9"
                                aria-label="Filter status kebijakan"
                            >
                                <SelectValue placeholder="Semua Status" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">
                                    Semua Status
                                </SelectItem>
                                <SelectItem value="active">Aktif</SelectItem>
                                <SelectItem value="inactive">
                                    Nonaktif
                                </SelectItem>
                            </SelectContent>
                        </Select>

                        <Button
                            type="submit"
                            variant="outline"
                            disabled={isFiltering}
                            className="min-h-11 sm:min-h-9"
                        >
                            {isFiltering && (
                                <Spinner
                                    className="size-4"
                                    aria-hidden="true"
                                />
                            )}
                            Cari
                        </Button>

                        {hasActiveFilter && (
                            <Button
                                type="button"
                                variant="ghost"
                                onClick={handleResetFilters}
                                className="min-h-11 sm:min-h-9"
                            >
                                Reset
                            </Button>
                        )}
                    </div>
                </form>

                <section aria-busy={isFiltering}>
                    {isFiltering ? (
                        <div className="flex items-center justify-center gap-2 rounded-lg border bg-card px-6 py-12 text-sm text-muted-foreground">
                            <Spinner className="size-4" aria-hidden="true" />
                            <span>Memuat daftar kebijakan presensi...</span>
                        </div>
                    ) : policies.length === 0 ? (
                        <div className="flex flex-col items-center justify-center rounded-lg border border-dashed bg-card px-6 py-12 text-center">
                            <BookOpen
                                className="mb-3 size-8 text-muted-foreground"
                                aria-hidden="true"
                            />
                            <h2 className="text-base font-semibold">
                                {hasActiveFilter
                                    ? 'Tidak ada kebijakan yang sesuai filter'
                                    : 'Belum ada kebijakan presensi'}
                            </h2>
                            <p className="mt-1 max-w-md text-sm text-muted-foreground">
                                {hasActiveFilter
                                    ? 'Ubah kata kunci pencarian, pola kerja, atau filter status untuk melihat kebijakan lain.'
                                    : `Buat kebijakan default instansi atau aturan khusus per ${unitLabel.toLowerCase()}.`}
                            </p>
                            <div className="mt-4">
                                {hasActiveFilter ? (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={handleResetFilters}
                                        className="min-h-11 sm:min-h-9"
                                    >
                                        Reset Filter
                                    </Button>
                                ) : (
                                    canCreate && (
                                        <Button
                                            type="button"
                                            onClick={openCreateDialog}
                                            className="min-h-11 sm:min-h-9"
                                        >
                                            <Plus
                                                className="size-4"
                                                aria-hidden="true"
                                            />
                                            Tambah Kebijakan Pertama
                                        </Button>
                                    )
                                )}
                            </div>
                        </div>
                    ) : (
                        <>
                            <div className="hidden overflow-hidden rounded-lg border bg-card md:block">
                                <table className="w-full text-left text-sm">
                                    <thead className="border-b bg-muted/35 text-xs font-medium text-muted-foreground">
                                        <tr>
                                            <th className="px-4 py-3">
                                                Kebijakan
                                            </th>
                                            <th className="px-4 py-3">
                                                Cakupan
                                            </th>
                                            <th className="px-4 py-3">
                                                Pola & Jadwal
                                            </th>
                                            <th className="px-4 py-3">
                                                Metode Diizinkan
                                            </th>
                                            <th className="px-4 py-3">
                                                Toleransi
                                            </th>
                                            <th className="px-4 py-3">
                                                Status
                                            </th>
                                            {(canUpdate || canDelete) && (
                                                <th className="px-4 py-3 text-right">
                                                    Aksi
                                                </th>
                                            )}
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y">
                                        {policies.map((policy) => {
                                            const isToggling =
                                                togglingId === policy.id;

                                            return (
                                                <tr
                                                    key={policy.id}
                                                    className="hover:bg-muted/25"
                                                >
                                                    <td className="px-4 py-3 align-top">
                                                        <div className="flex flex-wrap items-center gap-1.5">
                                                            <span className="font-medium text-foreground">
                                                                {policy.name}
                                                            </span>
                                                            {policy.is_default && (
                                                                <Badge variant="default">
                                                                    Default
                                                                </Badge>
                                                            )}
                                                        </div>
                                                        {policy.code && (
                                                            <div className="mt-0.5 font-mono text-xs text-muted-foreground">
                                                                {policy.code}
                                                            </div>
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3 align-top">
                                                        <div className="text-sm">
                                                            {policy.unit
                                                                ? policy.unit
                                                                      .name
                                                                : 'Global Instansi'}
                                                        </div>
                                                        {policy.target_position && (
                                                            <div className="text-xs text-muted-foreground">
                                                                Jabatan:{' '}
                                                                {
                                                                    policy.target_position
                                                                }
                                                            </div>
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3 align-top">
                                                        <div className="font-medium">
                                                            {
                                                                PATTERN_LABELS[
                                                                    policy
                                                                        .work_pattern
                                                                ]
                                                            }
                                                        </div>
                                                        <div className="text-xs text-muted-foreground tabular-nums">
                                                            {summarizeSchedule(
                                                                policy,
                                                            )}{' '}
                                                            (
                                                            {formatTimezoneShort(
                                                                policy
                                                                    .rules_json
                                                                    .timezone,
                                                            )}
                                                            )
                                                        </div>
                                                    </td>
                                                    <td className="px-4 py-3 align-top">
                                                        <div className="flex flex-wrap gap-1">
                                                            {(
                                                                policy
                                                                    .rules_json
                                                                    .allowed_methods ??
                                                                []
                                                            ).map((method) => (
                                                                <Badge
                                                                    key={method}
                                                                    variant="outline"
                                                                    className="text-[11px]"
                                                                >
                                                                    {METHOD_LABELS[
                                                                        method
                                                                    ] ?? method}
                                                                </Badge>
                                                            ))}
                                                        </div>
                                                        {policy.rules_json
                                                            .geofence
                                                            ?.enabled && (
                                                            <div className="mt-1 flex items-center gap-1 text-[11px] text-muted-foreground tabular-nums">
                                                                <MapPin
                                                                    className="size-3 shrink-0"
                                                                    aria-hidden="true"
                                                                />
                                                                <span>
                                                                    Geofence{' '}
                                                                    {
                                                                        policy
                                                                            .rules_json
                                                                            .geofence
                                                                            .radius_meters
                                                                    }{' '}
                                                                    m
                                                                </span>
                                                            </div>
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3 align-top text-xs tabular-nums">
                                                        <div>
                                                            {
                                                                policy
                                                                    .rules_json
                                                                    .late_tolerance_minutes
                                                            }{' '}
                                                            mnt/hari
                                                        </div>
                                                        <div className="text-muted-foreground">
                                                            {
                                                                policy
                                                                    .rules_json
                                                                    .monthly_late_tolerance_minutes
                                                            }{' '}
                                                            mnt/bln
                                                        </div>
                                                    </td>
                                                    <td className="px-4 py-3 align-top">
                                                        <Badge
                                                            variant={
                                                                policy.is_active
                                                                    ? 'default'
                                                                    : 'secondary'
                                                            }
                                                        >
                                                            {policy.is_active
                                                                ? 'Aktif'
                                                                : 'Nonaktif'}
                                                        </Badge>
                                                    </td>
                                                    {(canUpdate ||
                                                        canDelete) && (
                                                        <td className="px-4 py-3 text-right align-top">
                                                            <div className="inline-flex items-center gap-1">
                                                                {canUpdate && (
                                                                    <>
                                                                        <Button
                                                                            variant="ghost"
                                                                            size="icon"
                                                                            title={`Form Izin Dinamis (${policy.custom_fields_count} field)`}
                                                                            aria-label={`Atur form izin dinamis ${policy.name}`}
                                                                            className="size-8"
                                                                            asChild
                                                                        >
                                                                            <Link
                                                                                href={editCustomFieldsRoute.url(
                                                                                    policy.id,
                                                                                )}
                                                                            >
                                                                                <ListPlus
                                                                                    className="size-4"
                                                                                    aria-hidden="true"
                                                                                />
                                                                            </Link>
                                                                        </Button>
                                                                        <Button
                                                                            type="button"
                                                                            variant="ghost"
                                                                            size="icon"
                                                                            disabled={
                                                                                isToggling
                                                                            }
                                                                            onClick={() =>
                                                                                handleToggleStatus(
                                                                                    policy,
                                                                                )
                                                                            }
                                                                            aria-label={
                                                                                policy.is_active
                                                                                    ? `Nonaktifkan ${policy.name}`
                                                                                    : `Aktifkan ${policy.name}`
                                                                            }
                                                                            className="size-8"
                                                                        >
                                                                            {isToggling ? (
                                                                                <Spinner
                                                                                    className="size-4"
                                                                                    aria-hidden="true"
                                                                                />
                                                                            ) : (
                                                                                <Power
                                                                                    className="size-4"
                                                                                    aria-hidden="true"
                                                                                />
                                                                            )}
                                                                        </Button>
                                                                        <Button
                                                                            type="button"
                                                                            variant="ghost"
                                                                            size="icon"
                                                                            onClick={() =>
                                                                                openEditDialog(
                                                                                    policy,
                                                                                )
                                                                            }
                                                                            aria-label={`Ubah ${policy.name}`}
                                                                            className="size-8"
                                                                        >
                                                                            <Pencil
                                                                                className="size-4"
                                                                                aria-hidden="true"
                                                                            />
                                                                        </Button>
                                                                    </>
                                                                )}
                                                                {canDelete && (
                                                                    <Button
                                                                        type="button"
                                                                        variant="ghost"
                                                                        size="icon"
                                                                        onClick={() =>
                                                                            setDeletingPolicy(
                                                                                policy,
                                                                            )
                                                                        }
                                                                        aria-label={`Hapus ${policy.name}`}
                                                                        className="size-8 text-destructive hover:text-destructive"
                                                                    >
                                                                        <Trash2
                                                                            className="size-4"
                                                                            aria-hidden="true"
                                                                        />
                                                                    </Button>
                                                                )}
                                                            </div>
                                                        </td>
                                                    )}
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>

                            <div className="space-y-3 md:hidden">
                                {policies.map((policy) => (
                                    <div
                                        key={policy.id}
                                        className="space-y-3 rounded-lg border bg-card p-4"
                                    >
                                        <div className="flex items-start justify-between gap-2">
                                            <div>
                                                <div className="flex flex-wrap items-center gap-1.5">
                                                    <h2 className="font-medium">
                                                        {policy.name}
                                                    </h2>
                                                    {policy.is_default && (
                                                        <Badge variant="default">
                                                            Default
                                                        </Badge>
                                                    )}
                                                </div>
                                                <p className="text-xs text-muted-foreground">
                                                    {policy.unit
                                                        ? policy.unit.name
                                                        : 'Global Instansi'}
                                                </p>
                                            </div>
                                            <Badge
                                                variant={
                                                    policy.is_active
                                                        ? 'default'
                                                        : 'secondary'
                                                }
                                            >
                                                {policy.is_active
                                                    ? 'Aktif'
                                                    : 'Nonaktif'}
                                            </Badge>
                                        </div>

                                        <div className="text-xs text-muted-foreground tabular-nums">
                                            {
                                                PATTERN_LABELS[
                                                    policy.work_pattern
                                                ]
                                            }{' '}
                                            | {summarizeSchedule(policy)} (
                                            {formatTimezoneShort(
                                                policy.rules_json.timezone,
                                            )}
                                            )
                                        </div>

                                        {(canUpdate || canDelete) && (
                                            <div className="flex flex-wrap gap-2 border-t pt-3">
                                                {canUpdate && (
                                                    <>
                                                        <Button
                                                            variant="outline"
                                                            size="sm"
                                                            className="min-h-11"
                                                            asChild
                                                        >
                                                            <Link
                                                                href={editCustomFieldsRoute.url(
                                                                    policy.id,
                                                                )}
                                                            >
                                                                <ListPlus
                                                                    className="size-4"
                                                                    aria-hidden="true"
                                                                />
                                                                Form Izin (
                                                                {
                                                                    policy.custom_fields_count
                                                                }
                                                                )
                                                            </Link>
                                                        </Button>
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            size="sm"
                                                            onClick={() =>
                                                                handleToggleStatus(
                                                                    policy,
                                                                )
                                                            }
                                                            className="min-h-11"
                                                        >
                                                            <Power
                                                                className="size-4"
                                                                aria-hidden="true"
                                                            />
                                                            {policy.is_active
                                                                ? 'Nonaktifkan'
                                                                : 'Aktifkan'}
                                                        </Button>
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            size="sm"
                                                            onClick={() =>
                                                                openEditDialog(
                                                                    policy,
                                                                )
                                                            }
                                                            className="min-h-11"
                                                        >
                                                            <Pencil
                                                                className="size-4"
                                                                aria-hidden="true"
                                                            />
                                                            Ubah
                                                        </Button>
                                                    </>
                                                )}
                                                {canDelete && (
                                                    <Button
                                                        type="button"
                                                        variant="outline"
                                                        size="sm"
                                                        onClick={() =>
                                                            setDeletingPolicy(
                                                                policy,
                                                            )
                                                        }
                                                        className="min-h-11 text-destructive hover:text-destructive"
                                                    >
                                                        <Trash2
                                                            className="size-4"
                                                            aria-hidden="true"
                                                        />
                                                        Hapus
                                                    </Button>
                                                )}
                                            </div>
                                        )}
                                    </div>
                                ))}
                            </div>
                        </>
                    )}
                </section>
            </div>

            <Dialog
                open={formDialogOpen}
                onOpenChange={(open) => {
                    if (!policyForm.processing) {
                        setFormDialogOpen(open);
                        if (!open) {
                            setAiDraftNotice(null);
                        }
                    }
                }}
            >
                <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                    <DialogHeader>
                        <DialogTitle>
                            {editingPolicy
                                ? 'Ubah Kebijakan Presensi'
                                : 'Tambah Kebijakan Presensi'}
                        </DialogTitle>
                        <DialogDescription>
                            Tentukan cakupan unit, pola jam kerja, metode
                            verifikasi, serta toleransi keterlambatan.
                        </DialogDescription>
                    </DialogHeader>

                    {!editingPolicy && aiDraftNotice && (
                        <Alert className="border-amber-300 bg-amber-50/70 text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200">
                            <AlertTriangle
                                className="size-4"
                                aria-hidden="true"
                            />
                            <AlertTitle className="text-xs font-semibold">
                                Draf Dimuat dari Perintah AI
                            </AlertTitle>
                            <AlertDescription className="mt-1 space-y-1.5 text-xs">
                                <p>
                                    {aiDraftNotice.summary ||
                                        'Tinjau seluruh aturan yang sudah terisi lalu klik Simpan Kebijakan untuk mengaktifkannya.'}
                                </p>
                                {aiDraftNotice.warnings.length > 0 && (
                                    <ul className="list-disc space-y-0.5 pl-4">
                                        {aiDraftNotice.warnings.map(
                                            (warning, idx) => (
                                                <li key={idx}>{warning}</li>
                                            ),
                                        )}
                                    </ul>
                                )}
                            </AlertDescription>
                        </Alert>
                    )}

                    <form onSubmit={submitPolicyForm} className="space-y-5">
                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="space-y-2">
                                <Label htmlFor="policy-name">
                                    Nama Kebijakan
                                </Label>
                                <Input
                                    id="policy-name"
                                    value={policyForm.data.name}
                                    onChange={(event) =>
                                        policyForm.setData(
                                            'name',
                                            event.target.value,
                                        )
                                    }
                                    placeholder="Contoh: Jam Kerja Kantor Pusat"
                                    required
                                    autoFocus
                                />
                                <InputError message={errorMap.name} />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="policy-code">
                                    Kode (Opsional)
                                </Label>
                                <Input
                                    id="policy-code"
                                    value={policyForm.data.code}
                                    onChange={(event) =>
                                        policyForm.setData(
                                            'code',
                                            event.target.value,
                                        )
                                    }
                                    placeholder="Contoh: KANTOR-STD"
                                />
                                <InputError message={errorMap.code} />
                            </div>
                        </div>

                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="space-y-2">
                                <Label htmlFor="policy-unit">
                                    Cakupan {unitLabel}
                                </Label>
                                <Select
                                    value={policyForm.data.unit_id}
                                    onValueChange={(value) =>
                                        policyForm.setData('unit_id', value)
                                    }
                                >
                                    <SelectTrigger
                                        id="policy-unit"
                                        className="w-full"
                                    >
                                        <SelectValue
                                            placeholder={`Pilih ${unitLabel.toLowerCase()}`}
                                        />
                                    </SelectTrigger>
                                    <SelectContent>
                                        <SelectItem value="none">
                                            Global Instansi (Semua Unit)
                                        </SelectItem>
                                        {unitOptions.map((unit) => (
                                            <SelectItem
                                                key={unit.id}
                                                value={String(unit.id)}
                                            >
                                                {'\u00A0\u00A0'.repeat(
                                                    unit.depth,
                                                )}
                                                {unit.name}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <InputError message={errorMap.unit_id} />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="policy-position">
                                    Target Jabatan (Opsional)
                                </Label>
                                <Input
                                    id="policy-position"
                                    value={policyForm.data.target_position}
                                    onChange={(event) =>
                                        policyForm.setData(
                                            'target_position',
                                            event.target.value,
                                        )
                                    }
                                    placeholder="Kosongkan untuk semua jabatan"
                                />
                                <InputError
                                    message={errorMap.target_position}
                                />
                            </div>
                        </div>

                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="space-y-2">
                                <Label htmlFor="policy-pattern">
                                    Pola Jam Kerja
                                </Label>
                                <Select
                                    value={policyForm.data.work_pattern}
                                    onValueChange={(value) =>
                                        policyForm.setData(
                                            'work_pattern',
                                            value as AttendanceWorkPattern,
                                        )
                                    }
                                >
                                    <SelectTrigger
                                        id="policy-pattern"
                                        className="w-full"
                                    >
                                        <SelectValue placeholder="Pilih pola kerja" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {patternOptions.map((option) => (
                                            <SelectItem
                                                key={option.value}
                                                value={option.value}
                                            >
                                                {option.label}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <InputError message={errorMap.work_pattern} />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="policy-priority">
                                    Prioritas Evaluasi (Angka Kecil = Lebih
                                    Tinggi)
                                </Label>
                                <Input
                                    id="policy-priority"
                                    type="number"
                                    min={1}
                                    max={9999}
                                    value={policyForm.data.priority}
                                    onChange={(event) =>
                                        policyForm.setData(
                                            'priority',
                                            event.target.value,
                                        )
                                    }
                                />
                                <InputError message={errorMap.priority} />
                            </div>
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="policy-timezone">
                                Zona Waktu Instansi / Jadwal
                            </Label>
                            <Select
                                value={policyForm.data.timezone}
                                onValueChange={(value) =>
                                    policyForm.setData('timezone', value)
                                }
                            >
                                <SelectTrigger
                                    id="policy-timezone"
                                    className="w-full"
                                >
                                    <SelectValue placeholder="Pilih zona waktu" />
                                </SelectTrigger>
                                <SelectContent>
                                    {timezoneOptions.map((option) => (
                                        <SelectItem
                                            key={option.value}
                                            value={option.value}
                                        >
                                            {option.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <p className="text-xs text-muted-foreground">
                                Jam masuk, jam pulang, dan batas keterlambatan
                                dievaluasi mengikuti zona waktu ini.
                            </p>
                            <InputError
                                message={errorMap['rules_json.timezone']}
                            />
                        </div>

                        {policyForm.data.work_pattern === 'fixed' && (
                            <div className="grid gap-4 rounded-lg border bg-muted/20 p-3.5 sm:grid-cols-3">
                                <div className="space-y-2">
                                    <Label htmlFor="fixed-start">
                                        Jam Masuk
                                    </Label>
                                    <Input
                                        id="fixed-start"
                                        type="time"
                                        value={policyForm.data.fixed_start_time}
                                        onChange={(event) =>
                                            policyForm.setData(
                                                'fixed_start_time',
                                                event.target.value,
                                            )
                                        }
                                        required
                                    />
                                    <InputError
                                        message={
                                            errorMap[
                                                'rules_json.fixed.start_time'
                                            ]
                                        }
                                    />
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="fixed-end">
                                        Jam Pulang
                                    </Label>
                                    <Input
                                        id="fixed-end"
                                        type="time"
                                        value={policyForm.data.fixed_end_time}
                                        onChange={(event) =>
                                            policyForm.setData(
                                                'fixed_end_time',
                                                event.target.value,
                                            )
                                        }
                                        required
                                    />
                                    <InputError
                                        message={
                                            errorMap[
                                                'rules_json.fixed.end_time'
                                            ]
                                        }
                                    />
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="fixed-break">
                                        Istirahat (Menit)
                                    </Label>
                                    <Input
                                        id="fixed-break"
                                        type="number"
                                        min={0}
                                        max={240}
                                        value={
                                            policyForm.data.fixed_break_minutes
                                        }
                                        onChange={(event) =>
                                            policyForm.setData(
                                                'fixed_break_minutes',
                                                event.target.value,
                                            )
                                        }
                                    />
                                </div>
                            </div>
                        )}

                        {policyForm.data.work_pattern === 'shift' && (
                            <div className="space-y-3 rounded-lg border bg-muted/20 p-3.5">
                                <div className="flex items-center justify-between">
                                    <Label>Daftar Jadwal Shift</Label>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={addShiftRow}
                                    >
                                        <Plus
                                            className="size-3.5"
                                            aria-hidden="true"
                                        />
                                        Tambah Shift
                                    </Button>
                                </div>
                                <div className="space-y-2.5">
                                    {policyForm.data.shifts.map(
                                        (shift, index) => (
                                            <div
                                                key={`${index}-${shift.code}`}
                                                className="grid items-end gap-2 rounded-md border bg-background p-2.5 sm:grid-cols-[90px_1fr_95px_95px_auto_auto]"
                                            >
                                                <div className="space-y-1">
                                                    <Label
                                                        htmlFor={`shift-code-${index}`}
                                                        className="text-xs"
                                                    >
                                                        Kode
                                                    </Label>
                                                    <Input
                                                        id={`shift-code-${index}`}
                                                        value={shift.code}
                                                        onChange={(event) =>
                                                            updateShiftRow(
                                                                index,
                                                                {
                                                                    code: event
                                                                        .target
                                                                        .value,
                                                                },
                                                            )
                                                        }
                                                        required
                                                    />
                                                </div>
                                                <div className="space-y-1">
                                                    <Label
                                                        htmlFor={`shift-name-${index}`}
                                                        className="text-xs"
                                                    >
                                                        Nama Shift
                                                    </Label>
                                                    <Input
                                                        id={`shift-name-${index}`}
                                                        value={shift.name}
                                                        onChange={(event) =>
                                                            updateShiftRow(
                                                                index,
                                                                {
                                                                    name: event
                                                                        .target
                                                                        .value,
                                                                },
                                                            )
                                                        }
                                                        required
                                                    />
                                                </div>
                                                <div className="space-y-1">
                                                    <Label
                                                        htmlFor={`shift-start-${index}`}
                                                        className="text-xs"
                                                    >
                                                        Masuk
                                                    </Label>
                                                    <Input
                                                        id={`shift-start-${index}`}
                                                        type="time"
                                                        value={shift.start_time}
                                                        onChange={(event) =>
                                                            updateShiftRow(
                                                                index,
                                                                {
                                                                    start_time:
                                                                        event
                                                                            .target
                                                                            .value,
                                                                },
                                                            )
                                                        }
                                                        required
                                                    />
                                                </div>
                                                <div className="space-y-1">
                                                    <Label
                                                        htmlFor={`shift-end-${index}`}
                                                        className="text-xs"
                                                    >
                                                        Pulang
                                                    </Label>
                                                    <Input
                                                        id={`shift-end-${index}`}
                                                        type="time"
                                                        value={shift.end_time}
                                                        onChange={(event) =>
                                                            updateShiftRow(
                                                                index,
                                                                {
                                                                    end_time:
                                                                        event
                                                                            .target
                                                                            .value,
                                                                },
                                                            )
                                                        }
                                                        required
                                                    />
                                                </div>
                                                <div className="flex items-center gap-1.5 pb-2">
                                                    <Checkbox
                                                        id={`shift-night-${index}`}
                                                        checked={
                                                            shift.crosses_midnight
                                                        }
                                                        onCheckedChange={(
                                                            checked,
                                                        ) =>
                                                            updateShiftRow(
                                                                index,
                                                                {
                                                                    crosses_midnight:
                                                                        checked ===
                                                                        true,
                                                                },
                                                            )
                                                        }
                                                    />
                                                    <Label
                                                        htmlFor={`shift-night-${index}`}
                                                        className="cursor-pointer text-xs font-normal"
                                                    >
                                                        +1 Hari
                                                    </Label>
                                                </div>
                                                <Button
                                                    type="button"
                                                    variant="ghost"
                                                    size="icon"
                                                    disabled={
                                                        policyForm.data.shifts
                                                            .length <= 1
                                                    }
                                                    onClick={() =>
                                                        removeShiftRow(index)
                                                    }
                                                    aria-label={`Hapus shift ${shift.name}`}
                                                    className="size-8"
                                                >
                                                    <X
                                                        className="size-4"
                                                        aria-hidden="true"
                                                    />
                                                </Button>
                                            </div>
                                        ),
                                    )}
                                </div>
                                <InputError
                                    message={errorMap['rules_json.shifts']}
                                />
                            </div>
                        )}

                        {policyForm.data.work_pattern === 'flexi' && (
                            <div className="grid gap-4 rounded-lg border bg-muted/20 p-3.5 sm:grid-cols-3">
                                <div className="space-y-2">
                                    <Label htmlFor="flexi-minutes">
                                        Target Durasi (Menit)
                                    </Label>
                                    <Input
                                        id="flexi-minutes"
                                        type="number"
                                        min={60}
                                        max={960}
                                        value={
                                            policyForm.data
                                                .flexi_required_daily_minutes
                                        }
                                        onChange={(event) =>
                                            policyForm.setData(
                                                'flexi_required_daily_minutes',
                                                event.target.value,
                                            )
                                        }
                                        required
                                    />
                                    <InputError
                                        message={
                                            errorMap[
                                                'rules_json.flexi.required_daily_minutes'
                                            ]
                                        }
                                    />
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="flexi-earliest">
                                        Check-in Paling Awal
                                    </Label>
                                    <Input
                                        id="flexi-earliest"
                                        type="time"
                                        value={
                                            policyForm.data
                                                .flexi_earliest_check_in
                                        }
                                        onChange={(event) =>
                                            policyForm.setData(
                                                'flexi_earliest_check_in',
                                                event.target.value,
                                            )
                                        }
                                        required
                                    />
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="flexi-latest">
                                        Check-in Paling Akhir
                                    </Label>
                                    <Input
                                        id="flexi-latest"
                                        type="time"
                                        value={
                                            policyForm.data
                                                .flexi_latest_check_in
                                        }
                                        onChange={(event) =>
                                            policyForm.setData(
                                                'flexi_latest_check_in',
                                                event.target.value,
                                            )
                                        }
                                        required
                                    />
                                </div>
                            </div>
                        )}

                        <div className="space-y-2">
                            <Label>Metode Presensi Diizinkan</Label>
                            <div className="grid gap-2 rounded-md border p-3 sm:grid-cols-2">
                                {methodOptions.map((method) => {
                                    const value =
                                        method.value as AttendanceMethod;
                                    const id = `method-${value}`;

                                    return (
                                        <div
                                            key={value}
                                            className="flex items-start gap-2.5"
                                        >
                                            <Checkbox
                                                id={id}
                                                checked={policyForm.data.allowed_methods.includes(
                                                    value,
                                                )}
                                                onCheckedChange={(checked) =>
                                                    toggleMethod(
                                                        value,
                                                        checked === true,
                                                    )
                                                }
                                            />
                                            <Label
                                                htmlFor={id}
                                                className="cursor-pointer flex-col items-start gap-0.5 font-normal"
                                            >
                                                <span className="font-medium">
                                                    {method.label}
                                                </span>
                                                <span className="text-xs text-muted-foreground">
                                                    {method.description}
                                                </span>
                                            </Label>
                                        </div>
                                    );
                                })}
                            </div>
                            <InputError
                                message={errorMap['rules_json.allowed_methods']}
                            />
                        </div>

                        <div className="space-y-2">
                            <Label>Hari Kerja Aktif</Label>
                            <div className="flex flex-wrap gap-3 rounded-md border p-3">
                                {WEEK_DAYS.map((day) => {
                                    const id = `day-${day.value}`;

                                    return (
                                        <div
                                            key={day.value}
                                            className="flex items-center gap-1.5"
                                        >
                                            <Checkbox
                                                id={id}
                                                checked={policyForm.data.working_days.includes(
                                                    day.value,
                                                )}
                                                onCheckedChange={(checked) =>
                                                    toggleDay(
                                                        day.value,
                                                        checked === true,
                                                    )
                                                }
                                            />
                                            <Label
                                                htmlFor={id}
                                                className="cursor-pointer font-normal"
                                            >
                                                {day.label}
                                            </Label>
                                        </div>
                                    );
                                })}
                            </div>
                            <InputError
                                message={errorMap['rules_json.working_days']}
                            />
                        </div>

                        <div className="grid gap-4 sm:grid-cols-2">
                            <div className="space-y-2">
                                <Label htmlFor="late-tolerance-daily">
                                    Toleransi Terlambat Harian (Menit)
                                </Label>
                                <Input
                                    id="late-tolerance-daily"
                                    type="number"
                                    min={0}
                                    max={240}
                                    value={
                                        policyForm.data.late_tolerance_minutes
                                    }
                                    onChange={(event) =>
                                        policyForm.setData(
                                            'late_tolerance_minutes',
                                            event.target.value,
                                        )
                                    }
                                    required
                                />
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="late-tolerance-monthly">
                                    Kuota Akumulasi Bulanan (Menit)
                                </Label>
                                <Input
                                    id="late-tolerance-monthly"
                                    type="number"
                                    min={0}
                                    max={1440}
                                    value={
                                        policyForm.data
                                            .monthly_late_tolerance_minutes
                                    }
                                    onChange={(event) =>
                                        policyForm.setData(
                                            'monthly_late_tolerance_minutes',
                                            event.target.value,
                                        )
                                    }
                                    required
                                />
                            </div>
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="policy-ips">
                                Daftar IP Kantor Diizinkan (Opsional, pisahkan
                                koma)
                            </Label>
                            <Input
                                id="policy-ips"
                                value={policyForm.data.allowed_ips_text}
                                onChange={(event) =>
                                    policyForm.setData(
                                        'allowed_ips_text',
                                        event.target.value,
                                    )
                                }
                                placeholder="Contoh: 192.168.1.1, 10.10.0.0/24"
                            />
                        </div>

                        <div className="space-y-3 rounded-lg border bg-muted/20 p-3.5">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <div className="flex items-center gap-2">
                                    <Checkbox
                                        id="policy-geofence-enabled"
                                        checked={
                                            policyForm.data.geofence_enabled
                                        }
                                        onCheckedChange={(checked) => {
                                            setGeoCaptureError(null);
                                            policyForm.setData(
                                                'geofence_enabled',
                                                checked === true,
                                            );
                                        }}
                                    />
                                    <Label
                                        htmlFor="policy-geofence-enabled"
                                        className="cursor-pointer font-medium"
                                    >
                                        Aktifkan Geofence GPS Kantor
                                    </Label>
                                </div>

                                {policyForm.data.geofence_enabled && (
                                    <Button
                                        type="button"
                                        variant="outline"
                                        size="sm"
                                        onClick={captureCurrentOfficeLocation}
                                        disabled={
                                            geoCapturing ||
                                            policyForm.processing
                                        }
                                    >
                                        {geoCapturing ? (
                                            <Spinner
                                                className="mr-1.5 size-3.5"
                                                aria-hidden="true"
                                            />
                                        ) : (
                                            <MapPin
                                                className="mr-1.5 size-3.5"
                                                aria-hidden="true"
                                            />
                                        )}
                                        Ambil Lokasi Saat Ini
                                    </Button>
                                )}
                            </div>

                            <p className="text-xs text-muted-foreground">
                                Membatasi presensi metode GPS + Selfie agar
                                hanya dapat dilakukan di dalam radius titik
                                koordinat kantor.
                            </p>

                            {geoCaptureError && (
                                <p className="text-xs text-destructive">
                                    {geoCaptureError}
                                </p>
                            )}

                            {policyForm.data.geofence_enabled && (
                                <div className="grid gap-3 pt-1 sm:grid-cols-3">
                                    <div className="space-y-2">
                                        <Label htmlFor="geofence-latitude">
                                            Latitude Kantor *
                                        </Label>
                                        <Input
                                            id="geofence-latitude"
                                            type="number"
                                            step="any"
                                            min={-90}
                                            max={90}
                                            value={
                                                policyForm.data
                                                    .geofence_latitude
                                            }
                                            onChange={(event) =>
                                                policyForm.setData(
                                                    'geofence_latitude',
                                                    event.target.value,
                                                )
                                            }
                                            placeholder="-6.200000"
                                            required
                                            className="tabular-nums"
                                        />
                                        <InputError
                                            message={
                                                errorMap[
                                                    'rules_json.geofence.latitude'
                                                ]
                                            }
                                        />
                                    </div>

                                    <div className="space-y-2">
                                        <Label htmlFor="geofence-longitude">
                                            Longitude Kantor *
                                        </Label>
                                        <Input
                                            id="geofence-longitude"
                                            type="number"
                                            step="any"
                                            min={-180}
                                            max={180}
                                            value={
                                                policyForm.data
                                                    .geofence_longitude
                                            }
                                            onChange={(event) =>
                                                policyForm.setData(
                                                    'geofence_longitude',
                                                    event.target.value,
                                                )
                                            }
                                            placeholder="106.816666"
                                            required
                                            className="tabular-nums"
                                        />
                                        <InputError
                                            message={
                                                errorMap[
                                                    'rules_json.geofence.longitude'
                                                ]
                                            }
                                        />
                                    </div>

                                    <div className="space-y-2">
                                        <Label htmlFor="geofence-radius">
                                            Radius (Meter) *
                                        </Label>
                                        <Input
                                            id="geofence-radius"
                                            type="number"
                                            min={10}
                                            max={50000}
                                            value={
                                                policyForm.data
                                                    .geofence_radius_meters
                                            }
                                            onChange={(event) =>
                                                policyForm.setData(
                                                    'geofence_radius_meters',
                                                    event.target.value,
                                                )
                                            }
                                            placeholder="150"
                                            required
                                            className="tabular-nums"
                                        />
                                        <InputError
                                            message={
                                                errorMap[
                                                    'rules_json.geofence.radius_meters'
                                                ]
                                            }
                                        />
                                    </div>
                                </div>
                            )}
                        </div>

                        <div className="flex flex-wrap gap-6 pt-1">
                            <div className="flex items-center gap-2">
                                <Checkbox
                                    id="policy-default"
                                    checked={policyForm.data.is_default}
                                    onCheckedChange={(checked) =>
                                        policyForm.setData(
                                            'is_default',
                                            checked === true,
                                        )
                                    }
                                />
                                <Label
                                    htmlFor="policy-default"
                                    className="cursor-pointer font-normal"
                                >
                                    Jadikan kebijakan default instansi
                                </Label>
                            </div>

                            <div className="flex items-center gap-2">
                                <Checkbox
                                    id="policy-active"
                                    checked={policyForm.data.is_active}
                                    onCheckedChange={(checked) =>
                                        policyForm.setData(
                                            'is_active',
                                            checked === true,
                                        )
                                    }
                                />
                                <Label
                                    htmlFor="policy-active"
                                    className="cursor-pointer font-normal"
                                >
                                    Kebijakan aktif berlaku
                                </Label>
                            </div>
                        </div>
                        <InputError
                            message={errorMap.is_default ?? errorMap.is_active}
                        />

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setFormDialogOpen(false)}
                                disabled={policyForm.processing}
                            >
                                Batal
                            </Button>
                            <Button
                                type="submit"
                                disabled={policyForm.processing}
                            >
                                {policyForm.processing && (
                                    <Spinner
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                )}
                                {editingPolicy
                                    ? 'Simpan Perubahan'
                                    : 'Simpan Kebijakan'}
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={deletingPolicy !== null}
                onOpenChange={(open) => {
                    if (!open && !deleting) {
                        setDeletingPolicy(null);
                    }
                }}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Hapus Kebijakan Presensi</DialogTitle>
                        <DialogDescription>
                            Anda yakin ingin menghapus kebijakan{' '}
                            <span className="font-medium text-foreground">
                                {deletingPolicy?.name}
                            </span>
                            ? Tindakan ini tidak dapat dibatalkan.
                        </DialogDescription>
                    </DialogHeader>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setDeletingPolicy(null)}
                            disabled={deleting}
                        >
                            Batal
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            onClick={confirmDeletePolicy}
                            disabled={deleting}
                        >
                            {deleting && (
                                <Spinner
                                    className="size-4"
                                    aria-hidden="true"
                                />
                            )}
                            Hapus Kebijakan
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
