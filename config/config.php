<?php
// ============================================================
// InsureCloud 환경 설정
// 비밀정보(DB 접속정보, JWT_SECRET, STORAGE_KEY)는 이 파일에 두지 마세요.
// config/config.local.php (VCS 제외) 또는 환경변수로 설정합니다.
//   - 설치 마법사(/setup)가 config.local.php를 자동 생성합니다.
//   - 수동 설정 예시는 config/config.local.example.php 참고
// ============================================================

$__localConfig = __DIR__ . '/config.local.php';
if (is_file($__localConfig)) {
    require_once $__localConfig;
}
unset($__localConfig);

/** 환경변수 → 기본값 순으로 상수를 정의 (config.local.php 값이 항상 우선) */
function ic_define(string $name, string $envKey, string|int|bool|null $default = null): void {
    if (defined($name)) return;
    $env = getenv($envKey);
    if ($env !== false && $env !== '') {
        if (is_bool($default)) {
            define($name, filter_var($env, FILTER_VALIDATE_BOOLEAN));
        } elseif (is_int($default)) {
            define($name, (int)$env);
        } else {
            define($name, $env);
        }
        return;
    }
    define($name, $default);
}

// 앱 기본
define('APP_NAME', 'InsureCloud');
define('APP_VERSION', '1.0.0');
ic_define('APP_URL', 'IC_APP_URL', 'https://insurecloud.dothome.co.kr');
ic_define('APP_DEBUG', 'IC_APP_DEBUG', false);

// 데이터베이스
ic_define('DB_HOST', 'IC_DB_HOST', 'localhost');
ic_define('DB_NAME', 'IC_DB_NAME', '');
ic_define('DB_USER', 'IC_DB_USER', '');
ic_define('DB_PASS', 'IC_DB_PASS', '');
ic_define('DB_CHARSET', 'IC_DB_CHARSET', 'utf8mb4');
ic_define('DB_PORT', 'IC_DB_PORT', 3306);

// JWT 보안 (JWT_SECRET은 64자 이상 랜덤 문자열이어야 함)
ic_define('JWT_SECRET', 'IC_JWT_SECRET', '');
define('JWT_ACCESS_EXPIRY', 900);    // 15분 (초)
define('JWT_REFRESH_EXPIRY', 604800); // 7일 (초)

// 파일 업로드
define('UPLOAD_DIR', __DIR__ . '/../uploads/');
define('MAX_FILE_SIZE', 200 * 1024 * 1024); // 200MB
define('MAX_TOTAL_FILE_SIZE', 500 * 1024 * 1024); // 한 번에 최대 500MB
define('ALLOWED_EXTENSIONS', [
    'pdf', 'jpg', 'jpeg', 'png', 'gif', 'heic', 'heif', 'webp',
    'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx',
    'txt', 'csv', 'zip', 'hwp', 'hwpx', 'm4a'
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
    'application/x-hwp', 'application/haansofthwp'
]);

// 보안 설정
define('BCRYPT_COST', 12);
define('MAX_LOGIN_ATTEMPTS', 5);
define('LOCKOUT_DURATION', 1800); // 30분
define('RATE_LIMIT_REQUESTS', 60); // 분당 API 요청 수
define('RATE_LIMIT_LOGIN', 10);    // 분당 로그인 시도
define('RATE_LIMIT_UPLOAD', 30);   // 분당 업로드 수

// 쿠키 보안
define('COOKIE_SECURE', true);     // HTTP만 사용하면 false
define('COOKIE_SAMESITE', 'Strict');
define('COOKIE_DOMAIN', '');

// 스토리지 기본값 (바이트)
define('DEFAULT_QUOTA', 5 * 1024 * 1024 * 1024); // 5GB

// 휴지통 보관 기간 (일)
define('TRASH_RETENTION_DAYS', 30);

// 썸네일 설정
define('THUMBNAIL_WIDTH', 300);
define('THUMBNAIL_HEIGHT', 300);

// 암호화 키 (파일 경로 난독화용, 32자 이상 랜덤 문자열)
ic_define('STORAGE_KEY', 'IC_STORAGE_KEY', '');

// CORS 허용 오리진
define('ALLOWED_ORIGINS', [APP_URL]);

// 타임존
date_default_timezone_set('Asia/Seoul');

// PHP 에러 설정 (운영 환경에서는 화면 출력 금지)
if (APP_DEBUG) {
    error_reporting(E_ALL);
    ini_set('display_errors', 1);
} else {
    error_reporting(0);
    ini_set('display_errors', 0);
}

/** 설치가 완료되었는지 (DB 접속정보 + 비밀키가 모두 설정되었는지) */
function ic_is_configured(): bool {
    return DB_NAME !== '' && DB_USER !== '' && ic_secret_errors() === [];
}

/** 비밀키 설정 오류 목록 (빈 배열이면 정상) */
function ic_secret_errors(): array {
    $errors = [];
    if (strlen(JWT_SECRET) < 32 || str_contains(JWT_SECRET, 'CHANGE_THIS')) {
        $errors[] = 'JWT_SECRET';
    }
    if (strlen(STORAGE_KEY) < 16 || str_contains(STORAGE_KEY, 'CHANGE_THIS')) {
        $errors[] = 'STORAGE_KEY';
    }
    return $errors;
}

/**
 * 비밀키가 비어있거나 예시값이면 요청을 중단한다.
 * 예측 가능한 JWT_SECRET으로 서비스가 동작하면 누구나 토큰을 위조할 수 있다.
 */
function ic_assert_secrets(): void {
    $errors = ic_secret_errors();
    if (!$errors) return;

    error_log('InsureCloud: missing or insecure secrets: ' . implode(', ', $errors));
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'success' => false,
        'message' => '서버 설정이 완료되지 않았습니다. 관리자에게 문의해주세요.',
    ], JSON_UNESCAPED_UNICODE);
    exit;
}
