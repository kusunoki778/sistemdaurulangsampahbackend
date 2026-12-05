<?php

use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AdminPermintaanRewardController;
use App\Http\Controllers\Api\AdminTransaksiSetorController;
use App\Http\Controllers\Api\ArtikelController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CaptchaController;
use App\Http\Controllers\Api\ChatController;
use App\Http\Controllers\Api\DailyLoginController;
use App\Http\Controllers\Api\FcmTokenController;
use App\Http\Controllers\Api\JenisSampahController;
use App\Http\Controllers\Api\KategoriSampahController;
use App\Http\Controllers\Api\MissionController;
use App\Http\Controllers\Api\PermintaanRewardController;
use App\Http\Controllers\Api\PesanKontakController;
use App\Http\Controllers\Api\QuizController;
use App\Http\Controllers\Api\RewardController;
use App\Http\Controllers\Api\TransaksiSetorController;
use App\Http\Controllers\Api\TurnstileController;
use App\Http\Controllers\Api\WalletController;
use App\Http\Controllers\Api\XenditWebhookController;
use App\Services\FcmService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes - Livora Backend
|--------------------------------------------------------------------------
|
| Klasifikasi keamanan:
| - Publik       : bisa diakses siapa saja tanpa login
| - auth:sanctum : wajib menyertakan Bearer token hasil login
| - admin        : auth:sanctum + role admin
|
*/

// Health check (publik) — sekalian menandai status database agar ping
// monitor (UptimeRobot) membantu menjaga koneksi tetap hangat.
Route::get('/health', function () {
    $database = 'disconnected';
    try {
        DB::select('SELECT 1');
        $database = 'connected';
    } catch (Throwable $e) {
        // Database belum siap — health tetap 200 agar monitor tidak salah alarm.
    }

    // Kesiapan FCM ditampilkan agar kegagalan kredensial tidak lagi senyap;
    // isi kredensial tetap tidak pernah dikirim.
    $fcm = app(FcmService::class)->kesiapan();

    return response()->json([
        'status' => 'success',
        'message' => 'Livora API Backend is running!',
        'database' => $database,
        'fcm' => $fcm['siap'] ? 'ready' : 'not-ready',
        'fcm_alasan' => $fcm['siap'] ? null : $fcm['alasan'],
        'gemini' => (string) env('GEMINI_API_KEY') !== '' ? 'configured' : 'missing',
        'nvidia' => (string) config('services.nvidia.key') !== '' ? 'configured' : 'missing',
        'timestamp' => now()->toIso8601String(),
    ]);
});

// DEBUG SEMENTARA — hapus setelah masalah lokasi IP Gemini selesai.
// Menampilkan IP egress container + geo, lalu memanggil Gemini sekali
// untuk menyalin status HTTP-nya. Kunci tidak pernah ikut dikirim.
Route::get('/debug/egress', function () {
    $hasil = ['ip' => null, 'geo' => null, 'gemini' => null];

    try {
        $ip = Http::timeout(5)->get('https://api.ipify.org?format=json');
        $hasil['ip'] = $ip->json('ip');
    } catch (Throwable $e) {
        $hasil['ip'] = 'gagal: '.$e->getMessage();
    }

    if ($hasil['ip']) {
        try {
            $geo = Http::timeout(5)->get('https://ipapi.co/'.$hasil['ip'].'/json/');
            $hasil['geo'] = [
                'kota' => $geo->json('city'),
                'region' => $geo->json('region'),
                'negara' => $geo->json('country_name'),
                'penyedia' => $geo->json('org'),
            ];
        } catch (Throwable $e) {
            $hasil['geo'] = 'gagal: '.$e->getMessage();
        }
    }

    $key = (string) env('GEMINI_API_KEY');
    if ($key !== '') {
        try {
            $r = Http::connectTimeout(3)->timeout(8)
                ->withHeaders(['x-goog-api-key' => $key])
                ->post('https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash:generateContent', [
                    'contents' => [['parts' => [['text' => 'halo']]]],
                    'generationConfig' => ['maxOutputTokens' => 60, 'thinkingConfig' => ['thinkingBudget' => 0]],
                ]);
            $hasil['gemini'] = [
                'http' => $r->status(),
                'pesan' => mb_substr((string) $r->json('error.message', $r->json('candidates.0.content.parts.0.text', '')), 0, 200),
            ];
        } catch (Throwable $e) {
            $hasil['gemini'] = ['http' => null, 'pesan' => 'gagal: '.$e->getMessage()];
        }
    } else {
        $hasil['gemini'] = ['http' => null, 'pesan' => 'GEMINI_API_KEY kosong'];
    }

    // Probe Nemotron: POST sekali, salin status + pesan error saja
    // (body error tidak memuat kunci). Dua varian payload: matikan
    // reasoning (vLLM chat_template_kwargs) vs bawaan.
    $nvKey = (string) config('services.nvidia.key');
    $nvModel = (string) config('services.nvidia.model');
    $hasil['nvidia'] = ['model' => $nvModel];
    if ($nvKey !== '') {
        foreach (['non-thinking' => ['chat_template_kwargs' => ['enable_thinking' => false]], 'default' => []] as $nama => $extra) {
            try {
                $r = Http::connectTimeout(3)->timeout(15)
                    ->withHeaders(['Authorization' => 'Bearer '.$nvKey])
                    ->post('https://integrate.api.nvidia.com/v1/chat/completions', array_merge([
                        'model' => $nvModel,
                        'messages' => [['role' => 'user', 'content' => 'sebutkan 3 jenis sampah daur ulang']],
                        'max_tokens' => 300,
                    ], $extra));
                $hasil['nvidia'][$nama] = [
                    'http' => $r->status(),
                    'finish' => $r->json('choices.0.finish_reason'),
                    'pesan' => mb_substr((string) ($r->json('error.message') ?? $r->json('choices.0.message.content') ?? $r->body()), 0, 300),
                ];
            } catch (Throwable $e) {
                $hasil['nvidia'][$nama] = ['pesan' => 'gagal: '.$e->getMessage()];
            }
        }
    } else {
        $hasil['nvidia']['pesan'] = 'NVIDIA_API_KEY kosong';
    }

    return response()->json($hasil);
});

