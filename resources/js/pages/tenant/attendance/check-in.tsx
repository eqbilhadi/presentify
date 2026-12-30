import { Head, Link, router, useForm } from '@inertiajs/react';
import {
    AlertCircle,
    Calendar,
    Camera,
    CheckCircle2,
    Clock,
    Fingerprint,
    Globe,
    MapPin,
    QrCode,
    RefreshCw,
    ShieldCheck,
    Wifi,
    WifiOff,
} from 'lucide-react';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { toast } from 'sonner';
import { CameraCapture } from '@/components/attendance/camera-capture';
import { KioskQrScanner } from '@/components/attendance/kiosk-qr-scanner';
import {
    OfflineSyncBanner,
    OfflineSyncStatusPill,
} from '@/components/attendance/offline-sync-banner';
import InputError from '@/components/input-error';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Separator } from '@/components/ui/separator';
import { Spinner } from '@/components/ui/spinner';
import {
    type OfflineSyncSummary,
    useOfflineSync,
} from '@/hooks/use-offline-sync';
import { usePermission } from '@/hooks/use-permission';
import { useTerminology } from '@/hooks/use-terminology';
import {
    getDeviceFingerprint,
    type DeviceFingerprintInfo,
} from '@/lib/device-fingerprint';
import {
    enqueueOfflineAttendance,
    getCachedSigningToken,
    refreshSigningToken,
} from '@/lib/offline-queue';
import { offlineToken as offlineTokenRoute } from '@/routes/tenant/attendance';
import checkInRoute from '@/routes/tenant/attendance/check-in';
import checkOutRoute from '@/routes/tenant/attendance/check-out';
import { mine as myScheduleRoute } from '@/routes/tenant/schedules';
import type {
    AttendanceActivePolicy,
    AttendanceCheckInMember,
    AttendanceMethod,
    AttendanceRecordItem,
    AttendanceStatus,
    AttendanceWorkPattern,
    LivenessMetaPayload,
    ResolvedDayScheduleItem,
} from '@/types';

type Props = {
    currentMember: AttendanceCheckInMember | null;
    activePolicy: AttendanceActivePolicy | null;
    todaySchedule?: ResolvedDayScheduleItem | null;
    todayAttendance: AttendanceRecordItem | null;
    recentHistory: AttendanceRecordItem[];
    serverTime: string;
};

type GeoLocationState = {
    status: 'idle' | 'loading' | 'ready' | 'error';
    latitude: number | null;
    longitude: number | null;
    accuracyMeters: number | null;
    errorMessage: string | null;
};

const PATTERN_LABELS: Record<AttendanceWorkPattern, string> = {
    fixed: 'Jam Tetap',
    shift: 'Shift Bergilir',
    flexi: 'Flexi-Time',
};

const METHOD_META: Record<
    AttendanceMethod,
    { label: string; shortLabel: string; description: string }
> = {
    gps_selfie: {
        label: 'GPS + Selfie',
        shortLabel: 'GPS + Selfie',
        description:
            'Verifikasi koordinat lokasi dan swafoto langsung melalui kamera.',
    },
    wifi_ip: {
        label: 'WiFi / IP Kantor',
        shortLabel: 'WiFi / IP',
        description:
            'Presensi tanpa kamera dari jaringan atau IP publik kantor yang terdaftar.',
    },
    qr_kiosk: {
        label: 'QR Kiosk',
        shortLabel: 'QR Kiosk',
        description:
            'Presensi melalui anjungan lobi bersama dengan kode QR dinamis.',
    },
    browser_remote: {
        label: 'Browser Remote',
        shortLabel: 'Remote',
        description:
            'Check-in langsung dari browser tanpa kamera untuk dinas luar atau WFA.',
    },
};

const STATUS_META: Record<
    AttendanceStatus,
    { label: string; className: string }
> = {
    present: {
        label: 'Hadir Tepat Waktu',
        className:
            'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300',
    },
    late: {
        label: 'Terlambat',
        className:
            'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300',
    },
    early_leave: {
        label: 'Pulang Cepat',
        className:
            'border-sky-200 bg-sky-50 text-sky-800 dark:border-sky-800 dark:bg-sky-950/60 dark:text-sky-300',
    },
    absent: {
        label: 'Tanpa Keterangan',
        className:
            'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950/60 dark:text-rose-300',
    },
    leave: {
        label: 'Izin / Cuti',
        className:
            'border-violet-200 bg-violet-50 text-violet-800 dark:border-violet-800 dark:bg-violet-950/60 dark:text-violet-300',
    },
    holiday: {
        label: 'Hari Libur',
        className: 'border-border bg-muted text-muted-foreground',
    },
};

function renderMethodIcon(method: AttendanceMethod) {
    switch (method) {
        case 'gps_selfie':
            return <Camera className="size-4 shrink-0" aria-hidden="true" />;
        case 'wifi_ip':
            return <Wifi className="size-4 shrink-0" aria-hidden="true" />;
        case 'qr_kiosk':
            return <QrCode className="size-4 shrink-0" aria-hidden="true" />;
        case 'browser_remote':
            return <Globe className="size-4 shrink-0" aria-hidden="true" />;
    }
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

function formatTimeOnly(iso: string | null, timeZone?: string): string {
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
        ...(timeZone ? { timeZone } : {}),
    }).format(date);
}

function formatDateLabel(dateString: string): string {
    const date = new Date(`${dateString}T00:00:00`);
    if (Number.isNaN(date.getTime())) {
        return dateString;
    }

    return new Intl.DateTimeFormat('id-ID', {
        weekday: 'short',
        day: '2-digit',
        month: 'short',
        year: 'numeric',
    }).format(date);
}

function formatMinutesDuration(minutes: number): string {
    if (minutes <= 0) {
        return '0 menit';
    }

    const hours = Math.floor(minutes / 60);
    const remainder = minutes % 60;

    if (hours === 0) {
        return `${remainder} menit`;
    }

    if (remainder === 0) {
        return `${hours} jam`;
    }

    return `${hours} jam ${remainder} mnt`;
}

function formatClockParts(
    timestampMs: number,
    timeZone?: string,
): {
    time: string;
    date: string;
} {
    const date = new Date(timestampMs);

    return {
        time: new Intl.DateTimeFormat('id-ID', {
            hour: '2-digit',
            minute: '2-digit',
            second: '2-digit',
            hour12: false,
            ...(timeZone ? { timeZone } : {}),
        }).format(date),
        date: new Intl.DateTimeFormat('id-ID', {
            weekday: 'long',
            day: 'numeric',
            month: 'long',
            year: 'numeric',
            ...(timeZone ? { timeZone } : {}),
        }).format(date),
    };
}

function resolveGeolocationError(err: GeolocationPositionError): string {
    switch (err.code) {
        case err.PERMISSION_DENIED:
            return 'Izin lokasi ditolak. Aktifkan akses lokasi pada browser lalu perbarui koordinat.';
        case err.POSITION_UNAVAILABLE:
            return 'Sinyal lokasi GPS tidak tersedia saat ini.';
        case err.TIMEOUT:
            return 'Permintaan lokasi melebihi batas waktu. Coba ambil ulang lokasi.';
        default:
            return 'Koordinat lokasi gagal diperoleh.';
    }
}

