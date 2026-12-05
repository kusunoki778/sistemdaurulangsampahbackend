<?php

namespace App\Services;

use App\Models\FcmToken;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Pengirim notifikasi sistem HP (FCM HTTP v1) tanpa dependensi tambahan:
 *
 * 1. Autentikasi service account: bongkar JSON kredensial (.env
 *    FCM_SERVICE_ACCOUNT_JSON), rakit JWT RS256 ditandatangani pakai
 *    openssl (pola yang sama dengan GoogleTokenService), tukar dengan
 *    access token di OAuth2 Google (cache sampai ~50 menit).
 * 2. Kirim pesan ke endpoint messages:send per token perangkat.
 * 3. Token yang sudah tidak valid (UNREGISTERED/INVALID_ARGUMENT)
 *    dihapus otomatis supaya tabel tetap bersih.
 *
 * Kegagalan kirim TIDAK boleh menggagalkan transaksi utama: semua
 * pengecualian ditelan + dicatat ke log.
 */
class FcmService
{
    private const OAUTH_URL = 'https://oauth2.googleapis.com/token';

    private const SCOPE = 'https://www.googleapis.com/auth/firebase.messaging';

    private ?array $kredensial = null;

    /** Kirim notifikasi ke semua perangkat milik satu user. */
    public function kirimKeUser(int $userId, string $judul, string $isi, array $data = []): void
    {
        $this->kirimKeUserDetil($userId, $judul, $isi, $data);
    }

    /**
     * Sama seperti kirimKeUser, tetapi mengembalikan ringkasan hasil.
     * Dipakai command `fcm:tes` untuk diagnosa. Kegagalan tetap dicatat
     * ke log dan tidak pernah dilempar ke pemanggil transaksi.
     */
    public function kirimKeUserDetil(int $userId, string $judul, string $isi, array $data = []): array
    {
        $siap = $this->kesiapan();
        $hasil = [
            'siap' => $siap['siap'],
            'alasan' => $siap['alasan'],
            'token' => 0,
            'terkirim' => 0,
            'gagal' => 0,
            'dihapus' => 0,
        ];

        if (! $siap['siap']) {
            Log::error('FCM: kredensial tidak siap, notifikasi dilewati', [
                'user_id' => $userId,
                'alasan' => $siap['alasan'],
            ]);

            return $hasil;
        }

        try {
            $token = FcmToken::where('user_id', $userId)
                ->orderByDesc('terakhir_dipakai_at')
                ->pluck('token');
        } catch (\Throwable $e) {
            Log::error('FCM: gagal membaca token perangkat', ['user_id' => $userId, 'err' => $e->getMessage()]);
            $hasil['gagal'] = 1;

            return $hasil;
        }

        $hasil['token'] = $token->count();

        if ($token->isEmpty()) {
            Log::warning('FCM: user belum punya token perangkat', ['user_id' => $userId]);

            return $hasil;
        }

        foreach ($token as $deviceToken) {
            match ($this->kirim($deviceToken, $judul, $isi, $data)) {
                'ok' => $hasil['terkirim']++,
                'dihapus' => $hasil['dihapus']++,
                default => $hasil['gagal']++,
            };
        }

        return $hasil;
    }

    /** Kirim ke satu token, tangani token kadaluarsa, pulihkan access token 401. */
    private function kirim(string $deviceToken, string $judul, string $isi, array $data): string
    {
        try {
            $resHttp = $this->panggilFcm($deviceToken, $judul, $isi, $data);

            // Access token kedaluwarsa/dicabut: buang cache lalu coba sekali lagi.
            if ($resHttp->status() === 401) {
                Cache::forget('fcm_access_token');
                $resHttp = $this->panggilFcm($deviceToken, $judul, $isi, $data);
            }

            if ($resHttp->successful()) {
                FcmToken::where('token', $deviceToken)->update([
                    'terakhir_dipakai_at' => now(),
                ]);

                return 'ok';
            }

            $status = $resHttp->json('error.status', '');
            $kode = $resHttp->status();

            // Token mati / di-uninstall / format salah → buang dari tabel.
            if ($status === 'UNREGISTERED' || $kode === 404) {
                FcmToken::where('token', $deviceToken)->delete();

                return 'dihapus';
            }

            Log::error('FCM: server menolak pesan', [
                'status' => $status,
                'kode' => $kode,
                'pesan' => mb_substr((string) $resHttp->body(), 0, 300),
            ]);

            return 'gagal';
        } catch (\Throwable $e) {
            Log::error('FCM: gagal kirim ke token', ['err' => $e->getMessage()]);

            return 'gagal';
        }
    }

    /** Panggilan HTTP tunggal ke messages:send. */
    private function panggilFcm(string $deviceToken, string $judul, string $isi, array $data): Response
    {
        return Http::timeout(15)
            ->withToken($this->accessToken())
            ->post($this->urlKirim(), $this->pesan($deviceToken, $judul, $isi, $data));
    }

