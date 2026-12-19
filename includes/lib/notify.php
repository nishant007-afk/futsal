<?php

function notify_user(int $user_id, string $title, string $body = '', string $icon = 'fa-bell', string $link = ''): void
{
    global $conn;
    $stmt = $conn->prepare('INSERT INTO notifications (user_id, title, body, icon, link) VALUES (?, ?, ?, ?, ?)');
    $stmt->bind_param('issss', $user_id, $title, $body, $icon, $link);
    $stmt->execute();
}

/**
 * Professional, modern HTML email template for GoalSpace.
 * Bulletproof inline CSS compatible with all email clients (Gmail, Apple Mail, Outlook).
 * Zero em dashes, clean typography, responsive max-width.
 */
function goalspace_email_html(string $title, string $greeting, string $bodyHtml, string $footerNote = '', string $previewText = '', string $ctaLabel = '', string $ctaUrl = ''): string
{
    $esc = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $contactUrl = absolute_url('contact');
    $siteUrl = absolute_url('');
    $customLogo = (string)env('MAIL_LOGO_URL', '');
    // Hosted logo URL: CID embeds break in previews/forwards and Outlook.
    $logoUrl = $customLogo !== '' ? $customLogo : absolute_url('assets/img/apple-touch-icon.png');
    $preview = $previewText !== '' ? $previewText : $title;
    // Pad the hidden preview snippet so inbox clients do not append the
    // first body text ("Hi ... GoalSpace") to the preview line.
    $previewPad = str_repeat('&#847; ', 24);

    return '<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>' . $esc($title) . '</title>
<style>
@media only screen and (max-width: 600px) {
    .email-container { width: 100% !important; border-radius: 0 !important; border-left: none !important; border-right: none !important; }
    .email-outer { padding: 0 !important; }
    .email-body { padding: 24px 20px !important; }
    .email-header { padding: 20px 20px 16px !important; }
    .email-footer { padding: 18px 20px !important; }
}
@media only screen and (max-width: 480px) {
    .detail-label, .detail-value { display: block !important; width: auto !important; }
    .detail-value { padding-top: 2px !important; text-align: left !important; }
}
</style>
</head>
<body style="margin:0;padding:0;background-color:#f6f8f6;font-family:-apple-system,BlinkMacSystemFont,\'Segoe UI\',Roboto,Helvetica,Arial,sans-serif;-webkit-font-smoothing:antialiased;">
<!-- Hidden preview snippet for inbox list -->
<div style="display:none;font-size:1px;color:#f6f8f6;line-height:1px;max-height:0px;max-width:0px;opacity:0;overflow:hidden;">
    ' . $esc($preview) . $previewPad . '
</div>
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" class="email-outer" style="background-color:#f6f8f6;padding:36px 12px;">
<tr>
<td align="center">
    <table role="presentation" width="520" cellpadding="0" cellspacing="0" class="email-container" style="max-width:520px;width:100%;background-color:#ffffff;border-radius:10px;border:1px solid #e5e9e5;overflow:hidden;">
        <!-- Header -->
        <tr>
            <td class="email-header" style="padding:22px 32px 18px;border-bottom:1px solid #edf1ed;">
                <table role="presentation" cellpadding="0" cellspacing="0" style="margin:0;">
                    <tr>
                        <td style="vertical-align:middle;padding-right:10px;line-height:0;">
                            <a href="' . $siteUrl . '" style="text-decoration:none;display:block;">
                                <img src="' . $logoUrl . '" width="28" height="28" alt="GoalSpace" style="display:block;width:28px;height:28px;border:0;border-radius:50%;background-color:#059669;">
                            </a>
                        </td>
                        <td style="vertical-align:middle;line-height:1;">
                            <a href="' . $siteUrl . '" style="text-decoration:none;display:inline-block;">
                                <span style="color:#0a140f;font-size:18px;font-weight:700;letter-spacing:-0.3px;vertical-align:middle;">GoalSpace</span>
                            </a>
                        </td>
                    </tr>
                </table>
            </td>
        </tr>

        <!-- Main Body -->
        <tr>
            <td class="email-body" style="padding:28px 32px 24px;">
                <p style="margin:0 0 14px;color:#0a140f;font-size:15px;font-weight:600;">' . $esc($greeting) . '</p>

                ' . $bodyHtml . ($ctaLabel !== '' && $ctaUrl !== ''
                    ? '<p style="margin:20px 0 0;"><a href="' . $esc($ctaUrl) . '" style="display:inline-block;padding:11px 22px;background-color:#059669;color:#ffffff;text-decoration:none;border-radius:8px;font-size:14px;font-weight:600;">' . $esc($ctaLabel) . '</a></p>'
                    : '') . '
            </td>
        </tr>

        <!-- Footer -->
        <tr>
            <td class="email-footer" style="padding:18px 32px;background-color:#fafbfa;border-top:1px solid #edf1ed;">
                ' . ($footerNote !== '' ? '<p style="margin:0 0 8px;color:#55685d;font-size:12.5px;line-height:1.5;">' . $footerNote . '</p>' : '') . '
                <p style="margin:0;color:#718579;font-size:12px;line-height:1.5;">
                    GoalSpace &middot; Fast futsal reservations &middot; 
                    <a href="' . $contactUrl . '" style="color:#059669;text-decoration:none;font-weight:600;">Support</a> &middot; 
                    <a href="' . $siteUrl . '" style="color:#059669;text-decoration:none;font-weight:600;">Website</a>
                </p>
            </td>
        </tr>
    </table>
