<?php
header('Content-Type: application/json');
header('Cache-Control: no-store, private');
require_once __DIR__ . '/../config/db.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method not allowed']);
    exit;
}

if (!is_manager() && !is_admin()) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Only managers can generate promo codes.']);
    exit;
}

// CSRF validation, same pattern as ajax/check_promo.php: token in a header
// (or POST field), never in the URL.
$token = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['csrf_token'] ?? ''));
if ($token === '' || !hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Invalid session or CSRF token.']);
    exit;
}

if (rate_limit_exceeded('promogen', 30, 600)) {
    http_response_code(429);
    echo json_encode(['ok' => false, 'error' => 'Too many requests. Please wait a moment and try again.']);
    exit;
}

// Unambiguous alphabet (no 0/O/1/I/L) so codes survive being read aloud or
// copied by hand. Format: GS-XXXXXXXX-XXXX (16 chars, matches promo_validate).
$alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
$alphaLen = strlen($alphabet);
$makeCode = static function () use ($alphabet, $alphaLen): string {
    $pick = static function (int $n) use ($alphabet, $alphaLen): string {
        $out = '';
        for ($i = 0; $i < $n; $i++) {
            $out .= $alphabet[random_int(0, $alphaLen - 1)];
        }
        return $out;
    };
    return 'GS-' . $pick(8) . '-' . $pick(4);
};

// The DB carries a UNIQUE key on promo_codes.code, so a repeat can never be
// saved. This loop additionally guarantees the code handed to the form is
// unused right now, so the creator never fills in a doomed value.
$stmt = $conn->prepare('SELECT 1 FROM promo_codes WHERE code = ? LIMIT 1');
if (!$stmt) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Could not generate a code right now.']);
    exit;
}

$code = null;
for ($attempt = 0; $attempt < 20; $attempt++) {
    $candidate = $makeCode();
    $stmt->bind_param('s', $candidate);
    if (!$stmt->execute()) {
        continue;
    }
    $taken = $stmt->get_result()->fetch_assoc() !== null;
    if (!$taken) {
        $code = $candidate;
        break;
    }
}
$stmt->close();

if ($code === null) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'Could not generate an unused code. Please try again.']);
    exit;
}

echo json_encode(['ok' => true, 'code' => $code]);
