<?php
ini_set('display_errors', 0);
error_reporting(0);
header('Content-Type: application/json');

$conn = new mysqli('localhost', 'root', '', 'restaurant_db');
if ($conn->connect_error) {
    http_response_code(500);
    echo json_encode(["status" => "error", "message" => "Database connection failed"]);
    exit;
}

// รับค่าจาก JSON body
$data = json_decode(file_get_contents("php://input"), true);
$user_id = $data['user_id'] ?? null;
$restaurant_id = $data['restaurant_id'] ?? null;

if (!$user_id || !$restaurant_id) {
    http_response_code(400);
    echo json_encode(["status" => "error", "message" => "Missing parameters"]);
    exit;
}

// ตรวจสอบว่ารายการโปรดนี้มีอยู่แล้วหรือไม่
$checkSql = "SELECT 1 FROM tb_bookmark WHERE user_id = ? AND restaurant_id = ?";
$checkStmt = $conn->prepare($checkSql);
$checkStmt->bind_param("ii", $user_id, $restaurant_id);
$checkStmt->execute();
$checkStmt->store_result();

if ($checkStmt->num_rows > 0) {
    echo json_encode(["status" => "info", "message" => "ร้านนี้ถูกเพิ่มไว้ในรายการโปรดแล้ว"]);
    exit;
}

// ถ้ายังไม่มี ให้เพิ่มใหม่
$sql = "INSERT INTO tb_bookmark (user_id, restaurant_id) VALUES (?, ?)";
$stmt = $conn->prepare($sql);
$stmt->bind_param("ii", $user_id, $restaurant_id);

if ($stmt->execute()) {
    echo json_encode(["status" => "success", "message" => "เพิ่มร้านโปรดเรียบร้อยแล้ว"]);
} else {
    http_response_code(500);
    echo json_encode(["status" => "error", "message" => "ไม่สามารถเพิ่มร้านโปรดได้"]);
}

$conn->close();
?>
