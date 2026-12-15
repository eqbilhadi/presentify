import { router, useForm } from '@inertiajs/react';
import {
    AlertTriangle,
    Building2,
    LogIn,
    Power,
    ShieldAlert,
    Trash2,
    UserPlus,
    Users,
} from 'lucide-react';
import { useEffect, useState } from 'react';
import InputError from '@/components/input-error';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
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
import {
    destroy as destroyTenantRoute,
    impersonate as impersonateTenantRoute,
    store as storeTenantRoute,
    toggleStatus as toggleTenantStatusRoute,
    update as updateTenantRoute,
} from '@/routes/central/tenants';
import {
    attach as attachTenantUserRoute,
    detach as detachTenantUserRoute,
} from '@/routes/central/tenants/users';
import type { CentralGlobalUserOption, CentralTenantItem } from '@/types';

type AdminMode = 'create' | 'existing' | 'none';
type TenantRoleOption = 'admin_tenant' | 'verifier' | 'member';

type CreateTenantFormState = {
    name: string;
    slug: string;
    contact_email: string;
    phone: string;
    tagline: string;
    website: string;
    address: string;
    admin_mode: AdminMode;
    admin_user_id: string;
    admin_name: string;
    admin_email: string;
    admin_password: string;
};

type UpdateTenantFormState = {
    name: string;
    contact_email: string;
    phone: string;
    tagline: string;
    website: string;
    address: string;
};

type AttachUserFormState = {
    user_id: string;
    role: TenantRoleOption;
};

function slugifyName(input: string): string {
    return input
        .toLowerCase()
        .replace(/[^a-z0-9\s-]+/g, '')
        .trim()
        .replace(/[\s_]+/g, '-')
        .replace(/-+/g, '-')
        .slice(0, 50);
}

function formatDateTime(iso: string | null): string {
    if (!iso) {
        return 'Belum pernah masuk';
    }

    const parsed = new Date(iso);
    if (Number.isNaN(parsed.getTime())) {
        return iso;
    }

    return new Intl.DateTimeFormat('id-ID', {
        day: '2-digit',
        month: 'short',
        year: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    }).format(parsed);
}

type CreateTenantDialogProps = {
    open: boolean;
    onOpenChange: (open: boolean) => void;
    baseDomain: string;
    availableUsers: CentralGlobalUserOption[];
};

