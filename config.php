<?php
// config.php — PDO connection (no echo)
$host = "localhost";
$db_name = "restaurant_db";     // ← ชื่อฐานข้อมูลของคุณ
$username = "root";
$password = "";

try {
  $pdo = new PDO("mysql:host=$host;dbname=$db_name;charset=utf8mb4", $username, $password, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
  ]);
} catch (PDOException $e) {
  http_response_code(500);
  echo json_encode([
    'status'  => 'error',
    'message' => 'ไม่สามารถเชื่อมต่อฐานข้อมูลได้',
    'details' => $e->getMessage()
  ], JSON_UNESCAPED_UNICODE);
  exit;
}