</td>
</tr>
</table>
</body>
</html>';
}

/**
 * Clean, professional transactional booking email.
 */
function booking_email_html(string $heading, array $rows = [], string $note = '', string $name = ''): string
{
    $esc = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
    $greeting = $name !== '' ? 'Hi ' . $esc($name) . ',' : 'Hello,';

    $table = '';
    if ($rows) {
        $cells = '';
        $i = 0;
        foreach ($rows as $k => $v) {
            $valStr = (string)$v;
            $align = '';
            if (filter_var($valStr, FILTER_VALIDATE_URL)) {
                $btnLabel = stripos($k, 'pay') !== false ? 'Complete payment' : (stripos($k, 'book') !== false ? 'Book slot' : 'View booking');
                $valHtml = '<a href="' . $esc($valStr) . '" style="display:inline-block;padding:8px 18px;background-color:#059669;color:#ffffff;text-decoration:none;border-radius:6px;font-size:13px;font-weight:600;">' . $btnLabel . '</a>';
            } elseif (stripos($k, 'ref') !== false) {
                $valHtml = '<code style="background-color:#f0f4f1;color:#0a140f;font-family:\'Geist Mono\',SFMono-Regular,Consolas,monospace;font-size:13px;font-weight:700;padding:3px 8px;border-radius:4px;letter-spacing:0.5px;border:1px solid #e1e7e1;">' . $esc($valStr) . '</code>';
            } elseif (strcasecmp($k, 'Status') === 0) {
                $pillStyles = [
                    'confirmed' => 'background-color:#ecfdf5;color:#047857;border:1px solid #a7f3d0;',
                    'paid'      => 'background-color:#ecfdf5;color:#047857;border:1px solid #a7f3d0;',
                    'cancelled' => 'background-color:#fef2f2;color:#b91c1c;border:1px solid #fecaca;',
                    'pending'   => 'background-color:#fffbeb;color:#b45309;border:1px solid #fde68a;',
                    'unpaid'    => 'background-color:#fffbeb;color:#b45309;border:1px solid #fde68a;',
                    'partial'   => 'background-color:#fffbeb;color:#b45309;border:1px solid #fde68a;',
                ];
                $pillStyle = $pillStyles[strtolower($valStr)] ?? 'background-color:#f0f4f1;color:#334155;border:1px solid #e1e7e1;';
                $valHtml = '<span style="display:inline-block;padding:3px 10px;border-radius:999px;font-size:12.5px;font-weight:700;' . $pillStyle . '">' . $esc($valStr) . '</span>';
            } elseif (preg_match('/^(total|amount|balance|due|price|paid|fee)/i', $k) || strpos($valStr, 'Rs ') === 0) {
                $align = 'text-align:right;';
                $valHtml = $esc($valStr);
            } else {
                $valHtml = $esc($valStr);
            }

            $cells .= '<tr>'
                . '<td class="detail-label" style="padding:10px 14px;color:#55685d;width:140px;font-size:13.5px;border-bottom:1px solid #edf1ed;vertical-align:middle;">' . $esc($k) . '</td>'
                . '<td class="detail-value" style="padding:10px 14px;color:#0a140f;font-size:14px;font-weight:600;border-bottom:1px solid #edf1ed;vertical-align:middle;' . $align . '">' . $valHtml . '</td>'
                . '</tr>';
            $i++;
        }
        $table = '<table cellpadding="0" cellspacing="0" style="border-collapse:collapse;width:100%;margin:16px 0;border:1px solid #e5e9e5;border-radius:8px;overflow:hidden;">'
            . $cells
            . '</table>';
    }

    $noteBlock = $note !== '' ? '<p style="margin:16px 0 0;padding:12px 14px;background:#f4f7f4;border:1px solid #e1e7e1;border-radius:6px;color:#2e3e34;font-size:13px;line-height:1.5;">'
        . $esc($note) . '</p>' : '';

    $bodyHtml = '<h2 style="margin:0 0 12px;color:#0a140f;font-size:18px;font-weight:700;">' . $esc($heading) . '</h2>'
        . $table
        . $noteBlock;

    $footerNote = '';
    // Inbox preview from the identifying rows (court, date, time).
    $previewBits = [];
    foreach ($rows as $rk => $rv) {
        $rl = strtolower((string)$rk);
        if (strpos($rl, 'court') !== false || strpos($rl, 'date') !== false || strpos($rl, 'time') !== false) {
            $previewBits[] = trim((string)$rv);
        }
        if (count($previewBits) >= 3) { break; }
    }
    $previewText = $previewBits ? implode(' · ', $previewBits) : $heading;
    return goalspace_email_html($heading, $greeting, $bodyHtml, $footerNote, $previewText);
}

