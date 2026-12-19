<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../config/db.php';

if (!is_logged_in()) {
    http_response_code(401);
    echo json_encode(['error' => 'login required']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_POST['csrf_token']) ||
    !hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'])) {
    http_response_code(403);
    echo json_encode(['error' => 'invalid request']);
    exit;
}

if (rate_limit_exceeded('fav:' . $_SESSION['user_id'], 20, 60)) {
    http_response_code(429);
    echo json_encode(['error' => 'too many requests']);
    exit;
}

$id = (int)($_POST['id'] ?? 0);
if (!isset($_POST['id']) || $id <= 0) {
    http_response_code(400);
    echo json_encode(['error' => 'invalid ground']);
    exit;
}

// Ground must exist and be active; only players can save courts.
if (!is_player()) {
    http_response_code(403);
    echo json_encode(['error' => 'Player account required to save favorites']);
    exit;
}
$gStmt = $conn->prepare('SELECT id, name FROM grounds WHERE id = ? AND is_active = 1');
$gStmt->bind_param('i', $id);
$gStmt->execute();
$gRow = $gStmt->get_result()->fetch_assoc();
if (!$gRow) {
    http_response_code(404);
    echo json_encode(['error' => 'Court not found']);
    exit;
}
$gStmt->close();

$saved = favorite_exists($id);
$ok = toggle_favorite($id);
if (!$ok) {
    http_response_code(500);
    echo json_encode(['error' => 'Could not update favorites']);
    exit;
}

echo json_encode([
    'ok' => true,
    'id' => $id,
    'name' => (string)($gRow['name'] ?? 'Court'),
    'saved' => $saved ? 0 : 1
]);