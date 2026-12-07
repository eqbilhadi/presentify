import { Head, useForm } from '@inertiajs/react';
import { KeyRound, QrCode, ShieldCheck } from 'lucide-react';
import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Spinner } from '@/components/ui/spinner';
import kioskRoutes from '@/routes/tenant/kiosk';

type Props = {
    tenantBranding: {
        name: string;
        logo_url: string | null;
        tagline: string | null;
    };
};

export default function KioskPairPage({ tenantBranding }: Props) {
    const form = useForm<{ code: string }>({
        code: '',
    });

    const handleCodeChange = (raw: string) => {
        const digitsOnly = raw.replace(/\D/g, '').slice(0, 6);
        form.setData('code', digitsOnly);
    };

    const handleSubmit = (event: React.FormEvent) => {
        event.preventDefault();
        form.post(kioskRoutes.pair.claim.url());
    };

    return (
        <>
            <Head title={`Pairing Kiosk - ${tenantBranding.name}`} />

            <main className="flex min-h-dvh flex-col items-center justify-center bg-background p-4 sm:p-6">
                <div className="w-full max-w-md space-y-6">
                    <div className="flex flex-col items-center text-center">
                        {tenantBranding.logo_url ? (
                            <img
                                src={tenantBranding.logo_url}
                                alt={tenantBranding.name}
                                width={56}
                                height={56}
                                className="size-14 rounded-lg border border-border object-contain p-1"
                            />
                        ) : (
                            <div className="flex size-14 items-center justify-center rounded-lg border border-border bg-card text-primary">
                                <QrCode className="size-7" aria-hidden="true" />
                            </div>
                        )}
                        <h1 className="mt-4 text-xl font-semibold tracking-tight text-foreground">
                            {tenantBranding.name}
                        </h1>
                        <p className="mt-1 text-sm text-muted-foreground">
                            {tenantBranding.tagline ||
                                'Aktivasi Anjungan Presensi Bersama (Mode Kiosk)'}
                        </p>
                    </div>

                    <div className="rounded-lg border border-border bg-card p-6">
                        <div className="flex items-start gap-3">
                            <KeyRound
                                className="mt-0.5 size-5 shrink-0 text-primary"
                                aria-hidden="true"
                            />
                            <div className="space-y-1">
                                <h2 className="text-base font-semibold text-foreground">
                                    Masukkan Kode Pairing 6 Digit
                                </h2>
                                <p className="text-xs leading-relaxed text-muted-foreground">
                                    Dapatkan kode pairing dari Admin Instansi
                                    melalui menu Pengaturan &gt; Mode Kiosk.
                                    Kode berlaku 10 menit untuk satu kali
                                    pemasangan.
                                </p>
                            </div>
                        </div>

                        <form
                            onSubmit={handleSubmit}
                            className="mt-5 space-y-4"
                        >
                            <div className="space-y-2">
                                <Label htmlFor="kiosk-pairing-code">
                                    Kode Pairing (6 Digit)
                                </Label>
                                <Input
                                    id="kiosk-pairing-code"
                                    inputMode="numeric"
                                    autoComplete="one-time-code"
                                    autoFocus
                                    maxLength={6}
                                    value={form.data.code}
                                    onChange={(e) =>
                                        handleCodeChange(e.target.value)
                                    }
                                    placeholder="000000"
                                    required
                                    className="min-h-14 text-center font-mono text-2xl font-semibold tracking-[0.35em] tabular-nums"
                                />
                                <InputError message={form.errors.code} />
                            </div>

                            <Button
                                type="submit"
                                disabled={
                                    form.processing ||
                                    form.data.code.length !== 6
                                }
                                className="min-h-12 w-full"
                            >
                                {form.processing && (
                                    <Spinner className="mr-2 size-4" />
                                )}
                                Hubungkan Perangkat Kiosk
                            </Button>
                        </form>
                    </div>

                    <div className="flex items-center justify-center gap-2 text-xs text-muted-foreground">
                        <ShieldCheck
                            className="size-4 shrink-0"
                            aria-hidden="true"
                        />
                        <span>
                            Token anjungan hanya memiliki izin tampilan QR dan
                            pemindaian presensi.
                        </span>
                    </div>
                </div>
            </main>
        </>
    );
}
