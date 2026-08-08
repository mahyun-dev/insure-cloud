<?php
/**
 * Files Handler
 * GET    /api/files              → 파일 목록
 * POST   /api/files/upload       → 파일 업로드
 * GET    /api/files/{id}         → 파일 정보
 * PUT    /api/files/{id}         → 파일 정보 수정
 * DELETE /api/files/{id}         → 파일 삭제
 * GET    /api/files/{id}/download → 다운로드
 * GET    /api/files/{id}/preview  → 미리보기 (inline)
 * GET    /api/files/{id}/versions → 버전 목록
 * POST   /api/files/{id}/star     → 즐겨찾기 토글
 * POST   /api/files/bulk          → 일괄 작업 (move/copy/delete)
 */
function handleFiles(string $method, ?string $id, ?string $action): void {
    $user = Auth::require();
    $uid  = (int)$user['id'];

    if (!$id) {
        if ($method === 'GET')  { listFiles($uid);    return; }
        if ($method === 'POST') {
            if (isset($_GET['action']) && $_GET['action'] === 'bulk') {
                bulkOperation($user);
            } else {
                uploadFile($user);
            }
            return;
        }
        Response::methodNotAllowed();
    }

    if ($id === 'upload')      { uploadFile($user); return; }
    if ($id === 'bulk')        { bulkOperation($user); return; }
    if ($id === 'create-text') { createTextFile($user); return; }

    $fid = (int)$id;

    if ($action === 'download') { downloadFile($fid, $uid, false); return; }
    if ($action === 'preview')  { downloadFile($fid, $uid, true);  return; }
    if ($action === 'versions') { getVersions($fid, $uid);         return; }
    if ($action === 'star')     { toggleFileStar($fid, $user);     return; }
    if ($action === 'replace')  { replaceFile($fid, $user);        return; }
    if ($action === 'content')  { updateTextContent($fid, $user);  return; }

    if ($method === 'GET')    { getFile($fid, $uid);     return; }
    if ($method === 'PUT')    { updateFile($fid, $user); return; }
    if ($method === 'DELETE') { deleteFile($fid, $user); return; }

    Response::methodNotAllowed();
}

