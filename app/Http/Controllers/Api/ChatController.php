<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\JenisSampah;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Chatbot Livora: pertanyaan user dijawab berlapis, dari yang paling murah
 * ke yang paling mahal.
 *
 * 1. Obrolan ringan (sapaan, kabar, terima kasih, pamit, candaan). Dijawab
 *    langsung dari kode, tanpa AI, supaya cepat dan gratis.
 * 2. FAQ berbasis kata kunci untuk semua yang ada di Livora. Tidak perlu
 *    key, selalu hidup.
 * 3. Penolakan cepat untuk pesan yang jelas di luar Livora, juga tanpa AI.
 * 4. Nemotron (NVIDIA) hanya untuk sisa yang belum dikenali, dengan prompt
 *    ketat supaya jawabannya tetap di sekitar Livora. Gemini tidak dipakai.
 * 5. Fallback ramah kalau semua lapis di atas tidak menjawab.
 */
class ChatController extends Controller
{
    /**
     * FAQ berbasis kata kunci. Nilainya adalah closure yang boleh memakai
     * konteks DB (harga sampah hari ini) supaya jawaban tidak jadul.
     */
    private static function daftarTopik(): array
    {
        return [
            'livora' => 'Livora adalah bank sampah digital: kamu setor sampah di titik kumpul '
                .'Livora, beratnya diverifikasi admin, lalu kamu dapat koin yang bisa '
                .'ditukar reward (barang, pulsa, atau saldo e-wallet).',
            'setor' => 'Cara setor sampah: buka tab Setor di aplikasi, pindai QR di titik '
                .'kumpul Livora, pilih jenis sampah dan takarannya, lalu admin '
                .'memverifikasi. Setelah disetujui, koin otomatis masuk wallet '
                .'dan kamu dapat notifikasi.',
            'reward' => 'Buka tab Reward, pilih reward yang kamu suka, lalu tukar dengan koin. '
                .'Reward fisik mengeluarkan kupon yang tampilkan ke admin saat '
                .'pengambilan; reward digital (pulsa atau saldo e-wallet) diproses otomatis.',
            'kupon' => 'Kuponomu ada di tab Reward > Riwayat. Tampilannya seperti struk '
                .'berisi kode klaim. Tunjukkan kode klaim ke admin di titik kumpul, '
                .'admin memverifikasinya lewat CMS. Kupon berlaku sesuai tanggal '
                .'di struknya.',
            'koin' => 'Koin diperoleh dari setor sampah, kuis harian, misi, dan bonus '
                .'login harian. Cek koinmu di wallet. Koin juga bisa ditukar '
                .'menjadi saldo e-wallet.',
            'registrasi' => 'Daftar akun Livora lewat tombol Daftar di layar login: isi nama, '
                .'email/username, dan password. Bisa juga langsung masuk pakai '
                .'akun Google.',
            'login' => 'Masuk Livora dengan username/email dan passwordmu, atau lewat '
                .'tombol "Masuk dengan Google". Lupa sandi? Pakai "Lupa Password" '
                .'di layar login.',
            'sandi' => 'Lupa password? Buka layar login lalu pilih "Lupa Password", '
                .'ikuti langkah pengaturan ulang berikut.',
            'dana' => 'Saldo e-wallet (misal DANA) di Livora berasal dari koin yang kamu '
                .'tukar. Setelah pencairan diajukan, dana dikirim ke nomor e-wallet '
                .'tujuan dan statusnya diperbarui otomatis.',
            'saldo' => 'Saldo e-wallet di Livora berasal dari koin yang kamu tukar. '
                .'Pencairan dikirim ke nomor e-wallet tujuan dan statusnya '
                .'diperbarui otomatis.',
            'misi' => 'Misi memberi koin tambahan: misi login harian (klaim tiap hari), '
                .'misi setor mingguan, dan lainnya. Buka tab Misi lari dari '
                .'beranda, tekan Klaim Hadiah saat progressnya penuh.',
            'kuis' => 'Kuis harian: jawab pertanyaan seputar lingkungan dan sampah, '
                .'koin langsung masuk. Kuis bisa diikuti satu kali per hari, '
                .'cari di "Kuis Harian" dari beranda.',
            'notifikasi' => 'Notifikasi muncul di bel pojok kanan atas beranda. Notifikasi '
                .'sistem HP dikirim saat transaksi berhasil (setor disetujui, '
                .'reward diproses). Izinkan akses notifikasi saat ditanya.',
            'qr' => 'QR dipakai di dua tempat: scan QR titik kumpul saat setor sampah, '
                .'dan scan oleh admin saat pengambilan reward (kamu cukup '
                .'tunjukkan kode klaim kupon).',
            'lokasi' => 'Livora beroperasi di titik kumpul terpusat (satu titik yang '
                .'dikelola admin). Jam dan alamat titik kumpul diumumkan '
                .'oleh admin/livora di media sosial resmi.',
            'jam' => 'Jam operasional titik kumpul ditentukan admin. Untuk kepastian, '
                .'hubungi admin Livora atau cek pengumuman di media sosial '
                .'resmi Livora.',
            'harga' => null, // diisi dinamis dengan data jenis sampah.
            'sampah' => null, // diisi dinamis dengan data jenis sampah.
            'terima' => null, // "sampah apa yang diterima?"
            'tukar' => 'Koin bisa ditukar menjadi reward barang, saldo e-wallet, '
                .'atau item katalog reward. Perhatikan stok dan masa berlaku kupon.',
            'pencairan' => 'Cara mencairkan koin: buka Dompet, pilih Tukar Saldo, tentukan '
                .'jumlah, pilih e-wallet (DANA, OVO, atau ShopeePay), lalu isi '
                .'nama dan nomor tujuan. Minimal 100 koin atau '
                .'Rp 10.000. Status diperbarui otomatis, dan koin kembali ke dompet '
                .'kalau pengiriman gagal.',
            'tier' => 'Status member dihitung dari total sampah yang sudah kamu setor. '
                .'Bronze untuk di bawah 25 kg, Silver mulai 25 kg, dan Gold mulai '
                .'100 kg. Badge status tampil di profil dan beranda.',
            'rupiah' => 'Nilai 1 koin setara Rp 100. Jadi 100 koin sama dengan Rp 10.000, '
                .'dan itu juga minimal pencairan ke e-wallet.',
            'kendala' => 'Kalau koin belum masuk setelah setor, buka riwayat setoran dan '
                .'cek statusnya. Kalau setoran ditolak atau angkanya tidak sesuai, '
                .'hubungi admin lewat chat ini dengan menyertakan kode transaksi di '
                .'struk setoran.',
            'verifikasi' => 'Setelah kamu setor di titik kumpul, admin memverifikasi jenis dan '
                .'berat sampah. Koin baru masuk ke dompet setelah setoran disetujui, '
                .'dan kamu akan menerima notifikasi.',
            'kadaluarsa' => 'Kupon punya masa berlaku yang tertera di struk. Kalau tidak diambil '
                .'sampai masa berlaku habis, kupon otomatis kedaluwarsa dan koinnya '
                .'kembali ke dompetmu.',
            'stok' => 'Stok reward bisa habis karena jumlahnya terbatas. Kalau reward yang '
                .'kamu mau sedang habis, tunggu admin menambah stok atau pilih reward '
                .'lain di katalog.',
            'profil' => 'Ubah nama, foto, dan data diri lewat Pengaturan, lalu pilih Ubah Data '
                .'Diri. Foto bisa diambil dari galeri atau kamera.',
            'keamanan' => 'Jaga keamanan akun dengan kata sandi minimal 8 karakter dan jangan '
                .'bagikan sandi atau kode verifikasi ke siapa pun. Ganti sandi kapan '
                .'saja lewat Pengaturan, pilih Ubah Kata Sandi.',
            'privasi' => 'Penjelasan penggunaan data dan hak pengguna ada di Pengaturan, '
                .'pada menu Kebijakan Privasi.',
            'aplikasi' => 'Aplikasi Livora tersedia untuk Android 7.0 ke atas. Unduh APK dari '
                .'tautan resmi yang dibagikan admin, lalu izinkan pemasangan dari '
                .'sumber itu saat diminta.',
            'bantuan' => 'Butuh bantuan? Tanya langsung di chat ini, atau buka Pengaturan dan '
                .'pilih Hubungi Livora. Pengumuman resmi juga dibagikan lewat media '
                .'sosial Livora.',
            'riwayat' => 'Riwayat setoran dan transaksi ada di beranda dan menu dompet. '
                .'Riwayat kupon ada di Reward, lalu Riwayat. Riwayat kuis ada di layar '
                .'Kuis Harian.',
            'pengambilan' => 'Reward fisik diambil di titik kumpul Livora dengan menunjukkan '
                .'kode klaim ke admin. Reward tidak dikirim ke rumah, jadi pastikan kamu '
                .'bisa mengambilnya sebelum kupon kedaluwarsa.',
            'status_pencairan' => 'Status pencairan bisa kamu lihat di Dompet, lalu Riwayat '
                .'Pencairan. Selama masih "diproses", dana belum terkirim. Kalau berubah '
                .'jadi "berhasil", dana sudah dikirim ke e-wallet tujuan. Kalau "gagal", '
                .'koin otomatis kembali ke dompetmu.',
            'minimal_cair' => 'Minimal pencairan ke e-wallet adalah 100 koin atau setara '
                .'Rp 10.000. Nominal di bawah itu belum bisa diajukan.',
            'salah_ewallet' => 'Kalau nomor e-wallet tujuan salah, segera hubungi admin lewat '
                .'chat ini sebelum pencairan diproses, sertakan kode pencairanmu. Kalau '
                .'sudah terkirim ke nomor salah, dana tidak bisa ditarik kembali oleh '
                .'Livora, jadi periksa nomor sebelum menekan ajukan.',
            'kupon_hilang' => 'Kode klaim tetap ada di aplikasi, di tab Reward lalu Riwayat, '
                .'jadi kuponmu tidak hilang walau struknya tidak tercetak. Kalau kode '
                .'tidak terbaca admin, tunjukkan layar Riwayat kuponmu, admin bisa '
                .'memverifikasi dari CMS.',
            'setoran_ditolak' => 'Kalau setoran ditolak, koin tidak masuk ke dompet. Alasannya '
                .'biasanya berat atau jenis sampah tidak sesuai saat ditimbang admin. Kamu '
                .'bisa menyetor ulang, dan kalau angkanya terasa salah, hubungi admin '
                .'dengan menyertakan kode transaksi di struk setoran.',
            'akun_terkunci' => 'Kalau akun tidak bisa masuk karena salah sandi berkali-kali, '
                .'tunggu sebentar lalu coba lagi, atau pakai "Lupa Password" di layar '
                .'login. Kalau masih terkunci, hubungi admin lewat chat ini.',
            'ganti_kontak' => 'Nomor HP, email, dan username bisa diubah lewat Pengaturan, '
                .'pilih Ubah Data Diri. Pastikan email dan nomor HP yang dipakai masih '
                .'aktif supaya kamu tetap bisa masuk dan menerima notifikasi.',
            'hapus_akun' => 'Untuk menghapus akun, hubungi admin lewat chat ini dengan '
                .'menyebutkan username dan email akunmu. Sebelum dihapus, pastikan koin '
                .'sudah kamu cairkan atau tukarkan, karena saldo yang tersisa akan hilang '
                .'bersama akun.',
            'naik_tier' => 'Tier naik otomatis dari total berat sampah yang sudah kamu setor '
                .'dan disetujui admin. Bronze di bawah 25 kg, Silver mulai 25 kg, Gold '
                .'mulai 100 kg. Tidak ada pendaftaran khusus, cukup rajin menyetor.',
            'klaim_gagal' => 'Kalau tombol Klaim Hadiah tidak bisa ditekan, biasanya progres '
                .'misi atau kuis belum penuh, atau hadiahnya sudah kamu klaim hari ini. '
                .'Coba buka ulang tab Misi atau Kuis Harian, lalu pastikan progresnya '
                .'sudah penuh sebelum mengklaim.',
            'notif_tidak_masuk' => 'Kalau notifikasi tidak muncul, buka Pengaturan HP lalu '
                .'izinkan notifikasi untuk aplikasi Livora. Pastikan juga mode hemat '
                .'baterai tidak mematikan aplikasi di latar belakang. Notifikasi '
                .'transaksi juga selalu tercatat di bel beranda aplikasi.',
            'gagal_pasang' => 'Kalau APK gagal dipasang, pastikan kamu mengunduh dari tautan '
                .'resmi yang dibagikan admin, bukan dari sumber lain. Izinkan pemasangan '
                .'dari browser atau pengelola berkas yang kamu pakai saat diminta. Kalau '
                .'muncul pesan paket tidak valid, hapus aplikasi Livora lama dulu lalu '
                .'pasang ulang.',
            'koin_tidak_bertambah' => 'Kalau koin tidak bertambah setelah kuis atau misi, tarik '
                .'layar ke bawah untuk memuat ulang, lalu cek riwayat koin di dompet. '
                .'Kalau tetap tidak muncul setelah beberapa saat, hubungi admin lewat '
                .'chat ini.',
        ];
    }

