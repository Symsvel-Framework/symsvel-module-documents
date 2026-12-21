<?php

declare(strict_types=1);

// Linux QA only. Synthetic fixtures, never a production upload entry point.
use SymSvel\Module\Documents\Image\GdCapabilities;
use SymSvel\Module\Documents\Image\ImageDecodeBudget;
use SymSvel\Module\Documents\Image\ImageHeader;
use SymSvel\Module\Documents\Image\PhpMemoryHeadroom;

require dirname(__DIR__, 3).'/vendor/autoload.php';

function check(bool $condition, string $diagnostic): void
{
    if (!$condition) {
        throw new RuntimeException($diagnostic);
    }
}

function encode(GdImage $image, string $mime, string $path): void
{
    $ok = match ($mime) {
        'image/jpeg' => imagejpeg($image, $path, 85),
        'image/png' => imagepng($image, $path, 3),
        'image/gif' => imagegif($image, $path),
        'image/webp' => imagewebp($image, $path, 80),
        'image/avif' => imageavif($image, $path, 45, 8),
        default => false,
    };
    clearstatcache(true, $path);
    check($ok && is_file($path) && filesize($path) > 0, 'QA encoder did not produce bytes');
}

function rgba(int $width, int $height): GdImage
{
    $image = imagecreatetruecolor($width, $height);
    check($image instanceof GdImage, 'QA raster allocation failed');
    imagealphablending($image, false);
    imagesavealpha($image, true);
    return $image;
}

function peakBytes(): int
{
    // getrusage ru_maxrss uses KiB on Linux, not on all platforms.
    $usage = getrusage();
    check(PHP_OS_FAMILY === 'Linux' && is_array($usage) && isset($usage['ru_maxrss'])
        && $usage['ru_maxrss'] > 0, 'QA Linux RSS unavailable');
    return $usage['ru_maxrss'] * 1024;
}

$mode = $argv[1] ?? '';
if ($mode === 'inventory') {
    echo json_encode((new GdCapabilities())->inventory(), JSON_THROW_ON_ERROR), PHP_EOL;
    exit(0);
}
if ($mode === 'memory-negative') {
    // The test shell enforces address-space limits, not PHP memory_limit.
    echo "QA_MEMORY_STARTED\n";
    fflush(STDOUT);
    $allocation = str_repeat('x', 768 * 1024 * 1024);
    echo strlen($allocation), PHP_EOL;
    exit(0);
}
if ($mode === 'wall-negative') {
    echo "QA_WALL_STARTED\n";
    fflush(STDOUT);
    sleep(20);
    exit(0);
}
if ($mode === 'cpu-negative') {
    echo "QA_CPU_STARTED\n";
    fflush(STDOUT);
    while (true) {
        hash('sha256', 'synthetic CPU qualification');
    }
}

$mime = $argv[2] ?? '';
$source = $argv[3] ?? '';
$width = (int) ($argv[4] ?? 0);
$height = (int) ($argv[5] ?? 0);
check($width > 0 && $height > 0 && $width <= 6000 && $height <= 6000, 'QA dimensions');
$capability = (new GdCapabilities())->inventory()[$mime] ?? null;
check($capability === ['decode'=>true,'encode'=>true], 'QA codec unavailable');

if ($mode === 'generate') {
    // Separate process: fixture construction must not inflate decode RSS.
    $image = rgba($width, $height);
    $alpha = in_array($mime, ['image/png','image/webp','image/avif'], true);
    imagefill($image, 0, 0, imagecolorallocatealpha($image, 30, 70, 180, $alpha ? 80 : 0));
    for ($y = 0; $y < $height; $y += 96) {
        for ($x = 0; $x < $width; $x += 128) {
            $color = imagecolorallocatealpha($image, $x % 256, $y % 256, ($x + $y) % 256, $alpha ? 40 : 0);
            imagefilledrectangle($image, $x, $y, min($x + 63, $width - 1), min($y + 47, $height - 1), $color);
        }
    }
    encode($image, $mime, $source);
    exit(0);
}