function listFiles(int $uid): void {
    $hasFolderParam = array_key_exists('folder_id', $_GET);
    $folderRaw = $_GET['folder_id'] ?? null;
    $folderId = ($hasFolderParam && $folderRaw !== '') ? (int)$folderRaw : null;
    $type     = $_GET['type'] ?? null;
    $starred  = isset($_GET['starred']) && $_GET['starred'] === '1';
    $page     = max(1, (int)($_GET['page'] ?? 1));
    $perPage  = min(100, max(10, (int)($_GET['per_page'] ?? 30)));
    $offset   = ($page - 1) * $perPage;
    $sortCol  = in_array($_GET['sort'] ?? '', ['name','size','created_at','updated_at','file_type']) ? $_GET['sort'] : 'updated_at';
    $sortDir  = ($_GET['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';

    $cond   = ['user_id=?', 'is_team=0', 'deleted_at IS NULL'];
    $params = [$uid];

    if ($hasFolderParam) {
        if ($folderRaw === '' || $folderRaw === null) {
            $cond[] = 'folder_id IS NULL';
        } else {
            $cond[] = 'folder_id=?';
            $params[] = $folderId;
        }
    }
    if ($type)              { $cond[] = 'file_type=?';  $params[] = $type; }
    if ($starred)           { $cond[] = 'is_starred=1'; }

    $where = implode(' AND ', $cond);
    $total = (int)Database::fetch("SELECT COUNT(*) as cnt FROM files WHERE $where", $params)['cnt'];

    $params[] = $perPage;
    $params[] = $offset;
    $files = Database::fetchAll(
        "SELECT id, uuid, name, original_name, size, mime_type, file_type, is_starred, is_team,
                thumbnail_path, created_at, updated_at, download_count, version, folder_id
         FROM files WHERE $where ORDER BY {$sortCol} {$sortDir} LIMIT ? OFFSET ?",
        $params
    );

    Response::success([
        'files'    => $files,
        'total'    => $total,
        'page'     => $page,
        'per_page' => $perPage,
        'pages'    => max(1, (int)ceil($total / $perPage)),
    ]);
}

function uploadFile(array $user): void {
    requireMethod('POST');
    Security::rateLimit('upload', RATE_LIMIT_UPLOAD);
    $uid = (int)$user['id'];

    if (empty($_FILES['file']) && empty($_FILES['files'])) {
        Response::error('업로드할 파일을 선택해주세요.');
    }

    $folderId = isset($_POST['folder_id']) && $_POST['folder_id'] !== '' ? (int)$_POST['folder_id'] : null;
    $fileType = Security::sanitizeString($_POST['file_type'] ?? '', 20);
    $name     = Security::sanitizeString($_POST['name'] ?? '', 255);
    $isTeam   = !empty($_POST['is_team']) ? 1 : 0;

    // 폴더 접근 확인 + 팀 여부 상속
    if ($folderId) {
        $folder = fetchAccessibleFolder($folderId, $uid);
        if (!$folder) Response::error('폴더를 찾을 수 없습니다.', 404);
        if (!empty($folder['is_team'])) $isTeam = 1;
    }

    // 공용 자료실 업로드는 지사장 이상만
    if ($isTeam && !Auth::canManageTeam($user)) {
        Response::forbidden('공용 자료실에 파일을 올리려면 지사장 이상 직급이 필요합니다.');
    }

    // 다중 파일 처리
    $uploadedFiles = isset($_FILES['files']) ? $_FILES['files'] : null;
    $singleFile    = isset($_FILES['file']) ? $_FILES['file'] : null;

    $results = [];

    if ($uploadedFiles && is_array($uploadedFiles['name'])) {
        // multiple files
        $count = count($uploadedFiles['name']);
        for ($i = 0; $i < $count; $i++) {
            $file = [
                'name'     => $uploadedFiles['name'][$i],
                'type'     => $uploadedFiles['type'][$i],
                'tmp_name' => $uploadedFiles['tmp_name'][$i],
                'error'    => $uploadedFiles['error'][$i],
                'size'     => $uploadedFiles['size'][$i],
            ];
            $results[] = saveFileRecord($file, $uid, $folderId, $fileType ?: null, $name ?: null, $isTeam);
        }
    } elseif ($singleFile) {
        $results[] = saveFileRecord($singleFile, $uid, $folderId, $fileType ?: null, $name ?: null, $isTeam);
    }

    Logger::log('FILE_UPLOAD', $uid, 'file', null, ['count' => count($results)]);
    Response::created(count($results) === 1 ? $results[0] : $results, count($results) . '개 파일이 업로드되었습니다.');
}

function saveFileRecord(array $uploadedFile, int $uid, ?int $folderId, ?string $fileType, ?string $customName, int $isTeam = 0): array {
    Security::validateFileUpload($uploadedFile);

    // 스토리지 용량 확인
    $quota = Database::fetch('SELECT storage_used, storage_quota FROM users WHERE id=?', [$uid]);
    if ($quota['storage_used'] + $uploadedFile['size'] > $quota['storage_quota']) {
        Response::error('저장 공간이 부족합니다. 현재 사용: ' . Security::formatBytes($quota['storage_used']));
    }

    $meta = [];
    if ($fileType) $meta['file_type'] = $fileType;
    if ($customName) $meta['name'] = $customName;

    $saved = FileManager::save($uploadedFile, $uid, $folderId, $meta);

    $fileId = Database::insert(
        'INSERT INTO files (user_id, folder_id, uuid, name, original_name, storage_path,
                            size, mime_type, file_type, is_team, checksum, thumbnail_path)
         VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
        [
            $uid, $folderId, $saved['uuid'],
            $saved['name'], $saved['original_name'],
            $saved['storage_path'], $saved['size'],
            $saved['mime_type'], $saved['file_type'], $isTeam,
            $saved['checksum'], $saved['thumbnail_path'],
        ]
    );

    // 스토리지 사용량 갱신
    Database::query('UPDATE users SET storage_used=storage_used+? WHERE id=?', [$saved['size'], $uid]);

    Logger::fileUpload($uid, (int)$fileId, $saved['original_name']);

    return Database::fetch('SELECT * FROM files WHERE id=?', [(int)$fileId]);
}

function getFile(int $fid, int $uid): void {
    $file = Database::fetch(
        'SELECT f.*, fo.name as folder_name FROM files f
         LEFT JOIN folders fo ON f.folder_id=fo.id
         WHERE f.id=? AND (f.user_id=? OR f.is_team=1) AND f.deleted_at IS NULL',
        [$fid, $uid]
    );
    if (!$file) Response::notFound('파일을 찾을 수 없습니다.');

    // 태그 JSON 파싱
    if ($file['tags']) $file['tags'] = json_decode($file['tags'], true);

    $file['can_edit'] = canWriteItem($file, Auth::require());

    Response::success($file);
}

function updateFile(int $fid, array $user): void {
    $uid  = (int)$user['id'];
    $file = fetchAccessibleFile($fid, $uid);
    if (!$file) Response::notFound('파일을 찾을 수 없습니다.');
    assertWritable($file, $user);

    $body     = getJsonBody();
    $name     = isset($body['name']) ? Security::sanitizeString($body['name'], 255) : $file['name'];
    $fileType = isset($body['file_type']) ? Security::sanitizeString($body['file_type'], 20) : $file['file_type'];
    $tags     = isset($body['tags']) && is_array($body['tags']) ? json_encode($body['tags']) : $file['tags'];
    $folderId = array_key_exists('folder_id', $body) ? (int)$body['folder_id'] : $file['folder_id'];
    $isTeam   = (int)$file['is_team'];

    // 이동할 폴더 접근 확인 + 팀 여부 동기화
    if ($folderId && $folderId !== (int)$file['folder_id']) {
        $target = fetchAccessibleFolder((int)$folderId, $uid);
        if (!$target) Response::error('대상 폴더를 찾을 수 없습니다.', 404);
        $targetTeam = !empty($target['is_team']) ? 1 : 0;
        if ($targetTeam !== $isTeam && !Auth::canManageTeam($user)) {
            Response::forbidden('공용 자료실로/에서 이동은 지사장 이상만 가능합니다.');
        }
        $isTeam = $targetTeam;
    }

    Database::query(
        'UPDATE files SET name=?, file_type=?, tags=?, folder_id=?, is_team=? WHERE id=?',
        [$name, $fileType, $tags, $folderId ?: null, $isTeam, $fid]
    );

    Response::success(Database::fetch('SELECT * FROM files WHERE id=?', [$fid]), '파일이 수정되었습니다.');
}

// ─── 새 텍스트 문서 생성 (탐색기 스타일) ─────────────────────────
function createTextFile(array $user): void {
    requireMethod('POST');
    Security::rateLimit('upload', RATE_LIMIT_UPLOAD);
    $uid = (int)$user['id'];

    $body     = getJsonBody();
    $name     = Security::sanitizeString($body['name'] ?? '', 255) ?: '새 텍스트 문서';
    $content  = (string)($body['content'] ?? '');
    $folderId = isset($body['folder_id']) && $body['folder_id'] !== '' && $body['folder_id'] !== null ? (int)$body['folder_id'] : null;
    $isTeam   = !empty($body['is_team']) ? 1 : 0;

    if ($folderId) {
        $folder = fetchAccessibleFolder($folderId, $uid);
        if (!$folder) Response::error('폴더를 찾을 수 없습니다.', 404);
        if (!empty($folder['is_team'])) $isTeam = 1;
    }
    if ($isTeam && !Auth::canManageTeam($user)) {
        Response::forbidden('공용 자료실에 문서를 만들려면 지사장 이상 직급이 필요합니다.');
    }

    $quota = Database::fetch('SELECT storage_used, storage_quota FROM users WHERE id=?', [$uid]);
    if ((int)$quota['storage_used'] + strlen($content) > (int)$quota['storage_quota']) {
        Response::error('저장 공간이 부족합니다.');
    }

    $uuid = Security::generateUuid();
    $storagePath = Security::buildStoragePath($uid, $uuid, 'txt');
    $dir = dirname($storagePath);
    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
        @file_put_contents($dir . '/.htaccess', "Options -Indexes\nphp_flag engine off\ndeny from all\n");
    }
    file_put_contents($storagePath, $content);
    $size = (int)filesize($storagePath);
    $checksum = hash_file('sha256', $storagePath);

    $fileId = Database::insert(
        'INSERT INTO files (user_id, folder_id, uuid, name, original_name, storage_path,
                            size, mime_type, file_type, is_team, checksum)
         VALUES (?,?,?,?,?,?,?,?,?,?,?)',
        [$uid, $folderId, $uuid, $name, $name . '.txt', $storagePath, $size, 'text/plain', '기타', $isTeam, $checksum]
    );
    Database::query('UPDATE users SET storage_used=storage_used+? WHERE id=?', [$size, $uid]);

    Logger::log('FILE_CREATE_TEXT', $uid, 'file', (int)$fileId, ['name' => $name]);
    Response::created(Database::fetch('SELECT * FROM files WHERE id=?', [(int)$fileId]), '텍스트 문서가 생성되었습니다.');
}

