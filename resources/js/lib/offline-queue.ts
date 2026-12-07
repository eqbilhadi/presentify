import type { AttendanceMethod, LivenessMetaPayload } from '@/types';

export type OfflineAttendanceAction = 'check_in' | 'check_out';

export type OfflineQueueStatus = 'pending' | 'syncing' | 'failed';

export type OfflineSigningToken = {
    secret: string;
    algorithm: string;
    tenant_id: string;
    member_id: number;
    max_age_hours: number;
    max_future_skew_minutes: number;
    issued_at: string;
    expires_at: string;
};

export type OfflineSyncBatchPayloadItem = {
    client_uuid: string;
    action: OfflineAttendanceAction;
    method: AttendanceMethod;
    shift_code?: string;
    client_recorded_at: string;
    latitude: number | null;
    longitude: number | null;
    accuracy_meters: number | null;
    device_fingerprint: string | null;
    device_label: string | null;
    liveness_meta: LivenessMetaPayload | null;
    photo_base64: string | null;
    notes?: string;
    signature: string;
};

export type DecryptedOfflineQueueItem = {
    client_uuid: string;
    scope_key: string;
    action: OfflineAttendanceAction;
    status: OfflineQueueStatus;
    attempts: number;
    last_error: string | null;
    client_recorded_at: string;
    created_at: string;
    payload: OfflineSyncBatchPayloadItem;
};

export type EnqueueOfflineAttendanceInput = {
    scope_key: string;
    member_id: number;
    token: OfflineSigningToken;
    action: OfflineAttendanceAction;
    method: AttendanceMethod;
    shift_code?: string;
    client_recorded_at: string;
    latitude: number | null;
    longitude: number | null;
    accuracy_meters: number | null;
    device_fingerprint: string | null;
    device_label: string | null;
    liveness_meta: LivenessMetaPayload | null;
    photo_file: File | null;
    notes?: string;
};

type StoredCryptoKeyRecord = {
    id: string;
    key?: CryptoKey;
    jwk?: JsonWebKey;
};

type StoredEncryptedTokenRecord = {
    scope_key: string;
    iv: string;
    ciphertext: string;
    expires_at: string;
    updated_at: string;
};

type StoredEncryptedQueueRecord = {
    client_uuid: string;
    scope_key: string;
    action: OfflineAttendanceAction;
    status: OfflineQueueStatus;
    attempts: number;
    last_error: string | null;
    client_recorded_at: string;
    created_at: string;
    iv: string;
    ciphertext: string;
};

export const OFFLINE_QUEUE_UPDATED_EVENT = 'presentify:offline-queue-updated';

const DB_NAME = 'presentify_offline_v1';
const DB_VERSION = 1;
const STORE_KEYS = 'crypto_keys';
const STORE_TOKENS = 'signing_tokens';
const STORE_QUEUE = 'attendance_queue';
const MASTER_KEY_ID = 'aes-gcm-master-v1';

let dbPromise: Promise<IDBDatabase> | null = null;

function ensureWebCryptoAndIndexedDb(): void {
    if (
        typeof window === 'undefined' ||
        !('indexedDB' in window) ||
        !window.crypto ||
        !window.crypto.subtle
    ) {
        throw new Error(
            'Penyimpanan antrean terenkripsi membutuhkan IndexedDB dan Web Crypto API (konteks aman HTTPS atau localhost).',
        );
    }
}

function arrayBufferToBase64(buffer: ArrayBuffer | Uint8Array): string {
    const bytes =
        buffer instanceof Uint8Array ? buffer : new Uint8Array(buffer);
    let binary = '';
    const chunkSize = 0x8000;

    for (let i = 0; i < bytes.length; i += chunkSize) {
        const slice = bytes.subarray(i, i + chunkSize);
        binary += String.fromCharCode(...slice);
    }

    return btoa(binary);
}

