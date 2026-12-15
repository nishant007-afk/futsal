<?php

if (!function_exists('env')) {
    require_once __DIR__ . '/env.php';
}

define('MAIL_FROM', env('MAIL_FROM', 'goalspace.noreply@gmail.com'));
define('MAIL_FROM_NAME', env('MAIL_FROM_NAME', 'GoalSpace'));

define('SMTP_HOST', env('SMTP_HOST', 'smtp.gmail.com'));
define('SMTP_PORT', (int)env('SMTP_PORT', '465'));
define('SMTP_USER', env('SMTP_USER', ''));
define('SMTP_PASS', (string)env('SMTP_PASS', ''));

function mail_configured(): bool
{
    return SMTP_USER !== '' && SMTP_USER !== 'your-email@gmail.com' && SMTP_USER !== 'your-smtp-username' && SMTP_PASS !== '';
}

function send_mail(string $to, string $subject, string $body, bool $html = false): bool
{
    if (!mail_configured()) {
        error_log('send_mail: Mail is not configured (SMTP_USER or SMTP_PASS missing/placeholder)');
        return false;
    }

    $isSsl = (SMTP_PORT === 465) || (strpos(SMTP_HOST, 'ssl://') === 0);
    $transport = $isSsl ? 'ssl://' : 'tcp://';
    $cleanHost = preg_replace('#^(ssl|tls|tcp)://#', '', SMTP_HOST);

    $conn = @stream_socket_client(
        $transport . $cleanHost . ':' . SMTP_PORT,
        $errno,
        $errstr,
        15
    );
    if (!$conn) {
        error_log("send_mail connect error ($errno): $errstr to $transport$cleanHost:" . SMTP_PORT);
        return false;
    }
    stream_set_timeout($conn, 15);

    $read = function () use ($conn) {
        $line = '';
        while ($line === '' || substr($line, 3, 1) !== ' ') {
            $chunk = fgets($conn);
            if ($chunk === false) {
                break;
            }
            $line = $chunk;
        }
        return $line;
    };
    $cmd = function ($command) use ($conn) {
        fwrite($conn, $command . "\r\n");
        return $conn;
    };

    $banner = $read();
    if (strpos($banner, '220') !== 0) {
        error_log('send_mail banner rejected: ' . trim($banner));
        fclose($conn);
        return false;
    }

    $cmd('EHLO localhost');
    $read();

    if (!$isSsl) {
        $cmd('STARTTLS');
        $tlsResp = $read();
        if (strpos($tlsResp, '220') !== 0) {
            error_log('send_mail STARTTLS rejected: ' . trim($tlsResp));
            fclose($conn);
            return false;
        }
        $crypto = stream_socket_enable_crypto($conn, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
        if (!$crypto) {
            error_log('send_mail TLS encryption failed');
            fclose($conn);
            return false;
        }
        $cmd('EHLO localhost');
        $read();
    }

    $cmd('AUTH LOGIN');
    $read();
    $cmd(base64_encode(SMTP_USER));
    $read();
    $cmd(base64_encode(SMTP_PASS));
    $auth = $read();
    if (strpos($auth, '235') !== 0) {
        error_log('send_mail AUTH rejected: ' . trim($auth));
        fclose($conn);
        return false;
    }

    $cmd('MAIL FROM:<' . MAIL_FROM . '>');
    $fromResp = $read();
    if (strpos($fromResp, '250') !== 0) {
        error_log('send_mail MAIL FROM rejected: ' . trim($fromResp));
        fclose($conn);
        return false;
    }

    $cmd('RCPT TO:<' . $to . '>');
    $rcptResp = $read();
    if (strpos($rcptResp, '250') !== 0 && strpos($rcptResp, '251') !== 0) {
        error_log('send_mail RCPT TO rejected for ' . $to . ': ' . trim($rcptResp));
        fclose($conn);
        return false;
    }

    $cmd('DATA');
    $dataResp = $read();
    if (strpos($dataResp, '354') !== 0) {
        error_log('send_mail DATA command rejected: ' . trim($dataResp));
        fclose($conn);
        return false;
    }

    $subjectEncoded = function_exists('mb_encode_mimeheader')
        ? mb_encode_mimeheader($subject, 'UTF-8')
        : '=?UTF-8?B?' . base64_encode($subject) . '?=';

    if ($html) {
        // multipart/alternative: derived plain-text part + HTML part.
        // No CID embedding: templates reference the hosted logo URL, so
        // previews, forwards, and Outlook keep a working image.
        $plain = html_entity_decode(strip_tags(preg_replace('/<br\s*\/?>/i', "\n", $body)), ENT_QUOTES, 'UTF-8');
        $plain = preg_replace("/\n{3,}/", "\n\n", trim($plain)) ?? $plain;
        $plain = wordwrap($plain, 72, "\n", true);

        $boundary = '----=_Part_' . bin2hex(random_bytes(16));
        $headers = 'From: ' . MAIL_FROM_NAME . ' <' . MAIL_FROM . '>' . "\r\n";
        $headers .= 'To: <' . $to . '>' . "\r\n";
        $headers .= 'Subject: ' . $subjectEncoded . "\r\n";
        $headers .= 'MIME-Version: 1.0' . "\r\n";
        $headers .= 'Content-Type: multipart/alternative; boundary="' . $boundary . '"' . "\r\n";

        $msgBody = '--' . $boundary . "\r\n";
        $msgBody .= 'Content-Type: text/plain; charset=UTF-8' . "\r\n";
        $msgBody .= 'Content-Transfer-Encoding: base64' . "\r\n\r\n";
        $msgBody .= chunk_split(base64_encode($plain)) . "\r\n";

        $msgBody .= '--' . $boundary . "\r\n";
        $msgBody .= 'Content-Type: text/html; charset=UTF-8' . "\r\n";
        $msgBody .= 'Content-Transfer-Encoding: base64' . "\r\n\r\n";
        $msgBody .= chunk_split(base64_encode($body)) . "\r\n";

        $msgBody .= '--' . $boundary . '--';
        $message = $headers . "\r\n" . $msgBody;
    } else {
        $contentType = $html ? 'text/html' : 'text/plain';
        $headers = 'From: ' . MAIL_FROM_NAME . ' <' . MAIL_FROM . '>' . "\r\n";
        $headers .= 'To: <' . $to . '>' . "\r\n";
        $headers .= 'Subject: ' . $subjectEncoded . "\r\n";
        $headers .= 'MIME-Version: 1.0' . "\r\n";
        $headers .= 'Content-Type: ' . $contentType . '; charset=UTF-8' . "\r\n";
        $headers .= 'Content-Transfer-Encoding: 8bit' . "\r\n";
        $message = $headers . "\r\n" . $body;
    }

    $message = str_replace("\r\n.", "\r\n..", $message);

    $cmd($message);
    $cmd('.');
    $done = $read();
    fclose($conn);

    return strpos($done, '250') === 0;
}
