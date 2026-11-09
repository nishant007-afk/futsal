<?php
/**
 * GoalSpace local development router (for PHP CLI built-in server: php -S 0.0.0.0:8080 router.php).
 *
 * Protects server-side secrets, .env files, credentials, and sensitive internal directories
 * from being directly requested or leaked over HTTP, mirroring the production .htaccess rules.
 */

$rawUri = $_SERVER['REQUEST_URI'] ?? '/';
$uri = urldecode(parse_url($rawUri, PHP_URL_PATH) ?: '/');

// 1. Block access to dotfiles (.env, .git, .htaccess, etc.)
if (preg_match('#(^|/)\.#', $uri)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "403 Forbidden: Direct access to environment files and hidden configs is prohibited.\n";
    exit;
}

// 2. Block access to sensitive server-side directories and sensitive files
// (Anchor root directories with ^/ so public subdirectories like /assets/vendor/ are not blocked)
if (preg_match('#^/(config|deploy|tools|database|vendor)(/|$)#i', $uri) ||
    preg_match('#(^|/)(composer\.(json|lock)|.*\.sql|.*\.log|.*\.docx?|prompt\.txt)$#i', $uri)) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "403 Forbidden: Access to server configuration and deployment resources is restricted.\n";
    exit;
}

// 3. Special rewrites (mirrors .htaccess)
if ($uri === '/sitemap.xml') {
    $_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/pages/sitemap.xml.php';
    require __DIR__ . '/pages/sitemap.xml.php';
    exit;
}

// 4. Resolve physical filesystem path
$filePath = __DIR__ . $uri;

if ($uri !== '/' && file_exists($filePath)) {
    // If it's a directory, check for directory index
    if (is_dir($filePath)) {
        if (file_exists($filePath . '/index.php')) {
            $_SERVER['SCRIPT_FILENAME'] = $filePath . '/index.php';
            require $filePath . '/index.php';
            exit;
        }
        http_response_code(403);
        header('Content-Type: text/plain; charset=utf-8');
        echo "403 Forbidden: Directory browsing is prohibited.\n";
        exit;
    }

    // Allow safe static assets and PHP files to be handled by PHP's built-in web server
    $ext = strtolower(pathinfo($filePath, PATHINFO_EXTENSION));
    $allowedStaticExts = [
        'css', 'js', 'mjs', 'png', 'jpg', 'jpeg', 'gif', 'svg', 'webp', 'ico',
        'woff', 'woff2', 'ttf', 'eot', 'mp3', 'wav', 'mp4', 'webm', 'json'
    ];

    if ($ext === 'php' || in_array($ext, $allowedStaticExts, true)) {
        return false; // Built-in server serves static file or executes php
    }

    // Disallow unknown or sensitive file types
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo "403 Forbidden.\n";
    exit;
}

// Fallback to index.php for root or missing routes
if ($uri === '/' && file_exists(__DIR__ . '/index.php')) {
    $_SERVER['SCRIPT_FILENAME'] = __DIR__ . '/index.php';
    require __DIR__ . '/index.php';
    exit;
}

return false;
