<?php

declare(strict_types=1);

namespace App\Shared\Media;

use App\Shared\Exceptions\ValidationException;
use App\Shared\Storage\StorageService;
use PDO;

/**
 * Shared handwritten-signature extraction, schema ensurement, and
 * role-based resolution helpers across Auth, SchoolAdmin, and Student domains.
 */
final class SignatureHelper
{
    private static bool $schemaEnsured = false;

    public static function ensureSchema(PDO $pdo): void
    {
        if (self::$schemaEnsured) {
            return;
        }
        try {
            $stmt = $pdo->query("SHOW COLUMNS FROM users LIKE 'signature_path'");
            if ($stmt !== false && $stmt->rowCount() === 0) {
                $pdo->exec("ALTER TABLE users ADD COLUMN signature_path VARCHAR(500) NULL DEFAULT NULL");
            }
            $stmtSchool = $pdo->query("SHOW COLUMNS FROM schools LIKE 'principal_signature_path'");
            if ($stmtSchool !== false && $stmtSchool->rowCount() === 0) {
                $pdo->exec("ALTER TABLE schools ADD COLUMN principal_signature_path VARCHAR(500) NULL DEFAULT NULL");
            }
        } catch (\Throwable $e) {
            // Ignore in restricted environments
        }
        self::$schemaEnsured = true;
    }

