import {
    AlertCircle,
    Camera,
    CheckCircle2,
    RefreshCw,
    RotateCcw,
    ShieldCheck,
    VideoOff,
} from 'lucide-react';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import InputError from '@/components/input-error';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import {
    CHALLENGE_DEFINITIONS,
    LivenessEngine,
    type LivenessEngineSnapshot,
} from '@/lib/liveness';
import type { LivenessMetaPayload } from '@/types';

type CameraState = 'idle' | 'starting' | 'streaming' | 'captured' | 'error';

type Props = {
    capturedFile: File | null;
    onCapture: (file: File | null) => void;
    required?: boolean;
    disabled?: boolean;
    captureBlocked?: boolean;
    livenessRequired?: boolean;
    livenessMeta?: LivenessMetaPayload | null;
    onLivenessChange?: (meta: LivenessMetaPayload | null) => void;
    livenessError?: string;
    error?: string;
    helperText?: string;
    livenessSlot?: React.ReactNode;
    onStreamChange?: (
        videoElement: HTMLVideoElement | null,
        active: boolean,
    ) => void;
};

const MAX_CAPTURE_DIMENSION = 960;

function formatFileSizeKb(bytes: number): string {
    return `${(bytes / 1024).toFixed(1)} KB`;
}

function resolveCameraErrorMessage(err: unknown): string {
    if (typeof window !== 'undefined' && !window.isSecureContext) {
        return 'Akses kamera memerlukan koneksi HTTPS atau localhost.';
    }

    if (err instanceof DOMException) {
        if (
            err.name === 'NotAllowedError' ||
            err.name === 'PermissionDeniedError'
        ) {
            return 'Izin kamera ditolak oleh browser. Aktifkan izin kamera pada pengaturan situs lalu coba lagi.';
        }
        if (
            err.name === 'NotFoundError' ||
            err.name === 'DevicesNotFoundError'
        ) {
            return 'Perangkat kamera tidak ditemukan pada perangkat ini.';
        }
        if (err.name === 'NotReadableError' || err.name === 'TrackStartError') {
            return 'Kamera sedang digunakan oleh aplikasi lain. Tutup aplikasi tersebut lalu coba lagi.';
        }
    }

    return 'Kamera gagal diaktifkan. Periksa perangkat dan izin browser Anda.';
}

async function canvasToCompressedFile(
    canvas: HTMLCanvasElement,
): Promise<File> {
    const encode = (mime: string, quality: number): Promise<Blob | null> =>
        new Promise((resolve) => {
            canvas.toBlob((blob) => resolve(blob), mime, quality);
        });

    let blob = await encode('image/webp', 0.82);
    let extension = 'webp';

    if (blob === null || blob.type !== 'image/webp') {
        blob = await encode('image/jpeg', 0.85);
        extension = 'jpg';
    }

    if (blob === null) {
        throw new Error('Gagal mengompresi foto kamera.');
    }

    return new File([blob], `selfie-${Date.now()}.${extension}`, {
        type: blob.type || `image/${extension === 'jpg' ? 'jpeg' : 'webp'}`,
    });
}

