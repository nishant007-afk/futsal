<?php
/**
 * GoalSpace v3 migration: public invite tokens, refunds, safer foreign keys,
 * RSVP guest details, review uniqueness and the indexes the list screens need.
 *
 * Run once after deploying:
 *   php tools/migrate_v3.php
 */
if (PHP_SAPI !== 'cli') {
    // Shared hosts without SSH (e.g. InfinityFree) cannot run `php` from a
    // shell. The web path stays closed unless the process explicitly sets
    // GOALSPACE_MIGRATE_TOKEN (never present in .env) and the caller knows it.
    $expected = defined('GOALSPACE_MIGRATE_TOKEN')
        ? (string)GOALSPACE_MIGRATE_TOKEN
        : (string)getenv('GOALSPACE_MIGRATE_TOKEN');
    if ($expected === '' || !hash_equals($expected, (string)($_GET['token'] ?? ''))) {
        http_response_code(403);
        exit("Forbidden: run this migration from the command line.\n");
    }
    header('Content-Type: text/plain; charset=utf-8');
}

require_once __DIR__ . '/../config/db.php';

function v3_column_exists(mysqli $conn, string $table, string $column): bool
{
    $stmt = $conn->prepare('SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1');
    $stmt->bind_param('ss', $table, $column);
    $stmt->execute();
    $exists = $stmt->get_result()->num_rows > 0;
    $stmt->close();
    return $exists;
}

function v3_index_exists(mysqli $conn, string $table, string $index): bool
{
    $stmt = $conn->prepare('SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? LIMIT 1');
    $stmt->bind_param('ss', $table, $index);
    $stmt->execute();
    $exists = $stmt->get_result()->num_rows > 0;
    $stmt->close();
    return $exists;
}

function v3_table_exists(mysqli $conn, string $table): bool
{
    $stmt = $conn->prepare('SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1');
    $stmt->bind_param('s', $table);
    $stmt->execute();
    $exists = $stmt->get_result()->num_rows > 0;
    $stmt->close();
    return $exists;
}

function v3_fk_names(mysqli $conn, string $table, string $column): array
{
    $stmt = $conn->prepare(
        'SELECT CONSTRAINT_NAME FROM information_schema.KEY_COLUMN_USAGE
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?
           AND REFERENCED_TABLE_NAME IS NOT NULL'
    );
    $stmt->bind_param('ss', $table, $column);
    $stmt->execute();
    $names = [];
    foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
        $names[] = (string)$row['CONSTRAINT_NAME'];
    }
    $stmt->close();
    return $names;
}

function v3_run(mysqli $conn, string $label, string $sql): void
{
    if ($conn->query($sql)) {
        echo "OK   $label\n";
    } else {
        echo "FAIL $label: " . $conn->error . "\n";
    }
}

echo "GoalSpace v3 migration\n";

// 1. Users: new accounts must verify their email by default.
$conn->query('ALTER TABLE users ALTER COLUMN email_verified SET DEFAULT 0');

// 2. Bookings: public token + payment verification audit trail.
if (!v3_column_exists($conn, 'bookings', 'public_token')) {
    v3_run($conn, 'bookings.public_token', 'ALTER TABLE bookings ADD COLUMN public_token VARCHAR(40) NULL AFTER booking_ref');
}
if (!v3_column_exists($conn, 'bookings', 'payment_verified_at')) {
    v3_run($conn, 'bookings.payment_verified_at', 'ALTER TABLE bookings ADD COLUMN payment_verified_at DATETIME NULL AFTER paid_at');
}
if (!v3_column_exists($conn, 'bookings', 'payment_verified_by')) {
    v3_run($conn, 'bookings.payment_verified_by', 'ALTER TABLE bookings ADD COLUMN payment_verified_by INT NULL AFTER payment_verified_at');
}
// QR payment details (older deployments predate these two columns).
if (!v3_column_exists($conn, 'bookings', 'transaction_ref')) {
    v3_run($conn, 'bookings.transaction_ref', 'ALTER TABLE bookings ADD COLUMN transaction_ref VARCHAR(60) DEFAULT NULL AFTER payment_method');
}
if (!v3_column_exists($conn, 'bookings', 'claimed_amount')) {
    v3_run($conn, 'bookings.claimed_amount', 'ALTER TABLE bookings ADD COLUMN claimed_amount DECIMAL(10,2) DEFAULT NULL AFTER transaction_ref');
}
if (!v3_index_exists($conn, 'bookings', 'uq_public_token')) {
    v3_run($conn, 'bookings.uq_public_token', 'ALTER TABLE bookings ADD UNIQUE KEY uq_public_token (public_token)');
}
if (!v3_index_exists($conn, 'bookings', 'idx_ground_date_status')) {
    v3_run($conn, 'bookings.idx_ground_date_status', 'ALTER TABLE bookings ADD KEY idx_ground_date_status (ground_id, booking_date, status)');
}
if (!v3_index_exists($conn, 'bookings', 'idx_user_unpaid')) {
    v3_run($conn, 'bookings.idx_user_unpaid', 'ALTER TABLE bookings ADD KEY idx_user_unpaid (user_id, status, payment_status, created_at)');
}
if (!v3_index_exists($conn, 'bookings', 'idx_booking_date')) {
    v3_run($conn, 'bookings.idx_booking_date', 'ALTER TABLE bookings ADD KEY idx_booking_date (booking_date)');
}

