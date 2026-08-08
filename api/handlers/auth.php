<?php
/**
 * Auth Handler - 로그인/로그아웃/회원가입/2FA
 */
function handleAuth(string $method, ?string $id, ?string $action): void {
    // /api/auth/{action}
    $act = $id ?? '';

    match ($act) {
        'login'           => authLogin($method),
        'logout'          => authLogout($method),
        'register'        => authRegister($method),
        'refresh'         => authRefresh($method),
        'me'              => authMe($method),
        'change-password' => authChangePassword($method),
        'sessions'        => authSessions($method, $action),
        '2fa'             => auth2fa($method, $action),
        'pin'             => authPin($method, $action),
        default           => Response::notFound(),
    };
}

function authLogin(string $method): void {
    requireMethod('POST');
    Security::rateLimit('login', RATE_LIMIT_LOGIN);

    $body = getJsonBody();
    $email    = trim($body['email'] ?? '');
    $password = $body['password'] ?? '';
    $totp     = $body['totp_code'] ?? null;

    if (!$email || !$password) Response::error('이메일과 비밀번호를 입력해주세요.');
    if (!Security::validateEmail($email)) Response::error('올바른 이메일 형식이 아닙니다.');

    $result = Auth::login($email, $password, $totp);
    Logger::login($result['user']['id']);
    Response::success($result, '로그인되었습니다.');
}

function authLogout(string $method): void {
    requireMethod('POST');
    $user         = Auth::require();
    $body         = getJsonBody();
    $refreshToken = $body['refresh_token'] ?? '';

    if ($refreshToken) Auth::logout($refreshToken);
    Logger::logout((int)$user['id']);
    Response::success(null, '로그아웃되었습니다.');
}

function authRegister(string $method): void {
    requireMethod('POST');
    Security::rateLimit('register', 5, 3600); // 시간당 5회

    $body     = getJsonBody();
    $email    = strtolower(trim($body['email'] ?? ''));
    $password = $body['password'] ?? '';
    $name     = Security::sanitizeString($body['name'] ?? '', 100);
    $rank     = $body['rank'] ?? 'FC';

    // 관리자 직급은 셀프 가입 불가 (기존 관리자가 팀원 관리에서 부여)
    if (!in_array($rank, ['FC', '팀장', '지사장', '본부장'], true)) $rank = 'FC';

    if (!$email || !$password || !$name) Response::error('모든 필드를 입력해주세요.');
    if (!Security::validateEmail($email)) Response::error('올바른 이메일 형식이 아닙니다.');

    $pwErrors = Security::validatePassword($password);
    if ($pwErrors) Response::error(implode(' ', $pwErrors));
    if (mb_strlen($name) < 2) Response::error('이름은 2자 이상이어야 합니다.');

    $existing = Database::fetch('SELECT id FROM users WHERE email=?', [$email]);
    if ($existing) Response::error('이미 사용 중인 이메일입니다.');

    $id = Database::insert(
        'INSERT INTO users (email, password_hash, name, `rank`, storage_quota) VALUES (?,?,?,?,?)',
        [$email, Security::hashPassword($password), $name, $rank, DEFAULT_QUOTA]
    );

    Logger::log('REGISTER', (int)$id, 'user', (int)$id);
    Response::created(['id' => (int)$id], '회원가입이 완료되었습니다.');
}

function authRefresh(string $method): void {
    requireMethod('POST');
    Security::rateLimit('refresh', 30);

    $body         = getJsonBody();
    $refreshToken = $body['refresh_token'] ?? '';
    if (!$refreshToken) Response::error('refresh_token이 필요합니다.');

    $result = Auth::refresh($refreshToken);
    Response::success($result);
}

function authMe(string $method): void {
    requireMethod('GET');
    $user = Auth::require();

    $detail = Database::fetch(
        'SELECT id, email, name, role, `rank`, is_active, totp_enabled,
                storage_used, storage_quota, created_at, last_login, last_login_ip
         FROM users WHERE id=?',
        [(int)$user['id']]
    );

    $detail['can_manage_team']    = Auth::canManageTeam($user);
    $detail['can_manage_members'] = Auth::canManageMembers($user);

    Response::success($detail);
}

function authChangePassword(string $method): void {
    requireMethod('POST');
    $user = Auth::require();
    $body = getJsonBody();

    $current = $body['current_password'] ?? '';
    $newPw   = $body['new_password'] ?? '';

    if (!$current || !$newPw) Response::error('현재 비밀번호와 새 비밀번호를 입력해주세요.');
    $pwErrors = Security::validatePassword($newPw);
    if ($pwErrors) Response::error(implode(' ', $pwErrors));

    $row = Database::fetch('SELECT password_hash FROM users WHERE id=?', [(int)$user['id']]);
    if (!Security::verifyPassword($current, $row['password_hash'])) {
        Response::error('현재 비밀번호가 올바르지 않습니다.');
    }

    Database::query(
        'UPDATE users SET password_hash=? WHERE id=?',
        [Security::hashPassword($newPw), (int)$user['id']]
    );
    // 모든 세션 무효화
    Database::query('UPDATE sessions SET is_active=0 WHERE user_id=?', [(int)$user['id']]);

    Logger::log('CHANGE_PASSWORD', (int)$user['id'], 'user', (int)$user['id']);
    Response::success(null, '비밀번호가 변경되었습니다. 다시 로그인해주세요.');
}

