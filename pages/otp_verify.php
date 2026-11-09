<?php
require_once __DIR__ . '/../config/db.php';

if (is_logged_in()) {
    redirect('index.php');
}

$pending = $_SESSION['pending_2fa_login'] ?? $_SESSION['pending_login'] ?? null;
if (!$pending || empty($pending['email'])) {
    set_flash('info', 'Start by logging in with your password.');
    redirect('pages/login.php');
}

$email = $pending['email'];
$senderEmail = env('MAIL_FROM', 'goalspace.noreply@gmail.com');
$resendCount = (int)($pending['resend_count'] ?? 0);
$cooldown = otp_send_cooldown($email, 'login');
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();
    if (rate_limit_exceeded('otp_ip', 30, 300)) {
        set_flash_error(
            'Too many verification attempts from this location.',
            'We blocked further OTP checks for a few minutes.',
            'Wait a moment, then try again with the newest code.',
            'pages/otp_verify.php'
        );
        redirect('pages/otp_verify.php');
    }
    $resend = !empty($_POST['resend']);

    if ($resend) {
        $cooldown = otp_send_cooldown($email, 'login');
        if ($cooldown > 0) {
            set_flash('info', 'Please wait ' . format_otp_wait($cooldown) . ' before requesting another code. The previous code remains active.');
            redirect('pages/otp_verify.php');
        }
        $otp = issue_otp($email, 'login');
        $sent = send_otp_mail($email, $otp, 'login');
        $newCount = $resendCount + 1;

        // Clear any previous pending 2FA/login session data
        unset($_SESSION['pending_login'], $_SESSION['pending_2fa_login']);
        $_SESSION['pending_2fa_login'] = [
            'user_id' => $pending['user_id'] ?? 0,
            'email' => $email,
            'role' => $pending['role'] ?? 'player',
            'sent' => $sent,
            'resend_count' => $newCount,
            'resent_at' => time(),
            'remember_me' => !empty($pending['remember_me']),
        ];

        if ($sent) {
            if ($newCount === 1) {
                set_flash('success', 'A fresh code was sent to ' . $email . '.');
            } elseif ($newCount === 2) {
                set_flash('success', 'Second code dispatched! If you still don\'t see it, search for "' . $senderEmail . '" in your Spam, Junk, or Promotions folder.');
            } else {
                set_flash('success', 'Code #' . ($newCount + 1) . ' dispatched to ' . $email . '. Note that delivery can take up to 30 seconds depending on your email provider.');
            }
        } else {
            set_flash('error', 'We generated a new security code, but email delivery is blocked by the mail server (Brevo/SMTP). Check server configuration.');
        }
        redirect('pages/otp_verify.php');
    } else {
        $code = preg_replace('/\D/', '', $_POST['code'] ?? '');
        if ($code === '') {
            $errors['code'] = 'Enter the 6-digit code from your email.';
        } elseif (verify_otp($email, 'login', $code)) {
            $stmt = $conn->prepare('SELECT id, name, role FROM users WHERE id = ? AND email = ?');
            $stmt->bind_param('is', $pending['user_id'], $email);
            $stmt->execute();
            $user = $stmt->get_result()->fetch_assoc();
            if (!$user) {
                unset($_SESSION['pending_login'], $_SESSION['pending_2fa_login']);
                set_flash_error(
                    'We couldn\'t finish logging you in.',
                    'Your login session expired while verifying the code.',
                    'Log in again and it should only take a minute.',
                    'pages/login.php'
                );
                redirect('pages/login.php');
            }
            $rememberMe = !empty($pending['remember_me']);
            unset($_SESSION['pending_2fa_login'], $_SESSION['pending_login']);
            session_regenerate_id(true);
            $_SESSION['user_id'] = (int)$user['id'];
            if ($rememberMe) {
                $_SESSION['remember_me'] = true;
                unset($_SESSION['last_activity']);
                $isHttpsOtp = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (function_exists('env') && env('APP_SCHEME') === 'https');
                setcookie(session_name(), session_id(), [
                    'expires'  => time() + (30 * 24 * 60 * 60),
                    'path'     => '/',
                    'secure'   => $isHttpsOtp,
                    'httponly' => true,
                    'samesite' => 'Lax',
                ]);
            } else {
                unset($_SESSION['remember_me']);
                $_SESSION['last_activity'] = time();
            }
            // Same rule as the password login: return to the court/date/time
            // the player picked before the 2FA detour, not the homepage.
            consume_return_path();
            if ($user['role'] === 'admin') {
                redirect('admin/dashboard.php');
            } elseif ($user['role'] === 'manager') {
                redirect('manager/dashboard.php');
            } else {
                redirect('index.php');
            }
        } else {
            $errors['code'] = otp_error_message($email, 'login', $code, $senderEmail, $resendCount);
        }
    }
}

