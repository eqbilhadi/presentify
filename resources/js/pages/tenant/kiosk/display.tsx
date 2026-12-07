import { Head, router } from '@inertiajs/react';
import {
    AlertCircle,
    CheckCircle2,
    Clock,
    LogOut,
    Maximize2,
    Minimize2,
    QrCode,
    RefreshCw,
    UserCheck,
} from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import kioskRoutes from '@/routes/tenant/kiosk';

type KioskQrPayload = {
    qr_token: string;
    qr_svg: string;
    device_id: string;
    device_name: string;
    unit_id: number | null;
    window: number;
    rotation_seconds: number;
    remaining_seconds: number;
    generated_at: string;
    expires_at: string;
};

type KioskScanResult = {
    action: 'check_in' | 'check_out';
    member_name: string;
    member_nip: string | null;
    status: string;
    recorded_at: string | null;
    worked_minutes: number;
    message: string;
};

type Props = {
    device: {
        id: string;
        name: string;
        unit_name: string | null;
        rotation_seconds: number;
        paired_at: string | null;
    };
    initialQr: KioskQrPayload;
    tenantBranding: {
        name: string;
        logo_url: string | null;
        tagline: string | null;
    };
    serverTime: string;
};

function readXsrfTokenFromCookie(): string | null {
    if (typeof document === 'undefined' || !document.cookie) {
        return null;
    }

    for (const part of document.cookie.split(';')) {
        const trimmed = part.trim();
        if (trimmed.startsWith('XSRF-TOKEN=')) {
            const raw = trimmed.slice('XSRF-TOKEN='.length);
            try {
                return decodeURIComponent(raw);
            } catch {
                return raw;
            }
        }
    }

    return null;
}

function formatTimeOnly(iso: string | null): string {
    if (!iso) {
        return '-';
    }

    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) {
        return '-';
    }

    return new Intl.DateTimeFormat('id-ID', {
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
        hour12: false,
    }).format(date);
}

