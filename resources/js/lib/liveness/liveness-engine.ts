import { FaceFrameAnalyzer } from './face-analyzer';
import type {
    FaceAnalysisFrame,
    LivenessChallengeDefinition,
    LivenessChallengeType,
    LivenessEngineSnapshot,
} from './types';

export const CHALLENGE_DEFINITIONS: Record<
    LivenessChallengeType,
    LivenessChallengeDefinition
> = {
    blink: {
        type: 'blink',
        label: 'Kedip Mata',
        instruction: 'Kedipkan kedua mata Anda secara alami satu kali',
    },
    turn_left: {
        type: 'turn_left',
        label: 'Toleh Kiri',
        instruction: 'Tolehkan wajah sedikit ke kiri',
    },
    turn_right: {
        type: 'turn_right',
        label: 'Toleh Kanan',
        instruction: 'Tolehkan wajah sedikit ke kanan',
    },
};

const ALL_CHALLENGES: LivenessChallengeType[] = [
    'blink',
    'turn_left',
    'turn_right',
];

const SAMPLE_INTERVAL_MS = 90;
const CALIBRATION_FRAMES_REQUIRED = 4;
const SESSION_TIMEOUT_MS = 25000;
const MIN_FACE_RATIO = 0.025;
const BLINK_CLOSE_THRESHOLD = 0.34;
const BLINK_REOPEN_THRESHOLD = 0.23;
const HEAD_TURN_YAW_DELTA = 0.16;

function randomIndex(maxExclusive: number): number {
    if (typeof crypto !== 'undefined' && crypto.getRandomValues) {
        const array = new Uint32Array(1);
        crypto.getRandomValues(array);
        return array[0] % maxExclusive;
    }

    return Math.floor(Math.random() * maxExclusive);
}

export function createRandomChallenges(count = 2): LivenessChallengeType[] {
    const pool = [...ALL_CHALLENGES];
    for (let i = pool.length - 1; i > 0; i -= 1) {
        const j = randomIndex(i + 1);
        [pool[i], pool[j]] = [pool[j], pool[i]];
    }

    return pool.slice(0, Math.max(1, Math.min(pool.length, count)));
}

export class LivenessEngine {
    private readonly analyzer = new FaceFrameAnalyzer();
    private readonly challenges: LivenessChallengeType[];
    private readonly onUpdate: (snapshot: LivenessEngineSnapshot) => void;

    private timerId: number | null = null;
    private cancelled = false;
    private processingFrame = false;
    private startedAt = 0;

    private status: LivenessEngineSnapshot['status'] = 'idle';
    private currentStepIndex = 0;
    private completedChallenges: LivenessChallengeType[] = [];

    private calibrationYaws: number[] = [];
    private baselineYaw = 0;
    private blinkClosedDetected = false;
    private confidenceSamples: number[] = [];
    private lastFaceCount = 0;

    constructor(
        onUpdate: (snapshot: LivenessEngineSnapshot) => void,
        challenges?: LivenessChallengeType[],
    ) {
        this.onUpdate = onUpdate;
        this.challenges = challenges ?? createRandomChallenges(2);
    }

    start(videoElement: HTMLVideoElement): void {
        this.stop();

        this.cancelled = false;
        this.startedAt = 0;
        this.status = 'calibrating';
        this.currentStepIndex = 0;
        this.completedChallenges = [];
        this.calibrationYaws = [];
        this.baselineYaw = 0;
        this.blinkClosedDetected = false;
        this.confidenceSamples = [];
        this.lastFaceCount = 0;

        this.emit('Menyiapkan detektor wajah MediaPipe...');

        void this.analyzer
            .warmup()
            .then(() => {
                if (this.cancelled) {
                    return;
                }

                this.startedAt = Date.now();
                this.emit(
                    'Posisikan satu wajah menghadap kamera untuk kalibrasi...',
                );

                this.timerId = window.setInterval(() => {
                    void this.tick(videoElement);
                }, SAMPLE_INTERVAL_MS);
            })
            .catch(() => {
                if (this.cancelled) {
                    return;
                }

                this.status = 'failed';
                this.emit(
                    'Gagal memuat model deteksi wajah. Muat ulang halaman atau coba lagi.',
                );
            });
    }

    stop(): void {
        this.cancelled = true;
        if (this.timerId !== null) {
            window.clearInterval(this.timerId);
            this.timerId = null;
        }
        this.processingFrame = false;
    }

