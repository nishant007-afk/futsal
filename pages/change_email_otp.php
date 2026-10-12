<?php
require_once __DIR__ . '/../config/db.php';

if (!is_logged_in()) {
    redirect('pages/login.php');
}

$pending = $_SESSION['pending_email_change'] ?? null;
if (!$pending || !isset($pending['user_id'], $pending['new_email']) || (int)$pending['user_id'] !== (int)$_SESSION['user_id']) {
    redirect('pages/profile.php');
}

$me = current_user();
$errors = [];
$codeSent = false;
$newEmail = $pending['new_email'];

$cooldown = otp_send_cooldown($newEmail, 'email_change');
$resendLeft = max(0, $cooldown);

if ($_SERVER['REQUEST_METHOD'] === 'GET' && $cooldown === 0) {
    $code = issue_otp($newEmail, 'email_change');
    if (send_otp_mail($newEmail, $code, 'email_change')) {
        $codeSent = true;
    } else {
        error_log('OTP email delivery failed for purpose: email_change');
        $codeSent = true;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $otp = preg_replace('/\D/', '', $_POST['otp'] ?? '');

    if (!empty($_POST['resend'])) {
        $cooldown = otp_send_cooldown($newEmail, 'email_change');
        if ($cooldown > 0) {
            set_flash_error(
                'You\'re sending codes too quickly.',
                'Wait ' . format_otp_wait($cooldown) . ' before requesting another code.',
                'Check your inbox for the latest code, or try again shortly.',
                'pages/change_email_otp.php'
            );
            redirect('pages/change_email_otp.php');
        }
        $code = issue_otp($newEmail, 'email_change');
        if (send_otp_mail($newEmail, $code, 'email_change')) {
            set_flash('success', 'A new verification code has been sent to ' . $newEmail . '.');
            redirect('pages/change_email_otp.php');
        } else {
            error_log('OTP email delivery failed for purpose: email_change');
            $codeSent = true;
        }
    } else {
        if ($otp === '') {
            $errors['otp'] = 'Enter the 6-digit verification code from your email.';
        } elseif (verify_otp($newEmail, 'email_change', $otp)) {
            $check = $conn->prepare('SELECT id FROM users WHERE email = ? AND id <> ?');
            $check->bind_param('si', $newEmail, $me['id']);
            $check->execute();
            if ($check->get_result()->fetch_assoc()) {
                unset($_SESSION['pending_email_change']);
                set_flash_error(
                    'That email is already in use.',
                    'Another account is already registered with ' . $newEmail . '.',
                    'Go back and choose a different email address.',
                    'pages/profile.php'
                );
                redirect('pages/profile.php');
            }
            $stmt = $conn->prepare('UPDATE users SET email = ? WHERE id = ?');
            $stmt->bind_param('si', $newEmail, $me['id']);
            $stmt->execute();
            unset($_SESSION['pending_email_change']);
            set_flash('success', 'Your email has been updated to ' . $newEmail . '.');
            redirect('pages/profile.php');
        } else {
            $errors['otp'] = otp_error_message($newEmail, 'email_change', $otp);
        }
    }
}

$page_title = 'Verify Your New Email';
require __DIR__ . '/../includes/header.php';
?>

<div class="form-card lg">
 <div class="form-head">
    <div class="title-back-row">
        <a href="<?php echo base_url('index.php'); ?>" class="page-back-arrow" data-back aria-label="Go back"><i class="fa-solid fa-arrow-left"></i></a>
        <h2>Confirm your new email</h2>
    </div>
 </div>

    <?php if (!empty($errors['general'])): render_inline($errors['general']); endif; ?>

    <?php if ($codeSent): ?>
        <div class="notice mt-8">
            <i class="fa-solid fa-envelope-circle-check"></i>
            <span>Check your inbox (and spam folder). The code expires in 5 minutes.</span>
        </div>
    <?php endif; ?>

    <form method="post" action="" novalidate role="form" class="mt-10">
        <?php echo csrf_field(); ?>
        <div class="form-group<?php echo has_error($errors, 'otp'); ?>">
            <label for="otp">Verification code <span class="req">*</span></label>
            <input type="hidden" name="otp" class="otp-source" required aria-required="true">
            <div class="otp-boxes" role="group" aria-label="Verification code">
                <input class="otp-box" type="tel" id="otp" inputmode="numeric" maxlength="1" pattern="[0-9]*" autocomplete="one-time-code" spellcheck="false" aria-label="First digit">
                <input class="otp-box" type="tel" inputmode="numeric" maxlength="1" pattern="[0-9]*" aria-label="Second digit">
                <input class="otp-box" type="tel" inputmode="numeric" maxlength="1" pattern="[0-9]*" aria-label="Third digit">
                <input class="otp-box" type="tel" inputmode="numeric" maxlength="1" pattern="[0-9]*" aria-label="Fourth digit">
                <input class="otp-box" type="tel" inputmode="numeric" maxlength="1" pattern="[0-9]*" aria-label="Fifth digit">
                <input class="otp-box" type="tel" inputmode="numeric" maxlength="1" pattern="[0-9]*" aria-label="Sixth digit">
            </div>
            <?php field_error($errors, 'otp'); ?>
        </div>
        <button type="submit" class="btn btn-primary btn-block"><i class="fa-solid fa-circle-check"></i> Confirm & change email</button>
    </form>

    <form method="post" action="" id="resendForm" class="mt-10" novalidate>
        <?php echo csrf_field(); ?>
        <input type="hidden" name="resend" value="1">
        <button type="submit" id="resendBtn" class="btn btn-ghost btn-block"
            <?php if ($resendLeft > 0): ?>disabled<?php endif; ?>>
            <i class="fa-solid fa-rotate-right"></i>
            <span id="resendLabel">
                <?php if ($resendLeft > 0): ?>
                    Resend in <span id="resendCountdown"><?php echo $resendLeft; ?></span>s
                <?php else: ?>
                    Resend code
                <?php endif; ?>
            </span>
        </button>
    </form>
    <p class="form-foot"><a href="<?php echo base_url('pages/profile.php'); ?>">Cancel and go back</a></p>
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

    <?php if ($resendLeft > 0): ?>
    var s = <?php echo (int)$resendLeft; ?>;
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