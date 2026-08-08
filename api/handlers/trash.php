<?php
/**
 * Trash Handler
 * GET    /api/trash               → 휴지통 목록
 * POST   /api/trash/{id}/restore  → 복원
 * DELETE /api/trash/{id}          → 영구 삭제
 * DELETE /api/trash/empty         → 전체 비우기
 */
function handleTrash(string $method, ?string $id, ?string $action): void {
    $user = Auth::require();
    $uid  = (int)$user['id'];

    if (!$id) {
        if ($method === 'GET')    { listTrash($user);  return; }
        if ($method === 'DELETE') { emptyTrash($uid); return; }
        Response::methodNotAllowed();
    }

    if ($id === 'empty') { emptyTrash($uid); return; }

    $rid = (int)$id;
    if ($action === 'restore' && $method === 'POST') { restoreItem($rid, $user); return; }
    if ($method === 'DELETE') { purgeItem($rid, $user); return; }

    Response::methodNotAllowed();
}

function listTrash(array $user): void {
    $uid     = (int)$user['id'];
    $page    = max(1, (int)($_GET['page'] ?? 1));
    $perPage = min(50, max(10, (int)($_GET['per_page'] ?? 20)));
    $offset  = ($page - 1) * $perPage;

    $cutoff = date('Y-m-d H:i:s', time() - TRASH_RETENTION_DAYS * 86400);

    // 본인 항목 + (지사장 이상이면) 팀 공용 삭제 항목
    $scope       = Auth::canManageTeam($user) ? '(user_id=? OR is_team=1)' : '(user_id=? AND is_team=0)';

    // 삭제된 파일 (30일 이내)
    $files = Database::fetchAll(
        "SELECT id, uuid, name, original_name, size, mime_type, file_type, is_team, thumbnail_path,
                deleted_at, folder_id
         FROM files WHERE $scope AND deleted_at IS NOT NULL AND deleted_at > ?
         ORDER BY deleted_at DESC LIMIT ? OFFSET ?",
        [$uid, $cutoff, $perPage, $offset]
    );

    $total = (int)Database::fetch(
        "SELECT COUNT(*) as cnt FROM files WHERE $scope AND deleted_at IS NOT NULL AND deleted_at > ?",
        [$uid, $cutoff]
    )['cnt'];

    // 삭제된 폴더
    $folders = Database::fetchAll(
        "SELECT id, name, color, icon, is_customer_folder, is_team, customer_name, deleted_at
         FROM folders WHERE $scope AND deleted_at IS NOT NULL AND deleted_at > ?
         ORDER BY deleted_at DESC LIMIT 20",
        [$uid, $cutoff]
    );

    Response::success([
        'files'    => $files,
        'folders'  => $folders,
        'total'    => $total,
        'page'     => $page,
        'per_page' => $perPage,
        'pages'    => max(1, (int)ceil($total / $perPage)),
    ]);
}

function restoreItem(int $id, array $user): void {
    $uid  = (int)$user['id'];
    $type = $_GET['type'] ?? 'file';

    if ($type === 'folder') {
        $item = fetchAccessibleFolder($id, $uid, true);
        if (!$item) Response::notFound('폴더를 찾을 수 없습니다.');
        assertWritable($item, $user);
        Database::query('UPDATE folders SET deleted_at=NULL WHERE id=?', [$id]);
        Database::query('UPDATE files SET deleted_at=NULL WHERE folder_id=? AND deleted_at IS NOT NULL', [$id]);
    } else {
        $item = fetchAccessibleFile($id, $uid, true);
        if (!$item) Response::notFound('파일을 찾을 수 없습니다.');
        assertWritable($item, $user);
        Database::query('UPDATE files SET deleted_at=NULL WHERE id=?', [$id]);
    }

    Response::success(null, '복원되었습니다.');
}

function purgeItem(int $id, array $user): void {
    $uid  = (int)$user['id'];
    $type = $_GET['type'] ?? 'file';

    if ($type === 'folder') {
        $folder = fetchAccessibleFolder($id, $uid, true);
        if (!$folder) Response::notFound();
        assertWritable($folder, $user);
        $files = Database::fetchAll('SELECT user_id, storage_path, thumbnail_path, size FROM files WHERE folder_id=?', [$id]);
        Database::query('DELETE FROM folders WHERE id=?', [$id]);
        // 파일 소유자별로 용량 반환
        $sizeByOwner = [];
        foreach ($files as $f) {
            FileManager::delete($f['storage_path'], $f['thumbnail_path']);
            $sizeByOwner[(int)$f['user_id']] = ($sizeByOwner[(int)$f['user_id']] ?? 0) + (int)$f['size'];
        }
        foreach ($sizeByOwner as $ownerId => $size) {
            Database::query('UPDATE users SET storage_used=GREATEST(0, storage_used-?) WHERE id=?', [$size, $ownerId]);
        }
    } else {
        $file = fetchAccessibleFile($id, $uid, true);
        if (!$file) Response::notFound();
        assertWritable($file, $user);
        FileManager::delete($file['storage_path'], $file['thumbnail_path']);
        Database::query('DELETE FROM files WHERE id=?', [$id]);
        Database::query('UPDATE users SET storage_used=GREATEST(0, storage_used-?) WHERE id=?', [(int)$file['size'], (int)$file['user_id']]);
    }

    Response::success(null, '영구 삭제되었습니다.');
}

function emptyTrash(int $uid): void {
    requireMethod('DELETE');
    // 전체 비우기는 본인 개인 항목만 (팀 공용 항목은 개별 삭제로만 정리)
    $files = Database::fetchAll(
        'SELECT storage_path, thumbnail_path, size FROM files WHERE user_id=? AND is_team=0 AND deleted_at IS NOT NULL',
        [$uid]
    );
    $totalSize = 0;
    foreach ($files as $f) {
        FileManager::delete($f['storage_path'], $f['thumbnail_path']);
        $totalSize += $f['size'];
    }
    Database::query('DELETE FROM files WHERE user_id=? AND is_team=0 AND deleted_at IS NOT NULL', [$uid]);
    Database::query('DELETE FROM folders WHERE user_id=? AND is_team=0 AND deleted_at IS NOT NULL', [$uid]);
    if ($totalSize > 0) {
        Database::query('UPDATE users SET storage_used=GREATEST(0, storage_used-?) WHERE id=?', [$totalSize, $uid]);
    }
    Response::success(null, '휴지통을 비웠습니다.');
}
