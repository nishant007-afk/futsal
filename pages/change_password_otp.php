<?php
require_once __DIR__ . '/../config/db.php';

if (!is_logged_in()) {
    redirect('pages/login.php');
}

$pending = $_SESSION['pending_password_change'] ?? null;
if (!$pending || !isset($pending['user_id'], $pending['hash']) || (int)$pending['user_id'] !== (int)$_SESSION['user_id']) {
    redirect('pages/security.php');
}

$me = current_user();
$errors = [];
$codeSent = false;

$cooldown = otp_send_cooldown($me['email'], 'password_change');
$resendLeft = max(0, $cooldown);

if ($_SERVER['REQUEST_METHOD'] === 'GET' && $cooldown === 0) {
    $code = issue_otp($me['email'], 'password_change');
    if (send_otp_mail($me['email'], $code, 'password_change')) {
        $codeSent = true;
    } else {
        error_log('OTP email delivery failed for purpose: password_change');
        $codeSent = true;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    $otp = preg_replace('/\D/', '', $_POST['otp'] ?? '');

    if (!empty($_POST['resend'])) {
        $cooldown = otp_send_cooldown($me['email'], 'password_change');
        if ($cooldown > 0) {
            set_flash_error(
                'You\'re sending codes too quickly.',
                'Wait ' . format_otp_wait($cooldown) . ' before requesting another code.',
                'Check your inbox for the latest code, or try again shortly.',
                'pages/change_password_otp.php'
            );
            redirect('pages/change_password_otp.php');
        }
        $code = issue_otp($me['email'], 'password_change');
        if (send_otp_mail($me['email'], $code, 'password_change')) {
            set_flash('success', 'A new security code has been sent to your email.');
            redirect('pages/change_password_otp.php');
        } else {
            error_log('OTP email delivery failed for purpose: password_change');
            $codeSent = true;
        }
    } else {
        if ($otp === '') {
            $errors['otp'] = 'Enter the 6-digit security code from your email.';
        } elseif (verify_otp($me['email'], 'password_change', $otp)) {
            $stmt = $conn->prepare('UPDATE users SET password = ? WHERE id = ?');
            $stmt->bind_param('si', $pending['hash'], $pending['user_id']);
            $stmt->execute();
            unset($_SESSION['pending_password_change']);
            set_flash('success', 'Your password has been updated.');
            redirect('index.php');
        } else {
            $errors['otp'] = otp_error_message($me['email'], 'password_change', $otp);
        }
    }
}

$page_title = 'Confirm Password Change';
require __DIR__ . '/../includes/header.php';
?>

<div class="form-card lg">
    <div class="form-head">
        <div class="title-back-row">
            <a href="<?php echo base_url('pages/security.php'); ?>" class="page-back-arrow" data-back aria-label="Go back"><i class="fa-solid fa-arrow-left"></i></a>
            <h1>Confirm security code</h1>
        </div>
    </div>

    <?php if (!empty($errors['general'])): render_inline($errors['general']); endif; ?>

    <?php if ($codeSent): ?>
        <div class="notice">
            <i class="fa-solid fa-envelope-circle-check"></i>
            <span>Check your inbox (and spam folder). The code expires in 5 minutes.</span>
        </div>
    <?php endif; ?>

    <form method="post" action="" novalidate role="form">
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
        <button type="submit" class="btn btn-primary btn-block"><i class="fa-solid fa-arrow-right"></i> Confirm &amp; update password</button>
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
    <p class="form-foot"><a href="<?php echo base_url('pages/security.php'); ?>">Start over</a></p>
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