check($mode === 'measure', 'QA unknown mode');
$directory = $argv[6] ?? '';
check(is_dir($directory), 'QA missing output directory');
$start = hrtime(true);
$baseline = peakBytes();
$size = filesize($source);
check(is_int($size) && $size > 0, 'QA source bytes');
$sha = hash_file('sha256', $source);
$header = getimagesize($source);
check(is_array($header) && $header[0] === $width && $header[1] === $height && $header['mime'] === $mime, 'QA source dimensions');
$budget = new ImageDecodeBudget(36_000_000, 768 * 1024 * 1024);
$estimate = $budget->assertFits(new ImageHeader($mime, $width, $height), $size, PhpMemoryHeadroom::current());

$bytes = file_get_contents($source);
check(is_string($bytes), 'QA source read');
$image = imagecreatefromstring($bytes);
check($image instanceof GdImage && imagesx($image) === $width && imagesy($image) === $height, 'QA decode');
unset($bytes);
if (!imageistruecolor($image)) {
    check(imagepalettetotruecolor($image), 'QA palette conversion');
}
imagealphablending($image, false);
imagesavealpha($image, true);
// Representative rotation creates another full-size buffer. This is not
// the production orientation implementation, nor an EXIF parsing test.
$rotated = imagerotate($image, 90, imagecolorallocatealpha($image, 0, 0, 0, 127));
check($rotated instanceof GdImage && imagesx($rotated) === $height && imagesy($rotated) === $width, 'QA rotate');
imagealphablending($rotated, false);
imagesavealpha($rotated, true);
unset($image);

$outputs = [];
foreach ([[160,160],[480,360],[1600,900],[1920,1080]] as [$boxWidth,$boxHeight]) {
    // Only downscale. Each output is disposed before the next allocation.
    $scale = min(1.0, $boxWidth / $height, $boxHeight / $width);
    $outWidth = max(1, (int) floor($height * $scale));
    $outHeight = max(1, (int) floor($width * $scale));
    $output = rgba($outWidth, $outHeight);
    check(imagecopyresampled($output, $rotated, 0, 0, 0, 0, $outWidth, $outHeight, $height, $width), 'QA resample');
    $path = $directory.'/'.$boxWidth.'x'.$boxHeight.'.bin';
    encode($output, $mime, $path);
    unset($output);
    $info = getimagesize($path);
    check(is_array($info) && $info[0] === $outWidth && $info[1] === $outHeight && $info['mime'] === $mime, 'QA output dimensions');
    // Re-decode the produced bytes to detect an encoder reporting success
    // without producing a usable raster.
    $verified = imagecreatefromstring(file_get_contents($path));
    check($verified instanceof GdImage && imagesx($verified) === $outWidth && imagesy($verified) === $outHeight, 'QA output decode');
    if ($mime === 'image/png') {
        $pixel = imagecolorsforindex($verified, imagecolorat($verified, 0, 0));
        check($pixel['alpha'] > 0 && $pixel['alpha'] < 127, 'QA PNG alpha lost');
    }
    unset($verified);
    $outputs[] = ['width'=>$outWidth,'height'=>$outHeight,'bytes'=>filesize($path)];
    check(unlink($path), 'QA output cleanup');
}
unset($rotated);
check(hash_file('sha256', $source) === $sha, 'QA source mutated');
$peak = peakBytes();
echo json_encode([
    'mime'=>$mime, 'width'=>$width, 'height'=>$height, 'source_bytes'=>$size,
    'estimated_working_bytes'=>$estimate, 'baseline_peak_rss_bytes'=>$baseline,
    'peak_rss_bytes'=>$peak, 'incremental_peak_rss_bytes'=>max(0, $peak - $baseline),
    'php_peak_allocated_bytes'=>memory_get_peak_usage(true),
    'elapsed_ms'=>(int) ((hrtime(true)-$start)/1_000_000),
    'outputs'=>$outputs,
    'php_version'=>PHP_VERSION, 'gd_version'=>gd_info()['GD Version'] ?? null,
], JSON_THROW_ON_ERROR), PHP_EOL;
