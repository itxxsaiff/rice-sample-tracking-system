<?php

namespace App\Providers;

use App\Ai\ToolRegistry;
use App\Models\Buyer;
use App\Models\Loading;
use App\Models\Mill;
use App\Models\Sample;
use App\Models\SampleDispatch;
use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\Request;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(ToolRegistry::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Paginator::useBootstrapFive();

        // Short, stable names in polymorphic columns (activities.subject_type).
        Relation::enforceMorphMap([
            'mill' => Mill::class,
            'buyer' => Buyer::class,
            'sample' => Sample::class,
            'dispatch' => SampleDispatch::class,
            'loading' => Loading::class,
        ]);

        // Catch N+1 queries and silently discarded attributes during development.
        Model::preventLazyLoading(! $this->app->isProduction());
        Model::preventSilentlyDiscardingAttributes(! $this->app->isProduction());

        // AI assistant: who may use it, and how often (per user).
        Gate::define('use-ai-assistant', fn (User $user) => config('ai.enabled')
            && (config('ai.allowed_roles') !== 'admin' || $user->isAdmin()));

        RateLimiter::for('ai-assistant', fn (Request $request) => [
            Limit::perMinute(max(1, (int) config('ai.per_minute')))->by('ai-minute:'.$request->user()?->id)
                ->response(fn () => response()->json(['message' => 'Too many messages in a short time. Please wait a minute and try again.'], 429)),
            Limit::perDay(max(1, (int) config('ai.per_day')))->by('ai-day:'.$request->user()?->id)
                ->response(fn () => response()->json(['message' => 'You have reached today\'s limit of AI messages. It resets tomorrow.'], 429)),
        ]);
    }
}
