<?php
/**
 * Users Handler - 팀원 관리 (관리자 전용)
 * GET /api/users        → 팀원 목록
 * PUT /api/users/{id}   → 직급/활성화 변경
 */
function handleUsers(string $method, ?string $id, ?string $action): void {
    $user = Auth::require();

    if (!Auth::canManageMembers($user)) {
        Response::forbidden('팀원 관리 권한이 없습니다. (관리자만 가능)');
    }

    if (!$id) {
        requireMethod('GET');
        listUsers();
        return;
    }

    requireMethod('PUT');
    updateUser((int)$id, $user);
}

function listUsers(): void {
    $users = Database::fetchAll(
        'SELECT id, email, name, role, `rank`, is_active, storage_used, storage_quota,
                created_at, last_login,
                (SELECT COUNT(*) FROM files f WHERE f.user_id=users.id AND f.deleted_at IS NULL) as file_count
         FROM users
         ORDER BY FIELD(`rank`, \'관리자\', \'본부장\', \'지사장\', \'팀장\', \'FC\'), name ASC'
    );
    Response::success($users);
}

function updateUser(int $targetId, array $me): void {
    $target = Database::fetch('SELECT * FROM users WHERE id=?', [$targetId]);
    if (!$target) Response::notFound('사용자를 찾을 수 없습니다.');

    $body = getJsonBody();
    $sets   = [];
    $params = [];

    if (isset($body['rank'])) {
        $rank = $body['rank'];
        if (!in_array($rank, ['FC', '팀장', '지사장', '본부장', '관리자'], true)) {
            Response::error('올바르지 않은 직급입니다.');
        }
        // 자기 자신의 관리자 직급 해제 방지 (관리자 부재 사고 예방)
        if ($targetId === (int)$me['id'] && $rank !== '관리자' && ($me['rank'] ?? '') === '관리자' && $me['role'] !== 'admin') {
            Response::error('본인의 관리자 직급은 해제할 수 없습니다.');
        }
        $sets[]   = '`rank`=?';
        $params[] = $rank;
    }

    if (array_key_exists('is_active', $body)) {
        if ($targetId === (int)$me['id']) Response::error('본인 계정은 비활성화할 수 없습니다.');
        $sets[]   = 'is_active=?';
        $params[] = $body['is_active'] ? 1 : 0;
    }

    if (!$sets) Response::error('변경할 항목이 없습니다.');

    $params[] = $targetId;
    Database::query('UPDATE users SET ' . implode(', ', $sets) . ' WHERE id=?', $params);

    // 비활성화 시 세션 종료
    if (array_key_exists('is_active', $body) && !$body['is_active']) {
        Database::query('UPDATE sessions SET is_active=0 WHERE user_id=?', [$targetId]);
    }

    Logger::log('MEMBER_UPDATE', (int)$me['id'], 'user', $targetId, $body);
    Response::success(
        Database::fetch('SELECT id, email, name, role, `rank`, is_active FROM users WHERE id=?', [$targetId]),
        '팀원 정보가 변경되었습니다.'
    );
}
