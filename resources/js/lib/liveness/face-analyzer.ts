import {
    FaceLandmarker,
    FilesetResolver,
    type Classifications,
    type NormalizedLandmark,
} from '@mediapipe/tasks-vision';
import type { FaceAnalysisFrame } from './types';

const WASM_BASE_PATH = '/vendor/mediapipe/wasm';
const MODEL_ASSET_PATH = '/vendor/mediapipe/face_landmarker.task';

// Left and right eye landmark indices in MediaPipe's 478-point topology for EAR fallback.
const LEFT_EYE_INDICES = [33, 160, 158, 133, 153, 144] as const;
const RIGHT_EYE_INDICES = [362, 385, 387, 263, 373, 380] as const;

let sharedLandmarkerPromise: Promise<FaceLandmarker> | null = null;

async function createFaceLandmarker(): Promise<FaceLandmarker> {
    const fileset = await FilesetResolver.forVisionTasks(WASM_BASE_PATH);

    const buildOptions = (delegate: 'GPU' | 'CPU') => ({
        baseOptions: {
            modelAssetPath: MODEL_ASSET_PATH,
            delegate,
        },
        runningMode: 'VIDEO' as const,
        numFaces: 3,
        minFaceDetectionConfidence: 0.55,
        minFacePresenceConfidence: 0.55,
        minTrackingConfidence: 0.55,
        outputFaceBlendshapes: true,
        outputFacialTransformationMatrixes: false,
    });

    try {
        return await FaceLandmarker.createFromOptions(
            fileset,
            buildOptions('GPU'),
        );
    } catch {
        // Fall back to CPU WASM execution when WebGL delegate is unavailable.
        return await FaceLandmarker.createFromOptions(
            fileset,
            buildOptions('CPU'),
        );
    }
}

export function getSharedFaceLandmarker(): Promise<FaceLandmarker> {
    if (!sharedLandmarkerPromise) {
        sharedLandmarkerPromise = createFaceLandmarker().catch((err) => {
            sharedLandmarkerPromise = null;
            throw err;
        });
    }

    return sharedLandmarkerPromise;
}

function distance2d(a: NormalizedLandmark, b: NormalizedLandmark): number {
    return Math.hypot(a.x - b.x, a.y - b.y);
}

function eyeAspectRatio(
    landmarks: NormalizedLandmark[],
    indices: readonly [number, number, number, number, number, number],
): number {
    const [p1, p2, p3, p4, p5, p6] = indices.map((idx) => landmarks[idx]);
    if (!p1 || !p2 || !p3 || !p4 || !p5 || !p6) {
        return 0.3;
    }

    const vertical = distance2d(p2, p6) + distance2d(p3, p5);
    const horizontal = Math.max(0.001, 2 * distance2d(p1, p4));

    return vertical / horizontal;
}

function computeBlinkScore(
    landmarks: NormalizedLandmark[],
    blendshapes: Classifications | undefined,
): number {
    if (blendshapes && blendshapes.categories.length > 0) {
        let leftBlink = 0;
        let rightBlink = 0;

        for (const cat of blendshapes.categories) {
            if (cat.categoryName === 'eyeBlinkLeft') {
                leftBlink = cat.score;
            } else if (cat.categoryName === 'eyeBlinkRight') {
                rightBlink = cat.score;
            }
        }

        return (leftBlink + rightBlink) / 2;
    }

    const avgEar =
        (eyeAspectRatio(landmarks, LEFT_EYE_INDICES) +
            eyeAspectRatio(landmarks, RIGHT_EYE_INDICES)) /
        2;

    // Normalize EAR (~0.30 open -> 0.0, ~0.16 closed -> 1.0) when blendshapes are absent.
    return Math.max(0, Math.min(1, (0.28 - avgEar) / 0.12));
}

function computeFaceMetrics(landmarks: NormalizedLandmark[]): {
    faceRatio: number;
    yawRatio: number;
    centerOffset: number;
} {
    let minX = 1;
    let maxX = 0;
    let minY = 1;
    let maxY = 0;

    for (const lm of landmarks) {
        if (lm.x < minX) minX = lm.x;
        if (lm.x > maxX) maxX = lm.x;
        if (lm.y < minY) minY = lm.y;
        if (lm.y > maxY) maxY = lm.y;
    }

    const faceRatio = Math.max(0, (maxX - minX) * (maxY - minY));
    const centerX = (minX + maxX) / 2;
    const centerOffset = Math.abs(centerX - 0.5);

    const nose = landmarks[1];
    const leftEdge = landmarks[234];
    const rightEdge = landmarks[454];

    if (!nose || !leftEdge || !rightEdge) {
        return { faceRatio, yawRatio: 0, centerOffset };
    }

    const leftDist = Math.abs(nose.x - leftEdge.x);
    const rightDist = Math.abs(rightEdge.x - nose.x);
    const total = Math.max(0.001, leftDist + rightDist);

    // Positive yawRatio = nose shifted toward +x in raw video (left turn on mirrored preview).
    const yawRatio = (leftDist - rightDist) / total;

    return { faceRatio, yawRatio, centerOffset };
}

export class FaceFrameAnalyzer {
    private lastVideoTimestampMs = -1;

    async warmup(): Promise<void> {
        await getSharedFaceLandmarker();
    }

    async analyze(video: HTMLVideoElement): Promise<FaceAnalysisFrame> {
        if (
            video.readyState < HTMLMediaElement.HAVE_CURRENT_DATA ||
            video.videoWidth === 0 ||
            video.videoHeight === 0
        ) {
            return {
                faceCount: 0,
                faceRatio: 0,
                yawRatio: 0,
                blinkScore: 0,
                confidence: 0,
                detector: 'mediapipe_landmarker',
            };
        }

        const landmarker = await getSharedFaceLandmarker();
        const nowMs = Math.max(
            this.lastVideoTimestampMs + 1,
            Math.round(performance.now()),
        );
        this.lastVideoTimestampMs = nowMs;

        const result = landmarker.detectForVideo(video, nowMs);
        const faceCount = result.faceLandmarks.length;

        if (faceCount === 0) {
            return {
                faceCount: 0,
                faceRatio: 0,
                yawRatio: 0,
                blinkScore: 0,
                confidence: 0,
                detector: 'mediapipe_landmarker',
            };
        }

        const primaryLandmarks = result.faceLandmarks[0];
        const primaryBlendshapes = result.faceBlendshapes[0];
        const { faceRatio, yawRatio, centerOffset } =
            computeFaceMetrics(primaryLandmarks);
        const blinkScore = computeBlinkScore(
            primaryLandmarks,
            primaryBlendshapes,
        );

        const sizeScore = Math.min(1, faceRatio / 0.08);
        const centerScore = Math.max(0, 1 - centerOffset * 1.1);
        const confidence = Math.max(
            0.78,
            Math.min(0.98, 0.78 + sizeScore * 0.12 + centerScore * 0.08),
        );

        return {
            faceCount,
            faceRatio,
            yawRatio,
            blinkScore,
            confidence,
            detector: 'mediapipe_landmarker',
        };
    }
}
