<?php

/**
 * Login attempt throttling.
 * Tracks failures per identifier (email) + IP.
 * Lockout base: 60s after 5 fails, +60s per extra failure (max 15min).
 * Lockouts always expire; an identifier can never be permanently suspended.
 */
function client_ip(): string
{
    return substr($_SERVER['REMOTE_ADDR'] ?? '', 0, 45);
}

function login_attempt_key(string $email): string
{
    // Include IP to prevent brute-force from a single IP across many emails.
    // Hash the IP suffix so a max-length email plus IPv6 still fits the column.
    $email = strtolower(trim($email));
    return $email . '|' . substr(hash('sha256', $email . '|' . client_ip()), 0, 40);
}

function login_lock_seconds(int $failures): int
{
    if ($failures < 5) {
        return 0;
    }
    $extra = $failures - 5;
    return min(900, 60 + $extra * 60);
}

function get_login_attempt(string $key): ?array
{
    global $conn;
    $stmt = $conn->prepare('SELECT attempts, locked_until, suspended FROM login_attempts WHERE identifier = ? LIMIT 1');
    $stmt->bind_param('s', $key);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if (!$row) {
        return null;
    }
    if ($row['locked_until'] && strtotime($row['locked_until']) <= time()) {
        // A finished lockout resets the counter, so one old burst cannot lock
        // the account again on the very next typo.
        $stmt = $conn->prepare('UPDATE login_attempts SET attempts = 0, locked_until = NULL, suspended = 0 WHERE identifier = ?');
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $row['attempts'] = 0;
        $row['locked_until'] = null;
        $row['suspended'] = 0;
    } elseif (!empty($row['suspended'])) {
        // Clear legacy permanent suspensions on next read.
        $stmt = $conn->prepare('UPDATE login_attempts SET suspended = 0, attempts = 0, locked_until = NULL WHERE identifier = ?');
        $stmt->bind_param('s', $key);
        $stmt->execute();
        $row['suspended'] = 0;
        $row['attempts'] = 0;
        $row['locked_until'] = null;
    }
    return $row;
}

function record_login_failure(string $key): void
{
    global $conn;
    $stmt = $conn->prepare('INSERT INTO login_attempts (identifier, attempts, locked_until) VALUES (?, 1, NULL) ON DUPLICATE KEY UPDATE attempts = attempts + 1, last_attempt_at = NOW()');
    $stmt->bind_param('s', $key);
    $stmt->execute();

    $row = get_login_attempt($key);
    $failures = (int)($row['attempts'] ?? 0);
    if ($failures >= 5) {
        $lockUntil = date('Y-m-d H:i:s', time() + login_lock_seconds($failures));
        $stmt = $conn->prepare('UPDATE login_attempts SET locked_until = ? WHERE identifier = ?');
        $stmt->bind_param('ss', $lockUntil, $key);
        $stmt->execute();
    }
}

function login_attempt_state(string $key): array
{
    $row = get_login_attempt($key);
    $failures = (int)($row['attempts'] ?? 0);
    $state = [
        'failures' => $failures,
        'locked' => false,
        'suspended' => false,
        'lock_seconds' => 0,
        'lock_ends' => null,
    ];
    if ($failures >= 5) {
        $lockUntil = $row['locked_until'] ? strtotime($row['locked_until']) : time() + login_lock_seconds($failures);
        $remaining = max(0, $lockUntil - time());
        $state['locked'] = true;
        $state['lock_seconds'] = $remaining;
        $state['lock_ends'] = date('c', $lockUntil);
    }
    return $state;
}

function clear_login_attempts(string $key): void
{
    global $conn;
    $stmt = $conn->prepare('DELETE FROM login_attempts WHERE identifier = ?');
    $stmt->bind_param('s', $key);
    $stmt->execute();
}

function suspend_login_identifier(string $key): void
{
    global $conn;
    $stmt = $conn->prepare('UPDATE login_attempts SET suspended = 1, locked_until = NULL WHERE identifier = ?');
    $stmt->bind_param('s', $key);
    $stmt->execute();
}

/**
 * Generic IP-based rate limiting using login_attempts table.
 * @param string $prefix  Namespace prefix (e.g. 'reg', 'emailchk')
 * @param int    $max     Max attempts allowed in the window
 * @param int    $window  Window in seconds
 * @return bool true if rate limit exceeded
 */
