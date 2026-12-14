<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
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
        RateLimiter::for('feedback', fn (Request $request) => Limit::perHour(5)->by($request->ip()));
        RateLimiter::for('api', fn (Request $request) => Limit::perMinute(600)->by($request->user()?->id ?: $request->ip()));
    }
}
