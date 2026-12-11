import type { StoredAiPolicyDraft } from '@/types';

const STORAGE_KEY_PREFIX = 'presentify:ai_policy_draft:';
const DRAFT_TTL_MS = 15 * 60 * 1000;

export const AI_POLICY_DRAFT_READY_EVENT = 'presentify:ai-policy-draft-ready';

function buildStorageKey(tenantSlug: string): string {
    return `${STORAGE_KEY_PREFIX}${tenantSlug}`;
}

export function savePendingAiPolicyDraft(
    tenantSlug: string,
    payload: Omit<StoredAiPolicyDraft, 'createdAt'>,
): void {
    if (typeof window === 'undefined') {
        return;
    }

    const record: StoredAiPolicyDraft = {
        ...payload,
        createdAt: Date.now(),
    };

    try {
        window.sessionStorage.setItem(
            buildStorageKey(tenantSlug),
            JSON.stringify(record),
        );
        window.dispatchEvent(new CustomEvent(AI_POLICY_DRAFT_READY_EVENT));
    } catch {
        // Ignore storage quota errors in restricted browser modes.
    }
}

export function consumePendingAiPolicyDraft(
    tenantSlug: string,
): StoredAiPolicyDraft | null {
    if (typeof window === 'undefined') {
        return null;
    }

    const key = buildStorageKey(tenantSlug);

    try {
        const raw = window.sessionStorage.getItem(key);
        if (!raw) {
            return null;
        }

        window.sessionStorage.removeItem(key);

        const parsed = JSON.parse(raw) as Partial<StoredAiPolicyDraft>;
        if (
            !parsed ||
            typeof parsed !== 'object' ||
            !parsed.draft ||
            typeof parsed.createdAt !== 'number'
        ) {
            return null;
        }

        if (Date.now() - parsed.createdAt > DRAFT_TTL_MS) {
            return null;
        }

        return {
            instruction:
                typeof parsed.instruction === 'string'
                    ? parsed.instruction
                    : '',
            summary: typeof parsed.summary === 'string' ? parsed.summary : '',
            warnings: Array.isArray(parsed.warnings)
                ? parsed.warnings.filter(
                      (item): item is string => typeof item === 'string',
                  )
                : [],
            draft: parsed.draft,
            createdAt: parsed.createdAt,
        };
    } catch {
        return null;
    }
}