    public function chat(Request $request)
    {
        $validated = $request->validate([
            'message' => 'required|string|max:500',
        ]);

        $userMessage = trim($validated['message']);

        if ($userMessage === '') {
            return response()->json([
                'status' => 'error',
                'message' => 'Pesan tidak boleh kosong.',
            ], 422);
        }

        // Konteks harga sampah dari DB, dipakai Nemotron maupun fallback.
        $konteks = $this->konteksHargaSampah();

        // Riwayat ringan: maksimal 6 giliran terakhir (user/asisten) supaya
        // pertanyaan lanjutan ("tadi maksudnya apa?") punya konteks. Bila
        // tidak dikirim, dianggap pesan tunggal, kompatibel klien lama.
        $riwayat = [];
        foreach (array_slice($request->input('riwayat', []), -6) as $item) {
            $peran = $item['peran'] ?? '';
            $teks = trim((string) ($item['teks'] ?? ''));
            if (in_array($peran, ['user', 'asisten'], true)
                && $teks !== ''
                && mb_strlen($teks) <= 500
            ) {
                $riwayat[] = ['peran' => $peran, 'teks' => mb_substr($teks, 0, 500)];
            }
        }
        $riwayat = array_slice($riwayat, -6);

        // Lapis 1: obrolan ringan. Sapaan, kabar, terima kasih, pamit, dan
        // candaan ringan dijawab langsung dari kode supaya cepat, konsisten,
        // dan tidak menghabiskan kuota AI.
        $obrolan = $this->cariObrolanRingan($userMessage);
        if ($obrolan !== null) {
            return response()->json([
                'status' => 'success',
                'data' => ['reply' => $obrolan, 'source' => 'sapaan'],
            ]);
        }

        // Lapis 2: FAQ kata kunci. Pertanyaan yang sudah dikenal dijawab
        // langsung supaya tidak menunggu layanan AI.
        $faqReply = $this->cariDiFaq($userMessage, $konteks);
        if ($faqReply !== null) {
            return response()->json([
                'status' => 'success',
                'data' => ['reply' => $faqReply, 'source' => 'faq'],
            ]);
        }

        // Lapis 3: pesan yang jelas di luar Livora ditolak di sini, tanpa
        // memanggil AI. Pesan yang menyebut Livora tidak pernah ditolak.
        if ($this->diLuarTopik($userMessage)) {
            return response()->json([
                'status' => 'success',
                'data' => [
                    'reply' => $this->pilihAcak(self::jawabanDiLuarTopik()),
                    'source' => 'di_luar_topik',
                ],
            ]);
        }

        // Lapis 4: AI hanya untuk sisa yang belum dikenali. Jawaban untuk
        // pertanyaan tunggal disimpan sebentar supaya pertanyaan berulang
        // tidak perlu memanggil layanan AI lagi.
        $cacheKey = null;
        if ($riwayat === []) {
            $cacheKey = 'chat:ai:'.sha1(mb_strtolower($userMessage).'|'.$konteks);
            $tersimpan = Cache::get($cacheKey);
            if (is_array($tersimpan)
                && is_string($tersimpan['reply'] ?? null)
                && $tersimpan['reply'] !== ''
            ) {
                return response()->json([
                    'status' => 'success',
                    'data' => [
                        'reply' => $tersimpan['reply'],
                        'source' => $tersimpan['source'] ?? 'nemotron',
                    ],
                ]);
            }
        }

        $aiReply = $this->tanyaNemotron($userMessage, $konteks, $riwayat);
        if ($aiReply) {
            if ($cacheKey !== null) {
                Cache::put($cacheKey, ['reply' => $aiReply, 'source' => 'nemotron'], now()->addDays(7));
            }

            return response()->json([
                'status' => 'success',
                'data' => ['reply' => $aiReply, 'source' => 'nemotron'],
            ]);
        }

        // Lapis 5: fallback ramah kalau AI tidak tersedia.
        return response()->json([
            'status' => 'success',
            'data' => [
                'reply' => 'Maaf, untuk pertanyaan itu aku belum bisa bantu. '
                    .'Coba tanyakan soal cara setor sampah, jenis sampah yang diterima, '
                    .'cara tukar reward, pencairan koin, misi atau kuis harian, atau '
                    .'cara pakai aplikasinya.',
                'source' => 'fallback',
            ],
        ]);
    }

