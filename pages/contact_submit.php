<?php
require_once __DIR__ . '/../config/db.php';
require_once __DIR__ . '/../includes/functions.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect('contact');
}

verify_csrf();

// Bot protection: honeypot + IP rate limit (5 messages/IP/hour)
if (is_honeypot_filled()) {
    set_flash('success', 'Thanks for reaching out. We\'ll get back to you soon.');
    redirect('contact');
}
if (rate_limit_exceeded('contact', 10, 3600)) {
    set_flash_error(
        'Too many messages.',
        'You\'ve sent too many contact messages recently.',
        'Please wait an hour before trying again.',
        'contact'
    );
    redirect('contact');
}

$errors = [];
$name    = trim((string)($_POST['name'] ?? ''));
$email   = trim((string)($_POST['email'] ?? ''));
$topic   = trim((string)($_POST['topic'] ?? 'general'));
$subject = trim((string)($_POST['subject'] ?? ''));
$message = trim((string)($_POST['message'] ?? ''));

// Strip CR/LF from free-text fields used in email headers / notifications
// to prevent email header injection via the subject line.
$name    = str_replace(["\r", "\n"], ' ', $name);
$subject = str_replace(["\r", "\n"], ' ', $subject);
// Keep the message's line breaks; only header fields are flattened.
$name = mb_substr($name, 0, 100);
$subject = mb_substr($subject, 0, 200);
$message = mb_substr($message, 0, 5000);

if ($name === '') { $errors['name'] = 'Your name is required.'; }
if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) { $errors['email'] = 'A valid email is required.'; }
if (!in_array($topic, ['general', 'booking', 'account', 'manager', 'feedback', 'login_locked'], true)) { $errors['topic'] = 'Please choose a topic.'; }
if ($message === '' || mb_strlen($message) < 10) { $errors['message'] = 'Message must be at least 10 characters.'; }

if ($errors) {
    foreach ($errors as $field => $msg) {
        set_flash('error', $msg);
    }
    flash_form($errors, $_POST);
    redirect('contact');
}

$ip = client_ip();
$ua = $_SERVER['HTTP_USER_AGENT'] ?? 'unknown';
$uid  = is_logged_in() ? (int)$_SESSION['user_id'] : null;

$stmt = $conn->prepare('INSERT INTO contact_messages (name, email, topic, subject, message, ip, user_id) VALUES (?, ?, ?, ?, ?, ?, ?)');
$stmt->bind_param('ssssssi', $name, $email, $topic, $subject, $message, $ip, $uid);
$stmt->execute();
$msgId = (int)$stmt->insert_id;
$stmt->close();

$admins = $conn->query("SELECT id FROM users WHERE role = 'admin'")->fetch_all(MYSQLI_ASSOC);
foreach ($admins as $a) {
    notify_user(
        (int)$a['id'],
        'New contact message: ' . $subject,
        $name . ' (' . $email . ') wrote about ' . $topic . ': ' . mb_substr($message, 0, 120) . '…',
        'fa-paper-plane',
        'admin/contact-messages'
    );
}

$to = env('CONTACT_EMAIL', 'hello@goalspace.com');
$mailSubject = 'GoalSpace Contact: ' . $topic . ' - ' . ($subject !== '' ? $subject : 'No subject');
$bodyHtml = '<p style="margin:0 0 12px;"><strong>From:</strong> ' . e($name) . ' &lt;' . e($email) . '&gt;</p>'
    . '<p style="margin:0 0 12px;"><strong>Topic:</strong> ' . e($topic) . '<br><strong>Subject:</strong> ' . e($subject) . '</p>'
    . '<p style="margin:0 0 12px;"><strong>Message:</strong></p>'
    . '<p style="margin:0;white-space:pre-line;">' . nl2br(e($message)) . '</p>';
$html = goalspace_email_html($mailSubject, 'New contact message', $bodyHtml, 'Reply directly to ' . $email);
queue_email($to, $mailSubject, $html);

set_flash('success', 'Thanks for reaching out! We\'ll get back to you soon.');
redirect('contact');