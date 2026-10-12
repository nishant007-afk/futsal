<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';

if (!is_logged_in() || !is_player()) {
    http_response_code(401);
    echo json_encode(['ok' => false, 'error' => 'Please log in as a player to vote on reviews.']);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    exit('Method not allowed');
}

verify_csrf();

if (rate_limit_exceeded('rvhelp:' . $_SESSION['user_id'], 20, 60)) {
    http_response_code(429);
    echo json_encode(['ok' => false, 'error' => 'Too many requests. Try again shortly.']);
    exit;
}

$reviewId = (int)($_POST['review_id'] ?? 0);
$voteType = strtolower(trim($_POST['vote_type'] ?? 'helpful'));
if (!in_array($voteType, ['helpful', 'not_helpful'], true)) {
    $voteType = 'helpful';
}

if (!$reviewId) {
    echo json_encode(['ok' => false, 'error' => 'Invalid review']);
    exit;
}

// Review must exist
$exStmt = $conn->prepare('SELECT id FROM reviews WHERE id = ?');
$exStmt->bind_param('i', $reviewId);
$exStmt->execute();
if (!$exStmt->get_result()->fetch_assoc()) {
    echo json_encode(['ok' => false, 'error' => 'Review not found']);
    exit;
}
$exStmt->close();

$stmt = $conn->prepare('SELECT vote_type FROM review_votes WHERE review_id = ? AND user_id = ?');
$stmt->bind_param('ii', $reviewId, $_SESSION['user_id']);
$stmt->execute();
if ($stmt->get_result()->num_rows > 0) {
    echo json_encode(['ok' => false, 'error' => 'You already voted on this review.']);
    exit;
}
$stmt->close();

$conn->begin_transaction();

$stmt = $conn->prepare('INSERT INTO review_votes (review_id, user_id, vote_type) VALUES (?, ?, ?)');
$stmt->bind_param('iis', $reviewId, $_SESSION['user_id'], $voteType);
$ok = $stmt->execute();
$stmt->close();

if ($ok) {
    if ($voteType === 'helpful') {
        $upStmt = $conn->prepare('UPDATE reviews SET helpful_count = helpful_count + 1 WHERE id = ?');
    } else {
        $upStmt = $conn->prepare('UPDATE reviews SET not_helpful_count = not_helpful_count + 1 WHERE id = ?');
    }
    $upStmt->bind_param('i', $reviewId);
    $upStmt->execute();
    $upStmt->close();

    $conn->commit();

    $cntStmt = $conn->prepare('SELECT helpful_count, not_helpful_count FROM reviews WHERE id = ?');
    $cntStmt->bind_param('i', $reviewId);
    $cntStmt->execute();
    $row = $cntStmt->get_result()->fetch_assoc();
    $cntStmt->close();

    echo json_encode([
        'ok' => true,
        'vote_type' => $voteType,
        'helpful_count' => (int)($row['helpful_count'] ?? 0),
        'not_helpful_count' => (int)($row['not_helpful_count'] ?? 0),
        'count' => (int)($row['helpful_count'] ?? 0),
    ]);
} else {
    $conn->rollback();
    echo json_encode(['ok' => false, 'error' => 'Could not record your vote']);
}