import {
    AlertCircle,
    CheckCircle2,
    ChevronDown,
    ChevronUp,
    Clock,
    RefreshCw,
    RotateCcw,
    Trash2,
    Wifi,
    WifiOff,
    X,
} from 'lucide-react';
import { useState } from 'react';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import type { OfflineSyncSummary } from '@/hooks/use-offline-sync';
import type { DecryptedOfflineQueueItem } from '@/lib/offline-queue';

type OfflineSyncStatusPillProps = {
    isOnline: boolean;
    pendingCount: number;
    failedCount: number;
    isSyncing: boolean;
};

export function OfflineSyncStatusPill({
    isOnline,
    pendingCount,
    failedCount,
    isSyncing,
}: OfflineSyncStatusPillProps) {
    const hasFailed = failedCount > 0;
    const hasPending = pendingCount > 0;

    return (
        <Badge
            variant="outline"
            className={
                !isOnline
                    ? 'border-amber-300 bg-amber-50 text-amber-800 tabular-nums dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300'
                    : hasFailed
                      ? 'border-rose-300 bg-rose-50 text-rose-800 tabular-nums dark:border-rose-800 dark:bg-rose-950/60 dark:text-rose-300'
                      : hasPending || isSyncing
                        ? 'border-sky-300 bg-sky-50 text-sky-800 tabular-nums dark:border-sky-800 dark:bg-sky-950/60 dark:text-sky-300'
                        : 'border-emerald-200 bg-emerald-50 text-emerald-800 tabular-nums dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300'
            }
        >
            {isSyncing ? (
                <Spinner className="mr-1.5 size-3" />
            ) : isOnline ? (
                <Wifi className="mr-1.5 size-3.5 shrink-0" aria-hidden="true" />
            ) : (
                <WifiOff
                    className="mr-1.5 size-3.5 shrink-0"
                    aria-hidden="true"
                />
            )}
            <span>{isOnline ? 'Online' : 'Offline'}</span>
            {hasPending && (
                <span className="ml-1 font-semibold">
                    · {pendingCount} tertunda
                </span>
            )}
            {hasFailed && (
                <span className="ml-1 font-semibold">
                    · {failedCount} ditolak
                </span>
            )}
        </Badge>
    );
}

type OfflineSyncBannerProps = {
    isOnline: boolean;
    pendingItems: DecryptedOfflineQueueItem[];
    failedItems: DecryptedOfflineQueueItem[];
    isSyncing: boolean;
    retryAttempt: number;
    maxAutoRetryAttempts: number;
    nextRetryInSeconds: number | null;
    batchError: string | null;
    lastSyncSummary: OfflineSyncSummary | null;
    timeZone?: string;
    onSyncNow: (options?: { includeFailed?: boolean }) => Promise<void>;
    onRetryItem: (clientUuid: string) => Promise<void>;
    onRemoveItem: (clientUuid: string) => Promise<void>;
    onDismissSummary: () => void;
    alwaysShow?: boolean;
};

function formatRecordedTime(iso: string, timeZone?: string): string {
    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) {
        return iso;
    }

    return new Intl.DateTimeFormat('id-ID', {
        day: '2-digit',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
        hour12: false,
        ...(timeZone ? { timeZone } : {}),
    }).format(date);
}

