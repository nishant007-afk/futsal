<?php
header('Content-Type: application/json');
require_once __DIR__ . '/../config/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST' || empty($_POST['csrf_token']) ||
    !hash_equals($_SESSION['csrf_token'] ?? '', $_POST['csrf_token'])) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'invalid request']);
    exit;
}

$rlKey = is_logged_in() ? ('u:' . $_SESSION['user_id']) : ('ip:' . ($_SERVER['REMOTE_ADDR'] ?? '0'));
if (rate_limit_exceeded('rsvp:' . $rlKey, 30, 60)) {
    http_response_code(429);
    echo json_encode(['ok' => false, 'error' => 'too many requests']);
    exit;
}

$status = (string)($_POST['status'] ?? '');
$statusAliases = ['cancel' => 'out', 'cancel_waitlist' => 'out', 'reopen' => 'in'];
if (isset($statusAliases[$status])) {
    $status = $statusAliases[$status];
}
if (!in_array($status, ['in', 'out'], true)) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'invalid status']);
    exit;
}

// Resolve by the unguessable invite token. A logged-in owner may use the id.
$token = trim((string)($_POST['token'] ?? ''));
$id = (int)($_POST['id'] ?? 0);
if ($token === '' && $id <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'match not specified']);
    exit;
}

if ($token !== '') {
    $stmt = $conn->prepare('SELECT b.id, b.status, g.capacity FROM bookings b JOIN grounds g ON g.id = b.ground_id WHERE b.public_token = ?');
    $stmt->bind_param('s', $token);
} else {
    if (!is_logged_in()) {
        http_response_code(401);
        echo json_encode(['ok' => false, 'error' => 'login required']);
        exit;
    }
    $stmt = $conn->prepare('SELECT b.id, b.status, g.capacity FROM bookings b JOIN grounds g ON g.id = b.ground_id WHERE b.id = ? AND b.user_id = ?');
    $stmt->bind_param('ii', $id, $_SESSION['user_id']);
}
$stmt->execute();
$booking = $stmt->get_result()->fetch_assoc();
$stmt->close();

if (!$booking) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'match not found']);
    exit;
}
if ($booking['status'] === 'cancelled') {
    http_response_code(410);
    echo json_encode(['ok' => false, 'error' => 'match cancelled']);
    exit;
}

$bookingId = (int)$booking['id'];
$guestName = '';
$guestPhone = '';

if (is_logged_in()) {
    $identity = 'u:' . (int)$_SESSION['user_id'];
} else {
    $guestKey = (string)($_POST['guest_key'] ?? '');
    if (!preg_match('/^[a-z0-9-]{8,64}$/i', $guestKey)) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'invalid guest key']);
        exit;
    }
    $identity = 'g:' . $guestKey;
    if ($status === 'in') {
        $guestName = trim((string)($_POST['first_name'] ?? ''));
        $guestPhone = trim((string)($_POST['phone'] ?? ''));
        $guestName = preg_replace('/\s+/', ' ', $guestName);
        if ($guestName === '' || mb_strlen($guestName) > 60) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'enter your first name']);
            exit;
        }
        if (!preg_match('/^[0-9+()\-\s]{6,20}$/', $guestPhone)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'enter a valid phone number']);
            exit;
        }
    }
}

// Match the squad size the page renders (5/6/7-a-side => 10/12/14 players).
$squadCapacity = (int)($booking['capacity'] ?? 10);
$sides = $squadCapacity >= 14 ? 7 : ($squadCapacity >= 12 ? 6 : 5);
$capacity = max(1, $sides * 2);

$conn->begin_transaction();
try {
    // Serialize joins on the booking row first; an aggregate with FOR UPDATE
    // is not portable across MySQL and MariaDB versions.
    $lock = $conn->prepare('SELECT id FROM bookings WHERE id = ? FOR UPDATE');
    $lock->bind_param('i', $bookingId);
    $lock->execute();
    $lock->get_result()->fetch_assoc();
    $lock->close();

    $cnt = $conn->prepare("SELECT COUNT(*) AS c FROM match_rsvps WHERE booking_id = ? AND status = 'in'");
    $cnt->bind_param('i', $bookingId);
    $cnt->execute();
    $confirmed = (int)($cnt->get_result()->fetch_assoc()['c'] ?? 0);
    $cnt->close();

    $mine = $conn->prepare('SELECT status FROM match_rsvps WHERE booking_id = ? AND identity_key = ?');
    $mine->bind_param('is', $bookingId, $identity);
    $mine->execute();
    $myRow = $mine->get_result()->fetch_assoc();
    $mine->close();
    $wasIn = $myRow && $myRow['status'] === 'in';

    if ($status === 'in' && !$wasIn && $confirmed >= $capacity) {
        $conn->rollback();
        http_response_code(409);
        echo json_encode(['ok' => false, 'error' => 'This match is full.']);
        exit;
    }

    $up = $conn->prepare(
        'INSERT INTO match_rsvps (booking_id, identity_key, status, guest_name, guest_phone)
         VALUES (?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE status = VALUES(status), guest_name = VALUES(guest_name), guest_phone = VALUES(guest_phone)'
    );
    $up->bind_param('issss', $bookingId, $identity, $status, $guestName, $guestPhone);
    $ok = $up->execute();
    $up->close();
    if (!$ok) {
        throw new RuntimeException('could not save rsvp');
    }

    $cnt = $conn->prepare("SELECT COUNT(*) AS c FROM match_rsvps WHERE booking_id = ? AND status = 'in'");
    $cnt->bind_param('i', $bookingId);
    $cnt->execute();
    $confirmed = (int)($cnt->get_result()->fetch_assoc()['c'] ?? 0);
    $cnt->close();
    $conn->commit();
} catch (Throwable $e) {
    $conn->rollback();
    error_log('match_rsvp: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'could not save rsvp']);
    exit;
}

echo json_encode(['ok' => true, 'count' => $confirmed, 'spots' => $capacity, 'my' => $status]);
