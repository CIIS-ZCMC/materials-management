<?php

namespace App\Providers;

use App\Contracts\DeliveryItemRepositoryInterface;
use App\Contracts\DeliveryRepositoryInterface;
use App\Contracts\ItemCategoryRepositoryInterface;
use App\Contracts\ItemRepositoryInterface;
use App\Contracts\PersonnelDirectory;
use App\Contracts\PersonnelRepositoryInterface;
use App\Contracts\PropertyRepositoryInterface;
use App\Contracts\PurchaseOrderProvider;
use App\Contracts\PurchaseOrderRepositoryInterface;
use App\Contracts\SupplierRepositoryInterface;
use App\Contracts\ReplacementRequestRepositoryInterface;
use App\Contracts\TerminationRequestRepositoryInterface;
use App\Contracts\InspectorRepositoryInterface;
use App\Contracts\UnitRepositoryInterface;
use App\Contracts\UserRepositoryInterface;
use App\Integrations\Personnel\LocalPersonnelDirectory;
use App\Integrations\PurchaseOrders\BizBoxPurchaseOrderProvider;
use App\Integrations\PurchaseOrders\LocalPurchaseOrderProvider;
use App\Listeners\AuditAuthEvents;
use App\Models\PropertyDecision;
use App\Models\PropertyDocument;
use App\Models\User;
use App\Policies\ActivityPolicy;
use App\Policies\PropertyPolicy;
use App\Repositories\DeliveryItemRepository;
use App\Repositories\DeliveryRepository;
use App\Repositories\ItemCategoryRepository;
use App\Repositories\ItemRepository;
use App\Repositories\PersonnelRepository;
use App\Repositories\PropertyRepository;
use App\Repositories\PurchaseOrderRepository;
use App\Repositories\SupplierRepository;
use App\Repositories\ReplacementRequestRepository;
use App\Repositories\TerminationRequestRepository;
use App\Repositories\InspectorRepository;
use App\Repositories\UnitRepository;
use App\Repositories\UserRepository;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Login;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;
use Illuminate\Validation\Rules\Password;
use Spatie\Activitylog\Models\Activity;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(
            UserRepositoryInterface::class,
            UserRepository::class,
        );

        $this->app->bind(
            SupplierRepositoryInterface::class,
            SupplierRepository::class,
        );

        $this->app->bind(
            ItemCategoryRepositoryInterface::class,
            ItemCategoryRepository::class,
        );

        $this->app->bind(
            UnitRepositoryInterface::class,
            UnitRepository::class,
        );
        $this->app->bind(
            InspectorRepositoryInterface::class,
            InspectorRepository::class,
        );

        $this->app->bind(
            ItemRepositoryInterface::class,
            ItemRepository::class,
        );

        $this->app->bind(
            PurchaseOrderRepositoryInterface::class,
            PurchaseOrderRepository::class,
        );

        // Step 8.1a: Flow A termination requests.
        $this->app->bind(
            TerminationRequestRepositoryInterface::class,
            TerminationRequestRepository::class,
        );

        // Step 8.2a: Flow B replacement requests.
        $this->app->bind(
            ReplacementRequestRepositoryInterface::class,
            ReplacementRequestRepository::class,
        );

        // Step 5.2: reads of delivery batches.
        $this->app->bind(
            DeliveryRepositoryInterface::class,
            DeliveryRepository::class,
        );

        // Step 6.1: reads and row locks of the delivered-item rows.
        $this->app->bind(
            DeliveryItemRepositoryInterface::class,
            DeliveryItemRepository::class,
        );

        // Step 6.2: reads of delivered items for the property pages (pending, done, needs attention).
        $this->app->bind(
            PropertyRepositoryInterface::class,
            PropertyRepository::class,
        );

        // Step 2.3 / 5.0: the personnel directory (decision 4). Today the dummy
        // `personnel` table; Phase 13 swaps LocalPersonnelDirectory for a UMIS class here.
        $this->app->bind(
            PersonnelRepositoryInterface::class,
            PersonnelRepository::class,
        );

        $this->app->bind(
            PersonnelDirectory::class,
            LocalPersonnelDirectory::class,
        );

        // Step 3.4: where PO details come from. The BizBox provider is created
        // only when BIZBOX_ENABLED is true (config mms.bizbox.enabled).
        // bind() (not singleton) so the flag is read each time it is resolved.
        $this->app->bind(
            PurchaseOrderProvider::class,
            fn () => config('mms.bizbox.enabled')
                ? new BizBoxPurchaseOrderProvider
                : new LocalPurchaseOrderProvider,
        );
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureDefaults();
        $this->recordLastLogin();
        $this->registerSectionGates();
        $this->registerAuditing();
    }

    /**
     * Audit trail: policy for the Audit Log page (audit.view) and the
     * login / failed login / logout listeners.
     */
    protected function registerAuditing(): void
    {
        Gate::policy(Activity::class, ActivityPolicy::class);

        // Step 6.2: one policy for both property models (decisions and documents).
        Gate::policy(PropertyDecision::class, PropertyPolicy::class);
        Gate::policy(PropertyDocument::class, PropertyPolicy::class);

        Event::subscribe(AuditAuthEvents::class);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }

    /**
     * Stamp last_login_at after a successful login.
     */
    protected function recordLastLogin(): void
    {
        Event::listen(Login::class, function (Login $event) {
            $event->user->forceFill(['last_login_at' => now()])->save();
        });
    }

    /**
     * One Gate per menu section, from config/mms_access.php ("sections").
     * A user may open a section if they hold ANY of its permissions.
     * Routes use it as middleware: can:section.deliveries
     */
    protected function registerSectionGates(): void
    {
        foreach (config('mms_access.sections') as $section => $permissions) {
            Gate::define(
                "section.{$section}",
                fn (User $user) => $user->hasAnyPermission($permissions),
            );
        }
    }
}