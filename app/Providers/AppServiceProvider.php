<?php

namespace App\Providers;

use App\Http\Responses\LoginResponse;
use App\Models\Domain;
use App\Models\ScheduledTask;
use App\Models\Site;
use App\Observers\DomainObserver;
use App\Observers\ScheduledTaskObserver;
use App\Observers\SiteObserver;
use App\Services\Files\UploadSettings;
use App\Services\Hosting\PhpMyAdminSso;
use App\Services\Security\ActiveSessions;
use App\Services\Support\ActivityLogger;
use Filament\Auth\Http\Responses\Contracts\LoginResponse as LoginResponseContract;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(LoginResponseContract::class, LoginResponse::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Domain::observe(DomainObserver::class);
        Site::observe(SiteObserver::class);
        ScheduledTask::observe(ScheduledTaskObserver::class);

        $this->registerAuthenticationAudit();
        app(UploadSettings::class)->applyLivewireLimit();
    }

    /**
     * Record successful, failed and ended sessions in the activity log.
     */
    private function registerAuthenticationAudit(): void
    {
        Event::listen(function (Login $event): void {
            app(ActivityLogger::class)->log(
                'auth.login',
                'Signed in',
                ['remember' => $event->remember],
                subject: $event->user,
            );
        });

        Event::listen(function (Logout $event): void {
            app(PhpMyAdminSso::class)->destroySession(request()->cookie(PhpMyAdminSso::SESSION_NAME));
            app(ActiveSessions::class)->forgetCurrent();

            if ($event->user === null) {
                return;
            }

            app(ActivityLogger::class)->log('auth.logout', 'Signed out', subject: $event->user);
        });

        Event::listen(function (Failed $event): void {
            $email = $event->credentials['email'] ?? null;

            app(ActivityLogger::class)->log(
                'auth.login_failed',
                'Failed sign-in attempt',
                ['email' => is_string($email) ? $email : null],
                actor: is_string($email) && $email !== '' ? $email : 'guest',
            );
        });
    }
}