// 1. AUTHENTICATION (publik)
// Login & register dibatasi 5x per menit per IP — memperlambat brute force
// password dan pembuatan akun massal (forgot/reset sudah throttle di bawah).
Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:5,1');
Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:5,1');
// Login Google (Firebase ID token) — throttle 10x/mnt (verifikasi butuh
// fetch JWKS sekali, sisanya lokal).
Route::post('/auth/google', [AuthController::class, 'loginGoogle'])->middleware('throttle:10,1');
Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:10,1');
Route::post('/auth/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:10,1');
// Captcha admin: dibatasi agar pembuatan soal tidak dibanjiri bot.
Route::get('/auth/captcha', [CaptchaController::class, 'show'])->middleware('throttle:30,1');

// Konfigurasi verifikasi keamanan login admin: memberi tahu halaman login
// apakah Turnstile aktif dan site key publik mana yang dipakai. Secret key
// tidak pernah dikirim ke klien.
Route::get('/auth/verifikasi-keamanan', [TurnstileController::class, 'show'])
    ->middleware('throttle:60,1');

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::post('/auth/profile', [AuthController::class, 'updateProfile']);
    Route::post('/auth/avatar', [AuthController::class, 'avatar']);
    Route::post('/auth/change-password', [AuthController::class, 'changePassword']);
});

// 2. KATALOG SAMPAH, STATISTIK & EDUKASI (publik)
Route::get('/stats', [AdminController::class, 'publicStats']);
Route::get('/kategori-sampah', [KategoriSampahController::class, 'index']);
Route::get('/jenis-sampah', [JenisSampahController::class, 'index']);

Route::get('/artikels', [ArtikelController::class, 'index']);
Route::get('/artikels/{slug}', [ArtikelController::class, 'show']);

// 3. WALLET & TRANSAKSI KOIN (user login)
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/wallet', [WalletController::class, 'show']);
    Route::get('/transaksi-koin', [WalletController::class, 'transaksiKoin']);

    // Token notifikasi sistem HP (FCM) — daftar saat login, lepas saat logout.
    Route::post('/fcm-token', [FcmTokenController::class, 'simpan']);
    Route::delete('/fcm-token', [FcmTokenController::class, 'hapus']);
});

// 4. SETOR SAMPAH OFFLINE (Direct Drop-Off)
// Admin yang menginput berat di drop point; user hanya memindai QR dan
// mengonfirmasi nominal. Pengajuan mandiri dari user sudah dipensiunkan.
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/transaksi-setor', [TransaksiSetorController::class, 'index']);
    Route::post('/transaksi-setor/scan', [TransaksiSetorController::class, 'scan'])->middleware('throttle:60,1');
    Route::post('/transaksi-setor/konfirmasi', [TransaksiSetorController::class, 'konfirmasi'])->middleware('throttle:60,1');
    Route::get('/transaksi-setor/{id}', [TransaksiSetorController::class, 'show']);
});