function rate_limit_exceeded(string $prefix, int $max, int $window): bool
{
    global $conn;
    $key = $prefix . '|' . client_ip();
    $stmt = $conn->prepare('SELECT attempts, last_attempt_at FROM login_attempts WHERE identifier = ? LIMIT 1');
    $stmt->bind_param('s', $key);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if ($row) {
        $last = strtotime($row['last_attempt_at']);
        if (time() - $last > $window) {
            $stmt = $conn->prepare('UPDATE login_attempts SET attempts = 1, last_attempt_at = NOW() WHERE identifier = ?');
            $stmt->bind_param('s', $key);
            $stmt->execute();
            return false;
        }
        if ((int)$row['attempts'] >= $max) {
            return true;
        }
        $stmt = $conn->prepare('UPDATE login_attempts SET attempts = attempts + 1, last_attempt_at = NOW() WHERE identifier = ?');
        $stmt->bind_param('s', $key);
        $stmt->execute();
    } else {
        $ip = client_ip();
        $stmt = $conn->prepare('INSERT INTO login_attempts (identifier, ip, attempts, last_attempt_at) VALUES (?, ?, 1, NOW())');
        $stmt->bind_param('ss', $key, $ip);
        $stmt->execute();
    }
    return false;
}

function login_attempts_email(string $key): string
{
    return explode('|', $key)[0];
}

function issue_otp(string $identifier, string $purpose, int $ttlSeconds = 300): string
{
    global $conn;
    // Opportunistic hygiene: expired codes otherwise accumulate forever.
    $conn->query('DELETE FROM otps WHERE expires_at < NOW()');
    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $stmt = $conn->prepare('UPDATE otps SET used = 1 WHERE identifier = ? AND purpose = ? AND used = 0');
    $stmt->bind_param('ss', $identifier, $purpose);
    $stmt->execute();
    $expires = date('Y-m-d H:i:s', time() + $ttlSeconds);
    $stmt = $conn->prepare('INSERT INTO otps (identifier, purpose, code, attempts, expires_at) VALUES (?, ?, ?, 0, ?)');
    $stmt->bind_param('ssss', $identifier, $purpose, $code, $expires);
    $stmt->execute();
    return $code;
}

function verify_otp(string $identifier, string $purpose, string $code): bool
{
    global $conn;
    $cleanCode = preg_replace('/\D/', '', $code);
    $stmt = $conn->prepare('SELECT id, code, expires_at, used, attempts FROM otps WHERE identifier = ? AND purpose = ? AND used = 0 ORDER BY id DESC LIMIT 1');
    $stmt->bind_param('ss', $identifier, $purpose);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if (!$row) {
        return false;
    }
    if (strtotime($row['expires_at']) < time()) {
        $stmt = $conn->prepare('UPDATE otps SET used = 1 WHERE id = ?');
        $stmt->bind_param('i', $row['id']);
        $stmt->execute();
        return false;
    }
    if ((int)$row['attempts'] >= 5) {
        return false;
    }
    if (!hash_equals($row['code'], $cleanCode)) {
        if (!is_old_otp($identifier, $purpose, $cleanCode)) {
            $stmt = $conn->prepare('UPDATE otps SET attempts = attempts + 1 WHERE id = ?');
            $stmt->bind_param('i', $row['id']);
            $stmt->execute();
        }
        return false;
    }
    $stmt = $conn->prepare('UPDATE otps SET used = 1 WHERE id = ?');
    $stmt->bind_param('i', $row['id']);
    $stmt->execute();
    return true;
}

/**
 * Checks if the code entered matches an older OTP that was superseded
 * when a new OTP was issued (e.g. user clicked Resend OTP).
 */
