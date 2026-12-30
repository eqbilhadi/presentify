import { usePage } from '@inertiajs/react';
import { Calendar, MessageSquareText, RefreshCw } from 'lucide-react';
import type { ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { usePermission } from '@/hooks/use-permission';
import { openAiCommandBar } from '@/lib/ai-command-bar';
import { cn } from '@/lib/utils';
import type { TenancyState } from '@/types';
import type { DashboardDateRangeOption } from './types';

export type DashboardHeaderProps = {
    title: string;
    description?: string;
    meta?: ReactNode;
    dateRange?: string;
    dateRangeOptions?: ReadonlyArray<DashboardDateRangeOption>;
    onDateRangeChange?: (value: string) => void;
    dateRangeLabel?: string;
    showAskAi?: boolean;
    askAiLabel?: string;
    askAiPrompt?: string;
    onAskAi?: () => void;
    onRefresh?: () => void;
    refreshLabel?: string;
    isRefreshing?: boolean;
    actions?: ReactNode;
    className?: string;
};

export function DashboardHeader({
    title,
    description,
    meta,
    dateRange,
    dateRangeOptions,
    onDateRangeChange,
    dateRangeLabel = 'Pilih rentang waktu dashboard',
    showAskAi = false,
    askAiLabel = 'Tanya AI',
    askAiPrompt,
    onAskAi,
    onRefresh,
    refreshLabel = 'Refresh Data',
    isRefreshing = false,
    actions,
    className,
}: DashboardHeaderProps) {
    const { props } = usePage<{ tenancy?: TenancyState }>();
    const { can } = usePermission();

    const canTriggerTenantAi =
        Boolean(props.tenancy?.current) && can('ai.command_bar.use');
    const shouldRenderAskAi =
        Boolean(onAskAi) || (showAskAi && canTriggerTenantAi);
    const showDateRange =
        Boolean(dateRangeOptions?.length) && Boolean(onDateRangeChange);

    function handleAskAiClick(): void {
        if (onAskAi) {
            onAskAi();
            return;
        }

        openAiCommandBar({
            tab: 'query',
            prompt: askAiPrompt,
        });
    }

    const hasUtilityActions = Boolean(onRefresh) || shouldRenderAskAi;
    const hasSecondaryBar = showDateRange || Boolean(actions);

    return (
        <header
            className={cn(
                'flex flex-col gap-3.5 border-b border-border pb-5',
                className,
            )}
        >
            <div className="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                <div className="min-w-0 flex-1 space-y-1">
                    <h1 className="text-2xl font-semibold tracking-tight text-foreground">
                        {title}
                    </h1>
                    {description ? (
                        <p className="max-w-3xl text-sm text-muted-foreground">
                            {description}
                        </p>
                    ) : null}
                    {meta ? (
                        <div className="pt-0.5 text-xs text-muted-foreground tabular-nums">
                            {meta}
                        </div>
                    ) : null}
                </div>

                {hasUtilityActions ? (
                    <div className="flex shrink-0 flex-wrap items-center gap-2 sm:flex-nowrap sm:justify-end">
                        {onRefresh ? (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={onRefresh}
                                disabled={isRefreshing}
                                aria-busy={isRefreshing}
                                aria-label="Muat ulang data dashboard"
                                className="min-h-11 whitespace-nowrap sm:min-h-9"
                            >
                                <RefreshCw
                                    className={cn(
                                        'size-3.5',
                                        isRefreshing &&
                                            'animate-spin motion-reduce:animate-none',
                                    )}
                                    aria-hidden="true"
                                />
                                <span className="ml-1.5">{refreshLabel}</span>
                            </Button>
                        ) : null}

                        {shouldRenderAskAi ? (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={handleAskAiClick}
                                className="min-h-11 whitespace-nowrap sm:min-h-9"
                            >
                                <MessageSquareText
                                    className="mr-1.5 size-3.5"
                                    aria-hidden="true"
                                />
                                {askAiLabel}
                            </Button>
                        ) : null}
                    </div>
                ) : null}
            </div>

            {hasSecondaryBar ? (
                <div className="flex flex-wrap items-center justify-between gap-2 border-t border-border/60 pt-3">
                    <div className="flex flex-wrap items-center gap-2">
                        {showDateRange && dateRangeOptions ? (
                            <Select
                                value={dateRange}
                                onValueChange={onDateRangeChange}
                            >
                                <SelectTrigger
                                    aria-label={dateRangeLabel}
                                    className="min-h-11 w-full min-w-[11rem] text-xs sm:min-h-9 sm:w-auto"
                                >
                                    <Calendar
                                        className="size-3.5 shrink-0 text-muted-foreground"
                                        aria-hidden="true"
                                    />
                                    <SelectValue placeholder="Pilih periode" />
                                </SelectTrigger>
                                <SelectContent align="start">
                                    {dateRangeOptions.map((option) => (
                                        <SelectItem
                                            key={option.value}
                                            value={option.value}
                                            className="text-xs"
                                        >
                                            {option.label}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        ) : null}
                    </div>

                    {actions ? (
                        <div className="flex flex-wrap items-center gap-2 sm:justify-end">
                            {actions}
                        </div>
                    ) : null}
                </div>
            ) : null}
        </header>
    );
}
