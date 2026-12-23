<?php
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

$host = getenv('FTP_HOST') ?: 'ftpupload.net';
$user = getenv('FTP_USER') ?: '';
$pass = getenv('FTP_PASS') ?: '';
if ($user === '' || $pass === '') {
    fwrite(STDERR, "Missing FTP credentials. Set FTP_USER and FTP_PASS.\n");
    exit(1);
}

$ftp = ftp_connect($host, 21, 30);
if (!$ftp || !ftp_login($ftp, $user, $pass)) {
    fwrite(STDERR, "FTP login failed\n");
    exit(1);
}
ftp_pasv($ftp, true);

$action = $argv[1] ?? '';
$target = $argv[2] ?? '';

if ($action === 'delete') {
    $remote = 'htdocs/' . $target;
    if (@ftp_delete($ftp, $remote)) {
        echo "Deleted remote $remote\n";
    } else {
        echo "Failed or file didn't exist: $remote\n";
    }
} else {
    $local = $action;
    $remote = 'htdocs/' . $local;
    if (ftp_put($ftp, $remote, $local, FTP_BINARY)) {
        echo "Uploaded $local to $remote successfully\n";
    } else {
        echo "Failed to upload $local\n";
    }
}
ftp_close($ftp);
