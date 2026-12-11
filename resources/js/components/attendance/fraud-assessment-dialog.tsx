import { useForm } from '@inertiajs/react';
import { CheckCircle2, ShieldAlert } from 'lucide-react';
import { useEffect, useState } from 'react';
import InputError from '@/components/input-error';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import { review as reviewFraudAssessmentRoute } from '@/routes/tenant/attendance/fraud-assessments';
import type {
    AttendanceReportRecord,
    FraudReviewStatus,
    FraudRiskLevel,
} from '@/types';

type Props = {
    record: AttendanceReportRecord | null;
    open: boolean;
    onOpenChange: (open: boolean) => void;
    canReview: boolean;
};

type ReviewFormState = {
    review_status: 'confirmed_fraud' | 'false_positive';
    review_notes: string;
};

export const FRAUD_RISK_LEVEL_META: Record<
    FraudRiskLevel,
    { label: string; className: string }
> = {
    low: {
        label: 'Rendah',
        className:
            'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300',
    },
    medium: {
        label: 'Sedang',
        className:
            'border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300',
    },
    high: {
        label: 'Tinggi',
        className:
            'border-orange-200 bg-orange-50 text-orange-800 dark:border-orange-800 dark:bg-orange-950/60 dark:text-orange-300',
    },
    critical: {
        label: 'Kritis',
        className:
            'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950/60 dark:text-rose-300',
    },
};

export const FRAUD_REVIEW_STATUS_META: Record<
    FraudReviewStatus,
    { label: string; shortLabel: string; className: string }
> = {
    pending: {
        label: 'Menunggu Tinjauan',
        shortLabel: 'Menunggu',
        className: 'border-border bg-muted text-muted-foreground',
    },
    confirmed_fraud: {
        label: 'Pelanggaran Terkonfirmasi',
        shortLabel: 'Pelanggaran',
        className:
            'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950/60 dark:text-rose-300',
    },
    false_positive: {
        label: 'False Positive',
        shortLabel: 'False Positive',
        className:
            'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300',
    },
};