function authSessions(string $method, ?string $action): void {
    $user = Auth::require();
    $uid  = (int)$user['id'];

    if ($method === 'GET') {
        $sessions = Database::fetchAll(
            'SELECT id, ip_address, user_agent, created_at, last_activity, expires_at
             FROM sessions WHERE user_id=? AND is_active=1 ORDER BY last_activity DESC',
            [$uid]
        );
        Response::success($sessions);
    }

    if ($method === 'DELETE') {
        $body = getJsonBody();
        $sid  = (int)($body['session_id'] ?? $action ?? 0);
        if ($sid) {
            Database::query(
                'UPDATE sessions SET is_active=0 WHERE id=? AND user_id=?', [$sid, $uid]
            );
        } else {
            // 전체 로그아웃
            Database::query('UPDATE sessions SET is_active=0 WHERE user_id=?', [$uid]);
        }
        Response::success(null, '세션이 종료되었습니다.');
    }

    Response::methodNotAllowed();
}

function auth2fa(string $method, ?string $action): void {
    $user = Auth::require();
    $uid  = (int)$user['id'];

    // GET /api/auth/2fa/setup → QR 코드 정보 반환
    if ($method === 'GET' && $action === 'setup') {
        $secret   = TOTP::generateSecret();
        // 임시 저장 (세션)
        session_start();
        $_SESSION['pending_totp'] = $secret;
        $qrUri    = TOTP::getQrUri($secret, $user['email']);
        Response::success(['secret' => $secret, 'qr_uri' => $qrUri]);
    }

    // POST /api/auth/2fa/enable → 코드 검증 후 활성화
    if ($method === 'POST' && $action === 'enable') {
        session_start();
        $body   = getJsonBody();
        $code   = $body['code'] ?? '';
        // 세션에 보관된 서버 생성 시크릿을 우선 사용 (클라이언트가 임의 시크릿을 심는 것을 방지)
        $secret = $_SESSION['pending_totp'] ?? ($body['secret'] ?? '');

        if (!$secret) Response::error('2FA 설정을 다시 시작해주세요.');
        if (!TOTP::verify($secret, $code)) Response::error('인증 코드가 올바르지 않습니다.');

        Database::query(
            'UPDATE users SET totp_secret=?, totp_enabled=1 WHERE id=?', [$secret, $uid]
        );
        unset($_SESSION['pending_totp']);
        Logger::log('2FA_ENABLE', $uid, 'user', $uid);
        Response::success(null, '2단계 인증이 활성화되었습니다.');
    }

    // DELETE /api/auth/2fa → 비활성화
    if ($method === 'DELETE') {
        $body = getJsonBody();
        $code = $body['code'] ?? '';
        $row  = Database::fetch('SELECT totp_secret FROM users WHERE id=?', [$uid]);
        if (!$row['totp_secret'] || !TOTP::verify($row['totp_secret'], $code)) {
            Response::error('인증 코드가 올바르지 않습니다.');
        }
        Database::query(
            'UPDATE users SET totp_secret=NULL, totp_enabled=0 WHERE id=?', [$uid]
        );
        Logger::log('2FA_DISABLE', $uid, 'user', $uid);
        Response::success(null, '2단계 인증이 비활성화되었습니다.');
    }

    Response::methodNotAllowed();
}

function authPin(string $method, ?string $action): void {
    $user = Auth::require();
    $uid  = (int)$user['id'];

    if ($method === 'POST' && $action === 'set') {
        $body = getJsonBody();
        $pin  = $body['pin'] ?? '';
        if (!preg_match('/^\d{4,6}$/', $pin)) Response::error('PIN은 4~6자리 숫자여야 합니다.');
        Database::query(
            'UPDATE users SET pin_hash=? WHERE id=?',
            [Security::hashPassword($pin), $uid]
        );
        Response::success(null, 'PIN이 설정되었습니다.');
    }

    if ($method === 'POST' && $action === 'verify') {
        $body = getJsonBody();
        $pin  = $body['pin'] ?? '';
        $row  = Database::fetch('SELECT pin_hash FROM users WHERE id=?', [$uid]);
        if (!$row['pin_hash']) Response::error('PIN이 설정되지 않았습니다.');
        if (!Security::verifyPassword($pin, $row['pin_hash'])) {
            Response::error('PIN이 올바르지 않습니다.', 401);
        }
        Response::success(null, 'PIN 인증 성공.');
    }

    Response::methodNotAllowed();
}
