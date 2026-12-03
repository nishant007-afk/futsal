<?php
require_once __DIR__ . '/../config/db.php';

$oauth = $_SESSION['google_oauth'] ?? null;
$state = $_GET['state'] ?? '';
$code = $_GET['code'] ?? '';

$backLogin = 'login';
$backSignup = 'register';

$popup = is_array($oauth) && !empty($oauth['popup']);

$finish = function ($path) use ($popup) {
    if ($popup) {
        echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>GoalSpace</title></head><body><script>(function(){try{var o=window.opener;if(o){o.location.reload();}}catch(e){}window.close();})();</script></body></html>';
        exit;
    }
    redirect($path);
};

if (!$oauth || $state === '' || !hash_equals((string)$oauth['state'], (string)$state)) {
    set_flash_error(
        'Google sign-in session expired.',
        'The sign-in request timed out or was already used.',
        'Please try signing in with Google again.'
    );
    $finish($backLogin);
}

$intent = $oauth['intent'] === 'signup' ? 'signup' : 'login';
$role = in_array($oauth['role'] ?? '', ['user', 'manager'], true) ? $oauth['role'] : 'user';
$back = $intent === 'signup' ? $backSignup : $backLogin;

if (isset($_GET['error'])) {
    set_flash_error(
        'Google sign-in was cancelled.',
        'The sign-in process was cancelled or interrupted.',
        'Please try signing in with Google again whenever you are ready.'
    );
    $finish($back);
}

$clientId = env('GOOGLE_CLIENT_ID');
$clientSecret = env('GOOGLE_CLIENT_SECRET');
$redirectUri = env('GOOGLE_REDIRECT_URI') ?: base_url('auth/google_callback.php');

if (!$clientId || !$clientSecret || !$redirectUri) {
    error_log('Google OAuth is not configured properly in .env');
    set_flash_error(
        'Google sign-in is currently unavailable.',
        'The service is undergoing maintenance.',
        'Please sign in using your email and password instead.'
    );
    $finish($back);
}

$token = [];
$ch = curl_init('https://oauth2.googleapis.com/token');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST           => true,
    CURLOPT_POSTFIELDS     => http_build_query([
        'code'          => $code,
        'client_id'     => $clientId,
        'client_secret' => $clientSecret,
        'redirect_uri'  => $redirectUri,
        'grant_type'    => 'authorization_code',
    ]),
    CURLOPT_TIMEOUT => 20,
]);
$raw = curl_exec($ch);
$curlErr = curl_error($ch);
curl_close($ch);
if ($raw !== false) {
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
        $token = $decoded;
    }
}

if ($curlErr !== '' || empty($token['access_token'])) {
    $errorDesc = $token['error_description'] ?? $token['error'] ?? null;
    $detail = $curlErr !== '' ? ('cURL error: ' . $curlErr) : ($errorDesc ? ('Google returned: ' . $errorDesc) : 'Google did not return an access token.');
    error_log('Google OAuth token error: ' . ($curlErr ?: $raw) . ' | detail: ' . $detail);
    set_flash_error(
        'Unable to connect to Google.',
        'We could not verify your credentials with Google.',
        'Please try signing in again, or use your email and password.'
    );
    $finish($back);
}

$me = [];
$ch = curl_init('https://www.googleapis.com/oauth2/v2/userinfo');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $token['access_token']],
    CURLOPT_TIMEOUT        => 20,
]);
$raw = curl_exec($ch);
curl_close($ch);
if ($raw !== false) {
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
        $me = $decoded;
    }
}

$email = strtolower(trim($me['email'] ?? ''));
$isEmailVerified = !empty($me['verified_email']) || !empty($me['email_verified']);
if (!filter_var($email, FILTER_VALIDATE_EMAIL) || !$isEmailVerified) {
    set_flash_error(
        'Unable to retrieve verified email from Google.',
        'Your Google account email has not been verified by Google.',
        'Please verify your email address with Google or register using a password.'
    );
    $finish($back);
}

$name = trim($me['name'] ?? '');
if ($name === '') {
    $name = explode('@', $email)[0];
}

$stmt = $conn->prepare('SELECT id, name, avatar, password FROM users WHERE email = ?');
$stmt->bind_param('s', $email);
$stmt->execute();
$existing = $stmt->get_result()->fetch_assoc();

if ($existing) {
    $uid = (int)$existing['id'];
    $greeting = $existing['name'];

    // Bring the Google profile picture in as the avatar (only when the
    // account doesn't have one of its own yet).
    if (empty($existing['avatar']) && !empty($me['picture'])) {
        try {
            $avatar = save_google_avatar($me['picture'], $uid);
            if ($avatar !== '') {
                $stmt = $conn->prepare('UPDATE users SET avatar = ? WHERE id = ?');
                $stmt->bind_param('si', $avatar, $uid);
                $stmt->execute();
            }
        } catch (\Throwable $e) {
            error_log('Failed to save Google avatar: ' . $e->getMessage());
        }
    }

    session_regenerate_id(true);
    $_SESSION['user_id'] = $uid;
    $_SESSION['auth_fingerprint'] = hash('sha256', (string)$existing['password']);
    unset($_SESSION['google_oauth']);

    // Back to the court/date/time the player picked before signing in.
    // Popup mode: skip here - the opener (login page) reloads and consumes it.
    if (!$popup) {
        consume_return_path();
    }

    $finish('/');
}

// Brand-new Google account: ask for role + consent on a card before creating it.
$_SESSION['google_pending'] = [
    'name'    => $name,
    'email'   => $email,
    'picture' => $me['picture'] ?? '',
    'role'    => $role,
    'back'    => $back,
    'popup'   => $popup,
];
unset($_SESSION['google_oauth']);

$setupUrl = base_url('google/setup');
if ($popup) {
    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><title>GoalSpace</title></head><body><script>(function(){try{var o=window.opener;if(o){o.location.href=' . json_encode($setupUrl) . ';}}catch(e){}window.close();})();</script></body></html>';
    exit;
}
redirect('google/setup');
