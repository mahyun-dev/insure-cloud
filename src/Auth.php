<?php
/**
 * Auth - 인증 처리 (JWT + Refresh Token + 2FA)
 */
class Auth {
    private static ?array $currentUser = null;

    // ─── 인증 필수 미들웨어 ────────────────────────────────────────
    public static function require(): array {
        if (self::$currentUser !== null) return self::$currentUser;

        $token = self::extractBearerToken();
        if (!$token) Response::unauthorized();

        $payload = JWT::decode($token);
        if (!$payload || !isset($payload['sub'])) Response::unauthorized();

        $user = Database::fetch(
            'SELECT id, email, name, role, `rank`, is_active, storage_used, storage_quota, totp_enabled
             FROM users WHERE id=? AND is_active=1',
            [(int)$payload['sub']]
        );

        if (!$user) Response::unauthorized('계정이 비활성화되었거나 존재하지 않습니다.');

        self::$currentUser = $user;
        return $user;
    }

    public static function requireAdmin(): array {
        $user = self::require();
        if ($user['role'] !== 'admin') Response::forbidden('관리자 권한이 필요합니다.');
        return $user;
    }

    // ─── 팀 자료실 관리 권한 (지사장 이상) ─────────────────────────
    public static function canManageTeam(?array $user = null): bool {
        $user = $user ?? self::require();
        if (($user['role'] ?? '') === 'admin') return true;
        return in_array($user['rank'] ?? '', ['지사장', '본부장', '관리자'], true);
    }

    public static function requireTeamManager(): array {
        $user = self::require();
        if (!self::canManageTeam($user)) {
            Response::forbidden('공용 자료실 수정 권한이 없습니다. (지사장 이상만 가능)');
        }
        return $user;
    }

    // ─── 팀원 관리 권한 (관리자) ───────────────────────────────────
    public static function canManageMembers(?array $user = null): bool {
        $user = $user ?? self::require();
        return ($user['role'] ?? '') === 'admin' || ($user['rank'] ?? '') === '관리자';
    }

    // ─── 로그인 ────────────────────────────────────────────────────
    public static function login(string $email, string $password, ?string $totp = null): array {
        $user = Database::fetch(
            'SELECT * FROM users WHERE email=? AND is_active=1',
            [strtolower(trim($email))]
        );

        if (!$user) {
            // 타이밍 공격 방지
            password_verify('dummy', '$2y$12$invalid.hash.for.timing');
            Response::error('이메일 또는 비밀번호가 올바르지 않습니다.', 401);
        }

        // 계정 잠금 확인
        if ($user['locked_until'] && strtotime($user['locked_until']) > time()) {
            $remain = ceil((strtotime($user['locked_until']) - time()) / 60);
            Response::error("계정이 잠겨있습니다. {$remain}분 후 다시 시도하세요.", 423);
        }

        if (!Security::verifyPassword($password, $user['password_hash'])) {
            self::recordFailedLogin($user['id']);
            $remaining = MAX_LOGIN_ATTEMPTS - ($user['failed_login_attempts'] + 1);
            $msg = $remaining > 0
                ? "비밀번호가 올바르지 않습니다. {$remaining}회 남았습니다."
                : '로그인 시도 초과로 계정이 잠겼습니다.';
            Response::error($msg, 401);
        }

        // 2FA 확인
        if ($user['totp_enabled']) {
            if (!$totp) Response::json(['success' => false, 'requires_2fa' => true, 'message' => '2FA 코드를 입력해주세요.'], 200);
            if (!TOTP::verify($user['totp_secret'], $totp)) {
                Response::error('2FA 코드가 올바르지 않습니다.', 401);
            }
        }

        // 로그인 성공 초기화
        Database::query(
            'UPDATE users SET failed_login_attempts=0, locked_until=NULL, last_login=NOW(), last_login_ip=? WHERE id=?',
            [Security::getIp(), $user['id']]
        );

        return self::issueTokens($user);
    }

    // ─── 토큰 발급 ─────────────────────────────────────────────────
    public static function issueTokens(array $user): array {
        $accessToken = JWT::encode([
            'sub'   => (string)$user['id'],
            'email' => $user['email'],
            'name'  => $user['name'],
            'role'  => $user['role'],
        ], JWT_ACCESS_EXPIRY);

        $refreshToken = Security::generateToken(64);
        $expiresAt    = date('Y-m-d H:i:s', time() + JWT_REFRESH_EXPIRY);

        // 이전 세션 정리 (최대 5개 유지)
        Database::query(
            'DELETE FROM sessions WHERE user_id=? AND id NOT IN (
              SELECT id FROM (SELECT id FROM sessions WHERE user_id=? ORDER BY last_activity DESC LIMIT 4) t
            )',
            [$user['id'], $user['id']]
        );