export function CreateTenantDialog({
    open,
    onOpenChange,
    baseDomain,
    availableUsers,
}: CreateTenantDialogProps) {
    const [slugEditedManually, setSlugEditedManually] = useState(false);

    const form = useForm<CreateTenantFormState>({
        name: '',
        slug: '',
        contact_email: '',
        phone: '',
        tagline: '',
        website: '',
        address: '',
        admin_mode: 'create',
        admin_user_id: '',
        admin_name: '',
        admin_email: '',
        admin_password: '',
    });

    const handleOpenChange = (nextOpen: boolean) => {
        if (!nextOpen && !form.processing) {
            setSlugEditedManually(false);
            form.reset();
            form.clearErrors();
            onOpenChange(false);
        } else if (nextOpen) {
            onOpenChange(true);
        }
    };

    const handleNameChange = (value: string) => {
        form.setData((previous) => ({
            ...previous,
            name: value,
            slug: slugEditedManually ? previous.slug : slugifyName(value),
        }));
    };

    const handleSubmit = (event: React.FormEvent) => {
        event.preventDefault();
        if (form.processing) {
            return;
        }

        form.transform((data) => ({
            name: data.name,
            slug: data.slug,
            contact_email: data.contact_email.trim() || null,
            phone: data.phone.trim() || null,
            tagline: data.tagline.trim() || null,
            website: data.website.trim() || null,
            address: data.address.trim() || null,
            admin_mode: data.admin_mode,
            admin_user_id:
                data.admin_mode === 'existing' && data.admin_user_id !== ''
                    ? Number(data.admin_user_id)
                    : null,
            admin_name:
                data.admin_mode === 'create'
                    ? data.admin_name.trim() || null
                    : null,
            admin_email:
                data.admin_mode === 'create'
                    ? data.admin_email.trim() || null
                    : null,
            admin_password:
                data.admin_mode === 'create' ? data.admin_password : null,
        }));

        form.post(storeTenantRoute.url(), {
            preserveScroll: true,
            onSuccess: () => {
                setSlugEditedManually(false);
                form.reset();
                onOpenChange(false);
            },
        });
    };

    const errors = form.errors as Record<string, string | undefined>;

    return (
        <Dialog open={open} onOpenChange={handleOpenChange}>
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                <DialogHeader>
                    <DialogTitle>Tambah Instansi Baru</DialogTitle>
                    <DialogDescription>
                        Sistem akan menyiapkan database terisolasi, subdomain,
                        peran bawaan, dan menu standar instansi secara otomatis.
                    </DialogDescription>
                </DialogHeader>

                <form onSubmit={handleSubmit} className="space-y-5">
                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="space-y-2">
                            <Label htmlFor="tenant-create-name">
                                Nama Instansi
                            </Label>
                            <Input
                                id="tenant-create-name"
                                value={form.data.name}
                                onChange={(event) =>
                                    handleNameChange(event.target.value)
                                }
                                placeholder="Nama resmi instansi atau organisasi"
                                required
                                autoFocus
                            />
                            <InputError message={errors.name} />
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="tenant-create-slug">
                                Slug Subdomain
                            </Label>
                            <Input
                                id="tenant-create-slug"
                                value={form.data.slug}
                                onChange={(event) => {
                                    setSlugEditedManually(true);
                                    form.setData(
                                        'slug',
                                        event.target.value.toLowerCase(),
                                    );
                                }}
                                placeholder="contoh-instansi"
                                required
                                className="font-mono text-sm"
                            />
                            <p className="text-xs text-muted-foreground">
                                Alamat:{' '}
                                <span className="font-mono text-foreground">
                                    {form.data.slug || 'slug'}.{baseDomain}
                                </span>
                            </p>
                            <InputError message={errors.slug} />
                        </div>
                    </div>

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="space-y-2">
                            <Label htmlFor="tenant-create-email">
                                Email Kontak (Opsional)
                            </Label>
                            <Input
                                id="tenant-create-email"
                                type="email"
                                value={form.data.contact_email}
                                onChange={(event) =>
                                    form.setData(
                                        'contact_email',
                                        event.target.value,
                                    )
                                }
                                placeholder="email@domain.go.id"
                            />
                            <InputError message={errors.contact_email} />
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="tenant-create-phone">
                                Telepon (Opsional)
                            </Label>
                            <Input
                                id="tenant-create-phone"
                                value={form.data.phone}
                                onChange={(event) =>
                                    form.setData('phone', event.target.value)
                                }
                                placeholder="Nomor telepon kantor"
                            />
                            <InputError message={errors.phone} />
                        </div>
                    </div>

                    <div className="grid gap-4 sm:grid-cols-2">
                        <div className="space-y-2">
                            <Label htmlFor="tenant-create-tagline">
                                Tagline (Opsional)
                            </Label>
                            <Input
                                id="tenant-create-tagline"
                                value={form.data.tagline}
                                onChange={(event) =>
                                    form.setData('tagline', event.target.value)
                                }
                                placeholder="Keterangan singkat instansi"
                            />
                            <InputError message={errors.tagline} />
                        </div>

                        <div className="space-y-2">
                            <Label htmlFor="tenant-create-website">
                                Situs Web (Opsional)
                            </Label>
                            <Input
                                id="tenant-create-website"
                                type="url"
                                value={form.data.website}
                                onChange={(event) =>
                                    form.setData('website', event.target.value)
                                }
                                placeholder="https://instansi.go.id"
                            />
                            <InputError message={errors.website} />
                        </div>
                    </div>

                    <div className="space-y-3 rounded-lg border border-border bg-muted/20 p-4">
                        <div className="space-y-1">
                            <h3 className="text-sm font-medium text-foreground">
                                Admin Tenant Pertama
                            </h3>
                            <p className="text-xs text-muted-foreground">
                                Tentukan akun yang langsung diberi peran
                                admin_tenant setelah database selesai dibuat.
                            </p>
                        </div>

                        <div
                            role="radiogroup"
                            aria-label="Mode penugasan Admin Tenant"
                            className="grid grid-cols-1 gap-2 sm:grid-cols-3"
                        >
                            {(
                                [
                                    {
                                        value: 'create',
                                        label: 'Buat Akun Baru',
                                    },
                                    {
                                        value: 'existing',
                                        label: 'Pilih Akun Ada',
                                    },
                                    { value: 'none', label: 'Lewati Dulu' },
                                ] as const
                            ).map((option) => (
                                <button
                                    key={option.value}
                                    type="button"
                                    role="radio"
                                    aria-checked={
                                        form.data.admin_mode === option.value
                                    }
                                    onClick={() =>
                                        form.setData('admin_mode', option.value)
                                    }
                                    className={`rounded-md border px-3 py-2 text-xs font-medium transition-colors ${
                                        form.data.admin_mode === option.value
                                            ? 'border-primary bg-primary/10 text-foreground'
                                            : 'border-border bg-background text-muted-foreground hover:text-foreground'
                                    }`}
                                >
                                    {option.label}
                                </button>
                            ))}
                        </div>

                        {form.data.admin_mode === 'create' && (
                            <div className="grid gap-3 pt-1 sm:grid-cols-2">
                                <div className="space-y-1.5 sm:col-span-2">
                                    <Label htmlFor="tenant-admin-name">
                                        Nama Admin Tenant
                                    </Label>
                                    <Input
                                        id="tenant-admin-name"
                                        value={form.data.admin_name}
                                        onChange={(event) =>
                                            form.setData(
                                                'admin_name',
                                                event.target.value,
                                            )
                                        }
                                        placeholder="Nama lengkap pengelola instansi"
                                        required
                                    />
                                    <InputError message={errors.admin_name} />
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor="tenant-admin-email">
                                        Email Login
                                    </Label>
                                    <Input
                                        id="tenant-admin-email"
                                        type="email"
                                        value={form.data.admin_email}
                                        onChange={(event) =>
                                            form.setData(
                                                'admin_email',
                                                event.target.value,
                                            )
                                        }
                                        placeholder="email@domain.go.id"
                                        required
                                    />
                                    <InputError message={errors.admin_email} />
                                </div>
                                <div className="space-y-1.5">
                                    <Label htmlFor="tenant-admin-password">
                                        Kata Sandi Awal
                                    </Label>
                                    <Input
                                        id="tenant-admin-password"
                                        type="password"
                                        value={form.data.admin_password}
                                        onChange={(event) =>
                                            form.setData(
                                                'admin_password',
                                                event.target.value,
                                            )
                                        }
                                        placeholder="Minimal 8 karakter"
                                        minLength={8}
                                        required
                                    />
                                    <InputError
                                        message={errors.admin_password}
                                    />
                                </div>
                            </div>
                        )}

                        {form.data.admin_mode === 'existing' && (
                            <div className="space-y-1.5 pt-1">
                                <Label htmlFor="tenant-admin-existing">
                                    Pilih Akun Global
                                </Label>
                                <Select
                                    value={form.data.admin_user_id}
                                    onValueChange={(value) =>
                                        form.setData('admin_user_id', value)
                                    }
                                >
                                    <SelectTrigger
                                        id="tenant-admin-existing"
                                        className="w-full"
                                    >
                                        <SelectValue placeholder="Pilih pengguna terdaftar" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {availableUsers.map((user) => (
                                            <SelectItem
                                                key={user.id}
                                                value={String(user.id)}
                                            >
                                                {user.name} ({user.email})
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                <InputError message={errors.admin_user_id} />
                            </div>
                        )}
                    </div>

                    <DialogFooter>
                        <Button
                            type="button"
                            variant="outline"
                            onClick={() => handleOpenChange(false)}
                            disabled={form.processing}
                        >
                            Batal
                        </Button>
                        <Button type="submit" disabled={form.processing}>
                            {form.processing && (
                                <Spinner className="mr-1.5 size-4" />
                            )}
                            {form.processing
                                ? 'Menyiapkan Instansi...'
                                : 'Buat & Provision Instansi'}
                        </Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}

type ManageTenantDialogProps = {
    tenant: CentralTenantItem | null;
    onClose: () => void;
    baseDomain: string;
    availableUsers: CentralGlobalUserOption[];
    initialTab?: 'profile' | 'users';
};

export function ManageTenantDialog({
    tenant,
    onClose,
    baseDomain,
    availableUsers,
    initialTab = 'profile',
}: ManageTenantDialogProps) {
    const [activeTab, setActiveTab] = useState<'profile' | 'users'>(initialTab);
    const [togglingStatus, setTogglingStatus] = useState(false);
    const [detachingUserId, setDetachingUserId] = useState<number | null>(null);

    const profileForm = useForm<UpdateTenantFormState>({
        name: '',
        contact_email: '',
        phone: '',
        tagline: '',
        website: '',
        address: '',
    });

    const attachForm = useForm<AttachUserFormState>({
        user_id: '',
        role: 'admin_tenant',
    });

    useEffect(() => {
        if (!tenant) {
            return;
        }

        setActiveTab(initialTab);
        profileForm.clearErrors();
        profileForm.setData({
            name: tenant.name,
            contact_email: tenant.contact_email ?? '',
            phone: tenant.phone ?? '',
            tagline: tenant.tagline ?? '',
            website: tenant.website ?? '',
            address: tenant.address ?? '',
        });
        attachForm.clearErrors();
        attachForm.setData('user_id', '');
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [tenant?.id, initialTab]);

    const mappedUserIds = new Set(
        (tenant?.users ?? []).map((item) => item.user_id),
    );
    const unmappedUsers = availableUsers.filter(
        (user) => !mappedUserIds.has(user.id),
    );

    const handleProfileSubmit = (event: React.FormEvent) => {
        event.preventDefault();
        if (!tenant || profileForm.processing) {
            return;
        }

        profileForm.transform((data) => ({
            name: data.name,
            contact_email: data.contact_email.trim() || null,
            phone: data.phone.trim() || null,
            tagline: data.tagline.trim() || null,
            website: data.website.trim() || null,
            address: data.address.trim() || null,
        }));

        profileForm.put(updateTenantRoute.url(tenant.id), {
            preserveScroll: true,
        });
    };

    const handleToggleStatus = () => {
        if (!tenant || togglingStatus) {
            return;
        }

        setTogglingStatus(true);
        router.patch(
            toggleTenantStatusRoute.url(tenant.id),
            {},
            {
                preserveScroll: true,
                onFinish: () => setTogglingStatus(false),
            },
        );
    };

    const handleAttachUser = (event: React.FormEvent) => {
        event.preventDefault();
        if (
            !tenant ||
            attachForm.processing ||
            attachForm.data.user_id === ''
        ) {
            return;
        }

        attachForm.transform((data) => ({
            user_id: Number(data.user_id),
            role: data.role,
        }));

        attachForm.post(attachTenantUserRoute.url(tenant.id), {
            preserveScroll: true,
            onSuccess: () => attachForm.setData('user_id', ''),
        });
    };

    const handleDetachUser = (userId: number) => {
        if (!tenant || detachingUserId !== null) {
            return;
        }

        setDetachingUserId(userId);
        router.delete(
            detachTenantUserRoute.url({ tenant: tenant.id, user: userId }),
            {
                preserveScroll: true,
                onFinish: () => setDetachingUserId(null),
            },
        );
    };

    const profileErrors = profileForm.errors as Record<
        string,
        string | undefined
    >;
    const attachErrors = attachForm.errors as Record<
        string,
        string | undefined
    >;

    return (
        <Dialog
            open={tenant !== null}
            onOpenChange={(open) => {
                if (
                    !open &&
                    !profileForm.processing &&
                    !attachForm.processing &&
                    !togglingStatus &&
                    detachingUserId === null
                ) {
                    setActiveTab('profile');
                    onClose();
                }
            }}
        >
            <DialogContent className="max-h-[90vh] overflow-y-auto sm:max-w-2xl">
                {tenant && (
                    <>
                        <DialogHeader>
                            <div className="flex flex-wrap items-center gap-2 pr-6">
                                <DialogTitle>{tenant.name}</DialogTitle>
                                <Badge
                                    variant="outline"
                                    className={
                                        tenant.is_active
                                            ? 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300'
                                            : 'border-rose-200 bg-rose-50 text-rose-800 dark:border-rose-800 dark:bg-rose-950/60 dark:text-rose-300'
                                    }
                                >
                                    {tenant.is_active ? 'Aktif' : 'Disuspend'}
                                </Badge>
                            </div>
                            <DialogDescription className="font-mono text-xs">
                                {tenant.primary_domain}.{baseDomain} (slug tetap
                                pasca-provisioning)
                            </DialogDescription>
                        </DialogHeader>

                        <div
                            role="tablist"
                            aria-label="Tab Kelola Instansi"
                            className="inline-flex w-full rounded-md border border-border bg-muted/40 p-1 sm:w-auto"
                        >
                            <button
                                type="button"
                                role="tab"
                                aria-selected={activeTab === 'profile'}
                                onClick={() => setActiveTab('profile')}
                                className={`inline-flex flex-1 items-center justify-center gap-2 rounded-sm px-3 py-1.5 text-xs font-medium transition-colors sm:flex-none ${
                                    activeTab === 'profile'
                                        ? 'bg-background text-foreground shadow-xs'
                                        : 'text-muted-foreground hover:text-foreground'
                                }`}
                            >
                                <Building2
                                    className="size-3.5"
                                    aria-hidden="true"
                                />
                                Profil & Status
                            </button>
                            <button
                                type="button"
                                role="tab"
                                aria-selected={activeTab === 'users'}
                                onClick={() => setActiveTab('users')}
                                className={`inline-flex flex-1 items-center justify-center gap-2 rounded-sm px-3 py-1.5 text-xs font-medium transition-colors sm:flex-none ${
                                    activeTab === 'users'
                                        ? 'bg-background text-foreground shadow-xs'
                                        : 'text-muted-foreground hover:text-foreground'
                                }`}
                            >
                                <Users
                                    className="size-3.5"
                                    aria-hidden="true"
                                />
                                Pengguna & Admin ({tenant.users_count})
                            </button>
                        </div>

                        {activeTab === 'profile' && (
                            <form
                                onSubmit={handleProfileSubmit}
                                className="space-y-4"
                            >
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <div className="space-y-1.5 sm:col-span-2">
                                        <Label htmlFor="tenant-edit-name">
                                            Nama Instansi
                                        </Label>
                                        <Input
                                            id="tenant-edit-name"
                                            value={profileForm.data.name}
                                            onChange={(event) =>
                                                profileForm.setData(
                                                    'name',
                                                    event.target.value,
                                                )
                                            }
                                            required
                                        />
                                        <InputError
                                            message={profileErrors.name}
                                        />
                                    </div>

                                    <div className="space-y-1.5">
                                        <Label htmlFor="tenant-edit-email">
                                            Email Kontak
                                        </Label>
                                        <Input
                                            id="tenant-edit-email"
                                            type="email"
                                            value={
                                                profileForm.data.contact_email
                                            }
                                            onChange={(event) =>
                                                profileForm.setData(
                                                    'contact_email',
                                                    event.target.value,
                                                )
                                            }
                                        />
                                        <InputError
                                            message={
                                                profileErrors.contact_email
                                            }
                                        />
                                    </div>

                                    <div className="space-y-1.5">
                                        <Label htmlFor="tenant-edit-phone">
                                            Telepon
                                        </Label>
                                        <Input
                                            id="tenant-edit-phone"
                                            value={profileForm.data.phone}
                                            onChange={(event) =>
                                                profileForm.setData(
                                                    'phone',
                                                    event.target.value,
                                                )
                                            }
                                        />
                                        <InputError
                                            message={profileErrors.phone}
                                        />
                                    </div>

                                    <div className="space-y-1.5">
                                        <Label htmlFor="tenant-edit-tagline">
                                            Tagline
                                        </Label>
                                        <Input
                                            id="tenant-edit-tagline"
                                            value={profileForm.data.tagline}
                                            onChange={(event) =>
                                                profileForm.setData(
                                                    'tagline',
                                                    event.target.value,
                                                )
                                            }
                                        />
                                        <InputError
                                            message={profileErrors.tagline}
                                        />
                                    </div>

                                    <div className="space-y-1.5">
                                        <Label htmlFor="tenant-edit-website">
                                            Situs Web
                                        </Label>
                                        <Input
                                            id="tenant-edit-website"
                                            type="url"
                                            value={profileForm.data.website}
                                            onChange={(event) =>
                                                profileForm.setData(
                                                    'website',
                                                    event.target.value,
                                                )
                                            }
                                        />
                                        <InputError
                                            message={profileErrors.website}
                                        />
                                    </div>

                                    <div className="space-y-1.5 sm:col-span-2">
                                        <Label htmlFor="tenant-edit-address">
                                            Alamat
                                        </Label>
                                        <Input
                                            id="tenant-edit-address"
                                            value={profileForm.data.address}
                                            onChange={(event) =>
                                                profileForm.setData(
                                                    'address',
                                                    event.target.value,
                                                )
                                            }
                                        />
                                        <InputError
                                            message={profileErrors.address}
                                        />
                                    </div>
                                </div>

                                <div className="flex flex-wrap items-center justify-between gap-3 rounded-md border border-border bg-muted/20 p-3">
                                    <div className="space-y-0.5">
                                        <p className="text-xs font-medium text-foreground">
                                            Status Operasional Instansi
                                        </p>
                                        <p className="text-xs text-muted-foreground">
                                            {tenant.is_active
                                                ? 'Instansi aktif dan dapat diakses oleh seluruh pegawainya.'
                                                : 'Instansi sedang disuspend dan akses login SSO diblokir.'}
                                        </p>
                                    </div>
                                    <Button
                                        type="button"
                                        variant={
                                            tenant.is_active
                                                ? 'destructive'
                                                : 'outline'
                                        }
                                        size="sm"
                                        onClick={handleToggleStatus}
                                        disabled={togglingStatus}
                                    >
                                        {togglingStatus ? (
                                            <Spinner className="mr-1.5 size-3.5" />
                                        ) : (
                                            <Power
                                                className="mr-1.5 size-3.5"
                                                aria-hidden="true"
                                            />
                                        )}
                                        {tenant.is_active
                                            ? 'Suspend Instansi'
                                            : 'Aktifkan Kembali'}
                                    </Button>
                                </div>

                                <DialogFooter>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={onClose}
                                        disabled={profileForm.processing}
                                    >
                                        Tutup
                                    </Button>
                                    <Button
                                        type="submit"
                                        disabled={profileForm.processing}
                                    >
                                        {profileForm.processing && (
                                            <Spinner className="mr-1.5 size-4" />
                                        )}
                                        Simpan Profil
                                    </Button>
                                </DialogFooter>
                            </form>
                        )}

                        {activeTab === 'users' && (
                            <div className="space-y-4">
                                <form
                                    onSubmit={handleAttachUser}
                                    className="space-y-3 rounded-md border border-border bg-muted/20 p-3.5"
                                >
                                    <p className="text-xs font-medium text-foreground">
                                        Hubungkan Pengguna Global ke Instansi
                                    </p>
                                    <div className="grid gap-2.5 sm:grid-cols-12">
                                        <div className="sm:col-span-6">
                                            <Label
                                                htmlFor="attach-user-select"
                                                className="sr-only"
                                            >
                                                Pengguna global
                                            </Label>
                                            <Select
                                                value={attachForm.data.user_id}
                                                onValueChange={(value) =>
                                                    attachForm.setData(
                                                        'user_id',
                                                        value,
                                                    )
                                                }
                                                disabled={
                                                    unmappedUsers.length === 0
                                                }
                                            >
                                                <SelectTrigger
                                                    id="attach-user-select"
                                                    className="w-full"
                                                >
                                                    <SelectValue
                                                        placeholder={
                                                            unmappedUsers.length ===
                                                            0
                                                                ? 'Semua pengguna sudah terhubung'
                                                                : 'Pilih pengguna global'
                                                        }
                                                    />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    {unmappedUsers.map(
                                                        (user) => (
                                                            <SelectItem
                                                                key={user.id}
                                                                value={String(
                                                                    user.id,
                                                                )}
                                                            >
                                                                {user.name} (
                                                                {user.email})
                                                            </SelectItem>
                                                        ),
                                                    )}
                                                </SelectContent>
                                            </Select>
                                            <InputError
                                                message={attachErrors.user_id}
                                            />
                                        </div>

                                        <div className="sm:col-span-3">
                                            <Label
                                                htmlFor="attach-role-select"
                                                className="sr-only"
                                            >
                                                Peran awal di instansi
                                            </Label>
                                            <Select
                                                value={attachForm.data.role}
                                                onValueChange={(value) =>
                                                    attachForm.setData(
                                                        'role',
                                                        value as TenantRoleOption,
                                                    )
                                                }
                                            >
                                                <SelectTrigger
                                                    id="attach-role-select"
                                                    className="w-full"
                                                >
                                                    <SelectValue />
                                                </SelectTrigger>
                                                <SelectContent>
                                                    <SelectItem value="admin_tenant">
                                                        Admin Tenant
                                                    </SelectItem>
                                                    <SelectItem value="verifier">
                                                        Verifikator
                                                    </SelectItem>
                                                    <SelectItem value="member">
                                                        Pegawai
                                                    </SelectItem>
                                                </SelectContent>
                                            </Select>
                                            <InputError
                                                message={attachErrors.role}
                                            />
                                        </div>

                                        <div className="sm:col-span-3">
                                            <Button
                                                type="submit"
                                                size="sm"
                                                className="h-9 w-full"
                                                disabled={
                                                    attachForm.processing ||
                                                    attachForm.data.user_id ===
                                                        ''
                                                }
                                            >
                                                {attachForm.processing ? (
                                                    <Spinner className="mr-1.5 size-3.5" />
                                                ) : (
                                                    <UserPlus
                                                        className="mr-1.5 size-3.5"
                                                        aria-hidden="true"
                                                    />
                                                )}
                                                Hubungkan
                                            </Button>
                                        </div>
                                    </div>
                                </form>

                                {tenant.users.length === 0 ? (
                                    <div className="rounded-md border border-dashed border-border bg-muted/20 px-4 py-6 text-center text-xs text-muted-foreground">
                                        Belum ada pengguna global yang terhubung
                                        ke instansi ini. Pilih akun di atas
                                        untuk menetapkan admin atau pegawai.
                                    </div>
                                ) : (
                                    <div className="divide-y divide-border rounded-md border border-border">
                                        {tenant.users.map((mapped) => {
                                            const isDetaching =
                                                detachingUserId ===
                                                mapped.user_id;

                                            return (
                                                <div
                                                    key={mapped.user_id}
                                                    className="flex flex-wrap items-center justify-between gap-2 px-3.5 py-2.5 text-xs"
                                                >
                                                    <div>
                                                        <p className="font-medium text-foreground">
                                                            {mapped.name}
                                                        </p>
                                                        <p className="text-muted-foreground">
                                                            {mapped.email}
                                                        </p>
                                                        <p className="mt-0.5 text-[11px] text-muted-foreground tabular-nums">
                                                            Akses terakhir:{' '}
                                                            {formatDateTime(
                                                                mapped.last_accessed_at,
                                                            )}
                                                        </p>
                                                    </div>

                                                    <div className="flex items-center gap-2">
                                                        <Badge
                                                            variant="outline"
                                                            className={
                                                                mapped.is_active
                                                                    ? 'border-emerald-200 bg-emerald-50 text-emerald-800 dark:border-emerald-800 dark:bg-emerald-950/60 dark:text-emerald-300'
                                                                    : 'border-border bg-muted text-muted-foreground'
                                                            }
                                                        >
                                                            {mapped.is_active
                                                                ? 'Aktif'
                                                                : 'Nonaktif'}
                                                        </Badge>
                                                        <Button
                                                            type="button"
                                                            variant="ghost"
                                                            size="sm"
                                                            disabled={
                                                                isDetaching
                                                            }
                                                            onClick={() =>
                                                                handleDetachUser(
                                                                    mapped.user_id,
                                                                )
                                                            }
                                                            className="h-8 text-destructive hover:text-destructive"
                                                        >
                                                            {isDetaching ? (
                                                                <Spinner className="mr-1 size-3.5" />
                                                            ) : (
                                                                <Trash2
                                                                    className="mr-1 size-3.5"
                                                                    aria-hidden="true"
                                                                />
                                                            )}
                                                            Cabut
                                                        </Button>
                                                    </div>
                                                </div>
                                            );
                                        })}
                                    </div>
                                )}

                                <DialogFooter>
                                    <Button
                                        type="button"
                                        variant="outline"
                                        onClick={onClose}
                                    >
                                        Selesai
                                    </Button>
                                </DialogFooter>
                            </div>
                        )}
                    </>
                )}
            </DialogContent>
        </Dialog>
    );
}

type DeleteTenantDialogProps = {
    tenant: CentralTenantItem | null;
    onClose: () => void;
};

export function DeleteTenantDialog({
    tenant,
    onClose,
}: DeleteTenantDialogProps) {
    const form = useForm<{ confirmation_slug: string }>({
        confirmation_slug: '',
    });

    const handleClose = () => {
        if (!form.processing) {
            form.reset();
            form.clearErrors();
            onClose();
        }
    };

    const handleSubmit = (event: React.FormEvent) => {
        event.preventDefault();
        if (!tenant || form.processing) {
            return;
        }

        form.delete(destroyTenantRoute.url(tenant.id), {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                onClose();
            },
        });
    };

    const errors = form.errors as Record<string, string | undefined>;
    const slugMatches =
        tenant !== null &&
        form.data.confirmation_slug.trim().toLowerCase() ===
            tenant.slug.toLowerCase();

    return (
        <Dialog
            open={tenant !== null}
            onOpenChange={(open) => {
                if (!open) {
                    handleClose();
                }
            }}
        >
            <DialogContent className="sm:max-w-md">
                {tenant && (
                    <>
                        <DialogHeader>
                            <DialogTitle>Hapus Instansi Permanen</DialogTitle>
                            <DialogDescription>
                                Tindakan ini tidak dapat dibatalkan.
                            </DialogDescription>
                        </DialogHeader>

                        <Alert variant="destructive">
                            <AlertTriangle
                                className="size-4"
                                aria-hidden="true"
                            />
                            <AlertTitle className="text-xs font-semibold">
                                Data Instansi Akan Dihapus Permanen
                            </AlertTitle>
                            <AlertDescription className="mt-1 text-xs">
                                Database terisolasi milik{' '}
                                <strong>{tenant.name}</strong>, subdomain{' '}
                                <span className="font-mono">{tenant.slug}</span>
                                , seluruh pemetaan pengguna, dan berkas tenant
                                akan dihapus.
                            </AlertDescription>
                        </Alert>

                        <form onSubmit={handleSubmit} className="space-y-4">
                            <div className="space-y-1.5">
                                <Label htmlFor="delete-confirmation-slug">
                                    Ketik{' '}
                                    <span className="font-mono font-semibold text-foreground">
                                        {tenant.slug}
                                    </span>{' '}
                                    untuk konfirmasi
                                </Label>
                                <Input
                                    id="delete-confirmation-slug"
                                    value={form.data.confirmation_slug}
                                    onChange={(event) =>
                                        form.setData(
                                            'confirmation_slug',
                                            event.target.value,
                                        )
                                    }
                                    placeholder={tenant.slug}
                                    autoComplete="off"
                                    required
                                    className="font-mono"
                                />
                                <InputError
                                    message={errors.confirmation_slug}
                                />
                            </div>

                            <DialogFooter>
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={handleClose}
                                    disabled={form.processing}
                                >
                                    Batal
                                </Button>
                                <Button
                                    type="submit"
                                    variant="destructive"
                                    disabled={!slugMatches || form.processing}
                                >
                                    {form.processing && (
                                        <Spinner className="mr-1.5 size-4" />
                                    )}
                                    Hapus Permanen
                                </Button>
                            </DialogFooter>
                        </form>
                    </>
                )}
            </DialogContent>
        </Dialog>
    );
}

export function ImpersonateTenantDialog({
    tenant,
    baseDomain,
    onClose,
}: {
    tenant: CentralTenantItem | null;
    baseDomain: string;
    onClose: () => void;
}) {
    const form = useForm({
        reason: '',
    });

    const errors = form.errors as Record<string, string | undefined>;
    const generalError = errors.tenant ?? errors.target_user_id;

    function handleClose() {
        if (form.processing) {
            return;
        }
        form.reset();
        form.clearErrors();
        onClose();
    }

    function handleSubmit(event: React.FormEvent) {
        event.preventDefault();
        if (!tenant) {
            return;
        }

        form.post(impersonateTenantRoute.url({ tenant: tenant.id }), {
            preserveScroll: true,
        });
    }

    return (
        <Dialog
            open={tenant !== null}
            onOpenChange={(open) => {
                if (!open) {
                    handleClose();
                }
            }}
        >
            <DialogContent className="sm:max-w-lg">
                {tenant && (
                    <>
                        <DialogHeader>
                            <DialogTitle className="flex items-center gap-2 text-base">
                                <ShieldAlert
                                    className="size-4 text-amber-600 dark:text-amber-400"
                                    aria-hidden="true"
                                />
                                Masuk Sesi Dukungan Instansi
                            </DialogTitle>
                            <DialogDescription className="text-xs leading-relaxed">
                                Masuk sementara ke{' '}
                                <span className="font-mono font-medium text-foreground">
                                    {tenant.primary_domain}.{baseDomain}
                                </span>{' '}
                                sebagai Admin Tenant aktif melalui one-time SSO
                                token (berlaku 60 detik).
                            </DialogDescription>
                        </DialogHeader>

                        <Alert className="border-amber-300 bg-amber-50/80 text-amber-950 dark:border-amber-800 dark:bg-amber-950/50 dark:text-amber-100">
                            <ShieldAlert
                                className="size-4 text-amber-700 dark:text-amber-300"
                                aria-hidden="true"
                            />
                            <AlertTitle className="text-xs font-semibold">
                                Sesi Tercatat di Audit Sistem Central
                            </AlertTitle>
                            <AlertDescription className="mt-1 text-xs">
                                Identitas Anda, instansi tujuan, akun Admin
                                Tenant yang digunakan, serta alasan dukungan
                                akan direkam secara permanen di{' '}
                                <span className="font-mono">
                                    sys_audit_trails
                                </span>
                                .
                            </AlertDescription>
                        </Alert>

                        {generalError && (
                            <Alert variant="destructive">
                                <AlertTriangle
                                    className="size-4"
                                    aria-hidden="true"
                                />
                                <AlertDescription className="text-xs">
                                    {generalError}
                                </AlertDescription>
                            </Alert>
                        )}

                        <form onSubmit={handleSubmit} className="space-y-4">
                            <div className="space-y-1.5">
                                <Label htmlFor="impersonation-reason">
                                    Alasan Sesi Dukungan
                                </Label>
                                <Input
                                    id="impersonation-reason"
                                    value={form.data.reason}
                                    onChange={(event) =>
                                        form.setData(
                                            'reason',
                                            event.target.value,
                                        )
                                    }
                                    placeholder="Tuliskan tiket atau kendala yang sedang diperiksa (minimal 5 karakter)"
                                    maxLength={255}
                                    required
                                />
                                <InputError message={errors.reason} />
                            </div>

                            <DialogFooter className="gap-2">
                                <Button
                                    type="button"
                                    variant="outline"
                                    onClick={handleClose}
                                    disabled={form.processing}
                                >
                                    Batal
                                </Button>
                                <Button
                                    type="submit"
                                    disabled={
                                        form.processing ||
                                        form.data.reason.trim().length < 5
                                    }
                                >
                                    {form.processing ? (
                                        <Spinner className="mr-1.5 size-4" />
                                    ) : (
                                        <LogIn
                                            className="mr-1.5 size-4"
                                            aria-hidden="true"
                                        />
                                    )}
                                    Masuk Dukungan
                                </Button>
                            </DialogFooter>
                        </form>
                    </>
                )}
            </DialogContent>
        </Dialog>
    );
}
