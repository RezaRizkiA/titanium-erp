import type { PageProps } from '@inertiajs/core';
import type { LucideIcon } from 'lucide-vue-next';

export interface WarehouseScope {
    has_all_access: boolean;
    warehouse_ids: number[];
}

export interface Auth {
    user: User | null;
    roles: string[];
    permissions: string[];
    is_super_admin: boolean;
    warehouse_scope: WarehouseScope;
}

export interface CompanyBranding {
    name: string;
    logo_url: string | null;
    currency_code: string;
}

export interface DemoConfig {
    enabled: boolean;
    reset_time?: string;
    reset_timezone?: string;
}

export interface DemoAccountOption {
    label: string;
    role: string;
    email: string;
    password: string;
    note: string;
}

export interface BreadcrumbItem {
    title: string;
    href: string;
}

export interface NavItem {
    title: string;
    href: string;
    icon?: LucideIcon;
    isActive?: boolean;
}

export interface SharedData extends PageProps {
    name: string;
    quote: { message: string; author: string };
    company: CompanyBranding;
    auth: Auth;
    demo: DemoConfig;
    flash: {
        success: string | null;
        error: string | null;
    };
    ziggy: {
        location: string;
        url: string;
        port: null | number;
        defaults: Record<string, unknown>;
        routes: Record<string, string>;
    };
}

export interface User {
    id: number;
    name: string;
    email: string;
    phone: string | null;
    position: string | null;
    is_active: boolean;
    must_change_password: boolean;
    has_all_warehouse_access: boolean;
    last_login_at: string | null;
    avatar?: string;
    email_verified_at: string | null;
    created_at: string;
    updated_at: string;
}

export interface PaginationLink {
    url: string | null;
    label: string;
    active: boolean;
}

export interface PaginatedData<T> {
    data: T[];
    links: PaginationLink[];
    from: number | null;
    to: number | null;
    total: number;
}

export type BreadcrumbItemType = BreadcrumbItem;