    private async tick(videoElement: HTMLVideoElement): Promise<void> {
        if (
            this.cancelled ||
            this.processingFrame ||
            this.status === 'passed' ||
            this.status === 'failed' ||
            this.status === 'idle'
        ) {
            return;
        }

        const elapsed = Date.now() - this.startedAt;
        if (elapsed > SESSION_TIMEOUT_MS) {
            this.status = 'failed';
            this.stop();
            this.emit(
                'Waktu verifikasi liveness habis. Ketuk Ulangi Liveness untuk mencoba lagi.',
            );
            return;
        }

        this.processingFrame = true;

        try {
            const frame = await this.analyzer.analyze(videoElement);
            if (this.cancelled) {
                return;
            }

            this.lastFaceCount = frame.faceCount;

            if (frame.faceCount === 0 || frame.faceRatio < MIN_FACE_RATIO) {
                this.emit(
                    'Wajah belum terdeteksi. Posisikan wajah Anda di tengah bingkai.',
                );
                return;
            }

            if (frame.faceCount > 1) {
                this.emit(
                    'Terdeteksi lebih dari satu wajah. Pastikan hanya wajah Anda di kamera.',
                );
                return;
            }

            this.confidenceSamples.push(frame.confidence);

            if (this.status === 'calibrating') {
                this.handleCalibration(frame);
                return;
            }

            if (this.status === 'challenge') {
                this.handleChallengeFrame(frame);
            }
        } finally {
            this.processingFrame = false;
        }
    }

    private handleCalibration(frame: FaceAnalysisFrame): void {
        // Require neutral forward pose during calibration so head turns start from center.
        if (Math.abs(frame.yawRatio) > 0.18) {
            this.calibrationYaws = [];
            this.emit(
                'Hadapkan wajah lurus ke depan kamera untuk kalibrasi...',
            );
            return;
        }

        this.calibrationYaws.push(frame.yawRatio);

        if (this.calibrationYaws.length < CALIBRATION_FRAMES_REQUIRED) {
            this.emit(
                `Mengkalibrasi wajah (${this.calibrationYaws.length}/${CALIBRATION_FRAMES_REQUIRED})...`,
            );
            return;
        }

        this.baselineYaw =
            this.calibrationYaws.reduce((acc, v) => acc + v, 0) /
            this.calibrationYaws.length;

        this.status = 'challenge';
        this.blinkClosedDetected = false;
        const active = this.challenges[this.currentStepIndex];
        this.emit(CHALLENGE_DEFINITIONS[active].instruction);
    }

    private handleChallengeFrame(frame: FaceAnalysisFrame): void {
        const active = this.challenges[this.currentStepIndex];
        if (!active) {
            return;
        }

        let challengePassed = false;

        if (active === 'blink') {
            if (!this.blinkClosedDetected) {
                if (frame.blinkScore >= BLINK_CLOSE_THRESHOLD) {
                    this.blinkClosedDetected = true;
                }
            } else if (frame.blinkScore <= BLINK_REOPEN_THRESHOLD) {
                challengePassed = true;
            }
        } else if (active === 'turn_left') {
            if (frame.yawRatio - this.baselineYaw >= HEAD_TURN_YAW_DELTA) {
                challengePassed = true;
            }
        } else if (active === 'turn_right') {
            if (this.baselineYaw - frame.yawRatio >= HEAD_TURN_YAW_DELTA) {
                challengePassed = true;
            }
        }

        if (!challengePassed) {
            this.emit(CHALLENGE_DEFINITIONS[active].instruction);
            return;
        }

        this.completedChallenges = [...this.completedChallenges, active];
        this.currentStepIndex += 1;
        this.blinkClosedDetected = false;

        if (this.currentStepIndex >= this.challenges.length) {
            const durationMs = Math.max(250, Date.now() - this.startedAt);
            const avgConfidence =
                this.confidenceSamples.length > 0
                    ? this.confidenceSamples.reduce((a, b) => a + b, 0) /
                      this.confidenceSamples.length
                    : 0.9;
            const confidence = Number(
                Math.max(0.75, Math.min(0.99, avgConfidence)).toFixed(2),
            );

            this.status = 'passed';
            this.stop();

            this.onUpdate({
                status: 'passed',
                faceCount: 1,
                challenges: [...this.challenges],
                currentStepIndex: this.currentStepIndex,
                currentChallenge: null,
                completedChallenges: [...this.completedChallenges],
                confidence,
                durationMs,
                message: `Verifikasi wajah lulus (${Math.round(confidence * 100)}%).`,
                result: {
                    passed: true,
                    confidence,
                    challenges: [...this.challenges],
                    duration_ms: durationMs,
                },
            });
            return;
        }

        const nextChallenge = this.challenges[this.currentStepIndex];
        this.emit(CHALLENGE_DEFINITIONS[nextChallenge].instruction);
    }

    private emit(message: string): void {
        const currentChallenge =
            this.status === 'challenge'
                ? (this.challenges[this.currentStepIndex] ?? null)
                : null;
        const durationMs =
            this.startedAt > 0 ? Math.max(0, Date.now() - this.startedAt) : 0;
        const avgConfidence =
            this.confidenceSamples.length > 0
                ? this.confidenceSamples.reduce((a, b) => a + b, 0) /
                  this.confidenceSamples.length
                : 0;

        this.onUpdate({
            status: this.status,
            faceCount: this.lastFaceCount,
            challenges: [...this.challenges],
            currentStepIndex: this.currentStepIndex,
            currentChallenge,
            completedChallenges: [...this.completedChallenges],
            confidence: Number(avgConfidence.toFixed(2)),
            durationMs,
            message,
            result: null,
        });
    }
}
