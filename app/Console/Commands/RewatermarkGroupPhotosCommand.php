<?php

namespace App\Console\Commands;

use App\Services\AuditService;
use App\Services\GroupPhotoService;
use Illuminate\Console\Command;

class RewatermarkGroupPhotosCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'simaksi:rewatermark-group-photos
                            {--code= : Proses ulang hanya satu kode registrasi tertentu}
                            {--dry-run : Simulasi tanpa mengubah berkas foto atau database}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Terapkan ulang banner watermark terbaru (logo & ikon gunung) pada foto regu SIMAKSI yang sudah tersimpan di server.';

    /**
     * Execute the console command.
     */
    public function handle(GroupPhotoService $photoService): int
    {
        $code = $this->option('code');
        $dryRun = (bool) $this->option('dry-run');

        $modeLabel = $dryRun ? ' [DRY-RUN]' : '';
        $targetLabel = $code ? "kode {$code}" : 'seluruh foto regu yang ada';
        $this->info("Menjalankan regenerate watermark{$modeLabel} untuk {$targetLabel}...");

        $repairedGate = $photoService->repairStaleGatePhotoPaths($code, $dryRun);
        if ($repairedGate > 0) {
            $this->info(($dryRun ? 'Akan memperbaiki' : 'Memperbaiki')." {$repairedGate} path gate_photo_path yang tertinggal.");
        }

        $stats = $photoService->rewatermarkAll($code, $dryRun);

        $this->table(
            ['Ditemukan di DB', $dryRun ? 'Akan Diproses' : 'Berhasil', 'Berkas Hilang', 'Gagal'],
            [[$stats['total'], $stats['processed'], $stats['missing'], $stats['failed']]]
        );

        foreach ($stats['errors'] as $error) {
            $this->error(" - {$error}");
        }

        if (! $dryRun && $stats['processed'] > 0) {
            AuditService::log(
                action: 'GROUP_PHOTOS_REWATERMARKED',
                entityType: 'SystemMaintenance',
                entityId: null,
                description: "Regenerate watermark foto regu selesai: {$stats['processed']} berhasil, {$stats['missing']} hilang, {$stats['failed']} gagal.",
                payload: [
                    'code' => $code ?: null,
                    'stats' => $stats,
                ]
            );
        }

        if ($stats['failed'] > 0) {
            return self::FAILURE;
        }

        $this->info($dryRun
            ? 'Simulasi selesai. Jalankan tanpa --dry-run untuk menerapkan perubahan.'
            : 'Regenerate watermark foto regu selesai.');

        return self::SUCCESS;
    }
}