function updateTextContent(int $fid, array $user): void {
    requireMethod('PUT');
    $uid = (int)$user['id'];

    $file = fetchAccessibleFile($fid, $uid);
    if (!$file) Response::notFound('파일을 찾을 수 없습니다.');
    assertWritable($file, $user);

    $originalName = (string)($file['original_name'] ?: $file['name']);
    $mime = (string)$file['mime_type'];
    $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $isText = str_starts_with($mime, 'text/') || in_array($ext, ['txt', 'csv', 'md', 'log', 'json', 'xml'], true);
    if (!$isText) {
        Response::error('텍스트 파일만 내용 수정이 가능합니다.');
    }

    $body = getJsonBody();
    if (!array_key_exists('content', $body)) {
        Response::error('수정할 텍스트 내용이 없습니다.');
    }

    $newContent = (string)$body['content'];
    $newName = isset($body['name'])
        ? Security::sanitizeString($body['name'], 255)
        : (string)$file['name'];
    if (!$newName) $newName = (string)$file['name'];

    $newType = isset($body['file_type'])
        ? Security::sanitizeString($body['file_type'], 20)
        : (string)$file['file_type'];
    if (!$newType) $newType = (string)$file['file_type'];

    $tmp = tempnam(sys_get_temp_dir(), 'txt_');
    if ($tmp === false) Response::serverError('임시 파일 생성에 실패했습니다.');

    try {
        file_put_contents($tmp, $newContent);
        $newSize = filesize($tmp);
        if ($newSize === false || $newSize > MAX_FILE_SIZE) {
            Response::error('파일 크기가 제한을 초과합니다.');
        }

        // 용량은 파일 소유자 기준으로 계산 (팀 파일을 다른 관리자가 수정하는 경우 포함)
        $quota = Database::fetch('SELECT storage_used, storage_quota FROM users WHERE id=?', [(int)$file['user_id']]);
        $oldSize = (int)$file['size'];
        $nextUsed = (int)$quota['storage_used'] - $oldSize + (int)$newSize;
        if ($nextUsed > (int)$quota['storage_quota']) {
            Response::error('저장 공간이 부족합니다.');
        }

        if (file_put_contents((string)$file['storage_path'], $newContent) === false) {
            Response::serverError('파일 저장에 실패했습니다.');
        }

        $checksum = hash_file('sha256', (string)$file['storage_path']);
        Database::query(
            'UPDATE files
             SET name=?, file_type=?, size=?, checksum=?, mime_type=?, version=version+1, updated_at=NOW()
             WHERE id=?',
            [$newName, $newType, (int)$newSize, $checksum, 'text/plain', $fid]
        );
        Database::query('UPDATE users SET storage_used=? WHERE id=?', [$nextUsed, (int)$file['user_id']]);

        Logger::log('FILE_TEXT_UPDATE', $uid, 'file', $fid, ['name' => $originalName]);
        Response::success(Database::fetch('SELECT * FROM files WHERE id=?', [$fid]), '텍스트 내용이 수정되었습니다.');
    } finally {
        @unlink($tmp);
    }
}