    /**
     * Lapis 4: Nemotron via NVIDIA API Catalog (OpenAI-compatible).
     * Satu-satunya layanan AI yang dipakai. Key kosong = lewati tanpa HTTP,
     * chat lanjut ke fallback.
     */
    private function tanyaNemotron(string $userMessage, string $konteksHarga, array $riwayat = []): ?string
    {
        $apiKey = (string) config('services.nvidia.key');

        if ($apiKey === '') {
            return null;
        }

        $system = 'Kamu adalah asisten chat Livora, bank sampah digital di Indonesia. '
            .'Nama kamu Livora. Gaya bicara santai dan ramah, pakai kata "aku" untuk '
            .'diri sendiri dan "kamu" untuk pengguna, seperti teman yang membantu. '
            .'Bahasa Indonesia, maksimal 3 kalimat, tanpa emoji dan tanpa tanda pisah panjang. '
            .'BATASAN: jawab hanya soal Livora, sampah, koin, reward, pencairan, akun, '
            .'dan cara memakai aplikasi Livora. Boleh membalas sapaan atau obrolan ringan '
            .'satu kalimat, lalu arahkan kembali ke Livora. Untuk pertanyaan di luar itu, '
            .'tolak dengan sopan dalam satu kalimat tanpa menjawab isinya, lalu tawarkan '
            .'topik Livora. Jangan pernah mengarang harga, kebijakan, syarat, atau data '
            .'member. Kalau jawabannya tidak ada di data yang diberikan, bilang belum ada '
            .'datanya dan arahkan menghubungi admin.'.$konteksHarga;

        $pesan = [['role' => 'system', 'content' => $system]];
        foreach ($riwayat as $item) {
            $pesan[] = [
                'role' => $item['peran'] === 'user' ? 'user' : 'assistant',
                'content' => $item['teks'],
            ];
        }
        $pesan[] = ['role' => 'user', 'content' => $userMessage];

        try {
            $respons = Http::connectTimeout(3)->timeout(15)
                ->withHeaders(['Authorization' => 'Bearer '.$apiKey])
                ->post('https://integrate.api.nvidia.com/v1/chat/completions', [
                    'model' => config('services.nvidia.model'),
                    'messages' => $pesan,
                    'max_tokens' => 300,
                    'temperature' => 0.7,
                    // Tanpa ini model berpikir dulu: 300 token habis untuk
                    // reasoning, content null (finish_reason length), dan
                    // chat jatuh ke fallback.
                    'chat_template_kwargs' => ['enable_thinking' => false],
                ]);

            if ($respons->failed()) {
                Log::error('Nemotron: permintaan ditolak', [
                    'kode' => $respons->status(),
                    'pesan' => mb_substr((string) $respons->body(), 0, 300),
                ]);

                return null;
            }

            $teks = $respons->json('choices.0.message.content');

            if (! is_string($teks) || trim($teks) === '') {
                Log::error('Nemotron: balasan kosong', [
                    'finish' => $respons->json('choices.0.finish_reason'),
                ]);

                return null;
            }

            return trim($teks);
        } catch (\Throwable $e) {
            Log::error('Nemotron: gagal dihubungi', ['err' => $e->getMessage()]);

            return null;
        }
    }

