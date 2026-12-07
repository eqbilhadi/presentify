import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import {
    type DecryptedOfflineQueueItem,
    listOfflineQueue,
    OFFLINE_QUEUE_UPDATED_EVENT,
    removeOfflineQueueItem,
    updateOfflineQueueItemStatus,
} from '@/lib/offline-queue';
import {
    offlineSync as offlineSyncRoute,
    offlineToken as offlineTokenRoute,
} from '@/routes/tenant/attendance';

const MAX_BATCH_SIZE = 50;
const BASE_BACKOFF_MS = 2000;
const MAX_BACKOFF_MS = 60000;
const MAX_AUTO_RETRY_ATTEMPTS = 5;

export type OfflineSyncResultItem = {
    client_uuid: string;
    action: 'check_in' | 'check_out';
    status: 'synced' | 'duplicate' | 'rejected';
    attendance_id: number | null;
    message: string;
    errors: Record<string, string[]> | null;
};

export type OfflineSyncBatchResponse = {
    summary: {
        total: number;
        synced: number;
        duplicate: number;
        rejected: number;
    };
    results: OfflineSyncResultItem[];
};

export type OfflineSyncSummary = {
    synced: number;
    duplicate: number;
    rejected: number;
    syncedAt: string;
};

export type UseOfflineSyncOptions = {
    scopeKey: string | null;
    enabled?: boolean;
    onSynced?: (summary: OfflineSyncSummary) => void;
};

function readXsrfTokenFromCookie(): string | null {
    if (typeof document === 'undefined' || !document.cookie) {
        return null;
    }

    const cookies = document.cookie.split(';');
    for (const cookie of cookies) {
        const trimmed = cookie.trim();
        if (trimmed.startsWith('XSRF-TOKEN=')) {
            const rawValue = trimmed.slice('XSRF-TOKEN='.length);
            try {
                return decodeURIComponent(rawValue);
            } catch {
                return rawValue;
            }
        }
    }

    return null;
}

function extractRejectionDetail(result: OfflineSyncResultItem): string {
    if (result.errors) {
        for (const messages of Object.values(result.errors)) {
            if (Array.isArray(messages) && typeof messages[0] === 'string') {
                const detail = messages[0].trim();
                if (detail !== '') {
                    return detail;
                }
            }
        }
    }

    return result.message || 'Item presensi offline ditolak oleh server.';
}

async function parseErrorResponseMessage(
    response: Response,
    fallback: string,
): Promise<string> {
    try {
        const data = (await response.json()) as {
            message?: string;
            errors?: Record<string, string[]>;
        };

        if (data.errors) {
            for (const messages of Object.values(data.errors)) {
                if (
                    Array.isArray(messages) &&
                    typeof messages[0] === 'string'
                ) {
                    return messages[0];
                }
            }
        }

        if (typeof data.message === 'string' && data.message.trim() !== '') {
            return data.message;
        }
    } catch {
        // Ignore malformed or non-JSON error payloads.
    }

    return fallback;
}

function calculateBackoffDelayMs(attempt: number): number {
    const exponent = Math.max(0, attempt - 1);
    return Math.min(BASE_BACKOFF_MS * 2 ** exponent, MAX_BACKOFF_MS);
}

