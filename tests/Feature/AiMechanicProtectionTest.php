<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\AiMechanicController;
use App\Models\Vehicle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AiMechanicProtectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.device.api_key' => 'test-device-key',
            'services.anthropic.api_key' => 'test-claude-key',
            'services.anthropic.per_vehicle_per_minute' => 2,
            'services.anthropic.per_minute' => 100,
            'services.anthropic.per_day' => 3,
        ]);

        // Claude palsu: tidak ada request keluar selama tes.
        $this->app->bind(AiMechanicController::class, fn () => new class extends AiMechanicController
        {
            protected function callClaude(array $context, Vehicle $vehicle): ?string
            {
                return 'Mobil dalam kondisi baik.';
            }
        });
    }

    private function vehicle(): Vehicle
    {
        return Vehicle::create([
            'brand' => 'Toyota', 'model' => 'Avanza', 'year' => 2020, 'nickname' => 'Tes', 'engine_name' => '1NR-VE',
        ]);
    }

    private function analyze(Vehicle $vehicle, ?string $key = 'test-device-key', array $body = [])
    {
        return $this->postJson("/api/vehicles/{$vehicle->id}/ai-mechanic", $body, $key ? ['X-API-Key' => $key] : []);
    }

    public function test_valid_request_returns_and_stores_explanation(): void
    {
        $this->analyze($this->vehicle(), body: ['dtc_codes' => ['P0301'], 'language' => 'id'])
            ->assertCreated()
            ->assertJsonPath('explanation', 'Mobil dalam kondisi baik.');

        $this->assertDatabaseCount('ai_diagnoses', 1);
    }

    public function test_requests_without_valid_key_do_not_use_quota(): void
    {
        $vehicle = $this->vehicle();

        for ($i = 0; $i < 5; $i++) {
            $this->analyze($vehicle, null)->assertUnauthorized();
            $this->analyze($vehicle, 'salah')->assertUnauthorized();
        }

        $this->analyze($vehicle)->assertCreated();
    }

    public function test_per_vehicle_limit(): void
    {
        $vehicle = $this->vehicle();
        $this->analyze($vehicle)->assertCreated();
        $this->analyze($vehicle)->assertCreated();
        $this->analyze($vehicle)->assertTooManyRequests()->assertJsonStructure(['error']);
    }

    public function test_daily_limit_covers_all_vehicles(): void
    {
        for ($i = 0; $i < 3; $i++) {
            $this->analyze($this->vehicle())->assertCreated();
        }

        $this->analyze($this->vehicle())
            ->assertTooManyRequests()
            ->assertJsonPath('error', 'Kuota AI Mechanic hari ini sudah habis - coba lagi besok.');
    }

    public function test_oversized_input_is_rejected(): void
    {
        $this->analyze($this->vehicle(), body: ['dtc_codes' => [str_repeat('A', 5000)]])->assertUnprocessable();
    }
}
