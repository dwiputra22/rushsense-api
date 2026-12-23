<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AiDiagnosis;
use App\Models\Vehicle;
use Anthropic\Client;
use Anthropic\Core\Exceptions\APIConnectionException;
use Anthropic\Core\Exceptions\APIStatusException;
use Anthropic\Core\Exceptions\AuthenticationException;
use Anthropic\Core\Exceptions\InternalServerException;
use Anthropic\Core\Exceptions\RateLimitException;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class AiMechanicController extends Controller
{
    public function analyze(Request $request, Vehicle $vehicle)
    {
        $data = $request->validate([
            'dtc_codes' => 'nullable|array|max:100',
            'dtc_codes.*' => 'string|max:100',
            'anomalies' => 'nullable|array|max:100',
            'anomalies.*.label' => 'required_with:anomalies|string|max:100',
            'anomalies.*.actual_value' => 'required_with:anomalies|numeric',
            'anomalies.*.expected_mean' => 'required_with:anomalies|numeric',
            'anomalies.*.severity' => 'required_with:anomalies|string|max:100',
            'health_score' => 'nullable|integer|min:0|max:100',
            'recent_avg_fuel_consumption' => 'nullable|numeric',
            'recent_eco_score' => 'nullable|integer',
            'drift_signals' => 'nullable|array|max:100',
            'drift_signals.*.sensor_label' => 'required_with:drift_signals|string|max:100',
            'drift_signals.*.state_label' => 'required_with:drift_signals|string|max:100',
            'drift_signals.*.old_mean' => 'required_with:drift_signals|numeric',
            'drift_signals.*.new_mean' => 'required_with:drift_signals|numeric',
            'drift_signals.*.change_percent' => 'required_with:drift_signals|numeric',
            'drift_signals.*.direction' => 'required_with:drift_signals|string|max:100',
            'language' => 'nullable|in:id,en',
        ]);

        $model = config('services.anthropic.model');

        if (!config('services.anthropic.api_key')) {
            return response()->json([
                'error' => 'ANTHROPIC_API_KEY belum diset di backend - fitur AI Mechanic butuh Claude.',
            ], 500);
        }

        @set_time_limit((int) config('services.anthropic.timeout', 120) + 15);

        try {
            $explanation = $this->callClaude($data, $vehicle);
        } catch (AuthenticationException $e) {
            Log::error('AI Mechanic (Claude) auth error: ' . $e->getMessage());
            return response()->json(['error' => 'API key Claude di backend tidak valid.'], 502);
        } catch (RateLimitException $e) {
            return response()->json(['error' => 'AI Mechanic sedang ramai - coba lagi sebentar.'], 429);
        } catch (InternalServerException $e) {
            Log::warning('AI Mechanic (Claude) server error: ' . $e->getMessage());
            return response()->json(['error' => 'Server AI sedang sibuk - coba lagi sebentar.'], 503);
        } catch (APIStatusException $e) {
            Log::warning('AI Mechanic (Claude) API error: ' . $e->getMessage());
            return response()->json(['error' => 'AI di server gagal memproses permintaan.'], 502);
        } catch (APIConnectionException $e) {
            Log::warning('AI Mechanic (Claude) connection error: ' . $e->getMessage());
            return response()->json(['error' => 'AI di server tidak merespons - coba lagi.'], 504);
        }

        if ($explanation === null) {
            return response()->json(['error' => 'AI tidak dapat menganalisa data ini - coba lagi.'], 502);
        }

        $diagnosis = $vehicle->aiDiagnoses()->create([
            'input_context' => $data + ['_model' => $model],
            'explanation' => $explanation,
        ]);

        return response()->json($diagnosis, 201);
    }

    public function history(Vehicle $vehicle)
    {
        return $vehicle->aiDiagnoses()->orderByDesc('created_at')->limit(20)->get();
    }

    protected function callClaude(array $context, Vehicle $vehicle): ?string
    {
        $cfg = config('services.anthropic');

        $client = new Client(
            apiKey: $cfg['api_key'],
            requestOptions: [
                'transporter' => new GuzzleClient(['timeout' => (float) $cfg['timeout']]),
                'maxRetries' => 1,
            ],
        );

        $language = ($context['language'] ?? 'id') === 'en' ? 'English' : 'Bahasa Indonesia';

        $message = $client->beta->messages->create(
            model: $cfg['model'],
            maxTokens: 16000,
            // Bila model menolak, server otomatis mencoba model cadangan yang direkomendasikan.
            fallbacks: 'default',
            betas: ['server-side-fallback-2026-07-01'],
            outputConfig: ['effort' => 'medium'],
            system: 'Anda asisten mekanik mobil untuk pengemudi di Indonesia. '
                . "Jawab HANYA dalam {$language}, teks biasa tanpa markdown, "
                . 'dan jangan mengarang fakta di luar data yang diberikan.',
            messages: [
                ['role' => 'user', 'content' => $this->buildPrompt($context, $vehicle)],
            ],
        );

        if ($message->stopReason === 'refusal') {
            Log::warning('AI Mechanic (Claude) refused the request.');
            return null;
        }

        $text = '';
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $text .= $block->text;
            }
        }
        $text = trim($text);

        return $text === '' ? null : $text;
    }

    protected function buildPrompt(array $context, Vehicle $vehicle): string
    {
        $vehicleDesc = trim(implode(' ', array_filter([$vehicle->brand, $vehicle->model, $vehicle->year])));
        if (!empty($vehicle->engine_name)) {
            $vehicleDesc .= " ({$vehicle->engine_name})";
        }

        $dtcList = empty($context['dtc_codes'])
            ? 'Tidak ada kode error aktif.'
            : 'Kode error aktif: ' . implode(', ', $context['dtc_codes']) . '.';

        $anomalyLines = [];
        foreach ($context['anomalies'] ?? [] as $a) {
            $anomalyLines[] = "- {$a['label']}: nilai saat ini {$a['actual_value']}, "
                . "biasanya sekitar {$a['expected_mean']} untuk mobil ini (tingkat: {$a['severity']}).";
        }
        $anomalyText = empty($anomalyLines) ? 'Tidak ada anomali sensor.' : implode("\n", $anomalyLines);

        $healthScore = $context['health_score'] ?? 'tidak diketahui';

        $driftLines = [];
        foreach ($context['drift_signals'] ?? [] as $d) {
            $driftLines[] = "- {$d['sensor_label']} saat {$d['state_label']}: {$d['direction']} "
                . round($d['change_percent'], 1) . "% dibanding baseline lama "
                . "(dari {$d['old_mean']} ke {$d['new_mean']}).";
        }
        $driftText = empty($driftLines)
            ? 'Belum ada tren jangka panjang yang cukup data untuk dianalisa.'
            : implode("\n", $driftLines);

        return <<<PROMPT
        Anda adalah mekanik berpengalaman yang menjelaskan kondisi kendaraan
        ke pemilik awam (bukan mekanik) dengan bahasa yang jelas dan
        tidak menakut-nakuti secara berlebihan.

        Kendaraan: {$vehicleDesc}
        Vehicle Health Score: {$healthScore}/100
        {$dtcList}

        Anomali sensor dibanding kebiasaan normal mobil ini sendiri (baseline
        dipelajari dari riwayat berkendara mobil ini, BUKAN standar pabrik):
        {$anomalyText}

        Tren jangka panjang - baseline mobil ini SENDIRI yang bergeser dari
        waktu ke waktu (bukan penyimpangan hari ini, tapi "normal"-nya yang
        berubah pelan, mis. indikasi aki menua atau masalah berkembang):
        {$driftText}

        Tulis 3-6 kalimat:
        1. Ringkas kondisi kendaraan secara keseluruhan.
        2. Kalau ada DTC/anomali, jelaskan kemungkinan penyebab paling umum
           (bukan pasti - ini indikasi, sampaikan sebagai kemungkinan).
        3. Kalau ada tren jangka panjang, jelaskan apa artinya (mis. drift
           voltase turun = kemungkinan aki mulai menua) - ini yang
           membedakan dari sekadar cek kondisi sesaat.
        4. Sarankan langkah berikutnya yang wajar (pantau, servis rutin, atau
           segera ke bengkel - sesuaikan urgensi dengan data).

        Jangan mengarang kode/istilah yang tidak disebutkan di atas. Kalau
        data terlalu sedikit untuk kesimpulan yang berarti, katakan itu
        dengan jujur alih-alih memaksakan diagnosa.
        PROMPT;
    }
}
