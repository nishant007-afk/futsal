<?php
require_once __DIR__ . '/../config/db.php';
require_admin();
require_once __DIR__ . '/../includes/functions.php';

/**
 * How many users a send would reach for ?scope=..., for the live preview badge
 * and the confirmation dialog. Prepared statement, and the same 500-recipient
 * per-run cap notify_announcement() applies, so the preview never overstates.
 */
function announce_scope_count(string $scope): int
{
    global $conn;
    $roleMap = ['admins' => 'admin', 'managers' => 'manager', 'users' => 'user'];
    $sql = 'SELECT COUNT(*) c FROM users';
    $role = $roleMap[$scope] ?? '';
    if ($role !== '') {
        $sql .= ' WHERE role = ?';
    }
    $stmt = $conn->prepare($sql);
    if ($role !== '') {
        $stmt->bind_param('s', $role);
    }
    $stmt->execute();
    $n = (int)($stmt->get_result()->fetch_assoc()['c'] ?? 0);
    return min(500, $n);
}

/* ------------------------------------------------------------------
   Send history. settings.setting_value is VARCHAR(255), which cannot
   hold one JSON document with 20 sends in it (a single entry with its
   subject already lands near 240 characters). The newest send is
   therefore stored as JSON under the requested key `announce_history`
   and the older ones step down through `announce_history_1` ..
   `announce_history_19`, giving the same 20-entry history as a single
   blob would. Entries keep subject / scope / recipients / emailed / at
   (plus msg_hash, which the duplicate guard compares against).
   ------------------------------------------------------------------ */
function announce_history_key(int $i): string
{
    return $i === 0 ? 'announce_history' : 'announce_history_' . $i;
}

/** Newest first. @return array<int,array<string,mixed>> */
function announce_history_read(): array
{
    $entries = [];
    for ($i = 0; $i < 20; $i++) {
        $raw = setting(announce_history_key($i), '');
        if ($raw === '') {
            continue;
        }
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $entries[] = $decoded;
        }
    }
    return $entries;
}

