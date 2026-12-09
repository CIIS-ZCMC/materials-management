import { Link } from '@inertiajs/react';
import {
    SidebarGroup,
    SidebarGroupLabel,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
} from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/hooks/use-current-url';
import type { NavItem } from '@/types';

// `badge` (step 9.1d) = how many new entries the section has; 0 or missing shows nothing.
export function NavMain({
    items,
    label = 'Platform',
}: {
    items: (NavItem & { badge?: number })[];
    label?: string;
}) {
    const { isCurrentUrl } = useCurrentUrl();

    return (
        <SidebarGroup className="px-2 py-1">
            <SidebarGroupLabel className="text-[11px] font-semibold tracking-wider text-sidebar-foreground/50 uppercase">
                {label}
            </SidebarGroupLabel>
            <SidebarMenu className="gap-1">
                {items.map((item) => (
                    <SidebarMenuItem key={item.title}>
                        <SidebarMenuButton
                            asChild
                            isActive={isCurrentUrl(item.href)}
                            tooltip={{ children: item.title }}
                            className="relative h-9 text-sidebar-foreground/80 transition-colors data-[active=true]:bg-sidebar-accent data-[active=true]:font-semibold data-[active=true]:text-white data-[active=true]:shadow-sm data-[active=true]:before:absolute data-[active=true]:before:top-1.5 data-[active=true]:before:bottom-1.5 data-[active=true]:before:left-0 data-[active=true]:before:w-1 data-[active=true]:before:rounded-r-full data-[active=true]:before:bg-sidebar-primary data-[active=true]:before:content-[''] data-[active=true]:[&>svg]:text-sidebar-primary"
                        >
                            {/* No prefetch: it keeps a hovered page for about 30 seconds, so a list could show old rows after a delivery or a decision. */}
                            <Link href={item.href}>
                                {item.icon && <item.icon />}
                                <span>{item.title}</span>
                                {item.badge ? (
                                    <>
                                        <span
                                            className="ml-auto rounded-full bg-sidebar-primary px-1.5 text-[11px] leading-5 font-semibold text-sidebar-primary-foreground tabular-nums group-data-[collapsible=icon]:hidden"
                                            aria-label={`${item.badge} new`}
                                        >
                                            {item.badge > 99 ? '99+' : item.badge}
                                        </span>
                                        {/* The sidebar collapsed to icons: a dot on the icon instead of the number. */}
                                        <span
                                            aria-hidden
                                            className="absolute top-1 right-1 hidden size-2 rounded-full bg-sidebar-primary group-data-[collapsible=icon]:block"
                                        />
                                    </>
                                ) : null}
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                ))}
            </SidebarMenu>
        </SidebarGroup>
    );
}