function formatIsoDateTime(iso: string | null): string {
    if (!iso) {
        return '-';
    }

    const parsed = new Date(iso);
    if (Number.isNaN(parsed.getTime())) {
        return iso;
    }

    return parsed.toLocaleString('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
}

export function FraudAssessmentDialog({
    record,
    open,
    onOpenChange,
    canReview,
}: Props) {
    const assessment = record?.fraud_assessment ?? null;
    const [pendingDecision, setPendingDecision] = useState<
        'confirmed_fraud' | 'false_positive' | null
    >(null);

    const reviewForm = useForm<ReviewFormState>({
        review_status: 'confirmed_fraud',
        review_notes: '',
    });

    useEffect(() => {
        if (open && assessment) {
            reviewForm.clearErrors();
            reviewForm.setData({
                review_status:
                    assessment.review_status === 'false_positive'
                        ? 'false_positive'
                        : 'confirmed_fraud',
                review_notes: assessment.review_notes ?? '',
            });
            setPendingDecision(null);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, assessment?.id]);

    function submitDecision(status: 'confirmed_fraud' | 'false_positive') {
        if (!assessment || reviewForm.processing) {
            return;
        }

        setPendingDecision(status);
        reviewForm.transform((data) => ({
            review_status: status,
            review_notes:
                data.review_notes.trim() !== ''
                    ? data.review_notes.trim()
                    : null,
        }));

        reviewForm.post(
            reviewFraudAssessmentRoute.url({ assessment: assessment.id }),
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => {
                    setPendingDecision(null);
                    onOpenChange(false);
                },
                onError: () => {
                    setPendingDecision(null);
                },
            },
        );
    }

    if (!record || !assessment) {
        return null;
    }

    const riskMeta = FRAUD_RISK_LEVEL_META[assessment.risk_level];
    const reviewMeta = FRAUD_REVIEW_STATUS_META[assessment.review_status];
    const signals = assessment.signals ?? {};
    const mechanical = signals.mechanical_timing;
    const location = signals.location_anomalies;
    const liveness = signals.uniform_liveness;
    const vision = signals.vision;

    const signalRows = [
        {
            key: 'mechanical_timing',
            title: 'Pola Jam Mekanis',
            triggered: Boolean(mechanical?.triggered),
            score: Number(mechanical?.score ?? 0),
            summary:
                mechanical?.summary ??
                'Tidak ada catatan evaluasi pola jam check-in.',
            detail:
                typeof mechanical?.sample_size === 'number' &&
                mechanical.sample_size > 0
                    ? `Sampel: ${mechanical.sample_size} hari${
                          typeof mechanical.std_dev_seconds === 'number'
                              ? `, simpangan: ${mechanical.std_dev_seconds.toFixed(1)} dtk`
                              : ''
                      }`
                    : null,
        },
        {
            key: 'location_anomalies',
            title: 'Anomali Lokasi & Integritas',
            triggered: Boolean(location?.triggered),
            score: Number(location?.score ?? 0),
            summary:
                location?.summary ??
                'Tidak ditemukan anomali lokasi pada presensi ini.',
            detail:
                Array.isArray(location?.anomaly_types) &&
                location.anomaly_types.length > 0
                    ? `Jenis: ${location.anomaly_types.join(', ')}`
                    : null,
        },
        {
            key: 'uniform_liveness',
            title: 'Keseragaman Liveness',
            triggered: Boolean(liveness?.triggered),
            score: Number(liveness?.score ?? 0),
            summary:
                liveness?.summary ??
                'Tidak ada metadata liveness pada metode presensi ini.',
            detail:
                typeof liveness?.duration_ms === 'number'
                    ? `Durasi: ${liveness.duration_ms} ms${
                          typeof liveness.confidence === 'number'
                              ? `, kepercayaan: ${liveness.confidence.toFixed(2)}`
                              : ''
                      }`
                    : null,
        },
        {
            key: 'vision',
            title: 'Analisis Visual Swafoto',
            triggered: Boolean(vision?.triggered),
            score: Number(vision?.score ?? 0),
            summary:
                vision?.summary ??
                'Tidak ada swafoto untuk dianalisis secara visual.',
            detail:
                vision?.status === 'analyzed'
                    ? `Moire layar: ${Number(vision.screen_moire_score ?? 0).toFixed(0)}/100, kesesuaian latar: ${Number(vision.scene_mismatch_score ?? 0).toFixed(0)}/100`
                    : (vision?.error ?? null),
        },
    ];

    return (
        <Dialog
            open={open}
            onOpenChange={(nextOpen) => {
                if (!reviewForm.processing) {
                    onOpenChange(nextOpen);
                }
            }}
        >
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>Rincian Skor Risiko Presensi</DialogTitle>
                    <DialogDescription>
                        {record.member_name} ({record.unit_name}) pada tanggal{' '}
                        <span className="tabular-nums">
                            {record.attendance_date}
                        </span>
                        .
                    </DialogDescription>
                </DialogHeader>

                <div className="grid gap-3 rounded-lg border bg-muted/30 p-3 sm:grid-cols-3">
                    <div className="space-y-1">
                        <p className="text-[11px] font-medium text-muted-foreground">
                            Skor Risiko
                        </p>
                        <div className="flex items-center gap-2">
                            <span className="text-lg font-semibold tabular-nums">
                                {assessment.risk_score.toFixed(1)}
                                <span className="text-xs font-normal text-muted-foreground">
                                    {' '}
                                    / 100
                                </span>
                            </span>
                            <Badge
                                variant="outline"
                                className={riskMeta.className}
                            >
                                {riskMeta.label}
                            </Badge>
                        </div>
                    </div>

                    <div className="space-y-1">
                        <p className="text-[11px] font-medium text-muted-foreground">
                            Status Tinjauan
                        </p>
                        <div>
                            <Badge
                                variant="outline"
                                className={reviewMeta.className}
                            >
                                {reviewMeta.label}
                            </Badge>
                        </div>
                        {assessment.reviewed_by_name && (
                            <p className="text-[11px] text-muted-foreground tabular-nums">
                                Oleh {assessment.reviewed_by_name} (
                                {formatIsoDateTime(assessment.reviewed_at)})
                            </p>
                        )}
                    </div>

                    <div className="space-y-1">
                        <p className="text-[11px] font-medium text-muted-foreground">
                            Model & Waktu Analisis
                        </p>
                        <p className="truncate text-xs font-medium">
                            {assessment.model_name ?? 'heuristic-only'}
                        </p>
                        <p className="text-[11px] text-muted-foreground tabular-nums">
                            {formatIsoDateTime(assessment.analyzed_at)}
                        </p>
                    </div>
                </div>

                <div className="space-y-2">
                    <h3 className="text-xs font-semibold text-foreground">
                        Rincian Sinyal Deteksi
                    </h3>
                    <div className="divide-y rounded-lg border bg-card">
                        {signalRows.map((signal) => (
                            <div
                                key={signal.key}
                                className="flex flex-col gap-1 px-3.5 py-2.5 sm:flex-row sm:items-start sm:justify-between"
                            >
                                <div className="space-y-0.5">
                                    <div className="flex items-center gap-2">
                                        <span className="text-xs font-medium">
                                            {signal.title}
                                        </span>
                                        <Badge
                                            variant="outline"
                                            className={
                                                signal.triggered
                                                    ? 'border-amber-200 bg-amber-50 text-[10px] text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300'
                                                    : 'border-border bg-muted text-[10px] text-muted-foreground'
                                            }
                                        >
                                            {signal.triggered
                                                ? 'Terpicu'
                                                : 'Normal'}
                                        </Badge>
                                    </div>
                                    <p className="text-xs text-muted-foreground">
                                        {signal.summary}
                                    </p>
                                    {signal.detail && (
                                        <p className="text-[11px] text-muted-foreground/85 tabular-nums">
                                            {signal.detail}
                                        </p>
                                    )}
                                </div>
                                <span className="shrink-0 text-xs font-medium tabular-nums">
                                    +{signal.score.toFixed(1)} poin
                                </span>
                            </div>
                        ))}
                    </div>
                </div>

                {canReview ? (
                    <div className="space-y-3 border-t pt-4">
                        <div className="space-y-1.5">
                            <Label htmlFor="fraud-review-notes">
                                Catatan Tinjauan Admin (Opsional)
                            </Label>
                            <textarea
                                id="fraud-review-notes"
                                rows={3}
                                maxLength={1000}
                                value={reviewForm.data.review_notes}
                                onChange={(event) =>
                                    reviewForm.setData(
                                        'review_notes',
                                        event.target.value,
                                    )
                                }
                                placeholder="Tuliskan hasil verifikasi lapangan atau keterangan pendukung keputusan"
                                className="flex w-full rounded-md border border-input bg-transparent px-3 py-2 text-sm shadow-xs transition-[color,box-shadow] outline-none placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-[3px] focus-visible:ring-ring/50 disabled:cursor-not-allowed disabled:opacity-50"
                                disabled={reviewForm.processing}
                            />
                            <InputError
                                message={
                                    reviewForm.errors.review_notes ??
                                    reviewForm.errors.review_status
                                }
                            />
                        </div>

                        <DialogFooter className="gap-2 sm:justify-between">
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => onOpenChange(false)}
                                disabled={reviewForm.processing}
                            >
                                Tutup
                            </Button>
                            <div className="flex flex-wrap items-center justify-end gap-2">
                                <Button
                                    type="button"
                                    variant="outline"
                                    disabled={reviewForm.processing}
                                    onClick={() =>
                                        submitDecision('false_positive')
                                    }
                                    className="border-emerald-300 text-emerald-800 hover:bg-emerald-50 dark:border-emerald-800 dark:text-emerald-300 dark:hover:bg-emerald-950/60"
                                >
                                    {reviewForm.processing &&
                                    pendingDecision === 'false_positive' ? (
                                        <Spinner
                                            className="size-4"
                                            aria-hidden="true"
                                        />
                                    ) : (
                                        <CheckCircle2
                                            className="size-4"
                                            aria-hidden="true"
                                        />
                                    )}
                                    Tandai False Positive
                                </Button>
                                <Button
                                    type="button"
                                    variant="destructive"
                                    disabled={reviewForm.processing}
                                    onClick={() =>
                                        submitDecision('confirmed_fraud')
                                    }
                                >
                                    {reviewForm.processing &&
                                    pendingDecision === 'confirmed_fraud' ? (
                                        <Spinner
                                            className="size-4"
                                            aria-hidden="true"
                                        />
                                    ) : (
                                        <ShieldAlert
                                            className="size-4"
                                            aria-hidden="true"
                                        />
                                    )}
                                    Konfirmasi Pelanggaran
                                </Button>
                            </div>
                        </DialogFooter>
                    </div>
                ) : (
                    <DialogFooter className="border-t pt-4 sm:justify-between">
                        <p className="text-xs text-muted-foreground">
                            Tinjauan keputusan memerlukan izin{' '}
                            <code className="rounded bg-muted px-1 py-0.5 text-[11px]">
                                attendance.override
                            </code>
                            .
                        </p>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => onOpenChange(false)}
                        >
                            Tutup
                        </Button>
                    </DialogFooter>
                )}
            </DialogContent>
        </Dialog>
    );
}
