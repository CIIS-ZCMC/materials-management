import { Link, usePage } from '@inertiajs/react';
import { ClipboardList, FileText, Send } from 'lucide-react';
import { cn } from '@/lib/utils';

// The three pages of DV & Finance as real page tabs (step 7.2): Payment reviews, Disbursement vouchers, IAR transmittals.
// Underlined links, so they read as pages and not as buttons or filters. Show it at the top of each of the three pages.
// showReviews=false hides the first tab for people who cannot read payment reviews (Messenger, Finance): /dv-finance sends them to the DV list.
const ITEMS = [
    { href: '/dv-finance', label: 'Payment reviews', icon: ClipboardList, active: (path: string) => path === '/dv-finance' },
    { href: '/dv-finance/vouchers', label: 'Disbursement vouchers', icon: FileText, active: (path: string) => path.startsWith('/dv-finance/vouchers') },
    { href: '/dv-finance/transmittals', label: 'IAR transmittals', icon: Send, active: (path: string) => path.startsWith('/dv-finance/transmittals') },
];

export default function DvNav({ showReviews = true }: { showReviews?: boolean }) {
    const { url } = usePage();
    const path = url.split('?')[0].replace(/\/+$/, '') || '/';

    return (
        <nav aria-label="DV and Finance sections" className="-mx-4 flex gap-1 overflow-x-auto border-b px-4 md:mx-0 md:px-0">
            {ITEMS.filter((item) => showReviews || item.href !== '/dv-finance').map((item) => {
                const active = item.active(path);

                return (
                    <Link
                        key={item.href}
                        href={item.href}
                        aria-current={active ? 'page' : undefined}
                        className={cn(
                            '-mb-px inline-flex shrink-0 items-center gap-2 rounded-t-lg border-b-[3px] px-4 py-2.5 text-sm whitespace-nowrap transition-colors',
                            active
                                ? 'border-[#0f8a3e] bg-[#0f8a3e]/10 font-semibold text-[#0b5a2b] dark:border-[#f5e400] dark:bg-[#f5e400]/10 dark:text-[#f5e400]'
                                : 'border-transparent font-medium text-muted-foreground hover:bg-muted/60 hover:text-foreground',
                        )}
                    >
                        <item.icon className="size-4" />
                        {item.label}
                    </Link>
                );
            })}
        </nav>
    );
}