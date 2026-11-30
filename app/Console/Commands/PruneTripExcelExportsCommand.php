<?php

namespace App\Console\Commands;

use App\Services\Export\TripExcelBatchExportService;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

class PruneTripExcelExportsCommand extends Command
{
    protected $signature = 'exports:prune-trip-excel';

    protected $description = 'Xóa các file xuất Excel nền đã hết hạn và thư mục tạm tồn đọng';

    public function handle(): int
    {
        $disk = Storage::disk(TripExcelBatchExportService::STORAGE_DISK);
        $prefix = TripExcelBatchExportService::STORAGE_PREFIX;
        $exportCutoff = now()->subHours(TripExcelBatchExportService::EXPORT_TTL_HOURS);
        $tmpCutoff = now()->subHours(TripExcelBatchExportService::TMP_TTL_HOURS);

        $deletedExports = 0;
        $deletedTmp = 0;

        foreach ($disk->directories($prefix) as $directory) {
            $name = basename($directory);
            if ($name === 'tmp') {
                continue;
            }

            $createdAt = $this->resolveCreatedAt($disk, $directory.'/meta.json', $directory.'/export.xlsx');
            if ($createdAt !== null && $createdAt->lt($exportCutoff)) {
                $disk->deleteDirectory($directory);
                $deletedExports++;
            }
        }

        $tmpRoot = $prefix.'/tmp';
        if ($disk->exists($tmpRoot)) {
            foreach ($disk->directories($tmpRoot) as $tmpDir) {
                $createdAt = $this->resolveCreatedAt($disk, $tmpDir.'/manifest.json');
                if ($createdAt !== null && $createdAt->lt($tmpCutoff)) {
                    $disk->deleteDirectory($tmpDir);
                    $deletedTmp++;
                }
            }
        }

        $this->info("Đã dọn {$deletedExports} file Excel hết hạn và {$deletedTmp} thư mục tạm.");

        return self::SUCCESS;
    }

    private function resolveCreatedAt(
        \Illuminate\Contracts\Filesystem\Filesystem $disk,
        string $jsonPath,
        ?string $fallbackFilePath = null,
    ): ?Carbon {
        if ($disk->exists($jsonPath)) {
            try {
                $decoded = json_decode((string) $disk->get($jsonPath), true);
                if (is_array($decoded) && ! empty($decoded['created_at'])) {
                    return Carbon::parse((string) $decoded['created_at']);
                }
            } catch (Throwable) {
                // Fallback to file mtime below.
            }

            return Carbon::createFromTimestamp($disk->lastModified($jsonPath));
        }

        if ($fallbackFilePath !== null && $disk->exists($fallbackFilePath)) {
            return Carbon::createFromTimestamp($disk->lastModified($fallbackFilePath));
        }

        return null;
    }
}
