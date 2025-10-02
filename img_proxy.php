<?php declare(strict_types=1);

/**
 * Simple image proxy + cache
 * - อนุญาตเฉพาะโดเมน safe list
 * - แคชไฟล์ไว้ใน uploads/cache/
 * - ถ้าดึงไม่ได้ -> ส่งรูป fallback กลับ
 */

$u = isset($_GET['u']) ? trim((string) $_GET['u']) : '';

if ($u === '') {
    header('Location: uploads/fallback/no_image.jpg');
    exit;
}

$parts = parse_url($u);
$host  = strtolower($parts['host'] ?? '');

$allow = [
    'picsum.photos',
    'images.unsplash.com',
    'images.pexels.com',
    'cdn.pixabay.com',
];

if (!in_array($host, $allow, true)) {
    header('Location: uploads/fallback/no_image.jpg');
    exit;
}

$cacheDir = __DIR__ . '/uploads/cache';
if (!is_dir($cacheDir)) {
    @mkdir($cacheDir, 0775, true);
}

$ext  = strtolower(pathinfo($parts['path'] ?? '', PATHINFO_EXTENSION) ?: 'jpg');
$hash = sha1($u);
$file = "$cacheDir/$hash.$ext";

/* ใช้แคชถ้ายังใหม่ (< 7 วัน) */
if (is_file($file) && (time() - filemtime($file) < 7 * 24 * 3600)) {
    $mime = ($ext === 'png') ? 'image/png' : 'image/jpeg';
    header("Content-Type: $mime");
    readfile($file);
    exit;
}

/* ดึงใหม่ */
$ch = curl_init($u);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_FOLLOWLOCATION => true,
    CURLOPT_TIMEOUT        => 10,
    CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_SSL_VERIFYPEER => true,
    CURLOPT_USERAGENT      => 'RestaurantApp-ImageProxy/1.0',
]);

$body = curl_exec($ch);
$code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
curl_close($ch);

if ($code >= 200 && $code < 300 && $body) {
    @file_put_contents($file, $body);
    $mime = ($ext === 'png') ? 'image/png' : 'image/jpeg';
    header("Content-Type: $mime");
    echo $body;
    exit;
}

/* ดึงไม่ได้ -> ส่ง fallback */
header('Location: uploads/fallback/no_image.jpg');
exit;
