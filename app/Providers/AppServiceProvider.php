<?php

namespace App\Providers;

use App\Listeners\LinkEmployeesOnLogin;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Models\Position;
use App\Observers\EmployeeObserver;
use App\Observers\LeaveRequestObserver;
use App\Observers\LeaveTypeObserver;
use App\Observers\PositionObserver;
use App\Services\Hr\LeaveCalendar;
use App\Services\InfoDot\HrSummary;
use App\Services\InfoDot\HrWorkReceiver;
use App\Services\Notify\ForwardNoticesToNotify;
use App\Support\EssentialCron;
use Dot\Connect\Contracts\SummaryProvider;
use Dot\Connect\Contracts\WorkReceiver;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Notifications\Events\NotificationSent;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Not a singleton: it reads config/hr.php each time, so weekend and holiday changes apply at once.
        $this->app->bind(LeaveCalendar::class, fn () => LeaveCalendar::fromConfig());

        // Work contract 0.4.1: a process step in InfoDot starts an onboarding or offboarding checklist here.
        $this->app->bind(WorkReceiver::class, HrWorkReceiver::class);
        $this->app->bind(SummaryProvider::class, HrSummary::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // EA-6/7: every paged list uses The Register's pager (accessible in both themes).
        Paginator::defaultView('pagination.register');
        Paginator::defaultSimpleView('pagination.register');

        EssentialCron::listen();

        LeaveRequest::observe(LeaveRequestObserver::class);
        Employee::observe(EmployeeObserver::class);
        Position::observe(PositionObserver::class);
        LeaveType::observe(LeaveTypeObserver::class);

        Event::listen(Login::class, LinkEmployeesOnLogin::class);
        // Every in-app notice is also offered to Dot.Notify as an email (title and link only).
        Event::listen(NotificationSent::class, ForwardNoticesToNotify::class);

        // Generous for a person clicking through HR work; a script hammering the app is cut off.
        RateLimiter::for('hr', fn (Request $request) => Limit::perMinute(240)->by((string) ($request->user()->id ?? $request->ip())));

        // Outside production a relation read in a loop without eager loading is an error, so
        // an N+1 query is caught by the test suite instead of by a slow page.
        Model::preventLazyLoading(! $this->app->isProduction());
    }
}
