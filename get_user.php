<?php
if (ob_get_level()) { ob_clean(); }
header('Content-Type: application/json; charset=utf-8');

require_once __DIR__ . '/config.php';

$user_id = isset($_GET['user_id']) ? (int)$_GET['user_id'] : 0;

if ($user_id <= 0) {
    echo json_encode([
        "status" => "error",
        "message" => "Missing or invalid user_id"
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $stmt = $pdo->prepare("SELECT * FROM tb_user WHERE user_id = ?");
    $stmt->execute([$user_id]);
    $user = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($user) {
        unset($user['password']); // ไม่ส่ง password กลับไป
        echo json_encode([
            "status" => "success",
            "user" => $user
        ], JSON_UNESCAPED_UNICODE);
    } else {
        echo json_encode([
            "status" => "error",
            "message" => "User not found"
        ], JSON_UNESCAPED_UNICODE);
    }
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        "status" => "error",
        "message" => "DB error",
        "details" => $e->getMessage()
    ], JSON_UNESCAPED_UNICODE);
}