function deleteFile(int $fid, array $user): void {
    $uid  = (int)$user['id'];
    $file = fetchAccessibleFile($fid, $uid);
    if (!$file) Response::notFound('파일을 찾을 수 없습니다.');
    assertWritable($file, $user);

    $permanent = ($_GET['permanent'] ?? '0') === '1';

    if ($permanent) {
        FileManager::delete($file['storage_path'], $file['thumbnail_path']);
        Database::query('DELETE FROM files WHERE id=?', [$fid]);
        Database::query('UPDATE users SET storage_used=GREATEST(0, storage_used-?) WHERE id=?', [(int)$file['size'], (int)$file['user_id']]);
    } else {
        Database::query('UPDATE files SET deleted_at=NOW() WHERE id=?', [$fid]);
    }

    Logger::fileDelete($uid, $fid, $file['original_name']);
    Response::success(null, $permanent ? '파일이 영구 삭제되었습니다.' : '파일이 휴지통으로 이동되었습니다.');
}

function downloadFile(int $fid, int $uid, bool $inline): void {
    requireMethod('GET');
    $file = fetchAccessibleFile($fid, $uid);
    if (!$file) Response::notFound('파일을 찾을 수 없습니다.');

    // 마스킹 모드 (주민번호 마스킹 파일명만)
    Database::query('UPDATE files SET download_count=download_count+1, last_accessed=NOW() WHERE id=?', [$fid]);
    Logger::fileDownload($uid, $fid, $file['original_name']);

    // 썸네일 미리보기
    if ($inline && isset($_GET['thumb']) && $file['thumbnail_path'] && is_file($file['thumbnail_path'])) {
        FileManager::serve($file['thumbnail_path'], $file['name'] . '_thumb.jpg', 'image/jpeg', true);
    }

    FileManager::serve($file['storage_path'], $file['original_name'], $file['mime_type'], $inline);
}