// 3. Never cascade-delete financial history. Replace the original FKs with RESTRICT.
foreach (['user_id' => 'fk_bookings_user', 'ground_id' => 'fk_bookings_ground'] as $column => $desired) {
    $names = v3_fk_names($conn, 'bookings', $column);
    foreach ($names as $name) {
        if ($name !== $desired) {
            v3_run($conn, "drop old bookings.$column FK ($name)", 'ALTER TABLE bookings DROP FOREIGN KEY `' . str_replace('`', '', $name) . '`');
        }
    }
    if (!in_array($desired, $names, true)) {
        $ref = $column === 'user_id' ? 'users' : 'grounds';
        v3_run($conn, "bookings.$column RESTRICT", 'ALTER TABLE bookings ADD CONSTRAINT `' . $desired . '` FOREIGN KEY (`' . $column . '`) REFERENCES `' . $ref . '`(`id`) ON DELETE RESTRICT');
    }
}

// 4. Backfill public tokens for existing bookings.
$res = $conn->query('SELECT id FROM bookings WHERE public_token IS NULL OR public_token = ""');
if ($res) {
    $upd = $conn->prepare('UPDATE bookings SET public_token = ? WHERE id = ?');
    $n = 0;
    while ($row = $res->fetch_assoc()) {
        $token = bin2hex(random_bytes(16));
        $id = (int)$row['id'];
        $upd->bind_param('si', $token, $id);
        if ($upd->execute()) {
            $n++;
        }
    }
    $upd->close();
    echo "OK   backfilled $n booking public token(s)\n";
}

// 5. Login throttle key can be email + IP; 150 chars was too short.
v3_run($conn, 'login_attempts.identifier width', 'ALTER TABLE login_attempts MODIFY identifier VARCHAR(255) NOT NULL');

// 6. RSVP guest details. The base table is created here too, because some
// deployments predate the invite page entirely.
if (!v3_table_exists($conn, 'match_rsvps')) {
    v3_run($conn, 'match_rsvps table', 'CREATE TABLE match_rsvps (
        id INT AUTO_INCREMENT PRIMARY KEY,
        booking_id INT NOT NULL,
        identity_key VARCHAR(80) NOT NULL,
        status ENUM("in","out") NOT NULL DEFAULT "in",
        guest_name VARCHAR(60) DEFAULT "",
        guest_phone VARCHAR(20) DEFAULT "",
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        UNIQUE KEY uniq_rsvp_booking_identity (booking_id, identity_key),
        FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE
    ) ENGINE=InnoDB');
}
if (!v3_column_exists($conn, 'match_rsvps', 'guest_name')) {
    v3_run($conn, 'match_rsvps.guest_name', 'ALTER TABLE match_rsvps ADD COLUMN guest_name VARCHAR(60) DEFAULT "" AFTER status');
}
if (!v3_column_exists($conn, 'match_rsvps', 'guest_phone')) {
    v3_run($conn, 'match_rsvps.guest_phone', 'ALTER TABLE match_rsvps ADD COLUMN guest_phone VARCHAR(20) DEFAULT "" AFTER guest_name');
}

