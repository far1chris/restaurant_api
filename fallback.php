<?php
// restaurant_api/fallback.php
header('Content-Type: image/png');

// สร้างภาพพื้นหลังโทนครีมให้เข้าธีม
$w = 600; $h = 400;
$im = imagecreatetruecolor($w, $h);
$bg = imagecolorallocate($im, 255, 248, 242); // #FFF8F2
$fg = imagecolorallocate($im, 255, 87, 34);   // deep orange
imagefilledrectangle($im, 0, 0, $w, $h, $bg);

// ข้อความกลางภาพ
$text = 'No Image';
$font = 5;
$tw = imagefontwidth($font) * strlen($text);
$th = imagefontheight($font);
imagestring($im, $font, (int)(($w-$tw)/2), (int)(($h-$th)/2), $text, $fg);

imagepng($im);
imagedestroy($im);