    /**
     * Extract handwritten signature ink from a white-paper photo into a
     * cropped, transparent PNG while preserving original stroke proportions.
     *
     * @return array{png_bytes: string, width: int, height: int}
     * @throws ValidationException
     */
    public static function extractTransparentSignature(string $rawBytes): array
    {
        if ($rawBytes === '') {
            throw new ValidationException(['signature' => 'Uploaded signature file is empty.'], 'Uploaded signature file is empty.');
        }

        if (!function_exists('imagecreatefromstring')) {
            throw new ValidationException(['signature' => 'Image processing library is unavailable on server.'], 'Image processing library is unavailable on server.');
        }

        $src = @imagecreatefromstring($rawBytes);
        if (!$src) {
            throw new ValidationException(['signature' => 'Invalid or corrupted image file. Please upload a clear PNG or JPG photo.'], 'Invalid or corrupted image file. Please upload a clear PNG or JPG photo.');
        }

        $src = self::applyExifOrientation($src, $rawBytes);
        $origW = imagesx($src);
        $origH = imagesy($src);
        if ($origW < 20 || $origH < 10) {
            imagedestroy($src);
            throw new ValidationException(['signature' => 'Signature image is too small. Please upload a clearer photo.'], 'Signature image is too small. Please upload a clearer photo.');
        }

        // Downscale oversized mobile camera photos cleanly to preserve fine stroke detail.
        $maxDim = 1600;
        if ($origW > $maxDim || $origH > $maxDim) {
            $scale = $maxDim / max($origW, $origH);
            $w = max(1, (int)round($origW * $scale));
            $h = max(1, (int)round($origH * $scale));
            $resized = imagecreatetruecolor($w, $h);
            imagealphablending($resized, false);
            imagesavealpha($resized, true);
            $trans = imagecolorallocatealpha($resized, 255, 255, 255, 127);
            imagefilledrectangle($resized, 0, 0, $w, $h, $trans);
            imagecopyresampled($resized, $src, 0, 0, 0, 0, $w, $h, $origW, $origH);
            imagedestroy($src);
            $src = $resized;
        } else {
            $w = $origW;
            $h = $origH;
        }

        // Sample grid for local paper brightness estimation (handles uneven lighting/shadows).
        $gridX = max(1, min(16, (int)ceil($w / 48)));
        $gridY = max(1, min(16, (int)ceil($h / 48)));
        $cellW = max(1, (int)ceil($w / $gridX));
        $cellH = max(1, (int)ceil($h / $gridY));

        $cellBgLum = [];
        $allSamples = [];
        $transparentSampleCount = 0;
        $totalSampleCount = 0;

        for ($gy = 0; $gy < $gridY; $gy++) {
            for ($gx = 0; $gx < $gridX; $gx++) {
                $x0 = $gx * $cellW;
                $y0 = $gy * $cellH;
                $x1 = min($w, $x0 + $cellW);
                $y1 = min($h, $y0 + $cellH);
                $step = max(1, (int)floor(min($cellW, $cellH) / 10));

                $samples = [];
                for ($y = $y0; $y < $y1; $y += $step) {
                    for ($x = $x0; $x < $x1; $x += $step) {
                        $totalSampleCount++;
                        $rgba = imagecolorat($src, $x, $y);
                        $alpha = ($rgba >> 24) & 0x7F;
                        if ($alpha >= 110) {
                            $transparentSampleCount++;
                            continue;
                        }
                        $r = ($rgba >> 16) & 0xFF;
                        $g = ($rgba >> 8) & 0xFF;
                        $b = $rgba & 0xFF;
                        $lum = $r * 0.299 + $g * 0.587 + $b * 0.114;
                        $samples[] = $lum;
                        $allSamples[] = $lum;
                    }
                }
                if (!empty($samples)) {
                    sort($samples);
                    $idx = (int)min(count($samples) - 1, floor(count($samples) * 0.85));
                    $cellBgLum[$gy][$gx] = $samples[$idx];
                } else {
                    $cellBgLum[$gy][$gx] = 245.0;
                }
            }
        }

        $globalPaperLum = 245.0;
        if (!empty($allSamples)) {
            sort($allSamples);
            $globalPaperLum = max(140.0, $allSamples[(int)min(count($allSamples) - 1, floor(count($allSamples) * 0.85))]);
        }
        // Prevent dark letterbox/border cells from pulling paper threshold down into black bars
        $minValidCellLum = max(125.0, $globalPaperLum * 0.72);
        for ($gy = 0; $gy < $gridY; $gy++) {
            for ($gx = 0; $gx < $gridX; $gx++) {
                if ($cellBgLum[$gy][$gx] < $minValidCellLum) {
                    $cellBgLum[$gy][$gx] = $globalPaperLum;
                }
            }
        }

        $totalPixels = $w * $h;
        $mask = str_repeat("\0", $totalPixels);
        $alphaMap = str_repeat("\x7F", $totalPixels);
        $pixelRgb = [];

        $hasAlphaBackground = $totalSampleCount > 0 && ($transparentSampleCount / $totalSampleCount) >= 0.05;

        for ($y = 0; $y < $h; $y++) {
            $fy = ($y + 0.5) / $cellH - 0.5;
            $gy0 = max(0, min($gridY - 1, (int)floor($fy)));
            $gy1 = max(0, min($gridY - 1, $gy0 + 1));
            $ty = max(0.0, min(1.0, $fy - $gy0));

            for ($x = 0; $x < $w; $x++) {
                $rgba = imagecolorat($src, $x, $y);
                $srcAlpha = ($rgba >> 24) & 0x7F;
                if ($srcAlpha >= 120) {
                    continue;
                }

                $r = ($rgba >> 16) & 0xFF;
                $g = ($rgba >> 8) & 0xFF;
                $b = $rgba & 0xFF;

                $fx = ($x + 0.5) / $cellW - 0.5;
                $gx0 = max(0, min($gridX - 1, (int)floor($fx)));
                $gx1 = max(0, min($gridX - 1, $gx0 + 1));
                $tx = max(0.0, min(1.0, $fx - $gx0));

                $b00 = $cellBgLum[$gy0][$gx0];
                $b10 = $cellBgLum[$gy0][$gx1];
                $b01 = $cellBgLum[$gy1][$gx0];
                $b11 = $cellBgLum[$gy1][$gx1];
                $localPaperLum = ($b00 * (1 - $tx) + $b10 * $tx) * (1 - $ty)
                    + ($b01 * (1 - $tx) + $b11 * $tx) * $ty;
                $localPaperLum = max($minValidCellLum, $localPaperLum);

                $lum = $r * 0.299 + $g * 0.587 + $b * 0.114;
                $chroma = max($r, $g, $b) - min($r, $g, $b);
                $diff = ($localPaperLum - $lum) + ($chroma * 0.35);

                $hasPreAlphaInk = $hasAlphaBackground && $srcAlpha <= 80 && ($lum < 215 || $chroma >= 20);
                $isBackground = !$hasPreAlphaInk && ($diff < 26.0 || ($lum > 228 && $chroma < 22));
                if ($isBackground) {
                    continue;
                }

                if ($diff >= 52.0) {
                    $alpha = $srcAlpha > 0 ? $srcAlpha : 0;
                } else {
                    $strength = max(0.0, min(1.0, ($diff - 26.0) / 26.0));
                    $alpha = (int)round(127 * (1.0 - $strength));
                    $alpha = max($srcAlpha, min(115, $alpha));
                }

                $idx = $y * $w + $x;
                $mask[$idx] = "\x01";
                $alphaMap[$idx] = chr($alpha);
                $pixelRgb[$idx] = ($r << 16) | ($g << 8) | $b;
            }
        }
        imagedestroy($src);

        // Strip dark gallery letterbox bars & thin edge screenshot borders (top/bottom first, then left/right)
        $rowCount = array_fill(0, $h, 0);
        for ($y = 0; $y < $h; $y++) {
            $rc = 0;
            $base = $y * $w;
            for ($x = 0; $x < $w; $x++) {
                if ($mask[$base + $x] === "\x01") {
                    $rc++;
                }
            }
            $rowCount[$y] = $rc;
        }

        $clearMaskRow = static function (string &$m, int $y, int $width): void {
            $base = $y * $width;
            for ($x = 0; $x < $width; $x++) {
                $m[$base + $x] = "\0";
            }
        };
        $clearMaskCol = static function (string &$m, int $x, int $width, int $height): void {
            for ($y = 0; $y < $height; $y++) {
                $m[$y * $width + $x] = "\0";
            }
        };

        $rowBarThresh = (int)ceil($w * 0.45);
        $topY = 0;
        while ($topY < $h && $rowCount[$topY] >= $rowBarThresh) {
            $clearMaskRow($mask, $topY, $w);
            $topY++;
        }
        $bottomY = $h - 1;
        while ($bottomY >= $topY && $rowCount[$bottomY] >= $rowBarThresh) {
            $clearMaskRow($mask, $bottomY, $w);
            $bottomY--;
        }

        $remainingH = max(1, $bottomY - $topY + 1);
        $colCount = array_fill(0, $w, 0);
        for ($y = $topY; $y <= $bottomY; $y++) {
            $base = $y * $w;
            for ($x = 0; $x < $w; $x++) {
                if ($mask[$base + $x] === "\x01") {
                    $colCount[$x]++;
                }
            }
        }
        $colBarThresh = (int)ceil($remainingH * 0.45);
        for ($x = 0; $x < $w && $colCount[$x] >= $colBarThresh; $x++) {
            $clearMaskCol($mask, $x, $w, $h);
        }
        for ($x = $w - 1; $x >= 0 && $colCount[$x] >= $colBarThresh; $x--) {
            $clearMaskCol($mask, $x, $w, $h);
        }

        // Remove any large dark border/desk components connected to outer 3px frame via BFS
        $visited = str_repeat("\0", $totalPixels);
        $minAreaToStrip = max(250, (int)($totalPixels * 0.006));
        $hasAlphaBackground = $totalSampleCount > 0 && ($transparentSampleCount / $totalSampleCount) >= 0.05;

        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                if ($x >= 3 && $x < $w - 3 && $y >= 3 && $y < $h - 3) {
                    continue;
                }
                $startIdx = $y * $w + $x;
                if ($mask[$startIdx] !== "\x01" || $visited[$startIdx] === "\x01") {
                    continue;
                }
                $queue = [$startIdx];
                $visited[$startIdx] = "\x01";
                $comp = [];
                $cMinX = $w; $cMaxX = 0; $cMinY = $h; $cMaxY = 0;

                for ($qi = 0; $qi < count($queue); $qi++) {
                    $cur = $queue[$qi];
                    $comp[] = $cur;
                    $cx = $cur % $w;
                    $cy = intdiv($cur, $w);
                    if ($cx < $cMinX) $cMinX = $cx;
                    if ($cx > $cMaxX) $cMaxX = $cx;
                    if ($cy < $cMinY) $cMinY = $cy;
                    if ($cy > $cMaxY) $cMaxY = $cy;

                    $neighbors = [];
                    if ($cx > 0) $neighbors[] = $cur - 1;
                    if ($cx + 1 < $w) $neighbors[] = $cur + 1;
                    if ($cy > 0) $neighbors[] = $cur - $w;
                    if ($cy + 1 < $h) $neighbors[] = $cur + $w;

                    foreach ($neighbors as $nb) {
                        if ($mask[$nb] === "\x01" && $visited[$nb] !== "\x01") {
                            $visited[$nb] = "\x01";
                            $queue[] = $nb;
                        }
                    }
                }

                $cW = $cMaxX - $cMinX + 1;
                $cH = $cMaxY - $cMinY + 1;
                $compCount = count($comp);
                $isBorderFrame = $compCount >= $minAreaToStrip
                    || ($cW >= $w * 0.35 && $cH <= 18)
                    || ($cH >= $h * 0.35 && $cW <= 18);
                if ($isBorderFrame) {
                    foreach ($comp as $cIdx) {
                        $mask[$cIdx] = "\0";
                    }
                }
            }
        }

        // Despeckle tiny isolated dust dots (< 12 px) before canonical scaling
        $despeckleVisited = str_repeat("\0", $totalPixels);
        for ($y = 0; $y < $h; $y++) {
            $base = $y * $w;
            for ($x = 0; $x < $w; $x++) {
                $sIdx = $base + $x;
                if ($mask[$sIdx] !== "\x01" || $despeckleVisited[$sIdx] === "\x01") {
                    continue;
                }
                $q = [$sIdx];
                $despeckleVisited[$sIdx] = "\x01";
                for ($qi = 0; $qi < count($q); $qi++) {
                    $cur = $q[$qi];
                    $cx = $cur % $w;
                    $cy = intdiv($cur, $w);
                    for ($dy = -1; $dy <= 1; $dy++) {
                        $ny = $cy + $dy;
                        if ($ny < 0 || $ny >= $h) continue;
                        for ($dx = -1; $dx <= 1; $dx++) {
                            if ($dx === 0 && $dy === 0) continue;
                            $nx = $cx + $dx;
                            if ($nx < 0 || $nx >= $w) continue;
                            $nb = $ny * $w + $nx;
                            if ($mask[$nb] === "\x01" && $despeckleVisited[$nb] !== "\x01") {
                                $despeckleVisited[$nb] = "\x01";
                                $q[] = $nb;
                            }
                        }
                    }
                    if (count($q) >= 12) {
                        break;
                    }
                }
                if (count($q) < 12) {
                    foreach ($q as $dIdx) {
                        $mask[$dIdx] = "\0";
                    }
                }
            }
        }

        // Compute tight ink bounds after despeckling
        $minX = $w;
        $minY = $h;
        $maxX = -1;
        $maxY = -1;
        $inkPixels = 0;
        $strongInkPixels = 0;

        for ($y = 0; $y < $h; $y++) {
            $base = $y * $w;
            for ($x = 0; $x < $w; $x++) {
                $idx = $base + $x;
                if ($mask[$idx] !== "\x01") {
                    continue;
                }
                $inkPixels++;
                $alpha = ord($alphaMap[$idx]);
                if ($alpha <= 75) {
                    $strongInkPixels++;
                    if ($x < $minX) $minX = $x;
                    if ($x > $maxX) $maxX = $x;
                    if ($y < $minY) $minY = $y;
                    if ($y > $maxY) $maxY = $y;
                }
            }
        }

        $inkRatio = $inkPixels / max(1, $totalPixels);

        if ($strongInkPixels < 25 || $maxX <= $minX || $maxY <= $minY || ($maxX - $minX) < 8 || ($maxY - $minY) < 4) {
            throw new ValidationException(
                ['signature' => 'Could not detect a clear handwritten signature. Please sign clearly on plain white paper and upload a well-lit photo.'],
                'Could not detect a clear handwritten signature. Please sign clearly on plain white paper and upload a well-lit photo.'
            );
        }

        if ($inkRatio > 0.65) {
            throw new ValidationException(
                ['signature' => 'The uploaded image has too much dark background or noise. Please upload a photo of your signature on plain white paper.'],
                'The uploaded image has too much dark background or noise. Please upload a photo of your signature on plain white paper.'
            );
        }

        // High-Resolution Smooth Vector-Like Beautification (NO binary skeletonization -> zero dots/lumps):
        // 1) Normalize cropped continuous-tone opacity onto HD 1150x380 canonical canvas
        // 2) Measure natural stroke thickness & apply continuous soft-max / soft-min to constant ~11px stroke
        // 3) Apply 3x3 Gaussian anti-aliasing + Hermite smoothstep in Crimson Red (#C62828)
        $sigW = $maxX - $minX + 1;
        $sigH = $maxY - $minY + 1;

        $srcCrop = imagecreatetruecolor($sigW, $sigH);
        imagealphablending($srcCrop, false);
        imagesavealpha($srcCrop, true);
        $clearSrc = imagecolorallocatealpha($srcCrop, 255, 255, 255, 127);
        imagefilledrectangle($srcCrop, 0, 0, $sigW, $sigH, $clearSrc);

        $alphaColors = [];
        for ($a = 0; $a <= 127; $a++) {
            $alphaColors[$a] = imagecolorallocatealpha($srcCrop, 0, 0, 0, $a);
        }
        for ($y = $minY; $y <= $maxY; $y++) {
            $base = $y * $w;
            for ($x = $minX; $x <= $maxX; $x++) {
                $idx = $base + $x;
                if ($mask[$idx] !== "\x01") {
                    continue;
                }
                $rawOp = (127 - ord($alphaMap[$idx])) / 127.0;
                $boost = min(1.0, pow($rawOp, 0.55) * 1.25);
                $gdA = max(0, min(126, (int)round(127 * (1.0 - $boost))));
                imagesetpixel($srcCrop, $x - $minX, $y - $minY, $alphaColors[$gdA]);
            }
        }

        $scale = min(1150.0 / $sigW, 380.0 / $sigH);
        $innerW = max(24, (int)round($sigW * $scale));
        $innerH = max(16, (int)round($sigH * $scale));
        $cPad = 18;
        $cW = $innerW + 2 * $cPad;
        $cH = $innerH + 2 * $cPad;

        $canon = imagecreatetruecolor($cW, $cH);
        imagealphablending($canon, false);
        imagesavealpha($canon, true);
        $clearCanon = imagecolorallocatealpha($canon, 255, 255, 255, 127);
        imagefilledrectangle($canon, 0, 0, $cW, $cH, $clearCanon);
        imagecopyresampled($canon, $srcCrop, $cPad, $cPad, 0, 0, $innerW, $innerH, $sigW, $sigH);
        imagedestroy($srcCrop);

        $cTotal = $cW * $cH;
        $op = array_fill(0, $cTotal, 0.0);
        for ($y = 0; $y < $cH; $y++) {
            $base = $y * $cW;
            for ($x = 0; $x < $cW; $x++) {
                $gdA = (imagecolorat($canon, $x, $y) >> 24) & 0x7F;
                $op[$base + $x] = (127 - $gdA) / 127.0;
            }
        }
        imagedestroy($canon);

        // Estimate natural stroke width (2 * inkArea / edgePerimeter)
        $inkArea = 0;
        $edgeCount = 0;
        for ($y = 1; $y < $cH - 1; $y++) {
            $base = $y * $cW;
            for ($x = 1; $x < $cW - 1; $x++) {
                $idx = $base + $x;
                if ($op[$idx] < 0.40) {
                    continue;
                }
                $inkArea++;
                if ($op[$idx - 1] < 0.40 || $op[$idx + 1] < 0.40 || $op[$idx - $cW] < 0.40 || $op[$idx + $cW] < 0.40) {
                    $edgeCount++;
                }
            }
        }
        $avgStrokePx = $edgeCount > 0 ? ($inkArea / $edgeCount) * 2.0 : 11.0;
        $targetStrokePx = 11.0; // Constant medium-bold thickness on 380px-high HD canvas
        $deltaR = max(-1.5, min(4.2, ($targetStrokePx - $avgStrokePx) / 2.0));

        if ($deltaR > 0.25) {
            // Smooth continuous circular soft-max dilation (widens thin pen uniformly with zero bumps)
            $rInt = (int)ceil($deltaR + 0.9);
            $kernel = [];
            for ($dy = -$rInt; $dy <= $rInt; $dy++) {
                for ($dx = -$rInt; $dx <= $rInt; $dx++) {
                    if ($dx === 0 && $dy === 0) continue;
                    $d = sqrt((float)($dx * $dx + $dy * $dy));
                    $wFactor = ($deltaR + 0.85 - $d) / 1.15;
                    if ($wFactor > 0.0) {
                        $kernel[] = [$dx, $dy, min(1.0, $wFactor)];
                    }
                }
            }
            $dilated = $op;
            for ($y = 0; $y < $cH; $y++) {
                $base = $y * $cW;
                for ($x = 0; $x < $cW; $x++) {
                    $idx = $base + $x;
                    $best = $op[$idx];
                    if ($best < 0.99) {
                        foreach ($kernel as $k) {
                            $nx = $x + $k[0];
                            $ny = $y + $k[1];
                            if ($nx < 0 || $nx >= $cW || $ny < 0 || $ny >= $cH) continue;
                            $cand = $op[$ny * $cW + $nx] * $k[2];
                            if ($cand > $best) {
                                $best = $cand;
                                if ($best >= 0.99) break;
                            }
                        }
                    }
                    $dilated[$idx] = $best;
                }
            }
            $op = $dilated;
        } elseif ($deltaR < -0.35) {
            // Smooth continuous circular soft-min erosion (slims overly thick marker uniformly)
            $erodeR = abs($deltaR);
            $rInt = (int)ceil($erodeR + 0.3);
            $offsets = [];
            for ($dy = -$rInt; $dy <= $rInt; $dy++) {
                for ($dx = -$rInt; $dx <= $rInt; $dx++) {
                    if ($dx === 0 && $dy === 0) continue;
                    if (sqrt((float)($dx * $dx + $dy * $dy)) <= $erodeR + 0.35) {
                        $offsets[] = [$dx, $dy];
                    }
                }
            }
            $eroded = $op;
            for ($y = 0; $y < $cH; $y++) {
                $base = $y * $cW;
                for ($x = 0; $x < $cW; $x++) {
                    $idx = $base + $x;
                    $minV = $op[$idx];
                    if ($minV > 0.01) {
                        foreach ($offsets as [$dx, $dy]) {
                            $nx = $x + $dx;
                            $ny = $y + $dy;
                            $nv = ($nx < 0 || $nx >= $cW || $ny < 0 || $ny >= $cH) ? 0.0 : $op[$ny * $cW + $nx];
                            if ($nv < $minV) {
                                $minV = $nv;
                                if ($minV <= 0.01) break;
                            }
                        }
                    }
                    $eroded[$idx] = $minV;
                }
            }
            $op = $eroded;
        }

        $out = imagecreatetruecolor($cW, $cH);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        $clearPixel = imagecolorallocatealpha($out, 255, 255, 255, 127);
        imagefilledrectangle($out, 0, 0, $cW, $cH, $clearPixel);

        // Executive Crimson Red (#C62828 -> RGB 198, 40, 40)
        $redColors = [];
        for ($a = 0; $a <= 127; $a++) {
            $redColors[$a] = imagecolorallocatealpha($out, 198, 40, 40, $a);
        }

        $finalMinX = $cW;
        $finalMinY = $cH;
        $finalMaxX = -1;
        $finalMaxY = -1;

        // 3x3 Gaussian anti-aliasing + Hermite smoothstep for glossy crisp curves
        for ($y = 1; $y < $cH - 1; $y++) {
            $base = $y * $cW;
            for ($x = 1; $x < $cW - 1; $x++) {
                $idx = $base + $x;
                $blur = (
                    4.0 * $op[$idx]
                    + 2.0 * ($op[$idx - 1] + $op[$idx + 1] + $op[$idx - $cW] + $op[$idx + $cW])
                    + ($op[$idx - $cW - 1] + $op[$idx - $cW + 1] + $op[$idx + $cW - 1] + $op[$idx + $cW + 1])
                ) / 16.0;
                if ($blur <= 0.08) {
                    continue;
                }
                $t = max(0.0, min(1.0, ($blur - 0.14) / 0.56));
                $finalOp = $t * $t * (3.0 - 2.0 * $t);
                if ($finalOp <= 0.04) {
                    continue;
                }
                $gdAlpha = max(0, min(126, (int)round(127 * (1.0 - $finalOp))));
                imagesetpixel($out, $x, $y, $redColors[$gdAlpha]);
                if ($gdAlpha <= 85) {
                    if ($x < $finalMinX) $finalMinX = $x;
                    if ($x > $finalMaxX) $finalMaxX = $x;
                    if ($y < $finalMinY) $finalMinY = $y;
                    if ($y > $finalMaxY) $finalMaxY = $y;
                }
            }
        }

        if ($finalMaxX <= $finalMinX || $finalMaxY <= $finalMinY) {
            imagedestroy($out);
            throw new ValidationException(
                ['signature' => 'Could not detect a clear handwritten signature. Please sign clearly on plain white paper and upload a well-lit photo.'],
                'Could not detect a clear handwritten signature. Please sign clearly on plain white paper and upload a well-lit photo.'
            );
        }

        $pad = 10;
        $cropX0 = max(0, $finalMinX - $pad);
        $cropY0 = max(0, $finalMinY - $pad);
        $cropX1 = min($cW - 1, $finalMaxX + $pad);
        $cropY1 = min($cH - 1, $finalMaxY + $pad);
        $cropW = max(1, $cropX1 - $cropX0 + 1);
        $cropH = max(1, $cropY1 - $cropY0 + 1);

        $cropped = imagecreatetruecolor($cropW, $cropH);
        imagealphablending($cropped, false);
        imagesavealpha($cropped, true);
        $clearCrop = imagecolorallocatealpha($cropped, 255, 255, 255, 127);
        imagefilledrectangle($cropped, 0, 0, $cropW, $cropH, $clearCrop);
        imagecopy($cropped, $out, 0, 0, $cropX0, $cropY0, $cropW, $cropH);
        imagedestroy($out);

        ob_start();
        imagepng($cropped, null, 6);
        $pngBytes = (string)ob_get_clean();
        imagedestroy($cropped);

        if ($pngBytes === '') {
            throw new ValidationException(['signature' => 'Failed to generate transparent signature PNG.'], 'Failed to generate transparent signature PNG.');
        }

        return [
            'png_bytes' => $pngBytes,
            'width' => $cropW,
            'height' => $cropH,
        ];
    }

    /**
     * Validate a client-submitted transparent PNG base64 string (e.g. approved preview)
     * so an unextracted white-paper photo cannot be persisted directly.
     *
     * @throws ValidationException
     */
    public static function decodeApprovedTransparentPng(string $dataUrlOrBase64): array
    {
        $raw = trim($dataUrlOrBase64);
        if ($raw === '') {
            throw new ValidationException(['signature' => 'Approved signature image is required.'], 'Approved signature image is required.');
        }

        if (str_contains($raw, ',')) {
            $parts = explode(',', $raw, 2);
            $raw = $parts[1] ?? '';
        }

        $bytes = base64_decode($raw, true);
        if ($bytes === false || strlen($bytes) < 64) {
            throw new ValidationException(['signature' => 'Invalid signature image payload.'], 'Invalid signature image payload.');
        }

        if (!function_exists('imagecreatefromstring')) {
            // Pure-PHP PNG signature & alpha channel verification when GD is unavailable
            if (substr($bytes, 0, 8) !== "\x89PNG\r\n\x1a\n" || strlen($bytes) < 33 || substr($bytes, 12, 4) !== 'IHDR') {
                throw new ValidationException(['signature' => 'Signature must be a valid transparent PNG image.'], 'Signature must be a valid transparent PNG image.');
            }
            $ihdr = unpack('Nw/Nh/Cdepth/CcolorType', substr($bytes, 16, 10));
            $w = (int)($ihdr['w'] ?? 0);
            $h = (int)($ihdr['h'] ?? 0);
            $colorType = (int)($ihdr['colorType'] ?? 0);
            if ($w < 8 || $h < 4 || $w > 2000 || $h > 2000 || !in_array($colorType, [4, 6], true)) {
                throw new ValidationException(['signature' => 'Signature image must be a transparent PNG (RGBA).'], 'Signature image must be a transparent PNG (RGBA).');
            }
            return [
                'png_bytes' => $bytes,
                'width' => $w,
                'height' => $h,
            ];
        }

        $img = @imagecreatefromstring($bytes);
        if (!$img) {
            throw new ValidationException(['signature' => 'Corrupted signature image payload.'], 'Corrupted signature image payload.');
        }

        $w = imagesx($img);
        $h = imagesy($img);
        if ($w < 8 || $h < 4 || $w > 2000 || $h > 2000) {
            imagedestroy($img);
            throw new ValidationException(['signature' => 'Invalid extracted signature dimensions.'], 'Invalid extracted signature dimensions.');
        }

        // Verify transparency + visible ink strokes
        $transparentCount = 0;
        $inkCount = 0;
        $step = max(1, (int)floor(min($w, $h) / 120));
        for ($y = 0; $y < $h; $y += $step) {
            for ($x = 0; $x < $w; $x += $step) {
                $rgba = imagecolorat($img, $x, $y);
                $alpha = ($rgba >> 24) & 0x7F;
                if ($alpha >= 100) {
                    $transparentCount++;
                } elseif ($alpha <= 90) {
                    $inkCount++;
                }
            }
        }

        if ($inkCount < 5 || $transparentCount === 0) {
            imagedestroy($img);
            // Fallback: run extraction cleanly if somehow non-transparent image reached save
            return self::extractTransparentSignature($bytes);
        }

        imagealphablending($img, false);
        imagesavealpha($img, true);
        ob_start();
        imagepng($img, null, 6);
        $cleanPng = (string)ob_get_clean();
        imagedestroy($img);

        return [
            'png_bytes' => $cleanPng,
            'width' => $w,
            'height' => $h,
        ];
    }

    /**
     * Determine whether an authenticated user acts as Principal for their school.
     */
    public static function isPrincipalUser(PDO $pdo, array $user): bool
    {
        $role = strtoupper(trim((string)($user['role'] ?? '')));
        if ($role === 'PRINCIPAL') {
            return true;
        }

        $schoolId = isset($user['school_id']) ? (int)$user['school_id'] : 0;
        $phone = trim((string)($user['phone'] ?? ''));
        if ($schoolId <= 0 || $phone === '') {
            return false;
        }

        $digits = preg_replace('/[^0-9]/', '', $phone);
        $phone10 = strlen($digits) >= 10 ? substr($digits, -10) : '';

        $params = [':sid' => $schoolId, ':phone' => $phone];
        $cond = 'phone = :phone';
        if ($phone10 !== '') {
            $cond .= ' OR RIGHT(phone, 10) = :p10';
            $params[':p10'] = $phone10;
        }

        $stmt = $pdo->prepare("
            SELECT 1 FROM staff
            WHERE school_id = :sid
              AND ($cond)
              AND (status IS NULL OR status = '' OR UPPER(status) = 'ACTIVE')
              AND (is_principal = 1 OR UPPER(role) = 'PRINCIPAL')
            LIMIT 1
        ");
        $stmt->execute($params);
        return (bool)$stmt->fetchColumn();
    }

    /**
     * Dynamically resolve both Class Teacher and Principal signature paths & URLs
     * for a given school and class. Never falls back to an unassigned teacher.
     *
     * @return array{
     *   class_teacher_signature_path: ?string,
     *   principal_signature_path: ?string,
     *   class_teacher_signature: ?string,
     *   principal_signature: ?string
     * }
     */
    public static function resolveReportCardSignatures(PDO $pdo, int $schoolId, int $classId, string $baseUrl = ''): array
    {
        self::ensureSchema($pdo);

        $teacherSigPath = null;
        if ($schoolId > 0 && $classId > 0) {
            $stmtTeacher = $pdo->prepare("
                SELECT u.signature_path
                FROM class_teacher_assignments cta
                JOIN staff st ON cta.teacher_id = st.id
                JOIN users u ON u.school_id = st.school_id
                  AND u.phone IS NOT NULL AND u.phone != ''
                  AND st.phone IS NOT NULL AND st.phone != ''
                  AND (u.phone = st.phone OR RIGHT(u.phone, 10) = RIGHT(st.phone, 10))
                  AND UPPER(u.role) IN ('TEACHER', 'STAFF', 'PRINCIPAL')
                WHERE cta.school_id = :sid
                  AND cta.class_id = :cid
                  AND (st.status IS NULL OR st.status = '' OR UPPER(st.status) = 'ACTIVE')
                  AND u.signature_path IS NOT NULL
                  AND u.signature_path != ''
                ORDER BY cta.id DESC, u.id DESC
                LIMIT 1
            ");
            $stmtTeacher->execute([':sid' => $schoolId, ':cid' => $classId]);
            $foundTeacherSig = $stmtTeacher->fetchColumn();
            if ($foundTeacherSig !== false && trim((string)$foundTeacherSig) !== '') {
                $teacherSigPath = trim((string)$foundTeacherSig);
            }
        }

        $principalSigPath = null;
        if ($schoolId > 0) {
            $stmtPrincipal = $pdo->prepare("SELECT principal_signature_path FROM schools WHERE id = :sid LIMIT 1");
            $stmtPrincipal->execute([':sid' => $schoolId]);
            $foundPrincipalSig = $stmtPrincipal->fetchColumn();
            if ($foundPrincipalSig !== false && trim((string)$foundPrincipalSig) !== '') {
                $principalSigPath = trim((string)$foundPrincipalSig);
            } else {
                // Fallback to authenticated Principal user's stored signature for the school
                $stmtPrinUser = $pdo->prepare("
                    SELECT u.signature_path
                    FROM users u
                    WHERE u.school_id = :sid
                      AND UPPER(u.role) = 'PRINCIPAL'
                      AND u.signature_path IS NOT NULL
                      AND u.signature_path != ''
                    ORDER BY u.id DESC
                    LIMIT 1
                ");
                $stmtPrinUser->execute([':sid' => $schoolId]);
                $prinUserSig = $stmtPrinUser->fetchColumn();
                if ($prinUserSig !== false && trim((string)$prinUserSig) !== '') {
                    $principalSigPath = trim((string)$prinUserSig);
                }
            }
        }

        return [
            'class_teacher_signature_path' => $teacherSigPath,
            'principal_signature_path' => $principalSigPath,
            'class_teacher_signature' => self::toPublicUrl($teacherSigPath, $baseUrl),
            'principal_signature' => self::toPublicUrl($principalSigPath, $baseUrl),
        ];
    }

    public static function toPublicUrl(?string $path, string $baseUrl = ''): ?string
    {
        if ($path === null || trim($path) === '') {
            return null;
        }
        $clean = trim($path);
        if (str_starts_with($clean, 'http://') || str_starts_with($clean, 'https://') || str_starts_with($clean, 'data:')) {
            return $clean;
        }
        if ($baseUrl !== '') {
            return rtrim($baseUrl, '/') . '/' . ltrim($clean, '/');
        }
        return '/' . ltrim($clean, '/');
    }

    public static function toDataUri(StorageService $storage, ?string $path): ?string
    {
        if ($path === null || trim($path) === '') {
            return null;
        }
        $clean = trim($path);
        if (str_starts_with($clean, 'data:')) {
            return $clean;
        }
        try {
            $bytes = $storage->readContents($clean);
            if ($bytes === null || $bytes === '') {
                return null;
            }
            return 'data:image/png;base64,' . base64_encode($bytes);
        } catch (\Throwable $e) {
            return null;
        }
    }

    private static function applyExifOrientation($img, string $rawBytes)
    {
        if (!function_exists('exif_read_data') || !function_exists('imagerotate')) {
            return $img;
        }
        try {
            $exif = @exif_read_data('data://image/jpeg;base64,' . base64_encode($rawBytes));
            $orientation = is_array($exif) ? (int)($exif['Orientation'] ?? 1) : 1;
            $rotated = match ($orientation) {
                3 => @imagerotate($img, 180, 0),
                6 => @imagerotate($img, -90, 0),
                8 => @imagerotate($img, 90, 0),
                default => null,
            };
            if ($rotated) {
                imagedestroy($img);
                return $rotated;
            }
        } catch (\Throwable $e) {
            // Non-JPEG or unreadable EXIF; ignore safely
        }
        return $img;
    }
}