export default function KioskDisplayPage({
    device,
    initialQr,
    tenantBranding,
    serverTime,
}: Props) {
    const [qrPayload, setQrPayload] = useState<KioskQrPayload>(initialQr);
    const [remainingSeconds, setRemainingSeconds] = useState<number>(
        initialQr.remaining_seconds,
    );
    const [refreshingQr, setRefreshingQr] = useState<boolean>(false);
    const [qrError, setQrError] = useState<string | null>(null);
    const [isFullscreen, setIsFullscreen] = useState<boolean>(false);
    const [clockMs, setClockMs] = useState<number>(() => {
        const parsed = new Date(serverTime).getTime();
        return Number.isNaN(parsed) ? Date.now() : parsed;
    });

    const [scanIdentifier, setScanIdentifier] = useState<string>('');
    const [scanMode, setScanMode] = useState<'auto' | 'check_in' | 'check_out'>(
        'auto',
    );
    const [scanning, setScanning] = useState<boolean>(false);
    const [scanError, setScanError] = useState<string | null>(null);
    const [lastScanResult, setLastScanResult] =
        useState<KioskScanResult | null>(null);
    const [sessionLogs, setSessionLogs] = useState<KioskScanResult[]>([]);

    const scanInputRef = useRef<HTMLInputElement | null>(null);
    const fetchingQrRef = useRef<boolean>(false);

    useEffect(() => {
        const parsed = new Date(serverTime).getTime();
        const baseServerMs = Number.isNaN(parsed) ? Date.now() : parsed;
        const syncClientMs = Date.now();
        setClockMs(baseServerMs);

        const intervalId = window.setInterval(() => {
            setClockMs(baseServerMs + (Date.now() - syncClientMs));
        }, 1000);

        return () => window.clearInterval(intervalId);
    }, [serverTime]);

    const fetchFreshQr = useCallback(async () => {
        if (fetchingQrRef.current) {
            return;
        }

        fetchingQrRef.current = true;
        setRefreshingQr(true);

        try {
            const response = await window.fetch(kioskRoutes.qrToken.url(), {
                method: 'GET',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });

            if (response.status === 401) {
                router.visit(kioskRoutes.pair.url());
                return;
            }

            if (!response.ok) {
                setQrError(
                    'Gagal memuat token QR terbaru. Periksa koneksi jaringan anjungan.',
                );
                return;
            }

            const nextQr = (await response.json()) as KioskQrPayload;
            setQrPayload(nextQr);
            setRemainingSeconds(nextQr.remaining_seconds);
            setQrError(null);
        } catch {
            setQrError('Koneksi jaringan terputus saat memperbarui QR Kiosk.');
        } finally {
            fetchingQrRef.current = false;
            setRefreshingQr(false);
        }
    }, []);

    useEffect(() => {
        const expiresAtMs = new Date(qrPayload.expires_at).getTime();
        const fallbackDeadlineMs =
            Date.now() + qrPayload.remaining_seconds * 1000;
        const targetMs = Number.isNaN(expiresAtMs)
            ? fallbackDeadlineMs
            : expiresAtMs;

        const timerId = window.setInterval(() => {
            const left = Math.max(0, Math.ceil((targetMs - Date.now()) / 1000));
            setRemainingSeconds(left);

            if (left <= 0) {
                void fetchFreshQr();
            }
        }, 1000);

        return () => window.clearInterval(timerId);
    }, [fetchFreshQr, qrPayload.expires_at, qrPayload.remaining_seconds]);

    useEffect(() => {
        const handleFullscreenChange = () => {
            setIsFullscreen(Boolean(document.fullscreenElement));
        };

        document.addEventListener('fullscreenchange', handleFullscreenChange);
        return () =>
            document.removeEventListener(
                'fullscreenchange',
                handleFullscreenChange,
            );
    }, []);

    const toggleFullscreen = async () => {
        try {
            if (!document.fullscreenElement) {
                await document.documentElement.requestFullscreen();
            } else {
                await document.exitFullscreen();
            }
        } catch {
            // Fullscreen API rejected by browser gesture policy.
        }
    };

    const handleUnpair = () => {
        router.post(kioskRoutes.unpair.url());
    };

    const handleSharedScanSubmit = async (event: React.FormEvent) => {
        event.preventDefault();
        const trimmed = scanIdentifier.trim();
        if (trimmed === '' || scanning) {
            return;
        }

        setScanning(true);
        setScanError(null);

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

            const response = await window.fetch(kioskRoutes.scan.url(), {
                method: 'POST',
                credentials: 'same-origin',
                headers,
                body: JSON.stringify({
                    identifier: trimmed,
                    mode: scanMode,
                }),
            });

            if (response.status === 401) {
                router.visit(kioskRoutes.pair.url());
                return;
            }

            const body = (await response.json()) as {
                message?: string;
                errors?: Record<string, string[]>;
            } & Partial<KioskScanResult>;

            if (!response.ok) {
                let errorMsg =
                    body.message ?? 'Presensi anjungan gagal dicatat.';
                if (body.errors) {
                    for (const msgs of Object.values(body.errors)) {
                        if (
                            Array.isArray(msgs) &&
                            typeof msgs[0] === 'string'
                        ) {
                            errorMsg = msgs[0];
                            break;
                        }
                    }
                }
                setScanError(errorMsg);
                return;
            }

            const result: KioskScanResult = {
                action: body.action === 'check_out' ? 'check_out' : 'check_in',
                member_name: body.member_name ?? trimmed,
                member_nip: body.member_nip ?? null,
                status: body.status ?? 'present',
                recorded_at: body.recorded_at ?? new Date().toISOString(),
                worked_minutes: body.worked_minutes ?? 0,
                message: body.message ?? 'Presensi berhasil dicatat.',
            };

            setLastScanResult(result);
            setSessionLogs((prev) => [result, ...prev].slice(0, 5));
            setScanIdentifier('');
            scanInputRef.current?.focus();
        } catch {
            setScanError(
                'Tidak dapat menghubungi server. Periksa koneksi anjungan.',
            );
        } finally {
            setScanning(false);
        }
    };

    const clockText = useMemo(() => {
        const date = new Date(clockMs);
        return {
            time: new Intl.DateTimeFormat('id-ID', {
                hour: '2-digit',
                minute: '2-digit',
                second: '2-digit',
                hour12: false,
            }).format(date),
            date: new Intl.DateTimeFormat('id-ID', {
                weekday: 'long',
                day: 'numeric',
                month: 'long',
                year: 'numeric',
            }).format(date),
        };
    }, [clockMs]);

    const countdownPercent = Math.max(
        0,
        Math.min(
            100,
            Math.round((remainingSeconds / qrPayload.rotation_seconds) * 100),
        ),
    );

    return (
        <>
            <Head title={`Anjungan ${device.name} - ${tenantBranding.name}`} />

            <div className="flex min-h-dvh flex-col bg-background">
                <header className="flex flex-wrap items-center justify-between gap-3 border-b border-border bg-card px-4 py-3 sm:px-6">
                    <div className="flex min-w-0 items-center gap-3">
                        {tenantBranding.logo_url ? (
                            <img
                                src={tenantBranding.logo_url}
                                alt={tenantBranding.name}
                                width={40}
                                height={40}
                                className="size-10 shrink-0 rounded-md border border-border object-contain p-0.5"
                            />
                        ) : (
                            <div className="flex size-10 shrink-0 items-center justify-center rounded-md border border-border bg-muted text-primary">
                                <QrCode className="size-5" aria-hidden="true" />
                            </div>
                        )}
                        <div className="min-w-0 space-y-0.5">
                            <h1 className="truncate text-lg font-semibold tracking-tight text-foreground md:text-xl">
                                {tenantBranding.name}
                            </h1>
                            <p className="truncate text-xs text-muted-foreground sm:text-sm">
                                {device.name}
                                {device.unit_name
                                    ? ` · ${device.unit_name}`
                                    : ''}
                            </p>
                        </div>
                    </div>

                    <div className="flex items-center gap-2 sm:gap-3">
                        <div
                            className="flex items-center gap-2 rounded-md border border-border bg-background px-3 py-1.5"
                            aria-live="polite"
                        >
                            <Clock
                                className="size-4 text-primary"
                                aria-hidden="true"
                            />
                            <div className="text-right">
                                <p className="text-sm leading-none font-semibold text-foreground tabular-nums sm:text-base">
                                    {clockText.time}
                                </p>
                                <p className="mt-0.5 hidden text-[11px] text-muted-foreground sm:block">
                                    {clockText.date}
                                </p>
                            </div>
                        </div>

                        <Button
                            type="button"
                            size="icon"
                            variant="outline"
                            onClick={() => void toggleFullscreen()}
                            aria-label={
                                isFullscreen
                                    ? 'Keluar layar penuh'
                                    : 'Tampilkan layar penuh'
                            }
                            className="min-h-11 min-w-11"
                        >
                            {isFullscreen ? (
                                <Minimize2
                                    className="size-4"
                                    aria-hidden="true"
                                />
                            ) : (
                                <Maximize2
                                    className="size-4"
                                    aria-hidden="true"
                                />
                            )}
                        </Button>

                        <Button
                            type="button"
                            size="icon"
                            variant="ghost"
                            onClick={handleUnpair}
                            aria-label="Putus sesi anjungan"
                            className="min-h-11 min-w-11 text-muted-foreground hover:text-destructive"
                        >
                            <LogOut className="size-4" aria-hidden="true" />
                        </Button>
                    </div>
                </header>

                <main className="mx-auto grid w-full max-w-6xl flex-1 grid-cols-1 gap-6 p-4 sm:p-6 lg:grid-cols-12 lg:items-start">
                    <section className="rounded-lg border border-border bg-card p-6 lg:col-span-6">
                        <div className="flex items-center justify-between gap-2">
                            <div>
                                <h2 className="text-base font-semibold tracking-tight text-foreground">
                                    QR Presensi Dinamis
                                </h2>
                                <p className="text-sm text-muted-foreground">
                                    Pindai dari aplikasi pegawai. Kode berganti
                                    otomatis untuk mencegah tangkapan layar.
                                </p>
                            </div>
                            <Button
                                type="button"
                                size="icon"
                                variant="outline"
                                disabled={refreshingQr}
                                onClick={() => void fetchFreshQr()}
                                aria-label="Segarkan QR sekarang"
                                className="min-h-11 min-w-11 shrink-0"
                            >
                                {refreshingQr ? (
                                    <Spinner className="size-4" />
                                ) : (
                                    <RefreshCw
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                )}
                            </Button>
                        </div>

                        {qrError && (
                            <Alert variant="destructive" className="mt-4">
                                <AlertCircle
                                    className="size-4"
                                    aria-hidden="true"
                                />
                                <AlertDescription>{qrError}</AlertDescription>
                            </Alert>
                        )}

                        <div className="mt-6 flex flex-col items-center">
                            <div
                                className="flex items-center justify-center rounded-lg border border-border bg-white p-4"
                                role="img"
                                aria-label={`Kode QR presensi dinamis untuk ${device.name}`}
                                dangerouslySetInnerHTML={{
                                    __html: qrPayload.qr_svg,
                                }}
                            />

                            <div className="mt-5 w-full max-w-xs space-y-2">
                                <div className="flex items-center justify-between text-xs tabular-nums">
                                    <span className="text-muted-foreground">
                                        Rotasi otomatis dalam
                                    </span>
                                    <span className="font-semibold text-foreground">
                                        {remainingSeconds} detik
                                    </span>
                                </div>
                                <div
                                    className="h-2 w-full overflow-hidden rounded-full bg-muted"
                                    role="progressbar"
                                    aria-valuenow={remainingSeconds}
                                    aria-valuemin={0}
                                    aria-valuemax={qrPayload.rotation_seconds}
                                    aria-label="Sisa waktu rotasi QR"
                                >
                                    <div
                                        className="h-full bg-primary transition-[width] duration-500 ease-linear"
                                        style={{
                                            width: `${countdownPercent}%`,
                                        }}
                                    />
                                </div>
                                <p className="text-center text-[11px] text-muted-foreground tabular-nums">
                                    Interval rotasi {qrPayload.rotation_seconds}{' '}
                                    detik · Window #{qrPayload.window}
                                </p>
                            </div>
                        </div>
                    </section>

                    <section className="space-y-4 lg:col-span-6">
                        <div className="rounded-lg border border-border bg-card p-6">
                            <div className="flex items-start gap-2.5">
                                <UserCheck
                                    className="mt-0.5 size-5 shrink-0 text-primary"
                                    aria-hidden="true"
                                />
                                <div>
                                    <h2 className="text-base font-semibold tracking-tight text-foreground">
                                        Mode Pemindaian Bergantian
                                    </h2>
                                    <p className="text-sm text-muted-foreground">
                                        Masukkan atau pindai NIP / email pegawai
                                        secara bergantian pada anjungan ini.
                                    </p>
                                </div>
                            </div>

                            <div
                                className="mt-4 grid grid-cols-3 gap-2"
                                role="radiogroup"
                                aria-label="Mode pencatatan anjungan"
                            >
                                {(
                                    [
                                        { id: 'auto', label: 'Otomatis' },
                                        { id: 'check_in', label: 'Check-In' },
                                        { id: 'check_out', label: 'Check-Out' },
                                    ] as const
                                ).map((option) => (
                                    <button
                                        key={option.id}
                                        type="button"
                                        role="radio"
                                        aria-checked={scanMode === option.id}
                                        onClick={() => setScanMode(option.id)}
                                        className={`min-h-11 rounded-md border px-3 text-xs font-medium transition-colors sm:text-sm ${
                                            scanMode === option.id
                                                ? 'border-primary bg-primary/5 text-foreground'
                                                : 'border-border bg-background text-muted-foreground hover:bg-muted/50 hover:text-foreground'
                                        }`}
                                    >
                                        {option.label}
                                    </button>
                                ))}
                            </div>

                            <form
                                onSubmit={(e) => void handleSharedScanSubmit(e)}
                                className="mt-4 space-y-3"
                            >
                                <div className="space-y-2">
                                    <Label htmlFor="kiosk-scan-identifier">
                                        NIP atau Email Pegawai
                                    </Label>
                                    <Input
                                        ref={scanInputRef}
                                        id="kiosk-scan-identifier"
                                        value={scanIdentifier}
                                        onChange={(e) =>
                                            setScanIdentifier(e.target.value)
                                        }
                                        placeholder="Ketik atau pindai barcode NIP / email"
                                        autoComplete="off"
                                        required
                                        className="min-h-11 text-sm"
                                    />
                                </div>

                                {scanError && (
                                    <Alert variant="destructive">
                                        <AlertCircle
                                            className="size-4"
                                            aria-hidden="true"
                                        />
                                        <AlertDescription>
                                            {scanError}
                                        </AlertDescription>
                                    </Alert>
                                )}

                                <Button
                                    type="submit"
                                    disabled={
                                        scanning || scanIdentifier.trim() === ''
                                    }
                                    className="min-h-12 w-full"
                                >
                                    {scanning && (
                                        <Spinner className="mr-2 size-4" />
                                    )}
                                    Catat Presensi Anjungan
                                </Button>
                            </form>

                            {lastScanResult && (
                                <Alert className="mt-4 border-emerald-200 bg-emerald-50/70 text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-200">
                                    <CheckCircle2
                                        className="size-4"
                                        aria-hidden="true"
                                    />
                                    <AlertTitle>
                                        {lastScanResult.action === 'check_out'
                                            ? 'Check-Out Tercatat'
                                            : 'Check-In Tercatat'}
                                    </AlertTitle>
                                    <AlertDescription className="tabular-nums">
                                        {lastScanResult.message} (
                                        {formatTimeOnly(
                                            lastScanResult.recorded_at,
                                        )}
                                        )
                                    </AlertDescription>
                                </Alert>
                            )}
                        </div>

                        <div className="rounded-lg border border-border bg-card p-5">
                            <div className="flex items-center justify-between gap-2">
                                <h3 className="text-sm font-semibold text-foreground">
                                    Riwayat Sesi Anjungan Ini
                                </h3>
                                <span className="text-xs text-muted-foreground tabular-nums">
                                    {sessionLogs.length} catatan
                                </span>
                            </div>

                            {sessionLogs.length === 0 ? (
                                <p className="mt-3 text-xs text-muted-foreground">
                                    Belum ada presensi yang dicatat pada sesi
                                    anjungan ini.
                                </p>
                            ) : (
                                <ul className="mt-3 divide-y divide-border">
                                    {sessionLogs.map((entry, idx) => (
                                        <li
                                            key={`${entry.member_name}-${entry.recorded_at}-${idx}`}
                                            className="flex items-center justify-between gap-2 py-2.5 text-xs"
                                        >
                                            <div className="min-w-0">
                                                <p className="truncate font-medium text-foreground">
                                                    {entry.member_name}
                                                </p>
                                                {entry.member_nip && (
                                                    <p className="text-muted-foreground tabular-nums">
                                                        {entry.member_nip}
                                                    </p>
                                                )}
                                            </div>
                                            <div className="flex shrink-0 items-center gap-2 tabular-nums">
                                                <Badge variant="outline">
                                                    {entry.action ===
                                                    'check_out'
                                                        ? 'Pulang'
                                                        : 'Masuk'}
                                                </Badge>
                                                <span className="font-medium text-foreground">
                                                    {formatTimeOnly(
                                                        entry.recorded_at,
                                                    )}
                                                </span>
                                            </div>
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                    </section>
                </main>
            </div>
        </>
    );
}