$page_title = 'Verification Code';
require __DIR__ . '/../includes/header.php';
?>

<div class="auth-wrap">
<div class="auth-card form-card otp-card">
    <div class="auth-topline">
        <div class="title-back-row">
            <a href="<?php echo base_url('pages/login.php'); ?>" class="page-back-arrow" data-back aria-label="Go back"><i class="fa-solid fa-arrow-left"></i></a>
            <h1>Check your email</h1>
        </div>
        <p class="otp-subtext"><span class="otp-sent-to">We sent a 6-digit code to <strong><?php echo e($email); ?></strong>.</span><br>Enter it below to log in.</p>
    </div>

    <?php if (!empty($errors['general'])): ?>
        <div class="auth-msg auth-error"><i class="fa-solid fa-circle-exclamation"></i> <?php echo e($errors['general']); ?></div>
    <?php endif; ?>

    <form method="post" action="" novalidate id="otpForm">
        <?php echo csrf_field(); ?>
        <div class="form-group<?php echo has_error($errors, 'code'); ?>">
            <label for="code" class="sr-only">6-digit code</label>
            <input type="hidden" name="code" class="otp-source" required aria-required="true">
            <div class="otp-boxes" role="group" aria-label="Login code">
                <input class="otp-box" type="tel" id="code" inputmode="numeric" maxlength="1" pattern="[0-9]*" autocomplete="one-time-code" spellcheck="false" aria-label="First digit">
                <input class="otp-box" type="tel" inputmode="numeric" maxlength="1" pattern="[0-9]*" aria-label="Second digit">
                <input class="otp-box" type="tel" inputmode="numeric" maxlength="1" pattern="[0-9]*" aria-label="Third digit">
                <input class="otp-box" type="tel" inputmode="numeric" maxlength="1" pattern="[0-9]*" aria-label="Fourth digit">
                <input class="otp-box" type="tel" inputmode="numeric" maxlength="1" pattern="[0-9]*" aria-label="Fifth digit">
                <input class="otp-box" type="tel" inputmode="numeric" maxlength="1" pattern="[0-9]*" aria-label="Sixth digit">
            </div>
            <?php field_error($errors, 'code'); ?>
        </div>
        <button type="submit" class="btn btn-primary btn-block"><i class="fa-solid fa-arrow-right"></i> Verify code</button>
    </form>

    <div class="otp-resend">
        <form method="post" action="" id="resendForm" novalidate>
            <?php echo csrf_field(); ?>
            <input type="hidden" name="resend" value="1">
            <p class="otp-resend-row">
                <span class="muted text-sm">Didn't receive the code?</span>
                <button type="submit" id="resendBtn" class="btn btn-ghost otp-resend-btn" <?php echo $cooldown > 0 ? 'data-cooldown="' . (int)$cooldown . '" disabled' : ''; ?>>
                    <i class="fa-solid fa-rotate-right"></i>
                    <span id="resendBtnText"><?php echo $cooldown > 0 ? 'Resend in ' . (int)$cooldown . 's' : 'Resend code'; ?></span>
                </button>
            </p>
            <p class="otp-hint text-xs">Check your spam or junk folder. The code expires in 5 minutes.</p>
        </form>
        <p class="auth-foot"><a href="<?php echo base_url('pages/login.php'); ?>">Use a different email</a></p>
    </div>
</div>
</div>

<script>
(function() {
    var btn = document.getElementById('resendBtn');
    var text = document.getElementById('resendBtnText');
    var form = document.getElementById('resendForm');
    if (!btn || !text) return;

    if (form) {
        form.addEventListener('submit', function() {
            if (btn.disabled) return;
            btn.disabled = true;
            btn.style.opacity = '0.75';
            btn.style.cursor = 'wait';
            var icon = btn.querySelector('i');
            if (icon) {
                icon.className = 'fa-solid fa-circle-notch fa-spin';
            }
            text.textContent = 'Sending code...';
        });
    }

    var cd = parseInt(btn.getAttribute('data-cooldown') || '0', 10);
    if (cd > 0) {
        btn.disabled = true;
        btn.style.opacity = '0.65';
        btn.style.cursor = 'not-allowed';
        var timer = setInterval(function() {
            cd--;
            if (cd <= 0) {
                clearInterval(timer);
                btn.disabled = false;
                btn.style.opacity = '';
                btn.style.cursor = '';
                text.textContent = 'Resend code';
                btn.removeAttribute('data-cooldown');
            } else {
                text.textContent = 'Resend in ' + cd + 's';
            }
        }, 1000);
    }
})();
</script>

<?php require __DIR__ . '/../includes/footer.php'; ?>