    /**
     * Cocokkan pesan user ke topik lewat kata kunci (skor paling banyak cocok
     * menang). Jawaban bisa memakai konteks harga sampah dari DB.
     */
    private function cariDiFaq(string $userMessage, string $konteksHarga): ?string
    {
        $pesan = strtolower($userMessage);

        $terbaik = null;
        $skorTerbaik = 0;

        foreach (self::daftarTopik() as $topik => $jawaban) {
            // Kata kunci topik + varian keyword umum.
            $kataKunci = $this->kataKunciTopik($topik);
            // Frasa panjang ("berapa koin") lebih spesifik daripada kata
            // tunggal ("koin"), bobot = jumlah kata frasa. Pencocokan pakai
            // batas kata supaya "masuk" tidak menangkap "termasuk".
            $skor = 0;
            foreach ($kataKunci as $kata) {
                if ($this->cocokKataUtuh($pesan, [$kata])) {
                    $skor += max(1, count(preg_split('/\s+/', trim($kata))));
                }
            }

            if ($skor > $skorTerbaik) {
                $skorTerbaik = $skor;
                $terbaik = $topik;
            }
        }

        if ($terbaik === null) {
            return null;
        }

        // Topik harga/sampah diterima: jawab dengan data DB terkini.
        return match ($terbaik) {
            'harga' => "Nilai tukar sampah saat ini:\n$konteksHarga\n"
                .'Satuan dalam koin per kg/liter. Admin memverifikasi berat saat setor.',
            'sampah', 'terima' => "Jenis sampah yang diterima Livora dan nilainya:\n$konteksHarga\n"
                .'Setor jenis berikut dengan menimbang di titik kumpul, koin '
                .'dihitung dari berat (atau liter untuk minyak jelantah).',
            default => self::daftarTopik()[$terbaik],
        };
    }

