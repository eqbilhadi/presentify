import {
    AlertTriangle,
    CheckCircle2,
    Download,
    ExternalLink,
    FileCheck2,
    Paperclip,
} from 'lucide-react';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { attachment as leaveAttachmentRoute } from '@/routes/tenant/leave-requests';
import type { LeaveOcrDocumentType, LeaveOcrPayload } from '@/types';

export const OCR_DOCUMENT_TYPE_LABELS: Record<LeaveOcrDocumentType, string> = {
    sick_letter: 'Surat Dokter / Keterangan Sakit',
    official_travel_order: 'Surat Perintah Tugas (SPT)',
    leave_letter: 'Surat Pengajuan Cuti',
    permit_letter: 'Surat Keterangan Izin',
    other: 'Dokumen Pendukung',
};

type BadgeProps = {
    ocrPayload?: LeaveOcrPayload | null;
    hasAttachment?: boolean;
};

export function LeaveOcrStatusBadge({ ocrPayload, hasAttachment }: BadgeProps) {
    if (!hasAttachment && !ocrPayload) {
        return null;
    }

    if (ocrPayload?.status === 'completed' && ocrPayload.date_mismatch) {
        return (
            <Badge
                variant="outline"
                className="border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950/60 dark:text-rose-300"
            >
                <AlertTriangle className="mr-1 size-3" aria-hidden="true" />
                Tanggal Surat Tidak Cocok
            </Badge>
        );
    }

    if (ocrPayload?.status === 'completed') {
        return (
            <Badge
                variant="outline"
                className="border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300"
            >
                <CheckCircle2 className="mr-1 size-3" aria-hidden="true" />
                OCR Tervalidasi
            </Badge>
        );
    }

    if (ocrPayload?.status === 'failed') {
        return (
            <Badge
                variant="outline"
                className="border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/60 dark:text-amber-300"
            >
                OCR Belum Tersedia
            </Badge>
        );
    }

    return (
        <Badge
            variant="outline"
            className="border-border bg-muted text-muted-foreground"
        >
            <Paperclip className="mr-1 size-3" aria-hidden="true" />
            Ada Lampiran
        </Badge>
    );
}

type DetailsCardProps = {
    leaveRequestId: number;
    hasAttachment?: boolean;
    attachmentName?: string | null;
    ocrPayload?: LeaveOcrPayload | null;
};

export function LeaveOcrDetailsCard({
    leaveRequestId,
    hasAttachment,
    attachmentName,
    ocrPayload,
}: DetailsCardProps) {
    if (!hasAttachment && !ocrPayload) {
        return null;
    }

    const previewUrl = leaveAttachmentRoute.url(leaveRequestId, {
        query: { inline: 1 },
    });
    const downloadUrl = leaveAttachmentRoute.url(leaveRequestId);

    const extractedRange =
        ocrPayload?.extracted_start_date &&
        ocrPayload?.extracted_end_date &&
        ocrPayload.extracted_end_date !== ocrPayload.extracted_start_date
            ? `${ocrPayload.extracted_start_date} s.d. ${ocrPayload.extracted_end_date}`
            : (ocrPayload?.extracted_start_date ?? '-');

    const confidencePercent =
        typeof ocrPayload?.confidence === 'number'
            ? `${Math.round(ocrPayload.confidence * 100)}%`
            : '-';

    return (
        <div className="space-y-3 rounded-md border bg-card p-3.5 text-xs">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <div className="flex items-center gap-1.5 font-medium">
                    <FileCheck2
                        className="size-4 text-muted-foreground"
                        aria-hidden="true"
                    />
                    <span>Lampiran Surat &amp; Validasi OCR</span>
                </div>
                <LeaveOcrStatusBadge
                    ocrPayload={ocrPayload}
                    hasAttachment={hasAttachment}
                />
            </div>

            {ocrPayload?.status === 'completed' && ocrPayload.date_mismatch && (
                <Alert variant="destructive" className="py-2.5 text-xs">
                    <AlertTriangle className="size-4" aria-hidden="true" />
                    <AlertDescription>
                        {ocrPayload.date_mismatch_reason ??
                            'Tanggal yang terbaca pada surat tidak cocok dengan rentang tanggal pengajuan.'}
                    </AlertDescription>
                </Alert>
            )}

            {ocrPayload?.status === 'failed' && (
                <div className="rounded-md border border-amber-200 bg-amber-50 px-3 py-2 text-amber-900 dark:border-amber-800 dark:bg-amber-950/40 dark:text-amber-200">
                    Pemindaian OCR otomatis tidak dapat diselesaikan:{' '}
                    {ocrPayload.error ??
                        'Silakan periksa lampiran secara manual.'}
                </div>
            )}

            {ocrPayload?.status === 'completed' && (
                <div className="grid grid-cols-1 gap-2.5 rounded-md border bg-muted/20 p-3 sm:grid-cols-2">
                    <div>
                        <span className="text-muted-foreground">
                            Jenis Dokumen
                        </span>
                        <p className="mt-0.5 font-medium">
                            {ocrPayload.document_type
                                ? (OCR_DOCUMENT_TYPE_LABELS[
                                      ocrPayload.document_type
                                  ] ?? ocrPayload.document_type)
                                : '-'}
                        </p>
                    </div>
                    <div>
                        <span className="text-muted-foreground">
                            Nomor Surat
                        </span>
                        <p className="mt-0.5 font-medium tabular-nums">
                            {ocrPayload.document_number ?? '-'}
                        </p>
                    </div>
                    <div>
                        <span className="text-muted-foreground">Penerbit</span>
                        <p className="mt-0.5 font-medium">
                            {ocrPayload.issuer_name ?? '-'}
                        </p>
                    </div>
                    <div>
                        <span className="text-muted-foreground">
                            Tanggal pada Surat
                        </span>
                        <p className="mt-0.5 font-medium tabular-nums">
                            {extractedRange}
                        </p>
                    </div>
                    <div>
                        <span className="text-muted-foreground">
                            Nama di Dokumen
                        </span>
                        <p className="mt-0.5 font-medium">
                            {ocrPayload.patient_or_employee_name ?? '-'}
                        </p>
                    </div>
                    <div>
                        <span className="text-muted-foreground">
                            Keyakinan Ekstraksi
                        </span>
                        <p className="mt-0.5 font-medium tabular-nums">
                            {confidencePercent}
                            {ocrPayload.model_name
                                ? ` (${ocrPayload.model_name})`
                                : ''}
                        </p>
                    </div>
                </div>
            )}

            {hasAttachment && (
                <div className="flex flex-wrap items-center justify-between gap-2 border-t pt-2.5">
                    <span className="truncate text-muted-foreground">
                        {attachmentName ?? 'Lampiran surat'}
                    </span>
                    <div className="flex flex-wrap items-center gap-2">
                        <Button
                            asChild
                            type="button"
                            size="sm"
                            variant="outline"
                        >
                            <a
                                href={previewUrl}
                                target="_blank"
                                rel="noopener noreferrer"
                            >
                                <ExternalLink
                                    className="size-3.5"
                                    aria-hidden="true"
                                />
                                Pratinjau
                            </a>
                        </Button>
                        <Button
                            asChild
                            type="button"
                            size="sm"
                            variant="outline"
                        >
                            <a href={downloadUrl} download>
                                <Download
                                    className="size-3.5"
                                    aria-hidden="true"
                                />
                                Unduh Lampiran
                            </a>
                        </Button>
                    </div>
                </div>
            )}
        </div>
    );
}
