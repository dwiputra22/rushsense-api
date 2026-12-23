<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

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
        RateLimiter::for('ai-mechanic', function (Request $request) {
            $cfg = config('services.anthropic');
            $vehicle = $request->route('vehicle');
            $vehicleId = is_object($vehicle) ? $vehicle->getKey() : $vehicle;

            $tooMany = fn (string $message) => fn (Request $request, array $headers) =>
                response()->json(['error' => $message], 429, $headers);
            $busy = $tooMany('AI Mechanic sedang ramai - coba lagi sebentar.');

            return [
                Limit::perMinute($cfg['per_vehicle_per_minute'])->by("vehicle:{$vehicleId}")->response($busy),
                Limit::perMinute($cfg['per_minute'])->by('global-minute')->response($busy),
                Limit::perDay($cfg['per_day'])->by('global-day')
                    ->response($tooMany('Kuota AI Mechanic hari ini sudah habis - coba lagi besok.')),
            ];
        });
    }
}
