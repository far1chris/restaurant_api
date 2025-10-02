<?php
header('Content-Type: application/json');
$conn = new mysqli('localhost', 'root', '', 'restaurant_db');

$data = json_decode(file_get_contents("php://input"), true);
$user_id = $data['user_id'] ?? null;
$restaurant_id = $data['restaurant_id'] ?? null;

if (!$user_id || !$restaurant_id) {
    http_response_code(400);
    echo json_encode(["status" => "error", "message" => "Missing parameters"]);
    exit;
}

$sql = "DELETE FROM tb_bookmark WHERE user_id = ? AND restaurant_id = ?";
$stmt = $conn->prepare($sql);
$stmt->bind_param("ii", $user_id, $restaurant_id);

if ($stmt->execute()) {
    echo json_encode(["status" => "success", "message" => "Bookmark deleted successfully"]);
} else {
    http_response_code(500);
    echo json_encode(["status" => "error", "message" => "Failed to delete bookmark"]);
}
$conn->close();
?>