    /** Kata kunci pencocokan per topik (huruf kecil semua). */
    private function kataKunciTopik(string $topik): array
    {
        $umum = [
            'livora' => ['livora', 'bank sampah'],
            'setor' => ['setor', 'buang', 'tabung sampah'],
            'reward' => ['reward', 'hadiah', 'tukar koin', 'redeem'],
            'kupon' => ['kupon', 'kode klaim', 'kode kupon', 'kupon saya', 'ambil reward', 'pickup'],
            'koin' => ['koin', 'coin', 'poin'],
            'registrasi' => ['daftar', 'registrasi', 'buat akun'],
            'login' => ['login', 'masuk', 'google'],
            'sandi' => ['sandi', 'password', 'lupa'],
            'dana' => ['dana', 'e-wallet', 'ewallet', 'gopay', 'ovo', 'shopeepay'],
            'saldo' => ['saldo', 'rupiah', 'uang'],
            'misi' => ['misi', 'mission', 'tugas'],
            'kuis' => ['kuis', 'quiz'],
            'notifikasi' => ['notifikasi', 'bel', 'lonceng', 'pemberitahuan'],
            'qr' => ['qr', 'barcode', 'scan', 'pindai'],
            'lokasi' => ['lokasi', 'alamat', 'di mana', 'dimana', 'drop point', 'titik'],
            'jam' => ['jam buka', 'jam operasional', 'kapan buka'],
            'harga' => ['harga', 'nilai tukar', 'berapa koin', 'kurs'],
            'sampah' => ['sampah', 'jenis'],
            'terima' => ['terima', 'diterima', 'yang diterima', 'menerima'],
            'tukar' => ['tukar', 'konversi'],
            'pencairan' => ['pencairan', 'cairkan', 'tarik saldo', 'tarik dana', 'withdraw', 'tukar saldo'],
            'tier' => ['tier', 'member', 'membership', 'level member', 'status member', 'bronze', 'silver', 'gold'],
            'rupiah' => ['1 koin', 'satu koin', 'nilai koin', 'koin berapa rupiah', 'berapa rupiah', '100 koin'],
            'kendala' => ['belum masuk', 'koin belum', 'tidak masuk', 'gagal setor', 'setoran ditolak', 'salah timbang', 'komplain', 'kendala'],
            'verifikasi' => ['verifikasi', 'diverifikasi', 'validasi', 'disetujui', 'kapan koin masuk', 'berapa lama setor'],
            'kadaluarsa' => ['kadaluarsa', 'kedaluwarsa', 'hangus', 'masa berlaku', 'expired', 'kupon habis'],
            'stok' => ['stok', 'restock', 'reward habis', 'katalog habis'],
            'profil' => ['ubah nama', 'ganti nama', 'foto profil', 'ganti foto', 'ubah profil', 'data diri', 'username'],
            'keamanan' => ['keamanan', 'akun aman', 'akun dibajak', 'password kuat', 'sandi kuat', 'otp', 'kode verifikasi'],
            'privasi' => ['privasi', 'data pribadi', 'data saya', 'kebijakan privasi'],
            'aplikasi' => ['unduh', 'download', 'instal', 'install', 'versi aplikasi', 'android', 'aplikasi livora'],
            'bantuan' => ['bantuan', 'hubungi', 'kontak', 'customer service', 'cs livora'],
            'riwayat' => ['riwayat', 'histori', 'transaksi saya', 'riwayat setor'],
            'pengambilan' => ['pengambilan', 'ambil hadiah', 'diambil di', 'kirim ke rumah', 'ongkir', 'dikirim'],
            'status_pencairan' => ['status pencairan', 'pencairan saya belum', 'pencairan saya', 'pencairan belum', 'pencairan belum masuk', 'pencairan gagal', 'riwayat pencairan', 'dana belum masuk', 'saldo belum masuk', 'pencairan diproses'],
            'minimal_cair' => ['minimal cair', 'minimal pencairan', 'minimal tarik', 'batas pencairan', 'batas minimal', 'batas tarik saldo', 'batas tarik'],
            'salah_ewallet' => ['salah nomor', 'nomor salah', 'salah ewallet', 'salah e-wallet', 'salah dana', 'nomor tujuan salah', 'ganti nomor ewallet', 'ganti nomor e-wallet'],
            'kupon_hilang' => ['kupon hilang', 'kode hilang', 'struk hilang', 'kode tidak terbaca', 'kupon tidak ada', 'kode klaim hilang'],
            'setoran_ditolak' => ['setoran ditolak', 'setor ditolak', 'setoran saya ditolak', 'ditolak admin', 'salah timbang', 'timbangan salah', 'berat tidak sesuai'],
            'akun_terkunci' => ['akun terkunci', 'tidak bisa login', 'gagal login', 'salah sandi terus', 'akun diblokir', 'akun terkunci sementara'],
            'ganti_kontak' => ['ganti nomor', 'ganti email', 'ubah nomor hp', 'ubah email', 'ganti username', 'ubah username', 'nomor hp saya'],
            'hapus_akun' => ['hapus akun', 'tutup akun', 'nonaktifkan akun', 'delete akun', 'keluar dari livora'],
            'naik_tier' => ['naik tier', 'cara naik level', 'tier saya', 'level saya', 'jadi gold', 'jadi silver'],
            'klaim_gagal' => ['tidak bisa klaim', 'gagal klaim', 'klaim hadiah', 'tombol klaim', 'misi tidak bisa', 'kuis tidak bisa'],
            'notif_tidak_masuk' => ['notifikasi tidak masuk', 'notif tidak masuk', 'tidak ada notifikasi', 'notifikasi mati', 'notif mati'],
            'gagal_pasang' => ['gagal pasang', 'gagal instal', 'tidak bisa instal', 'paket tidak valid', 'apk gagal', 'aplikasi tidak bisa dibuka'],
            'koin_tidak_bertambah' => ['koin tidak bertambah', 'koin hilang', 'koin belum masuk', 'koin tidak masuk', 'saldo koin'],
        ];

        return $umum[$topik] ?? [$topik];
    }