function base64ToUint8Array(base64: string): Uint8Array<ArrayBuffer> {
    const binary = atob(base64);
    const buffer = new ArrayBuffer(binary.length);
    const bytes = new Uint8Array(buffer);

    for (let i = 0; i < binary.length; i += 1) {
        bytes[i] = binary.charCodeAt(i);
    }

    return bytes;
}

function openOfflineDatabase(): Promise<IDBDatabase> {
    ensureWebCryptoAndIndexedDb();

    if (dbPromise) {
        return dbPromise;
    }

    dbPromise = new Promise<IDBDatabase>((resolve, reject) => {
        const request = window.indexedDB.open(DB_NAME, DB_VERSION);

        request.onupgradeneeded = () => {
            const db = request.result;

            if (!db.objectStoreNames.contains(STORE_KEYS)) {
                db.createObjectStore(STORE_KEYS, { keyPath: 'id' });
            }

            if (!db.objectStoreNames.contains(STORE_TOKENS)) {
                db.createObjectStore(STORE_TOKENS, { keyPath: 'scope_key' });
            }

            if (!db.objectStoreNames.contains(STORE_QUEUE)) {
                const queueStore = db.createObjectStore(STORE_QUEUE, {
                    keyPath: 'client_uuid',
                });
                queueStore.createIndex('by_scope', 'scope_key', {
                    unique: false,
                });
                queueStore.createIndex('by_status', 'status', {
                    unique: false,
                });
            }
        };

        request.onsuccess = () => {
            const db = request.result;
            db.onversionchange = () => {
                db.close();
                dbPromise = null;
            };
            resolve(db);
        };

        request.onerror = () => {
            dbPromise = null;
            reject(
                request.error ??
                    new Error('Gagal membuka database IndexedDB lokal.'),
            );
        };
    });

    return dbPromise;
}

function requestToPromise<T>(request: IDBRequest<T>): Promise<T> {
    return new Promise<T>((resolve, reject) => {
        request.onsuccess = () => resolve(request.result);
        request.onerror = () =>
            reject(
                request.error ??
                    new Error('Operasi IndexedDB gagal dijalankan.'),
            );
    });
}

function transactionComplete(tx: IDBTransaction): Promise<void> {
    return new Promise<void>((resolve, reject) => {
        tx.oncomplete = () => resolve();
        tx.onerror = () =>
            reject(tx.error ?? new Error('Transaksi IndexedDB gagal.'));
        tx.onabort = () =>
            reject(tx.error ?? new Error('Transaksi IndexedDB dibatalkan.'));
    });
}

async function getOrCreateEncryptionKey(): Promise<CryptoKey> {
    const db = await openOfflineDatabase();
    const readTx = db.transaction(STORE_KEYS, 'readonly');
    const existing = await requestToPromise<StoredCryptoKeyRecord | undefined>(
        readTx.objectStore(STORE_KEYS).get(MASTER_KEY_ID),
    );

    if (existing?.key) {
        return existing.key;
    }

    if (existing?.jwk) {
        return window.crypto.subtle.importKey(
            'jwk',
            existing.jwk,
            { name: 'AES-GCM', length: 256 },
            false,
            ['encrypt', 'decrypt'],
        );
    }

    const generated = await window.crypto.subtle.generateKey(
        { name: 'AES-GCM', length: 256 },
        false,
        ['encrypt', 'decrypt'],
    );

    try {
        const writeTx = db.transaction(STORE_KEYS, 'readwrite');
        writeTx
            .objectStore(STORE_KEYS)
            .put({ id: MASTER_KEY_ID, key: generated });
        await transactionComplete(writeTx);

        return generated;
    } catch {
        // Some WebKit/embedded engines forbid cloning non-extractable CryptoKey into IDB.
        const extractableKey = await window.crypto.subtle.generateKey(
            { name: 'AES-GCM', length: 256 },
            true,
            ['encrypt', 'decrypt'],
        );
        const jwk = await window.crypto.subtle.exportKey('jwk', extractableKey);
        const writeTx = db.transaction(STORE_KEYS, 'readwrite');
        writeTx.objectStore(STORE_KEYS).put({ id: MASTER_KEY_ID, jwk });
        await transactionComplete(writeTx);

        return extractableKey;
    }
}

