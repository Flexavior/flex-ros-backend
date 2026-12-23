<?php

namespace App\Providers;

use App\Domain\Crm\CrmDashboardBroadcastService;
use App\Models\Agreement;
use App\Models\Appointment;
use App\Models\Engagement;
use App\Models\Lead;
use App\Models\MarketingCampaign;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('login', function (Request $request) {
            $email = Str::lower(trim((string) $request->input('email', '')));

            return [
                Limit::perMinute(5)->by($email.'|'.$request->ip()),
                Limit::perMinute(20)->by((string) $request->ip()),
            ];
        });

        $notify = static function (string $reason) {
            app(CrmDashboardBroadcastService::class)->notify($reason);
        };

        Lead::saved(static fn () => $notify('lead'));
        Lead::deleted(static fn () => $notify('lead'));
        Engagement::saved(static fn () => $notify('engagement'));
        Engagement::deleted(static fn () => $notify('engagement'));
        Agreement::saved(static fn () => $notify('agreement'));
        Agreement::deleted(static fn () => $notify('agreement'));
        Appointment::saved(static fn () => $notify('appointment'));
        Appointment::deleted(static fn () => $notify('appointment'));
        MarketingCampaign::saved(static fn () => $notify('marketing'));
        MarketingCampaign::deleted(static fn () => $notify('marketing'));
    }
}