// 7. Review helpful / not-helpful voting.
if (!v3_column_exists($conn, 'reviews', 'helpful_count')) {
    v3_run($conn, 'reviews.helpful_count', 'ALTER TABLE reviews ADD COLUMN helpful_count INT NOT NULL DEFAULT 0 AFTER comment');
}
if (!v3_column_exists($conn, 'reviews', 'not_helpful_count')) {
    v3_run($conn, 'reviews.not_helpful_count', 'ALTER TABLE reviews ADD COLUMN not_helpful_count INT NOT NULL DEFAULT 0 AFTER helpful_count');
}
if (!v3_table_exists($conn, 'review_votes')) {
    v3_run($conn, 'review_votes table', 'CREATE TABLE review_votes (
        id INT AUTO_INCREMENT PRIMARY KEY,
        review_id INT NOT NULL,
        user_id INT NOT NULL,
        vote_type VARCHAR(20) NOT NULL DEFAULT "helpful",
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY review_votes_unique (review_id, user_id)
    ) ENGINE=InnoDB');
}
if (!v3_column_exists($conn, 'review_votes', 'vote_type')) {
    v3_run($conn, 'review_votes.vote_type', 'ALTER TABLE review_votes ADD COLUMN vote_type VARCHAR(20) NOT NULL DEFAULT "helpful" AFTER user_id');
}

// 7b. One review per player per court. Remove duplicates first.
$conn->query('DELETE r1 FROM reviews r1 JOIN reviews r2 ON r1.ground_id = r2.ground_id AND r1.user_id = r2.user_id AND r1.id > r2.id');
if (!v3_index_exists($conn, 'reviews', 'uniq_review_ground_user')) {
    v3_run($conn, 'reviews.uniq_review_ground_user', 'ALTER TABLE reviews ADD UNIQUE KEY uniq_review_ground_user (ground_id, user_id)');
}

// 8. Refunds ledger.
if (!v3_table_exists($conn, 'refunds')) {
    v3_run($conn, 'refunds table', 'CREATE TABLE refunds (
        id INT AUTO_INCREMENT PRIMARY KEY,
        booking_id INT NOT NULL,
        user_id INT NOT NULL,
        ground_id INT NOT NULL,
        amount DECIMAL(10,2) NOT NULL DEFAULT 0.00,
        reason VARCHAR(255) DEFAULT "",
        status ENUM("pending","approved","paid","rejected") NOT NULL DEFAULT "pending",
        processed_by INT DEFAULT NULL,
        processed_at DATETIME DEFAULT NULL,
        note VARCHAR(255) DEFAULT "",
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_refund_booking (booking_id),
        KEY idx_status_created (status, created_at),
        FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE
    ) ENGINE=InnoDB');
}

// 8b. Subscription invoice history (manager setup fee / renewals).
if (!v3_table_exists($conn, 'subscription_payments')) {
    v3_run($conn, 'subscription_payments table', 'CREATE TABLE subscription_payments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        manager_id INT NOT NULL,
        kind ENUM("setup","renewal") NOT NULL,
        amount DECIMAL(10,2) NOT NULL,
        channel ENUM("esewa","khalti","bank") NOT NULL,
        txn_ref VARCHAR(80) NOT NULL,
        receipt_no VARCHAR(24) NOT NULL,
        period_start DATE NULL,
        period_end DATE NULL,
        paid_at DATE NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        UNIQUE KEY uq_receipt (receipt_no),
        KEY idx_manager_paid (manager_id, paid_at),
        FOREIGN KEY (manager_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB');
}

// 9. Favorites had no foreign keys, so deleted users left orphan rows.
$favUserFk = v3_fk_names($conn, 'favorites', 'user_id');
$favGroundFk = v3_fk_names($conn, 'favorites', 'ground_id');
$conn->query('DELETE f FROM favorites f LEFT JOIN users u ON u.id = f.user_id LEFT JOIN grounds g ON g.id = f.ground_id WHERE u.id IS NULL OR g.id IS NULL');
if (!$favUserFk) {
    v3_run($conn, 'favorites.user_id FK', 'ALTER TABLE favorites ADD CONSTRAINT fk_favorites_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE');
}
if (!$favGroundFk) {
    v3_run($conn, 'favorites.ground_id FK', 'ALTER TABLE favorites ADD CONSTRAINT fk_favorites_ground FOREIGN KEY (ground_id) REFERENCES grounds(id) ON DELETE CASCADE');
}

echo "Migration finished. Review any FAIL lines above.\n";
