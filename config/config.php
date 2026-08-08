<?php
// ============================================================
// InsureCloud 환경 설정
// 아래 값들을 닷홈 제어판 정보에 맞게 수정하세요
// ============================================================

// 앱 기본
define('APP_NAME', 'InsureCloud');
define('APP_VERSION', '1.0.0');
define('APP_URL', 'https://insurecloud.dothome.co.kr'); // 실제 도메인으로 변경
define('APP_DEBUG', true);  // ← 오류 확인 후 false로 변경

// 데이터베이스 (닷홈 MySQL 정보)
define('DB_HOST', 'localhost');
define('DB_NAME', 'insurecloud');     // 닷홈 DB명으로 변경
define('DB_USER', 'insurecloud');     // 닷홈 DB 사용자명으로 변경
define('DB_PASS', 'bag65!65'); // 닷홈 DB 비밀번호로 변경
define('DB_CHARSET', 'utf8mb4');
define('DB_PORT', 3306);

// JWT 보안
// 아래 값을 반드시 긴 랜덤 문자열로 변경하세요 (최소 64자)
define('JWT_SECRET', 'CHANGE_THIS_TO_A_VERY_LONG_RANDOM_STRING_AT_LEAST_64_CHARS_LONG!!');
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

// 암호화 키 (파일 경로 난독화용)
define('STORAGE_KEY', 'CHANGE_THIS_TOO_ANOTHER_RANDOM_STRING_32_CHARS');

// CORS 허용 오리진
define('ALLOWED_ORIGINS', [APP_URL]);

// 타임존
date_default_timezone_set('Asia/Seoul');

// PHP 에러 설정
if (APP_DEBUG) {
    error_reporting(E_ALL);
    ini_set('display_errors', 1);
} else {
    error_reporting(0);
    ini_set('display_errors', 0);
}