function announce_history_push(array $entry): void
{
    $entries = array_merge([$entry], announce_history_read());
    $entries = array_slice($entries, 0, 20);
    for ($i = 0; $i < 20; $i++) {
        if (!isset($entries[$i])) {
            continue;
        }
        $json = json_encode($entries[$i], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        // Never write past the column: shave the display subject first.
        while (strlen($json) > 250 && ($entries[$i]['subject'] ?? '') !== '') {
            $entries[$i]['subject'] = mb_substr((string)$entries[$i]['subject'], 0, max(0, mb_strlen((string)$entries[$i]['subject']) - 10));
            $json = json_encode($entries[$i], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        save_setting(announce_history_key($i), $json);
    }
}

// Recipient count preview: JSON, answered before any HTML is emitted.
if (isset($_GET['count'])) {
    $countScope = trim((string)($_GET['scope'] ?? 'all'));
    if (!in_array($countScope, ['all', 'admins', 'managers', 'users'], true)) {
        $countScope = 'all';
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['count' => announce_scope_count($countScope)]);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $subject  = trim((string)($_POST['subject'] ?? ''));
    $message  = trim((string)($_POST['message'] ?? ''));
    $scope    = trim((string)($_POST['scope'] ?? 'all'));
    $sendMail = !empty($_POST['send_mail']);

    $validScopes = ['all', 'admins', 'managers', 'users'];
    if (!in_array($scope, $validScopes, true)) {
        $scope = 'all';
    }

    if ($subject === '' || $message === '') {
        set_flash_error('Subject and message are required.', 'Both fields must be filled in.', 'Fill in the form and try again.', 'admin/announce.php');
    } else {
        // Duplicate guard: the same subject + scope + body within two minutes is
        // almost always a double click on Send.
        $msgHash = hash('sha256', $message);
        $subjectKey = mb_substr($subject, 0, 60);
        $earlier = null;
        foreach (announce_history_read() as $h) {
            $at = strtotime((string)($h['at'] ?? ''));
            if ($at === false || (time() - $at) >= 120 || (time() - $at) < 0) {
                continue;
            }
            if (($h['subject'] ?? '') === $subjectKey
                && ($h['scope'] ?? '') === $scope
                && ($h['msg_hash'] ?? '') === $msgHash) {
                $earlier = $at;
                break;
            }
        }
        if ($earlier !== null) {
            $scopeNames = ['all' => 'all users', 'admins' => 'all admins', 'managers' => 'all managers', 'users' => 'all players'];
            set_flash_error(
                'Already sent ' . date('g:i A', $earlier) . '.',
                'The identical announcement went out to ' . ($scopeNames[$scope] ?? $scope) . ' moments ago.',
                'Wait two minutes, or change the message, if you really meant to send it again.',
                'admin/announce.php'
            );
        } else {
            $n = notify_announcement($subject, $message, $scope, $sendMail);
            announce_history_push([
                'subject'    => $subjectKey,
                'scope'      => $scope,
                'recipients' => $n,
                'emailed'    => (bool)$sendMail,
                'at'         => date('c'),
                'msg_hash'   => $msgHash,
            ]);
            set_flash('success', $n > 0
                ? "Announcement sent to $n user(s)."
                : 'No users matched that scope.');
        }
    }
    redirect('admin/announce.php');
}

$announceHistory = announce_history_read();

$page_title = 'Send Announcement';
require __DIR__ . '/../includes/header.php';
?>

<div class="content-hero">
    <div class="title-back-row">
        <a href="<?php echo base_url('admin/dashboard.php'); ?>" class="page-back-arrow" data-back aria-label="Go back"><i class="fa-solid fa-arrow-left"></i></a>
        <h1>Broadcasts &amp; Announcements</h1>
    </div>
    <p class="muted">Broadcast notification and email to platform users.</p>
</div>

<?php /* KEPT (removed per request): these two broadcasts were separate top-level nav
       entries ("Announce" and "Announce update") with no visible relationship between
       them. They are now one Platform Settings section with two sub-tabs. */ ?>
<nav class="subtabs" aria-label="Broadcast type">
    <a class="subtab is-active" href="<?php echo base_url('admin/announce.php'); ?>" aria-current="page"><i class="fa-solid fa-bullhorn" aria-hidden="true"></i> General announcement</a>
    <a class="subtab" href="<?php echo base_url('admin/notify_policy.php'); ?>"><i class="fa-solid fa-file-pen" aria-hidden="true"></i> Policy update notice</a>
</nav>

<div class="announce-layout">
    <div class="announce-form-pane">
        <form method="post" action="" id="announceForm" novalidate data-count-url="<?php echo e(base_url('admin/announce.php')); ?>">
            <?php echo csrf_field(); ?>
            <div class="form-group">
                <div class="input-group floating">
                    <input type="text" id="subject" name="subject" required maxlength="150" placeholder=" " autocomplete="off">
                    <label for="subject">Subject <span class="req">*</span></label>
                </div>
            </div>

            <div class="form-group">
                <div class="input-group floating">
                    <textarea id="message" name="message" rows="7" required placeholder=" "></textarea>
                    <label for="message">Message <span class="req">*</span></label>
                </div>
            </div>

            <div class="form-group" role="radiogroup" aria-labelledby="scopeLabel">
                <span id="scopeLabel"><strong>Target Audience</strong></span>
                <div class="scope-options">
                    <label class="scope-row">
                        <input type="radio" name="scope" value="all" checked>
                        <span class="scope-label"><i class="fa-solid fa-users"></i> All users</span>
                    </label>
                    <label class="scope-row">
                        <input type="radio" name="scope" value="admins">
                        <span class="scope-label"><i class="fa-solid fa-shield-halved"></i> Admins only</span>
                    </label>
                    <label class="scope-row">
                        <input type="radio" name="scope" value="managers">
                        <span class="scope-label"><i class="fa-solid fa-store"></i> Managers only</span>
                    </label>
                    <label class="scope-row">
                        <input type="radio" name="scope" value="users">
                        <span class="scope-label"><i class="fa-solid fa-futbol"></i> Players only</span>
                    </label>
                </div>
            </div>

            <div class="form-group">
                <label class="tick-card" for="send_mail">
                    <input type="checkbox" name="send_mail" value="1" id="send_mail">
                    <div class="tick-card-body">
                        <span class="tick-title"><i class="fa-solid fa-envelope"></i> Also deliver via email</span>
                        <span class="tick-desc muted">Dispatches a styled email to every verified user in the selected audience.</span>
                    </div>
                </label>
            </div>

            <div class="announce-send-row">
                <button type="submit" id="announceSend" class="btn btn-primary btn-lg"
                        data-confirm="Send this announcement? This cannot be undone.">
                    <i class="fa-solid fa-paper-plane"></i> Send announcement
                </button>
                <span class="audience-badge" id="recipientCountBadge" aria-live="polite"><i class="fa-solid fa-users"></i> Counting recipients…</span>
            </div>
        </form>

        <details class="recent-sends">
            <summary><i class="fa-solid fa-clock-rotate-left" aria-hidden="true"></i> Recent sends</summary>
            <?php if (!$announceHistory): ?>
                <p class="muted small" style="margin:8px 0 0;">No announcements have been sent yet.</p>
            <?php else: ?>
                <ul class="recent-sends-list">
                    <?php foreach (array_slice($announceHistory, 0, 5) as $h): ?>
                        <?php
                            $hScope = (string)($h['scope'] ?? 'all');
                            $scopeNames = ['all' => 'All users', 'admins' => 'Admins only', 'managers' => 'Managers only', 'users' => 'Players only'];
                            $hAt = strtotime((string)($h['at'] ?? ''));
                        ?>
                        <li>
                            <strong><?php echo e((string)($h['subject'] ?? '')); ?></strong>
                            <span class="muted">
                                <?php echo e($scopeNames[$hScope] ?? $hScope); ?> &middot;
                                <?php echo (int)($h['recipients'] ?? 0); ?> recipient<?php echo (int)($h['recipients'] ?? 0) === 1 ? '' : 's'; ?>
                                <?php echo !empty($h['emailed']) ? ' &middot; email queued' : ''; ?>
                                &middot; <?php echo $hAt ? e(date('M j, Y g:i A', $hAt)) : 'unknown time'; ?>
                            </span>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php endif; ?>
        </details>
    </div>

    <div class="announce-preview-pane">
        <div class="preview-panel-head">
            <span class="preview-panel-tag"><i class="fa-solid fa-eye"></i> Live Preview</span>
            <span class="audience-badge" id="previewAudienceBadge"><i class="fa-solid fa-users"></i> All users</span>
        </div>

        <div class="preview-card-box">
            <h4 class="preview-subhead"><i class="fa-solid fa-bell"></i> In-App Notification</h4>
            <div class="notification-preview">
                <div class="notif-avatar"><i class="fa-solid fa-bullhorn"></i></div>
                <div class="notif-content">
                    <div class="notif-top">
                        <span class="notif-title" id="notifPreviewTitle">Scheduled maintenance this weekend</span>
                        <span class="notif-time">Just now</span>
                    </div>
                    <div class="notif-body" id="notifPreviewBody">Your announcement message will appear here in real time as you type...</div>
                </div>
            </div>
        </div>

        <div class="preview-card-box email-preview-box" id="emailPreviewBox">
            <h4 class="preview-subhead">
                <i class="fa-solid fa-envelope-open-text"></i> Email Dispatch Preview
                <span class="email-preview-status" id="emailStatusBadge">Email disabled</span>
            </h4>
            <div class="email-preview-card">
                <div class="email-header-bar">
                    <div class="email-dot"></div>
                    <div class="email-meta-info">
                        <div><strong>From:</strong> Futsal Booking &lt;support@futsal.local&gt;</div>
                        <div><strong>Subject:</strong> <span id="emailSubjectPreview">Scheduled maintenance this weekend</span></div>
                    </div>
                </div>
                <div class="email-rendered-body">
                    <div class="email-pill-tag">System Announcement</div>
                    <h3 id="emailHeadingPreview" class="email-heading">Scheduled maintenance this weekend</h3>
                    <div id="emailMessagePreview" class="email-text">Your announcement message will appear here in real time as you type...</div>
                    <div class="email-footer-note">
                        This is an official announcement from Futsal Booking. You received this because of your account settings.
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<style>
.announce-layout {
    display: grid;
    grid-template-columns: minmax(0, 1.15fr) minmax(0, 1fr);
    gap: 28px;
    align-items: start;
    margin-top: 16px;
    margin-bottom: 40px;
    min-width: 0;
}
.announce-form-pane {
    background: var(--bg);
    border: 1px solid var(--line);
    border-radius: var(--r-lg);
    padding: 24px;
}
.scope-options {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 8px;
    margin-top: 6px;
}
.scope-row {
    display: flex;
    align-items: center;
    gap: 8px;
    padding: 10px 12px;
    border: 1px solid var(--line);
    border-radius: var(--r-md);
    cursor: pointer;
    background: var(--bg-soft);
    transition: all 0.15s ease;
}
.scope-row:hover {
    border-color: var(--brand);
    background: var(--bg);
}
.scope-row input[type="radio"] {
    margin: 0;
    accent-color: var(--brand);
    cursor: pointer;
}
.scope-row .scope-label {
    font-size: 0.9rem;
    font-weight: 500;
    color: var(--ink);
    display: flex;
    align-items: center;
    gap: 6px;
}
.tick-card {
    display: flex;
    align-items: flex-start;
    gap: 12px;
    padding: 12px 14px;
    border: 1px solid var(--line);
    border-radius: var(--r-md);
    cursor: pointer;
    background: var(--bg-soft);
    transition: all 0.15s ease;
}
.tick-card:hover {
    border-color: var(--brand);
}
.tick-card input[type="checkbox"] {
    margin-top: 4px;
    accent-color: var(--brand);
    cursor: pointer;
}
.tick-card-body {
    display: flex;
    flex-direction: column;
    gap: 2px;
}
.tick-title {
    font-size: 0.92rem;
    font-weight: 600;
    color: var(--ink);
    display: flex;
    align-items: center;
    gap: 6px;
}
.tick-desc {
    font-size: 0.82rem;
}
.announce-send-row {
    display: flex;
    align-items: center;
    gap: 12px;
    flex-wrap: wrap;
}
.recent-sends {
    margin-top: 20px;
    border-top: 1px solid var(--line);
    padding-top: 12px;
}
.recent-sends summary {
    cursor: pointer;
    font-size: 0.88rem;
    font-weight: 600;
    color: var(--ink-2);
    display: flex;
    align-items: center;
    gap: 8px;
    list-style: none;
}
.recent-sends summary::-webkit-details-marker { display: none; }
.recent-sends-list {
    list-style: none;
    margin: 10px 0 0;
    padding: 0;
    display: flex;
    flex-direction: column;
    gap: 8px;
}
.recent-sends-list li {
    background: var(--bg-soft);
    border: 1px solid var(--line);
    border-radius: var(--r-md);
    padding: 8px 12px;
    font-size: 0.85rem;
    display: flex;
    flex-direction: column;
    gap: 2px;
    word-break: break-word;
}
.announce-preview-pane {
    position: sticky;
    top: 24px;
    display: flex;
    flex-direction: column;
    gap: 16px;
}
.preview-panel-head {
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0 4px;
}
.preview-panel-tag {
    font-size: 0.85rem;
    font-weight: 600;
    text-transform: uppercase;
    letter-spacing: 0.05em;
    color: var(--ink-3);
    display: flex;
    align-items: center;
    gap: 6px;
}
.audience-badge {
    font-size: 0.82rem;
    font-weight: 600;
    padding: 3px 9px;
    border-radius: 999px;
    background: var(--brand-soft);
    color: var(--brand-700);
    border: 1px solid var(--brand);
    display: inline-flex;
    align-items: center;
    gap: 5px;
}
.preview-card-box {
    background: var(--bg);
    border: 1px solid var(--line);
    border-radius: var(--r-lg);
    padding: 18px;
}
.preview-subhead {
    font-size: 0.88rem;
    font-weight: 600;
    color: var(--ink);
    margin: 0 0 12px 0;
    display: flex;
    align-items: center;
    gap: 8px;
}
.notification-preview {
    display: flex;
    gap: 12px;
    align-items: flex-start;
    padding: 12px;
    background: var(--bg-soft);
    border: 1px solid var(--line);
    border-radius: var(--r-md);
}
.notif-avatar {
    width: 36px;
    height: 36px;
    border-radius: 50%;
    background: var(--brand);
    color: #ffffff;
    display: flex;
    align-items: center;
    justify-content: center;
    flex-shrink: 0;
    font-size: 0.95rem;
}
.notif-content {
    flex: 1;
    min-width: 0;
}
.notif-top {
    display: flex;
    justify-content: space-between;
    align-items: baseline;
    gap: 8px;
    margin-bottom: 4px;
}
.notif-title {
    font-weight: 600;
    font-size: 0.92rem;
    color: var(--ink);
    word-break: break-word;
}
.notif-time {
    font-size: 0.75rem;
    color: var(--ink-3);
    white-space: nowrap;
}
.notif-body {
    font-size: 0.85rem;
    color: var(--ink-2);
    line-height: 1.45;
    word-break: break-word;
    white-space: pre-line;
}
.email-preview-status {
    margin-left: auto;
    font-size: 0.75rem;
    font-weight: 500;
    color: var(--ink-3);
    padding: 2px 7px;
    border-radius: 999px;
    background: var(--bg-soft);
}
.email-preview-box.active-mail .email-preview-status {
    background: var(--brand-soft);
    color: var(--brand-700);
}
.email-preview-card {
    border: 1px solid var(--line);
    border-radius: var(--r-md);
    overflow: hidden;
    background: #ffffff;
    opacity: 0.65;
    transition: opacity 0.2s ease, border-color 0.2s ease;
}
.email-preview-box.active-mail .email-preview-card {
    opacity: 1;
    border-color: var(--brand);
}
.email-header-bar {
    background: #f8fafc;
    border-bottom: 1px solid #e2e8f0;
    padding: 10px 14px;
    font-size: 0.82rem;
    color: #475569;
    display: flex;
    gap: 8px;
    align-items: center;
}
.email-dot {
    width: 10px;
    height: 10px;
    border-radius: 50%;
    background: #cbd5e1;
    flex-shrink: 0;
}
.email-meta-info {
    line-height: 1.4;
    word-break: break-word;
}
.email-rendered-body {
    padding: 16px;
    font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
    color: #1e293b;
}
.email-pill-tag {
    display: inline-block;
    padding: 3px 8px;
    border-radius: 4px;
    background: #ecfdf5;
    color: #047857;
    font-size: 0.72rem;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: 0.04em;
    margin-bottom: 10px;
}
.email-heading {
    margin: 0 0 10px 0;
    font-size: 1.1rem;
    color: #0f172a;
    font-weight: 700;
    word-break: break-word;
}
.email-text {
    font-size: 0.88rem;
    line-height: 1.55;
    color: #334155;
    white-space: pre-line;
    word-break: break-word;
    margin-bottom: 16px;
}
.email-footer-note {
    border-top: 1px solid #f1f5f9;
    padding-top: 10px;
    font-size: 0.75rem;
    color: #94a3b8;
    line-height: 1.4;
}

@media (max-width: 1100px) {
    .announce-layout {
        grid-template-columns: minmax(0, 1fr);
    }
    .announce-preview-pane {
        position: static;
    }
}
@media (max-width: 540px) {
    .scope-options {
        grid-template-columns: 1fr;
    }
}
</style>

<script>
document.addEventListener('DOMContentLoaded', function () {
    var subjectInput = document.getElementById('subject');
    var messageInput = document.getElementById('message');
    var sendMailCheck = document.getElementById('send_mail');
    var scopeRadios = document.querySelectorAll('input[name="scope"]');

    var notifTitle = document.getElementById('notifPreviewTitle');
    var notifBody = document.getElementById('notifPreviewBody');
    var audienceBadge = document.getElementById('previewAudienceBadge');
    var emailBox = document.getElementById('emailPreviewBox');
    var emailStatus = document.getElementById('emailStatusBadge');
    var emailSubj = document.getElementById('emailSubjectPreview');
    var emailHead = document.getElementById('emailHeadingPreview');
    var emailMsg = document.getElementById('emailMessagePreview');

    var fallbackTitle = 'Scheduled maintenance this weekend';
    var fallbackMsg = 'Your announcement message will appear here in real time as you type...';

    var scopeLabels = {
        'all': '<i class="fa-solid fa-users"></i> All users',
        'admins': '<i class="fa-solid fa-shield-halved"></i> Admins only',
        'managers': '<i class="fa-solid fa-store"></i> Managers only',
        'users': '<i class="fa-solid fa-futbol"></i> Players only'
    };

    function updatePreview() {
        var s = subjectInput.value.trim();
        var m = messageInput.value.trim();

        var titleText = s !== '' ? s : fallbackTitle;
        var bodyText = m !== '' ? m : fallbackMsg;

        notifTitle.textContent = titleText;
        notifBody.textContent = bodyText;

        emailSubj.textContent = titleText;
        emailHead.textContent = titleText;
        emailMsg.textContent = bodyText;
    }

    function updateScope() {
        var selected = document.querySelector('input[name="scope"]:checked');
        if (selected && audienceBadge) {
            audienceBadge.innerHTML = scopeLabels[selected.value] || '<i class="fa-solid fa-users"></i> All users';
        }
    }

    function currentScope() {
        var selected = document.querySelector('input[name="scope"]:checked');
        return selected ? selected.value : 'all';
    }

    /* Recipient preview: same-file JSON endpoint (?count=1&scope=...) feeds the
       badge next to Send and the confirmation text. The generic message stays in
       place until a response lands, so a click mid-flight still confirms. */
    var sendBtn = document.getElementById('announceSend');
    var countBadge = document.getElementById('recipientCountBadge');
    var countBaseUrl = document.getElementById('announceForm')
        ? (document.getElementById('announceForm').getAttribute('data-count-url') || '')
        : '';

    function updateCount() {
        if (!sendBtn || !countBadge || !countBaseUrl) { return; }
        sendBtn.setAttribute('data-confirm', 'Send this announcement? This cannot be undone.');
        countBadge.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Counting recipients…';
        fetch(countBaseUrl + '?count=1&scope=' + encodeURIComponent(currentScope()), { credentials: 'same-origin' })
            .then(function (res) { return res.json(); })
            .then(function (data) {
                var n = (data && typeof data.count === 'number') ? data.count : 0;
                countBadge.innerHTML = '<i class="fa-solid fa-users"></i> ' + n + ' recipient' + (n === 1 ? '' : 's');
                sendBtn.setAttribute('data-confirm', 'Send this announcement to ' + n + ' user' + (n === 1 ? '' : 's') + '? This cannot be undone.');
            })
            .catch(function () {
                countBadge.innerHTML = '<i class="fa-solid fa-users"></i> Recipient count unavailable';
            });
    }

    function updateMailState() {
        if (!emailBox || !sendMailCheck || !emailStatus) { return; }
        if (sendMailCheck.checked) {
            emailBox.classList.add('active-mail');
            emailStatus.textContent = 'Email dispatch active';
        } else {
            emailBox.classList.remove('active-mail');
            emailStatus.textContent = 'Email disabled';
        }
    }

    subjectInput.addEventListener('input', updatePreview);
    messageInput.addEventListener('input', updatePreview);
    sendMailCheck.addEventListener('change', updateMailState);

    scopeRadios.forEach(function (r) {
        r.addEventListener('change', function () {
            updateScope();
            updateCount();
        });
    });

    updatePreview();
    updateScope();
    updateMailState();
    updateCount();
});
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>