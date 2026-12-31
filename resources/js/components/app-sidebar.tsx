import { Link, usePage } from '@inertiajs/react';
import {
    Ban,
    Boxes,
    Building2,
    ClipboardList,
    Clock,
    FileText,
    Hash,
    LayoutGrid,
    Package,
    RefreshCw,
    Ruler,
    ScrollText,
    Settings,
    Star,
    Tags,
    Truck,
    Users,
    Wallet,
    UserCheck,
} from 'lucide-react';
import AppLogo from '@/components/app-logo';
import { NavFooter } from '@/components/nav-footer';
import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { useAccess } from '@/hooks/use-access';
import { dashboard } from '@/routes';
import { index as catalogCategories } from '@/routes/catalog/categories';
import { index as catalogItems } from '@/routes/catalog/items';
import { index as catalogUnits } from '@/routes/catalog/units';
import { index as deliveries } from '@/routes/deliveries';
import { index as dvFinance } from '@/routes/dv-finance';
import { index as auditLog } from '@/routes/admin/audit-log';
import { index as iarNumbers } from '@/routes/admin/iar-numbers';
import { index as propertyNumbers } from '@/routes/admin/property-numbers';
import { index as users } from '@/routes/admin/users';
import { index as cancellations } from '@/routes/exceptions/cancellations';
import { index as delays } from '@/routes/exceptions/delays';
import { index as replacements } from '@/routes/exceptions/replacements';
import { index as propertyDocuments } from '@/routes/property-documents';
import { edit } from '@/routes/profile';
import { index as purchaseOrders } from '@/routes/purchase-orders';
import { index as reports } from '@/routes/reports';
import { index as suppliers } from '@/routes/suppliers';
import type { NavItem } from '@/types';

// A menu item plus the section that unlocks it (see "sections" in
// config/mms_access.php). No section means everyone may see it.
type MmsNavItem = NavItem & { section?: string; badge?: number };

const mainNavItems: MmsNavItem[] = [
    { title: 'Dashboard', href: dashboard(), icon: LayoutGrid },
    { title: 'Purchase Orders', href: purchaseOrders(), icon: ClipboardList, section: 'purchase-orders' },
    { title: 'Deliveries', href: deliveries(), icon: Truck, section: 'deliveries' },
    { title: 'Property Documents', href: propertyDocuments(), icon: Package, section: 'property-documents' },
    { title: 'DV and Finance', href: dvFinance(), icon: Wallet, section: 'dv-finance' },
    { title: 'Reports', href: reports(), icon: FileText, section: 'reports' },
];

// Lists the process pages draw from. Kept out of Main Menu so the process steps stay together.
const directoryNavItems: MmsNavItem[] = [
    { title: 'Suppliers', href: suppliers(), icon: Building2, section: 'suppliers' },
    { title: 'Inspectors', href: '/inspectors', icon: UserCheck, section: 'inspectors' },
    { title: 'Evaluations', href: '/evaluations', icon: Star, section: 'evaluations' },
];

const catalogNavItems: MmsNavItem[] = [
    { title: 'Items', href: catalogItems(), icon: Boxes, section: 'catalog' },
    { title: 'Categories', href: catalogCategories(), icon: Tags, section: 'catalog' },
    { title: 'Units', href: catalogUnits(), icon: Ruler, section: 'catalog' },
];

const exceptionNavItems: MmsNavItem[] = [
    { title: 'Cancellations', href: cancellations(), icon: Ban, section: 'cancellations' },
    { title: 'Replacements', href: replacements(), icon: RefreshCw, section: 'replacements' },
    { title: 'Delays', href: delays(), icon: Clock, section: 'delays' },
];

const adminNavItems: MmsNavItem[] = [
    { title: 'Users', href: users(), icon: Users, section: 'users' },
    { title: 'Audit Log', href: auditLog(), icon: ScrollText, section: 'audit-log' },
    { title: 'IAR Numbers', href: iarNumbers(), icon: Hash, section: 'iar-numbers' },
    { title: 'Property Numbers', href: propertyNumbers(), icon: Hash, section: 'property-numbers' },
    // Step 7.2. A plain address for now; swap for the generated helper (import { index as dvNumbers } from
    // '@/routes/admin/dv-numbers') once `php artisan wayfinder:generate` has produced it and the route name is confirmed.
    { title: 'DV Numbers', href: '/admin/dv-numbers', icon: Hash, section: 'dv-numbers' },
];

const footerNavItems: NavItem[] = [
    {
        title: 'Settings',
        href: edit(),
        icon: Settings,
    },
];

export function AppSidebar() {
    const { canAccess } = useAccess();
    // Step 9.1d: section => number of new entries (shared by HandleInertiaRequests, only sections the user may open).
    const badges = usePage<{ nav_badges?: Record<string, number> }>().props.nav_badges ?? {};

    // Keep only the items this user may open, with their "new" count when they have one.
    const visible = (items: MmsNavItem[]) =>
        items
            .filter((item) => !item.section || canAccess(item.section))
            .map((item) => (item.section && badges[item.section] ? { ...item, badge: badges[item.section] } : item));

    const main = visible(mainNavItems);
    const directory = visible(directoryNavItems);
    const catalog = visible(catalogNavItems);
    const exceptions = visible(exceptionNavItems);
    const admin = visible(adminNavItems);

    return (
        <Sidebar collapsible="icon" variant="inset">
            <SidebarHeader className="pt-3 pb-2">
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton
                            size="lg"
                            asChild
                            className="hover:bg-sidebar-accent/60"
                        >
                            <Link href={dashboard()}>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <div className="mx-2 h-px bg-sidebar-border/60" />

            <SidebarContent>
                <NavMain items={main} label="Main Menu" />
                {directory.length > 0 && (
                    <NavMain items={directory} label="Directory" />
                )}
                {catalog.length > 0 && (
                    <NavMain items={catalog} label="Catalog" />
                )}
                {exceptions.length > 0 && (
                    <NavMain items={exceptions} label="Exceptions" />
                )}
                {admin.length > 0 && <NavMain items={admin} label="Admin" />}
            </SidebarContent>

            <SidebarFooter>
                <NavFooter items={footerNavItems} className="mt-auto p-0" />
                <div className="h-px bg-sidebar-border/60" />
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}