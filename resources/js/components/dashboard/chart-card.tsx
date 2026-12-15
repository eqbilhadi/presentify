import { AlertCircle, BarChart3, Calendar, RefreshCw } from 'lucide-react';
import type { ReactNode } from 'react';
import { Button } from '@/components/ui/button';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Skeleton } from '@/components/ui/skeleton';
import { cn } from '@/lib/utils';
import type { DashboardDateRangeOption } from './types';

export type ChartCardProps = {
    title: string;
    description?: string;
    children: ReactNode;
    dateRange?: string;
    dateRangeOptions?: ReadonlyArray<DashboardDateRangeOption>;
    onDateRangeChange?: (value: string) => void;
    dateRangeLabel?: string;
    actions?: ReactNode;
    footer?: ReactNode;
    isLoading?: boolean;
    loadingMessage?: string;
    isEmpty?: boolean;
    emptyTitle?: string;
    emptyDescription?: string;
    emptyAction?: ReactNode;
    error?: string | null;
    onRetry?: () => void;
    className?: string;
    contentClassName?: string;
};

export function ChartCard({
    title,
    description,
    children,
    dateRange,
    dateRangeOptions,
    onDateRangeChange,
    dateRangeLabel = 'Pilih rentang waktu grafik',
    actions,
    footer,
    isLoading = false,
    loadingMessage = 'Memuat data grafik...',
    isEmpty = false,
    emptyTitle = 'Belum ada data untuk ditampilkan',
    emptyDescription = 'Ubah rentang tanggal atau tunggu data aktivitas tercatat.',
    emptyAction,
    error = null,
    onRetry,
    className,
    contentClassName,
}: ChartCardProps) {
    const showDateRange =
        Boolean(dateRangeOptions?.length) && Boolean(onDateRangeChange);

    return (
        <section
            className={cn(
                'flex flex-col rounded-lg border border-border bg-card text-card-foreground',
                className,
            )}
        >
            <div className="flex flex-col gap-3 border-b border-border px-4 py-3.5 sm:flex-row sm:items-start sm:justify-between">
                <div className="min-w-0 space-y-0.5">
                    <h2 className="text-sm font-semibold tracking-tight text-foreground">
                        {title}
                    </h2>
                    {description ? (
                        <p className="text-xs text-muted-foreground">
                            {description}
                        </p>
                    ) : null}
                </div>

                {showDateRange || actions ? (
                    <div className="flex flex-wrap items-center gap-2 sm:shrink-0">
                        {showDateRange && dateRangeOptions ? (
                            <Select
                                value={dateRange}
                                onValueChange={onDateRangeChange}
                            >
                                <SelectTrigger
                                    size="sm"
                                    aria-label={dateRangeLabel}
                                    className="min-h-10 w-full min-w-[9.5rem] text-xs sm:min-h-8 sm:w-auto"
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
                        {actions}
                    </div>
                ) : null}
            </div>

            <div className={cn('min-w-0 flex-1 p-4', contentClassName)}>
                {isLoading ? (
                    <div
                        role="status"
                        aria-busy="true"
                        aria-label={loadingMessage}
                        className="flex min-h-[240px] flex-col justify-between gap-4"
                    >
                        <div className="flex items-center justify-between gap-3">
                            <span className="text-xs text-muted-foreground">
                                {loadingMessage}
                            </span>
                            <Skeleton className="h-3.5 w-20" />
                        </div>
                        <div className="grid flex-1 grid-cols-6 items-end gap-2 pt-4">
                            <Skeleton className="h-2/5 w-full" />
                            <Skeleton className="h-3/5 w-full" />
                            <Skeleton className="h-4/5 w-full" />
                            <Skeleton className="h-1/2 w-full" />
                            <Skeleton className="h-5/6 w-full" />
                            <Skeleton className="h-3/4 w-full" />
                        </div>
                        <div className="flex justify-between gap-2">
                            <Skeleton className="h-3 w-12" />
                            <Skeleton className="h-3 w-12" />
                            <Skeleton className="h-3 w-12" />
                            <Skeleton className="h-3 w-12" />
                        </div>
                    </div>
                ) : error ? (
                    <div
                        role="alert"
                        className="flex min-h-[240px] flex-col items-center justify-center gap-3 rounded-md border border-destructive/30 bg-destructive/5 px-4 py-8 text-center"
                    >
                        <AlertCircle
                            className="size-5 text-destructive"
                            aria-hidden="true"
                        />
                        <div className="max-w-md space-y-1">
                            <p className="text-sm font-medium text-foreground">
                                Gagal memuat visualisasi data
                            </p>
                            <p className="text-xs text-muted-foreground">
                                {error}
                            </p>
                        </div>
                        {onRetry ? (
                            <Button
                                type="button"
                                variant="outline"
                                size="sm"
                                onClick={onRetry}
                                className="min-h-10 sm:min-h-8"
                            >
                                <RefreshCw
                                    className="mr-1.5 size-3.5"
                                    aria-hidden="true"
                                />
                                Muat Ulang
                            </Button>
                        ) : null}
                    </div>
                ) : isEmpty ? (
                    <div className="flex min-h-[240px] flex-col items-center justify-center gap-2.5 rounded-md border border-dashed border-border bg-muted/20 px-4 py-8 text-center">
                        <span className="inline-flex size-9 items-center justify-center rounded-md border border-border bg-background text-muted-foreground">
                            <BarChart3 className="size-4" aria-hidden="true" />
                        </span>
                        <div className="max-w-sm space-y-1">
                            <p className="text-sm font-medium text-foreground">
                                {emptyTitle}
                            </p>
                            <p className="text-xs text-muted-foreground">
                                {emptyDescription}
                            </p>
                        </div>
                        {emptyAction ? (
                            <div className="mt-1">{emptyAction}</div>
                        ) : null}
                    </div>
                ) : (
                    children
                )}
            </div>

            {footer ? (
                <div className="border-t border-border/60 px-4 py-2.5 text-xs text-muted-foreground">
                    {footer}
                </div>
            ) : null}
        </section>
    );
}
