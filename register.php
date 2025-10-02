<?php
require 'config.php';
ob_clean();
header('Content-Type: application/json; charset=utf-8');

try {
    $data = json_decode(file_get_contents('php://input'), true) ?: [];

    $name     = trim($data['name']     ?? '');
    $email    = trim($data['email']    ?? '');
    $password = (string)($data['password'] ?? '');
    $phone    = trim($data['phone']    ?? ''); // ✅ รับเบอร์โทร (ไม่บังคับก็ได้)

    if ($name === '' || $email === '' || $password === '') {
        echo json_encode(['status' => 'error', 'message' => 'ข้อมูลไม่ครบ']);
        exit;
    }

    // ตรวจสอบอีเมลซ้ำ
    $stmt = $pdo->prepare('SELECT user_id FROM tb_user WHERE email = ? LIMIT 1');
    $stmt->execute([$email]);
    if ($stmt->fetch(PDO::FETCH_ASSOC)) {
        echo json_encode(['status' => 'error', 'message' => 'Email already exists']);
        exit;
    }

    // แฮช "รหัสผ่านที่ผู้ใช้กรอก" ไม่ใช่ '1234'
    $hash = password_hash($password, PASSWORD_BCRYPT);

    // ใส่ค่าเริ่มต้นให้ฟิลด์ที่บังคับ (preferences NOT NULL, role, status)
    $sql = "
      INSERT INTO tb_user (name, email, password, phone, role, preferences, status)
      VALUES (?, ?, ?, ?, 'user', '', 'active')
    ";
    $stmt = $pdo->prepare($sql);
    $ok = $stmt->execute([$name, $email, $hash, $phone]);

    if ($ok) {
        echo json_encode([
            'status' => 'success',
            'message' => 'User registered successfully',
            'user_id' => (int)$pdo->lastInsertId()
        ], JSON_UNESCAPED_UNICODE);
    } else {
        echo json_encode(['status' => 'error', 'message' => 'Failed to register user']);
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['status' => 'error', 'message' => $e->getMessage()]);
}
