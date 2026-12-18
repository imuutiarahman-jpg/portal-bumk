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
// Default: lokal + domain produksi. Tambahkan host lain lewat env
// APP_ALLOWED_HOSTS=192.168.1.5,domain-lain.example bila diperlukan.
define('APP_ALLOWED_HOSTS', array_values(array_unique(array_filter(array_merge(
    ['localhost', '127.0.0.1', '::1', 'bumkumgostore.com', 'www.bumkumgostore.com'],
    array_map('trim', explode(',', (string) getenv('APP_ALLOWED_HOSTS')))
)))));
// Dipakai bila HTTP_HOST tidak dikenal, agar QR tidak jatuh ke localhost.
define('APP_PUBLIC_HOST', trim((string) getenv('APP_PUBLIC_HOST')) ?: 'bumkumgostore.com');

require_once __DIR__ . '/../includes/functions.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/../includes/auth.php';