function ServerClock({
    serverTime,
    timeZone,
}: {
    serverTime: string;
    timeZone?: string;
}) {
    const [clockMs, setClockMs] = useState<number>(() => {
        const parsed = new Date(serverTime).getTime();
        return Number.isNaN(parsed) ? Date.now() : parsed;
    });

    useEffect(() => {
        const parsed = new Date(serverTime).getTime();
        const baseServerMs = Number.isNaN(parsed) ? Date.now() : parsed;
        const syncClientMs = Date.now();
        setClockMs(baseServerMs);

        const intervalId = window.setInterval(() => {
            setClockMs(baseServerMs + (Date.now() - syncClientMs));
        }, 1000);

        return () => {
            window.clearInterval(intervalId);
        };
    }, [serverTime]);

    const clockDisplay = useMemo(
        () => formatClockParts(clockMs, timeZone),
        [clockMs, timeZone],
    );

    return (
        <div
            className="flex shrink-0 items-center gap-2 rounded-lg border border-border bg-card px-2.5 py-1.5 sm:px-3.5 sm:py-2"
            aria-live="polite"
        >
            <Clock
                className="hidden size-4 shrink-0 text-primary sm:block"
                aria-hidden="true"
            />
            <div className="text-right sm:text-left">
                <p className="text-sm leading-none font-semibold tracking-tight text-foreground tabular-nums sm:text-base">
                    {clockDisplay.time}
                </p>
                <p className="mt-1 hidden text-xs text-muted-foreground sm:block">
                    {clockDisplay.date}
                </p>
            </div>
        </div>
    );
}