export function useOfflineSync({
    scopeKey,
    enabled = true,
    onSynced,
}: UseOfflineSyncOptions) {
    const [isOnline, setIsOnline] = useState<boolean>(() =>
        typeof navigator !== 'undefined' ? navigator.onLine : true,
    );
    const [items, setItems] = useState<DecryptedOfflineQueueItem[]>([]);
    const [isLoadingQueue, setIsLoadingQueue] = useState<boolean>(false);
    const [isSyncing, setIsSyncing] = useState<boolean>(false);
    const [retryAttempt, setRetryAttempt] = useState<number>(0);
    const [nextRetryAtMs, setNextRetryAtMs] = useState<number | null>(null);
    const [nextRetryInSeconds, setNextRetryInSeconds] = useState<number | null>(
        null,
    );
    const [batchError, setBatchError] = useState<string | null>(null);
    const [lastSyncSummary, setLastSyncSummary] =
        useState<OfflineSyncSummary | null>(null);

    const mountedRef = useRef<boolean>(true);
    const isSyncingRef = useRef<boolean>(false);
    const retryAttemptRef = useRef<number>(0);
    const retryTimerRef = useRef<number | null>(null);
    const syncNowRef = useRef<
        | ((options?: {
              includeFailed?: boolean;
              targetUuid?: string;
              fromRetry?: boolean;
          }) => Promise<void>)
        | null
    >(null);
    const onSyncedRef = useRef(onSynced);

    useEffect(() => {
        onSyncedRef.current = onSynced;
    }, [onSynced]);

    const clearScheduledRetry = useCallback(() => {
        if (retryTimerRef.current !== null && typeof window !== 'undefined') {
            window.clearTimeout(retryTimerRef.current);
            retryTimerRef.current = null;
        }
        setNextRetryAtMs(null);
        setNextRetryInSeconds(null);
    }, []);

    const refreshQueue = useCallback(async (): Promise<
        DecryptedOfflineQueueItem[]
    > => {
        if (!scopeKey) {
            if (mountedRef.current) {
                setItems([]);
            }
            return [];
        }

        if (mountedRef.current) {
            setIsLoadingQueue(true);
        }

        try {
            const loaded = await listOfflineQueue(scopeKey);
            if (mountedRef.current) {
                setItems(loaded);
            }
            return loaded;
        } catch {
            return [];
        } finally {
            if (mountedRef.current) {
                setIsLoadingQueue(false);
            }
        }
    }, [scopeKey]);

    const scheduleRetry = useCallback(() => {
        if (typeof window === 'undefined') {
            return;
        }

        if (typeof navigator !== 'undefined' && !navigator.onLine) {
            clearScheduledRetry();
            return;
        }

        const nextAttempt = retryAttemptRef.current + 1;
        if (nextAttempt > MAX_AUTO_RETRY_ATTEMPTS) {
            clearScheduledRetry();
            return;
        }

        if (retryTimerRef.current !== null) {
            window.clearTimeout(retryTimerRef.current);
        }

        const delayMs = calculateBackoffDelayMs(nextAttempt);
        retryAttemptRef.current = nextAttempt;
        if (mountedRef.current) {
            setRetryAttempt(nextAttempt);
            setNextRetryAtMs(Date.now() + delayMs);
            setNextRetryInSeconds(Math.max(1, Math.ceil(delayMs / 1000)));
        }

        retryTimerRef.current = window.setTimeout(() => {
            retryTimerRef.current = null;
            if (mountedRef.current) {
                setNextRetryAtMs(null);
                setNextRetryInSeconds(null);
            }
            if (syncNowRef.current) {
                void syncNowRef.current({ fromRetry: true });
            }
        }, delayMs);
    }, [clearScheduledRetry]);

    const postSyncChunk = useCallback(
        async (
            chunk: DecryptedOfflineQueueItem[],
            retriedCsrf = false,
        ): Promise<Response> => {
            const xsrfToken = readXsrfTokenFromCookie();
            const headers: Record<string, string> = {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            };

            if (xsrfToken) {
                headers['X-XSRF-TOKEN'] = xsrfToken;
            }

            const response = await window.fetch(offlineSyncRoute.url(), {
                method: 'POST',
                credentials: 'same-origin',
                headers,
                body: JSON.stringify({
                    items: chunk.map((item) => item.payload),
                }),
            });

            if (response.status === 419 && !retriedCsrf) {
                await window.fetch(offlineTokenRoute.url(), {
                    method: 'GET',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                });

                return postSyncChunk(chunk, true);
            }

            return response;
        },
        [],
    );

    const syncNow = useCallback(
        async (options?: {
            includeFailed?: boolean;
            targetUuid?: string;
            fromRetry?: boolean;
        }) => {
            if (!scopeKey || !enabled || isSyncingRef.current) {
                return;
            }

            if (typeof navigator !== 'undefined' && !navigator.onLine) {
                if (mountedRef.current) {
                    setIsOnline(false);
                }
                return;
            }

            if (!options?.fromRetry) {
                clearScheduledRetry();
                retryAttemptRef.current = 0;
                if (mountedRef.current) {
                    setRetryAttempt(0);
                }
            }

            isSyncingRef.current = true;
            if (mountedRef.current) {
                setIsSyncing(true);
                setBatchError(null);
            }

            let totalSynced = 0;
            let totalDuplicate = 0;
            let totalRejected = 0;
            let shouldScheduleBackoff = false;

            try {
                const queue = await listOfflineQueue(scopeKey);
                const targets = queue.filter((item) => {
                    if (options?.targetUuid) {
                        return item.client_uuid === options.targetUuid;
                    }
                    if (options?.includeFailed) {
                        return (
                            item.status === 'pending' ||
                            item.status === 'syncing' ||
                            item.status === 'failed'
                        );
                    }
                    return (
                        item.status === 'pending' || item.status === 'syncing'
                    );
                });

                if (targets.length === 0) {
                    if (mountedRef.current) {
                        setItems(queue);
                    }
                    return;
                }

                for (
                    let offset = 0;
                    offset < targets.length;
                    offset += MAX_BATCH_SIZE
                ) {
                    const chunk = targets.slice(
                        offset,
                        offset + MAX_BATCH_SIZE,
                    );

                    for (const item of chunk) {
                        await updateOfflineQueueItemStatus(item.client_uuid, {
                            status: 'syncing',
                        });
                    }

                    const response = await postSyncChunk(chunk);

                    if (!response.ok) {
                        const isAuthError =
                            response.status === 401 || response.status === 403;
                        const isValidationError = response.status === 422;
                        const fallbackMsg = isAuthError
                            ? 'Sesi autentikasi Anda berakhir atau izin tidak mencukupi. Muat ulang halaman untuk masuk kembali.'
                            : isValidationError
                              ? 'Struktur data antrean offline tidak valid.'
                              : `Server merespons status ${response.status} saat sinkronisasi.`;

                        const message = await parseErrorResponseMessage(
                            response,
                            fallbackMsg,
                        );

                        for (const item of chunk) {
                            await updateOfflineQueueItemStatus(
                                item.client_uuid,
                                {
                                    status: isValidationError
                                        ? 'failed'
                                        : 'pending',
                                    attempts: item.attempts + 1,
                                    last_error: message,
                                },
                            );
                        }

                        if (mountedRef.current) {
                            setBatchError(message);
                        }

                        if (!isAuthError && !isValidationError) {
                            shouldScheduleBackoff = true;
                        }
                        break;
                    }

                    const data =
                        (await response.json()) as OfflineSyncBatchResponse;
                    const chunkMap = new Map(
                        chunk.map((item) => [
                            item.client_uuid.toLowerCase(),
                            item,
                        ]),
                    );

                    for (const result of data.results ?? []) {
                        const uuid = result.client_uuid.toLowerCase();
                        const matched = chunkMap.get(uuid);

                        if (
                            result.status === 'synced' ||
                            result.status === 'duplicate'
                        ) {
                            await removeOfflineQueueItem(
                                matched?.client_uuid ?? result.client_uuid,
                            );
                            if (result.status === 'synced') {
                                totalSynced += 1;
                            } else {
                                totalDuplicate += 1;
                            }
                        } else {
                            totalRejected += 1;
                            await updateOfflineQueueItemStatus(
                                matched?.client_uuid ?? result.client_uuid,
                                {
                                    status: 'failed',
                                    attempts: (matched?.attempts ?? 0) + 1,
                                    last_error: extractRejectionDetail(result),
                                },
                            );
                        }
                    }

                    if (mountedRef.current) {
                        setIsOnline(true);
                    }
                }

                if (!shouldScheduleBackoff) {
                    clearScheduledRetry();
                    retryAttemptRef.current = 0;
                    if (mountedRef.current) {
                        setRetryAttempt(0);
                    }
                }

                if (
                    mountedRef.current &&
                    (totalSynced > 0 || totalDuplicate > 0 || totalRejected > 0)
                ) {
                    const summary: OfflineSyncSummary = {
                        synced: totalSynced,
                        duplicate: totalDuplicate,
                        rejected: totalRejected,
                        syncedAt: new Date().toISOString(),
                    };
                    setLastSyncSummary(summary);

                    if (totalSynced > 0 || totalDuplicate > 0) {
                        onSyncedRef.current?.(summary);
                    }
                }
            } catch {
                const stillNavigatorOnline =
                    typeof navigator === 'undefined' || navigator.onLine;
                if (mountedRef.current) {
                    if (!stillNavigatorOnline) {
                        setIsOnline(false);
                    }
                    setBatchError(
                        stillNavigatorOnline
                            ? 'Tidak dapat menghubungi server sinkronisasi. Akan dicoba ulang otomatis.'
                            : 'Koneksi internet terputus saat sinkronisasi.',
                    );
                }

                const currentQueue = await listOfflineQueue(scopeKey).catch(
                    () => [],
                );
                for (const item of currentQueue) {
                    if (item.status === 'syncing') {
                        await updateOfflineQueueItemStatus(item.client_uuid, {
                            status: 'pending',
                            attempts: item.attempts + 1,
                        });
                    }
                }

                shouldScheduleBackoff = true;
            } finally {
                isSyncingRef.current = false;
                if (mountedRef.current) {
                    setIsSyncing(false);
                }
                await refreshQueue();
                if (shouldScheduleBackoff) {
                    scheduleRetry();
                }
            }
        },
        [
            clearScheduledRetry,
            enabled,
            postSyncChunk,
            refreshQueue,
            scheduleRetry,
            scopeKey,
        ],
    );

    useEffect(() => {
        syncNowRef.current = syncNow;
    }, [syncNow]);

    const reportConnectionLost = useCallback(() => {
        if (mountedRef.current) {
            setIsOnline(false);
        }
        scheduleRetry();
    }, [scheduleRetry]);

    const retryItem = useCallback(
        async (clientUuid: string) => {
            await updateOfflineQueueItemStatus(clientUuid, {
                status: 'pending',
                last_error: null,
            });
            await syncNow({ targetUuid: clientUuid });
        },
        [syncNow],
    );

    const removeItem = useCallback(
        async (clientUuid: string) => {
            await removeOfflineQueueItem(clientUuid);
            await refreshQueue();
        },
        [refreshQueue],
    );

    const clearLastSyncSummary = useCallback(() => {
        setLastSyncSummary(null);
    }, []);

    useEffect(() => {
        mountedRef.current = true;

        return () => {
            mountedRef.current = false;
            if (
                retryTimerRef.current !== null &&
                typeof window !== 'undefined'
            ) {
                window.clearTimeout(retryTimerRef.current);
            }
        };
    }, []);

    useEffect(() => {
        if (!scopeKey) {
            setItems([]);
            clearScheduledRetry();
            return;
        }

        let cancelled = false;

        const init = async () => {
            const loaded = await refreshQueue();
            if (cancelled) {
                return;
            }

            const hasPending = loaded.some(
                (item) =>
                    item.status === 'pending' || item.status === 'syncing',
            );

            if (
                enabled &&
                hasPending &&
                (typeof navigator === 'undefined' || navigator.onLine)
            ) {
                void syncNow();
            }
        };

        void init();

        const handleQueueUpdated = () => {
            if (!cancelled) {
                void refreshQueue();
            }
        };

        window.addEventListener(
            OFFLINE_QUEUE_UPDATED_EVENT,
            handleQueueUpdated,
        );

        return () => {
            cancelled = true;
            window.removeEventListener(
                OFFLINE_QUEUE_UPDATED_EVENT,
                handleQueueUpdated,
            );
        };
    }, [clearScheduledRetry, enabled, refreshQueue, scopeKey, syncNow]);

    useEffect(() => {
        if (typeof window === 'undefined') {
            return;
        }

        const handleOnline = () => {
            setIsOnline(true);
            setBatchError(null);
            clearScheduledRetry();
            retryAttemptRef.current = 0;
            setRetryAttempt(0);

            if (enabled && scopeKey) {
                void syncNow();
            }
        };

        const handleOffline = () => {
            setIsOnline(false);
            clearScheduledRetry();
        };

        window.addEventListener('online', handleOnline);
        window.addEventListener('offline', handleOffline);

        return () => {
            window.removeEventListener('online', handleOnline);
            window.removeEventListener('offline', handleOffline);
        };
    }, [clearScheduledRetry, enabled, scopeKey, syncNow]);

    useEffect(() => {
        if (nextRetryAtMs === null || typeof window === 'undefined') {
            setNextRetryInSeconds(null);
            return;
        }

        const updateCountdown = () => {
            const remaining = Math.max(
                0,
                Math.ceil((nextRetryAtMs - Date.now()) / 1000),
            );
            setNextRetryInSeconds(remaining);
        };

        updateCountdown();
        const intervalId = window.setInterval(updateCountdown, 1000);

        return () => {
            window.clearInterval(intervalId);
        };
    }, [nextRetryAtMs]);

    const pendingItems = useMemo(
        () =>
            items.filter(
                (item) =>
                    item.status === 'pending' || item.status === 'syncing',
            ),
        [items],
    );

    const failedItems = useMemo(
        () => items.filter((item) => item.status === 'failed'),
        [items],
    );

    return {
        isOnline,
        items,
        pendingItems,
        failedItems,
        pendingCount: pendingItems.length,
        failedCount: failedItems.length,
        totalCount: items.length,
        isLoadingQueue,
        isSyncing,
        retryAttempt,
        maxAutoRetryAttempts: MAX_AUTO_RETRY_ATTEMPTS,
        nextRetryInSeconds,
        batchError,
        lastSyncSummary,
        syncNow,
        retryItem,
        removeItem,
        refreshQueue,
        reportConnectionLost,
        clearLastSyncSummary,
    };
}
