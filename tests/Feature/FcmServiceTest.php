<?php

namespace Tests\Feature;

use App\Models\FcmToken;
use App\Models\User;
use App\Services\FcmService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Jalur notifikasi FCM backend: kesiapan kredensial, pengiriman, pembersihan
 * token mati, dan pemulihan access token saat OAuth membalas 401.
 * Semua HTTP dibungkus fake supaya tidak memanggil Google/Xendit nyata.
 */
class FcmServiceTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $berkasSementara = [];

    protected function tearDown(): void
    {
        foreach ($this->berkasSementara as $berkas) {
            if (is_file($berkas)) {
                unlink($berkas);
            }
        }

        parent::tearDown();
    }

    /** Tulis service account uji (kunci RSA asli) ke berkas sementara. */
    private function pasangKredensial(): void
    {
        // Windows/Laragon tidak menemukan openssl.cnf default; config eksplisit
        // agar kunci bisa dibuat lalu dibaca kembali oleh FcmService.
        $opsi = ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA];
        $cnf = dirname((string) php_ini_loaded_file()).DIRECTORY_SEPARATOR.'extras'
            .DIRECTORY_SEPARATOR.'ssl'.DIRECTORY_SEPARATOR.'openssl.cnf';
        if (is_file($cnf)) {
            $opsi['config'] = $cnf;
        }

        $kunci = openssl_pkey_new($opsi);
        $this->assertNotFalse($kunci, 'Gagal membuat kunci RSA uji.');
        openssl_pkey_export($kunci, $privateKey, null, $opsi);
        $this->assertNotEmpty($privateKey, 'Gagal mengekspor kunci RSA uji.');

        $berkas = tempnam(sys_get_temp_dir(), 'fcm-uji-').'.json';
        file_put_contents($berkas, json_encode([
            'project_id' => 'livora-uji',
            'client_email' => 'uji@livora-uji.iam.gserviceaccount.com',
            'private_key' => $privateKey,
        ]));

        $this->berkasSementara[] = $berkas;
        config(['services.fcm.service_account_json' => $berkas]);
    }

    private function fakeHttp(array $fcm = []): void
    {
        Http::fake(array_merge([
            'https://oauth2.googleapis.com/token' => Http::response([
                'access_token' => 'token-akses-uji',
                'expires_in' => 3600,
            ]),
            'https://fcm.googleapis.com/*' => Http::response(['name' => 'projects/livora-uji/messages/1']),
        ], $fcm));
    }

    private function buatToken(User $user, string $token = 'token-perangkat-uji-1234567890'): FcmToken
    {
        return FcmToken::create([
            'user_id' => $user->id,
            'token' => $token,
            'platform' => 'android',
            'terakhir_dipakai_at' => now()->subDay(),
        ]);
    }

    public function test_kesiapan_menandai_kredensial_hilang(): void
    {
        config(['services.fcm.service_account_json' => '/tidak/ada/fcm.json']);

        $hasil = app(FcmService::class)->kesiapan();

        $this->assertFalse($hasil['siap']);
        $this->assertNotEmpty($hasil['alasan']);
    }

    public function test_tidak_kirim_saat_kredensial_belum_ada(): void
    {
        config(['services.fcm.service_account_json' => '/tidak/ada/fcm.json']);
        Http::fake();

        $user = User::factory()->create(['role' => 'user']);
        $this->buatToken($user);

        $hasil = app(FcmService::class)->kirimKeUserDetil($user->id, 'Judul', 'Isi');

        $this->assertFalse($hasil['siap']);
        $this->assertSame(0, $hasil['terkirim']);
        Http::assertNothingSent();
    }

    public function test_mengirim_dan_menyegarkan_terakhir_dipakai(): void
    {
        $this->pasangKredensial();
        $this->fakeHttp();

        $user = User::factory()->create(['role' => 'user']);
        $token = $this->buatToken($user);

        $hasil = app(FcmService::class)->kirimKeUserDetil($user->id, 'Judul', 'Isi');

        $this->assertSame(1, $hasil['token']);
        $this->assertSame(1, $hasil['terkirim']);
        $this->assertSame(0, $hasil['gagal']);

        $this->assertTrue($token->fresh()->terakhir_dipakai_at->greaterThan(now()->subMinute()));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'messages:send'));
    }

    public function test_menghapus_token_yang_unregistered(): void
    {
        $this->pasangKredensial();
        $this->fakeHttp([
            'https://fcm.googleapis.com/*' => Http::response(['error' => ['status' => 'UNREGISTERED']], 404),
        ]);

        $user = User::factory()->create(['role' => 'user']);
        $this->buatToken($user);

        $hasil = app(FcmService::class)->kirimKeUserDetil($user->id, 'Judul', 'Isi');

        $this->assertSame(1, $hasil['dihapus']);
        $this->assertSame(0, FcmToken::where('user_id', $user->id)->count());
    }

    public function test_ulang_sekali_saat_access_token_401(): void
    {
        $this->pasangKredensial();
        $this->fakeHttp([
            'https://fcm.googleapis.com/*' => Http::sequence()->pushStatus(401)->push(['name' => 'ok'], 200),
        ]);

        $user = User::factory()->create(['role' => 'user']);
        $this->buatToken($user);

        $hasil = app(FcmService::class)->kirimKeUserDetil($user->id, 'Judul', 'Isi');

        $this->assertSame(1, $hasil['terkirim']);
        $this->assertSame(0, $hasil['gagal']);
    }
}
