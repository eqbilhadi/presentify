import { router, usePage } from '@inertiajs/react';
import {
    AlertCircle,
    AlertTriangle,
    ArrowRight,
    Check,
    ChevronDown,
    ChevronUp,
    Copy,
    Database,
    RotateCcw,
    Search,
    SlidersHorizontal,
} from 'lucide-react';
import { useEffect, useId, useMemo, useRef, useState } from 'react';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { usePermission } from '@/hooks/use-permission';
import {
    AI_COMMAND_BAR_OPEN_EVENT,
    type AiCommandBarOpenDetail,
} from '@/lib/ai-command-bar';
import { savePendingAiPolicyDraft } from '@/lib/ai-policy-draft';
import {
    policyDraft as commandPolicyDraftRoute,
    query as commandQueryRoute,
} from '@/routes/tenant/ai/command';
import { index as policiesIndexRoute } from '@/routes/tenant/policies';
import type {
    AiCommandPolicyDraftResult,
    AiCommandQueryCellValue,
    AiCommandQueryResult,
    AttendanceMethod,
    AttendanceWorkPattern,
    TenancyState,
} from '@/types';

type CommandTab = 'query' | 'policy';

const QUERY_EXAMPLES: string[] = [
    'Tampilkan daftar pegawai yang terlambat',
    'Rekap jumlah pegawai aktif pada setiap unit kerja',
    'Daftar pengajuan izin, sakit, atau cuti terbaru',
];