function getVersions(int $fid, int $uid): void {
    $file = fetchAccessibleFile($fid, $uid);
    if (!$file) Response::notFound();

    $versions = Database::fetchAll(
        'SELECT fv.*, u.name as created_by_name
         FROM file_versions fv JOIN users u ON fv.created_by=u.id
         WHERE fv.file_id=? ORDER BY fv.version_number DESC',
        [$fid]
    );
    Response::success($versions);
}

function toggleFileStar(int $fid, array $user): void {
    requireMethod('POST');
    $uid  = (int)$user['id'];
    $file = fetchAccessibleFile($fid, $uid);
    if (!$file) Response::notFound();
    if (!empty($file['is_team'])) assertWritable($file, $user);

    $newVal = $file['is_starred'] ? 0 : 1;
    Database::query('UPDATE files SET is_starred=? WHERE id=?', [$newVal, $fid]);
    Response::success(['is_starred' => (bool)$newVal]);
}

function bulkOperation(array $user): void {
    requireMethod('POST');
    $uid     = (int)$user['id'];
    $body    = getJsonBody();
    $op      = $body['operation'] ?? '';
    $fileIds = array_map('intval', (array)($body['file_ids'] ?? []));
    $target  = isset($body['target_folder_id']) ? (int)$body['target_folder_id'] : null;

    if (empty($fileIds)) Response::error('파일을 선택해주세요.');
    if (count($fileIds) > 100) Response::error('한 번에 최대 100개까지 가능합니다.');

    $placeholders = implode(',', array_fill(0, count($fileIds), '?'));

    // 접근 가능 여부 확인 (본인 파일 또는 팀 공용)
    $rows = Database::fetchAll(
        "SELECT id, user_id, is_team FROM files WHERE id IN ($placeholders) AND (user_id=? OR is_team=1) AND deleted_at IS NULL",
        array_merge($fileIds, [$uid])
    );
    if (count($rows) !== count($fileIds)) Response::error('일부 파일에 접근 권한이 없습니다.', 403);

    // 쓰기 작업은 항목별 권한 확인 (팀 파일은 지사장 이상)
    foreach ($rows as $row) {
        if (!canWriteItem($row, $user)) {
            Response::forbidden('공용 자료실 파일이 포함되어 있습니다. 지사장 이상만 수정/삭제할 수 있습니다.');
        }
    }

    match ($op) {
        'move'   => bulkMove($fileIds, $target, $user, $placeholders),
        'delete' => bulkDelete($fileIds, $uid, $placeholders),
        'star'   => bulkStar($fileIds, 1, $placeholders),
        'unstar' => bulkStar($fileIds, 0, $placeholders),
        default  => Response::error('올바르지 않는 작업입니다.')
    };
}

