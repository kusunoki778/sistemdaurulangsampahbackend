<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\FcmService;
use Illuminate\Console\Command;

/**
 * Kirim notifikasi uji FCM ke satu member, sekaligus memperlihatkan apakah
 * kredensial service account sudah siap dan berapa token perangkat yang
 * terdaftar. Dipakai untuk memastikan jalur notifikasi backend hidup tanpa
 * menunggu transaksi nyata.
 */
class FcmTes extends Command
{
    protected $signature = 'fcm:tes
        {user : ID atau username member tujuan}
        {--judul=Notifikasi uji Livora}
        {--isi=Kalau pesan ini muncul di HP, notifikasi Livora dari backend sudah berjalan.}';

    protected $description = 'Kirim notifikasi FCM uji ke satu member dan tampilkan status kredensial serta token.';

    public function handle(FcmService $fcm): int
    {
        $tujuan = (string) $this->argument('user');

        $user = User::query()
            ->when(
                ctype_digit($tujuan),
                fn ($q) => $q->where('id', (int) $tujuan),
                fn ($q) => $q->where('username', $tujuan),
            )
            ->first();

        if ($user === null) {
            $this->error('User tidak ditemukan: '.$tujuan);

            return self::FAILURE;
        }

        $siap = $fcm->kesiapan();
        $this->line('Kredensial FCM: '.($siap['siap']
            ? 'siap (project '.($siap['project_id'] ?? '?').')'
            : 'BELUM SIAP - '.$siap['alasan']));

        if (! $siap['siap']) {
            return self::FAILURE;
        }

        $hasil = $fcm->kirimKeUserDetil(
            $user->id,
            (string) $this->option('judul'),
            (string) $this->option('isi'),
        );

        $this->line(sprintf(
            'Token perangkat: %d, terkirim: %d, dihapus: %d, gagal: %d.',
            $hasil['token'],
            $hasil['terkirim'],
            $hasil['dihapus'],
            $hasil['gagal'],
        ));

        if ($hasil['token'] === 0) {
            $this->warn('User belum punya token perangkat. Buka aplikasi lalu login agar token terdaftar.');

            return self::FAILURE;
        }

        if ($hasil['terkirim'] === 0) {
            $this->error('Tidak ada pesan terkirim. Lihat log untuk detail penolakan FCM.');

            return self::FAILURE;
        }

        $this->info('Notifikasi uji terkirim ke '.$user->username.'.');

        return self::SUCCESS;
    }
}
