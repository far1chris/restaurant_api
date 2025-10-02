<?php
require 'config.php';
header('Content-Type: application/json; charset=utf-8');

$sql = "SELECT category_id, category_name FROM tb_category ORDER BY category_name";
$stmt = $pdo->query($sql);
$rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

echo json_encode($rows, JSON_UNESCAPED_UNICODE);
