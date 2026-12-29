<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\SimaksiRegistration;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class GroupPhotoService
{
    protected string $disk = 'public';

    /**
     * Process, watermark, compress and store group photo for a registration.
     *
     * When replacing an existing photo, gate_photo_path is kept in sync if it
     * pointed to the deleted file (or became missing), or when $syncGatePhoto is true.
     */
    public function processAndStore(SimaksiRegistration $registration, UploadedFile $file, bool $syncGatePhoto = false): string
    {
        $filePath = $file->getRealPath();
        $mime = $file->getMimeType();

        // 1. Create GD image resource based on mime type
        $image = match ($mime) {
            'image/jpeg', 'image/jpg' => @imagecreatefromjpeg($filePath),
            'image/png' => @imagecreatefrompng($filePath),
            'image/webp' => @imagecreatefromwebp($filePath),
            default => null,
        };

        if (! $image) {
            // Fallback attempt with string data
            $fileData = file_get_contents($filePath);
            $image = @imagecreatefromstring($fileData);
        }

        if (! $image) {
            throw new \RuntimeException('Format gambar tidak didukung atau berkas rusak. Gunakan format JPG, PNG, atau WebP.');
        }

        // 2. Auto-rotate based on EXIF orientation if available (common in mobile cameras)
        if (function_exists('exif_read_data') && in_array($mime, ['image/jpeg', 'image/jpg'])) {
            try {
                $exif = @exif_read_data($filePath);
                if (! empty($exif['Orientation'])) {
                    $image = match ($exif['Orientation']) {
                        3 => imagerotate($image, 180, 0),
                        6 => imagerotate($image, -90, 0),
                        8 => imagerotate($image, 90, 0),
                        default => $image,
                    };
                }
            } catch (\Throwable $e) {
                // Ignore exif reading failure
            }
        }

        $origWidth = imagesx($image);
        $origHeight = imagesy($image);

        // 3. Proportional downscale if too large (standardize max width: 1400px)
        $maxWidth = 1400;
        if ($origWidth > $maxWidth) {
            $newWidth = $maxWidth;
            $newHeight = (int) round(($origHeight / $origWidth) * $newWidth);

            $resized = imagecreatetruecolor($newWidth, $newHeight);
            imagecopyresampled($resized, $image, 0, 0, 0, 0, $newWidth, $newHeight, $origWidth, $origHeight);
            imagedestroy($image);
            $image = $resized;
            $width = $newWidth;
            $height = $newHeight;
        } else {
            $width = $origWidth;
            $height = $origHeight;
        }

        // 4. Apply Watermark Overlay
        $this->applyWatermark($image, $width, $height, $registration);

        // 5. Prepare target storage directory: group_photos/YYYY/MM
        $now = Carbon::now();
        $dir = 'group_photos/'.$now->format('Y/m');
        if (! Storage::disk($this->disk)->exists($dir)) {
            Storage::disk($this->disk)->makeDirectory($dir);
        }

        $oldGroupPath = $registration->group_photo_path;
        $oldGatePath = $registration->gate_photo_path;

        $cleanCode = preg_replace('/[^A-Za-z0-9_-]/', '', $registration->registration_code);
        $fileName = $cleanCode.'_'.time().'_'.Str::lower(Str::random(4)).'.webp';
        $relativeStoragePath = $dir.'/'.$fileName;
        $fullSavePath = Storage::disk($this->disk)->path($relativeStoragePath);

        // Save as WebP with 82% quality (great compression, sharp text)
        $saved = imagewebp($image, $fullSavePath, 82);
        imagedestroy($image);

        if (! $saved) {
            throw new \RuntimeException('Gagal menyimpan berkas foto regu ke penyimpanan server.');
        }

        // 6. Keep gate_photo_path in sync so photoUrl() never points to a deleted file
        $updates = [
            'group_photo_path' => $relativeStoragePath,
            'group_photo_uploaded_at' => $now,
        ];

        $gatePathWasSame = $oldGatePath && $oldGroupPath && $oldGatePath === $oldGroupPath;
        $gatePathMissing = $oldGatePath && ! Storage::disk($this->disk)->exists($oldGatePath);
        if ($syncGatePhoto || $gatePathWasSame || $gatePathMissing) {
            $updates['gate_photo_path'] = $relativeStoragePath;
        }

        $registration->update($updates);

        // 7. Remove old file(s) only after the new file is saved and DB is updated
        if ($oldGroupPath && $oldGroupPath !== $relativeStoragePath && Storage::disk($this->disk)->exists($oldGroupPath)) {
            Storage::disk($this->disk)->delete($oldGroupPath);
        }
        if ($syncGatePhoto && $oldGatePath && $oldGatePath !== $oldGroupPath && $oldGatePath !== $relativeStoragePath && Storage::disk($this->disk)->exists($oldGatePath)) {
            Storage::disk($this->disk)->delete($oldGatePath);
        }

        return $relativeStoragePath;
    }

    /**
     * Re-apply the latest watermark banner onto an existing stored group photo.
     *
     * Because raw un-watermarked originals are not kept on disk, the bottom
     * legacy banner zone (18% height, min 110px) is fully covered with an
     * opaque panel and the original upload timestamp is preserved.
     */
    public function rewatermarkExisting(SimaksiRegistration $registration): bool
    {
        $oldPath = $registration->group_photo_path;
        if (! $oldPath || ! Storage::disk($this->disk)->exists($oldPath)) {
            return false;
        }

        $fullOldPath = Storage::disk($this->disk)->path($oldPath);
        $image = $this->loadImageFile($fullOldPath);

        if (! $image) {
            throw new \RuntimeException("Gagal membaca berkas foto regu {$registration->registration_code}: {$oldPath}");
        }

        $width = imagesx($image);
        $height = imagesy($image);
        $originalTime = $registration->group_photo_uploaded_at ?? Carbon::now();

        $this->applyWatermark($image, $width, $height, $registration, $originalTime, true);

        $dir = dirname($oldPath);
        if ($dir === '.' || $dir === '') {
            $dir = 'group_photos/'.Carbon::parse($originalTime)->format('Y/m');
        }
        if (! Storage::disk($this->disk)->exists($dir)) {
            Storage::disk($this->disk)->makeDirectory($dir);
        }

        $cleanCode = preg_replace('/[^A-Za-z0-9_-]/', '', $registration->registration_code);
        $fileName = $cleanCode.'_'.time().'_'.Str::lower(Str::random(4)).'.webp';
        $relativeNewPath = $dir.'/'.$fileName;
        $fullNewPath = Storage::disk($this->disk)->path($relativeNewPath);

        $saved = imagewebp($image, $fullNewPath, 82);
        imagedestroy($image);

        if (! $saved) {
            throw new \RuntimeException("Gagal menyimpan hasil regenerate foto regu {$registration->registration_code}.");
        }

        $updates = [
            'group_photo_path' => $relativeNewPath,
        ];
        if ($registration->gate_photo_path === $oldPath) {
            $updates['gate_photo_path'] = $relativeNewPath;
        }
        $registration->update($updates);

        if ($oldPath !== $relativeNewPath && Storage::disk($this->disk)->exists($oldPath)) {
            Storage::disk($this->disk)->delete($oldPath);
        }

        return true;
    }

    /**
     * Re-watermark all existing group photos (or a single registration code).
     *
     * @return array{total: int, processed: int, missing: int, failed: int, errors: list<string>}
     */
    public function rewatermarkAll(?string $code = null, bool $dryRun = false): array
    {
        $query = SimaksiRegistration::query()->whereNotNull('group_photo_path');

        if ($code !== null && trim($code) !== '') {
            $query->where('registration_code', strtoupper(trim($code)));
        }

        $registrations = $query->orderBy('id')->get();

        $stats = [
            'total' => $registrations->count(),
            'processed' => 0,
            'missing' => 0,
            'failed' => 0,
            'errors' => [],
        ];

        foreach ($registrations as $reg) {
            $exists = $reg->group_photo_path && Storage::disk($this->disk)->exists($reg->group_photo_path);

            if (! $exists) {
                $stats['missing']++;

                continue;
            }

            if ($dryRun) {
                $stats['processed']++;

                continue;
            }

            try {
                if ($this->rewatermarkExisting($reg)) {
                    $stats['processed']++;
                } else {
                    $stats['missing']++;
                }
            } catch (\Throwable $e) {
                $stats['failed']++;
                $stats['errors'][] = "{$reg->registration_code}: {$e->getMessage()}";
                Log::warning("Gagal regenerate watermark foto regu {$reg->registration_code}: ".$e->getMessage());
            }
        }

        return $stats;
    }

    /**
     * Repair DB rows where gate_photo_path points to a missing file (e.g. old
     * renamed path) while group_photo_path points to a valid existing file.
     */
    public function repairStaleGatePhotoPaths(?string $code = null, bool $dryRun = false): int
    {
        $query = SimaksiRegistration::query()
            ->whereNotNull('gate_photo_path')
            ->whereNotNull('group_photo_path')
            ->whereColumn('gate_photo_path', '!=', 'group_photo_path');

        if ($code !== null && trim($code) !== '') {
            $query->where('registration_code', strtoupper(trim($code)));
        }

        $repaired = 0;
        foreach ($query->get() as $reg) {
            $gateExists = Storage::disk($this->disk)->exists($reg->gate_photo_path);
            $groupExists = Storage::disk($this->disk)->exists($reg->group_photo_path);

            if (! $gateExists && $groupExists) {
                if (! $dryRun) {
                    $reg->update(['gate_photo_path' => $reg->group_photo_path]);
                }
                $repaired++;
            }
        }

        return $repaired;
    }

    /**
     * Draw professional watermark banner with SAMSARA branding on the bottom of the image.
     *
     * Layout (bottom banner, 2-panel):
     *  ┌──────────────────────────────────────────────────────────────────────┐
     *  │ ░ ACCENT LINE (orange) ░░░░░░░░░░░░░░░░░░░░░░░░░░░░░░░░░░░░░░░░░░░ │
     *  │  [LOGO]  SAMSARA EXPEDITION  │  REG: xxx  •  KETUA: yyy (N PENDAKI) │
     *  │          ▲ GUNUNG CIKURAY    │  WAKTU: ...                          │
     *  │                              │  ✔ MANIFEST TERVALIDASI RESMI        │
     *  └──────────────────────────────────────────────────────────────────────┘
     */
    protected function applyWatermark(
        &$image,
        int $width,
        int $height,
        SimaksiRegistration $registration,
        ?\DateTimeInterface $uploadedAt = null,
        bool $coverLegacyBanner = false
    ): void {
        // --- Sizing ---
        $accentH = max(4, (int) round($width / 280));
        if ($coverLegacyBanner) {
            $detectedStartY = $this->detectLegacyBannerStartY($image, $width, $height);
            $fallbackHeight = min($height, max(110, (int) round($height * 0.18)) + 2);
            $startY         = $detectedStartY ?? ($height - $fallbackHeight);
            $bannerHeight   = $height - $startY;
        } else {
            $bannerHeight = max(110, min((int) round($height * 0.18), (int) round($width * 0.155)));
            $startY       = $height - $bannerHeight;
        }
        $contentTop = $startY + $accentH;
        $contentH   = $bannerHeight - $accentH;

        // --- Colours ---
        // Use fully opaque background when replacing an existing banner so old text cannot bleed through.
        $darkAlpha  = $coverLegacyBanner ? 0 : 18;
        $panelAlpha = $coverLegacyBanner ? 0 : 14;
        $bgDark    = imagecolorallocatealpha($image, 8, 10, 16, $darkAlpha);
        $bgPanel   = imagecolorallocatealpha($image, 22, 28, 39, $panelAlpha);
        $orange    = imagecolorallocate($image, 255, 85, 30);
        $orangeDim = imagecolorallocate($image, 160, 48, 12);
        $white     = imagecolorallocate($image, 255, 255, 255);
        $offWhite  = imagecolorallocate($image, 220, 225, 232);
        $emerald   = imagecolorallocate($image, 52, 211, 153);
        $divider   = imagecolorallocate($image, 62, 74, 96);

        imagealphablending($image, true);

        // Full banner background
        imagefilledrectangle($image, 0, $startY, $width, $height, $bgDark);

        // Top accent line (orange)
        imagefilledrectangle($image, 0, $startY, $width, $contentTop - 1, $orange);

        // --- Font paths ---
        $fontBold    = base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans-Bold.ttf');
        $fontRegular = base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans.ttf');
        $hasTtf      = function_exists('imagettftext') && file_exists($fontBold) && file_exists($fontRegular);

        // --- Expedition profile ---
        $expProfile = AppSetting::getExpeditionProfile();
        $mountain   = strtoupper($expProfile['mountain_name'] ?? 'GUNUNG CIKURAY');
        $expName    = strtoupper($expProfile['expedition_name'] ?? 'SAMSARA EXPEDITION');

        // --- Content strings ---
        $reg         = $registration->registration_code;
        $leaderName  = strtoupper($registration->leader_name);
        $totalPeople = (int) $registration->total_climbers;
        $timeSource  = $uploadedAt ? Carbon::instance($uploadedAt) : Carbon::now();
        $timestamp   = $timeSource->translatedFormat('d M Y, H:i') . ' WIB';

        $infoLine1 = "REG: {$reg}  •  KETUA: {$leaderName} ({$totalPeople} PENDAKI)";
        $infoLine2 = "WAKTU: {$timestamp}";
        $infoLine3 = '✔ MANIFEST TERVALIDASI RESMI';

        // --- Load branding logo (uploaded app_logo -> fallback app icon) ---
        $logo = $this->loadBrandingLogo($expProfile);

        // --- Adaptive brand panel width ---
        $logoPanelW = (int) round($width * ($logo ? 0.36 : 0.28));
        $dividerX   = $logoPanelW;
        $dividerW   = max(2, (int) round($width / 650));

        // Logo panel subtle background
        imagefilledrectangle($image, 0, $contentTop, $dividerX - 1, $height, $bgPanel);

        // Vertical divider line
        imagefilledrectangle($image, $dividerX, $contentTop + (int) round($contentH * 0.14), $dividerX + $dividerW - 1, $height - (int) round($contentH * 0.14), $divider);

        $padX = max(14, (int) round($width * 0.018));

        if ($hasTtf) {
            // --- Adaptive font sizes ---
            $base         = max(10, (int) round($width / 88));   // ~16 px at 1400 px wide
            $sizeLogoMain = $base + 3;
            $sizeLogoSub  = max(9, $base - 1);
            $sizeInfoMain = $base + 2;
            $sizeInfoSub  = $base;
            $sizeVerify   = max(9, $base - 1);

            // --- Brand panel: logo + text ---
            $textStartX = $padX;
            $textMaxW   = $logoPanelW - ($padX * 2);

            if ($logo) {
                $logoMaxSize = (int) round($contentH * 0.78);
                [$dstW, $dstH] = $this->fitLogoToBox($logo, $logoMaxSize, $logoMaxSize);

                $logoGap = max(12, (int) round($width * 0.013));
                $logoX   = $padX;
                $logoY   = $contentTop + (int) round(($contentH - $dstH) / 2);

                // Subtle soft plate behind dark-edged logo crest for contrast
                $showTextBesideLogo = ($logoPanelW - ($logoX + $dstW + $logoGap + $padX)) >= 120;
                if (! $showTextBesideLogo) {
                    $logoX = (int) round(($logoPanelW - $dstW) / 2);
                }

                $this->drawLogoImage($image, $logo, $logoX, $logoY, $dstW, $dstH);
                imagedestroy($logo);

                if ($showTextBesideLogo) {
                    $textStartX = $logoX + $dstW + $logoGap;
                    $textMaxW   = max(80, $logoPanelW - $textStartX - $padX);
                } else {
                    $textMaxW = 0;
                }
            }

            if ($textMaxW > 0) {
                $fittedLogoMain = $this->fitFontSize($fontBold, $expName, $sizeLogoMain, 8, $textMaxW);
                $iconSize       = max(10, (int) round($sizeLogoSub * 1.05));
                $iconGap        = max(6, (int) round($iconSize * 0.45));
                $fittedLogoSub  = $this->fitFontSize($fontRegular, $mountain, $sizeLogoSub, 8, max(50, $textMaxW - $iconSize - $iconGap));

                $textBlockW1 = $this->measureTextWidth($fontBold, $fittedLogoMain, $expName);
                $textBlockW2 = $iconSize + $iconGap + $this->measureTextWidth($fontRegular, $fittedLogoSub, $mountain);

                if ($logo) {
                    $lx1 = $textStartX;
                    $lx2 = $textStartX;
                } else {
                    $lx1 = max($padX, (int) round(($logoPanelW - $textBlockW1) / 2));
                    $lx2 = max($padX, (int) round(($logoPanelW - $textBlockW2) / 2));
                }

                $ly1 = $contentTop + (int) round($contentH * 0.44);
                $ly2 = $contentTop + (int) round($contentH * 0.69);

                // Orange drop-shadow + main brand title
                imagettftext($image, $fittedLogoMain, 0, $lx1 + 1, $ly1 + 1, $orangeDim, $fontBold, $expName);
                imagettftext($image, $fittedLogoMain, 0, $lx1,     $ly1,     $orange,    $fontBold, $expName);

                // Vector mountain peak icon (avoids missing Unicode emoji glyph) + mountain name
                $iconY = $ly2 - (int) round($iconSize * 0.85);
                $this->drawMountainIcon($image, $lx2, $iconY, $iconSize, $orange);
                imagettftext($image, $fittedLogoSub, 0, $lx2 + $iconSize + $iconGap, $ly2, $offWhite, $fontRegular, $mountain);
            }

            // --- Info panel ---
            $infoPadX = $dividerX + $dividerW + max(18, (int) round($width * 0.02));
            $infoMaxW = max(120, $width - $infoPadX - $padX);

            $fittedInfoMain = $this->fitFontSize($fontBold, $infoLine1, $sizeInfoMain, 9, $infoMaxW);
            $fittedInfoSub  = $this->fitFontSize($fontRegular, $infoLine2, $sizeInfoSub, 8, $infoMaxW);
            $fittedVerify   = $this->fitFontSize($fontBold, $infoLine3, $sizeVerify, 8, $infoMaxW);

            $iy1 = $contentTop + (int) round($contentH * 0.34);
            $iy2 = $contentTop + (int) round($contentH * 0.59);
            $iy3 = $contentTop + (int) round($contentH * 0.82);

            // Line 1: REG + KETUA (white bold)
            imagettftext($image, $fittedInfoMain, 0, $infoPadX, $iy1, $white, $fontBold, $infoLine1);

            // Line 2: timestamp (off-white regular)
            imagettftext($image, $fittedInfoSub, 0, $infoPadX, $iy2, $offWhite, $fontRegular, $infoLine2);

            // Line 3: verification badge (emerald)
            imagettftext($image, $fittedVerify, 0, $infoPadX, $iy3, $emerald, $fontBold, $infoLine3);
        } else {
            // --- GD built-in font fallback (no TTF) ---
            $px = 14;
            $sy = $contentTop + 12;

            if ($logo) {
                $logoMaxSize = (int) round($contentH * 0.72);
                [$dstW, $dstH] = $this->fitLogoToBox($logo, $logoMaxSize, $logoMaxSize);
                $this->drawLogoImage($image, $logo, $px, $contentTop + (int) round(($contentH - $dstH) / 2), $dstW, $dstH);
                imagedestroy($logo);
                $px += $dstW + 12;
            }

            imagestring($image, 5, $px, $sy, $expName, $orange);
            $this->drawMountainIcon($image, $px, $sy + 24, 10, $orange);
            imagestring($image, 3, $px + 15, $sy + 22, $mountain, $offWhite);

            $infoX = $dividerX + $dividerW + 14;
            imagestring($image, 4, $infoX, $sy, $infoLine1, $white);
            imagestring($image, 3, $infoX, $sy + 22, $infoLine2, $offWhite);
            imagestring($image, 3, $infoX, $sy + 44, $infoLine3, $emerald);
        }
    }

    /**
     * Load the configured expedition logo image from storage, falling back to app icon.
     */
    protected function loadBrandingLogo(array $expProfile): ?\GdImage
    {
        $candidates = [];

        if (! empty($expProfile['app_logo']) && Storage::disk($this->disk)->exists($expProfile['app_logo'])) {
            $candidates[] = Storage::disk($this->disk)->path($expProfile['app_logo']);
        }

        $fallbackIcon = public_path('assets/icons/icon-512.png');
        if (is_file($fallbackIcon)) {
            $candidates[] = $fallbackIcon;
        }

        foreach ($candidates as $path) {
            $img = $this->loadImageFile($path);

            if ($img) {
                imagealphablending($img, false);
                imagesavealpha($img, true);

                return $img;
            }
        }

        return null;
    }

    /**
     * Detect the top Y coordinate of an existing orange watermark accent line
     * in the bottom region of an image so regeneration replaces it cleanly
     * without leaving a double orange bar.
     */
    protected function detectLegacyBannerStartY(\GdImage $image, int $width, int $height): ?int
    {
        $scanFromY = max(0, (int) round($height * 0.70));
        $scanToY   = max($scanFromY, $height - 60);
        $sampleStep = max(1, (int) round($width / 40));
        $startX     = (int) round($width * 0.1);
        $endX       = (int) round($width * 0.9);

        for ($y = $scanFromY; $y <= $scanToY; $y++) {
            $hits = 0;
            $samples = 0;

            for ($x = $startX; $x <= $endX; $x += $sampleStep) {
                $rgb = imagecolorat($image, $x, $y);
                $r = ($rgb >> 16) & 0xFF;
                $g = ($rgb >> 8) & 0xFF;
                $b = $rgb & 0xFF;

                $samples++;
                if ($r >= 210 && $g >= 45 && $g <= 130 && $b <= 75) {
                    $hits++;
                }
            }

            if ($samples > 0 && ($hits / $samples) >= 0.80) {
                return $y;
            }
        }

        return null;
    }

    /**
     * Load a GD image resource from a local file path (PNG, JPEG, WebP, or string fallback).
     */
    protected function loadImageFile(string $path): ?\GdImage
    {
        if (! is_file($path)) {
            return null;
        }

        $mime = @mime_content_type($path) ?: '';
        $img = match ($mime) {
            'image/png' => @imagecreatefrompng($path),
            'image/jpeg', 'image/jpg' => @imagecreatefromjpeg($path),
            'image/webp' => @imagecreatefromwebp($path),
            default => null,
        };

        if (! $img) {
            $raw = @file_get_contents($path);
            if ($raw !== false) {
                $img = @imagecreatefromstring($raw);
            }
        }

        return $img instanceof \GdImage ? $img : null;
    }

    /**
     * Calculate proportional logo dimensions constrained within maxW x maxH.
     *
     * @return array{0: int, 1: int}
     */
    protected function fitLogoToBox(\GdImage $logo, int $maxW, int $maxH): array
    {
        $srcW = max(1, imagesx($logo));
        $srcH = max(1, imagesy($logo));
        $scale = min($maxW / $srcW, $maxH / $srcH);

        return [
            max(1, (int) round($srcW * $scale)),
            max(1, (int) round($srcH * $scale)),
        ];
    }

    /**
     * Composite logo onto canvas preserving alpha transparency.
     */
    protected function drawLogoImage(\GdImage $canvas, \GdImage $logo, int $dstX, int $dstY, int $dstW, int $dstH): void
    {
        $srcW = imagesx($logo);
        $srcH = imagesy($logo);

        $resized = imagecreatetruecolor($dstW, $dstH);
        imagealphablending($resized, false);
        imagesavealpha($resized, true);
        $transparent = imagecolorallocatealpha($resized, 0, 0, 0, 127);
        imagefilledrectangle($resized, 0, 0, $dstW, $dstH, $transparent);
        imagecopyresampled($resized, $logo, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);

        imagealphablending($canvas, true);
        imagecopy($canvas, $resized, $dstX, $dstY, 0, 0, $dstW, $dstH);
        imagedestroy($resized);
    }

    /**
     * Draw a crisp vector twin-peak mountain icon so no Unicode emoji font glyph is required.
     */
    protected function drawMountainIcon(\GdImage $image, int $x, int $y, int $size, int $color): void
    {
        $baseY = $y + $size;

        // Primary tall peak (left-center)
        $mainPeak = [
            $x, $baseY,
            $x + (int) round($size * 0.42), $y + (int) round($size * 0.12),
            $x + (int) round($size * 0.84), $baseY,
        ];
        imagefilledpolygon($image, $mainPeak, $color);

        // Secondary smaller peak (right)
        $sidePeak = [
            $x + (int) round($size * 0.48), $baseY,
            $x + (int) round($size * 0.78), $y + (int) round($size * 0.42),
            $x + $size + (int) round($size * 0.14), $baseY,
        ];
        imagefilledpolygon($image, $sidePeak, $color);
    }

    /**
     * Measure rendered TTF text width in pixels.
     */
    protected function measureTextWidth(string $font, int $size, string $text): int
    {
        $bb = imagettfbbox($size, 0, $font, $text);

        return $bb ? (int) abs($bb[4] - $bb[0]) : 0;
    }

    /**
     * Shrink TTF font size down to minSize until text fits within maxWidth.
     */
    protected function fitFontSize(string $font, string $text, int $desiredSize, int $minSize, int $maxWidth): int
    {
        $size = max($minSize, $desiredSize);
        while ($size > $minSize && $this->measureTextWidth($font, $size, $text) > $maxWidth) {
            $size--;
        }

        return $size;
    }

    /**
     * Purge group photos older than retention days (default 7 days).
     */
    public function purgeExpiredPhotos(int $days = 7): int
    {
        $cutoff = Carbon::now()->subDays($days);

        // Find registrations completed or with return_date older than cutoff
        $expiredRegistrations = SimaksiRegistration::whereNotNull('group_photo_path')
            ->where(function ($q) use ($cutoff) {
                $q->where(function ($sub) use ($cutoff) {
                    $sub->where('status', 'completed')
                        ->where('checked_out_at', '<=', $cutoff);
                })->orWhere(function ($sub) use ($cutoff) {
                    $sub->where('return_date', '<=', $cutoff);
                })->orWhere(function ($sub) use ($cutoff) {
                    $sub->where('group_photo_uploaded_at', '<=', $cutoff)
                        ->whereIn('status', ['completed', 'rejected']);
                });
            })
            ->get();

        $purgedCount = 0;
        foreach ($expiredRegistrations as $reg) {
            try {
                if ($reg->group_photo_path && Storage::disk($this->disk)->exists($reg->group_photo_path)) {
                    Storage::disk($this->disk)->delete($reg->group_photo_path);
                }

                $reg->update([
                    'group_photo_path' => null,
                ]);

                $purgedCount++;
            } catch (\Throwable $e) {
                Log::warning("Gagal membersihkan foto regu SIMAKSI {$reg->registration_code}: ".$e->getMessage());
            }
        }

        return $purgedCount;
    }
}
