<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Mission;
use App\Models\MissionProgress;
use App\Models\PermintaanReward;
use App\Models\QuizAttempt;
use App\Models\TransaksiKoin;
use App\Models\TransaksiSetor;
use App\Models\Wallet;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class MissionController extends Controller
{
    /**
     * Daftar misi aktif user
     * GET /api/missions
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $missions = Mission::where('status_aktif', true)
            ->orderBy('tipe')
            ->orderBy('id')
            ->get();

        $data = $missions->map(function (Mission $mission) use ($user) {
            $syarat = $this->syaratMisi($mission);

            if ($syarat === 'login') {
                return $this->progresLogin($mission, $user);
            }

            return $this->progresOtomatis($mission, $user, $syarat);
        });

        return response()->json([
            'status' => 'success',
            'data' => $data,
        ]);
    }

    /**
     * Misi login harian: baris progress dipakai ulang setiap hari.
     *
     * Sumber kebenaran "sudah klaim hari ini" adalah kolom
     * terakhir_klaim_tanggal, bukan status. Alasannya status hanya bisa
     * bernilai ongoing/completed/claimed, jadi kalau memakai status misi
     * harian akan terkunci 'claimed' selamanya dan tidak bisa diklaim lagi
     * besok.
     */
    private function progresLogin(Mission $mission, $user): array
    {
        $progress = MissionProgress::firstOrNew([
            'user_id' => $user->id,
            'mission_id' => $mission->id,
        ]);

        $tanggalKlaim = $progress->terakhir_klaim_tanggal;
        $sudahKlaimHariIni = $tanggalKlaim !== null
            && $tanggalKlaim->isSameDay(today());

        // Login hari ini dianggap selesai begitu user membuka daftar misi,
        // karena syarat misi ini memang "login". Hadiah tetap harus diklaim
        // manual lewat tombol Klaim.
        $progress->progress = $mission->target_jumlah;
        $progress->status = $sudahKlaimHariIni ? 'claimed' : 'completed';
        $progress->save();

        return $this->payload(
            $mission,
            (int) $progress->progress,
            $progress->status,
            true,
            $sudahKlaimHariIni === false,
        );
    }

    /**
     * Misi non-login: progres dihitung dari aktivitas member sesuai syarat.
     * Syarat disimpan di kolom missions.syarat, jadi misi baru yang dibuat
     * dari CMS langsung punya cara hitung tanpa menebak dari judul.
     */
    private function progresOtomatis(Mission $mission, $user, string $syarat): array
    {
        $progress = MissionProgress::firstOrNew([
            'user_id' => $user->id,
            'mission_id' => $mission->id,
        ]);

        // Misi harian/mingguan harus bisa diklaim lagi pada periode
        // berikutnya. Tanpa reset ini status 'claimed' akan terkunci
        // selamanya dan misi baru terlihat kosong.
        if ($progress->status === 'claimed'
            && $this->periodeSudahLewat($mission, $progress->terakhir_klaim_tanggal)) {
            $progress->status = 'ongoing';
        }

        $hasil = $this->hitungProgress($mission, $user, $syarat);
        if ($hasil !== null) {
            $progress->progress = max(0, $hasil);
        } elseif ($progress->progress === null) {
            $progress->progress = 0;
        }

        if ($progress->status !== 'claimed') {
            $progress->status = $progress->progress >= $mission->target_jumlah
                ? 'completed'
                : 'ongoing';
        }

        $progress->save();

        $isCompleted = $progress->progress >= $mission->target_jumlah;

        return $this->payload(
            $mission,
            (int) $progress->progress,
            $progress->status,
            $isCompleted,
            $isCompleted && $progress->status !== 'claimed',
        );
    }

    /**
     * Hitung progres misi berdasarkan syarat dan periode tipe misi.
     * Null berarti syarat tidak punya hitungan otomatis (manual), jadi
     * progres yang tersimpan tidak ditimpa.
     */
    private function hitungProgress(Mission $mission, $user, string $syarat): ?int
    {
        $query = match ($syarat) {
            'setor' => TransaksiSetor::where('user_id', $user->id)
                ->where('status', 'approved'),
            'kuis' => QuizAttempt::where('user_id', $user->id)
                ->where('lulus', true),
            'tukar_reward' => PermintaanReward::where('user_id', $user->id)
                ->where('status', 'selesai'),
            default => null,
        };

        if ($query === null) {
            return null;
        }

        $kolom = $syarat === 'tukar_reward' ? 'selesai_at' : 'created_at';

        if ($mission->tipe === 'daily') {
            $query->whereDate($kolom, today());
        } elseif ($mission->tipe === 'weekly') {
            $query->whereBetween($kolom, [
                now()->startOfWeek(),
                now()->endOfWeek(),
            ]);
        }

        return (int) $query->count();
    }

    /**
     * True bila tanggal klaim terakhir sudah berada di periode sebelumnya.
     */
    private function periodeSudahLewat(Mission $mission, $tanggalKlaim): bool
    {
        if ($tanggalKlaim === null) {
            return true;
        }

        if ($mission->tipe === 'weekly') {
            return $tanggalKlaim->lt(now()->startOfWeek());
        }

        return ! $tanggalKlaim->isSameDay(today());
    }

    /**
     * Baca syarat misi. Data lama yang belum punya kolom syarat ditebak
     * dari judul agar tetap berjalan setelah migrasi.
     */
    private function syaratMisi(Mission $mission): string
    {
        $syarat = (string) ($mission->syarat ?? '');
        if ($syarat !== '') {
            return $syarat;
        }

        $judul = strtolower((string) $mission->judul);
        if (str_contains($judul, 'login')) {
            return 'login';
        }
        if (str_contains($judul, 'kuis')) {
            return 'kuis';
        }
        if (str_contains($judul, 'setor')) {
            return 'setor';
        }

        return 'manual';
    }

    private function payload(
        Mission $mission,
        int $progress,
        ?string $status,
        bool $isCompleted,
        bool $canClaim,
    ): array {
        $target = (int) $mission->target_jumlah;

        return [
            'id' => $mission->id,
            'judul' => $mission->judul,
            'deskripsi' => $mission->deskripsi,
            'tipe' => $mission->tipe,
            'syarat' => $mission->syarat,
            'target_jumlah' => $target,
            'koin_reward' => (float) $mission->koin_reward,
            'progress' => min($progress, $target),
            'status' => $status,
            'is_completed' => $isCompleted,
            'can_claim' => $canClaim,
        ];
    }

    /**
     * Klaim hadiah misi
     * POST /api/missions/{id}/claim
     */
    public function claim(Request $request, $id)
    {
        $user = $request->user();
        $mission = Mission::where('status_aktif', true)->findOrFail($id);

        return DB::transaction(function () use ($user, $mission) {
            $misiLogin = $this->syaratMisi($mission) === 'login';

            // Kunci baris progress & wallet agar klaim ganda tidak lolos.
            $progress = MissionProgress::where('user_id', $user->id)
                ->where('mission_id', $mission->id)
                ->lockForUpdate()
                ->first();

            if ($misiLogin) {
                // Misi login tidak punya syarat lain selain membuka aplikasi,
                // jadi baris progress dibuat bila belum ada.
                if (! $progress) {
                    $progress = MissionProgress::create([
                        'user_id' => $user->id,
                        'mission_id' => $mission->id,
                        'progress' => $mission->target_jumlah,
                        'status' => 'completed',
                    ]);
                }

                $tanggalKlaim = $progress->terakhir_klaim_tanggal;

                if ($tanggalKlaim !== null && $tanggalKlaim->isSameDay(today())) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Hadiah misi sudah diklaim hari ini. Kembali besok untuk klaim lagi.',
                    ], 400);
                }
            } else {
                if (! $progress) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Misi belum dimulai',
                    ], 400);
                }

                if ($progress->progress < $mission->target_jumlah) {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Misi belum selesai',
                    ], 400);
                }

                if ($progress->status === 'claimed') {
                    return response()->json([
                        'status' => 'error',
                        'message' => 'Hadiah misi sudah diklaim',
                    ], 400);
                }
            }

            $progress->update([
                'status' => 'claimed',
                'terakhir_klaim_tanggal' => today(),
            ]);

            // Tambah koin ke wallet
            $wallet = Wallet::where('user_id', $user->id)->lockForUpdate()->first();
            if (! $wallet) {
                $wallet = Wallet::create([
                    'user_id' => $user->id,
                    'saldo_koin' => 0,
                    'total_koin_diperoleh' => 0,
                    'total_sampah_kg' => 0,
                ]);
            }
            $wallet->increment('saldo_koin', $mission->koin_reward);
            $wallet->increment('total_koin_diperoleh', $mission->koin_reward);

            TransaksiKoin::create([
                'user_id' => $user->id,
                'tipe' => 'masuk',
                'jumlah_koin' => $mission->koin_reward,
                'sumber' => 'mission',
                'referensi_id' => $progress->id,
                'keterangan' => 'Klaim misi: '.$mission->judul,
            ]);

            return response()->json([
                'status' => 'success',
                'message' => 'Hadiah misi berhasil diklaim!',
                'data' => [
                    'progress' => $progress,
                    'koin_diperoleh' => (float) $mission->koin_reward,
                    'sisa_koin' => (float) $wallet->fresh()->saldo_koin,
                ],
            ]);
        });
    }
}
