<?php

namespace App\Http\Controllers;

use App\Services\Export\TripExcelBatchExportService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class TripExcelExportDownloadController extends Controller
{
    public function __invoke(Request $request, string $exportId): StreamedResponse
    {
        $disk = Storage::disk(TripExcelBatchExportService::STORAGE_DISK);
        $metaPath = TripExcelBatchExportService::exportMetaPath($exportId);
        $filePath = TripExcelBatchExportService::exportFilePath($exportId);

        if (! $disk->exists($metaPath) || ! $disk->exists($filePath)) {
            abort(404, 'File xuất Excel đã hết hạn hoặc không tồn tại.');
        }

        $meta = json_decode((string) $disk->get($metaPath), true);
        if (! is_array($meta) || ! isset($meta['user_id'])) {
            abort(404, 'File xuất Excel không hợp lệ.');
        }

        $user = $request->user();

        if (! $user || $user->is_active === false || (int) $meta['user_id'] !== (int) $user->id) {
            abort(403, 'Bạn không có quyền tải file này.');
        }

        $filename = TripExcelBatchExportService::sanitizeFilename((string) ($meta['filename'] ?? 'export.xlsx'));

        return $disk->download($filePath, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }
}
