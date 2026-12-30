import { Head, router, useForm } from '@inertiajs/react';
import {
    Activity,
    Check,
    Copy,
    ExternalLink,
    KeyRound,
    Pencil,
    Plus,
    QrCode,
    ShieldOff,
} from 'lucide-react';
import { useState } from 'react';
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
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import {
    Select,
    SelectContent,
    SelectItem,
    SelectTrigger,
    SelectValue,
} from '@/components/ui/select';
import { Spinner } from '@/components/ui/spinner';
import { useTerminology } from '@/hooks/use-terminology';
import kioskRoutes from '@/routes/tenant/kiosk';

type KioskUnitOption = {
    id: number;
    name: string;
    code: string | null;
};

type KioskDeviceItem = {
    id: string;
    name: string;
    unit_id: number | null;
    unit: KioskUnitOption | null;
    rotation_seconds: number;
    is_active: boolean;
    is_paired: boolean;
    paired_at: string | null;
    last_heartbeat_at: string | null;
    heartbeat_status: 'online' | 'idle' | 'never';
    has_active_pairing_code: boolean;
    pairing_code_expires_at: string | null;
    created_at: string | null;
};

type IssuedPairingCode = {
    device_id: string;
    device_name: string;
    code: string;
    expires_at: string;
};

type Props = {
    devices: KioskDeviceItem[];
    summary: {
        total: number;
        active_paired: number;
        waiting_pair: number;
        revoked: number;
    };
    unitOptions: KioskUnitOption[];
    pairUrl: string;
    rotationBounds: {
        min: number;
        max: number;
        default: number;
    };
    issuedPairingCode: IssuedPairingCode | null;
};

function formatDateTime(iso: string | null): string {
    if (!iso) {
        return '-';
    }

    const date = new Date(iso);
    if (Number.isNaN(date.getTime())) {
        return '-';
    }

    return new Intl.DateTimeFormat('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
        hour12: false,
    }).format(date);
}

function formatPairingCodeDisplay(code: string): string {
    return `${code.slice(0, 3)} ${code.slice(3, 6)}`;
}