    /** Ringkasan harga sampah dari DB, contoh: "Kardus: 35 koin/kg". */
    private function konteksHargaSampah(): string
    {
        try {
            $jenis = JenisSampah::orderBy('nama_jenis')->get();

            if ($jenis->isEmpty()) {
                return '';
            }

            $baris = $jenis->map(
                fn ($j) => "- {$j->nama_jenis}: ".((float) $j->poin_per_satuan).' koin per '.$j->satuan,
            )->implode("\n");

            return "\n\nData nilai tukar sampah hari ini:\n".$baris;
        } catch (\Exception) {
            return '';
        }
    }

    /**
     * Lapis 1: obrolan ringan. Dijawab tanpa AI supaya cepat, konsisten,
     * dan tidak menghabiskan kuota. Urutannya penting: sapaan diperiksa
     * lebih dulu, tapi kalau pesannya juga berisi pertanyaan Livora,
     * pertanyaan itu yang diutamakan (lihat cariObrolanRingan).
     */
    private function cariObrolanRingan(string $userMessage): ?string
    {
        $pesan = $this->normalisasi($userMessage);

        if ($pesan === '') {
            return null;
        }

        // Pertanyaan Livora yang menumpang sapaan, misalnya
        // "halo, cara setor gimana?" — biarkan FAQ yang menjawab.
        if ($this->menyebutLivora($pesan) && mb_strlen($pesan) > 12) {
            return null;
        }

        $aturan = [
            // Sapaan agama didahulukan supaya tidak tertukar dengan "salam".
            [
                'kata' => ['assalamualaikum', 'assalamu alaikum', 'assalamualaikum warahmatullahi'],
                'jawaban' => [
                    'Waalaikumsalam. Silakan, mau tanya apa soal Livora?',
                    'Waalaikumsalam warahmatullahi wabarakatuh. Ada yang bisa aku bantu?',
                ],
            ],
            [
                'kata' => ['waalaikumsalam', 'waalaikum salam'],
                'jawaban' => [
                    'Waalaikumsalam. Ada yang bisa aku bantu soal Livora?',
                ],
            ],
            [
                'kata' => ['halo', 'hallo', 'helo', 'hello', 'hai', 'hola', 'hi'],
                'jawaban' => [
                    'Halo juga. Mau tanya soal setor sampah, koin, atau reward?',
                    'Hai. Ada yang bisa aku bantu soal Livora?',
                    'Halo. Silakan, mau tanya apa?',
                ],
            ],
            [
                'kata' => ['selamat pagi', 'pagi'],
                'jawaban' => [
                    'Pagi. Ada yang bisa aku bantu soal Livora?',
                    'Selamat pagi. Mau tanya soal setor atau reward?',
                ],
            ],
            [
                'kata' => ['selamat siang', 'siang'],
                'jawaban' => [
                    'Siang. Ada yang bisa aku bantu soal Livora?',
                    'Selamat siang. Silakan, mau tanya apa?',
                ],
            ],
            [
                'kata' => ['selamat sore', 'sore'],
                'jawaban' => [
                    'Sore. Ada yang bisa aku bantu soal Livora?',
                    'Selamat sore. Mau tanya soal setor atau koin?',
                ],
            ],
            [
                'kata' => ['selamat malam', 'malam'],
                'jawaban' => [
                    'Malam. Ada yang bisa aku bantu soal Livora?',
                    'Selamat malam. Silakan, mau tanya apa?',
                ],
            ],
            [
                'kata' => ['salam', 'permisi', 'punten', 'nuhun'],
                'jawaban' => [
                    'Halo, salam juga. Ada yang bisa aku bantu soal Livora?',
                    'Silakan, mau tanya apa soal Livora?',
                ],
            ],
            // Kabar dan keadaan.
            [
                'kata' => ['apa kabar', 'gimana kabar', 'kabar kamu', 'kabarmu', 'kabar nya', 'sehat'],
                'jawaban' => [
                    'Baik, siap bantu. Kamu gimana? Ada yang mau ditanyakan soal setor atau reward?',
                    'Aku baik. Kalau soal Livora ada yang mau ditanyakan, aku siap.',
                ],
            ],
            [
                'kata' => ['lagi apa', 'lagi ngapain', 'lagi sibuk', 'sibuk ya', 'kamu lagi'],
                'jawaban' => [
                    'Aku di sini terus, siap bantu soal Livora. Kamu lagi sibuk ya?',
                    'Lagi menunggu pertanyaan dari kamu. Ada yang mau ditanyakan soal Livora?',
                ],
            ],
            // Perkenalan.
            [
                'kata' => ['kamu siapa', 'kamu apa', 'ini bot', 'kamu bot', 'kamu robot', 'kamu manusia', 'nama kamu', 'siapa kamu'],
                'jawaban' => [
                    'Aku chatbot Livora, bukan manusia. Tapi soal setor sampah, koin, dan reward aku bisa bantu.',
                    'Aku asisten chat Livora. Bisa bantu soal setor, pencairan koin, dan cara pakai aplikasinya.',
                ],
            ],
            // Terima kasih dan pamit.
            [
                'kata' => ['makasih', 'terima kasih', 'thanks', 'thank you', 'thx', 'mksh'],
                'jawaban' => [
                    'Sama-sama. Kalau ada yang lain, tanya saja.',
                    'Sama-sama, senang bisa bantu. Ada lagi yang mau ditanyakan?',
                ],
            ],
            [
                'kata' => ['dadah', 'bye', 'sampai jumpa', 'selamat tinggal', 'goodbye'],
                'jawaban' => [
                    'Dadah, sampai jumpa. Kalau butuh bantuan Livora, buka chat ini lagi.',
                    'Sampai jumpa. Terima kasih sudah mampir.',
                ],
            ],
            [
                'kata' => ['oke', 'ok', 'sip', 'siap', 'baik', 'baik kak', 'mantap'],
                'jawaban' => [
                    'Siap. Kalau ada yang mau ditanyakan lagi soal Livora, tinggal bilang.',
                    'Oke. Aku tunggu pertanyaan berikutnya.',
                ],
            ],
            // Candaan dan obrolan ringan.
            [
                'kata' => ['kamu lucu', 'lucu ya', 'haha', 'hahaha', 'wkwk', 'wkwkwk', 'hehe', 'ngakak', 'aku suka'],
                'jawaban' => [
                    'Hehe, terima kasih. Kalau soal Livora ada yang mau ditanyakan, aku siap.',
                    'Haha, aku senang bisa bikin nyaman. Ada yang mau ditanyakan soal setor atau reward?',
                ],
            ],
            [
                'kata' => ['kamu pintar', 'kamu hebat', 'kamu keren', 'bagus ya'],
                'jawaban' => [
                    'Terima kasih. Aku belajar dari data Livora, jadi tanyakan saja soal setor, koin, atau reward.',
                ],
            ],
            [
                'kata' => ['lagi sedih', 'lagi capek', 'lagi lelah', 'lagi galau', 'lagi bosan', 'lagi bingung', 'capek ya'],
                'jawaban' => [
                    'Semoga cepat ringan ya. Kalau soal setor sampah atau reward ada yang mau ditanyakan, aku siap bantu.',
                    'Kalau capek, istirahat dulu. Kalau soal Livora ada yang bikin bingung, tanya saja ke aku.',
                ],
            ],
            // Panggilan uji coba.
            [
                'kata' => ['tes', 'test', 'ping', 'halo tes', 'tes tes'],
                'jawaban' => [
                    'Aku di sini, chat-nya jalan. Mau tanya apa soal Livora?',
                    'Tes diterima. Silakan tanya soal setor, koin, atau reward.',
                ],
            ],
        ];

        foreach ($aturan as $satu) {
            if ($this->cocokKataUtuh($pesan, $satu['kata'])) {
                return $this->pilihAcak($satu['jawaban']);
            }
        }

        return null;
    }