// 6. CHAT (publik, rate-limited)
Route::post('/chat', [ChatController::class, 'chat'])->middleware('throttle:10,1');

// WEBHOOK Xendit payout (publik, server-to-server; keamanan = x-callback-token).
Route::post('/xendit/webhook', [XenditWebhookController::class, 'terima'])
    ->middleware('throttle:120,1');
// Katalog reward bersifat publik (bisa dilihat tanpa login)
Route::get('/rewards', [RewardController::class, 'index']);
Route::get('/rewards/{id}', [RewardController::class, 'show']);

Route::middleware('auth:sanctum')->group(function () {
    // User klaim reward + kupon pickup
    Route::post('/permintaan-reward', [PermintaanRewardController::class, 'store']);
    Route::get('/permintaan-reward', [PermintaanRewardController::class, 'index']);
    Route::get('/permintaan-reward/{id}', [PermintaanRewardController::class, 'show']);
    Route::post('/permintaan-reward/konversi-saldo', [PermintaanRewardController::class, 'konversiSaldo']);
    Route::post('/permintaan-reward/{id}/bayar-sandbox', [PermintaanRewardController::class, 'bayarSandbox']);
    Route::post('/permintaan-reward/{id}/xendit-payout', [PermintaanRewardController::class, 'xenditPayout'])
        ->middleware('throttle:30,1');
    Route::post('/permintaan-reward/{id}/xendit-cek', [PermintaanRewardController::class, 'xenditCekStatus'])
        ->middleware('throttle:60,1');

    // QR pickup reward (dipindai user di titik pengambilan)
    Route::post('/permintaan-reward/scan', [PermintaanRewardController::class, 'scan'])
        ->middleware('throttle:30,1');
    Route::post('/permintaan-reward/konfirmasi', [PermintaanRewardController::class, 'konfirmasi'])
        ->middleware('throttle:30,1');

    // Struk reward (payout digital = Simulasi; admin juga boleh melihat)
    Route::get('/permintaan-reward/{id}/struk', [PermintaanRewardController::class, 'struk']);
});

// 6. GAMIFIKASI (user login)
Route::middleware('auth:sanctum')->group(function () {
    // Daily Login dipensiunkan: hadiah login harian sekarang masuk ke Misi
    // ("Login Harian") supaya admin bisa mengatur nominal dan statusnya dari
    // CMS. Endpoint lama sengaja dibiarkan tetap ada agar build APK lama yang
    // belum diperbarui tidak error saat dipakai.
    Route::post('/daily-login', [DailyLoginController::class, 'claim']);
    Route::get('/daily-login/status', [DailyLoginController::class, 'status']);

    // Daily Quiz
    Route::get('/quizzes/daily', [QuizController::class, 'daily']);
    Route::get('/quizzes/{id}/soal', [QuizController::class, 'soalKuis']);
    Route::post('/quizzes/{id}/submit', [QuizController::class, 'submit']);
    Route::get('/quizzes/history', [QuizController::class, 'history']);

    // Missions
    Route::get('/missions', [MissionController::class, 'index']);
    Route::post('/missions/{id}/claim', [MissionController::class, 'claim']);
});

// 7. PESAN KONTAK (publik kirim, admin baca)
Route::post('/pesan-kontak', [PesanKontakController::class, 'store'])->middleware('throttle:5,1');

