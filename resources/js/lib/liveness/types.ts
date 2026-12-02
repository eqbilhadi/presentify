import type { LivenessMetaPayload } from '@/types';

export type LivenessChallengeType = 'blink' | 'turn_left' | 'turn_right';

export type LivenessEngineStatus =
    | 'idle'
    | 'calibrating'
    | 'challenge'
    | 'passed'
    | 'failed';

export type FaceAnalysisFrame = {
    faceCount: number;
    faceRatio: number;
    yawRatio: number;
    blinkScore: number;
    confidence: number;
    detector: 'mediapipe_landmarker';
};

export type LivenessChallengeDefinition = {
    type: LivenessChallengeType;
    label: string;
    instruction: string;
};

export type LivenessEngineSnapshot = {
    status: LivenessEngineStatus;
    faceCount: number;
    challenges: LivenessChallengeType[];
    currentStepIndex: number;
    currentChallenge: LivenessChallengeType | null;
    completedChallenges: LivenessChallengeType[];
    confidence: number;
    durationMs: number;
    message: string;
    result: LivenessMetaPayload | null;
};
