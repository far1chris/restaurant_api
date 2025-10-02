<?php
header('Content-Type: application/json; charset=utf-8');

// ⚠️ ปรับให้ตรงกับเครื่องคุณ (Android emulator ใช้ 10.0.2.2)
$BASE = rtrim('http://10.0.2.2/restaurant_api', '/');

// ต้องมีฟิลด์ไฟล์ชื่อ "file"
if (!isset($_FILES['file'])) {
  http_response_code(400);
  echo json_encode(['status' => 'error', 'message' => 'No file uploaded'], JSON_UNESCAPED_UNICODE);
  exit;
}

// สร้างโฟลเดอร์ (เช่น uploads/)
$targetDir = __DIR__ . '/uploads/';
if (!is_dir($targetDir)) {
  @mkdir($targetDir, 0777, true);
}

// ตรวจ mime type ให้รับเฉพาะรูป
$finfo = new finfo(FILEINFO_MIME_TYPE);
$mime  = $finfo->file($_FILES['file']['tmp_name']);
$allowed = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'];
if (!isset($allowed[$mime])) {
  http_response_code(400);
  echo json_encode(['status'=>'error','message'=>'Unsupported file type'], JSON_UNESCAPED_UNICODE);
  exit;
}

// ตั้งชื่อไฟล์ไม่ให้ชนกัน
$ext    = $allowed[$mime];
$fname  = 'img_' . date('Ymd_His') . '_' . mt_rand(1000, 9999) . '.' . $ext;
$target = $targetDir . $fname;

if (move_uploaded_file($_FILES['file']['tmp_name'], $target)) {
  // คืนทั้ง URL (เต็ม) และ path
  $publicUrl = $BASE . '/uploads/' . $fname;
  echo json_encode([
    'status' => 'success',
    'url'    => $publicUrl,              // <- ฝั่งแอปอ่านคีย์นี้ก่อน
    'path'   => 'uploads/' . $fname      // <- เผื่อคุณอยากเก็บ path ลง DB
  ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} else {
  http_response_code(500);
  echo json_encode(['status' => 'error', 'message' => 'Upload failed'], JSON_UNESCAPED_UNICODE);
}