// 8. ADMIN CMS (auth:sanctum + role admin)
Route::prefix('admin')
    ->middleware(['auth:sanctum', 'admin', 'audit.admin'])
    ->group(function () {
        // Dashboard Stats
        Route::get('/stats', [AdminController::class, 'stats']);

        // Manajemen User
        Route::get('/users', [AdminController::class, 'getUsers']);

        // Master Data: Kategori Sampah
        Route::get('/kategori-sampah', [AdminController::class, 'kategoriIndex']);
        Route::post('/kategori-sampah', [AdminController::class, 'kategoriStore']);
        Route::put('/kategori-sampah/{id}', [AdminController::class, 'kategoriUpdate']);
        Route::delete('/kategori-sampah/{id}', [AdminController::class, 'kategoriDestroy']);

        // Master Data: Jenis Sampah
        Route::get('/jenis-sampah', [AdminController::class, 'jenisSampahIndex']);
        Route::post('/jenis-sampah', [AdminController::class, 'jenisSampahStore']);
        Route::put('/jenis-sampah/{id}', [AdminController::class, 'jenisSampahUpdate']);
        Route::delete('/jenis-sampah/{id}', [AdminController::class, 'jenisSampahDestroy']);

        // Master Data: Rewards
        Route::get('/rewards', [AdminController::class, 'rewardIndex']);
        Route::post('/rewards', [AdminController::class, 'rewardStore']);
        Route::put('/rewards/{id}', [AdminController::class, 'rewardUpdate']);
        Route::delete('/rewards/{id}', [AdminController::class, 'rewardDestroy']);

        // Master Data: Quizzes
        Route::get('/quizzes', [AdminController::class, 'quizIndex']);
        Route::post('/quizzes', [AdminController::class, 'quizStore']);
        Route::get('/quizzes/{id}', [AdminController::class, 'quizShow']);
        Route::put('/quizzes/{id}', [AdminController::class, 'quizUpdate']);
        Route::delete('/quizzes/{id}', [AdminController::class, 'quizDestroy']);

        // Master Data: Soal Kuis (bersarang di kuis)
        Route::post('/quizzes/{quizId}/soal', [AdminController::class, 'soalStore']);
        Route::put('/quizzes/{quizId}/soal/{id}', [AdminController::class, 'soalUpdate']);
        Route::delete('/quizzes/{quizId}/soal/{id}', [AdminController::class, 'soalDestroy']);

        // Master Data: Missions
        Route::get('/missions', [AdminController::class, 'missionIndex']);
        Route::post('/missions', [AdminController::class, 'missionStore']);
        Route::put('/missions/{id}', [AdminController::class, 'missionUpdate']);
        Route::delete('/missions/{id}', [AdminController::class, 'missionDestroy']);

        // Verifikasi Setor Sampah (admin input di drop point + QR konfirmasi)
        Route::get('/transaksi-setor', [AdminTransaksiSetorController::class, 'index']);
        Route::post('/transaksi-setor', [AdminTransaksiSetorController::class, 'store']);
        Route::post('/transaksi-setor/{id}/qr', [AdminTransaksiSetorController::class, 'reissueQr']);
        Route::post('/transaksi-setor/{id}/selesaikan', [AdminTransaksiSetorController::class, 'selesaikan']);
        Route::post('/transaksi-setor/{id}/batalkan', [AdminTransaksiSetorController::class, 'batalkan']);

        // Verifikasi Permintaan Reward (kupon + QR pickup)
        Route::get('/permintaan-reward', [AdminPermintaanRewardController::class, 'index']);
        Route::get('/permintaan-reward/pengaturan', [AdminPermintaanRewardController::class, 'pengaturan']);
        Route::put('/permintaan-reward/pengaturan', [AdminPermintaanRewardController::class, 'simpanPengaturan']);
        Route::get('/permintaan-reward/kupon/{kode}', [AdminPermintaanRewardController::class, 'cariKupon']);
        Route::post('/permintaan-reward/{id}/qr', [AdminPermintaanRewardController::class, 'terbitkanQr']);
        Route::post('/permintaan-reward/{id}/proses', [AdminPermintaanRewardController::class, 'proses']);
        Route::post('/permintaan-reward/{id}/selesai', [AdminPermintaanRewardController::class, 'selesai']);
        Route::post('/permintaan-reward/{id}/gagal', [AdminPermintaanRewardController::class, 'tandaiGagal']);
        Route::post('/permintaan-reward/{id}/batalkan', [AdminPermintaanRewardController::class, 'batalkan']);

        // Pesan Kontak
        Route::get('/pesan-kontak', [PesanKontakController::class, 'adminIndex']);
        Route::post('/pesan-kontak/{id}/read', [PesanKontakController::class, 'markRead']);
        Route::delete('/pesan-kontak/{id}', [PesanKontakController::class, 'destroy']);

        // Artikel Management
        Route::get('/artikels', [ArtikelController::class, 'adminIndex']);
        Route::post('/artikels', [ArtikelController::class, 'store']);
        Route::put('/artikels/{id}', [ArtikelController::class, 'update']);
        Route::delete('/artikels/{id}', [ArtikelController::class, 'destroy']);
    });