export function OfflineSyncBanner({
    isOnline,
    pendingItems,
    failedItems,
    isSyncing,
    retryAttempt,
    maxAutoRetryAttempts,
    nextRetryInSeconds,
    batchError,
    lastSyncSummary,
    timeZone,
    onSyncNow,
    onRetryItem,
    onRemoveItem,
    onDismissSummary,
    alwaysShow = false,
}: OfflineSyncBannerProps) {
    const [showErrorDetails, setShowErrorDetails] = useState<boolean>(true);
    const [busyItemUuid, setBusyItemUuid] = useState<string | null>(null);

    const pendingCount = pendingItems.length;
    const failedCount = failedItems.length;
    const totalCount = pendingCount + failedCount;
    const hasActivity =
        alwaysShow ||
        !isOnline ||
        totalCount > 0 ||
        isSyncing ||
        batchError !== null ||
        lastSyncSummary !== null;

    if (!hasActivity) {
        return null;
    }

    const canTriggerSync = isOnline && !isSyncing && totalCount > 0;
    const syncButtonLabel = isSyncing
        ? 'Menyinkronkan...'
        : pendingCount === 0 && failedCount > 0
          ? 'Kirim Ulang Semua'
          : 'Sinkronkan Sekarang';

    const handleManualSync = async () => {
        await onSyncNow({
            includeFailed: pendingCount === 0 && failedCount > 0,
        });
    };

    const handleRetrySingle = async (uuid: string) => {
        setBusyItemUuid(uuid);
        try {
            await onRetryItem(uuid);
        } finally {
            setBusyItemUuid(null);
        }
    };

    const handleRemoveSingle = async (uuid: string) => {
        setBusyItemUuid(uuid);
        try {
            await onRemoveItem(uuid);
        } finally {
            setBusyItemUuid(null);
        }
    };

    const containerTone =
        failedCount > 0 || batchError
            ? 'border-rose-300 bg-rose-50/70 dark:border-rose-800 dark:bg-rose-950/30'
            : !isOnline
              ? 'border-amber-300 bg-amber-50/70 dark:border-amber-800 dark:bg-amber-950/30'
              : pendingCount > 0 || isSyncing
                ? 'border-sky-300 bg-sky-50/70 dark:border-sky-800 dark:bg-sky-950/30'
                : 'border-emerald-200 bg-emerald-50/70 dark:border-emerald-800 dark:bg-emerald-950/30';

    return (
        <section
            aria-label="Status koneksi dan antrean sinkronisasi offline"
            aria-live="polite"
            className={`rounded-lg border p-3.5 sm:p-4 ${containerTone}`}
        >
            <div className="flex flex-col gap-3 sm:flex-row sm:items-center sm:justify-between">
                <div className="flex min-w-0 items-start gap-2.5">
                    <div className="mt-0.5 shrink-0">
                        {isSyncing ? (
                            <Spinner className="size-4 text-foreground" />
                        ) : failedCount > 0 || batchError ? (
                            <AlertCircle
                                className="size-4 text-rose-700 dark:text-rose-300"
                                aria-hidden="true"
                            />
                        ) : !isOnline ? (
                            <WifiOff
                                className="size-4 text-amber-700 dark:text-amber-300"
                                aria-hidden="true"
                            />
                        ) : pendingCount > 0 ? (
                            <Clock
                                className="size-4 text-sky-700 dark:text-sky-300"
                                aria-hidden="true"
                            />
                        ) : (
                            <CheckCircle2
                                className="size-4 text-emerald-700 dark:text-emerald-300"
                                aria-hidden="true"
                            />
                        )}
                    </div>

                    <div className="min-w-0 space-y-1">
                        <div className="flex flex-wrap items-center gap-2">
                            <span className="text-sm font-semibold text-foreground">
                                {isOnline
                                    ? 'Koneksi Online'
                                    : 'Perangkat Sedang Offline'}
                            </span>
                            <Badge variant="outline" className="tabular-nums">
                                {pendingCount} tertunda
                            </Badge>
                            {failedCount > 0 && (
                                <Badge
                                    variant="outline"
                                    className="border-rose-300 bg-rose-100/80 text-rose-800 tabular-nums dark:border-rose-800 dark:bg-rose-950/70 dark:text-rose-200"
                                >
                                    {failedCount} ditolak server
                                </Badge>
                            )}
                        </div>

                        <p className="text-xs leading-relaxed text-muted-foreground tabular-nums">
                            {isSyncing
                                ? `Mengirim ${pendingCount > 0 ? pendingCount : totalCount} item antrean presensi ke server...`
                                : !isOnline
                                  ? pendingCount > 0
                                      ? `${pendingCount} presensi tersimpan aman di perangkat dan akan otomatis dikirim saat jaringan kembali online.`
                                      : 'Presensi tetap dapat dicatat dan disimpan lokal terenkripsi hingga jaringan tersedia kembali.'
                                  : batchError
                                    ? batchError
                                    : failedCount > 0
                                      ? 'Terdapat item presensi offline yang ditolak server. Periksa detail alasan di bawah ini.'
                                      : pendingCount > 0
                                        ? `${pendingCount} item presensi siap disinkronkan ke server.`
                                        : lastSyncSummary
                                          ? `Sinkronisasi selesai pukul ${formatRecordedTime(lastSyncSummary.syncedAt, timeZone)} (${lastSyncSummary.synced} terkirim${lastSyncSummary.duplicate > 0 ? `, ${lastSyncSummary.duplicate} sudah tercatat` : ''}).`
                                          : 'Semua data presensi tersinkronisasi.'}
                        </p>

                        {nextRetryInSeconds !== null && retryAttempt > 0 && (
                            <p className="text-xs font-medium text-amber-800 tabular-nums dark:text-amber-300">
                                Mencoba ulang otomatis dalam{' '}
                                {nextRetryInSeconds} detik (percobaan{' '}
                                {retryAttempt}/{maxAutoRetryAttempts}).
                            </p>
                        )}
                    </div>
                </div>

                <div className="flex flex-wrap items-center gap-2 sm:shrink-0">
                    {totalCount > 0 && (
                        <Button
                            type="button"
                            size="sm"
                            variant={isOnline ? 'default' : 'outline'}
                            disabled={!canTriggerSync}
                            onClick={() => void handleManualSync()}
                            className="min-h-11 w-full sm:w-auto"
                        >
                            {isSyncing ? (
                                <Spinner className="mr-1.5 size-3.5" />
                            ) : (
                                <RefreshCw
                                    className="mr-1.5 size-3.5"
                                    aria-hidden="true"
                                />
                            )}
                            {syncButtonLabel}
                        </Button>
                    )}

                    {failedCount > 0 && (
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            onClick={() => setShowErrorDetails((prev) => !prev)}
                            aria-expanded={showErrorDetails}
                            className="min-h-11 w-full sm:w-auto"
                        >
                            {showErrorDetails ? (
                                <ChevronUp
                                    className="mr-1.5 size-3.5"
                                    aria-hidden="true"
                                />
                            ) : (
                                <ChevronDown
                                    className="mr-1.5 size-3.5"
                                    aria-hidden="true"
                                />
                            )}
                            Detail Error ({failedCount})
                        </Button>
                    )}

                    {lastSyncSummary &&
                        totalCount === 0 &&
                        !batchError &&
                        !isSyncing && (
                            <Button
                                type="button"
                                size="icon"
                                variant="ghost"
                                onClick={onDismissSummary}
                                aria-label="Tutup ringkasan sinkronisasi"
                                className="min-h-11 min-w-11"
                            >
                                <X className="size-4" aria-hidden="true" />
                            </Button>
                        )}
                </div>
            </div>

            {failedCount > 0 && showErrorDetails && (
                <div className="mt-3 space-y-2 border-t border-rose-200 pt-3 dark:border-rose-800/70">
                    {failedItems.map((item) => {
                        const isBusy =
                            busyItemUuid === item.client_uuid || isSyncing;

                        return (
                            <div
                                key={item.client_uuid}
                                className="flex flex-col gap-2 rounded-md border border-border bg-card p-3 sm:flex-row sm:items-center sm:justify-between"
                            >
                                <div className="min-w-0 space-y-1">
                                    <div className="flex flex-wrap items-center gap-2 text-xs">
                                        <span className="font-semibold text-foreground">
                                            {item.action === 'check_out'
                                                ? 'Check-Out'
                                                : 'Check-In'}
                                        </span>
                                        <span className="text-muted-foreground tabular-nums">
                                            {formatRecordedTime(
                                                item.client_recorded_at,
                                                timeZone,
                                            )}
                                        </span>
                                        <span className="font-mono text-[11px] text-muted-foreground">
                                            ID: {item.client_uuid.slice(0, 8)}
                                        </span>
                                    </div>
                                    <p className="text-xs text-rose-700 dark:text-rose-300">
                                        {item.last_error ??
                                            'Item ditolak server saat sinkronisasi.'}
                                    </p>
                                </div>

                                <div className="flex shrink-0 items-center gap-2">
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="outline"
                                        disabled={!isOnline || isBusy}
                                        onClick={() =>
                                            void handleRetrySingle(
                                                item.client_uuid,
                                            )
                                        }
                                        className="min-h-11"
                                    >
                                        <RotateCcw
                                            className="mr-1.5 size-3.5"
                                            aria-hidden="true"
                                        />
                                        Coba Lagi
                                    </Button>
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="ghost"
                                        disabled={isBusy}
                                        onClick={() =>
                                            void handleRemoveSingle(
                                                item.client_uuid,
                                            )
                                        }
                                        aria-label={`Hapus item antrean ${item.action === 'check_out' ? 'Check-Out' : 'Check-In'}`}
                                        className="min-h-11 text-destructive hover:text-destructive"
                                    >
                                        <Trash2
                                            className="mr-1.5 size-3.5"
                                            aria-hidden="true"
                                        />
                                        Hapus
                                    </Button>
                                </div>
                            </div>
                        );
                    })}
                </div>
            )}
        </section>
    );
}