    /** Balasan ragam untuk pesan yang jelas di luar Livora. */
    private static function jawabanDiLuarTopik(): array
    {
        return [
            'Itu di luar yang aku kuasai. Aku khusus bantu soal Livora: setor sampah, koin, reward, dan cara pakai aplikasinya.',
            'Aku belum bisa bantu yang itu. Coba tanya soal cara setor, tukar reward, atau pencairan koin.',
            'Hmm, itu bukan bidangku. Aku di sini buat bantu soal Livora saja ya.',
        ];
    }

    /**
     * Lapis 3: deteksi pesan yang jelas di luar Livora.
     *
     * Aturannya konservatif: kalau pesan menyebut hal Livora, tidak pernah
     * ditolak. Tujuannya hanya menyaring pesan yang jelas-jelas tidak ada
     * hubungannya, supaya tidak memanggil AI. Sisa yang ambigu tetap
     * diserahkan ke Nemotron yang sudah dibatasi lewat prompt.
     */
    private function diLuarTopik(string $userMessage): bool
    {
        $pesan = $this->normalisasi($userMessage);

        if ($pesan === '' || $this->menyebutLivora($pesan)) {
            return false;
        }

        $terlarang = [
            // Politik dan pemerintahan.
            'presiden', 'wakil presiden', 'pemilu', 'pilpres', 'pileg', 'partai', 'capres',
            'menteri', 'dpr', 'gubernur', 'bupati', 'lurah', 'politik', 'demo', 'negara',
            // Agama di luar salam.
            'ceramah', 'dosa', 'surga', 'neraka', 'sholat', 'salat', 'puasa', 'zakat', 'haji',
            'kitab', 'nabi', 'pendeta', 'pastor', 'kyai', 'gereja', 'masjid', 'ibadah', 'tafsir',
            // Hiburan dan selebriti.
            'drakor', 'film', 'anime', 'artis', 'selebgram', 'tiktok', 'youtube', 'lagu',
            'konser', 'netflix', 'idol', 'nonton', 'episode',
            // Game.
            'mobile legends', 'free fire', 'pubg', 'valorant', 'genshin', 'gacha', 'top up',
            'skin', 'diamond', 'roblox', 'codm',
            // Kesehatan dan obat.
            'obat', 'dokter', 'rumah sakit', 'demam', 'batuk', 'pilek', 'diabetes',
            'darah tinggi', 'kehamilan', 'vitamin', 'suntik',
            // Pelajaran dan pekerjaan rumah.
            'matematika', 'rumus', 'fisika', 'kimia', 'biologi', 'sejarah', 'bahasa inggris',
            'terjemahan', 'skripsi', 'jurnal', 'essay', 'ujian', 'pr sekolah',
            // Teknologi di luar Livora.
            'coding', 'python', 'javascript', 'html', 'android studio', 'instal windows',
            'laptop rusak', 'hp rusak', 'bootloop', 'wifi', 'kuota', 'paket data',
            // Keuangan di luar Livora.
            'pinjol', 'pinjaman online', 'utang', 'kredit motor', 'investasi', 'saham',
            'crypto', 'bitcoin', 'trading', 'judi', 'slot', 'togel', 'taruhan',
            // Hubungan pribadi dan curhat berat.
            'pacar', 'mantan', 'gebetan', 'jodoh', 'nikah', 'cerai', 'tetangga', 'balikan',
            'patah hati',
            // Ramalan dan hal gaib.
            'zodiak', 'ramalan', 'primbon', 'hantu', 'santet', 'mistis',
            // Cuaca dan peristiwa.
            'cuaca', 'gempa', 'bencana', 'berita hari ini',
            // Permintaan umum di luar domain.
            'buatkan puisi', 'tulis puisi', 'pantun', 'buatkan cerita', 'surat lamaran',
            'buatkan cv', 'buatkan caption', 'rangkum artikel',
            // Berbahaya atau tidak pantas.
            'cara meretas', 'hack akun', 'cara membuat bom', 'senjata',
        ];

        return $this->cocokKataUtuh($pesan, $terlarang);
    }