function is_old_otp(string $identifier, string $purpose, string $code): bool
{
    global $conn;
    $cleanCode = preg_replace('/\D/', '', $code);
    if ($cleanCode === '' || strlen($cleanCode) < 4) {
        return false;
    }
    $stmt = $conn->prepare('
        SELECT o_old.id
        FROM otps o_old
        JOIN otps o_new ON o_new.identifier = o_old.identifier 
                       AND o_new.purpose = o_old.purpose 
                       AND o_new.id > o_old.id
        WHERE o_old.identifier = ? 
          AND o_old.purpose = ? 
          AND o_old.code = ?
          AND o_old.created_at >= DATE_SUB(NOW(), INTERVAL 24 HOUR)
        ORDER BY o_old.id DESC
        LIMIT 1
    ');
    $stmt->bind_param('sss', $identifier, $purpose, $cleanCode);
    $stmt->execute();
    return (bool)$stmt->get_result()->fetch_assoc();
}

/**
 * Returns a human-friendly failure message for invalid OTP input.
 */
function otp_error_message(string $identifier, string $purpose, string $code, ?string $senderEmail = null, int $resendCount = 0): string
{
    if (is_old_otp($identifier, $purpose, $code)) {
        return 'That code has expired because a newer code was issued. Click on "Resend code" below or check your inbox for the newest code.';
    }
    $left = otp_attempts_left($identifier, $purpose);
    if ($left <= 0) {
        return 'Too many failed attempts. This code has expired or locked — click on "Resend code" below to get a new one.';
    }
    if (otp_remaining_seconds($identifier, $purpose) <= 0) {
        return 'That code has expired. Click on "Resend code" below to get a new one.';
    }
    if ($resendCount > 0 && $senderEmail) {
        return 'That code didn\'t match. Since you resent the code, please make sure you\'re entering the newest one sent by ' . $senderEmail . '. (' . $left . ' attempt' . ($left === 1 ? '' : 's') . ' left)';
    }
    return 'That code didn\'t work or it has expired. Click on "Resend code" below to get a new one. (' . $left . ' attempt' . ($left === 1 ? '' : 's') . ' left)';
}

function otp_attempts_left(string $identifier, string $purpose): int
{
    global $conn;
    $stmt = $conn->prepare('SELECT attempts FROM otps WHERE identifier = ? AND purpose = ? AND used = 0 ORDER BY id DESC LIMIT 1');
    $stmt->bind_param('ss', $identifier, $purpose);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if (!$row) {
        return 5;
    }
    return max(0, 5 - (int)$row['attempts']);
}

function otp_remaining_seconds(string $identifier, string $purpose): int
{
    global $conn;
    $stmt = $conn->prepare('SELECT expires_at FROM otps WHERE identifier = ? AND purpose = ? AND used = 0 ORDER BY id DESC LIMIT 1');
    $stmt->bind_param('ss', $identifier, $purpose);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if (!$row) {
        return 0;
    }
    return max(0, strtotime($row['expires_at']) - time());
}

function otp_send_cooldown(string $identifier, string $purpose, int $cooldown = 30): int
{
    global $conn;
    // No bypass list: all addresses share the same cooldown + hourly limit.
    $stmt = $conn->prepare('SELECT created_at FROM otps WHERE identifier = ? AND purpose = ? AND used = 0 ORDER BY id DESC LIMIT 1');
    $stmt->bind_param('ss', $identifier, $purpose);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $wait = 0;
    if ($row) {
        $wait = max($wait, $cooldown - (time() - strtotime($row['created_at'])));
    }
    $wait = max($wait, otp_send_hour_limit($identifier, $purpose));
    return max(0, $wait);
}

function otp_send_hour_limit(string $identifier, string $purpose, int $maxPerHour = 5): int
{
    global $conn;
    $stmt = $conn->prepare('SELECT COUNT(*) AS c, MIN(created_at) AS oldest FROM otps WHERE identifier = ? AND purpose = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 60 MINUTE)');
    $stmt->bind_param('ss', $identifier, $purpose);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    if ((int)$row['c'] < $maxPerHour) {
        return 0;
    }
    return max(0, (strtotime($row['oldest']) + 3600) - time());
}

function format_otp_wait(int $seconds): string
{
    if ($seconds >= 3600) {
        $hours = intdiv($seconds, 3600);
        return $hours . ' hour' . ($hours === 1 ? '' : 's');
    }
    if ($seconds >= 60) {
        $minutes = intdiv($seconds, 60);
        return $minutes . ' minute' . ($minutes === 1 ? '' : 's');
    }
    return $seconds . 's';
}

function otp_subject(string $purpose): string
{
    switch ($purpose) {
        case 'email_verify':
            return 'Confirm your email address';
        case 'password_reset':
            return 'Reset your password';
        case 'login':
            return 'Your GoalSpace sign-in code';
        case 'password_change':
            return 'Your GoalSpace security code';
        case 'email_change':
            return 'Confirm your new email';
        case 'delete_account':
            return 'Confirm account deletion';
        default:
            return 'Your GoalSpace security code';
    }
}

function send_otp_mail(string $email, string $code, string $purpose): bool
{
    global $conn;
    // Personalize the greeting when the email belongs to an existing account.
    $firstName = '';
    if (!empty($conn) && $email !== '') {
        $stmt = $conn->prepare('SELECT name FROM users WHERE email = ?');
        if ($stmt) {
            $stmt->bind_param('s', $email);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            if ($row && !empty($row['name'])) {
                $firstName = preg_split('/\s+/', trim($row['name']))[0] ?? '';
            }
        }
    }
    $greeting = $firstName !== '' ? 'Hi ' . $firstName . ',' : 'Hello,';

    $title = otp_subject($purpose);
    $actionVerb = otp_purpose_verb($purpose);

    $bodyHtml = '
    <p style="margin:0 0 16px;color:#0a140f;font-size:15px;line-height:1.6;">
        Here is your 6-digit verification code to ' . htmlspecialchars($actionVerb, ENT_QUOTES, 'UTF-8') . ':
    </p>
    
    <div style="margin:20px 0;text-align:center;background:#f4f7f4;border:1px solid #e1e7e1;border-radius:8px;padding:18px 16px;">
        <span style="font-family:\'Geist Mono\',SFMono-Regular,Consolas,Menlo,monospace;font-size:32px;font-weight:700;letter-spacing:6px;color:#0a140f;display:inline-block;padding-left:6px;font-variant-numeric:tabular-nums;">' . htmlspecialchars($code, ENT_QUOTES, 'UTF-8') . '</span>
    </div>

    <p style="margin:0;color:#55685d;font-size:13px;line-height:1.6;">
        This code is valid for 5 minutes. If you did not request this, you can safely ignore this email.
    </p>';

    $footerNote = '';
    $htmlContent = goalspace_email_html($title, $greeting, $bodyHtml, $footerNote, 'Your GoalSpace verification code is ' . $code);

    return send_mail($email, $title, $htmlContent, true);
}

/**
 * Send an OTP email after the response has gone to the browser.
 *
 * The hand-rolled SMTP conversation takes seconds (15s connect/read
 * timeouts in the worst case) and must not block the redirect on the
 * 6th-login OTP prompt: the user sits on the login loader watching
 * nothing happen. The code is already committed to the DB, so the
 * browser gets its 302 immediately and the mail follows at shutdown;
 * a delivery failure is logged exactly as the synchronous path did.
 * Only call sites whose UX does not branch on the send result may use
 * this (login OTP + its resend); security flows that confirm delivery
 * to the user stay synchronous.
 */
function defer_otp_mail(string $email, string $code, string $purpose): void
{
    ignore_user_abort(true);
    register_shutdown_function(function () use ($email, $code, $purpose) {
        if (function_exists('fastcgi_finish_request')) {
            @fastcgi_finish_request();
        } else {
            while (ob_get_level() > 0) {
                @ob_end_flush();
            }
            @flush();
        }
        if (!send_otp_mail($email, $code, $purpose)) {
            error_log('OTP email delivery failed for purpose: ' . $purpose);
        }
    });
}

function otp_purpose_verb(string $purpose): string
{
    switch ($purpose) {
        case 'email_verify':
            return 'verify your email address';
        case 'password_reset':
            return 'reset your password';
        case 'login':
            return 'sign in to your account';
        case 'password_change':
            return 'change your password';
        case 'email_change':
            return 'verify your new email address';
        case 'delete_account':
            return 'delete your GoalSpace account';
        default:
            return 'continue with what you were doing';
    }
}

/**
 * Permanently delete a user account (self-serve, OTP-confirmed).
 * Guards against deleting the last admin; preserves historical booking
 * records under an anonymized user so venue financials are not destroyed;
 * hides any grounds owned by a manager.
 */
function delete_user_account(int $user_id, string $email): bool
{
    global $conn;

    // Guard: never allow deleting the last admin account
    $uStmt = $conn->prepare('SELECT role FROM users WHERE id = ?');
    $uStmt->bind_param('i', $user_id);
    $uStmt->execute();
    $userRow = $uStmt->get_result()->fetch_assoc();
    $uStmt->close();

    if ($userRow && $userRow['role'] === 'admin') {
        $adminCountRow = $conn->query('SELECT COUNT(*) AS c FROM users WHERE role = "admin"')->fetch_assoc();
        $adminCount = (int)($adminCountRow['c'] ?? 0);
        if ($adminCount <= 1) {
            error_log("Refused deletion of user $user_id: last remaining administrator.");
            return false;
        }
    }

    // Guard: do not delete account if active upcoming bookings exist
    $bkFuture = $conn->prepare('SELECT COUNT(*) AS c FROM bookings WHERE user_id = ? AND status = "confirmed" AND booking_date >= CURDATE()');
    $bkFuture->bind_param('i', $user_id);
    $bkFuture->execute();
    $activeCount = (int)($bkFuture->get_result()->fetch_assoc()['c'] ?? 0);
    $bkFuture->close();
    if ($activeCount > 0) {
        return false;
    }

    // Preserve historical bookings for venue revenue/financial records by reassigning
    // to an anonymized placeholder account before users cascade
    $bkCheck = $conn->prepare('SELECT COUNT(*) AS c FROM bookings WHERE user_id = ?');
    $bkCheck->bind_param('i', $user_id);
    $bkCheck->execute();
    $hasBookings = (int)($bkCheck->get_result()->fetch_assoc()['c'] ?? 0) > 0;
    $bkCheck->close();

    if ($hasBookings) {
        $anonEmail = 'deleted_' . $user_id . '_' . bin2hex(random_bytes(4)) . '@anonymized.local';
        $anonPass = password_hash(bin2hex(random_bytes(16)), PASSWORD_BCRYPT);
        $anonName = 'Former Player';
        $anonRole = 'user';
        $insAnon = $conn->prepare('INSERT INTO users (name, email, password, role, email_verified, created_at) VALUES (?, ?, ?, ?, 1, NOW())');
        $insAnon->bind_param('ssss', $anonName, $anonEmail, $anonPass, $anonRole);
        if ($insAnon->execute()) {
            $anonId = (int)$conn->insert_id;
            $insAnon->close();
            $reassign = $conn->prepare('UPDATE bookings SET user_id = ? WHERE user_id = ?');
            $reassign->bind_param('ii', $anonId, $user_id);
            $reassign->execute();
            $reassign->close();
            // Keep refund history attached to the preserved booking instead of
            // pointing at a user row that is about to be deleted.
            try {
                $reassignRefunds = $conn->prepare('UPDATE refunds SET user_id = ? WHERE user_id = ?');
                if ($reassignRefunds) {
                    $reassignRefunds->bind_param('ii', $anonId, $user_id);
                    $reassignRefunds->execute();
                    $reassignRefunds->close();
                }
            } catch (Throwable $e) {
                error_log('delete_user_account refunds reassignment skipped: ' . $e->getMessage());
            }
        }
    }

    // A manager leaving the platform shouldn't leave live, unowned courts.
    $stmt = $conn->prepare('UPDATE grounds SET is_active = 0 WHERE manager_id = ?');
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $stmt->close();

    // Clean up identifier-keyed tables (no FK to users).
    $key = login_attempt_key($email);
    $stmt = $conn->prepare('DELETE FROM otps WHERE identifier = ?');
    $stmt->bind_param('s', $email);
    $stmt->execute();
    $stmt = $conn->prepare('DELETE FROM login_attempts WHERE identifier = ?');
    $stmt->bind_param('s', $key);
    $stmt->execute();
    $stmt = $conn->prepare('DELETE FROM contact_messages WHERE user_id = ?');
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    $stmt = $conn->prepare('DELETE FROM users WHERE id = ?');
    $stmt->bind_param('i', $user_id);
    return $stmt->execute() && $stmt->affected_rows > 0;
}
