export type DeviceFingerprintInfo = {
    fingerprint: string;
    label: string;
};

const STORAGE_KEY = 'presentify.device_salt.v1';

let cachedPromise: Promise<DeviceFingerprintInfo> | null = null;

function readOrCreateDeviceSalt(): string {
    if (typeof window === 'undefined') {
        return 'ssr-fallback';
    }

    try {
        const existing = window.localStorage.getItem(STORAGE_KEY);
        if (existing && existing.length >= 16) {
            return existing;
        }

        const bytes = new Uint8Array(16);
        if (
            window.crypto &&
            typeof window.crypto.getRandomValues === 'function'
        ) {
            window.crypto.getRandomValues(bytes);
        } else {
            for (let i = 0; i < bytes.length; i += 1) {
                bytes[i] = Math.floor(Math.random() * 256);
            }
        }

        const created = Array.from(bytes, (b) =>
            b.toString(16).padStart(2, '0'),
        ).join('');
        window.localStorage.setItem(STORAGE_KEY, created);

        return created;
    } catch {
        return 'ephemeral-storage-disabled';
    }
}

function getWebGlRenderer(): string {
    if (typeof document === 'undefined') {
        return '';
    }

    try {
        const canvas = document.createElement('canvas');
        const gl =
            canvas.getContext('webgl') ||
            canvas.getContext('experimental-webgl');

        if (!gl || !('getParameter' in gl)) {
            return '';
        }

        const debugInfo = gl.getExtension('WEBGL_debug_renderer_info');
        if (!debugInfo) {
            return String(gl.getParameter(gl.RENDERER) ?? '');
        }

        return String(gl.getParameter(debugInfo.UNMASKED_RENDERER_WEBGL) ?? '');
    } catch {
        return '';
    }
}

export function detectDeviceLabel(): string {
    if (typeof navigator === 'undefined') {
        return 'Perangkat Browser';
    }

    const ua = navigator.userAgent.toLowerCase();

    let browser = 'Browser';
    if (ua.includes('edg/')) {
        browser = 'Edge';
    } else if (ua.includes('opr/') || ua.includes('opera')) {
        browser = 'Opera';
    } else if (ua.includes('chrome/') || ua.includes('crios/')) {
        browser = 'Chrome';
    } else if (ua.includes('firefox/') || ua.includes('fxios/')) {
        browser = 'Firefox';
    } else if (ua.includes('safari/')) {
        browser = 'Safari';
    }

    let os = 'Perangkat';
    if (ua.includes('iphone')) {
        os = 'iPhone';
    } else if (ua.includes('ipad')) {
        os = 'iPad';
    } else if (ua.includes('android')) {
        os = 'Android';
    } else if (ua.includes('windows')) {
        os = 'Windows';
    } else if (ua.includes('macintosh') || ua.includes('mac os')) {
        os = 'macOS';
    } else if (ua.includes('linux')) {
        os = 'Linux';
    }

    return `${browser} di ${os}`;
}

