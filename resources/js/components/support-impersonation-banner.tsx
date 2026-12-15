import { router, usePage } from '@inertiajs/react';
import { LogOut, ShieldAlert } from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { leave as leaveImpersonationRoute } from '@/routes/tenant/sso/impersonation';
import type { Auth, TenancyState } from '@/types';

export function SupportImpersonationBanner() {
    const { auth, tenancy } = usePage<{
        auth?: Auth;
        tenancy?: TenancyState;
    }>().props;
    const [isLeaving, setIsLeaving] = useState(false);
    const [leaveError, setLeaveError] = useState<string | null>(null);

    const impersonation = auth?.impersonation ?? null;
    if (!impersonation || !tenancy?.current) {
        return null;
    }

    function handleLeaveSession() {
        setIsLeaving(true);
        setLeaveError(null);

        router.post(
            leaveImpersonationRoute.url(),
            {},
            {
                onError: () => {
                    setLeaveError(
                        'Gagal mengakhiri sesi dukungan. Silakan muat ulang halaman dan coba lagi.',
                    );
                },
                onFinish: () => setIsLeaving(false),
            },
        );
    }

    return (
        <div
            role="status"
            aria-live="polite"
            className="border-b border-amber-300 bg-amber-50 px-4 py-2.5 text-xs text-amber-950 dark:border-amber-800 dark:bg-amber-950/75 dark:text-amber-100"
        >
            <div className="flex flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                <div className="flex min-w-0 items-start gap-2.5 sm:items-center">
                    <ShieldAlert
                        className="mt-0.5 size-4 shrink-0 text-amber-700 sm:mt-0 dark:text-amber-300"
                        aria-hidden="true"
                    />
                    <div className="min-w-0 leading-relaxed">
                        <span className="font-semibold">
                            Mode Dukungan Aktif:
                        </span>{' '}
                        Masuk sebagai{' '}
                        <strong className="font-semibold">
                            {impersonation.target_user_name}
                        </strong>{' '}
                        ({impersonation.target_user_email}) oleh{' '}
                        <span className="font-medium">
                            {impersonation.actor_name}
                        </span>
                        .
                        {impersonation.reason && (
                            <span className="ml-1.5 text-amber-900 dark:text-amber-200">
                                Alasan: {impersonation.reason}
                            </span>
                        )}
                    </div>
                </div>

                <Button
                    type="button"
                    size="sm"
                    variant="outline"
                    disabled={isLeaving}
                    onClick={handleLeaveSession}
                    className="min-h-10 shrink-0 border-amber-400 bg-white text-amber-950 hover:bg-amber-100 sm:min-h-8 dark:border-amber-700 dark:bg-amber-900/60 dark:text-amber-100 dark:hover:bg-amber-900"
                >
                    {isLeaving ? (
                        <Spinner className="mr-1.5 size-3.5" />
                    ) : (
                        <LogOut
                            className="mr-1.5 size-3.5"
                            aria-hidden="true"
                        />
                    )}
                    Keluar Sesi Dukungan
                </Button>
            </div>

            {leaveError && (
                <p className="mt-1.5 text-[11px] font-medium text-rose-700 dark:text-rose-300">
                    {leaveError}
                </p>
            )}
        </div>
    );
}
