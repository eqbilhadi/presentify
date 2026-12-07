import jsQR from 'jsqr';
import {
    Camera,
    CheckCircle2,
    QrCode,
    RefreshCw,
    VideoOff,
} from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import InputError from '@/components/input-error';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';

type BarcodeDetectorResult = {
    rawValue?: string;
};

type BarcodeDetectorInstance = {
    detect: (source: ImageBitmapSource) => Promise<BarcodeDetectorResult[]>;
};

type BarcodeDetectorConstructor = new (options?: {
    formats?: string[];
}) => BarcodeDetectorInstance;

type KioskQrScannerProps = {
    value: string;
    onChange: (token: string) => void;
    disabled?: boolean;
    error?: string;
};

function getBarcodeDetectorConstructor(): BarcodeDetectorConstructor | null {
    if (typeof window === 'undefined') {
        return null;
    }

    const candidate = (
        window as unknown as {
            BarcodeDetector?: BarcodeDetectorConstructor;
        }
    ).BarcodeDetector;

    return typeof candidate === 'function' ? candidate : null;
}

export function KioskQrScanner({
    value,
    onChange,
    disabled = false,
    error,
}: KioskQrScannerProps) {
    const videoRef = useRef<HTMLVideoElement | null>(null);
    const canvasRef = useRef<HTMLCanvasElement | null>(null);
    const streamRef = useRef<MediaStream | null>(null);
    const scanTimerRef = useRef<number | null>(null);

    const [cameraState, setCameraState] = useState<
        'idle' | 'starting' | 'scanning' | 'error'
    >('idle');
    const [cameraError, setCameraError] = useState<string | null>(null);

    const stopScanner = useCallback(() => {
        if (scanTimerRef.current !== null && typeof window !== 'undefined') {
            window.clearInterval(scanTimerRef.current);
            scanTimerRef.current = null;
        }

        if (streamRef.current) {
            for (const track of streamRef.current.getTracks()) {
                track.stop();
            }
            streamRef.current = null;
        }

        if (videoRef.current) {
            videoRef.current.srcObject = null;
        }

        setCameraState('idle');
    }, []);

    useEffect(() => {
        return () => {
            stopScanner();
        };
    }, [stopScanner]);

    const decodeWithCanvasFallback = useCallback(
        (video: HTMLVideoElement): string | null => {
            const width = video.videoWidth;
            const height = video.videoHeight;
            if (width <= 0 || height <= 0) {
                return null;
            }

            let canvas = canvasRef.current;
            if (!canvas) {
                canvas = document.createElement('canvas');
                canvasRef.current = canvas;
            }

            if (canvas.width !== width || canvas.height !== height) {
                canvas.width = width;
                canvas.height = height;
            }

            const ctx = canvas.getContext('2d', { willReadFrequently: true });
            if (!ctx) {
                return null;
            }

            ctx.drawImage(video, 0, 0, width, height);
            const imageData = ctx.getImageData(0, 0, width, height);
            const decoded = jsQR(imageData.data, width, height, {
                inversionAttempts: 'attemptBoth',
            });

            return decoded?.data?.trim() || null;
        },
        [],
    );

    const startScanner = async () => {
        if (disabled || cameraState === 'starting') {
            return;
        }

        if (
            typeof navigator === 'undefined' ||
            !navigator.mediaDevices ||
            !navigator.mediaDevices.getUserMedia
        ) {
            setCameraState('error');
            setCameraError(
                'Browser ini tidak mendukung akses kamera. Tempel token QR secara manual di bawah.',
            );
            return;
        }

        setCameraState('starting');
        setCameraError(null);

        try {
            const stream = await navigator.mediaDevices.getUserMedia({
                video: {
                    facingMode: { ideal: 'environment' },
                    width: { ideal: 640 },
                    height: { ideal: 480 },
                },
                audio: false,
            });

            streamRef.current = stream;

            if (videoRef.current) {
                videoRef.current.srcObject = stream;
                await videoRef.current.play();
            }

            const Detector = getBarcodeDetectorConstructor();
            const nativeDetector = Detector
                ? new Detector({ formats: ['qr_code'] })
                : null;

            setCameraState('scanning');

            scanTimerRef.current = window.setInterval(() => {
                const video = videoRef.current;
                if (!video || video.readyState < 2) {
                    return;
                }

                if (nativeDetector) {
                    void nativeDetector
                        .detect(video)
                        .then((codes) => {
                            for (const item of codes) {
                                const raw = item.rawValue?.trim();
                                if (raw && raw.startsWith('PKR1.')) {
                                    onChange(raw);
                                    stopScanner();
                                    return;
                                }
                            }
                        })
                        .catch(() => {
                            const fallbackRaw = decodeWithCanvasFallback(video);
                            if (
                                fallbackRaw &&
                                fallbackRaw.startsWith('PKR1.')
                            ) {
                                onChange(fallbackRaw);
                                stopScanner();
                            }
                        });
                    return;
                }

                const decoded = decodeWithCanvasFallback(video);
                if (decoded && decoded.startsWith('PKR1.')) {
                    onChange(decoded);
                    stopScanner();
                }
            }, 300);
        } catch {
            stopScanner();
            setCameraState('error');
            setCameraError(
                'Izin kamera ditolak atau kamera sedang dipakai aplikasi lain.',
            );
        }
    };

    const hasToken = value.trim() !== '';

    return (
        <div className="space-y-3 rounded-lg border border-border bg-muted/30 p-3.5 sm:p-4">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="flex items-center gap-2">
                    <QrCode
                        className="size-4 shrink-0 text-primary"
                        aria-hidden="true"
                    />
                    <span className="text-sm font-medium text-foreground">
                        Pindai QR Kiosk
                    </span>
                </div>

                {hasToken ? (
                    <Badge
                        variant="outline"
                        className="border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300"
                    >
                        <CheckCircle2
                            className="mr-1 size-3.5"
                            aria-hidden="true"
                        />
                        QR Terbaca
                    </Badge>
                ) : (
                    <Badge variant="outline">Menunggu QR</Badge>
                )}
            </div>

            {cameraState === 'scanning' || cameraState === 'starting' ? (
                <div className="space-y-2.5">
                    <div className="relative mx-auto aspect-[4/3] w-full max-w-[260px] overflow-hidden rounded-lg border border-border bg-black">
                        <video
                            ref={videoRef}
                            playsInline
                            muted
                            className="h-full w-full object-cover"
                        />
                        {cameraState === 'starting' && (
                            <div className="absolute inset-0 flex items-center justify-center bg-background/80">
                                <Spinner className="size-5" />
                            </div>
                        )}
                    </div>
                    <Button
                        type="button"
                        variant="outline"
                        onClick={stopScanner}
                        className="min-h-11 w-full"
                    >
                        <VideoOff
                            className="mr-1.5 size-4"
                            aria-hidden="true"
                        />
                        Tutup Kamera Pemindai
                    </Button>
                </div>
            ) : (
                <div className="flex flex-wrap items-center gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        disabled={disabled}
                        onClick={() => void startScanner()}
                        className="min-h-11 flex-1"
                    >
                        <Camera className="mr-1.5 size-4" aria-hidden="true" />
                        {hasToken ? 'Pindai Ulang QR' : 'Buka Kamera Scan QR'}
                    </Button>
                    {hasToken && (
                        <Button
                            type="button"
                            variant="ghost"
                            disabled={disabled}
                            onClick={() => onChange('')}
                            className="min-h-11"
                        >
                            <RefreshCw
                                className="mr-1.5 size-4"
                                aria-hidden="true"
                            />
                            Reset
                        </Button>
                    )}
                </div>
            )}

            {cameraError && (
                <Alert variant="destructive">
                    <AlertDescription className="text-xs">
                        {cameraError}
                    </AlertDescription>
                </Alert>
            )}

            <div className="space-y-1.5">
                <Label htmlFor="kiosk_qr_token" className="text-xs">
                    Token QR Kiosk (Otomatis terisi saat scan, atau tempel
                    manual)
                </Label>
                <Input
                    id="kiosk_qr_token"
                    value={value}
                    onChange={(e) => onChange(e.target.value)}
                    placeholder="PKR1...."
                    disabled={disabled}
                    className="min-h-11 font-mono text-xs"
                />
                <InputError message={error} />
            </div>
        </div>
    );
}
