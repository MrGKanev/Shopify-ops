<?php

namespace App\Providers;

use App\Application\Health\Checks\ScheduledTasksHealthCheck;
use App\Application\Health\Checks\ShipStationApiHealthCheck;
use App\Application\Health\Checks\ShopifyApiHealthCheck;
use App\Application\Reports\ReportRegistry;
use App\Enums\UserRole;
use App\Integrations\Shopify\Contracts\ShopifyCatalog;
use App\Integrations\Shopify\Contracts\ShopifyCustomers;
use App\Integrations\Shopify\Contracts\ShopifyHealth;
use App\Integrations\Shopify\Contracts\ShopifyOrders;
use App\Integrations\Shopify\Contracts\ShopifyPayments;
use App\Integrations\Shopify\Contracts\ShopifyTransport;
use App\Integrations\Shopify\ShopifyCatalogClient;
use App\Integrations\Shopify\ShopifyCustomersClient;
use App\Integrations\Shopify\ShopifyGraphqlTransport;
use App\Integrations\Shopify\ShopifyHealthClient;
use App\Integrations\Shopify\ShopifyOrdersClient;
use App\Integrations\Shopify\ShopifyPaymentsClient;
use App\Listeners\AlertOnOperationalFailure;
use App\Listeners\LogNotificationDelivery;
use App\Models\AppSetting;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\SessionGuard;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Notifications\Events\NotificationFailed;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\View\View as ViewContract;
use Spatie\Backup\Events\BackupManifestWasCreated;
use Spatie\Backup\Events\DumpingDatabase;
use Spatie\Backup\Tasks\Monitor\HealthChecks\MaximumAgeInDays;
use Spatie\Health\Checks\Checks\BackupsCheck;
use Spatie\Health\Checks\Checks\CacheCheck;
use Spatie\Health\Checks\Checks\DatabaseCheck;
use Spatie\Health\Checks\Checks\HorizonCheck;
use Spatie\Health\Checks\Checks\QueueCheck;
use Spatie\Health\Checks\Checks\ScheduleCheck;
use Spatie\Health\Checks\Checks\UsedDiskSpaceCheck;
use Spatie\Health\Facades\Health;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(ShopifyOrders::class, ShopifyOrdersClient::class);
        $this->app->bind(ShopifyCatalog::class, ShopifyCatalogClient::class);
        $this->app->bind(ShopifyCustomers::class, ShopifyCustomersClient::class);
        $this->app->bind(ShopifyPayments::class, ShopifyPaymentsClient::class);
        $this->app->bind(ShopifyHealth::class, ShopifyHealthClient::class);
        $this->app->bind(ShopifyTransport::class, ShopifyGraphqlTransport::class);

        $this->app->singleton(ReportRegistry::class, fn (): ReportRegistry => new ReportRegistry(config('reports')));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Event::listen([DumpingDatabase::class, BackupManifestWasCreated::class], function (): void {
            if ($this->app->isProduction() && trim((string) config('backup.backup.password')) === '') {
                throw new \RuntimeException('BACKUP_ARCHIVE_PASSWORD is required for production backups.');
            }
        });
        Event::listen(Login::class, function (Login $event): void {
            $guard = Auth::guard($event->guard);
            if ($guard instanceof SessionGuard && request()->hasSession()) {
                request()->session()->put('password_hash_'.$event->guard, $guard->hashPasswordForCookie($event->user->getAuthPassword()));
            }
        });

        Model::preventLazyLoading(! $this->app->isProduction());

        View::composer(['auth.login', 'auth.forgot-password', 'auth.reset-password', 'layouts.app', 'layouts.guest', 'admin.settings'], function (ViewContract $view): void {
            $appSettings = request()->attributes->get('appSettings');
            if (! $appSettings instanceof AppSetting) {
                $appSettings = AppSetting::current();
                request()->attributes->set('appSettings', $appSettings);
            }

            $view->with('appSettings', $appSettings);
        });

        View::composer('layouts.app', function (ViewContract $view): void {
            $view->with('pendingReportRun', request()->attributes->get('pendingReportRun'));
        });

        $healthChecks = [
            DatabaseCheck::new(),
            CacheCheck::new(),
            BackupsCheck::new()
                ->onDisk((string) config('backup.backup.destination.disks.0', 'backups'))
                ->locatedAt((string) config('backup.backup.name'))
                ->youngestBackShouldHaveBeenMadeBefore(now()->subDays((int) config('backup.monitor_backups.0.health_checks.'.MaximumAgeInDays::class, 2))),
            UsedDiskSpaceCheck::new()->warnWhenUsedSpaceIsAbovePercentage(80)->failWhenUsedSpaceIsAbovePercentage(90),
            ScheduleCheck::new()->heartbeatMaxAgeInMinutes(5),
            ScheduledTasksHealthCheck::new(),
            QueueCheck::new()->failWhenHealthJobTakesLongerThanMinutes(10),
            $this->app->make(ShopifyApiHealthCheck::class),
            $this->app->make(ShipStationApiHealthCheck::class),
        ];

        if (config('queue.default') === 'redis') {
            $healthChecks[] = HorizonCheck::new();
        }

        Health::checks($healthChecks);

        Event::listen([NotificationSent::class, NotificationFailed::class], LogNotificationDelivery::class);
        Event::listen([JobFailed::class, NotificationFailed::class], AlertOnOperationalFailure::class);

        Gate::define(
            'manage-administration',
            fn (User $user): bool => $user->isAdministrator(),
        );
        Gate::define('run-audits', fn (User $user): bool => in_array($user->role, [UserRole::Operator, UserRole::Admin], true));
        Gate::define('viewPulse', fn (?User $user): bool => $user?->isAdministrator() ?? false);

        RateLimiter::for('login', function (Request $request): Limit {
            $email = Str::lower((string) $request->input('email'));

            return Limit::perMinute(5)->by(Str::transliterate($email.'|'.$request->ip()));
        });
        RateLimiter::for('oauth', fn (Request $request): Limit => Limit::perMinute(10)->by($request->ip()));
        RateLimiter::for('password-reset', fn (Request $request): Limit => Limit::perMinute(3)->by(
            Str::transliterate(Str::lower((string) $request->input('email')).'|'.$request->ip()),
        ));
        RateLimiter::for('installation', fn (Request $request): Limit => Limit::perHour(5)->by($request->ip()));
        RateLimiter::for('health-probe', fn (Request $request): Limit => Limit::perMinute(60)->by($request->ip()));
        RateLimiter::for('webhooks', fn (Request $request): array => [
            Limit::perMinute(1000)->by('store|'.$request->route()?->getName().'|'.$request->route()?->originalParameter('store')),
            Limit::perMinute(5000)->by('ip|'.$request->ip()),
        ]);

        RateLimiter::for('spot-check', fn (Request $request): Limit => Limit::perMinute(10)->by(
            ($request->user()?->getAuthIdentifier() ?? 'guest').'|'.$request->ip(),
        ));

        RateLimiter::for('tracking', fn (Request $request): Limit => Limit::perMinute(10)->by(
            ($request->user()?->getAuthIdentifier() ?? 'guest').'|'.$request->ip(),
        ));
        RateLimiter::for('packing-slip', fn (Request $request): Limit => Limit::perMinute(10)->by(
            ($request->user()?->getAuthIdentifier() ?? 'guest').'|'.$request->ip(),
        ));
        RateLimiter::for('tag-search', fn (Request $request): Limit => Limit::perMinute(10)->by(
            ($request->user()?->getAuthIdentifier() ?? 'guest').'|'.$request->ip(),
        ));
        RateLimiter::for('audit-report', fn (Request $request): Limit => Limit::perMinute(5)->by(($request->user()?->getAuthIdentifier() ?? 'guest').'|'.$request->ip()));
        RateLimiter::for('api-health', fn (Request $request): Limit => Limit::perMinute(5)->by(($request->user()?->getAuthIdentifier() ?? 'guest').'|'.$request->ip()));
        RateLimiter::for('push-order', fn (Request $request): Limit => Limit::perMinute(5)->by(($request->user()?->getAuthIdentifier() ?? 'guest').'|'.$request->ip()));

        // Named, never numeric (throttle:N,1): numeric limits share one counter per user across every route.
        foreach (['command-palette' => 120, 'issue-comments' => 120, 'mcp-server' => 120, 'mcp-quick-reports' => 30, 'mcp-preview' => 30, 'mcp-call' => 30, 'mcp-connect' => 10] as $limiter => $perMinute) {
            RateLimiter::for($limiter, fn (Request $request): Limit => Limit::perMinute($perMinute)->by(($request->user()?->getAuthIdentifier() ?? 'guest').'|'.$request->ip()));
        }
    }
}
