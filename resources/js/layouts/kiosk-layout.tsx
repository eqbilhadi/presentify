import type { ReactNode } from 'react';
import { useTenantTheme } from '@/hooks/use-tenant-theme';

export default function KioskLayout({ children }: { children: ReactNode }) {
    useTenantTheme();

    return <>{children}</>;
}
