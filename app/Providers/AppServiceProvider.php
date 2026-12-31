<?php

namespace App\Providers;

use App\Domain\Commercial\Billing\InternalInvoiceProvider;
use App\Domain\Commercial\Billing\InvoiceProvider;
use App\Domain\Commercial\Billing\Taxes;
use App\Domain\Commercial\CommercialEntitlements;
use App\Domain\Intelligence\AlgorithmRegistry;
use App\Domain\Intelligence\ProductionAlgorithm;
use App\Domain\Intelligence\ProductionModelStorage;
use App\Domain\Intelligence\WeightedKnnAlgorithm;
use App\Domain\MarketData\MarketSubscriptionEntitlement;
use App\Domain\Operations\ProductionSecurityConfiguration;
use App\Events\MarketSubscriptionCreated;
use App\Listeners\EnsureCoinGeckoMarketMapping;
use App\Notifications\CommercialInvoice;
use App\Notifications\CommercialNotice;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(InvoiceProvider::class, InternalInvoiceProvider::class);
        $this->app->bind(MarketSubscriptionEntitlement::class, CommercialEntitlements::class);
        $this->app->bind(ProductionAlgorithm::class, WeightedKnnAlgorithm::class);
        $this->app->bind(ProductionModelStorage::class, static fn (): ProductionModelStorage => AlgorithmRegistry::current()->storage('outcome', WeightedKnnAlgorithm::ID));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        \Illuminate\Support\Facades\View::composer('components.layouts.app', function (View $view): void {
            $user = auth()->user();
            $view->with('disclosuresRequired', $user && ! \App\Domain\Commercial\DocumentAcceptance::current($user, \App\Domain\Commercial\DocumentAcceptance::LIVE));
        });

        Event::listen(NotificationSent::class, function ($event) {
            if ($event->notification instanceof CommercialNotice || $event->notification instanceof CommercialInvoice) {
                if ($event->channel === 'mail') {
                    CommercialNotice::track($event->notification->deliveryKey ?? null, 'sent');
                }
                logger()->info('Commercial notification sent', ['notice_id' => $event->notification->id, 'channel' => $event->channel]);
            }
        });
        // Keep Artisan recovery commands available even when production HTTP settings are unsafe.
        if (! $this->app->runningInConsole()) {
            (new ProductionSecurityConfiguration)->assertSafe($this->app['config']);
        }

        RateLimiter::for('registration', function (Request $request): array {
            return [
                Limit::perMinute(5)->by('registration-minute:'.$request->ip()),
                Limit::perHour(20)->by('registration-hour:'.$request->ip()),
            ];
        });

        RateLimiter::for('market-subscriptions', function (Request $request): array {
            $userId = (string) ($request->user()?->getAuthIdentifier() ?? 'guest');

            return [
                Limit::perMinute(6)->by('market-subscriptions-user:'.$userId),
                Limit::perMinute(30)->by('market-subscriptions-ip-minute:'.$request->ip()),
                Limit::perHour(120)->by('market-subscriptions-ip-hour:'.$request->ip()),
            ];
        });

        \Illuminate\Support\Facades\View::composer('commercial.payment-form', function (View $view): void {
            $data = $view->getData();
            $view->with('taxQuote', app(Taxes::class)->quote(auth()->user(), (int) $data['paymentAmount'], $data['paymentCurrency']));
        });

        Event::listen(MarketSubscriptionCreated::class, EnsureCoinGeckoMarketMapping::class);
    }
}
