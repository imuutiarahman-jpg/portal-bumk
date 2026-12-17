<?php
/**
 * Bootstrap aplikasi. Di-include oleh semua halaman.
 */
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

date_default_timezone_set('Asia/Makassar');

define('BASE_URL', '/portal-bumk');
define('APP_NAME', 'Portal BUMK UMGO');

// Host yang diizinkan membangun URL absolut (mis. QR meja).
// Set lewat environment: APP_ALLOWED_HOSTS=192.168.1.5,daqam.umgo.ac.id
// dan/atau APP_PUBLIC_HOST=daqam.umgo.ac.id untuk memaksa host tertentu.
define('APP_ALLOWED_HOSTS', array_values(array_filter(array_map(
    'trim', explode(',', (string) getenv('APP_ALLOWED_HOSTS'))
))));
define('APP_PUBLIC_HOST', trim((string) getenv('APP_PUBLIC_HOST')));

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/../includes/auth.php';
