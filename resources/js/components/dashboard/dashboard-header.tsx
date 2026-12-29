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

    return (
        <header
            className={cn(
                'flex flex-col gap-4 border-b border-border pb-5 lg:flex-row lg:items-end lg:justify-between',
                className,
            )}
        >
            <div className="min-w-0 space-y-1">
                <h1 className="text-2xl font-semibold tracking-tight text-foreground">
                    {title}
                </h1>
                {description ? (
                    <p className="max-w-3xl text-sm text-muted-foreground">
                        {description}
                    </p>
                ) : null}
                {meta ? (
                    <div className="pt-1 text-xs text-muted-foreground tabular-nums">
                        {meta}
                    </div>
                ) : null}
            </div>

            {showDateRange || shouldRenderAskAi || onRefresh || actions ? (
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
                                    className="size-3.5 text-muted-foreground"
                                    aria-hidden="true"
                                />
                                <SelectValue placeholder="Pilih periode" />
                            </SelectTrigger>
                            <SelectContent align="end">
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

                    {onRefresh ? (
                        <Button
                            type="button"
                            variant="outline"
                            size="sm"
                            onClick={onRefresh}
                            disabled={isRefreshing}
                            aria-busy={isRefreshing}
                            aria-label="Muat ulang data dashboard"
                            className="min-h-11 sm:min-h-9"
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
                            className="min-h-11 sm:min-h-9"
                        >
                            <MessageSquareText
                                className="mr-1.5 size-3.5"
                                aria-hidden="true"
                            />
                            {askAiLabel}
                        </Button>
                    ) : null}

                    {actions}
                </div>
            ) : null}
        </header>
    );
}
