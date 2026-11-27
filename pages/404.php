<?php
require_once __DIR__ . '/../config/db.php';
http_error_page(404, 'Page Not Found', 'We couldn\'t find the page you were looking for.');