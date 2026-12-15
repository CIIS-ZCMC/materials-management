<?php

namespace App\Services;

use App\Models\User;
use App\Repositories\DashboardRepository;
use App\Support\RecentWindow;
use Illuminate\Support\Facades\Cache;

/**
 * Step 9.1d. The small "new" counts on the sidebar items. Shared with every page by HandleInertiaRequests as `nav_badges`
 * (section name => count; a section with nothing new is left out). Only sections the user may open are counted, the other
 * sections are never queried. The result is cached per user for 60 seconds, so a page visit costs no query most of the time.
 *
 *   purchase-orders      POs created in the window
 *   deliveries           deliveries recorded in the window (not voided)
 *   property-documents   delivered lines entered in the window that still wait for the equipment decision
 *   dv-finance           DVs returned by Finance in the window that are still returned
 *   cancellations        termination requests raised in the window (step 8.1b)
 *   replacements         replacement requests raised in the window (step 8.2b)
 */
class NavBadgeService
{
    private const CACHE_SECONDS = 60;

    public function __construct(private readonly DashboardRepository $repository) {}

    /**
     * @return array<string, int>
     */
    public function for(User $user): array
    {
        return Cache::remember('nav-badges:'.$user->id, self::CACHE_SECONDS, fn () => $this->build($user));
    }

    /**
     * @return array<string, int>
     */
    private function build(User $user): array
    {
        $since = RecentWindow::since();
        $counts = [];

        if ($user->can('section.purchase-orders')) {
            $counts['purchase-orders'] = $this->repository->recentPoCount($since);
        }

        if ($user->can('section.deliveries')) {
            $counts['deliveries'] = $this->repository->recentDeliveryCount($since);
        }

        if ($user->can('section.property-documents')) {
            $counts['property-documents'] = $this->repository->recentPropertyLineCount($since);
        }

        if ($user->can('section.dv-finance')) {
            $counts['dv-finance'] = $this->repository->recentReturnedDvCount($since);
        }

        if ($user->can('section.cancellations')) {
            $counts['cancellations'] = $this->repository->recentTerminationCount($since);
        }

        if ($user->can('section.replacements')) {
            $counts['replacements'] = $this->repository->recentReplacementCount($since);
        }

        return array_filter($counts);
    }
}