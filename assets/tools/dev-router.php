<?php
declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$path = is_string($path) ? rawurldecode($path) : '';
$publicPages = ['/', '/index.html', '/regulamin.html', '/przerwa.php', '/search.php', '/premium.php', '/admin.php', '/assets/panel.css'];

if (in_array($path, ['/premium', '/admin'], true)) {
    require dirname(__DIR__, 2) . $path . '.php';
    return true;
}
if (in_array($path, $publicPages, true) || preg_match('~^/assets/(fonts|img)/[a-z0-9_-]+\.(woff2|png)$~iD', $path)) {
    return false;
}

http_response_code(404);