/**
 * Send a transactional booking email. Uses in-app style, safe when SMTP is offline.
 *
 * @return bool true if a mail was actually sent (SMTP configured + ack)
 */
/**
 * Whether mail may be queued for this address honoring the user's saved
 * preferences (master notify_email switch plus the category toggle).
 * Unknown addresses (guests, walk-in accounts not yet created) keep the
 * historic send behavior. The column name comes from a fixed allowlist.
 */
function user_email_enabled(string $email, string $prefColumn = 'notify_bookings'): bool
{
    global $conn;
    if (!in_array($prefColumn, ['notify_bookings', 'notify_promo', 'notify_expiry'], true)) {
        return true;
    }
    static $cache = [];
    $key = strtolower(trim($email));
    if (!array_key_exists($key, $cache)) {
        $cache[$key] = null;
        $stmt = $conn->prepare('SELECT notify_email, notify_bookings, notify_promo, notify_expiry FROM users WHERE email = ?');
        if ($stmt) {
            $stmt->bind_param('s', $key);
            $stmt->execute();
            $cache[$key] = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        }
    }
    $row = $cache[$key];
    if (!$row) {
        return true;
    }
    return (int)($row['notify_email'] ?? 1) === 1 && (int)($row[$prefColumn] ?? 1) === 1;
}

function send_booking_email(string $to, string $subject, string $heading, array $rows = [], string $note = '', string $name = '', string $prefColumn = 'notify_bookings'): bool
{
    // Honor the recipient's saved email preference. Returning true marks the
    // message "handled" so cron retry loops do not spin on an opt-out.
    if (!user_email_enabled($to, $prefColumn)) {
        return true;
    }
    // Never block a booking/payment request on SMTP. The worker sends these in
    // the background (php tools/queue_worker.php).
    return queue_email($to, $subject, booking_email_html($heading, $rows, $note, $name));
}

/**
 * Announce legal page updates to users.
 * Sends ONE combined email per user (every selected page in a single message)
 * and ONE in-app notification per user (shown in the notifications tab).
 * No em dashes are used in the messages. Human-friendly tone.
 *
 * @param string[] $slugs  legal page slugs (privacy, terms, about, help, contact)
 * @param string   $date   formatted date, e.g. "August 7, 2026"
 * @param string   $scope  "all", "admins", "managers" or "users"
 * @return int  number of users notified
 */