export default function AttendanceCheckInPage({
    currentMember,
    activePolicy,
    todaySchedule = null,
    todayAttendance,
    recentHistory,
    serverTime,
}: Props) {
    const { can } = usePermission();
    const canCreate = can('attendances.create');
    const canViewMySchedule = can('my_schedule.view');
    const employeeLabel = useTerminology('employee', 'Pegawai');
    const unitLabel = useTerminology('unit', 'Unit Kerja');

    const policyTimezone = activePolicy?.rules_json.timezone ?? 'Asia/Jakarta';
    const policyTimezoneLabel = formatTimezoneShort(policyTimezone);

    const allowedMethods = useMemo<AttendanceMethod[]>(() => {
        if (!activePolicy || activePolicy.allowed_methods.length === 0) {
            return ['browser_remote'];
        }

        return activePolicy.allowed_methods;
    }, [activePolicy]);

    const isCheckOutMode = Boolean(
        todayAttendance?.check_in_at && !todayAttendance.check_out_at,
    );
    const isDayCompleted = Boolean(
        todayAttendance?.check_in_at && todayAttendance?.check_out_at,
    );

    const form = useForm<{
        method: AttendanceMethod;
        shift_code: string;
        latitude: number | null;
        longitude: number | null;
        accuracy_meters: number | null;
        photo: File | null;
        liveness_meta: LivenessMetaPayload | null;
        kiosk_qr_token: string;
        notes: string;
    }>({
        method: allowedMethods[0],
        shift_code: '',
        latitude: null,
        longitude: null,
        accuracy_meters: null,
        photo: null,
        liveness_meta: null,
        kiosk_qr_token: '',
        notes: '',
    });

    const [geoState, setGeoState] = useState<GeoLocationState>({
        status: 'idle',
        latitude: null,
        longitude: null,
        accuracyMeters: null,
        errorMessage: null,
    });
    const [deviceInfo, setDeviceInfo] = useState<DeviceFingerprintInfo | null>(
        null,
    );
    const [queueingOffline, setQueueingOffline] = useState<boolean>(false);
    const [offlineNotice, setOfflineNotice] = useState<{
        type: 'queued' | 'error';
        title: string;
        description: string;
    } | null>(null);

    const offlineScopeKey = currentMember
        ? `${typeof window !== 'undefined' ? window.location.hostname : 'tenant'}:${currentMember.id}`
        : null;

    const handleSyncedOfflineBatch = useCallback(
        (summary: OfflineSyncSummary) => {
            const totalCleared = summary.synced + summary.duplicate;
            if (totalCleared > 0) {
                toast.success(
                    summary.rejected > 0
                        ? `${totalCleared} presensi offline disinkronkan, ${summary.rejected} ditolak.`
                        : `${totalCleared} presensi offline berhasil disinkronkan.`,
                );
                setOfflineNotice(null);
                router.reload({
                    only: ['todayAttendance', 'recentHistory', 'serverTime'],
                    onError: () => {},
                });
            }
        },
        [],
    );

    const offlineSync = useOfflineSync({
        scopeKey: offlineScopeKey,
        enabled: canCreate && Boolean(currentMember),
        onSynced: handleSyncedOfflineBatch,
    });
    const isOnline = offlineSync.isOnline;
    const { refreshQueue: refreshOfflineQueue, reportConnectionLost } =
        offlineSync;

    useEffect(() => {
        let active = true;

        void getDeviceFingerprint().then((info) => {
            if (active) {
                setDeviceInfo(info);
            }
        });

        return () => {
            active = false;
        };
    }, []);

    useEffect(() => {
        if (!offlineScopeKey || !canCreate || !isOnline) {
            return;
        }

        void refreshSigningToken(
            offlineTokenRoute.url(),
            offlineScopeKey,
        ).catch(() => {
            // Progressive enhancement: ignore IndexedDB unavailability here.
        });
    }, [canCreate, isOnline, offlineScopeKey]);

    const requestLocation = useCallback(() => {
        if (typeof navigator === 'undefined' || !('geolocation' in navigator)) {
            setGeoState({
                status: 'error',
                latitude: null,
                longitude: null,
                accuracyMeters: null,
                errorMessage: 'Browser ini tidak mendukung Geolocation API.',
            });
            return;
        }

        setGeoState((prev) => ({
            ...prev,
            status: 'loading',
            errorMessage: null,
        }));

        navigator.geolocation.getCurrentPosition(
            (position) => {
                const lat = Number(position.coords.latitude.toFixed(6));
                const lng = Number(position.coords.longitude.toFixed(6));
                const accuracy = Math.round(position.coords.accuracy);

                setGeoState({
                    status: 'ready',
                    latitude: lat,
                    longitude: lng,
                    accuracyMeters: accuracy,
                    errorMessage: null,
                });

                form.setData((prev) => ({
                    ...prev,
                    latitude: lat,
                    longitude: lng,
                    accuracy_meters: accuracy,
                }));
            },
            (err) => {
                setGeoState({
                    status: 'error',
                    latitude: null,
                    longitude: null,
                    accuracyMeters: null,
                    errorMessage: resolveGeolocationError(err),
                });
            },
            {
                enableHighAccuracy: true,
                timeout: 12000,
                maximumAge: 15000,
            },
        );
    }, [form]);

    useEffect(() => {
        if (
            form.data.method === 'gps_selfie' &&
            geoState.status === 'idle' &&
            !isDayCompleted
        ) {
            requestLocation();
        }
    }, [form.data.method, geoState.status, isDayCompleted, requestLocation]);

    const { setData: setFormData } = form;

    const handlePhotoCapture = useCallback(
        (file: File | null) => {
            setFormData('photo', file);
        },
        [setFormData],
    );

    const handleLivenessChange = useCallback(
        (meta: LivenessMetaPayload | null) => {
            setFormData('liveness_meta', meta);
        },
        [setFormData],
    );

    const handleSelectMethod = (method: AttendanceMethod) => {
        form.clearErrors();
        form.setData((prev) => ({
            ...prev,
            method,
            photo: method === 'gps_selfie' ? prev.photo : null,
            liveness_meta: method === 'gps_selfie' ? prev.liveness_meta : null,
            kiosk_qr_token: method === 'qr_kiosk' ? prev.kiosk_qr_token : '',
        }));

        if (method === 'gps_selfie' && geoState.status === 'idle') {
            requestLocation();
        }
    };

    const queueOfflineSubmission = useCallback(
        async (params: {
            reason: 'offline' | 'network_error';
            recordedAtIso: string;
            resolvedDevice: DeviceFingerprintInfo;
            shiftCode?: string;
            notes?: string;
        }) => {
            if (!offlineScopeKey || !currentMember) {
                return;
            }

            setQueueingOffline(true);

            try {
                let token = await getCachedSigningToken(offlineScopeKey);
                if (!token && navigator.onLine) {
                    token = await refreshSigningToken(
                        offlineTokenRoute.url(),
                        offlineScopeKey,
                    );
                }

                if (!token) {
                    setOfflineNotice({
                        type: 'error',
                        title: 'Kunci Offline Belum Tersedia',
                        description:
                            'Perangkat belum menyimpan token penandatanganan offline. Hubungkan ke internet sejenak dalam kondisi login agar presensi offline dapat dienkripsi dan diverifikasi.',
                    });
                    return;
                }

                const action = isCheckOutMode ? 'check_out' : 'check_in';
                const queued = await enqueueOfflineAttendance({
                    scope_key: offlineScopeKey,
                    member_id: currentMember.id,
                    token,
                    action,
                    method: form.data.method,
                    shift_code: params.shiftCode,
                    client_recorded_at: params.recordedAtIso,
                    latitude: form.data.latitude,
                    longitude: form.data.longitude,
                    accuracy_meters: form.data.accuracy_meters,
                    device_fingerprint: params.resolvedDevice.fingerprint,
                    device_label: params.resolvedDevice.label,
                    liveness_meta: form.data.liveness_meta,
                    photo_file: form.data.photo,
                    notes: params.notes,
                });

                const updatedQueue = await refreshOfflineQueue();
                if (params.reason === 'network_error') {
                    reportConnectionLost();
                }

                form.setData((prev) => ({
                    ...prev,
                    photo: null,
                    liveness_meta: null,
                    notes: '',
                }));

                const triggerText =
                    params.reason === 'offline'
                        ? 'Perangkat sedang offline.'
                        : 'Koneksi ke server terputus saat mengirim.';

                setOfflineNotice({
                    type: 'queued',
                    title:
                        action === 'check_out'
                            ? 'Check-Out Disimpan ke Antrean Offline Terenkripsi'
                            : 'Check-In Disimpan ke Antrean Offline Terenkripsi',
                    description: `${triggerText} Presensi pukul ${formatTimeOnly(params.recordedAtIso, policyTimezone)} ditandatangani HMAC-SHA256 & dienkripsi AES-GCM di perangkat (ID: ${queued.client_uuid.slice(0, 8)}). Total antrean lokal: ${updatedQueue.length}.`,
                });
            } catch (error) {
                setOfflineNotice({
                    type: 'error',
                    title: 'Gagal Menyimpan Antrean Offline',
                    description:
                        error instanceof Error
                            ? error.message
                            : 'Terjadi kesalahan saat menyimpan presensi ke IndexedDB terenkripsi.',
                });
            } finally {
                setQueueingOffline(false);
            }
        },
        [
            currentMember,
            form,
            isCheckOutMode,
            offlineScopeKey,
            policyTimezone,
            refreshOfflineQueue,
            reportConnectionLost,
        ],
    );

    const handleSubmit = async (event: React.FormEvent) => {
        event.preventDefault();
        setOfflineNotice(null);

        const targetUrl = isCheckOutMode
            ? checkOutRoute.store.url()
            : checkInRoute.store.url();

        const resolvedDevice = deviceInfo ?? (await getDeviceFingerprint());
        const recordedAtIso = new Date().toISOString();
        const shiftCode =
            !isCheckOutMode &&
            activePolicy?.work_pattern === 'shift' &&
            form.data.shift_code !== '' &&
            form.data.shift_code !== '__auto__'
                ? form.data.shift_code
                : undefined;
        const notes =
            form.data.notes.trim() !== '' ? form.data.notes.trim() : undefined;

        if (typeof navigator !== 'undefined' && !navigator.onLine) {
            await queueOfflineSubmission({
                reason: 'offline',
                recordedAtIso,
                resolvedDevice,
                shiftCode,
                notes,
            });
            return;
        }

        form.transform((data) => ({
            method: data.method,
            shift_code:
                !isCheckOutMode &&
                activePolicy?.work_pattern === 'shift' &&
                data.shift_code !== '' &&
                data.shift_code !== '__auto__'
                    ? data.shift_code
                    : undefined,
            latitude: data.latitude,
            longitude: data.longitude,
            accuracy_meters: data.accuracy_meters,
            device_fingerprint: resolvedDevice.fingerprint,
            device_label: resolvedDevice.label,
            photo: data.photo,
            liveness_meta: data.liveness_meta
                ? JSON.stringify(data.liveness_meta)
                : undefined,
            kiosk_qr_token:
                data.method === 'qr_kiosk' && data.kiosk_qr_token.trim() !== ''
                    ? data.kiosk_qr_token.trim()
                    : undefined,
            client_recorded_at: recordedAtIso,
            notes,
        }));

        form.post(targetUrl, {
            preserveScroll: true,
            onSuccess: () => {
                form.setData((prev) => ({
                    ...prev,
                    photo: null,
                    liveness_meta: null,
                    kiosk_qr_token: '',
                    notes: '',
                }));
            },
            onNetworkError: () => {
                void queueOfflineSubmission({
                    reason: 'network_error',
                    recordedAtIso,
                    resolvedDevice,
                    shiftCode,
                    notes,
                });
                return false;
            },
        });
    };

    const formErrors = form.errors as Record<string, string | undefined>;
    const topLevelError =
        formErrors.device_fingerprint ??
        formErrors.check_in ??
        formErrors.check_out ??
        formErrors.policy ??
        formErrors.member;

    const requiresSelfie = form.data.method === 'gps_selfie';
    const isQrKiosk = form.data.method === 'qr_kiosk';
    const hasKioskQrToken = form.data.kiosk_qr_token.trim() !== '';
    const livenessPassed = Boolean(form.data.liveness_meta?.passed);
    const geofenceRule = activePolicy?.rules_json.geofence;
    const isGeofenceRequired = requiresSelfie && Boolean(geofenceRule?.enabled);
    const isSubmitDisabled =
        !canCreate ||
        !currentMember ||
        !activePolicy ||
        form.processing ||
        queueingOffline ||
        (requiresSelfie && (!form.data.photo || !livenessPassed)) ||
        (isQrKiosk && !hasKioskQrToken);

    const todayStatusBadge = todayAttendance
        ? STATUS_META[todayAttendance.status]
        : null;

    const todayEval = todayAttendance?.integrity_flags?.evaluation;

    const submitReadinessHint = useMemo(() => {
        if (!canCreate || !currentMember || !activePolicy) {
            return null;
        }

        if (requiresSelfie && !livenessPassed) {
            return 'Selesaikan verifikasi liveness wajah pada kamera terlebih dahulu.';
        }

        if (requiresSelfie && !form.data.photo) {
            return isCheckOutMode
                ? 'Ambil swafoto untuk mengaktifkan check-out.'
                : 'Ambil swafoto untuk mengaktifkan check-in.';
        }

        if (isGeofenceRequired && geoState.status !== 'ready') {
            return 'Menunggu koordinat GPS untuk verifikasi radius geofence kantor.';
        }

        if (isQrKiosk && !hasKioskQrToken) {
            return 'Pindai atau tempel token QR Kiosk dari layar anjungan terlebih dahulu.';
        }

        return null;
    }, [
        activePolicy,
        canCreate,
        currentMember,
        form.data.photo,
        geoState.status,
        hasKioskQrToken,
        isCheckOutMode,
        isGeofenceRequired,
        isQrKiosk,
        livenessPassed,
        requiresSelfie,
    ]);

    const methodGridClass =
        allowedMethods.length === 3
            ? 'grid-cols-3'
            : allowedMethods.length === 1
              ? 'grid-cols-1'
              : 'grid-cols-2';

    return (
        <>
            <Head title="Catat Kehadiran" />

            <div className="space-y-4 p-3.5 md:space-y-5 md:p-6">
                <header className="flex items-center justify-between gap-3 border-b border-border pb-3 md:pb-4">
                    <div className="min-w-0 space-y-0.5">
                        <div className="flex items-center gap-2">
                            <Fingerprint
                                className="size-5 shrink-0 text-primary"
                                aria-hidden="true"
                            />
                            <h1 className="truncate text-lg font-semibold tracking-tight text-foreground md:text-xl">
                                Catat Kehadiran
                            </h1>
                        </div>
                        <p className="truncate text-xs text-muted-foreground sm:text-sm">
                            {currentMember ? (
                                <>
                                    {currentMember.name}
                                    {currentMember.nip
                                        ? ` (${currentMember.nip})`
                                        : ''}
                                    {currentMember.unit
                                        ? ` · ${unitLabel}: ${currentMember.unit.name}`
                                        : ''}
                                </>
                            ) : (
                                `Rekam presensi ${employeeLabel.toLowerCase()} sesuai kebijakan.`
                            )}
                        </p>
                    </div>

                    <div className="flex shrink-0 items-center gap-2">
                        <OfflineSyncStatusPill
                            isOnline={offlineSync.isOnline}
                            pendingCount={offlineSync.pendingCount}
                            failedCount={offlineSync.failedCount}
                            isSyncing={offlineSync.isSyncing}
                        />
                        <ServerClock
                            serverTime={serverTime}
                            timeZone={policyTimezone}
                        />
                    </div>
                </header>

                <OfflineSyncBanner
                    isOnline={offlineSync.isOnline}
                    pendingItems={offlineSync.pendingItems}
                    failedItems={offlineSync.failedItems}
                    isSyncing={offlineSync.isSyncing}
                    retryAttempt={offlineSync.retryAttempt}
                    maxAutoRetryAttempts={offlineSync.maxAutoRetryAttempts}
                    nextRetryInSeconds={offlineSync.nextRetryInSeconds}
                    batchError={offlineSync.batchError}
                    lastSyncSummary={offlineSync.lastSyncSummary}
                    timeZone={policyTimezone}
                    onSyncNow={offlineSync.syncNow}
                    onRetryItem={offlineSync.retryItem}
                    onRemoveItem={offlineSync.removeItem}
                    onDismissSummary={offlineSync.clearLastSyncSummary}
                />

                {todaySchedule ? (
                    <section
                        aria-label="Jadwal Hari Ini"
                        className={`flex flex-col gap-2 rounded-lg border px-3.5 py-2.5 text-xs sm:flex-row sm:items-center sm:justify-between ${
                            todaySchedule.is_holiday
                                ? 'border-rose-200 bg-rose-50/70 dark:border-rose-800/80 dark:bg-rose-950/35'
                                : !todaySchedule.is_working_day ||
                                    todaySchedule.work_pattern === 'off'
                                  ? 'border-border bg-muted/35'
                                  : 'border-border bg-card'
                        }`}
                    >
                        <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                            <span className="inline-flex items-center gap-1.5 font-medium text-foreground">
                                <Calendar
                                    className="size-3.5 text-muted-foreground"
                                    aria-hidden="true"
                                />
                                Jadwal Hari Ini:
                            </span>
                            <span className="font-semibold text-foreground tabular-nums">
                                {todaySchedule.is_holiday
                                    ? `Hari Libur (${todaySchedule.holiday_name ?? 'Libur'})`
                                    : !todaySchedule.is_working_day ||
                                        todaySchedule.work_pattern === 'off'
                                      ? 'Hari Libur Jadwal (Off)'
                                      : todaySchedule.work_pattern === 'flexi'
                                        ? `Flexi ${todaySchedule.earliest_check_in ?? '07:00'}-${todaySchedule.latest_check_in ?? '10:00'} (${todaySchedule.required_daily_minutes ?? 480} mnt)`
                                        : todaySchedule.work_pattern ===
                                                'shift' &&
                                            todaySchedule.shift_code
                                          ? `Shift ${todaySchedule.shift_code} (${todaySchedule.start_time ?? '-'}-${todaySchedule.end_time ?? '-'}${todaySchedule.crosses_midnight ? ' +1' : ''})`
                                          : `${todaySchedule.start_time ?? '08:00'} - ${todaySchedule.end_time ?? '16:30'}${todaySchedule.crosses_midnight ? ' +1' : ''}`}
                            </span>
                            {todaySchedule.is_working_day &&
                            !todaySchedule.is_holiday &&
                            todaySchedule.break_minutes > 0 ? (
                                <span className="text-muted-foreground tabular-nums">
                                    Istirahat {todaySchedule.break_minutes} mnt
                                </span>
                            ) : null}
                            {todaySchedule.source === 'override' ? (
                                <Badge variant="outline">Roster Khusus</Badge>
                            ) : null}
                        </div>

                        {canViewMySchedule ? (
                            <Link
                                href={myScheduleRoute.url()}
                                className="inline-flex shrink-0 items-center text-xs font-medium text-primary underline-offset-4 hover:underline"
                            >
                                Lihat Jadwal Mingguan
                            </Link>
                        ) : null}
                    </section>
                ) : null}

                {/* Mobile above-the-fold status and geofence summary strip */}
                <div className="rounded-lg border border-border bg-card p-3 lg:hidden">
                    <div className="flex items-center justify-between gap-2">
                        <div className="flex items-center gap-2 text-xs">
                            <span className="text-muted-foreground">
                                Status:
                            </span>
                            {todayStatusBadge ? (
                                <Badge
                                    variant="outline"
                                    className={todayStatusBadge.className}
                                >
                                    {todayStatusBadge.label}
                                </Badge>
                            ) : (
                                <Badge variant="outline">Belum Tercatat</Badge>
                            )}
                        </div>
                        <div className="flex items-center gap-3 text-xs tabular-nums">
                            <span>
                                <span className="text-muted-foreground">
                                    Masuk:{' '}
                                </span>
                                <span className="font-medium text-foreground">
                                    {formatTimeOnly(
                                        todayAttendance?.check_in_at ?? null,
                                    )}
                                </span>
                            </span>
                            <span>
                                <span className="text-muted-foreground">
                                    Pulang:{' '}
                                </span>
                                <span className="font-medium text-foreground">
                                    {formatTimeOnly(
                                        todayAttendance?.check_out_at ?? null,
                                    )}
                                </span>
                            </span>
                        </div>
                    </div>

                    {activePolicy && (
                        <div className="mt-2 flex flex-wrap items-center justify-between gap-2 border-t border-border pt-2 text-[11px] text-muted-foreground tabular-nums">
                            <span className="flex items-center gap-1">
                                <MapPin
                                    className="size-3.5 shrink-0 text-primary"
                                    aria-hidden="true"
                                />
                                {geofenceRule?.enabled
                                    ? `Geofence ${geofenceRule.radius_meters} m`
                                    : 'Tanpa batas geofence'}
                            </span>
                            <span>
                                {geoState.status === 'ready' &&
                                geoState.accuracyMeters !== null
                                    ? `GPS siap (±${geoState.accuracyMeters} m)`
                                    : geoState.status === 'loading'
                                      ? 'Mendeteksi GPS...'
                                      : geoState.status === 'error'
                                        ? 'GPS tidak tersedia'
                                        : activePolicy.name}
                            </span>
                        </div>
                    )}
                </div>

                {!currentMember && (
                    <Alert variant="destructive">
                        <AlertCircle className="size-4" aria-hidden="true" />
                        <AlertTitle>
                            Profil {employeeLabel} Belum Terhubung
                        </AlertTitle>
                        <AlertDescription>
                            Akun Anda belum memiliki profil{' '}
                            {employeeLabel.toLowerCase()} aktif pada instansi
                            ini. Hubungi admin instansi untuk menautkan
                            keanggotaan Anda.
                        </AlertDescription>
                    </Alert>
                )}

                {currentMember && !activePolicy && (
                    <Alert variant="destructive">
                        <AlertCircle className="size-4" aria-hidden="true" />
                        <AlertTitle>
                            Kebijakan Presensi Tidak Tersedia
                        </AlertTitle>
                        <AlertDescription>
                            Belum ada kebijakan presensi aktif yang berlaku
                            untuk unit kerja atau jabatan Anda. Hubungi admin
                            instansi.
                        </AlertDescription>
                    </Alert>
                )}

                <div className="grid grid-cols-1 gap-6 lg:grid-cols-12">
                    <section className="lg:col-span-7">
                        <div className="rounded-lg border border-border bg-card p-3.5 sm:p-5">
                            {isDayCompleted && todayAttendance ? (
                                <div className="space-y-4 py-4">
                                    <div className="flex items-start gap-3">
                                        <div className="flex size-10 shrink-0 items-center justify-center rounded-full border border-emerald-200 bg-emerald-50 text-emerald-700 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300">
                                            <CheckCircle2
                                                className="size-5"
                                                aria-hidden="true"
                                            />
                                        </div>
                                        <div className="space-y-1">
                                            <h2 className="text-base font-semibold text-foreground">
                                                Presensi Hari Ini Lengkap
                                            </h2>
                                            <p className="text-sm text-muted-foreground">
                                                Anda telah mencatat kehadiran
                                                masuk dan kepulangan untuk
                                                tanggal{' '}
                                                {formatDateLabel(
                                                    todayAttendance.attendance_date,
                                                )}
                                                .
                                            </p>
                                        </div>
                                    </div>

                                    <div className="grid grid-cols-2 gap-3 rounded-md border border-border bg-muted/30 p-4 sm:grid-cols-3">
                                        <div>
                                            <p className="text-xs text-muted-foreground">
                                                Jam Masuk
                                            </p>
                                            <p className="mt-0.5 text-sm font-semibold text-foreground tabular-nums">
                                                {formatTimeOnly(
                                                    todayAttendance.check_in_at,
                                                )}
                                            </p>
                                        </div>
                                        <div>
                                            <p className="text-xs text-muted-foreground">
                                                Jam Pulang
                                            </p>
                                            <p className="mt-0.5 text-sm font-semibold text-foreground tabular-nums">
                                                {formatTimeOnly(
                                                    todayAttendance.check_out_at,
                                                )}
                                            </p>
                                        </div>
                                        <div>
                                            <p className="text-xs text-muted-foreground">
                                                Durasi Kerja
                                            </p>
                                            <p className="mt-0.5 text-sm font-semibold text-foreground tabular-nums">
                                                {formatMinutesDuration(
                                                    todayAttendance.worked_minutes,
                                                )}
                                            </p>
                                        </div>
                                    </div>
                                </div>
                            ) : (
                                <form
                                    onSubmit={handleSubmit}
                                    className="space-y-3.5"
                                >
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <div>
                                            <h2 className="text-base font-semibold text-foreground">
                                                {isCheckOutMode
                                                    ? 'Formulir Check-Out'
                                                    : 'Formulir Check-In'}
                                            </h2>
                                            <p className="hidden text-xs text-muted-foreground sm:block">
                                                {isCheckOutMode
                                                    ? 'Selesaikan sesi kehadiran hari ini dengan metode yang diizinkan kebijakan.'
                                                    : 'Pilih metode verifikasi yang tersedia untuk mencatat jam masuk Anda.'}
                                            </p>
                                        </div>
                                        <Badge variant="outline">
                                            {isCheckOutMode
                                                ? 'Sesi Masuk Aktif'
                                                : 'Belum Check-In'}
                                        </Badge>
                                    </div>

                                    {offlineNotice && (
                                        <Alert
                                            variant={
                                                offlineNotice.type === 'error'
                                                    ? 'destructive'
                                                    : 'default'
                                            }
                                            className={
                                                offlineNotice.type === 'queued'
                                                    ? 'border-emerald-200 bg-emerald-50/70 text-emerald-900 dark:border-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-200'
                                                    : undefined
                                            }
                                        >
                                            {offlineNotice.type === 'queued' ? (
                                                <CheckCircle2
                                                    className="size-4"
                                                    aria-hidden="true"
                                                />
                                            ) : (
                                                <WifiOff
                                                    className="size-4"
                                                    aria-hidden="true"
                                                />
                                            )}
                                            <AlertTitle>
                                                {offlineNotice.title}
                                            </AlertTitle>
                                            <AlertDescription className="tabular-nums">
                                                {offlineNotice.description}
                                            </AlertDescription>
                                        </Alert>
                                    )}

                                    {topLevelError && (
                                        <Alert variant="destructive">
                                            <AlertCircle
                                                className="size-4"
                                                aria-hidden="true"
                                            />
                                            <AlertDescription>
                                                {topLevelError}
                                            </AlertDescription>
                                        </Alert>
                                    )}

                                    <div className="space-y-2">
                                        <span
                                            id="attendance-method-label"
                                            className="block text-sm leading-none font-medium text-foreground"
                                        >
                                            Metode Presensi
                                        </span>
                                        <div
                                            className={`grid gap-2 ${methodGridClass}`}
                                            role="radiogroup"
                                            aria-labelledby="attendance-method-label"
                                        >
                                            {allowedMethods.map((method) => {
                                                const active =
                                                    form.data.method === method;
                                                const meta =
                                                    METHOD_META[method];

                                                return (
                                                    <button
                                                        key={method}
                                                        type="button"
                                                        role="radio"
                                                        aria-checked={active}
                                                        onClick={() =>
                                                            handleSelectMethod(
                                                                method,
                                                            )
                                                        }
                                                        disabled={
                                                            !canCreate ||
                                                            !currentMember ||
                                                            !activePolicy ||
                                                            form.processing
                                                        }
                                                        className={`flex min-h-11 flex-col items-center justify-center gap-1 rounded-lg border px-2 py-2 text-center transition-colors sm:flex-row sm:justify-start sm:gap-2 sm:px-3 sm:text-left ${
                                                            active
                                                                ? 'border-primary bg-primary/5 text-foreground'
                                                                : 'border-border bg-background text-muted-foreground hover:bg-muted/50 hover:text-foreground'
                                                        }`}
                                                    >
                                                        <span
                                                            className={
                                                                active
                                                                    ? 'text-primary'
                                                                    : 'text-muted-foreground'
                                                            }
                                                        >
                                                            {renderMethodIcon(
                                                                method,
                                                            )}
                                                        </span>
                                                        <span className="text-[11px] leading-tight font-medium text-foreground sm:text-sm">
                                                            {meta.shortLabel}
                                                        </span>
                                                    </button>
                                                );
                                            })}
                                        </div>
                                        <p className="text-xs text-muted-foreground">
                                            {
                                                METHOD_META[form.data.method]
                                                    .description
                                            }
                                        </p>
                                        <InputError
                                            message={formErrors.method}
                                        />
                                    </div>

                                    {!isCheckOutMode &&
                                        activePolicy?.work_pattern ===
                                            'shift' &&
                                        activePolicy.rules_json.shifts &&
                                        activePolicy.rules_json.shifts.length >
                                            0 && (
                                            <div className="space-y-2">
                                                <Label htmlFor="shift_code">
                                                    Jadwal Shift
                                                </Label>
                                                <Select
                                                    value={
                                                        form.data.shift_code ||
                                                        '__auto__'
                                                    }
                                                    onValueChange={(value) =>
                                                        form.setData(
                                                            'shift_code',
                                                            value === '__auto__'
                                                                ? ''
                                                                : value,
                                                        )
                                                    }
                                                    disabled={form.processing}
                                                >
                                                    <SelectTrigger
                                                        id="shift_code"
                                                        className="min-h-11"
                                                    >
                                                        <SelectValue placeholder="Pilih shift" />
                                                    </SelectTrigger>
                                                    <SelectContent>
                                                        <SelectItem value="__auto__">
                                                            Otomatis (sesuai jam
                                                            terdekat)
                                                        </SelectItem>
                                                        {activePolicy.rules_json.shifts.map(
                                                            (shift) => (
                                                                <SelectItem
                                                                    key={
                                                                        shift.code
                                                                    }
                                                                    value={
                                                                        shift.code
                                                                    }
                                                                >
                                                                    {shift.name}{' '}
                                                                    (
                                                                    {
                                                                        shift.start_time
                                                                    }{' '}
                                                                    -{' '}
                                                                    {
                                                                        shift.end_time
                                                                    }
                                                                    )
                                                                </SelectItem>
                                                            ),
                                                        )}
                                                    </SelectContent>
                                                </Select>
                                                <InputError
                                                    message={
                                                        formErrors.shift_code
                                                    }
                                                />
                                            </div>
                                        )}

                                    <div className="min-h-[305px] sm:min-h-[365px]">
                                        {requiresSelfie ? (
                                            <div className="space-y-3">
                                                <div className="rounded-lg border border-border bg-muted/30 p-2.5 sm:p-3">
                                                    <div className="flex items-center justify-between gap-2">
                                                        <div className="min-w-0">
                                                            <div className="flex items-center gap-1.5">
                                                                <MapPin
                                                                    className="size-4 shrink-0 text-primary"
                                                                    aria-hidden="true"
                                                                />
                                                                <span className="text-sm font-medium text-foreground">
                                                                    Koordinat
                                                                    GPS
                                                                    {isGeofenceRequired && (
                                                                        <span className="ml-1 text-destructive">
                                                                            *
                                                                        </span>
                                                                    )}
                                                                </span>
                                                            </div>
                                                            <div
                                                                className="mt-1 truncate text-xs text-muted-foreground"
                                                                aria-live="polite"
                                                            >
                                                                {geoState.status ===
                                                                    'loading' && (
                                                                    <span>
                                                                        Mendeteksi
                                                                        koordinat...
                                                                    </span>
                                                                )}
                                                                {geoState.status ===
                                                                    'ready' &&
                                                                    geoState.latitude !==
                                                                        null &&
                                                                    geoState.longitude !==
                                                                        null && (
                                                                        <span className="font-medium text-foreground tabular-nums">
                                                                            {
                                                                                geoState.latitude
                                                                            }
                                                                            ,{' '}
                                                                            {
                                                                                geoState.longitude
                                                                            }
                                                                            {geoState.accuracyMeters !==
                                                                            null
                                                                                ? ` (±${geoState.accuracyMeters} m)`
                                                                                : ''}
                                                                        </span>
                                                                    )}
                                                                {geoState.status ===
                                                                    'error' && (
                                                                    <span className="text-destructive">
                                                                        {
                                                                            geoState.errorMessage
                                                                        }
                                                                    </span>
                                                                )}
                                                                {geoState.status ===
                                                                    'idle' && (
                                                                    <span>
                                                                        Koordinat
                                                                        belum
                                                                        diambil.
                                                                    </span>
                                                                )}
                                                            </div>
                                                        </div>

                                                        <Button
                                                            type="button"
                                                            variant="outline"
                                                            onClick={
                                                                requestLocation
                                                            }
                                                            disabled={
                                                                geoState.status ===
                                                                    'loading' ||
                                                                form.processing
                                                            }
                                                            className="min-h-11 shrink-0 px-3 text-xs sm:text-sm"
                                                        >
                                                            {geoState.status ===
                                                            'loading' ? (
                                                                <Spinner className="mr-1.5 size-3.5" />
                                                            ) : (
                                                                <RefreshCw
                                                                    className="mr-1.5 size-3.5"
                                                                    aria-hidden="true"
                                                                />
                                                            )}
                                                            Perbarui Lokasi
                                                        </Button>
                                                    </div>

                                                    {isGeofenceRequired &&
                                                        geofenceRule && (
                                                            <p className="mt-1 hidden text-xs text-muted-foreground tabular-nums lg:block">
                                                                Geofence aktif:
                                                                radius maksimal{' '}
                                                                {
                                                                    geofenceRule.radius_meters
                                                                }{' '}
                                                                m dari titik
                                                                instansi.
                                                            </p>
                                                        )}
                                                </div>

                                                <CameraCapture
                                                    required
                                                    livenessRequired
                                                    capturedFile={
                                                        form.data.photo
                                                    }
                                                    onCapture={
                                                        handlePhotoCapture
                                                    }
                                                    livenessMeta={
                                                        form.data.liveness_meta
                                                    }
                                                    onLivenessChange={
                                                        handleLivenessChange
                                                    }
                                                    disabled={
                                                        !canCreate ||
                                                        !currentMember ||
                                                        !activePolicy ||
                                                        form.processing
                                                    }
                                                    error={formErrors.photo}
                                                    livenessError={
                                                        formErrors.liveness_meta
                                                    }
                                                    helperText="Kompresi otomatis WebP/JPEG sebelum dikirim."
                                                />
                                            </div>
                                        ) : isQrKiosk ? (
                                            <KioskQrScanner
                                                value={form.data.kiosk_qr_token}
                                                onChange={(token) =>
                                                    setFormData(
                                                        'kiosk_qr_token',
                                                        token,
                                                    )
                                                }
                                                disabled={
                                                    !canCreate ||
                                                    !currentMember ||
                                                    !activePolicy ||
                                                    form.processing
                                                }
                                                error={
                                                    formErrors.kiosk_qr_token
                                                }
                                            />
                                        ) : (
                                            <div className="flex min-h-[305px] items-center rounded-lg border border-border bg-muted/30 p-5 sm:min-h-[365px]">
                                                <div className="flex items-start gap-3">
                                                    <ShieldCheck
                                                        className="mt-0.5 size-5 shrink-0 text-primary"
                                                        aria-hidden="true"
                                                    />
                                                    <div className="space-y-1.5 text-sm">
                                                        <p className="font-medium text-foreground">
                                                            Mode{' '}
                                                            {
                                                                METHOD_META[
                                                                    form.data
                                                                        .method
                                                                ].label
                                                            }{' '}
                                                            Tanpa Kamera
                                                        </p>
                                                        <p className="text-xs leading-relaxed text-muted-foreground">
                                                            {form.data
                                                                .method ===
                                                            'wifi_ip'
                                                                ? 'Server akan memverifikasi alamat IP perangkat terhadap daftar jaringan kantor pada kebijakan aktif.'
                                                                : form.data
                                                                        .method ===
                                                                    'qr_kiosk'
                                                                  ? 'Mode anjungan QR Kiosk aktif. Pastikan Anda berada di depan perangkat lobi instansi.'
                                                                  : 'Presensi dicatat langsung dari browser tanpa mewajibkan swafoto kamera.'}
                                                        </p>
                                                    </div>
                                                </div>
                                            </div>
                                        )}
                                    </div>

                                    <div className="space-y-2">
                                        <Label htmlFor="attendance-notes">
                                            Catatan (Opsional)
                                        </Label>
                                        <Input
                                            id="attendance-notes"
                                            value={form.data.notes}
                                            onChange={(e) =>
                                                form.setData(
                                                    'notes',
                                                    e.target.value,
                                                )
                                            }
                                            placeholder="Contoh: tugas lapangan atau catatan singkat kehadiran"
                                            maxLength={500}
                                            disabled={form.processing}
                                            className="min-h-11"
                                        />
                                        <InputError
                                            message={formErrors.notes}
                                        />
                                    </div>

                                    {!canCreate && (
                                        <Alert>
                                            <AlertCircle
                                                className="size-4"
                                                aria-hidden="true"
                                            />
                                            <AlertDescription>
                                                Peran Anda hanya memiliki izin
                                                melihat halaman ini
                                                (`attendances.view`) dan tidak
                                                dapat mengirimkan presensi.
                                            </AlertDescription>
                                        </Alert>
                                    )}

                                    <div className="sticky bottom-0 z-20 -mx-3.5 border-t border-border bg-background px-3.5 py-2.5 md:static md:mx-0 md:border-0 md:bg-transparent md:p-0">
                                        {submitReadinessHint && (
                                            <p className="mb-1.5 text-xs text-muted-foreground">
                                                {submitReadinessHint}
                                            </p>
                                        )}
                                        <Button
                                            type="submit"
                                            disabled={isSubmitDisabled}
                                            className="min-h-12 w-full sm:min-h-11 md:w-auto"
                                        >
                                            {(form.processing ||
                                                queueingOffline) && (
                                                <Spinner className="mr-2 size-4" />
                                            )}
                                            {!isOnline
                                                ? 'Simpan ke Antrean Offline'
                                                : isCheckOutMode
                                                  ? 'Catat Kepulangan'
                                                  : 'Catat Kehadiran Masuk'}
                                        </Button>
                                    </div>
                                </form>
                            )}
                        </div>
                    </section>

                    <aside className="space-y-6 lg:col-span-5">
                        <div className="rounded-lg border border-border bg-card p-5">
                            <div className="flex items-center justify-between gap-2">
                                <h2 className="text-base font-semibold text-foreground">
                                    Ringkasan Hari Ini
                                </h2>
                                {todayStatusBadge ? (
                                    <Badge
                                        variant="outline"
                                        className={todayStatusBadge.className}
                                    >
                                        {todayStatusBadge.label}
                                    </Badge>
                                ) : (
                                    <Badge variant="outline">
                                        Belum Tercatat
                                    </Badge>
                                )}
                            </div>

                            <div className="mt-4 grid grid-cols-2 gap-3">
                                <div className="rounded-md border border-border bg-background p-3">
                                    <p className="text-xs text-muted-foreground">
                                        Jam Masuk
                                    </p>
                                    <p className="mt-1 text-base font-semibold text-foreground tabular-nums">
                                        {formatTimeOnly(
                                            todayAttendance?.check_in_at ??
                                                null,
                                            policyTimezone,
                                        )}
                                    </p>
                                    {todayAttendance?.check_in_method && (
                                        <p className="mt-0.5 text-xs text-muted-foreground">
                                            {
                                                METHOD_META[
                                                    todayAttendance
                                                        .check_in_method
                                                ].shortLabel
                                            }
                                        </p>
                                    )}
                                </div>

                                <div className="rounded-md border border-border bg-background p-3">
                                    <p className="text-xs text-muted-foreground">
                                        Jam Pulang
                                    </p>
                                    <p className="mt-1 text-base font-semibold text-foreground tabular-nums">
                                        {formatTimeOnly(
                                            todayAttendance?.check_out_at ??
                                                null,
                                            policyTimezone,
                                        )}
                                    </p>
                                    {todayAttendance?.check_out_method && (
                                        <p className="mt-0.5 text-xs text-muted-foreground">
                                            {
                                                METHOD_META[
                                                    todayAttendance
                                                        .check_out_method
                                                ].shortLabel
                                            }
                                        </p>
                                    )}
                                </div>
                            </div>

                            {todayAttendance && (
                                <dl className="mt-4 space-y-2 border-t border-border pt-3 text-xs">
                                    <div className="flex items-center justify-between gap-2">
                                        <dt className="text-muted-foreground">
                                            Keterlambatan
                                        </dt>
                                        <dd className="font-medium text-foreground tabular-nums">
                                            {todayAttendance.late_minutes} menit
                                        </dd>
                                    </div>
                                    <div className="flex items-center justify-between gap-2">
                                        <dt className="text-muted-foreground">
                                            Durasi Kerja
                                        </dt>
                                        <dd className="font-medium text-foreground tabular-nums">
                                            {formatMinutesDuration(
                                                todayAttendance.worked_minutes,
                                            )}
                                        </dd>
                                    </div>
                                    {todayEval && (
                                        <div className="flex items-center justify-between gap-2">
                                            <dt className="text-muted-foreground">
                                                Sisa Toleransi Bulan Ini
                                            </dt>
                                            <dd className="font-medium text-foreground tabular-nums">
                                                {
                                                    todayEval.remaining_monthly_tolerance_minutes
                                                }{' '}
                                                menit
                                            </dd>
                                        </div>
                                    )}
                                </dl>
                            )}
                        </div>

                        {activePolicy && (
                            <div className="rounded-lg border border-border bg-card p-5">
                                <div className="flex items-start justify-between gap-2">
                                    <div>
                                        <h2 className="text-base font-semibold text-foreground">
                                            Kebijakan Berlaku
                                        </h2>
                                        <p className="mt-0.5 text-xs text-muted-foreground">
                                            {activePolicy.name}
                                            {activePolicy.code
                                                ? ` (${activePolicy.code})`
                                                : ''}
                                        </p>
                                    </div>
                                    <Badge variant="secondary">
                                        {
                                            PATTERN_LABELS[
                                                activePolicy.work_pattern
                                            ]
                                        }
                                    </Badge>
                                </div>

                                <Separator className="my-3.5" />

                                <dl className="space-y-2.5 text-xs">
                                    {activePolicy.work_pattern === 'fixed' &&
                                        activePolicy.rules_json.fixed && (
                                            <div className="flex items-center justify-between gap-2">
                                                <dt className="text-muted-foreground">
                                                    Jam Kerja
                                                </dt>
                                                <dd className="font-medium text-foreground tabular-nums">
                                                    {
                                                        activePolicy.rules_json
                                                            .fixed.start_time
                                                    }{' '}
                                                    -{' '}
                                                    {
                                                        activePolicy.rules_json
                                                            .fixed.end_time
                                                    }{' '}
                                                    ({policyTimezoneLabel})
                                                </dd>
                                            </div>
                                        )}

                                    {activePolicy.work_pattern === 'flexi' &&
                                        activePolicy.rules_json.flexi && (
                                            <>
                                                <div className="flex items-center justify-between gap-2">
                                                    <dt className="text-muted-foreground">
                                                        Rentang Masuk
                                                    </dt>
                                                    <dd className="font-medium text-foreground tabular-nums">
                                                        {
                                                            activePolicy
                                                                .rules_json
                                                                .flexi
                                                                .earliest_check_in
                                                        }{' '}
                                                        -{' '}
                                                        {
                                                            activePolicy
                                                                .rules_json
                                                                .flexi
                                                                .latest_check_in
                                                        }
                                                    </dd>
                                                </div>
                                                <div className="flex items-center justify-between gap-2">
                                                    <dt className="text-muted-foreground">
                                                        Target Harian
                                                    </dt>
                                                    <dd className="font-medium text-foreground tabular-nums">
                                                        {formatMinutesDuration(
                                                            activePolicy
                                                                .rules_json
                                                                .flexi
                                                                .required_daily_minutes,
                                                        )}
                                                    </dd>
                                                </div>
                                            </>
                                        )}

                                    {activePolicy.work_pattern === 'shift' &&
                                        activePolicy.rules_json.shifts && (
                                            <div className="space-y-1.5">
                                                <dt className="text-muted-foreground">
                                                    Daftar Shift
                                                </dt>
                                                <dd className="flex flex-wrap gap-1.5">
                                                    {activePolicy.rules_json.shifts.map(
                                                        (shift) => (
                                                            <span
                                                                key={shift.code}
                                                                className="rounded border border-border bg-muted/40 px-2 py-0.5 text-foreground tabular-nums"
                                                            >
                                                                {shift.code}:{' '}
                                                                {
                                                                    shift.start_time
                                                                }
                                                                -
                                                                {shift.end_time}
                                                            </span>
                                                        ),
                                                    )}
                                                </dd>
                                            </div>
                                        )}

                                    <div className="flex items-center justify-between gap-2">
                                        <dt className="text-muted-foreground">
                                            Zona Waktu
                                        </dt>
                                        <dd className="font-medium text-foreground">
                                            {policyTimezoneLabel} (
                                            {policyTimezone})
                                        </dd>
                                    </div>

                                    <div className="flex items-center justify-between gap-2">
                                        <dt className="text-muted-foreground">
                                            Toleransi Harian / Bulanan
                                        </dt>
                                        <dd className="font-medium text-foreground tabular-nums">
                                            {
                                                activePolicy.rules_json
                                                    .late_tolerance_minutes
                                            }{' '}
                                            mnt /{' '}
                                            {
                                                activePolicy.rules_json
                                                    .monthly_late_tolerance_minutes
                                            }{' '}
                                            mnt
                                        </dd>
                                    </div>

                                    <div className="space-y-1.5 pt-1">
                                        <dt className="text-muted-foreground">
                                            Metode Diizinkan
                                        </dt>
                                        <dd className="flex flex-wrap gap-1.5">
                                            {allowedMethods.map((method) => (
                                                <Badge
                                                    key={method}
                                                    variant="outline"
                                                    className="font-normal"
                                                >
                                                    {
                                                        METHOD_META[method]
                                                            .shortLabel
                                                    }
                                                </Badge>
                                            ))}
                                        </dd>
                                    </div>
                                </dl>
                            </div>
                        )}
                    </aside>
                </div>

                <section className="rounded-lg border border-border bg-card">
                    <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border px-5 py-4">
                        <div>
                            <h2 className="text-base font-semibold text-foreground">
                                Riwayat 7 Hari Terakhir
                            </h2>
                            <p className="text-xs text-muted-foreground">
                                Catatan kehadiran terbaru Anda pada instansi
                                ini.
                            </p>
                        </div>
                        <span className="text-xs text-muted-foreground tabular-nums">
                            {recentHistory.length} entri
                        </span>
                    </div>

                    {recentHistory.length === 0 ? (
                        <div className="px-5 py-10 text-center">
                            <p className="text-sm font-medium text-foreground">
                                Belum ada riwayat presensi
                            </p>
                            <p className="mt-1 text-xs text-muted-foreground">
                                Catat kehadiran masuk pertama Anda melalui
                                formulir di atas untuk mulai merekam riwayat 7
                                hari terakhir.
                            </p>
                        </div>
                    ) : (
                        <>
                            <div className="hidden overflow-x-auto md:block">
                                <table className="w-full text-left text-sm">
                                    <thead className="border-b border-border bg-muted/40 text-xs text-muted-foreground">
                                        <tr>
                                            <th className="px-4 py-3 font-medium">
                                                Tanggal
                                            </th>
                                            <th className="px-4 py-3 font-medium">
                                                Pola / Shift
                                            </th>
                                            <th className="px-4 py-3 font-medium">
                                                Masuk
                                            </th>
                                            <th className="px-4 py-3 font-medium">
                                                Pulang
                                            </th>
                                            <th className="px-4 py-3 font-medium">
                                                Metode
                                            </th>
                                            <th className="px-4 py-3 font-medium">
                                                Durasi / Telat
                                            </th>
                                            <th className="px-4 py-3 font-medium">
                                                Status
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border">
                                        {recentHistory.map((item) => {
                                            const badge =
                                                STATUS_META[item.status];
                                            return (
                                                <tr
                                                    key={item.id}
                                                    className="hover:bg-muted/30"
                                                >
                                                    <td className="px-4 py-3 font-medium text-foreground tabular-nums">
                                                        {formatDateLabel(
                                                            item.attendance_date,
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3 text-xs text-muted-foreground">
                                                        {
                                                            PATTERN_LABELS[
                                                                item
                                                                    .work_pattern
                                                            ]
                                                        }
                                                        {item.shift_code
                                                            ? ` (${item.shift_code})`
                                                            : ''}
                                                    </td>
                                                    <td className="px-4 py-3 tabular-nums">
                                                        {formatTimeOnly(
                                                            item.check_in_at,
                                                            policyTimezone,
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3 tabular-nums">
                                                        {formatTimeOnly(
                                                            item.check_out_at,
                                                            policyTimezone,
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3 text-xs text-muted-foreground">
                                                        {item.check_in_method
                                                            ? METHOD_META[
                                                                  item
                                                                      .check_in_method
                                                              ].shortLabel
                                                            : '-'}
                                                    </td>
                                                    <td className="px-4 py-3 text-xs tabular-nums">
                                                        <span className="text-foreground">
                                                            {formatMinutesDuration(
                                                                item.worked_minutes,
                                                            )}
                                                        </span>
                                                        {item.late_minutes >
                                                            0 && (
                                                            <span className="ml-1.5 text-amber-700 dark:text-amber-300">
                                                                (+
                                                                {
                                                                    item.late_minutes
                                                                }{' '}
                                                                mnt telat)
                                                            </span>
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3">
                                                        <Badge
                                                            variant="outline"
                                                            className={
                                                                badge.className
                                                            }
                                                        >
                                                            {badge.label}
                                                        </Badge>
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>

                            <div className="divide-y divide-border md:hidden">
                                {recentHistory.map((item) => {
                                    const badge = STATUS_META[item.status];
                                    return (
                                        <div
                                            key={item.id}
                                            className="space-y-2 p-4"
                                        >
                                            <div className="flex items-center justify-between gap-2">
                                                <span className="text-sm font-medium text-foreground tabular-nums">
                                                    {formatDateLabel(
                                                        item.attendance_date,
                                                    )}
                                                </span>
                                                <Badge
                                                    variant="outline"
                                                    className={badge.className}
                                                >
                                                    {badge.label}
                                                </Badge>
                                            </div>
                                            <div className="grid grid-cols-2 gap-2 text-xs">
                                                <div>
                                                    <span className="text-muted-foreground">
                                                        Masuk:{' '}
                                                    </span>
                                                    <span className="font-medium text-foreground tabular-nums">
                                                        {formatTimeOnly(
                                                            item.check_in_at,
                                                            policyTimezone,
                                                        )}
                                                    </span>
                                                </div>
                                                <div>
                                                    <span className="text-muted-foreground">
                                                        Pulang:{' '}
                                                    </span>
                                                    <span className="font-medium text-foreground tabular-nums">
                                                        {formatTimeOnly(
                                                            item.check_out_at,
                                                            policyTimezone,
                                                        )}
                                                    </span>
                                                </div>
                                                <div>
                                                    <span className="text-muted-foreground">
                                                        Durasi:{' '}
                                                    </span>
                                                    <span className="font-medium text-foreground tabular-nums">
                                                        {formatMinutesDuration(
                                                            item.worked_minutes,
                                                        )}
                                                    </span>
                                                </div>
                                                <div>
                                                    <span className="text-muted-foreground">
                                                        Metode:{' '}
                                                    </span>
                                                    <span className="font-medium text-foreground">
                                                        {item.check_in_method
                                                            ? METHOD_META[
                                                                  item
                                                                      .check_in_method
                                                              ].shortLabel
                                                            : '-'}
                                                    </span>
                                                </div>
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        </>
                    )}
                </section>
            </div>
        </>
    );
}
