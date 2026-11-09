<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/lib/format_promo_slots.php';

if ($_SERVER['REQUEST_METHOD'] !== 'GET' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

if (empty($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Please log in to apply promo codes.']);
    exit;
}

// CSRF validation
$token = $_GET['csrf'] ?? ($_POST['csrf_token'] ?? '');
if (!is_string($token) || $token === '' || !hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Invalid session or CSRF token.']);
    exit;
}

$code = strtoupper(trim((string)($_GET['code'] ?? ($_POST['promo_code'] ?? ''))));
if ($code === '') {
    echo json_encode(['ok' => false, 'error' => 'Empty promo code']);
    exit;
}

$bookingId = (int)($_GET['booking_id'] ?? ($_POST['booking_id'] ?? 0));
if ($bookingId <= 0) {
    echo json_encode(['ok' => false, 'error' => 'Invalid booking ID']);
    exit;
}

$userId = (int)$_SESSION['user_id'];
$stmt = $conn->prepare('SELECT id, ground_id, total_price, promo_code, discount FROM bookings WHERE id = ? AND user_id = ?');
$stmt->bind_param('ii', $bookingId, $userId);
$stmt->execute();
$booking = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$booking) {
    echo json_encode(['ok' => false, 'error' => 'Booking not found']);
    exit;
}

$total = (float)$booking['total_price'];
$groundId = (int)$booking['ground_id'];

$result = validate_promo_code($code, $total, $groundId, $userId);
if (isset($result['error'])) {
    echo json_encode([
        'ok' => false,
        'error' => 'Wrong promo code',
        'detail' => $result['error']
    ]);
    exit;
}

echo json_encode([
    'ok' => true,
    'code' => $code,
    'discount' => (float)$result['discount']
]);