function bulkMove(array $ids, ?int $target, array $user, string $ph): void {
    $uid = (int)$user['id'];
    $targetTeam = 0;
    if ($target) {
        $folder = fetchAccessibleFolder($target, $uid);
        if (!$folder) Response::error('대상 폴더를 찾을 수 없습니다.', 404);
        $targetTeam = !empty($folder['is_team']) ? 1 : 0;
        if ($targetTeam && !Auth::canManageTeam($user)) {
            Response::forbidden('공용 자료실로 이동은 지사장 이상만 가능합니다.');
        }
    }
    $p = array_merge([$target, $targetTeam], $ids);
    Database::query("UPDATE files SET folder_id=?, is_team=? WHERE id IN ($ph)", $p);
    Response::success(null, count($ids) . '개 파일이 이동되었습니다.');
}

function bulkDelete(array $ids, int $uid, string $ph): void {
    Database::query("UPDATE files SET deleted_at=NOW() WHERE id IN ($ph)", $ids);
    Response::success(null, count($ids) . '개 파일이 휴지통으로 이동되었습니다.');
}

function bulkStar(array $ids, int $val, string $ph): void {
    Database::query("UPDATE files SET is_starred=? WHERE id IN ($ph)", array_merge([$val], $ids));
    Response::success(null, '즐겨찾기가 ' . ($val ? '추가' : '해제') . '되었습니다.');
}

function replaceFile(int $fid, array $user): void {
    requireMethod('POST');
    Security::rateLimit('upload', RATE_LIMIT_UPLOAD);
    $uid = (int)$user['id'];

    $file = fetchAccessibleFile($fid, $uid);
    if (!$file) Response::notFound('파일을 찾을 수 없습니다.');
    assertWritable($file, $user);

    if (empty($_FILES['file'])) {
        Response::error('교체할 파일을 선택해주세요.');
    }

    $newName = isset($_POST['name'])
        ? Security::sanitizeString($_POST['name'], 255)
        : (string)$file['name'];
    if (!$newName) $newName = (string)$file['name'];

    $newType = isset($_POST['file_type'])
        ? Security::sanitizeString($_POST['file_type'], 20)
        : (string)$file['file_type'];
    if (!$newType) $newType = (string)$file['file_type'];

    $uploaded = $_FILES['file'];
    Security::validateFileUpload($uploaded);

    // 교체 후에는 교체한 사람이 새 소유자가 됨 (용량도 각자 정산)
    $oldOwnerId = (int)$file['user_id'];
    $quota = Database::fetch('SELECT storage_used, storage_quota FROM users WHERE id=?', [$uid]);
    $newSize = (int)$uploaded['size'];
    $oldSize = (int)$file['size'];
    $ownSizeToRemove = ($oldOwnerId === $uid) ? $oldSize : 0;
    $nextUsed = (int)$quota['storage_used'] - $ownSizeToRemove + $newSize;
    if ($nextUsed > (int)$quota['storage_quota']) {
        Response::error('저장 공간이 부족합니다.');
    }

    Database::beginTransaction();
    try {
        $saved = FileManager::save($uploaded, $uid, (int)$file['folder_id'], [
            'file_type' => $newType,
            'name' => $newName,
        ]);

        FileManager::delete((string)$file['storage_path'], $file['thumbnail_path'] ?: null);

        Database::query(
            'UPDATE files
             SET user_id=?, uuid=?, name=?, original_name=?, storage_path=?, size=?, mime_type=?, file_type=?,
                 checksum=?, thumbnail_path=?, version=version+1, updated_at=NOW()
             WHERE id=?',
            [
                $uid,
                $saved['uuid'],
                $saved['name'],
                $saved['original_name'],
                $saved['storage_path'],
                (int)$saved['size'],
                $saved['mime_type'],
                $saved['file_type'],
                $saved['checksum'],
                $saved['thumbnail_path'],
                $fid,
            ]
        );

        Database::query('UPDATE users SET storage_used=? WHERE id=?', [$nextUsed, $uid]);
        if ($oldOwnerId !== $uid) {
            Database::query('UPDATE users SET storage_used=GREATEST(0, storage_used-?) WHERE id=?', [$oldSize, $oldOwnerId]);
        }

        Database::commit();

        Logger::log('FILE_REPLACE', $uid, 'file', $fid, [
            'old_name' => $file['original_name'],
            'new_name' => $saved['original_name'],
        ]);

        Response::success(
            Database::fetch('SELECT * FROM files WHERE id=?', [$fid]),
            '파일이 수정되었습니다.'
        );
    } catch (\Throwable $e) {
        Database::rollback();
        throw $e;
    }
}