        Database::query(
            'INSERT INTO sessions (user_id, refresh_token, ip_address, user_agent, expires_at)
             VALUES (?,?,?,?,?)',
            [
                $user['id'], $refreshToken,
                Security::getIp(),
                substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500),
                $expiresAt
            ]
        );

        return [
            'access_token'  => $accessToken,
            'refresh_token' => $refreshToken,
            'expires_in'    => JWT_ACCESS_EXPIRY,
            'token_type'    => 'Bearer',
            'user' => [
                'id'            => $user['id'],
                'email'         => $user['email'],
                'name'          => $user['name'],
                'role'          => $user['role'],
                'rank'          => $user['rank'] ?? 'FC',
                'totp_enabled'  => (bool)$user['totp_enabled'],
                'storage_used'  => (int)$user['storage_used'],
                'storage_quota' => (int)$user['storage_quota'],
            ]
        ];
    }

    // ─── 토큰 갱신 ─────────────────────────────────────────────────
    public static function refresh(string $refreshToken): array {
        $session = Database::fetch(
            'SELECT s.*, u.id as uid, u.email, u.name, u.role, u.is_active,
                    u.storage_used, u.storage_quota, u.totp_enabled
             FROM sessions s JOIN users u ON s.user_id=u.id
             WHERE s.refresh_token=? AND s.is_active=1 AND s.expires_at > NOW()',
            [$refreshToken]
        );

        if (!$session || !$session['is_active']) {
            Response::unauthorized('세션이 만료되었습니다. 다시 로그인해주세요.');
        }

        // Refresh Token 교체 (RTR - Refresh Token Rotation)
        $newRefresh = Security::generateToken(64);
        Database::query(
            'UPDATE sessions SET refresh_token=?, last_activity=NOW() WHERE id=?',
            [$newRefresh, $session['id']]
        );

        $user = [
            'id'            => $session['uid'],
            'email'         => $session['email'],
            'name'          => $session['name'],
            'role'          => $session['role'],
            'totp_enabled'  => $session['totp_enabled'],
            'storage_used'  => $session['storage_used'],
            'storage_quota' => $session['storage_quota'],
        ];

        $accessToken = JWT::encode([
            'sub'   => (string)$user['id'],
            'email' => $user['email'],
            'name'  => $user['name'],
            'role'  => $user['role'],
        ], JWT_ACCESS_EXPIRY);

        return [
            'access_token'  => $accessToken,
            'refresh_token' => $newRefresh,
            'expires_in'    => JWT_ACCESS_EXPIRY,
            'token_type'    => 'Bearer',
        ];
    }

    // ─── 로그아웃 ──────────────────────────────────────────────────
    public static function logout(string $refreshToken): void {
        Database::query(
            'UPDATE sessions SET is_active=0 WHERE refresh_token=?',
            [$refreshToken]
        );
    }

    // ─── 내부 헬퍼 ─────────────────────────────────────────────────
    private static function recordFailedLogin(int $userId): void {
        $user = Database::fetch(
            'SELECT failed_login_attempts FROM users WHERE id=?', [$userId]
        );
        $attempts = ($user['failed_login_attempts'] ?? 0) + 1;

        if ($attempts >= MAX_LOGIN_ATTEMPTS) {
            $lockedUntil = date('Y-m-d H:i:s', time() + LOCKOUT_DURATION);
            Database::query(
                'UPDATE users SET failed_login_attempts=?, locked_until=? WHERE id=?',
                [$attempts, $lockedUntil, $userId]
            );
        } else {
            Database::query(
                'UPDATE users SET failed_login_attempts=? WHERE id=?',
                [$attempts, $userId]
            );
        }
    }

    private static function extractBearerToken(): ?string {
        // mod_php: $_SERVER['HTTP_AUTHORIZATION']
        // CGI/FastCGI (닷홈): REDIRECT_HTTP_AUTHORIZATION or getallheaders()
        $header = $_SERVER['HTTP_AUTHORIZATION']
               ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION']
               ?? '';

        if (!$header && function_exists('getallheaders')) {
            $all = getallheaders();
            $header = $all['Authorization'] ?? $all['authorization'] ?? '';
        }

        if (preg_match('/^Bearer\s+(.+)$/i', $header, $m)) return $m[1];

        // 새 탭/iframe(<img>, <iframe>)에서는 Authorization 헤더를 넣을 수 없으므로
        // 파일 다운로드/미리보기 GET 요청에 한해서만 쿼리 토큰을 허용한다.
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && self::allowsQueryToken()) {
            $queryToken = $_GET['access_token'] ?? '';
            if (is_string($queryToken) && $queryToken !== '') {
                return $queryToken;
            }
        }

        return null;
    }

    private static function allowsQueryToken(): bool {
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH) ?: '';
        return (bool)preg_match('#/api/files/\d+/(download|preview)/?$#', $path);
    }
}
