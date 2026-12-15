import { Link } from '@inertiajs/react';
import { Minus, TrendingDown, TrendingUp } from 'lucide-react';
import type { ComponentType, ReactNode } from 'react';
import { Skeleton } from '@/components/ui/skeleton';
import { cn } from '@/lib/utils';
import type { KpiTone, KpiTrend, KpiTrendDirection } from './types';

export type KpiCardProps = {
    label: string;
    value: string | number | null | undefined;
    suffix?: ReactNode;
    description?: ReactNode;
    trend?: KpiTrend | null;
    icon?: ComponentType<{ className?: string }>;
    tone?: KpiTone;
    href?: string;
    footer?: ReactNode;
    loading?: boolean;
    loadingLabel?: string;
    className?: string;
};

const PERCENT_FORMAT = new Intl.NumberFormat('id-ID', {
    minimumFractionDigits: 0,
    maximumFractionDigits: 1,
});

const NUMBER_FORMAT = new Intl.NumberFormat('id-ID');

function resolveTrendDirection(value: number): KpiTrendDirection {
    if (value > 0) {
        return 'up';
    }

    if (value < 0) {
        return 'down';
    }

    return 'flat';
}

function getTrendToneClass(
    direction: KpiTrendDirection,
    invertPolarity: boolean,
): string {
    if (direction === 'flat') {
        return 'text-muted-foreground';
    }

    const isFavorable =
        (direction === 'up' && !invertPolarity) ||
        (direction === 'down' && invertPolarity);

    return isFavorable
        ? 'text-emerald-700 dark:text-emerald-400'
        : 'text-rose-700 dark:text-rose-400';
}

function getValueToneClass(tone: KpiTone): string {
    switch (tone) {
        case 'success':
            return 'text-emerald-700 dark:text-emerald-400';
        case 'warning':
            return 'text-amber-700 dark:text-amber-400';
        case 'danger':
            return 'text-rose-700 dark:text-rose-400';
        default:
            return 'text-foreground';
    }
}

function formatTrendPercent(value: number): string {
    const prefix = value > 0 ? '+' : value < 0 ? '-' : '';
    return `${prefix}${PERCENT_FORMAT.format(Math.abs(value))}%`;
}

export function KpiCardSkeleton({
    className,
    label = 'Memuat metrik...',
}: {
    className?: string;
    label?: string;
}) {
    return (
        <div
            role="status"
            aria-busy="true"
            aria-label={label}
            className={cn(
                'rounded-lg border border-border bg-card p-4',
                className,
            )}
        >
            <div className="flex items-start justify-between gap-3">
                <Skeleton className="h-3.5 w-28" />
                <Skeleton className="size-7 rounded-md" />
            </div>
            <Skeleton className="mt-2.5 h-7 w-24" />
            <Skeleton className="mt-2 h-3.5 w-36" />
        </div>
    );
}

export function KpiCard({
    label,
    value,
    suffix,
    description,
    trend,
    icon: Icon,
    tone = 'default',
    href,
    footer,
    loading = false,
    loadingLabel,
    className,
}: KpiCardProps) {
    if (loading) {
        return (
            <KpiCardSkeleton
                className={className}
                label={loadingLabel ?? `Memuat ${label}`}
            />
        );
    }

    const formattedValue =
        value === null || value === undefined || value === ''
            ? '-'
            : typeof value === 'number'
              ? NUMBER_FORMAT.format(value)
              : value;

    const trendDirection = trend ? resolveTrendDirection(trend.value) : null;
    const trendToneClass =
        trend && trendDirection
            ? getTrendToneClass(trendDirection, Boolean(trend.invertPolarity))
            : null;

    const content = (
        <>
            <div className="flex items-start justify-between gap-3">
                <p className="text-xs font-medium text-muted-foreground">
                    {label}
                </p>
                {Icon ? (
                    <span className="inline-flex size-7 shrink-0 items-center justify-center rounded-md border border-border/70 bg-muted/40 text-muted-foreground">
                        <Icon className="size-3.5" aria-hidden="true" />
                    </span>
                ) : null}
            </div>

            <div className="mt-2 flex flex-wrap items-baseline gap-x-1.5 gap-y-0.5 tabular-nums">
                <p
                    className={cn(
                        'text-2xl font-semibold tracking-tight',
                        getValueToneClass(tone),
                    )}
                >
                    {formattedValue}
                </p>
                {suffix ? (
                    <span className="text-sm font-normal text-muted-foreground">
                        {suffix}
                    </span>
                ) : null}
            </div>

            {trend || description ? (
                <div className="mt-1.5 flex flex-wrap items-center gap-x-2 gap-y-1 text-xs">
                    {trend && trendDirection && trendToneClass ? (
                        <span
                            className={cn(
                                'inline-flex items-center gap-1 font-medium tabular-nums',
                                trendToneClass,
                            )}
                        >
                            {trendDirection === 'up' ? (
                                <TrendingUp
                                    className="size-3.5 shrink-0"
                                    aria-hidden="true"
                                />
                            ) : trendDirection === 'down' ? (
                                <TrendingDown
                                    className="size-3.5 shrink-0"
                                    aria-hidden="true"
                                />
                            ) : (
                                <Minus
                                    className="size-3.5 shrink-0"
                                    aria-hidden="true"
                                />
                            )}
                            <span>{formatTrendPercent(trend.value)}</span>
                            {trend.label ? (
                                <span className="font-normal text-muted-foreground">
                                    {trend.label}
                                </span>
                            ) : null}
                        </span>
                    ) : null}

                    {description ? (
                        <p className="text-muted-foreground">{description}</p>
                    ) : null}
                </div>
            ) : null}

            {footer ? (
                <div className="mt-3 border-t border-border/60 pt-2.5 text-xs text-muted-foreground">
                    {footer}
                </div>
            ) : null}
        </>
    );

    if (href) {
        return (
            <Link
                href={href}
                className={cn(
                    'block rounded-lg border border-border bg-card p-4 text-card-foreground transition-colors hover:bg-muted/35 focus-visible:ring-2 focus-visible:ring-ring focus-visible:outline-hidden',
                    className,
                )}
            >
                {content}
            </Link>
        );
    }

    return (
        <div
            className={cn(
                'rounded-lg border border-border bg-card p-4 text-card-foreground',
                className,
            )}
        >
            {content}
        </div>
    );
}