export default function KioskIndexPage({
    devices,
    summary,
    unitOptions,
    pairUrl,
    rotationBounds,
    issuedPairingCode,
}: Props) {
    const unitLabel = useTerminology('unit', 'Unit Kerja');

    const [createDialogOpen, setCreateDialogOpen] = useState<boolean>(false);
    const [editingDevice, setEditingDevice] = useState<KioskDeviceItem | null>(
        null,
    );
    const [revokingDevice, setRevokingDevice] =
        useState<KioskDeviceItem | null>(null);
    const [dismissedCodeKey, setDismissedCodeKey] = useState<string | null>(
        null,
    );
    const [copiedCode, setCopiedCode] = useState<boolean>(false);
    const [busyDeviceId, setBusyDeviceId] = useState<string | null>(null);

    const createForm = useForm<{
        name: string;
        unit_id: string;
        rotation_seconds: number;
    }>({
        name: '',
        unit_id: '__none__',
        rotation_seconds: rotationBounds.default,
    });

    const editForm = useForm<{
        name: string;
        unit_id: string;
        rotation_seconds: number;
    }>({
        name: '',
        unit_id: '__none__',
        rotation_seconds: rotationBounds.default,
    });

    const issuedCodeKey = issuedPairingCode
        ? `${issuedPairingCode.device_id}:${issuedPairingCode.code}`
        : null;
    const showPairingCodeDialog =
        issuedPairingCode !== null && dismissedCodeKey !== issuedCodeKey;

    const handleOpenEdit = (device: KioskDeviceItem) => {
        editForm.clearErrors();
        editForm.setData({
            name: device.name,
            unit_id:
                device.unit_id !== null ? String(device.unit_id) : '__none__',
            rotation_seconds: device.rotation_seconds,
        });
        setEditingDevice(device);
    };

    const handleCreateSubmit = (event: React.FormEvent) => {
        event.preventDefault();
        createForm.transform((data) => ({
            name: data.name,
            unit_id: data.unit_id !== '__none__' ? Number(data.unit_id) : null,
            rotation_seconds: Number(data.rotation_seconds),
        }));
        createForm.post(kioskRoutes.devices.store.url(), {
            preserveScroll: true,
            onSuccess: () => {
                createForm.reset();
                setCreateDialogOpen(false);
                setDismissedCodeKey(null);
            },
        });
    };

    const handleEditSubmit = (event: React.FormEvent) => {
        event.preventDefault();
        if (!editingDevice) {
            return;
        }

        editForm.transform((data) => ({
            name: data.name,
            unit_id: data.unit_id !== '__none__' ? Number(data.unit_id) : null,
            rotation_seconds: Number(data.rotation_seconds),
        }));
        editForm.patch(kioskRoutes.devices.update.url(editingDevice.id), {
            preserveScroll: true,
            onSuccess: () => {
                setEditingDevice(null);
            },
        });
    };

    const handleGenerateCode = (device: KioskDeviceItem) => {
        setBusyDeviceId(device.id);
        setDismissedCodeKey(null);
        router.post(
            kioskRoutes.devices.pairingCode.url(device.id),
            {},
            {
                preserveScroll: true,
                onFinish: () => setBusyDeviceId(null),
            },
        );
    };

    const handleConfirmRevoke = () => {
        if (!revokingDevice) {
            return;
        }

        const targetId = revokingDevice.id;
        setBusyDeviceId(targetId);
        router.post(
            kioskRoutes.devices.revoke.url(targetId),
            {},
            {
                preserveScroll: true,
                onSuccess: () => setRevokingDevice(null),
                onFinish: () => setBusyDeviceId(null),
            },
        );
    };

    const handleCopyCode = async (code: string) => {
        try {
            await navigator.clipboard.writeText(code);
            setCopiedCode(true);
            window.setTimeout(() => setCopiedCode(false), 2000);
        } catch {
            // Clipboard unavailable in non-focused context.
        }
    };

    return (
        <>
            <Head title="Mode Kiosk" />

            <div className="space-y-5 p-4 md:p-6">
                <header className="flex flex-col gap-4 border-b border-border pb-5 lg:flex-row lg:items-end lg:justify-between">
                    <div className="min-w-0 flex-1 space-y-1">
                        <div className="flex items-center gap-2">
                            <QrCode
                                className="size-5 shrink-0 text-primary"
                                aria-hidden="true"
                            />
                            <h1 className="truncate text-2xl font-semibold tracking-tight text-foreground">
                                Mode Kiosk
                            </h1>
                        </div>
                        <p className="text-sm text-muted-foreground">
                            Kelola perangkat anjungan lobi bersama, kode pairing
                            6 digit, dan interval rotasi QR TOTP dinamis.
                        </p>
                    </div>

                    <div className="flex shrink-0 flex-wrap items-center gap-2 lg:flex-nowrap lg:justify-end">
                        <Button
                            variant="outline"
                            size="sm"
                            asChild
                            className="min-h-11 whitespace-nowrap sm:min-h-9"
                        >
                            <a
                                href={pairUrl}
                                target="_blank"
                                rel="noopener noreferrer"
                            >
                                <ExternalLink
                                    className="mr-1.5 size-4"
                                    aria-hidden="true"
                                />
                                Buka Layar Anjungan
                            </a>
                        </Button>
                        <Button
                            type="button"
                            size="sm"
                            onClick={() => {
                                createForm.clearErrors();
                                setCreateDialogOpen(true);
                            }}
                            className="min-h-11 whitespace-nowrap sm:min-h-9"
                        >
                            <Plus
                                className="mr-1.5 size-4"
                                aria-hidden="true"
                            />
                            Tambah Perangkat
                        </Button>
                    </div>
                </header>

                <div className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                    <div className="rounded-lg border border-border bg-card p-4">
                        <p className="text-xs text-muted-foreground">
                            Total Perangkat
                        </p>
                        <p className="mt-1 text-2xl font-semibold text-foreground tabular-nums">
                            {summary.total}
                        </p>
                    </div>
                    <div className="rounded-lg border border-border bg-card p-4">
                        <p className="text-xs text-muted-foreground">
                            Aktif Terpasang
                        </p>
                        <p className="mt-1 text-2xl font-semibold text-emerald-700 tabular-nums dark:text-emerald-300">
                            {summary.active_paired}
                        </p>
                    </div>
                    <div className="rounded-lg border border-border bg-card p-4">
                        <p className="text-xs text-muted-foreground">
                            Menunggu Pairing
                        </p>
                        <p className="mt-1 text-2xl font-semibold text-amber-700 tabular-nums dark:text-amber-300">
                            {summary.waiting_pair}
                        </p>
                    </div>
                    <div className="rounded-lg border border-border bg-card p-4">
                        <p className="text-xs text-muted-foreground">
                            Akses Dicabut
                        </p>
                        <p className="mt-1 text-2xl font-semibold text-muted-foreground tabular-nums">
                            {summary.revoked}
                        </p>
                    </div>
                </div>

                <section className="rounded-lg border border-border bg-card">
                    <div className="flex flex-wrap items-center justify-between gap-2 border-b border-border px-5 py-4">
                        <div>
                            <h2 className="text-base font-semibold text-foreground">
                                Daftar Perangkat Anjungan
                            </h2>
                            <p className="text-xs text-muted-foreground">
                                Setiap perangkat kiosk memiliki token terbatas
                                hanya untuk tampilan QR dan pemindaian
                                bergantian.
                            </p>
                        </div>
                        <span className="text-xs text-muted-foreground tabular-nums">
                            {devices.length} perangkat
                        </span>
                    </div>

                    {devices.length === 0 ? (
                        <div className="px-5 py-12 text-center">
                            <QrCode
                                className="mx-auto size-8 text-muted-foreground"
                                aria-hidden="true"
                            />
                            <p className="mt-3 text-sm font-medium text-foreground">
                                Belum ada perangkat kiosk terdaftar
                            </p>
                            <p className="mx-auto mt-1 max-w-md text-xs text-muted-foreground">
                                Daftarkan perangkat anjungan lobi pertama untuk
                                menghasilkan kode pairing 6 digit dan
                                mengaktifkan QR dinamis.
                            </p>
                            <Button
                                type="button"
                                onClick={() => setCreateDialogOpen(true)}
                                className="mt-4 min-h-11"
                            >
                                <Plus
                                    className="mr-1.5 size-4"
                                    aria-hidden="true"
                                />
                                Tambah Perangkat Kiosk
                            </Button>
                        </div>
                    ) : (
                        <>
                            <div className="hidden overflow-x-auto md:block">
                                <table className="w-full text-left text-sm">
                                    <thead className="border-b border-border bg-muted/40 text-xs text-muted-foreground">
                                        <tr>
                                            <th className="px-4 py-3 font-medium">
                                                Perangkat & {unitLabel}
                                            </th>
                                            <th className="px-4 py-3 font-medium">
                                                Status
                                            </th>
                                            <th className="px-4 py-3 font-medium">
                                                Heartbeat
                                            </th>
                                            <th className="px-4 py-3 font-medium">
                                                Rotasi QR
                                            </th>
                                            <th className="px-4 py-3 text-right font-medium">
                                                Aksi
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-y divide-border">
                                        {devices.map((device) => {
                                            const isBusy =
                                                busyDeviceId === device.id;
                                            return (
                                                <tr
                                                    key={device.id}
                                                    className="hover:bg-muted/30"
                                                >
                                                    <td className="px-4 py-3.5">
                                                        <p className="font-medium text-foreground">
                                                            {device.name}
                                                        </p>
                                                        <p className="text-xs text-muted-foreground">
                                                            {device.unit
                                                                ? `${device.unit.name}${device.unit.code ? ` (${device.unit.code})` : ''}`
                                                                : 'Semua unit instansi'}
                                                        </p>
                                                    </td>
                                                    <td className="px-4 py-3.5">
                                                        {!device.is_active ? (
                                                            <Badge
                                                                variant="outline"
                                                                className="border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950/50 dark:text-rose-300"
                                                            >
                                                                Dicabut
                                                            </Badge>
                                                        ) : device.is_paired ? (
                                                            <Badge
                                                                variant="outline"
                                                                className="border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/50 dark:text-emerald-300"
                                                            >
                                                                Terpasang
                                                            </Badge>
                                                        ) : (
                                                            <Badge
                                                                variant="outline"
                                                                className="border-amber-200 bg-amber-50 text-amber-800 dark:border-amber-800 dark:bg-amber-950/50 dark:text-amber-300"
                                                            >
                                                                Menunggu Pairing
                                                            </Badge>
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3.5 text-xs tabular-nums">
                                                        <div className="flex items-center gap-1.5">
                                                            <Activity
                                                                className={
                                                                    device.heartbeat_status ===
                                                                    'online'
                                                                        ? 'size-3.5 text-emerald-600 dark:text-emerald-400'
                                                                        : 'size-3.5 text-muted-foreground'
                                                                }
                                                                aria-hidden="true"
                                                            />
                                                            <span className="font-medium text-foreground">
                                                                {device.heartbeat_status ===
                                                                'online'
                                                                    ? 'Online'
                                                                    : device.heartbeat_status ===
                                                                        'idle'
                                                                      ? 'Idle'
                                                                      : 'Belum aktif'}
                                                            </span>
                                                        </div>
                                                        <p className="mt-0.5 text-muted-foreground">
                                                            {formatDateTime(
                                                                device.last_heartbeat_at,
                                                            )}
                                                        </p>
                                                    </td>
                                                    <td className="px-4 py-3.5 text-sm font-medium text-foreground tabular-nums">
                                                        {
                                                            device.rotation_seconds
                                                        }{' '}
                                                        detik
                                                    </td>
                                                    <td className="px-4 py-3.5 text-right">
                                                        <div className="flex items-center justify-end gap-1.5">
                                                            {device.is_active && (
                                                                <Button
                                                                    type="button"
                                                                    size="sm"
                                                                    variant="outline"
                                                                    disabled={
                                                                        isBusy
                                                                    }
                                                                    onClick={() =>
                                                                        handleGenerateCode(
                                                                            device,
                                                                        )
                                                                    }
                                                                    className="min-h-9"
                                                                >
                                                                    {isBusy ? (
                                                                        <Spinner className="mr-1.5 size-3.5" />
                                                                    ) : (
                                                                        <KeyRound
                                                                            className="mr-1.5 size-3.5"
                                                                            aria-hidden="true"
                                                                        />
                                                                    )}
                                                                    Kode Pairing
                                                                </Button>
                                                            )}
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                variant="ghost"
                                                                disabled={
                                                                    isBusy
                                                                }
                                                                onClick={() =>
                                                                    handleOpenEdit(
                                                                        device,
                                                                    )
                                                                }
                                                                aria-label={`Ubah perangkat ${device.name}`}
                                                                className="min-h-9"
                                                            >
                                                                <Pencil
                                                                    className="size-3.5"
                                                                    aria-hidden="true"
                                                                />
                                                            </Button>
                                                            {device.is_active && (
                                                                <Button
                                                                    type="button"
                                                                    size="sm"
                                                                    variant="ghost"
                                                                    disabled={
                                                                        isBusy
                                                                    }
                                                                    onClick={() =>
                                                                        setRevokingDevice(
                                                                            device,
                                                                        )
                                                                    }
                                                                    aria-label={`Cabut akses ${device.name}`}
                                                                    className="min-h-9 text-destructive hover:text-destructive"
                                                                >
                                                                    <ShieldOff
                                                                        className="size-3.5"
                                                                        aria-hidden="true"
                                                                    />
                                                                </Button>
                                                            )}
                                                        </div>
                                                    </td>
                                                </tr>
                                            );
                                        })}
                                    </tbody>
                                </table>
                            </div>

                            <div className="divide-y divide-border md:hidden">
                                {devices.map((device) => {
                                    const isBusy = busyDeviceId === device.id;
                                    return (
                                        <div
                                            key={device.id}
                                            className="space-y-3 p-4"
                                        >
                                            <div className="flex items-start justify-between gap-2">
                                                <div>
                                                    <p className="text-sm font-semibold text-foreground">
                                                        {device.name}
                                                    </p>
                                                    <p className="text-xs text-muted-foreground">
                                                        {device.unit
                                                            ? device.unit.name
                                                            : 'Semua unit instansi'}
                                                    </p>
                                                </div>
                                                {!device.is_active ? (
                                                    <Badge variant="destructive">
                                                        Dicabut
                                                    </Badge>
                                                ) : device.is_paired ? (
                                                    <Badge variant="outline">
                                                        Terpasang
                                                    </Badge>
                                                ) : (
                                                    <Badge variant="secondary">
                                                        Menunggu Pairing
                                                    </Badge>
                                                )}
                                            </div>

                                            <div className="grid grid-cols-2 gap-2 text-xs tabular-nums">
                                                <div>
                                                    <span className="text-muted-foreground">
                                                        Rotasi QR:{' '}
                                                    </span>
                                                    <span className="font-medium text-foreground">
                                                        {
                                                            device.rotation_seconds
                                                        }{' '}
                                                        dtk
                                                    </span>
                                                </div>
                                                <div>
                                                    <span className="text-muted-foreground">
                                                        Heartbeat:{' '}
                                                    </span>
                                                    <span className="font-medium text-foreground">
                                                        {device.heartbeat_status ===
                                                        'online'
                                                            ? 'Online'
                                                            : device.heartbeat_status ===
                                                                'idle'
                                                              ? 'Idle'
                                                              : 'Belum aktif'}
                                                    </span>
                                                </div>
                                            </div>

                                            <div className="flex flex-wrap gap-2">
                                                {device.is_active && (
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="outline"
                                                        disabled={isBusy}
                                                        onClick={() =>
                                                            handleGenerateCode(
                                                                device,
                                                            )
                                                        }
                                                        className="min-h-11 flex-1"
                                                    >
                                                        <KeyRound
                                                            className="mr-1.5 size-3.5"
                                                            aria-hidden="true"
                                                        />
                                                        Kode Pairing
                                                    </Button>
                                                )}
                                                <Button
                                                    type="button"
                                                    size="sm"
                                                    variant="outline"
                                                    disabled={isBusy}
                                                    onClick={() =>
                                                        handleOpenEdit(device)
                                                    }
                                                    className="min-h-11"
                                                >
                                                    Edit
                                                </Button>
                                                {device.is_active && (
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="destructive"
                                                        disabled={isBusy}
                                                        onClick={() =>
                                                            setRevokingDevice(
                                                                device,
                                                            )
                                                        }
                                                        className="min-h-11"
                                                    >
                                                        Cabut
                                                    </Button>
                                                )}
                                            </div>
                                        </div>
                                    );
                                })}
                            </div>
                        </>
                    )}
                </section>
            </div>

            <Dialog open={createDialogOpen} onOpenChange={setCreateDialogOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Tambah Perangkat Kiosk</DialogTitle>
                        <DialogDescription>
                            Perangkat baru akan langsung mendapatkan kode
                            pairing 6 digit berbatas waktu 10 menit.
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={handleCreateSubmit} className="space-y-4">
                        <div className="space-y-2">
                            <Label htmlFor="kiosk-create-name">
                                Nama Perangkat
                            </Label>
                            <Input
                                id="kiosk-create-name"
                                value={createForm.data.name}
                                onChange={(e) =>
                                    createForm.setData('name', e.target.value)
                                }
                                placeholder="Contoh: Anjungan Lobi Utama"
                                required
                                className="min-h-11"
                            />
                            <InputError message={createForm.errors.name} />
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="kiosk-create-unit">
                                {unitLabel} (Opsional)
                            </Label>
                            <Select
                                value={createForm.data.unit_id}
                                onValueChange={(value) =>
                                    createForm.setData('unit_id', value)
                                }
                            >
                                <SelectTrigger
                                    id="kiosk-create-unit"
                                    className="min-h-11"
                                >
                                    <SelectValue placeholder="Pilih unit lokasi anjungan" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="__none__">
                                        Semua unit instansi
                                    </SelectItem>
                                    {unitOptions.map((unit) => (
                                        <SelectItem
                                            key={unit.id}
                                            value={String(unit.id)}
                                        >
                                            {unit.name}
                                            {unit.code ? ` (${unit.code})` : ''}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <InputError message={createForm.errors.unit_id} />
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="kiosk-create-rotation">
                                Interval Rotasi QR ({rotationBounds.min}-
                                {rotationBounds.max} detik)
                            </Label>
                            <Input
                                id="kiosk-create-rotation"
                                type="number"
                                min={rotationBounds.min}
                                max={rotationBounds.max}
                                value={createForm.data.rotation_seconds}
                                onChange={(e) =>
                                    createForm.setData(
                                        'rotation_seconds',
                                        Number(e.target.value),
                                    )
                                }
                                required
                                className="min-h-11 tabular-nums"
                            />
                            <InputError
                                message={createForm.errors.rotation_seconds}
                            />
                        </div>

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setCreateDialogOpen(false)}
                                className="min-h-11"
                            >
                                Batal
                            </Button>
                            <Button
                                type="submit"
                                disabled={createForm.processing}
                                className="min-h-11"
                            >
                                {createForm.processing && (
                                    <Spinner className="mr-2 size-4" />
                                )}
                                Simpan & Buat Kode
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={editingDevice !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setEditingDevice(null);
                    }
                }}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Edit Perangkat Kiosk</DialogTitle>
                        <DialogDescription>
                            Perbarui nama lokasi, unit kerja, atau interval
                            rotasi QR dinamis perangkat ini.
                        </DialogDescription>
                    </DialogHeader>

                    <form onSubmit={handleEditSubmit} className="space-y-4">
                        <div className="space-y-2">
                            <Label htmlFor="kiosk-edit-name">
                                Nama Perangkat
                            </Label>
                            <Input
                                id="kiosk-edit-name"
                                value={editForm.data.name}
                                onChange={(e) =>
                                    editForm.setData('name', e.target.value)
                                }
                                required
                                className="min-h-11"
                            />
                            <InputError message={editForm.errors.name} />
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="kiosk-edit-unit">
                                {unitLabel} (Opsional)
                            </Label>
                            <Select
                                value={editForm.data.unit_id}
                                onValueChange={(value) =>
                                    editForm.setData('unit_id', value)
                                }
                            >
                                <SelectTrigger
                                    id="kiosk-edit-unit"
                                    className="min-h-11"
                                >
                                    <SelectValue placeholder="Pilih unit lokasi anjungan" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="__none__">
                                        Semua unit instansi
                                    </SelectItem>
                                    {unitOptions.map((unit) => (
                                        <SelectItem
                                            key={unit.id}
                                            value={String(unit.id)}
                                        >
                                            {unit.name}
                                            {unit.code ? ` (${unit.code})` : ''}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                            <InputError message={editForm.errors.unit_id} />
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="kiosk-edit-rotation">
                                Interval Rotasi QR ({rotationBounds.min}-
                                {rotationBounds.max} detik)
                            </Label>
                            <Input
                                id="kiosk-edit-rotation"
                                type="number"
                                min={rotationBounds.min}
                                max={rotationBounds.max}
                                value={editForm.data.rotation_seconds}
                                onChange={(e) =>
                                    editForm.setData(
                                        'rotation_seconds',
                                        Number(e.target.value),
                                    )
                                }
                                required
                                className="min-h-11 tabular-nums"
                            />
                            <InputError
                                message={editForm.errors.rotation_seconds}
                            />
                        </div>

                        <DialogFooter>
                            <Button
                                type="button"
                                variant="outline"
                                onClick={() => setEditingDevice(null)}
                                className="min-h-11"
                            >
                                Batal
                            </Button>
                            <Button
                                type="submit"
                                disabled={editForm.processing}
                                className="min-h-11"
                            >
                                {editForm.processing && (
                                    <Spinner className="mr-2 size-4" />
                                )}
                                Simpan Perubahan
                            </Button>
                        </DialogFooter>
                    </form>
                </DialogContent>
            </Dialog>

            <Dialog
                open={showPairingCodeDialog}
                onOpenChange={(open) => {
                    if (!open && issuedCodeKey) {
                        setDismissedCodeKey(issuedCodeKey);
                    }
                }}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Kode Pairing 6 Digit</DialogTitle>
                        <DialogDescription>
                            Masukkan kode ini pada halaman anjungan untuk
                            menghubungkan{' '}
                            <span className="font-medium text-foreground">
                                {issuedPairingCode?.device_name}
                            </span>
                            .
                        </DialogDescription>
                    </DialogHeader>

                    {issuedPairingCode && (
                        <div className="space-y-4">
                            <div className="rounded-lg border border-border bg-muted/40 p-5 text-center">
                                <p className="font-mono text-3xl font-bold tracking-[0.25em] text-foreground tabular-nums">
                                    {formatPairingCodeDisplay(
                                        issuedPairingCode.code,
                                    )}
                                </p>
                                <p className="mt-2 text-xs text-muted-foreground tabular-nums">
                                    Berlaku hingga{' '}
                                    {formatDateTime(
                                        issuedPairingCode.expires_at,
                                    )}{' '}
                                    (1 kali pakai)
                                </p>
                            </div>

                            <div className="flex flex-wrap items-center gap-2">
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={() =>
                                        void handleCopyCode(
                                            issuedPairingCode.code,
                                        )
                                    }
                                    className="min-h-11 flex-1"
                                >
                                    {copiedCode ? (
                                        <Check
                                            className="mr-1.5 size-4 text-emerald-600"
                                            aria-hidden="true"
                                        />
                                    ) : (
                                        <Copy
                                            className="mr-1.5 size-4"
                                            aria-hidden="true"
                                        />
                                    )}
                                    {copiedCode ? 'Kode Disalin' : 'Salin Kode'}
                                </Button>
                                <Button asChild className="min-h-11 flex-1">
                                    <a
                                        href={pairUrl}
                                        target="_blank"
                                        rel="noopener noreferrer"
                                    >
                                        <ExternalLink
                                            className="mr-1.5 size-4"
                                            aria-hidden="true"
                                        />
                                        Buka /kiosk/pair
                                    </a>
                                </Button>
                            </div>
                        </div>
                    )}
                </DialogContent>
            </Dialog>

            <Dialog
                open={revokingDevice !== null}
                onOpenChange={(open) => {
                    if (!open) {
                        setRevokingDevice(null);
                    }
                }}
            >
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Cabut Akses Perangkat Kiosk?</DialogTitle>
                        <DialogDescription>
                            Token anjungan untuk{' '}
                            <span className="font-medium text-foreground">
                                {revokingDevice?.name}
                            </span>{' '}
                            akan langsung dinonaktifkan dan perangkat tidak lagi
                            bisa menampilkan QR atau mencatat presensi.
                        </DialogDescription>
                    </DialogHeader>
                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => setRevokingDevice(null)}
                            className="min-h-11"
                        >
                            Batal
                        </Button>
                        <Button
                            type="button"
                            variant="destructive"
                            disabled={
                                revokingDevice !== null &&
                                busyDeviceId === revokingDevice.id
                            }
                            onClick={handleConfirmRevoke}
                            className="min-h-11"
                        >
                            Cabut Akses Sekarang
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </>
    );
}