    /** Apakah pesan membahas hal yang ada di Livora. */
    private function menyebutLivora(string $pesan): bool
    {
        $kata = [
            'livora', 'sampah', 'setor', 'setoran', 'koin', 'reward', 'kupon', 'saldo',
            'pencairan', 'cair', 'dompet', 'aplikasi', 'akun', 'apk', 'tier', 'misi',
            'kuis', 'qr', 'poin', 'e-wallet', 'ewallet', 'dana', 'ovo', 'shopeepay',
            'dompet', 'transaksi', 'member', 'daur ulang', 'bank sampah',
        ];

        return $this->cocokKataUtuh($pesan, $kata);
    }

    /** Huruf kecil, tanda baca jadi spasi, spasi dirapikan. */
    private function normalisasi(string $teks): string
    {
        $teks = mb_strtolower($teks);
        $teks = preg_replace('/[^\p{L}\p{N}\s-]+/u', ' ', $teks) ?? $teks;

        return trim(preg_replace('/\s+/', ' ', $teks) ?? $teks);
    }

    /**
     * Cocokkan daftar kata/frasa secara utuh, bukan potongan.
     * "hai" tidak boleh menangkap "thailand", "salam" tidak boleh
     * menangkap "salaman".
     */
    private function cocokKataUtuh(string $pesan, array $kata): bool
    {
        foreach ($kata as $satu) {
            $pola = '/(?<![\p{L}\p{N}])'.preg_quote($satu, '/').'(?![\p{L}\p{N}])/u';
            if (preg_match($pola, $pesan) === 1) {
                return true;
            }
        }

        return false;
    }

    /** Pilih satu jawaban secara acak supaya tidak terasa kaku. */
    private function pilihAcak(array $pilihan): string
    {
        return $pilihan[array_rand($pilihan)];
    }
}
