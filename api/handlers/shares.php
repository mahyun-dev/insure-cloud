<?php
/**
 * Shares Handler - 파일 공유 링크
 * POST   /api/shares                → 공유 링크 생성
 * GET    /api/shares                → 내 공유 링크 목록
 * DELETE /api/shares/{id}           → 공유 비활성화
 * GET    /api/shares/{token}/info   → 공유 파일 정보 (공개)
 * GET    /api/shares/{token}/download → 다운로드 (공개)
 */
function handleShares(string $method, ?string $id): void {
    if (!$id) {
        if ($method === 'GET')  { listShares(); return; }
        if ($method === 'POST') { createShare(); return; }
        Response::methodNotAllowed();
    }

    // 공개 접근 (토큰으로)
    $action = $_GET['action'] ?? '';
    if ($action === 'info')     { getShareInfo($id); return; }
    if ($action === 'download') { downloadShared($id); return; }

    // 인증된 삭제
    if ($method === 'DELETE') {
        $user = Auth::require();
        $uid  = (int)$user['id'];
        $share = Database::fetch(
            'SELECT id FROM file_shares WHERE id=? AND created_by=?', [(int)$id, $uid]
        );
        if (!$share) Response::notFound();
        Database::query('UPDATE file_shares SET is_active=0 WHERE id=?', [(int)$id]);
        Response::success(null, '공유가 비활성화되었습니다.');
    }

    Response::methodNotAllowed();
}

function listShares(): void {
    requireMethod('GET');
    $user = Auth::require();
    $uid  = (int)$user['id'];

    $shares = Database::fetchAll(
        'SELECT fs.*, f.name as file_name, f.original_name, f.size, f.mime_type
         FROM file_shares fs JOIN files f ON fs.file_id=f.id
         WHERE fs.created_by=?
         ORDER BY fs.created_at DESC',
        [$uid]
    );
    Response::success($shares);
}

function createShare(): void {
    requireMethod('POST');
    $user = Auth::require();
    $uid  = (int)$user['id'];

    $body     = getJsonBody();
    $fileId   = (int)($body['file_id'] ?? 0);
    $password = $body['password'] ?? null;
    $expiresIn = (int)($body['expires_in'] ?? 7) * 86400; // 일 → 초
    $downloadLimit = isset($body['download_limit']) ? (int)$body['download_limit'] : null;

    if (!$fileId) Response::error('파일을 선택해주세요.');

    $file = Database::fetch(
        'SELECT id, name, original_name FROM files WHERE id=? AND user_id=? AND deleted_at IS NULL',
        [$fileId, $uid]
    );
    if (!$file) Response::notFound('파일을 찾을 수 없습니다.');

    $token     = Security::generateToken(32);
    $expiresAt = $expiresIn > 0 ? date('Y-m-d H:i:s', time() + $expiresIn) : null;
    $pwHash    = $password ? Security::hashPassword($password) : null;

    $sid = Database::insert(
        'INSERT INTO file_shares (file_id, created_by, token, expires_at, password_hash, download_limit)
         VALUES (?,?,?,?,?,?)',
        [$fileId, $uid, $token, $expiresAt, $pwHash, $downloadLimit]
    );

    Logger::fileShare($uid, $fileId, $token);

    $shareUrl = APP_URL . '/share/' . $token;
    Response::created([
        'id'          => (int)$sid,
        'token'       => $token,
        'url'         => $shareUrl,
        'expires_at'  => $expiresAt,
        'has_password'=> (bool)$password,
    ], '공유 링크가 생성되었습니다.');
}

function getShareInfo(string $token): void {
    requireMethod('GET');
    $share = getActiveShare($token);

    // 비밀번호 보호 확인
    if ($share['password_hash']) {
        $password = $_GET['password'] ?? $_SERVER['HTTP_X_SHARE_PASSWORD'] ?? '';
        if (!$password || !Security::verifyPassword($password, $share['password_hash'])) {
            Response::json(['success' => false, 'requires_password' => true, 'message' => '비밀번호를 입력해주세요.'], 200);
        }
    }

    Response::success([
        'file_name'      => $share['original_name'],
        'size'           => $share['size'],
        'mime_type'      => $share['mime_type'],
        'expires_at'     => $share['expires_at'],
        'download_count' => $share['download_count'],
        'download_limit' => $share['download_limit'],
        'has_password'   => (bool)$share['password_hash'],
    ]);
}

function downloadShared(string $token): void {
    requireMethod('GET');
    $share = getActiveShare($token);

    if ($share['password_hash']) {
        $password = $_GET['password'] ?? $_SERVER['HTTP_X_SHARE_PASSWORD'] ?? '';
        if (!$password || !Security::verifyPassword($password, $share['password_hash'])) {
            Response::error('비밀번호가 필요합니다.', 401);
        }
    }

    if ($share['download_limit'] && $share['download_count'] >= $share['download_limit']) {
        Response::error('다운로드 한도에 도달했습니다.');
    }

    Database::query(
        'UPDATE file_shares SET download_count=download_count+1 WHERE id=?', [$share['id']]
    );
    Database::query(
        'UPDATE files SET download_count=download_count+1 WHERE id=?', [$share['file_id']]
    );

    $file = Database::fetch('SELECT * FROM files WHERE id=?', [$share['file_id']]);
    FileManager::serve($file['storage_path'], $file['original_name'], $file['mime_type'], false);
}

function getActiveShare(string $token): array {
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) Response::notFound('유효하지 않은 공유 링크입니다.');

    $share = Database::fetch(
        'SELECT fs.*, f.name, f.original_name, f.size, f.mime_type, f.storage_path
         FROM file_shares fs JOIN files f ON fs.file_id=f.id
         WHERE fs.token=? AND fs.is_active=1 AND f.deleted_at IS NULL',
        [$token]
    );

    if (!$share) Response::notFound('공유 링크를 찾을 수 없습니다.');
    if ($share['expires_at'] && strtotime($share['expires_at']) < time()) {
        Response::error('공유 링크가 만료되었습니다.', 410);
    }

    return $share;
}
