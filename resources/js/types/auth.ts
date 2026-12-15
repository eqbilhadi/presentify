import type { MenuNode } from './rbac';
import type { TenantThemePayload } from './tenant';

export type User = {
    id: number;
    name: string;
    email: string;
    avatar?: string;
    email_verified_at: string | null;
    two_factor_enabled?: boolean;
    created_at: string;
    updated_at: string;
    [key: string]: unknown;
};

export type TenantSummary = {
    id: string;
    name: string;
    slug: string;
    logo_url?: string | null;
    favicon_url?: string | null;
    theme?: TenantThemePayload | null;
};

export type TenancyState = {
    current: TenantSummary | null;
    tenants: TenantSummary[];
    terminology?: Record<string, string>;
};

export type ImpersonationSession = {
    actor_user_id: number;
    actor_name: string;
    actor_email: string | null;
    target_user_id: number;
    target_user_name: string;
    target_user_email: string;
    reason: string | null;
    started_at: string;
};

export type Auth = {
    user: User;
    permissions: string[];
    menus: MenuNode[];
    impersonation?: ImpersonationSession | null;
};

export type Passkey = {
    id: number;
    name: string;
    authenticator: string | null;
    created_at_diff: string;
    last_used_at_diff: string | null;
};

export type TwoFactorSetupData = {
    svg: string;
    url: string;
};

export type TwoFactorSecretKey = {
    secretKey: string;
};
