<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ChatTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    private function balasanNemotron(string $teks): array
    {
        return [
            'choices' => [
                ['message' => ['content' => $teks], 'finish_reason' => 'stop'],
            ],
        ];
    }

    public function test_pertanyaan_umum_dijawab_faq_tanpa_memanggil_ai(): void
    {
        Http::fake();

        $response = $this->postJson('/api/chat', ['message' => 'apa itu livora']);

        $response->assertOk()->assertJsonPath('data.source', 'faq');
        $this->assertStringContainsString(
            'bank sampah digital',
            (string) $response->json('data.reply'),
        );

        Http::assertNothingSent();
    }

    public function test_topik_baru_dikenali_faq(): void
    {
        Http::fake();

        $pencairan = $this->postJson('/api/chat', ['message' => 'berapa minimal pencairan']);
        $pencairan->assertOk()->assertJsonPath('data.source', 'faq');
        $this->assertStringContainsString(
            '100 koin',
            (string) $pencairan->json('data.reply'),
        );

        $tier = $this->postJson('/api/chat', ['message' => 'apa itu gold member']);
        $tier->assertOk()->assertJsonPath('data.source', 'faq');
        $this->assertStringContainsString(
            '100 kg',
            (string) $tier->json('data.reply'),
        );

        $rupiah = $this->postJson('/api/chat', ['message' => '1 koin berapa rupiah']);
        $rupiah->assertOk()->assertJsonPath('data.source', 'faq');
        $this->assertStringContainsString(
            'Rp 100',
            (string) $rupiah->json('data.reply'),
        );

        Http::assertNothingSent();
    }

    public function test_sapaan_dijawab_tanpa_memanggil_ai(): void
    {
        Http::fake();

        foreach (['halo', 'hai', 'assalamualaikum', 'apa kabar', 'makasih', 'kamu siapa'] as $pesan) {
            $response = $this->postJson('/api/chat', ['message' => $pesan]);
            $response->assertOk()->assertJsonPath('data.source', 'sapaan');
            $this->assertNotSame('', (string) $response->json('data.reply'));
        }

        Http::assertNothingSent();
    }

    public function test_pesan_di_luar_livora_ditolak_tanpa_ai(): void
    {
        Http::fake();

        // "harga bitcoin" sengaja tidak dipakai: kata "harga" sudah dikenali
        // FAQ harga sampah, jadi jawabannya tetap soal Livora.
        foreach (['siapa presiden indonesia', 'cara main mobile legends', 'zodiak aku apa'] as $pesan) {
            $response = $this->postJson('/api/chat', ['message' => $pesan]);
            $response->assertOk()->assertJsonPath('data.source', 'di_luar_topik');
        }

        Http::assertNothingSent();
    }

    public function test_pesan_livora_tidak_pernah_ditolak(): void
    {
        Http::fake();

        // Kata "obat" dan "hp rusak" ada di daftar luar topik, tapi pesan ini
        // membahas sampah dan aplikasi, jadi harus dijawab FAQ.
        $obat = $this->postJson('/api/chat', ['message' => 'obat nyamuk bekas termasuk sampah apa']);
        $obat->assertOk()->assertJsonPath('data.source', 'faq');

        $hp = $this->postJson('/api/chat', ['message' => 'hp rusak jadi tidak bisa scan qr']);
        $hp->assertOk();
        $this->assertContains(
            $hp->json('data.source'),
            ['faq', 'nemotron', 'fallback'],
        );
    }

    public function test_jawaban_ai_disimpan_di_cache_untuk_pertanyaan_sama(): void
    {
        config(['services.nvidia.key' => 'nvapi-uji']);
        Http::fake([
            '*integrate.api.nvidia.com*' => Http::response($this->balasanNemotron('Jawaban dari AI.')),
        ]);

        $pertama = $this->postJson('/api/chat', ['message' => 'pertanyaan unik uji cache']);
        $pertama->assertOk()
            ->assertJsonPath('data.source', 'nemotron')
            ->assertJsonPath('data.reply', 'Jawaban dari AI.');

        $kedua = $this->postJson('/api/chat', ['message' => 'pertanyaan unik uji cache']);
        $kedua->assertOk()
            ->assertJsonPath('data.source', 'nemotron')
            ->assertJsonPath('data.reply', 'Jawaban dari AI.');

        Http::assertSentCount(1);
    }

    public function test_riwayat_percakapan_tidak_memakai_cache(): void
    {
        config(['services.nvidia.key' => 'nvapi-uji']);
        Http::fake([
            '*integrate.api.nvidia.com*' => Http::response($this->balasanNemotron('Jawaban lanjutan.')),
        ]);

        $payload = [
            'message' => 'cerita unik lanjutan',
            'riwayat' => [['peran' => 'user', 'teks' => 'halo']],
        ];

        $this->postJson('/api/chat', $payload)->assertOk();
        $this->postJson('/api/chat', $payload)->assertOk();

        Http::assertSentCount(2);
    }

    public function test_ai_gagal_memberi_balasan_umum(): void
    {
        config(['services.nvidia.key' => 'nvapi-uji']);
        Http::fake([
            '*integrate.api.nvidia.com*' => Http::response(['error' => 'sibuk'], 503),
        ]);

        $response = $this->postJson('/api/chat', ['message' => 'pertanyaan unik gagal']);

        $response->assertOk()->assertJsonPath('data.source', 'fallback');
    }

    public function test_nemotron_menjawab_pertanyaan_yang_belum_dikenali(): void
    {
        config(['services.nvidia.key' => 'nvapi-uji']);
        Http::fake([
            '*integrate.api.nvidia.com*' => Http::response($this->balasanNemotron('Jawaban Nemotron.')),
        ]);

        $response = $this->postJson('/api/chat', ['message' => 'pertanyaan unik nemotron']);

        $response->assertOk()
            ->assertJsonPath('data.source', 'nemotron')
            ->assertJsonPath('data.reply', 'Jawaban Nemotron.');

        Http::assertSentCount(1);
    }

    public function test_gemini_tidak_dipanggil_lagi(): void
    {
        config(['services.nvidia.key' => 'nvapi-uji']);
        Http::fake([
            '*integrate.api.nvidia.com*' => Http::response(['error' => 'sibuk'], 503),
            '*' => Http::response(['error' => 'tidak dipakai'], 500),
        ]);

        $this->postJson('/api/chat', ['message' => 'pertanyaan unik tanpa gemini'])->assertOk();

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'generativelanguage'));
    }
}
