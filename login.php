<?php
require 'config.php';

// รับข้อมูลจาก request
$data = json_decode(file_get_contents("php://input"), true);

// ตรวจสอบว่ามีอีเมลและรหัสผ่านหรือไม่
if (isset($data['email']) && isset($data['password'])) {
    $email = strtolower($data['email']);  // เปลี่ยนอีเมลให้เป็นตัวพิมพ์เล็ก
    $password = $data['password'];

    // ตรวจสอบข้อมูลผู้ใช้ในฐานข้อมูล
    $sql = "SELECT * FROM tb_user WHERE LOWER(email) = ?";
    $stmt = $pdo->prepare($sql);
    $stmt->execute([$email]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$user) {
        echo json_encode(["status" => "error", "message" => "User not found"]);
    } else {
        if (password_verify($password, $user['password'])) {
            unset($user['password']); // ไม่ส่ง password กลับ
            echo json_encode([
                "status" => "success",
                "message" => "Login successful",
                "user" => $user
            ]);
        } else {
            echo json_encode(["status" => "error", "message" => "Invalid credentials"]);
        }
    }
} else {
    echo json_encode(["status" => "error", "message" => "Missing email or password"]);
}
?>