    /** Bangun payload messages:send (notifikasi + data + android prioritas). */
    private function pesan(string $deviceToken, string $judul, string $isi, array $data): array
    {
        return [
            'message' => [
                'token' => $deviceToken,
                'notification' => [
                    'title' => mb_substr($judul, 0, 100),
                    'body' => mb_substr($isi, 0, 200),
                ],
                // Seluruh nilai data wajib string.
                'data' => collect($data)->map(fn ($v) => (string) $v)->all(),
                'android' => [
                    'priority' => 'HIGH',
                    'notification' => [
                        'channel_id' => 'livora_transaksi',
                        'click_action' => 'FLUTTER_NOTIFICATION_CLICK',
                    ],
                ],
            ],
        ];
    }

    private function urlKirim(): string
    {
        $projectId = $this->kredensial()['project_id'] ?? '';

        return "https://fcm.googleapis.com/v1/projects/{$projectId}/messages:send";
    }

    /** Access token OAuth2 dengan cache (hidup ±1 jam, kita pakai 50 menit). */
    private function accessToken(): string
    {
        $cached = Cache::get('fcm_access_token');

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $kred = $this->kredensial();
        $now = time();
        $jwt = $this->jwtServiceAccount(
            [
                'iss' => $kred['client_email'],
                'scope' => self::SCOPE,
                'aud' => self::OAUTH_URL,
                'iat' => $now,
                'exp' => $now + 3600,
            ],
            $kred['private_key'],
        );

        $res = Http::asForm()->post(self::OAUTH_URL, [
            'grant_type' => 'urn:ietf:params:oauth:grant-type:jwt-bearer',
            'assertion' => $jwt,
        ]);

        if (! $res->successful()) {
            throw new \Exception('OAuth2 FCM gagal: '.$res->status().' '.substr($res->body(), 0, 200));
        }

        $token = (string) ($res->json('access_token') ?? '');
        $expire = (int) ($res->json('expires_in') ?? 3600);

        if ($token === '') {
            throw new \Exception('OAuth2 FCM tidak mengembalikan access_token.');
        }

        Cache::put('fcm_access_token', $token, now()->addSeconds(max(60, $expire - 600)));

        return $token;
    }

    /**
     * JWT RS256 ditandatangani private key service account.
     * Sama pola verifikasi Google: base64url + openssl_sign SHA256.
     */
    private function jwtServiceAccount(array $klaim, string $privateKey): string
    {
        $b64 = fn (string $d): string => rtrim(strtr(base64_encode($d), ['+' => '-', '/' => '_']), '=');

        $header = $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT']));
        $payload = $b64(json_encode($klaim));
        $bagian = $header.'.'.$payload;

        $kunci = openssl_pkey_get_private($privateKey);
        if ($kunci === false) {
            throw new \Exception('Private key FCM tidak valid: '.openssl_error_string());
        }

        openssl_sign($bagian, $tanda, $kunci, OPENSSL_ALGO_SHA256);

        return $bagian.'.'.$b64($tanda);
    }

    /** Muat kredensial JSON dari .env; null bila file belum ada. */
    private function kredensial(): ?array
    {
        if ($this->kredensial !== null) {
            return $this->kredensial;
        }

        $path = trim((string) config('services.fcm.service_account_json', ''));

        if ($path === '') {
            $path = storage_path('app/firebase/fcm-service-account.json');
        } else {
            $path = str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);

            // Path relatif dihitung dari root backend. Path absolut dipakai
            // apa adanya, termasuk Secret File Render di /etc/secrets.
            $absolut = str_starts_with($path, DIRECTORY_SEPARATOR)
                || preg_match('/^[A-Za-z]:[\\\\\\/]/', $path) === 1;

            if (! $absolut) {
                $path = base_path($path);
            }
        }

        if (! is_file($path)) {
            return null;
        }

        $isi = json_decode((string) file_get_contents($path), true);

        if (! is_array($isi) || empty($isi['private_key']) || empty($isi['project_id'])) {
            throw new \Exception('Service account FCM tidak valid (field wajib kurang).');
        }

        $this->kredensial = $isi;

        return $this->kredensial;
    }

    /**
     * Ringkasan kesiapan FCM tanpa membocorkan isi kredensial.
     * Dipakai `/api/health` dan command `fcm:tes`.
     */
    public function kesiapan(): array
    {
        try {
            $kred = $this->kredensial();

            if ($kred === null) {
                return ['siap' => false, 'alasan' => 'file service account FCM tidak ditemukan'];
            }

            return ['siap' => true, 'alasan' => null, 'project_id' => $kred['project_id'] ?? null];
        } catch (\Throwable $e) {
            return ['siap' => false, 'alasan' => $e->getMessage()];
        }
    }
}
