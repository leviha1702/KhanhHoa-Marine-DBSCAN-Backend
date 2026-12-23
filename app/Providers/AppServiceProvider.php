<?php

namespace App\Providers;

use App\Models\User;
use App\Services\Queue\QueueMonitor;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        foreach (config('permissions') as $ability => $roles) {
            Gate::define($ability, fn (User $user) => $user->is_active && in_array($user->role, $roles, true));
        }

        // Giới hạn theo IP cho đăng nhập (khóa theo tài khoản nằm trong LoginService).
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(30)->by($request->ip()));
        // F1.8: tối đa 5 phản hồi mỗi giờ từ một địa chỉ IP.
        RateLimiter::for('feedback', fn (Request $request) => Limit::perHour((int) config('khdb.feedback_per_hour'))->by($request->ip()));
        // N6: ghi thời gian chờ của job khi worker bắt đầu chạy.
        Queue::before(fn (JobProcessing $event) => $this->app->make(QueueMonitor::class)->recordStart($event));

        // BUG-R2-11: /health công khai, 60 lần/phút/IP (healthcheck của compose và giám sát gọi thưa hơn nhiều).
        RateLimiter::for('health', fn (Request $request) => Limit::perMinute(60)->by($request->ip()));
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute((int) config('khdb.api_rate_per_minute'))->by($request->user()?->id ?: $request->ip()));
    }
}
