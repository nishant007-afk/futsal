<?php
/**
 * Dump the app database to a timestamped SQL file.
 * CLI only: php tools/backup_db.php [output_dir]
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only.\n");
}

require __DIR__ . '/../config/env.php';

$host = (string)env('DB_HOST', 'localhost');
$port = (string)env('DB_PORT', '3306');
$user = (string)env('DB_USER', 'root');
$pass = (string)env('DB_PASS', '');
$name = (string)env('DB_NAME', 'futsal_booking');

$outDir = $argv[1] ?? (__DIR__ . '/../backups');
if (!is_dir($outDir) && !mkdir($outDir, 0777, true) && !is_dir($outDir)) {
    fwrite(STDERR, "Could not create output dir: $outDir\n");
    exit(1);
}

$file = rtrim($outDir, '/\\') . DIRECTORY_SEPARATOR . $name . '_' . date('Ymd_His') . '.sql';
$mysqldump = env('MYSQLDUMP_PATH', 'mysqldump');
$cmd = escapeshellarg($mysqldump)
    . ' --host=' . escapeshellarg($host)
    . ' --port=' . escapeshellarg($port)
    . ' --user=' . escapeshellarg($user)
    . ($pass !== '' ? ' --password=' . escapeshellarg($pass) : '')
    . ' --single-transaction --routines --triggers '
    . escapeshellarg($name)
    . ' > ' . escapeshellarg($file);

exec($cmd, $output, $code);
if ($code !== 0 || !is_file($file) || filesize($file) === 0) {
    fwrite(STDERR, "Backup failed (exit $code).\n");
    exit(1);
}

echo "Backup written: $file\n";
