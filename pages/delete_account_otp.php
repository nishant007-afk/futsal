<?php
require_once __DIR__ . '/../config/db.php';

if (!is_logged_in()) {
    redirect('login');
}

$pending = $_SESSION['pending_account_delete'] ?? null;
if (!$pending || !isset($pending['user_id'], $pending['email']) || (int)$pending['user_id'] !== (int)$_SESSION['user_id']) {
    redirect('security');
}

$me = current_user();

if ($me && $me['role'] === 'admin') {
    $adminCount = (int)($conn->query('SELECT COUNT(*) AS c FROM users WHERE role = "admin"')->fetch_assoc()['c'] ?? 0);
    if ($adminCount <= 1) {
        unset($_SESSION['pending_account_delete']);
        set_flash_error(
            'Cannot delete account.',
            'You are the only administrator on the platform.',
            'Promote another user to admin first before deleting your account.',
            'security'
        );
        redirect('security');
    }
}

$futureBk = $conn->prepare('SELECT COUNT(*) AS c FROM bookings WHERE user_id = ? AND status = "confirmed" AND booking_date >= CURDATE()');
$futureBk->bind_param('i', $me['id']);
$futureBk->execute();
$hasFuture = (int)($futureBk->get_result()->fetch_assoc()['c'] ?? 0) > 0;
$futureBk->close();

if ($hasFuture) {
    unset($_SESSION['pending_account_delete']);
    set_flash_error(
        'Cannot delete account.',
        'You have active upcoming court bookings.',
        'Please cancel or complete your upcoming bookings before deleting your account.',
        'my-bookings'
    );
    redirect('my-bookings');
}

$errors = [];
$codeSent = false;
$email = $pending['email'];

$cooldown = otp_send_cooldown($email, 'delete_account');

