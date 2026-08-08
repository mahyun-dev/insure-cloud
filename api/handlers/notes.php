<?php
/**
 * Notes Handler - 고객 메모
 */
function handleNotes(string $method, ?string $id): void {
    $user = Auth::require();
    $uid  = (int)$user['id'];

    if (!$id) {
        if ($method === 'GET')  { listNotes($uid);   return; }
        if ($method === 'POST') { createNote($uid);  return; }
        Response::methodNotAllowed();
    }

    $nid = (int)$id;
    if ($method === 'PUT')    { updateNote($nid, $uid); return; }
    if ($method === 'DELETE') { deleteNote($nid, $uid); return; }

    Response::methodNotAllowed();
}

function listNotes(int $uid): void {
    $folderId = isset($_GET['folder_id']) ? (int)$_GET['folder_id'] : null;
    $cond   = ['user_id=?'];
    $params = [$uid];
    if ($folderId) { $cond[] = 'folder_id=?'; $params[] = $folderId; }

    $notes = Database::fetchAll(
        'SELECT * FROM notes WHERE ' . implode(' AND ', $cond) . ' ORDER BY is_pinned DESC, updated_at DESC',
        $params
    );
    Response::success($notes);
}

function createNote(int $uid): void {
    $body     = getJsonBody();
    $content  = Security::sanitizeString($body['content'] ?? '', 2000);
    $folderId = isset($body['folder_id']) ? (int)$body['folder_id'] : null;
    $pinned   = !empty($body['is_pinned']) ? 1 : 0;
    $color    = $body['color'] ?? '#FFFDE7';

    if (!$content) Response::error('메모 내용을 입력해주세요.');
    if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $color)) $color = '#FFFDE7';

    if ($folderId) {
        $folder = Database::fetch(
            'SELECT id FROM folders WHERE id=? AND user_id=? AND deleted_at IS NULL', [$folderId, $uid]
        );
        if (!$folder) Response::error('폴더를 찾을 수 없습니다.', 404);
    }

    $nid = Database::insert(
        'INSERT INTO notes (user_id, folder_id, content, is_pinned, color) VALUES (?,?,?,?,?)',
        [$uid, $folderId, $content, $pinned, $color]
    );
    Response::created(Database::fetch('SELECT * FROM notes WHERE id=?', [(int)$nid]), '메모가 저장되었습니다.');
}

function updateNote(int $nid, int $uid): void {
    $note = Database::fetch('SELECT * FROM notes WHERE id=? AND user_id=?', [$nid, $uid]);
    if (!$note) Response::notFound('메모를 찾을 수 없습니다.');

    $body    = getJsonBody();
    $content = isset($body['content']) ? Security::sanitizeString($body['content'], 2000) : $note['content'];
    $pinned  = array_key_exists('is_pinned', $body) ? (int)(bool)$body['is_pinned'] : $note['is_pinned'];
    $color   = (isset($body['color']) && preg_match('/^#[0-9A-Fa-f]{6}$/', $body['color'])) ? $body['color'] : $note['color'];

    Database::query(
        'UPDATE notes SET content=?, is_pinned=?, color=? WHERE id=?',
        [$content, $pinned, $color, $nid]
    );
    Response::success(Database::fetch('SELECT * FROM notes WHERE id=?', [$nid]), '메모가 수정되었습니다.');
}

function deleteNote(int $nid, int $uid): void {
    $note = Database::fetch('SELECT id FROM notes WHERE id=? AND user_id=?', [$nid, $uid]);
    if (!$note) Response::notFound();
    Database::query('DELETE FROM notes WHERE id=?', [$nid]);
    Response::success(null, '메모가 삭제되었습니다.');
}
