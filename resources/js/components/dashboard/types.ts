export type DashboardDateRangeOption = {
    value: string;
    label: string;
};

export type KpiTrendDirection = 'up' | 'down' | 'flat';

export type KpiTrend = {
    value: number;
    label?: string;
    /** Set true when a downward change is favorable, such as lateness or failed jobs. */
    invertPolarity?: boolean;
};

export type KpiTone = 'default' | 'success' | 'warning' | 'danger';
