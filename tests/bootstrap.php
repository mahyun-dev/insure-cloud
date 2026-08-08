<?php
/**
 * PHPUnit bootstrap
 *
 * 실제 config/config.php 대신 테스트 전용 상수를 정의한다.
 * (운영 DB 접속정보/시크릿에 의존하지 않고 단위 테스트를 실행하기 위함)
 */

// ─── 앱 기본 ──────────────────────────────────────────────────────
define('APP_NAME', 'InsureCloud');
define('APP_VERSION', 'test');
define('APP_URL', 'https://insurecloud.test');
define('APP_DEBUG', true);

// ─── DB (실제로 접속하지 않음: 접속 시도는 RuntimeException) ──────
define('DB_HOST', '127.0.0.1');
define('DB_NAME', 'insurecloud_test');
define('DB_USER', 'insurecloud_test');
define('DB_PASS', 'insurecloud_test');
define('DB_CHARSET', 'utf8mb4');
define('DB_PORT', 1);

// ─── JWT ─────────────────────────────────────────────────────────
define('JWT_SECRET', 'test-secret-for-unit-tests-only-not-used-in-production-0123456789');
define('JWT_ACCESS_EXPIRY', 900);
define('JWT_REFRESH_EXPIRY', 604800);

// ─── 업로드 ───────────────────────────────────────────────────────
define('UPLOAD_DIR', sys_get_temp_dir() . '/insurecloud-test-uploads/');
define('MAX_FILE_SIZE', 200 * 1024 * 1024);
define('MAX_TOTAL_FILE_SIZE', 500 * 1024 * 1024);
define('ALLOWED_EXTENSIONS', [
    'pdf', 'jpg', 'jpeg', 'png', 'gif', 'heic', 'heif', 'webp',
    'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
    'txt', 'csv', 'zip', 'hwp', 'hwpx', 'm4a',
]);
define('ALLOWED_MIME_TYPES', [
    'application/pdf',
    'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/heic',
    'application/msword',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
    'application/vnd.ms-excel',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
    'application/vnd.ms-powerpoint',
    'application/vnd.openxmlformats-officedocument.presentationml.presentation',
    'text/plain', 'text/csv',
    'audio/mp4', 'audio/x-m4a', 'audio/m4a',
    'application/zip', 'application/x-zip-compressed',
    'application/x-hwp', 'application/haansofthwp',
]);

// ─── 보안 ─────────────────────────────────────────────────────────
define('BCRYPT_COST', 4); // 테스트 속도를 위해 최소값
define('MAX_LOGIN_ATTEMPTS', 5);
define('LOCKOUT_DURATION', 1800);
define('RATE_LIMIT_REQUESTS', 60);
define('RATE_LIMIT_LOGIN', 10);
define('RATE_LIMIT_UPLOAD', 30);

define('COOKIE_SECURE', false);
define('COOKIE_SAMESITE', 'Strict');
define('COOKIE_DOMAIN', '');

define('DEFAULT_QUOTA', 5 * 1024 * 1024 * 1024);
define('TRASH_RETENTION_DAYS', 30);
define('THUMBNAIL_WIDTH', 300);
define('THUMBNAIL_HEIGHT', 300);
define('STORAGE_KEY', 'test-storage-key-32-chars-000000');
define('ALLOWED_ORIGINS', [APP_URL]);

date_default_timezone_set('Asia/Seoul');

// api/bootstrap.php 는 REQUEST_METHOD 를 참조하므로 기본값 지정
$_SERVER['REQUEST_METHOD'] = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$_SERVER['REQUEST_URI']    = $_SERVER['REQUEST_URI'] ?? '/api/';

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/../api/bootstrap.php';