function notify_policy_update(array $slugs, string $date = '', string $scope = 'all'): int
{
    global $conn;
    $allowed = [
        'privacy' => 'Privacy Policy',
        'terms'   => 'Terms of Service',
        'about'   => 'About GoalSpace',
        'help'    => 'Help and Support',
        'contact' => 'Contact',
    ];
    $chosen = [];
    foreach ($slugs as $s) {
        if (isset($allowed[$s]) && !in_array($s, $chosen, true)) {
            $chosen[$s] = $allowed[$s];
        }
    }
    if (empty($chosen)) {
        return 0;
    }
    if ($date === '') {
        $date = date('F j, Y');
    }

    $labels = [];
    foreach ($chosen as $slug => $label) {
        $labels[] = $label;
    }
    $labelText = implode(', ', $labels);
    $summary   = 'GoalSpace has updated the following: ' . $labelText . ' on ' . $date;
    $firstSlug = array_keys($chosen)[0];

    $where = '';
    if ($scope === 'admins')      { $where = "WHERE role = 'admin'"; }
    elseif ($scope === 'managers'){ $where = "WHERE role = 'manager'"; }
    elseif ($scope === 'users')  { $where = "WHERE role = 'user'"; }
    // scope === 'all' applies no filter

    $lastId = 0;
    $sent = 0;
    while (true) {
        $batchSql = 'SELECT id,email,name FROM users ' . ($where !== '' ? $where . ' AND ' : 'WHERE ') . 'id > ? ORDER BY id ASC LIMIT 500';
        $batch = $conn->prepare($batchSql);
        $batch->bind_param('i', $lastId);
        $batch->execute();
        $batchRows = $batch->get_result()->fetch_all(MYSQLI_ASSOC);
        $batch->close();
        if (!$batchRows) {
            break;
        }

    foreach ($batchRows as $u) {
        $lastId = (int)$u['id'];
        // 1) in-app notification -> appears in the notifications tab (bell)
        notify_user((int)$u['id'], 'Legal pages updated', $summary, 'fa-circle-info', $firstSlug);

        // 2) ONE combined email per user (both policies in the same message)
        $subject = 'GoalSpace update: ' . $labelText;
        $userName = $u['name'] ?: 'there';
        $greeting = 'Hi ' . $userName . ',';
        
        $policyLinksHtml = '';
        foreach ($chosen as $slug => $label) {
            $policyLinksHtml .= '<li style="margin-bottom:8px;"><a href="' . absolute_url($slug) . '" style="color:#059669;font-weight:600;text-decoration:none;">' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a></li>';
        }

        $bodyHtml = '<p style="margin:0 0 14px;color:#0a140f;font-size:15px;line-height:1.6;">GoalSpace has updated the following documents:</p>'
            . '<ul style="margin:0 0 18px;padding-left:20px;color:#059669;font-size:14px;line-height:1.8;">'
            . $policyLinksHtml
            . '</ul>'
            . '<p style="margin:0 0 14px;color:#55685d;font-size:13.5px;line-height:1.6;">These updates take effect on <strong>' . htmlspecialchars($date, ENT_QUOTES, 'UTF-8') . '</strong>. Please review them when you have a moment.</p>';

        $footerNote = 'If you have questions, our support team is here to help.';
        $htmlMsg = goalspace_email_html($subject, $greeting, $bodyHtml, $footerNote, '', 'Read the update', absolute_url($firstSlug));
        queue_email($u['email'], $subject, $htmlMsg);
        $sent++;
    }
    }
    return $sent;
}

