<?php
/**
 * Security - CSRF, Rate Limiting, 입력검증, 개인정보 마스킹
 */
class Security {

    // ─── Rate Limiting ────────────────────────────────────────────
    public static function rateLimit(string $action, int $limit = RATE_LIMIT_REQUESTS, int $window = 60): void {
        try {
            $ip  = self::getIp();
            $key = md5($ip . '|' . $action);

            $row = Database::fetch(
                'SELECT id, requests, window_start FROM rate_limits WHERE identifier=? AND action=?',
                [$key, $action]
            );

            $now    = date('Y-m-d H:i:s');
            $cutoff = date('Y-m-d H:i:s', time() - $window);

            if (!$row || $row['window_start'] < $cutoff) {
                Database::query(
                    'INSERT INTO rate_limits (identifier, action, requests, window_start)
                     VALUES (?,?,1,?)
                     ON DUPLICATE KEY UPDATE requests=1, window_start=?',
                    [$key, $action, $now, $now]
                );
            } else {
                if ($row['requests'] >= $limit) {
                    Response::tooManyRequests();
                }
                Database::query(
                    'UPDATE rate_limits SET requests=requests+1 WHERE id=?',
                    [$row['id']]
                );
            }
        } catch (RuntimeException $e) {
            // DB 연결 실패 시 레이트리밋 건너뜀 (503이 아닌 서비스 유지)
            throw $e; // DB 오류는 상위로 전파하여 500 반환
        } catch (\PDOException $e) {
            // rate_limits 테이블 오류는 무시 (서비스 중단 방지)
        }
    }