export function CameraCapture({
    capturedFile,
    onCapture,
    required = false,
    disabled = false,
    captureBlocked = false,
    livenessRequired = false,
    livenessMeta = null,
    onLivenessChange,
    livenessError,
    error,
    helperText,
    livenessSlot,
    onStreamChange,
}: Props) {
    const videoRef = useRef<HTMLVideoElement | null>(null);
    const streamRef = useRef<MediaStream | null>(null);
    const livenessEngineRef = useRef<LivenessEngine | null>(null);
    const onLivenessChangeRef = useRef(onLivenessChange);
    const onStreamChangeRef = useRef(onStreamChange);

    useEffect(() => {
        onLivenessChangeRef.current = onLivenessChange;
    }, [onLivenessChange]);

    useEffect(() => {
        onStreamChangeRef.current = onStreamChange;
    }, [onStreamChange]);

    const [cameraState, setCameraState] = useState<CameraState>(
        capturedFile ? 'captured' : 'idle',
    );
    const [cameraError, setCameraError] = useState<string | null>(null);
    const [capturing, setCapturing] = useState(false);
    const [livenessSnapshot, setLivenessSnapshot] =
        useState<LivenessEngineSnapshot | null>(null);

    const stopLiveness = useCallback((resetMeta: boolean) => {
        if (livenessEngineRef.current) {
            livenessEngineRef.current.stop();
            livenessEngineRef.current = null;
        }
        setLivenessSnapshot(null);
        if (resetMeta) {
            onLivenessChangeRef.current?.(null);
        }
    }, []);

    const startLiveness = useCallback(
        (video: HTMLVideoElement) => {
            if (!livenessRequired) {
                return;
            }

            stopLiveness(false);
            const engine = new LivenessEngine((snapshot) => {
                setLivenessSnapshot(snapshot);
                if (snapshot.result) {
                    onLivenessChangeRef.current?.(snapshot.result);
                }
            });
            livenessEngineRef.current = engine;
            engine.start(video);
        },
        [livenessRequired, stopLiveness],
    );

    const previewUrl = useMemo(() => {
        if (!capturedFile) {
            return null;
        }

        return URL.createObjectURL(capturedFile);
    }, [capturedFile]);

    useEffect(() => {
        return () => {
            if (previewUrl) {
                URL.revokeObjectURL(previewUrl);
            }
        };
    }, [previewUrl]);

    const stopStream = useCallback(
        (resetLivenessMeta = true) => {
            stopLiveness(resetLivenessMeta);

            if (streamRef.current) {
                for (const track of streamRef.current.getTracks()) {
                    track.onended = null;
                    track.stop();
                }
                streamRef.current = null;
            }

            if (videoRef.current) {
                videoRef.current.srcObject = null;
            }

            onStreamChangeRef.current?.(null, false);
        },
        [stopLiveness],
    );

    useEffect(() => {
        return () => {
            if (livenessEngineRef.current) {
                livenessEngineRef.current.stop();
                livenessEngineRef.current = null;
            }
            if (streamRef.current) {
                for (const track of streamRef.current.getTracks()) {
                    track.onended = null;
                    track.stop();
                }
                streamRef.current = null;
            }
        };
    }, []);

    useEffect(() => {
        if (disabled) {
            stopStream(false);
            setCameraState(capturedFile ? 'captured' : 'idle');
        }
    }, [disabled, capturedFile, stopStream]);

    useEffect(() => {
        if (!capturedFile && cameraState === 'captured') {
            setCameraState('idle');
        }
    }, [capturedFile, cameraState]);

    const attachStreamToVideo = useCallback(
        async (stream: MediaStream) => {
            const video = videoRef.current;
            if (!video) {
                return;
            }

            const [videoTrack] = stream.getVideoTracks();
            if (videoTrack) {
                videoTrack.onended = () => {
                    stopStream(true);
                    setCameraError(
                        'Koneksi kamera terputus. Tekan Coba Aktifkan Ulang untuk menyalakan kamera kembali.',
                    );
                    setCameraState('error');
                };
            }

            video.srcObject = stream;
            try {
                await video.play();
            } catch {
                // Autoplay with muted+playsInline may settle asynchronously on mobile browsers.
            }

            onStreamChangeRef.current?.(video, true);
            if (livenessRequired) {
                startLiveness(video);
            }
        },
        [livenessRequired, startLiveness, stopStream],
    );

    const startCamera = useCallback(async () => {
        if (disabled) {
            return;
        }

        if (
            typeof navigator === 'undefined' ||
            !navigator.mediaDevices ||
            typeof navigator.mediaDevices.getUserMedia !== 'function'
        ) {
            setCameraError(
                typeof window !== 'undefined' && !window.isSecureContext
                    ? 'Akses kamera memerlukan koneksi HTTPS atau localhost.'
                    : 'Browser ini tidak mendukung akses kamera WebRTC.',
            );
            setCameraState('error');
            return;
        }

        stopStream();
        setCameraError(null);
        setCameraState('starting');

        try {
            const stream = await navigator.mediaDevices.getUserMedia({
                video: {
                    facingMode: 'user',
                    width: { ideal: 960 },
                    height: { ideal: 720 },
                },
                audio: false,
            });

            streamRef.current = stream;
            setCameraState('streaming');
            await attachStreamToVideo(stream);
        } catch (err) {
            stopStream();
            setCameraError(resolveCameraErrorMessage(err));
            setCameraState('error');
        }
    }, [attachStreamToVideo, disabled, stopStream]);

    const handleCapturePhoto = async () => {
        const video = videoRef.current;
        if (!video || video.videoWidth === 0 || video.videoHeight === 0) {
            setCameraError(
                'Stream kamera belum siap. Tunggu sesaat lalu coba lagi.',
            );
            return;
        }

        setCapturing(true);
        setCameraError(null);

        try {
            const scale = Math.min(
                1,
                MAX_CAPTURE_DIMENSION /
                    Math.max(video.videoWidth, video.videoHeight),
            );
            const targetWidth = Math.max(
                1,
                Math.round(video.videoWidth * scale),
            );
            const targetHeight = Math.max(
                1,
                Math.round(video.videoHeight * scale),
            );

            const canvas = document.createElement('canvas');
            canvas.width = targetWidth;
            canvas.height = targetHeight;

            const context = canvas.getContext('2d');
            if (!context) {
                throw new Error('Kanvas browser tidak tersedia.');
            }

            context.drawImage(video, 0, 0, targetWidth, targetHeight);
            const file = await canvasToCompressedFile(canvas);

            stopStream(false);
            onCapture(file);
            setCameraState('captured');
        } catch {
            setCameraError(
                'Gagal menangkap gambar dari kamera. Silakan ulangi.',
            );
        } finally {
            setCapturing(false);
        }
    };

    const handleRetake = async () => {
        onCapture(null);
        onLivenessChange?.(null);
        await startCamera();
    };

    const isLivenessLocked =
        livenessRequired && !(livenessMeta && livenessMeta.passed);

    return (
        <div className="space-y-3">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <p className="text-sm font-medium text-foreground">
                        Swafoto Verifikasi
                        {required ? (
                            <span className="ml-1 text-destructive">*</span>
                        ) : (
                            <span className="ml-1 text-xs font-normal text-muted-foreground">
                                (Opsional)
                            </span>
                        )}
                    </p>
                    {helperText && (
                        <p className="text-xs text-muted-foreground">
                            {helperText}
                        </p>
                    )}
                </div>

                {capturedFile && (
                    <span className="rounded-md border border-border bg-muted px-2 py-0.5 text-xs font-medium text-foreground tabular-nums">
                        {formatFileSizeKb(capturedFile.size)}
                    </span>
                )}
            </div>

            <div className="relative mx-auto aspect-[4/3] w-full max-w-[340px] overflow-hidden rounded-lg border border-border bg-muted/40 sm:max-w-[340px]">
                <video
                    ref={videoRef}
                    width={480}
                    height={360}
                    autoPlay
                    playsInline
                    muted
                    className={
                        cameraState === 'streaming'
                            ? 'h-full w-full -scale-x-100 object-cover'
                            : 'hidden'
                    }
                />

                {cameraState === 'captured' && previewUrl && (
                    <img
                        src={previewUrl}
                        width={480}
                        height={360}
                        alt="Pratinjau swafoto presensi"
                        className="h-full w-full object-cover"
                    />
                )}

                {cameraState === 'idle' && (
                    <div className="flex h-full flex-col items-center justify-center gap-2 p-3 text-center sm:gap-2.5 sm:p-4">
                        <div className="flex size-9 items-center justify-center rounded-full border border-border bg-background sm:size-10">
                            <Camera
                                className="size-4 text-muted-foreground"
                                aria-hidden="true"
                            />
                        </div>
                        <div className="space-y-0.5">
                            <p className="text-sm font-medium text-foreground">
                                Kamera belum aktif
                            </p>
                            <p className="hidden max-w-xs text-xs text-muted-foreground sm:block">
                                Ambil swafoto terkompresi langsung dari browser.
                            </p>
                        </div>
                        <Button
                            type="button"
                            onClick={() => {
                                void startCamera();
                            }}
                            disabled={disabled}
                            className="min-h-11"
                        >
                            <Camera
                                className="mr-2 size-4"
                                aria-hidden="true"
                            />
                            Aktifkan Kamera
                        </Button>
                    </div>
                )}

                {cameraState === 'starting' && (
                    <div
                        className="flex h-full flex-col items-center justify-center gap-2 p-3 text-center sm:p-4"
                        aria-live="polite"
                    >
                        <Spinner className="size-5" />
                        <p className="text-xs text-muted-foreground sm:text-sm">
                            Meminta izin dan menyiapkan kamera...
                        </p>
                    </div>
                )}

                {cameraState === 'error' && (
                    <div className="flex h-full flex-col items-center justify-center gap-2 p-3 text-center sm:gap-2.5 sm:p-4">
                        <div className="flex size-9 items-center justify-center rounded-full border border-destructive/30 bg-destructive/10 sm:size-10">
                            <VideoOff
                                className="size-4 text-destructive sm:size-5"
                                aria-hidden="true"
                            />
                        </div>
                        <div className="space-y-0.5">
                            <p className="text-xs font-medium text-foreground sm:text-sm">
                                Kamera tidak tersedia
                            </p>
                            <p className="line-clamp-2 max-w-xs text-xs text-muted-foreground">
                                {cameraError}
                            </p>
                        </div>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => {
                                void startCamera();
                            }}
                            disabled={disabled}
                            className="min-h-11"
                        >
                            <RefreshCw
                                className="mr-2 size-4"
                                aria-hidden="true"
                            />
                            Coba Aktifkan Ulang
                        </Button>
                    </div>
                )}
            </div>

            {livenessRequired &&
                cameraState === 'streaming' &&
                livenessSnapshot && (
                    <div
                        className="rounded-lg border border-border bg-muted/30 p-3"
                        aria-live="polite"
                    >
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <div className="flex items-center gap-1.5 text-xs font-medium text-foreground">
                                {livenessSnapshot.status === 'passed' ? (
                                    <CheckCircle2
                                        className="size-4 shrink-0 text-emerald-600 dark:text-emerald-400"
                                        aria-hidden="true"
                                    />
                                ) : (
                                    <ShieldCheck
                                        className="size-4 shrink-0 text-primary"
                                        aria-hidden="true"
                                    />
                                )}
                                <span>Deteksi Liveness Browser</span>
                            </div>

                            <div className="flex flex-wrap items-center gap-1">
                                {livenessSnapshot.challenges.map(
                                    (challenge, idx) => {
                                        const done =
                                            livenessSnapshot.completedChallenges.includes(
                                                challenge,
                                            );
                                        const active =
                                            livenessSnapshot.status ===
                                                'challenge' &&
                                            livenessSnapshot.currentStepIndex ===
                                                idx;

                                        return (
                                            <Badge
                                                key={challenge}
                                                variant={
                                                    done
                                                        ? 'default'
                                                        : active
                                                          ? 'secondary'
                                                          : 'outline'
                                                }
                                                className="text-[11px]"
                                            >
                                                {idx + 1}.{' '}
                                                {
                                                    CHALLENGE_DEFINITIONS[
                                                        challenge
                                                    ].label
                                                }
                                            </Badge>
                                        );
                                    },
                                )}
                            </div>
                        </div>

                        <div className="mt-2 flex flex-wrap items-center justify-between gap-2">
                            <p
                                className={`text-xs ${
                                    livenessSnapshot.status === 'failed'
                                        ? 'text-destructive'
                                        : 'text-muted-foreground'
                                }`}
                            >
                                {livenessSnapshot.message}
                            </p>

                            {livenessSnapshot.status === 'failed' && (
                                <Button
                                    type="button"
                                    variant="outline"
                                    size="sm"
                                    onClick={() => {
                                        if (videoRef.current) {
                                            startLiveness(videoRef.current);
                                        }
                                    }}
                                    className="min-h-11"
                                >
                                    <RefreshCw
                                        className="mr-1.5 size-3.5"
                                        aria-hidden="true"
                                    />
                                    Ulangi Liveness
                                </Button>
                            )}
                        </div>
                    </div>
                )}

            {livenessRequired &&
                cameraState === 'captured' &&
                livenessMeta?.passed && (
                    <div className="flex items-center justify-between gap-2 rounded-lg border border-emerald-200 bg-emerald-50 px-3 py-2 text-xs text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300">
                        <span className="flex items-center gap-1.5 font-medium">
                            <CheckCircle2
                                className="size-4 shrink-0"
                                aria-hidden="true"
                            />
                            Liveness terverifikasi
                        </span>
                        <span className="tabular-nums">
                            Skor {Math.round(livenessMeta.confidence * 100)}% (
                            {livenessMeta.challenges.length} tantangan)
                        </span>
                    </div>
                )}

            {livenessSlot}

            {cameraError && cameraState !== 'error' && (
                <Alert variant="destructive">
                    <AlertCircle className="size-4" aria-hidden="true" />
                    <AlertDescription>{cameraError}</AlertDescription>
                </Alert>
            )}

            {cameraState === 'streaming' && (
                <div className="flex flex-wrap items-center gap-2">
                    <Button
                        type="button"
                        onClick={() => {
                            void handleCapturePhoto();
                        }}
                        disabled={
                            disabled ||
                            capturing ||
                            captureBlocked ||
                            isLivenessLocked
                        }
                        className="min-h-11 flex-1 sm:flex-initial"
                    >
                        {capturing ? (
                            <Spinner className="mr-2 size-4" />
                        ) : (
                            <Camera
                                className="mr-2 size-4"
                                aria-hidden="true"
                            />
                        )}
                        Ambil Swafoto
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => {
                            stopStream();
                            setCameraState('idle');
                        }}
                        disabled={disabled || capturing}
                        className="min-h-11"
                    >
                        Matikan Kamera
                    </Button>
                </div>
            )}

            {cameraState === 'captured' && (
                <div className="flex flex-wrap items-center gap-2">
                    <Button
                        type="button"
                        variant="outline"
                        onClick={() => {
                            void handleRetake();
                        }}
                        disabled={disabled}
                        className="min-h-11"
                    >
                        <RotateCcw className="mr-2 size-4" aria-hidden="true" />
                        Ulangi Foto
                    </Button>
                </div>
            )}

            <InputError message={error} />
            <InputError message={livenessError} />
        </div>
    );
}