function notify_announcement(string $subject, string $message, string $scope = 'all', bool $sendMail = true): int
{
    global $conn;
    $where = '';
    if ($scope === 'admins')      { $where = "WHERE role = 'admin'"; }
    elseif ($scope === 'managers'){ $where = "WHERE role = 'manager'"; }
    elseif ($scope === 'users')  { $where = "WHERE role = 'user'"; }

    $lastId = 0;
    $sent = 0;
    while (true) {
        $batchSql = 'SELECT id,email,name,notify_email,notify_promo FROM users ' . ($where !== '' ? $where . ' AND ' : 'WHERE ') . 'id > ? ORDER BY id ASC LIMIT 500';
        $batch = $conn->prepare($batchSql);
        $batch->bind_param('i', $lastId);
        $batch->execute();
        $batchRows = $batch->get_result()->fetch_all(MYSQLI_ASSOC);
        $batch->close();
        if (!$batchRows) {
            break;
        }

    foreach ($batchRows as $u) {
        $lastId = (int)$u['id'];
        notify_user((int)$u['id'], $subject, $message, 'fa-bullhorn');
        // Announcement email respects the recipient's promotional-mail opt-out;
        // the in-app notification above is unaffected (Settings toggles are
        // scoped to Email notifications).
        if ($sendMail && (int)($u['notify_email'] ?? 1) === 1 && (int)($u['notify_promo'] ?? 1) === 1) {
            $greeting = 'Hello ' . ($u['name'] ?: 'there') . ',';
            $bodyHtml = '<p style="margin:0 0 16px;color:#0a140f;font-size:15px;line-height:1.65;">' . nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8')) . '</p>';
            $footerNote = 'You are receiving this because it was sent to GoalSpace ' . ($scope === 'managers' ? 'managers' : ($scope === 'users' ? 'players' : ($scope === 'admins' ? 'admins' : 'users'))) . '. If you no longer want announcement emails, turn off Promotional emails in <a href="' . absolute_url('settings/notifications') . '" style="color:#059669;font-weight:600;text-decoration:none;">Settings &rarr; Notifications</a>.';
            $htmlBody = goalspace_email_html($subject, $greeting, $bodyHtml, $footerNote, '', 'View courts', absolute_url('courts'));
            queue_email($u['email'], $subject, $htmlBody);
        }
        $sent++;
    }
    }
    return $sent;
}

function user_notifications(int $user_id, int $limit = 20): array
{
    global $conn;
    $stmt = $conn->prepare('SELECT * FROM notifications WHERE user_id = ? ORDER BY created_at DESC LIMIT ?');
    $stmt->bind_param('ii', $user_id, $limit);
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

function unread_notification_count(int $user_id): int
{
    global $conn;
    $stmt = $conn->prepare('SELECT COUNT(*) c FROM notifications WHERE user_id = ? AND is_read = 0');
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
    return (int)$stmt->get_result()->fetch_assoc()['c'];
}

/**
 * Standard empty-state block: soft icon chip + title + optional text and action.
 * Used across bookings, favorites, notifications, search results and dashboards.
 */
function empty_state(string $icon, string $title, string $text = '', ?string $action_url = null, ?string $action_label = null, string $action_class = 'btn btn-outline btn-sm'): void
{
    echo '<div class="empty reveal">';
    echo '<span class="big"><i class="' . e($icon) . '"></i></span>';
    echo '<h3>' . e($title) . '</h3>';
    if ($text !== '') {
        echo '<p>' . e($text) . '</p>';
    }
    if ($action_url !== null && $action_label !== null) {
        $resolvedUrl = preg_match('#^(https?://|/)#', $action_url) ? $action_url : base_url($action_url);
        echo '<a href="' . e($resolvedUrl) . '" class="' . e($action_class) . '">' . e($action_label) . '</a>';
    }
    echo '</div>';
}

function notification_time(?string $created_at): string
{
    if (!$created_at) {
        return '';
    }
    $ts = strtotime($created_at);
    $diff = time() - $ts;
    if ($diff < 60) {
        return 'just now';
    }
    if ($diff < 3600) {
        return floor($diff / 60) . 'm ago';
    }
    if ($diff < 86400) {
        return floor($diff / 3600) . 'h ago';
    }
    if ($diff < 172800) {
        return 'yesterday';
    }
    return date('M j', $ts);
}

function mark_notifications_read(int $user_id): void
{
    global $conn;
    $stmt = $conn->prepare('UPDATE notifications SET is_read = 1 WHERE user_id = ? AND is_read = 0');
    $stmt->bind_param('i', $user_id);
    $stmt->execute();
}