async function encryptJsonPayload(
    data: unknown,
): Promise<{ iv: string; ciphertext: string }> {
    const key = await getOrCreateEncryptionKey();
    const iv = new Uint8Array(new ArrayBuffer(12));
    window.crypto.getRandomValues(iv);

    const encoded = new TextEncoder().encode(JSON.stringify(data));
    const encryptedBuffer = await window.crypto.subtle.encrypt(
        { name: 'AES-GCM', iv },
        key,
        encoded,
    );

    return {
        iv: arrayBufferToBase64(iv),
        ciphertext: arrayBufferToBase64(encryptedBuffer),
    };
}

async function decryptJsonPayload<T>(
    ivBase64: string,
    ciphertextBase64: string,
): Promise<T> {
    const key = await getOrCreateEncryptionKey();
    const iv = base64ToUint8Array(ivBase64);
    const ciphertext = base64ToUint8Array(ciphertextBase64);

    const decryptedBuffer = await window.crypto.subtle.decrypt(
        { name: 'AES-GCM', iv },
        key,
        ciphertext,
    );

    const jsonText = new TextDecoder().decode(decryptedBuffer);

    return JSON.parse(jsonText) as T;
}

function generateClientUuid(): string {
    if (
        typeof window !== 'undefined' &&
        window.crypto &&
        typeof window.crypto.randomUUID === 'function'
    ) {
        return window.crypto.randomUUID().toLowerCase();
    }

    const bytes = new Uint8Array(16);
    window.crypto.getRandomValues(bytes);
    bytes[6] = (bytes[6] & 0x0f) | 0x40;
    bytes[8] = (bytes[8] & 0x3f) | 0x80;
    const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join(
        '',
    );

    return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

export function buildCanonicalOfflinePayload(params: {
    client_uuid: string;
    member_id: number;
    action: OfflineAttendanceAction;
    client_recorded_at: string;
    latitude: number | null;
    longitude: number | null;
    device_fingerprint: string | null;
}): string {
    const latStr = params.latitude !== null ? params.latitude.toFixed(6) : '';
    const lngStr = params.longitude !== null ? params.longitude.toFixed(6) : '';

    return [
        params.client_uuid.trim().toLowerCase(),
        String(params.member_id),
        params.action.trim(),
        params.client_recorded_at.trim(),
        latStr,
        lngStr,
        (params.device_fingerprint ?? '').trim(),
    ].join('|');
}

export async function signOfflineAttendancePayload(
    secret: string,
    params: {
        client_uuid: string;
        member_id: number;
        action: OfflineAttendanceAction;
        client_recorded_at: string;
        latitude: number | null;
        longitude: number | null;
        device_fingerprint: string | null;
    },
): Promise<string> {
    ensureWebCryptoAndIndexedDb();

    const canonical = buildCanonicalOfflinePayload(params);
    const key = await window.crypto.subtle.importKey(
        'raw',
        new TextEncoder().encode(secret),
        { name: 'HMAC', hash: 'SHA-256' },
        false,
        ['sign'],
    );

    const signatureBuffer = await window.crypto.subtle.sign(
        'HMAC',
        key,
        new TextEncoder().encode(canonical),
    );

    return Array.from(new Uint8Array(signatureBuffer), (byte) =>
        byte.toString(16).padStart(2, '0'),
    ).join('');
}

export async function fileToDataUrl(file: File): Promise<string> {
    return new Promise<string>((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => {
            if (typeof reader.result === 'string') {
                resolve(reader.result);
                return;
            }
            reject(new Error('Gagal membaca berkas swafoto terkompresi.'));
        };
        reader.onerror = () =>
            reject(
                reader.error ??
                    new Error('Gagal membaca berkas swafoto terkompresi.'),
            );
        reader.readAsDataURL(file);
    });
}

function emitQueueUpdatedEvent(scopeKey: string): void {
    if (typeof window === 'undefined') {
        return;
    }

    window.dispatchEvent(
        new CustomEvent(OFFLINE_QUEUE_UPDATED_EVENT, {
            detail: { scope_key: scopeKey },
        }),
    );
}

export async function cacheSigningToken(
    scopeKey: string,
    token: OfflineSigningToken,
): Promise<void> {
    const encrypted = await encryptJsonPayload(token);
    const db = await openOfflineDatabase();
    const tx = db.transaction(STORE_TOKENS, 'readwrite');

    const record: StoredEncryptedTokenRecord = {
        scope_key: scopeKey,
        iv: encrypted.iv,
        ciphertext: encrypted.ciphertext,
        expires_at: token.expires_at,
        updated_at: new Date().toISOString(),
    };

    tx.objectStore(STORE_TOKENS).put(record);
    await transactionComplete(tx);
}

export async function getCachedSigningToken(
    scopeKey: string,
): Promise<OfflineSigningToken | null> {
    const db = await openOfflineDatabase();
    const tx = db.transaction(STORE_TOKENS, 'readonly');
    const stored = await requestToPromise<
        StoredEncryptedTokenRecord | undefined
    >(tx.objectStore(STORE_TOKENS).get(scopeKey));

    if (!stored) {
        return null;
    }

    const token = await decryptJsonPayload<OfflineSigningToken>(
        stored.iv,
        stored.ciphertext,
    );

    const expiresMs = new Date(token.expires_at).getTime();
    if (!Number.isNaN(expiresMs) && expiresMs < Date.now()) {
        return null;
    }

    return token;
}

export async function refreshSigningToken(
    tokenUrl: string,
    scopeKey: string,
): Promise<OfflineSigningToken | null> {
    if (typeof navigator !== 'undefined' && !navigator.onLine) {
        return getCachedSigningToken(scopeKey);
    }

    try {
        const response = await window.fetch(tokenUrl, {
            method: 'GET',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        });

        if (!response.ok) {
            return getCachedSigningToken(scopeKey);
        }

        const token = (await response.json()) as OfflineSigningToken;
        if (token && typeof token.secret === 'string' && token.secret !== '') {
            await cacheSigningToken(scopeKey, token);

            return token;
        }
    } catch {
        // Network unreachable: reuse encrypted cached token if available.
    }

    return getCachedSigningToken(scopeKey);
}

export async function enqueueOfflineAttendance(
    input: EnqueueOfflineAttendanceInput,
): Promise<DecryptedOfflineQueueItem> {
    const clientUuid = generateClientUuid();
    const photoBase64 = input.photo_file
        ? await fileToDataUrl(input.photo_file)
        : null;

    const signature = await signOfflineAttendancePayload(input.token.secret, {
        client_uuid: clientUuid,
        member_id: input.member_id,
        action: input.action,
        client_recorded_at: input.client_recorded_at,
        latitude: input.latitude,
        longitude: input.longitude,
        device_fingerprint: input.device_fingerprint,
    });

    const payload: OfflineSyncBatchPayloadItem = {
        client_uuid: clientUuid,
        action: input.action,
        method: input.method,
        ...(input.shift_code ? { shift_code: input.shift_code } : {}),
        client_recorded_at: input.client_recorded_at,
        latitude: input.latitude,
        longitude: input.longitude,
        accuracy_meters: input.accuracy_meters,
        device_fingerprint: input.device_fingerprint,
        device_label: input.device_label,
        liveness_meta: input.liveness_meta,
        photo_base64: photoBase64,
        ...(input.notes ? { notes: input.notes } : {}),
        signature,
    };

    const encrypted = await encryptJsonPayload(payload);
    const createdAt = new Date().toISOString();

    const record: StoredEncryptedQueueRecord = {
        client_uuid: clientUuid,
        scope_key: input.scope_key,
        action: input.action,
        status: 'pending',
        attempts: 0,
        last_error: null,
        client_recorded_at: input.client_recorded_at,
        created_at: createdAt,
        iv: encrypted.iv,
        ciphertext: encrypted.ciphertext,
    };

    const db = await openOfflineDatabase();
    const tx = db.transaction(STORE_QUEUE, 'readwrite');
    tx.objectStore(STORE_QUEUE).put(record);
    await transactionComplete(tx);

    emitQueueUpdatedEvent(input.scope_key);

    return {
        client_uuid: clientUuid,
        scope_key: input.scope_key,
        action: input.action,
        status: 'pending',
        attempts: 0,
        last_error: null,
        client_recorded_at: input.client_recorded_at,
        created_at: createdAt,
        payload,
    };
}

export async function listOfflineQueue(
    scopeKey?: string,
): Promise<DecryptedOfflineQueueItem[]> {
    const db = await openOfflineDatabase();
    const tx = db.transaction(STORE_QUEUE, 'readonly');
    const store = tx.objectStore(STORE_QUEUE);

    const rows = await requestToPromise<StoredEncryptedQueueRecord[]>(
        scopeKey ? store.index('by_scope').getAll(scopeKey) : store.getAll(),
    );

    const decrypted = await Promise.all(
        rows.map(async (row): Promise<DecryptedOfflineQueueItem> => {
            const payload =
                await decryptJsonPayload<OfflineSyncBatchPayloadItem>(
                    row.iv,
                    row.ciphertext,
                );

            return {
                client_uuid: row.client_uuid,
                scope_key: row.scope_key,
                action: row.action,
                status: row.status,
                attempts: row.attempts,
                last_error: row.last_error,
                client_recorded_at: row.client_recorded_at,
                created_at: row.created_at,
                payload,
            };
        }),
    );

    return decrypted.sort(
        (a, b) =>
            new Date(a.client_recorded_at).getTime() -
            new Date(b.client_recorded_at).getTime(),
    );
}

export async function countPendingOfflineQueue(
    scopeKey?: string,
): Promise<number> {
    const db = await openOfflineDatabase();
    const tx = db.transaction(STORE_QUEUE, 'readonly');
    const store = tx.objectStore(STORE_QUEUE);

    const rows = await requestToPromise<StoredEncryptedQueueRecord[]>(
        scopeKey ? store.index('by_scope').getAll(scopeKey) : store.getAll(),
    );

    return rows.length;
}

export async function updateOfflineQueueItemStatus(
    clientUuid: string,
    patch: {
        status: OfflineQueueStatus;
        attempts?: number;
        last_error?: string | null;
    },
): Promise<void> {
    const db = await openOfflineDatabase();
    const readTx = db.transaction(STORE_QUEUE, 'readonly');
    const existing = await requestToPromise<
        StoredEncryptedQueueRecord | undefined
    >(readTx.objectStore(STORE_QUEUE).get(clientUuid));

    if (!existing) {
        return;
    }

    const updated: StoredEncryptedQueueRecord = {
        ...existing,
        status: patch.status,
        attempts:
            patch.attempts !== undefined ? patch.attempts : existing.attempts,
        last_error:
            patch.last_error !== undefined
                ? patch.last_error
                : existing.last_error,
    };

    const writeTx = db.transaction(STORE_QUEUE, 'readwrite');
    writeTx.objectStore(STORE_QUEUE).put(updated);
    await transactionComplete(writeTx);

    emitQueueUpdatedEvent(existing.scope_key);
}

export async function removeOfflineQueueItem(
    clientUuid: string,
): Promise<void> {
    const db = await openOfflineDatabase();
    const readTx = db.transaction(STORE_QUEUE, 'readonly');
    const existing = await requestToPromise<
        StoredEncryptedQueueRecord | undefined
    >(readTx.objectStore(STORE_QUEUE).get(clientUuid));

    const tx = db.transaction(STORE_QUEUE, 'readwrite');
    tx.objectStore(STORE_QUEUE).delete(clientUuid);
    await transactionComplete(tx);

    if (existing) {
        emitQueueUpdatedEvent(existing.scope_key);
    }
}