const POLICY_EXAMPLES: Array<{ label: string; instruction: string }> = [
    {
        label: 'Jam Tetap WITA',
        instruction:
            'Kebijakan jam tetap 07:30 sampai 16:00 WITA Senin-Jumat, toleransi 10 menit, bulanan 90 menit, metode GPS selfie dan QR kiosk, radius 100 meter.',
    },
    {
        label: 'Shift 3 Regu 7 Hari',
        instruction:
            'Aturan shift bergilir 7 hari termasuk jaga malam lintas tengah malam, metode QR kiosk, toleransi 5 menit.',
    },
    {
        label: 'Flexi-Time 8 Jam WFA',
        instruction:
            'Kebijakan flexi-time 8 jam kerja harian Senin sampai Jumat dengan metode browser remote untuk tim WFA.',
    },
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

const DAY_LABELS: Record<number, string> = {
    1: 'Sen',
    2: 'Sel',
    3: 'Rab',
    4: 'Kam',
    5: 'Jum',
    6: 'Sab',
    7: 'Min',
};

function readXsrfTokenFromCookie(): string | null {
    if (typeof document === 'undefined') {
        return null;
    }

    const match = document.cookie
        .split('; ')
        .find((row) => row.startsWith('XSRF-TOKEN='));

    if (!match) {
        return null;
    }

    try {
        return decodeURIComponent(match.slice('XSRF-TOKEN='.length));
    } catch {
        return null;
    }
}

function formatColumnHeader(column: string): string {
    return column
        .replace(/_/g, ' ')
        .replace(/\b\w/g, (char) => char.toUpperCase());
}

function formatCellValue(value: AiCommandQueryCellValue): string {
    if (value === null || value === undefined || value === '') {
        return '-';
    }

    if (typeof value === 'boolean') {
        return value ? 'Ya' : 'Tidak';
    }

    return String(value);
}

function formatWorkingDays(days: number[]): string {
    return days.map((day) => DAY_LABELS[day] ?? String(day)).join(', ');
}

function formatTimezoneShort(timezone?: string): string {
    switch (timezone) {
        case 'Asia/Makassar':
            return 'WITA (Asia/Makassar)';
        case 'Asia/Jayapura':
            return 'WIT (Asia/Jayapura)';
        case 'Asia/Jakarta':
        case undefined:
        case '':
            return 'WIB (Asia/Jakarta)';
        default:
            return timezone;
    }
}

export function AiCommandBar() {
    const { props } = usePage<{ tenancy?: TenancyState }>();
    const tenant = props.tenancy?.current ?? null;
    const { can } = usePermission();

    const canUseCommandBar = Boolean(tenant) && can('ai.command_bar.use');
    const canDraftPolicy = canUseCommandBar && can('policies.create');

    const [open, setOpen] = useState(false);
    const [activeTab, setActiveTab] = useState<CommandTab>('query');

    const [question, setQuestion] = useState('');
    const [queryLoading, setQueryLoading] = useState(false);
    const [queryError, setQueryError] = useState<string | null>(null);
    const [queryResult, setQueryResult] = useState<AiCommandQueryResult | null>(
        null,
    );
    const [showSql, setShowSql] = useState(false);
    const [copiedSql, setCopiedSql] = useState(false);

    const [instruction, setInstruction] = useState('');
    const [policyLoading, setPolicyLoading] = useState(false);
    const [policyError, setPolicyError] = useState<string | null>(null);
    const [policyResult, setPolicyResult] =
        useState<AiCommandPolicyDraftResult | null>(null);

    const queryInputRef = useRef<HTMLInputElement | null>(null);
    const policyInputRef = useRef<HTMLTextAreaElement | null>(null);
    const queryInputId = useId();
    const policyInputId = useId();

    const isMac = useMemo(() => {
        if (typeof navigator === 'undefined') {
            return false;
        }

        return /Mac|iPhone|iPad|iPod/i.test(navigator.platform);
    }, []);

    useEffect(() => {
        if (!canUseCommandBar) {
            return;
        }

        const handleKeyDown = (event: KeyboardEvent) => {
            if (
                (event.metaKey || event.ctrlKey) &&
                event.key.toLowerCase() === 'k'
            ) {
                event.preventDefault();
                setOpen((previous) => !previous);
            }
        };

        const handleOpenRequest = (event: Event) => {
            const detail =
                event instanceof CustomEvent
                    ? (event.detail as AiCommandBarOpenDetail | undefined)
                    : undefined;
            const requestedTab =
                detail?.tab === 'policy' && canDraftPolicy ? 'policy' : 'query';

            setActiveTab(requestedTab);

            if (typeof detail?.prompt === 'string' && detail.prompt.trim()) {
                if (requestedTab === 'policy') {
                    setInstruction(detail.prompt);
                } else {
                    setQuestion(detail.prompt);
                }
            }

            setOpen(true);
        };

        window.addEventListener('keydown', handleKeyDown);
        window.addEventListener(AI_COMMAND_BAR_OPEN_EVENT, handleOpenRequest);

        return () => {
            window.removeEventListener('keydown', handleKeyDown);
            window.removeEventListener(
                AI_COMMAND_BAR_OPEN_EVENT,
                handleOpenRequest,
            );
        };
    }, [canUseCommandBar, canDraftPolicy]);

    useEffect(() => {
        if (!open) {
            return;
        }

        const timer = window.setTimeout(() => {
            if (activeTab === 'query') {
                queryInputRef.current?.focus();
            } else {
                policyInputRef.current?.focus();
            }
        }, 40);

        return () => window.clearTimeout(timer);
    }, [open, activeTab]);

    if (!canUseCommandBar || !tenant) {
        return null;
    }

    async function runQuery(targetQuestion: string) {
        const trimmed = targetQuestion.trim();
        if (trimmed.length < 3) {
            setQueryError('Pertanyaan analisis data minimal 3 karakter.');
            return;
        }

        setQueryLoading(true);
        setQueryError(null);
        setCopiedSql(false);

        try {
            const xsrfToken = readXsrfTokenFromCookie();
            const headers: Record<string, string> = {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            };
            if (xsrfToken) {
                headers['X-XSRF-TOKEN'] = xsrfToken;
            }

            const response = await window.fetch(commandQueryRoute.url(), {
                method: 'POST',
                credentials: 'same-origin',
                headers,
                body: JSON.stringify({ question: trimmed }),
            });

            const json = (await response
                .json()
                .catch(() => ({}))) as Partial<AiCommandQueryResult> & {
                message?: string;
                errors?: Record<string, string[]>;
            };

            if (!response.ok || typeof json.sql !== 'string') {
                const firstFieldError = json.errors
                    ? Object.values(json.errors)[0]?.[0]
                    : undefined;
                setQueryError(
                    firstFieldError ??
                        json.message ??
                        'Gagal menjalankan query data instansi. Periksa pertanyaan lalu coba lagi.',
                );
                return;
            }

            setQueryResult({
                question: json.question ?? trimmed,
                sql: json.sql,
                explanation: json.explanation ?? '',
                summary: json.summary ?? '',
                columns: Array.isArray(json.columns) ? json.columns : [],
                rows: Array.isArray(json.rows) ? json.rows : [],
                row_count:
                    typeof json.row_count === 'number' ? json.row_count : 0,
                max_rows:
                    typeof json.max_rows === 'number' ? json.max_rows : 100,
                execution_ms:
                    typeof json.execution_ms === 'number'
                        ? json.execution_ms
                        : 0,
                model: typeof json.model === 'string' ? json.model : '-',
            });
            setShowSql(false);
        } catch {
            setQueryError(
                'Koneksi ke server terganggu saat menjalankan query. Coba beberapa saat lagi.',
            );
        } finally {
            setQueryLoading(false);
        }
    }

    async function runPolicyDraft(targetInstruction: string) {
        const trimmed = targetInstruction.trim();
        if (trimmed.length < 10) {
            setPolicyError(
                'Instruksi kebijakan minimal 10 karakter agar aturan dapat disusun dengan akurat.',
            );
            return;
        }

        setPolicyLoading(true);
        setPolicyError(null);

        try {
            const xsrfToken = readXsrfTokenFromCookie();
            const headers: Record<string, string> = {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            };
            if (xsrfToken) {
                headers['X-XSRF-TOKEN'] = xsrfToken;
            }

            const response = await window.fetch(commandPolicyDraftRoute.url(), {
                method: 'POST',
                credentials: 'same-origin',
                headers,
                body: JSON.stringify({ instruction: trimmed }),
            });

            const json = (await response
                .json()
                .catch(() => ({}))) as Partial<AiCommandPolicyDraftResult> & {
                message?: string;
                errors?: Record<string, string[]>;
            };

            if (!response.ok || !json.draft) {
                const firstFieldError = json.errors
                    ? Object.values(json.errors)[0]?.[0]
                    : undefined;
                setPolicyError(
                    firstFieldError ??
                        json.message ??
                        'Gagal menyusun draf kebijakan presensi. Periksa instruksi lalu coba lagi.',
                );
                return;
            }

            setPolicyResult({
                instruction: json.instruction ?? trimmed,
                summary: json.summary ?? '',
                draft: json.draft,
                warnings: Array.isArray(json.warnings) ? json.warnings : [],
                model: typeof json.model === 'string' ? json.model : '-',
            });
        } catch {
            setPolicyError(
                'Koneksi ke server terganggu saat menyusun draf kebijakan. Coba beberapa saat lagi.',
            );
        } finally {
            setPolicyLoading(false);
        }
    }

    function handleQuerySubmit(event: React.FormEvent) {
        event.preventDefault();
        if (!queryLoading) {
            void runQuery(question);
        }
    }

    function handlePolicySubmit(event: React.FormEvent) {
        event.preventDefault();
        if (!policyLoading) {
            void runPolicyDraft(instruction);
        }
    }

    async function handleCopySql() {
        if (!queryResult?.sql || typeof navigator === 'undefined') {
            return;
        }

        try {
            await navigator.clipboard.writeText(queryResult.sql);
            setCopiedSql(true);
            window.setTimeout(() => setCopiedSql(false), 2000);
        } catch {
            // Clipboard permission denied in non-secure context.
        }
    }

    function handleOpenInPolicyForm() {
        if (!policyResult || !tenant) {
            return;
        }

        savePendingAiPolicyDraft(tenant.slug, {
            instruction: policyResult.instruction,
            summary: policyResult.summary,
            warnings: policyResult.warnings,
            draft: policyResult.draft,
        });

        setOpen(false);

        const targetUrl = policiesIndexRoute.url();
        if (window.location.pathname !== targetUrl) {
            router.visit(targetUrl);
        }
    }

    const activeDraft = policyResult?.draft ?? null;
    const activeRules = activeDraft?.rules_json ?? null;

    return (
        <>
            <Button
                type="button"
                variant="outline"
                size="sm"
                onClick={() => setOpen(true)}
                aria-label="Buka Perintah AI (Ctrl+K)"
                className="size-11 shrink-0 justify-center gap-2 border-border bg-background px-0 text-muted-foreground hover:text-foreground md:h-9 md:w-auto md:px-3"
            >
                <Search className="size-4" aria-hidden="true" />
                <span className="hidden text-sm font-normal md:inline">
                    Perintah AI
                </span>
                <kbd className="pointer-events-none hidden h-5 items-center gap-0.5 rounded border border-border bg-muted px-1.5 font-mono text-[11px] font-medium text-muted-foreground select-none md:inline-flex">
                    {isMac ? 'Cmd' : 'Ctrl'} K
                </kbd>
            </Button>

            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="flex max-h-[85vh] w-[calc(100vw-1.5rem)] flex-col gap-0 overflow-hidden p-0 sm:max-w-3xl">
                    <DialogHeader className="border-b border-border px-5 pt-5 pb-4">
                        <div className="flex flex-wrap items-center justify-between gap-2 pr-8">
                            <div>
                                <DialogTitle className="text-base font-semibold">
                                    Perintah AI Instansi
                                </DialogTitle>
                                <DialogDescription className="mt-0.5 text-xs text-muted-foreground">
                                    Analisis data kehadiran read-only dan
                                    penyusunan draf kebijakan untuk{' '}
                                    {tenant.name}.
                                </DialogDescription>
                            </div>
                        </div>

                        <div
                            role="tablist"
                            aria-label="Mode Perintah AI"
                            className="mt-3 inline-flex w-full rounded-md border border-border bg-muted/40 p-1 sm:w-auto"
                        >
                            <button
                                type="button"
                                role="tab"
                                aria-selected={activeTab === 'query'}
                                onClick={() => setActiveTab('query')}
                                className={`inline-flex flex-1 items-center justify-center gap-2 rounded-sm px-3 py-1.5 text-xs font-medium transition-colors sm:flex-none ${
                                    activeTab === 'query'
                                        ? 'bg-background text-foreground shadow-xs'
                                        : 'text-muted-foreground hover:text-foreground'
                                }`}
                            >
                                <Database
                                    className="size-3.5"
                                    aria-hidden="true"
                                />
                                Tanya Data
                            </button>

                            {canDraftPolicy && (
                                <button
                                    type="button"
                                    role="tab"
                                    aria-selected={activeTab === 'policy'}
                                    onClick={() => setActiveTab('policy')}
                                    className={`inline-flex flex-1 items-center justify-center gap-2 rounded-sm px-3 py-1.5 text-xs font-medium transition-colors sm:flex-none ${
                                        activeTab === 'policy'
                                            ? 'bg-background text-foreground shadow-xs'
                                            : 'text-muted-foreground hover:text-foreground'
                                    }`}
                                >
                                    <SlidersHorizontal
                                        className="size-3.5"
                                        aria-hidden="true"
                                    />
                                    Draf Kebijakan
                                </button>
                            )}
                        </div>
                    </DialogHeader>

                    <div className="flex-1 overflow-y-auto px-5 py-4">
                        {activeTab === 'query' && (
                            <div
                                role="tabpanel"
                                aria-label="Tanya Data"
                                className="space-y-4"
                            >
                                <form
                                    onSubmit={handleQuerySubmit}
                                    className="space-y-2"
                                >
                                    <Label
                                        htmlFor={queryInputId}
                                        className="text-xs font-medium text-foreground"
                                    >
                                        Pertanyaan Data Instansi
                                    </Label>
                                    <div className="flex flex-col gap-2 sm:flex-row">
                                        <Input
                                            id={queryInputId}
                                            ref={queryInputRef}
                                            value={question}
                                            onChange={(event) =>
                                                setQuestion(event.target.value)
                                            }
                                            placeholder="Contoh: Siapa saja pegawai yang terlambat minggu ini?"
                                            maxLength={500}
                                            disabled={queryLoading}
                                            className="flex-1"
                                        />
                                        <Button
                                            type="submit"
                                            disabled={
                                                queryLoading ||
                                                question.trim().length < 3
                                            }
                                            className="shrink-0"
                                        >
                                            {queryLoading ? (
                                                <>
                                                    <Spinner className="mr-1.5 size-4" />
                                                    Memproses...
                                                </>
                                            ) : (
                                                'Jalankan Query'
                                            )}
                                        </Button>
                                    </div>
                                </form>

                                {queryError && (
                                    <Alert variant="destructive">
                                        <AlertCircle
                                            className="size-4"
                                            aria-hidden="true"
                                        />
                                        <AlertTitle>
                                            Query tidak dapat dijalankan
                                        </AlertTitle>
                                        <AlertDescription className="space-y-2">
                                            <p>{queryError}</p>
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                onClick={() =>
                                                    void runQuery(question)
                                                }
                                                disabled={
                                                    queryLoading ||
                                                    question.trim().length < 3
                                                }
                                            >
                                                Coba Lagi
                                            </Button>
                                        </AlertDescription>
                                    </Alert>
                                )}

                                {queryLoading && (
                                    <div className="flex items-center gap-3 rounded-md border border-border bg-muted/30 px-4 py-6 text-sm text-muted-foreground">
                                        <Spinner className="size-4 shrink-0" />
                                        <span>
                                            Menyusun query SQL read-only dan
                                            membaca database instansi...
                                        </span>
                                    </div>
                                )}

                                {!queryLoading && !queryResult && (
                                    <div className="rounded-md border border-dashed border-border bg-muted/20 p-4">
                                        <p className="text-sm font-medium text-foreground">
                                            Belum ada hasil query
                                        </p>
                                        <p className="mt-1 text-xs text-muted-foreground">
                                            Query hanya membaca data unit,
                                            pegawai, kehadiran, kebijakan, izin,
                                            dan lembur milik instansi ini
                                            (maksimal 100 baris). Pilih salah
                                            satu contoh untuk langsung mencoba:
                                        </p>
                                        <div className="mt-3 flex flex-wrap gap-2">
                                            {QUERY_EXAMPLES.map((example) => (
                                                <button
                                                    key={example}
                                                    type="button"
                                                    onClick={() => {
                                                        setQuestion(example);
                                                        void runQuery(example);
                                                    }}
                                                    className="rounded-md border border-border bg-background px-2.5 py-1.5 text-left text-xs text-foreground transition-colors hover:bg-accent"
                                                >
                                                    {example}
                                                </button>
                                            ))}
                                        </div>
                                    </div>
                                )}

                                {!queryLoading && queryResult && (
                                    <div className="space-y-3">
                                        <div className="rounded-md border border-border bg-card p-3.5">
                                            <p className="text-sm text-foreground">
                                                {queryResult.summary}
                                            </p>
                                            <div className="mt-2.5 flex flex-wrap items-center justify-between gap-2 text-xs text-muted-foreground">
                                                <div className="flex flex-wrap items-center gap-2 tabular-nums">
                                                    <Badge
                                                        variant="secondary"
                                                        className="font-normal tabular-nums"
                                                    >
                                                        {queryResult.row_count}{' '}
                                                        / {queryResult.max_rows}{' '}
                                                        baris
                                                    </Badge>
                                                    <span>
                                                        {
                                                            queryResult.execution_ms
                                                        }{' '}
                                                        ms
                                                    </span>
                                                    <span className="text-border">
                                                        |
                                                    </span>
                                                    <span>
                                                        Model:{' '}
                                                        {queryResult.model}
                                                    </span>
                                                </div>

                                                <div className="flex items-center gap-1.5">
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="sm"
                                                        aria-expanded={showSql}
                                                        onClick={() =>
                                                            setShowSql(
                                                                (prev) => !prev,
                                                            )
                                                        }
                                                        className="h-7 gap-1 px-2 text-xs"
                                                    >
                                                        {showSql ? (
                                                            <ChevronUp
                                                                className="size-3.5"
                                                                aria-hidden="true"
                                                            />
                                                        ) : (
                                                            <ChevronDown
                                                                className="size-3.5"
                                                                aria-hidden="true"
                                                            />
                                                        )}
                                                        {showSql
                                                            ? 'Sembunyikan SQL'
                                                            : 'Pratinjau SQL'}
                                                    </Button>
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="sm"
                                                        onClick={() => {
                                                            setQueryResult(
                                                                null,
                                                            );
                                                            setQueryError(null);
                                                            setShowSql(false);
                                                        }}
                                                        className="h-7 gap-1 px-2 text-xs text-muted-foreground"
                                                    >
                                                        <RotateCcw
                                                            className="size-3"
                                                            aria-hidden="true"
                                                        />
                                                        Bersihkan
                                                    </Button>
                                                </div>
                                            </div>

                                            {showSql && (
                                                <div className="mt-3 rounded-md border border-border bg-muted/50 p-3">
                                                    <div className="mb-1.5 flex items-center justify-between gap-2">
                                                        <span className="text-[11px] font-medium text-muted-foreground">
                                                            SQL Read-Only
                                                            Tervalidasi
                                                        </span>
                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            size="sm"
                                                            onClick={() =>
                                                                void handleCopySql()
                                                            }
                                                            className="h-6 gap-1 px-2 text-[11px]"
                                                        >
                                                            {copiedSql ? (
                                                                <>
                                                                    <Check
                                                                        className="size-3"
                                                                        aria-hidden="true"
                                                                    />
                                                                    Tersalin
                                                                </>
                                                            ) : (
                                                                <>
                                                                    <Copy
                                                                        className="size-3"
                                                                        aria-hidden="true"
                                                                    />
                                                                    Salin SQL
                                                                </>
                                                            )}
                                                        </Button>
                                                    </div>
                                                    <pre className="overflow-x-auto font-mono text-xs leading-relaxed text-foreground">
                                                        {queryResult.sql}
                                                    </pre>
                                                </div>
                                            )}
                                        </div>

                                        {queryResult.rows.length === 0 ? (
                                            <div className="rounded-md border border-border bg-muted/20 px-4 py-6 text-center text-xs text-muted-foreground">
                                                Query berhasil dijalankan, namun
                                                tidak ada catatan yang cocok
                                                dengan kriteria pertanyaan Anda.
                                            </div>
                                        ) : (
                                            <div className="overflow-x-auto rounded-md border border-border">
                                                <table className="w-full border-collapse text-left text-xs">
                                                    <thead className="border-b border-border bg-muted/50 text-muted-foreground">
                                                        <tr>
                                                            {queryResult.columns.map(
                                                                (column) => (
                                                                    <th
                                                                        key={
                                                                            column
                                                                        }
                                                                        className="px-3 py-2 font-medium whitespace-nowrap"
                                                                    >
                                                                        {formatColumnHeader(
                                                                            column,
                                                                        )}
                                                                    </th>
                                                                ),
                                                            )}
                                                        </tr>
                                                    </thead>
                                                    <tbody className="divide-y divide-border bg-background tabular-nums">
                                                        {queryResult.rows.map(
                                                            (row, rowIndex) => (
                                                                <tr
                                                                    key={
                                                                        rowIndex
                                                                    }
                                                                    className="hover:bg-muted/30"
                                                                >
                                                                    {queryResult.columns.map(
                                                                        (
                                                                            column,
                                                                        ) => (
                                                                            <td
                                                                                key={
                                                                                    column
                                                                                }
                                                                                className="px-3 py-2 whitespace-nowrap text-foreground"
                                                                            >
                                                                                {formatCellValue(
                                                                                    row[
                                                                                        column
                                                                                    ] ??
                                                                                        null,
                                                                                )}
                                                                            </td>
                                                                        ),
                                                                    )}
                                                                </tr>
                                                            ),
                                                        )}
                                                    </tbody>
                                                </table>
                                            </div>
                                        )}
                                    </div>
                                )}
                            </div>
                        )}

                        {activeTab === 'policy' && canDraftPolicy && (
                            <div
                                role="tabpanel"
                                aria-label="Draf Kebijakan"
                                className="space-y-4"
                            >
                                <form
                                    onSubmit={handlePolicySubmit}
                                    className="space-y-2.5"
                                >
                                    <Label
                                        htmlFor={policyInputId}
                                        className="text-xs font-medium text-foreground"
                                    >
                                        Instruksi Aturan Kebijakan Presensi
                                    </Label>
                                    <textarea
                                        id={policyInputId}
                                        ref={policyInputRef}
                                        rows={3}
                                        value={instruction}
                                        onChange={(event) =>
                                            setInstruction(event.target.value)
                                        }
                                        onKeyDown={(event) => {
                                            if (
                                                (event.metaKey ||
                                                    event.ctrlKey) &&
                                                event.key === 'Enter' &&
                                                !policyLoading
                                            ) {
                                                event.preventDefault();
                                                void runPolicyDraft(
                                                    instruction,
                                                );
                                            }
                                        }}
                                        maxLength={1500}
                                        disabled={policyLoading}
                                        placeholder="Contoh: Buat kebijakan shift 3 regu 7 hari untuk unit IGD, metode QR kiosk, toleransi terlambat 5 menit per hari."
                                        className="flex w-full rounded-md border border-input bg-background px-3 py-2 text-sm text-foreground ring-offset-background placeholder:text-muted-foreground focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-none disabled:cursor-not-allowed disabled:opacity-50"
                                    />
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <span className="text-xs text-muted-foreground">
                                            Draf hanya disusun untuk pratinjau
                                            dan belum disimpan ke database.
                                        </span>
                                        <Button
                                            type="submit"
                                            disabled={
                                                policyLoading ||
                                                instruction.trim().length < 10
                                            }
                                        >
                                            {policyLoading ? (
                                                <>
                                                    <Spinner className="mr-1.5 size-4" />
                                                    Menyusun Draf...
                                                </>
                                            ) : (
                                                'Susun Draf Kebijakan'
                                            )}
                                        </Button>
                                    </div>
                                </form>

                                {policyError && (
                                    <Alert variant="destructive">
                                        <AlertCircle
                                            className="size-4"
                                            aria-hidden="true"
                                        />
                                        <AlertTitle>
                                            Draf kebijakan tidak dapat disusun
                                        </AlertTitle>
                                        <AlertDescription className="space-y-2">
                                            <p>{policyError}</p>
                                            <Button
                                                type="button"
                                                size="sm"
                                                variant="outline"
                                                onClick={() =>
                                                    void runPolicyDraft(
                                                        instruction,
                                                    )
                                                }
                                                disabled={
                                                    policyLoading ||
                                                    instruction.trim().length <
                                                        10
                                                }
                                            >
                                                Coba Lagi
                                            </Button>
                                        </AlertDescription>
                                    </Alert>
                                )}

                                {policyLoading && (
                                    <div className="flex items-center gap-3 rounded-md border border-border bg-muted/30 px-4 py-6 text-sm text-muted-foreground">
                                        <Spinner className="size-4 shrink-0" />
                                        <span>
                                            Menyusun struktur aturan kebijakan
                                            dan memvalidasi skema presensi...
                                        </span>
                                    </div>
                                )}

                                {!policyLoading && !policyResult && (
                                    <div className="rounded-md border border-dashed border-border bg-muted/20 p-4">
                                        <p className="text-sm font-medium text-foreground">
                                            Belum ada draf kebijakan
                                        </p>
                                        <p className="mt-1 text-xs text-muted-foreground">
                                            Tuliskan pola kerja (Jam Tetap,
                                            Shift, atau Flexi-Time), hari kerja,
                                            zona waktu, toleransi keterlambatan,
                                            metode presensi, atau geofence.
                                            Contoh cepat:
                                        </p>
                                        <div className="mt-3 flex flex-wrap gap-2">
                                            {POLICY_EXAMPLES.map((example) => (
                                                <button
                                                    key={example.label}
                                                    type="button"
                                                    onClick={() => {
                                                        setInstruction(
                                                            example.instruction,
                                                        );
                                                        void runPolicyDraft(
                                                            example.instruction,
                                                        );
                                                    }}
                                                    className="rounded-md border border-border bg-background px-2.5 py-1.5 text-left text-xs text-foreground transition-colors hover:bg-accent"
                                                >
                                                    {example.label}
                                                </button>
                                            ))}
                                        </div>
                                    </div>
                                )}

                                {!policyLoading &&
                                    policyResult &&
                                    activeDraft &&
                                    activeRules && (
                                        <div className="space-y-3 rounded-md border border-border bg-card p-4">
                                            <div className="flex flex-wrap items-start justify-between gap-2 border-b border-border pb-3">
                                                <div>
                                                    <div className="flex flex-wrap items-center gap-2">
                                                        <h3 className="text-sm font-semibold text-foreground">
                                                            {activeDraft.name}
                                                        </h3>
                                                        {activeDraft.code && (
                                                            <Badge
                                                                variant="outline"
                                                                className="font-mono text-[11px]"
                                                            >
                                                                {
                                                                    activeDraft.code
                                                                }
                                                            </Badge>
                                                        )}
                                                        <Badge variant="secondary">
                                                            {
                                                                PATTERN_LABELS[
                                                                    activeDraft
                                                                        .work_pattern
                                                                ]
                                                            }
                                                        </Badge>
                                                    </div>
                                                    <p className="mt-1 text-xs text-muted-foreground">
                                                        {policyResult.summary}
                                                    </p>
                                                </div>
                                                <span className="text-[11px] text-muted-foreground">
                                                    Model: {policyResult.model}
                                                </span>
                                            </div>

                                            {policyResult.warnings.length >
                                                0 && (
                                                <Alert className="border-amber-300 bg-amber-50/70 text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200">
                                                    <AlertTriangle
                                                        className="size-4"
                                                        aria-hidden="true"
                                                    />
                                                    <AlertTitle className="text-xs font-semibold">
                                                        Catatan Peninjauan
                                                    </AlertTitle>
                                                    <AlertDescription className="mt-1 text-xs">
                                                        <ul className="list-disc space-y-1 pl-4">
                                                            {policyResult.warnings.map(
                                                                (
                                                                    warning,
                                                                    idx,
                                                                ) => (
                                                                    <li
                                                                        key={
                                                                            idx
                                                                        }
                                                                    >
                                                                        {
                                                                            warning
                                                                        }
                                                                    </li>
                                                                ),
                                                            )}
                                                        </ul>
                                                    </AlertDescription>
                                                </Alert>
                                            )}

                                            <dl className="grid grid-cols-1 gap-3 text-xs tabular-nums sm:grid-cols-2">
                                                <div className="rounded-md border border-border/80 bg-muted/20 p-2.5">
                                                    <dt className="text-muted-foreground">
                                                        Zona Waktu & Hari Kerja
                                                    </dt>
                                                    <dd className="mt-1 font-medium text-foreground">
                                                        {formatTimezoneShort(
                                                            activeRules.timezone,
                                                        )}
                                                    </dd>
                                                    <dd className="mt-0.5 text-muted-foreground">
                                                        {formatWorkingDays(
                                                            activeRules.working_days,
                                                        )}
                                                    </dd>
                                                </div>

                                                <div className="rounded-md border border-border/80 bg-muted/20 p-2.5">
                                                    <dt className="text-muted-foreground">
                                                        Toleransi Keterlambatan
                                                    </dt>
                                                    <dd className="mt-1 font-medium text-foreground">
                                                        Harian:{' '}
                                                        {
                                                            activeRules.late_tolerance_minutes
                                                        }{' '}
                                                        menit
                                                    </dd>
                                                    <dd className="mt-0.5 text-muted-foreground">
                                                        Bulanan:{' '}
                                                        {
                                                            activeRules.monthly_late_tolerance_minutes
                                                        }{' '}
                                                        menit
                                                    </dd>
                                                </div>

                                                <div className="rounded-md border border-border/80 bg-muted/20 p-2.5">
                                                    <dt className="text-muted-foreground">
                                                        Metode Presensi
                                                    </dt>
                                                    <dd className="mt-1.5 flex flex-wrap gap-1.5">
                                                        {activeRules.allowed_methods.map(
                                                            (method) => (
                                                                <Badge
                                                                    key={method}
                                                                    variant="outline"
                                                                    className="text-[11px] font-normal"
                                                                >
                                                                    {METHOD_LABELS[
                                                                        method
                                                                    ] ?? method}
                                                                </Badge>
                                                            ),
                                                        )}
                                                    </dd>
                                                </div>

                                                <div className="rounded-md border border-border/80 bg-muted/20 p-2.5">
                                                    <dt className="text-muted-foreground">
                                                        Geofence Lokasi
                                                    </dt>
                                                    <dd className="mt-1 font-medium text-foreground">
                                                        {activeRules.geofence
                                                            ?.enabled
                                                            ? `Aktif (radius ${activeRules.geofence.radius_meters} m)`
                                                            : `Nonaktif (radius cadangan ${activeRules.geofence?.radius_meters ?? 150} m)`}
                                                    </dd>
                                                    {activeRules.geofence
                                                        ?.latitude !== null &&
                                                        activeRules.geofence
                                                            ?.latitude !==
                                                            undefined &&
                                                        activeRules.geofence
                                                            ?.longitude !==
                                                            null &&
                                                        activeRules.geofence
                                                            ?.longitude !==
                                                            undefined && (
                                                            <dd className="mt-0.5 text-muted-foreground">
                                                                {
                                                                    activeRules
                                                                        .geofence
                                                                        .latitude
                                                                }
                                                                ,{' '}
                                                                {
                                                                    activeRules
                                                                        .geofence
                                                                        .longitude
                                                                }
                                                            </dd>
                                                        )}
                                                </div>
                                            </dl>

                                            <div className="rounded-md border border-border/80 bg-muted/20 p-2.5 text-xs tabular-nums">
                                                <p className="text-muted-foreground">
                                                    Rincian Jadwal Kerja
                                                </p>
                                                {activeDraft.work_pattern ===
                                                    'fixed' &&
                                                    activeRules.fixed && (
                                                        <p className="mt-1 font-medium text-foreground">
                                                            Masuk{' '}
                                                            {
                                                                activeRules
                                                                    .fixed
                                                                    .start_time
                                                            }{' '}
                                                            s.d. Pulang{' '}
                                                            {
                                                                activeRules
                                                                    .fixed
                                                                    .end_time
                                                            }{' '}
                                                            (istirahat{' '}
                                                            {activeRules.fixed
                                                                .break_minutes ??
                                                                0}{' '}
                                                            menit)
                                                        </p>
                                                    )}

                                                {activeDraft.work_pattern ===
                                                    'shift' &&
                                                    activeRules.shifts && (
                                                        <ul className="mt-1.5 space-y-1">
                                                            {activeRules.shifts.map(
                                                                (shift) => (
                                                                    <li
                                                                        key={
                                                                            shift.code
                                                                        }
                                                                        className="flex flex-wrap items-center justify-between gap-2 font-medium text-foreground"
                                                                    >
                                                                        <span>
                                                                            {
                                                                                shift.name
                                                                            }{' '}
                                                                            (
                                                                            {
                                                                                shift.code
                                                                            }
                                                                            )
                                                                        </span>
                                                                        <span>
                                                                            {
                                                                                shift.start_time
                                                                            }{' '}
                                                                            s.d.{' '}
                                                                            {
                                                                                shift.end_time
                                                                            }
                                                                            {shift.crosses_midnight
                                                                                ? ' (lintas hari)'
                                                                                : ''}
                                                                        </span>
                                                                    </li>
                                                                ),
                                                            )}
                                                        </ul>
                                                    )}

                                                {activeDraft.work_pattern ===
                                                    'flexi' &&
                                                    activeRules.flexi && (
                                                        <p className="mt-1 font-medium text-foreground">
                                                            Target{' '}
                                                            {
                                                                activeRules
                                                                    .flexi
                                                                    .required_daily_minutes
                                                            }{' '}
                                                            menit/hari, rentang
                                                            check-in{' '}
                                                            {
                                                                activeRules
                                                                    .flexi
                                                                    .earliest_check_in
                                                            }{' '}
                                                            s.d.{' '}
                                                            {
                                                                activeRules
                                                                    .flexi
                                                                    .latest_check_in
                                                            }
                                                        </p>
                                                    )}
                                            </div>

                                            <div className="flex flex-wrap items-center justify-end gap-2 border-t border-border pt-3">
                                                <Button
                                                    type="button"
                                                    variant="outline"
                                                    size="sm"
                                                    onClick={() => {
                                                        setPolicyResult(null);
                                                        setPolicyError(null);
                                                    }}
                                                >
                                                    Reset Draf
                                                </Button>
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    onClick={
                                                        handleOpenInPolicyForm
                                                    }
                                                >
                                                    Buka di Form Kebijakan
                                                    <ArrowRight
                                                        className="ml-1.5 size-3.5"
                                                        aria-hidden="true"
                                                    />
                                                </Button>
                                            </div>
                                        </div>
                                    )}
                            </div>
                        )}
                    </div>
                </DialogContent>
            </Dialog>
        </>
    );
}