if ($_SERVER['REQUEST_METHOD'] === 'GET' && $cooldown === 0) {
    $code = issue_otp($email, 'delete_account');
    if (send_otp_mail($email, $code, 'delete_account')) {
        $codeSent = true;
    } else {
        error_log('OTP email delivery failed for purpose: delete_account');
        $codeSent = true;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $otp = preg_replace('/\D/', '', $_POST['otp'] ?? '');

    if (!empty($_POST['resend'])) {
        $cooldown = otp_send_cooldown($email, 'delete_account');
        if ($cooldown > 0) {
            set_flash_error(
                'You\'re sending codes too quickly.',
                'Wait ' . format_otp_wait($cooldown) . ' before requesting another code.',
                'Check your inbox for the latest code, or try again shortly.',
                'delete-account-otp'
            );
            redirect('delete-account-otp');
        }
        $code = issue_otp($email, 'delete_account');
        if (send_otp_mail($email, $code, 'delete_account')) {
            set_flash('success', 'A new security code has been sent to your email.');
            redirect('delete-account-otp');
        } else {
            error_log('OTP email delivery failed for purpose: delete_account');
            $codeSent = true;
        }
    } else {
        if ($otp === '') {
            $errors['otp'] = 'Enter the 6-digit security code from your email.';
        } elseif (verify_otp($email, 'delete_account', $otp)) {
            if (delete_user_account((int)$me['id'], $email)) {
                session_unset();
                session_destroy();
                session_start();
                set_flash('success', 'Your account has been deleted. We\'re sorry to see you go.');
                redirect('/');
            }
            set_flash_error(
                'We couldn\'t delete your account.',
                'The server hit an error while removing your data.',
                'Please try again in a moment.',
                'security'
            );
            redirect('security');
        } else {
            $errors['otp'] = otp_error_message($email, 'delete_account', $otp);
        }
    }
}

$page_title = 'Confirm Account Deletion';
require __DIR__ . '/../includes/header.php';
?>

<div class="auth-wrap">
<div class="auth-card form-card otp-card">
 <div class="auth-topline">
    <div class="title-back-row">
        <a href="<?php echo base_url('security'); ?>" class="page-back-arrow" data-back aria-label="Go back"><i class="fa-solid fa-arrow-left"></i></a>
        <h1>Confirm account deletion</h1>
    </div>
 </div>

    <div class="notice notice-danger mt-8">
        <i class="fa-solid fa-triangle-exclamation"></i>
        <span><strong>This is permanent.</strong> Your account, bookings, reviews and saved courts will be removed. This can't be undone.</span>
    </div>

    <?php if (!empty($errors['general'])): render_inline($errors['general']); endif; ?>

    <form method="post" action="" novalidate role="form" class="mt-10" id="deleteAccountOtpForm">
        <?php echo csrf_field(); ?>
        <div class="form-group<?php echo has_error($errors, 'otp'); ?>">
            <label for="otp">Security code <span class="req">*</span></label>
            <input type="hidden" name="otp" class="otp-source" required aria-required="true">
            <div class="otp-boxes" role="group" aria-label="Security code">
                <input class="otp-box" type="tel" id="otp" inputmode="numeric" maxlength="1" pattern="[0-9]*" autocomplete="one-time-code" spellcheck="false" aria-label="First digit">
                <input class="otp-box" type="tel" inputmode="numeric" maxlength="1" pattern="[0-9]*" aria-label="Second digit">
                <input class="otp-box" type="tel" inputmode="numeric" maxlength="1" pattern="[0-9]*" aria-label="Third digit">
                <input class="otp-box" type="tel" inputmode="numeric" maxlength="1" pattern="[0-9]*" aria-label="Fourth digit">
                <input class="otp-box" type="tel" inputmode="numeric" maxlength="1" pattern="[0-9]*" aria-label="Fifth digit">
                <input class="otp-box" type="tel" inputmode="numeric" maxlength="1" pattern="[0-9]*" aria-label="Sixth digit">
            </div>
            <?php field_error($errors, 'otp'); ?>
        </div>

        <div class="otp-sub-actions">
            <a href="<?php echo base_url('security'); ?>" class="otp-cancel-link">Cancel and keep my account</a>
            <button type="submit" form="resendForm" id="resendBtn" class="btn-resend-link"
                <?php if ($cooldown > 0): ?>disabled<?php endif; ?>>
                <i class="fa-solid fa-rotate-right"></i>
                <span id="resendLabel">
                    <?php if ($cooldown > 0): ?>
                        Resend in <span id="resendCountdown"><?php echo $cooldown; ?></span>s
                    <?php else: ?>
                        Resend code
                    <?php endif; ?>
                </span>
            </button>
        </div>

        <button type="submit" class="btn btn-danger btn-block"><i class="fa-solid fa-trash-can"></i> Permanently delete my account</button>
    </form>

    <form method="post" action="" id="resendForm" style="display:none;" novalidate>
        <?php echo csrf_field(); ?>
        <input type="hidden" name="resend" value="1">
    </form>
</div>
</div>

<script>
(function(){
    var form = document.getElementById('resendForm');
    var btn = document.getElementById('resendBtn');
    var cd  = document.getElementById('resendCountdown');
    var lbl = document.getElementById('resendLabel');

    if (form && btn) {
        form.addEventListener('submit', function() {
            if (btn.disabled) return;
            btn.disabled = true;
            btn.style.opacity = '0.75';
            btn.style.cursor = 'wait';
            var icon = btn.querySelector('i');
            if (icon) icon.className = 'fa-solid fa-circle-notch fa-spin';
            if (lbl) lbl.textContent = 'Sending code...';
        });
    }

    <?php if ($cooldown > 0): ?>
    var s = <?php echo (int)$cooldown; ?>;
    var t = setInterval(function(){
        s--;
        if (s <= 0) {
            clearInterval(t);
            btn.disabled = false;
            lbl.textContent = 'Resend code';
        } else {
            if (cd) cd.textContent = s;
        }
    }, 1000);
    <?php endif; ?>
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
