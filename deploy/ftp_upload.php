<?php
/**
 * Automated InfinityFree FTP Deployment Script
 *
 * Usage:
 *   php deploy/ftp_upload.php [ftp_username] [ftp_password] [ftp_host] [remote_dir]
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$user = $argv[1] ?? getenv('FTP_USER') ?: 'if0_42568501';
$pass = $argv[2] ?? getenv('FTP_PASS') ?: 'HBX6u7ybjI3';
$host = $argv[3] ?? getenv('FTP_HOST') ?: 'ftpupload.net';
$remoteBase = $argv[4] ?? getenv('FTP_REMOTE_PATH') ?: 'htdocs';

if (empty($user) || empty($pass)) {
    echo "Usage: php deploy/ftp_upload.php <ftp_username> <ftp_password> [ftp_host] [remote_dir]\n";
    exit(1);
}

function getFtpConn(string $host, string $user, string $pass): mixed {
    echo "Connecting to {$host}:21 as {$user}...\n";
    $conn = @ftp_connect($host, 21, 30);
    if (!$conn) {
        throw new RuntimeException("Could not connect to FTP host {$host}");
    }
    if (!@ftp_login($conn, $user, $pass)) {
        @ftp_close($conn);
        throw new RuntimeException("FTP login failed for user {$user}");
    }
    ftp_pasv($conn, true);
    return $conn;
}

$conn = getFtpConn($host, $user, $pass);
$localRoot = dirname(__DIR__);

// Ensure remote directory exists starting from /
function ensureRemoteDir($conn, string $remoteDir): void {
    $parts = explode('/', trim($remoteDir, '/'));
    $path = '';
    foreach ($parts as $part) {
        $path .= ($path === '' ? '' : '/') . $part;
        if (!@ftp_chdir($conn, '/' . $path)) {
            @ftp_mkdir($conn, '/' . $path);
        }
    }
    @ftp_chdir($conn, '/');
}

// Clean stray files that were accidentally uploaded directly to htdocs/ root
$strayFiles = [
    'htdocs/functions.php', 'htdocs/login.php', 'htdocs/register.php', 'htdocs/ground.php',
    'htdocs/my_bookings.php', 'htdocs/favorites.php', 'htdocs/booking_details.php',
    'htdocs/landing_home.php', 'htdocs/settings_account.php', 'htdocs/security.php',
    'htdocs/reset_password.php', 'htdocs/announce.php', 'htdocs/edit_page.php',
    'htdocs/pages.php', 'htdocs/grounds.php', 'htdocs/change_email_otp.php',
    'htdocs/change_password_otp.php', 'htdocs/contact_submit.php', 'htdocs/delete_account_otp.php',
    'htdocs/page.php', 'htdocs/style.css', 'htdocs/header.php', 'htdocs/.reticle.json',
    'htdocs/design.docx', 'htdocs/DESIGN.md', 'htdocs/PRODUCT.md', 'htdocs/prompt.txt'
];
foreach ($strayFiles as $stray) {
    @ftp_delete($conn, '/' . $stray);
}

// Collect local files
$excludeDirs = ['.git', '.impeccable', '.opencode', 'dist', 'futsal_low', 'js(lab1)', '.idea', '.vscode'];
$excludeFiles = ['.env', '.reticle.json', 'prompt.txt', 'design.docx', 'DESIGN.md', 'PRODUCT.md', 'Proposal.docx', 'lab1.pdf'];

function collectFiles(string $dir, string $baseRel = '', array $excludeDirs = [], array $excludeFiles = []): array {
    $files = [];
    $items = scandir($dir);
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') continue;
        if (in_array($item, $excludeDirs, true)) continue;
        $rel = $baseRel ? $baseRel . '/' . $item : $item;
        if (in_array($rel, $excludeFiles, true) || in_array($item, $excludeFiles, true)) continue;

        $full = $dir . '/' . $item;
        if (is_dir($full)) {
            $files = array_merge($files, collectFiles($full, $rel, $excludeDirs, $excludeFiles));
        } else {
            $files[$rel] = $full;
        }
    }
    return $files;
}

$localFiles = collectFiles($localRoot, '', $excludeDirs, $excludeFiles);
$total = count($localFiles);
echo "Scanning and syncing {$total} files to /{$remoteBase}...\n";

$stats = ['uploaded' => 0, 'skipped' => 0, 'failed' => 0];

foreach ($localFiles as $rel => $localPath) {
    $remotePath = '/' . trim($remoteBase, '/') . '/' . $rel;
    $ext = strtolower(pathinfo($rel, PATHINFO_EXTENSION));
    $isText = in_array($ext, ['php', 'html', 'css', 'js', 'txt', 'md', 'sql', 'json', 'htaccess', 'svg', 'xml'], true);
    $mode = $isText ? FTP_ASCII : FTP_BINARY;
    $localSize = filesize($localPath);
    $localMtime = filemtime($localPath);

    // Fast check if remote file exists and is identical
    $remSize = ftp_size($conn, $remotePath);
    $remMtime = ftp_mdtm($conn, $remotePath);

    if ($remSize === $localSize && $remMtime >= ($localMtime - 60)) {
        $stats['skipped']++;
        continue;
    }

    ensureRemoteDir($conn, dirname($remotePath));

    $success = false;
    for ($attempt = 1; $attempt <= 3; $attempt++) {
        if (!@ftp_pwd($conn)) {
            @ftp_close($conn);
            $conn = getFtpConn($host, $user, $pass);
        }

        // Delete before put to ensure clean overwrite on InfinityFree Pure-FTPd
        @ftp_delete($conn, $remotePath);

        echo sprintf("[%3d/%3d] Uploading %-55s (%s KB)... ", $stats['uploaded'] + $stats['failed'] + 1, $total, $rel, number_format($localSize / 1024, 1));

        if (@ftp_put($conn, $remotePath, $localPath, $mode)) {
            echo "OK\n";
            $success = true;
            $stats['uploaded']++;
            break;
        }

        echo "RETRY ({$attempt})\n";
        sleep(1);
        @ftp_close($conn);
        $conn = getFtpConn($host, $user, $pass);
    }

    if (!$success) {
        echo "FAILED\n";
        $stats['failed']++;
    }
}

@ftp_close($conn);

echo "\n--- Deployment Summary ---\n";
echo "Uploaded : {$stats['uploaded']}\n";
echo "Skipped  : {$stats['skipped']} (already up to date)\n";
echo "Failed   : {$stats['failed']}\n";
echo "Done!\n";