    // ─── CSRF ─────────────────────────────────────────────────────
    public static function generateCsrfToken(): string {
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token']  = bin2hex(random_bytes(32));
            $_SESSION['csrf_expiry'] = time() + 3600;
        }
        return $_SESSION['csrf_token'];
    }

    public static function verifyCsrf(): void {
        $token = $_SERVER['HTTP_X_CSRF_TOKEN']
              ?? $_POST['_csrf']
              ?? '';

        if (empty($_SESSION['csrf_token']) ||
            empty($token) ||
            !hash_equals($_SESSION['csrf_token'], $token) ||
            (isset($_SESSION['csrf_expiry']) && $_SESSION['csrf_expiry'] < time())) {
            Response::error('CSRF 토큰이 유효하지 않습니다.', 403);
        }
    }

    // ─── 입력 검증 ────────────────────────────────────────────────
    public static function sanitizeString(string $input, int $maxLen = 255): string {
        $clean = trim($input);
        $clean = strip_tags($clean);
        $clean = htmlspecialchars($clean, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        return mb_substr($clean, 0, $maxLen, 'UTF-8');
    }

    // 유효한 #RRGGBB 값만 통과, 아니면 기본값
    public static function hexColor(mixed $value, string $fallback): string {
        return (is_string($value) && preg_match('/^#[0-9A-Fa-f]{6}$/', $value)) ? $value : $fallback;
    }

    public static function validateEmail(string $email): bool {
        return (bool) filter_var($email, FILTER_VALIDATE_EMAIL) && strlen($email) <= 255;
    }

    public static function validatePassword(string $password): array {
        $errors = [];
        if (strlen($password) < 8)  $errors[] = '비밀번호는 8자 이상이어야 합니다.';
        if (!preg_match('/[A-Za-z]/', $password)) $errors[] = '영문자를 포함해야 합니다.';
        if (!preg_match('/[0-9]/',    $password)) $errors[] = '숫자를 포함해야 합니다.';
        if (strlen($password) > 128) $errors[] = '비밀번호는 128자 이하여야 합니다.';
        return $errors;
    }

    public static function validateFileName(string $name): bool {
        if (strlen($name) === 0 || strlen($name) > 255) return false;
        // 경로 탐색 방지
        if (strpos($name, '..') !== false) return false;
        if (strpos($name, '/') !== false || strpos($name, '\\') !== false) return false;
        // 예약어 방지
        if (preg_match('/^(CON|PRN|AUX|NUL|COM[0-9]|LPT[0-9])$/i', $name)) return false;
        return true;
    }

    // ─── 파일 보안 ────────────────────────────────────────────────
    public static function validateFileUpload(array $file): void {
        if ($file['error'] !== UPLOAD_ERR_OK) {
            $errors = [
                UPLOAD_ERR_INI_SIZE   => '파일이 너무 큽니다.',
                UPLOAD_ERR_FORM_SIZE  => '파일이 너무 큽니다.',
                UPLOAD_ERR_PARTIAL    => '파일 업로드가 완료되지 않았습니다.',
                UPLOAD_ERR_NO_FILE    => '파일이 선택되지 않았습니다.',
                UPLOAD_ERR_NO_TMP_DIR => '임시 디렉토리 오류.',
                UPLOAD_ERR_CANT_WRITE => '파일 저장에 실패했습니다.',
            ];
            Response::error($errors[$file['error']] ?? '업로드 오류가 발생했습니다.');
        }

        if ($file['size'] > MAX_FILE_SIZE) {
            Response::error('파일 크기가 제한(' . self::formatBytes(MAX_FILE_SIZE) . ')을 초과합니다.');
        }

        // 확장자 검사
        $ext = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
        if (!in_array($ext, ALLOWED_EXTENSIONS, true)) {
            Response::error('허용되지 않는 파일 형식입니다: .' . $ext);
        }

        // MIME 타입 검사 (실제 파일 내용 기반)
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mime  = finfo_file($finfo, $file['tmp_name']);
        finfo_close($finfo);

        if (!in_array($mime, ALLOWED_MIME_TYPES, true) && !self::isMimeAllowedForExtension($ext, $mime)) {
            Response::error('파일 내용이 허용된 형식과 일치하지 않습니다.');
        }

        // PHP/실행 파일 검사
        if ($ext === 'php' || $ext === 'phtml' || $ext === 'php3' || $ext === 'sh') {
            Response::error('실행 파일은 업로드할 수 없습니다.');
        }

        // 악성 코드 기본 검사 (PHP 코드 포함 여부)
        $content = file_get_contents($file['tmp_name'], false, null, 0, 512);
        if (stripos($content, '<?php') !== false || stripos($content, '<script') !== false) {
            Response::error('허용되지 않는 파일 내용이 감지되었습니다.');
        }
    }

    // ─── 개인정보 마스킹 ──────────────────────────────────────────
    // 주민등록번호: 900101-1234567 → 900101-1******
    public static function maskRRN(string $text): string {
        return preg_replace(
            '/(\d{6})-([\d]{1})\d{6}/',
            '$1-$2******',
            $text
        );
    }

    // 전화번호: 010-1234-5678 → 010-1234-****
    public static function maskPhone(string $text): string {
        return preg_replace(
            '/(\d{3,4})[-.\s]?(\d{3,4})[-.\s]?(\d{4})/',
            '$1-$2-****',
            $text
        );
    }

    // 이메일: test@example.com → te**@example.com
    public static function maskEmail(string $email): string {
        [$local, $domain] = explode('@', $email) + ['', ''];
        $len    = mb_strlen($local);
        $masked = mb_substr($local, 0, max(2, intval($len / 2))) . str_repeat('*', max(2, $len - intval($len / 2)));
        return $masked . '@' . $domain;
    }

    // ─── 유틸리티 ─────────────────────────────────────────────────
    public static function getIp(): string {
        $candidates = [
            'HTTP_CF_CONNECTING_IP',
            'HTTP_X_FORWARDED_FOR',
            'HTTP_X_REAL_IP',
            'REMOTE_ADDR',
        ];
        foreach ($candidates as $key) {
            if (!empty($_SERVER[$key])) {
                $ip = trim(explode(',', $_SERVER[$key])[0]);
                if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
            }
        }
        return '0.0.0.0';
    }

    public static function formatBytes(int $bytes): string {
        if ($bytes >= 1073741824) return round($bytes / 1073741824, 1) . 'GB';
        if ($bytes >= 1048576)    return round($bytes / 1048576, 1) . 'MB';
        if ($bytes >= 1024)       return round($bytes / 1024, 1) . 'KB';
        return $bytes . 'B';
    }

    public static function generateUuid(): string {
        $data    = random_bytes(16);
        $data[6] = chr(ord($data[6]) & 0x0f | 0x40);
        $data[8] = chr(ord($data[8]) & 0x3f | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }

    public static function generateToken(int $bytes = 32): string {
        return bin2hex(random_bytes($bytes));
    }

    public static function hashPassword(string $password): string {
        return password_hash($password, PASSWORD_BCRYPT, ['cost' => BCRYPT_COST]);
    }

    public static function verifyPassword(string $password, string $hash): bool {
        return password_verify($password, $hash);
    }

    public static function buildStoragePath(int $userId, string $uuid, string $ext): string {
        // 사용자 ID 기반 분산 저장 (보안 경로)
        $hash  = substr(hash('sha256', (string)$userId . STORAGE_KEY), 0, 8);
        $dir   = UPLOAD_DIR . $userId . '/' . $hash . '/';
        return $dir . $uuid . '.' . $ext;
    }
    private static function isMimeAllowedForExtension(string $ext, string $mime): bool {
        $extra = [
            'xlsx' => [
                'application/zip',
                'application/octet-stream',
                'application/x-zip-compressed',
            ],
            'xls' => [
                'application/octet-stream',
            ],
            'm4a' => [
                'audio/mp4',
                'audio/x-m4a',
                'audio/m4a',
                'application/octet-stream',
            ],
        ];

        return isset($extra[$ext]) && in_array($mime, $extra[$ext], true);
    }

}
