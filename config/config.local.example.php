<?php
// ============================================================
// config.local.php 예시 파일
// 이 파일을 config/config.local.php 로 복사한 뒤 값을 채우세요.
// config.local.php 는 절대 Git에 커밋하지 마세요 (.gitignore 처리됨).
// 파일 권한은 600 권장.
//
// 비밀키 생성 예시:
//   php -r "echo bin2hex(random_bytes(32));"
// ============================================================

define('APP_URL', 'https://yourdomain.dothome.co.kr'); // 트레일링 슬래시 없이
define('APP_DEBUG', false);                            // 운영 환경은 반드시 false

define('DB_HOST', 'localhost');
define('DB_NAME', '닷홈_DB명');
define('DB_USER', '닷홈_DB사용자');
define('DB_PASS', '닷홈_DB비밀번호');

define('JWT_SECRET', '64자_이상_랜덤_16진수_문자열');
define('STORAGE_KEY', '32자_이상_랜덤_16진수_문자열');
