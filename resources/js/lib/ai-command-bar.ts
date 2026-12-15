export type AiCommandBarTab = 'query' | 'policy';

export type AiCommandBarOpenDetail = {
    tab?: AiCommandBarTab;
    prompt?: string;
};

export const AI_COMMAND_BAR_OPEN_EVENT = 'presentify:ai-command-bar:open';

export function openAiCommandBar(detail: AiCommandBarOpenDetail = {}): void {
    if (typeof window === 'undefined') {
        return;
    }

    window.dispatchEvent(
        new CustomEvent<AiCommandBarOpenDetail>(AI_COMMAND_BAR_OPEN_EVENT, {
            detail,
        }),
    );
}