function sha256Fallback(input: string): string {
    const k = [
        0x428a2f98, 0x71374491, 0xb5c0fbcf, 0xe9b5dba5, 0x3956c25b, 0x59f111f1,
        0x923f82a4, 0xab1c5ed5, 0xd807aa98, 0x12835b01, 0x243185be, 0x550c7dc3,
        0x72be5d74, 0x80deb1fe, 0x9bdc06a7, 0xc19bf174, 0xe49b69c1, 0xefbe4786,
        0x0fc19dc6, 0x240ca1cc, 0x2de92c6f, 0x4a7484aa, 0x5cb0a9dc, 0x76f988da,
        0x983e5152, 0xa831c66d, 0xb00327c8, 0xbf597fc7, 0xc6e00bf3, 0xd5a79147,
        0x06ca6351, 0x14292967, 0x27b70a85, 0x2e1b2138, 0x4d2c6dfc, 0x53380d13,
        0x650a7354, 0x766a0abb, 0x81c2c92e, 0x92722c85, 0xa2bfe8a1, 0xa81a664b,
        0xc24b8b70, 0xc76c51a3, 0xd192e819, 0xd6990624, 0xf40e3585, 0x106aa070,
        0x19a4c116, 0x1e376c08, 0x2748774c, 0x34b0bcb5, 0x391c0cb3, 0x4ed8aa4a,
        0x5b9cca4f, 0x682e6ff3, 0x748f82ee, 0x78a5636f, 0x84c87814, 0x8cc70208,
        0x90befffa, 0xa4506ceb, 0xbef9a3f7, 0xc67178f2,
    ];

    const h = [
        0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a, 0x510e527f, 0x9b05688c,
        0x1f83d9ab, 0x5be0cd19,
    ];

    const rotr = (value: number, bits: number): number =>
        (value >>> bits) | (value << (32 - bits));

    const encoded = new TextEncoder().encode(input);
    const bitLen = encoded.length * 8;
    const totalLen = Math.ceil((encoded.length + 9) / 64) * 64;
    const padded = new Uint8Array(totalLen);
    padded.set(encoded);
    padded[encoded.length] = 0x80;

    const view = new DataView(padded.buffer);
    view.setUint32(totalLen - 8, Math.floor(bitLen / 0x100000000), false);
    view.setUint32(totalLen - 4, bitLen >>> 0, false);

    const w = new Uint32Array(64);

    for (let offset = 0; offset < totalLen; offset += 64) {
        for (let i = 0; i < 16; i += 1) {
            w[i] = view.getUint32(offset + i * 4, false);
        }

        for (let i = 16; i < 64; i += 1) {
            const s0 =
                rotr(w[i - 15], 7) ^ rotr(w[i - 15], 18) ^ (w[i - 15] >>> 3);
            const s1 =
                rotr(w[i - 2], 17) ^ rotr(w[i - 2], 19) ^ (w[i - 2] >>> 10);
            w[i] = (w[i - 16] + s0 + w[i - 7] + s1) >>> 0;
        }

        let [a, b, c, d, e, f, g, hh] = h;

        for (let i = 0; i < 64; i += 1) {
            const S1 = rotr(e, 6) ^ rotr(e, 11) ^ rotr(e, 25);
            const ch = (e & f) ^ (~e & g);
            const temp1 = (hh + S1 + ch + k[i] + w[i]) >>> 0;
            const S0 = rotr(a, 2) ^ rotr(a, 13) ^ rotr(a, 22);
            const maj = (a & b) ^ (a & c) ^ (b & c);
            const temp2 = (S0 + maj) >>> 0;

            hh = g;
            g = f;
            f = e;
            e = (d + temp1) >>> 0;
            d = c;
            c = b;
            b = a;
            a = (temp1 + temp2) >>> 0;
        }

        h[0] = (h[0] + a) >>> 0;
        h[1] = (h[1] + b) >>> 0;
        h[2] = (h[2] + c) >>> 0;
        h[3] = (h[3] + d) >>> 0;
        h[4] = (h[4] + e) >>> 0;
        h[5] = (h[5] + f) >>> 0;
        h[6] = (h[6] + g) >>> 0;
        h[7] = (h[7] + hh) >>> 0;
    }

    return h.map((part) => part.toString(16).padStart(8, '0')).join('');
}

async function hashSha256Hex(raw: string): Promise<string> {
    if (
        typeof window !== 'undefined' &&
        window.crypto &&
        window.crypto.subtle &&
        typeof window.crypto.subtle.digest === 'function'
    ) {
        try {
            const bytes = new TextEncoder().encode(raw);
            const digest = await window.crypto.subtle.digest('SHA-256', bytes);

            return Array.from(new Uint8Array(digest), (b) =>
                b.toString(16).padStart(2, '0'),
            ).join('');
        } catch {
            return sha256Fallback(raw);
        }
    }

    return sha256Fallback(raw);
}

export async function getDeviceFingerprint(): Promise<DeviceFingerprintInfo> {
    if (cachedPromise) {
        return cachedPromise;
    }

    cachedPromise = (async () => {
        const salt = readOrCreateDeviceSalt();
        const timezone =
            typeof Intl !== 'undefined'
                ? Intl.DateTimeFormat().resolvedOptions().timeZone
                : 'UTC';

        const nav =
            typeof navigator !== 'undefined'
                ? (navigator as Navigator & { deviceMemory?: number })
                : null;
        const scr = typeof screen !== 'undefined' ? screen : null;

        const signals = [
            `salt:${salt}`,
            `ua:${nav?.userAgent ?? ''}`,
            `lang:${nav?.language ?? ''}`,
            `cores:${nav?.hardwareConcurrency ?? 0}`,
            `mem:${nav?.deviceMemory ?? 0}`,
            `screen:${scr ? `${scr.width}x${scr.height}x${scr.colorDepth}` : '0x0x0'}`,
            `tz:${timezone}`,
            `gl:${getWebGlRenderer()}`,
        ].join('|');

        const fingerprint = await hashSha256Hex(signals);

        return {
            fingerprint,
            label: detectDeviceLabel(),
        };
    })();

    return cachedPromise;
}
