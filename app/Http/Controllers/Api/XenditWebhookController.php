<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\XenditPayoutService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Webhook payout Xendit (server-to-server, publik).
 *
 * Keamanan: header x-callback-token dibandingkan hash_equals dengan
 * services.xendit.callback_token.
 *
 * Webhook harus selalu dibalas 2xx selama payload sudah diterima, supaya
 * Xendit berhenti mengirim ulang. Payout yang tidak dikenal (misalnya event
 * uji dari dashboard atau payout yang dibuat manual) dicatat lalu diabaikan,
 * bukan dijadikan error, karena retry tidak akan pernah membuatnya cocok.
 */
class XenditWebhookController extends Controller
{
    public function __construct(
        private readonly XenditPayoutService $xendit,
    ) {}

    public function terima(Request $request)
    {
        $token = (string) $request->header('x-callback-token', '');
        $harapan = (string) config('services.xendit.callback_token');

        if ($harapan === '' || ! hash_equals($harapan, $token)) {
            Log::warning('Webhook payout Xendit ditolak: callback token tidak valid.');

            return response()->json([
                'status' => 'error',
                'message' => 'Callback token Xendit tidak valid.',
            ], 401);
        }

        $event = (string) $request->input('event', '');

        // v3 mengirim {event, data}. Sebagian konfigurasi lama mengirim
        // payload datar, jadi ambil data kalau ada, selain itu pakai root.
        $data = $request->input('data');
        $data = is_array($data) && $data !== [] ? $data : $request->all();

        // Normalisasi nama field dan status versi lama.
        if (! isset($data['payout_id']) && isset($data['id'])) {
            $data['payout_id'] = $data['id'];
        }

        if (strtoupper((string) ($data['status'] ?? '')) === 'COMPLETED') {
            $data['status'] = 'SUCCEEDED';
        }

        if (! isset($data['payout_id']) || (string) $data['payout_id'] === '') {
            Log::info('Webhook payout Xendit diabaikan: bukan payload payout', [
                'event' => $event,
            ]);

            return response()->noContent();
        }

        if (! str_starts_with($event, 'v3_payout.')) {
            Log::info('Webhook payout Xendit dengan event non-v3', [
                'event' => $event,
                'payout_id' => $data['payout_id'],
            ]);
        }

        try {
            $this->xendit->prosesStatus($data);
        } catch (RuntimeException|ValidationException $e) {
            // Payout tidak dikenal atau statusnya tidak bisa diproses lagi.
            // Balas 204 supaya Xendit tidak retry tanpa akhir.
            Log::warning('Webhook payout Xendit tidak diproses', [
                'event' => $event,
                'payout_id' => $data['payout_id'],
                'error' => $e->getMessage(),
            ]);

            return response()->noContent();
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'status' => 'error',
                'message' => 'Gagal memproses webhook payout.',
            ], 500);
        }

        return response()->noContent();
    }
}
