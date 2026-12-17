<?php

namespace App\Providers;

use App\Observers\AuditObserver;
use App\Services\AuditTrail;
use App\Services\StudentResultSlipData;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\View as ViewInstance;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(AuditTrail::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        foreach (array_keys(AuditObserver::MODELS) as $model) {
            $model::observe(AuditObserver::class);
        }

        View::composer('student-result-slip', function (ViewInstance $view): void {
            if (! array_key_exists('slips', $view->getData())) {
                $view->with('slips', app(StudentResultSlipData::class)->prepare(
                    $view->getData()['exam'], collect([$view->getData()['student']])
                ));
            }
        });
    }
}
