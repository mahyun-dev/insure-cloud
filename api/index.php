<?php
/**
 * API Router
 * .htaccess → api/index.php
 * URL 패턴: /api/{resource}/{id?}/{action?}
 */

require_once __DIR__ . '/../config/config.php';

// 클래스 자동 로딩
spl_autoload_register(function (string $class) {
    $file = __DIR__ . '/../src/' . $class . '.php';
    if (file_exists($file)) require_once $file;
});

require_once __DIR__ . '/bootstrap.php';

$method   = $_SERVER['REQUEST_METHOD'];
$segments = getPathSegments();
$resource = $segments[0] ?? '';
$id       = $segments[1] ?? null;
$action   = $segments[2] ?? null;

try {
    match ($resource) {
        'auth'    => routeAuth($method, $id, $action),
        'folders' => routeFolders($method, $id, $action),
        'files'   => routeFiles($method, $id, $action),
        'search'  => routeSearch($method),
        'trash'   => routeTrash($method, $id, $action),
        'notes'   => routeNotes($method, $id),
        'shares'  => routeShares($method, $id),
        'stats'   => routeStats($method),
        'users'   => routeUsers($method, $id, $action),
        default   => Response::notFound('API 엔드포인트를 찾을 수 없습니다.')
    };
} catch (\PDOException $e) {
    if (APP_DEBUG) Response::serverError($e->getMessage());
    Response::serverError('데이터베이스 오류가 발생했습니다.');
} catch (\Throwable $e) {
    if (APP_DEBUG) Response::serverError($e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    Response::serverError();
}

// ─── Auth ─────────────────────────────────────────────────────────
function routeAuth(string $method, ?string $id, ?string $action): void {
    require_once __DIR__ . '/handlers/auth.php';
    handleAuth($method, $id, $action);
}

// ─── Folders ──────────────────────────────────────────────────────
function routeFolders(string $method, ?string $id, ?string $action): void {
    require_once __DIR__ . '/handlers/folders.php';
    handleFolders($method, $id, $action);
}

// ─── Files ────────────────────────────────────────────────────────
function routeFiles(string $method, ?string $id, ?string $action): void {
    require_once __DIR__ . '/handlers/files.php';
    handleFiles($method, $id, $action);
}

// ─── Users (팀원 관리) ────────────────────────────────────────────
function routeUsers(string $method, ?string $id, ?string $action): void {
    require_once __DIR__ . '/handlers/users.php';
    handleUsers($method, $id, $action);
}

// ─── Search ───────────────────────────────────────────────────────
function routeSearch(string $method): void {
    requireMethod('GET');
    Security::rateLimit('search', 30);
    $user = Auth::require();

    $q       = trim($_GET['q'] ?? '');
    $type    = $_GET['type'] ?? null;
    $folder  = isset($_GET['folder_id']) ? (int)$_GET['folder_id'] : null;
    $page    = max(1, (int)($_GET['page'] ?? 1));
    $perPage = min(50, max(10, (int)($_GET['per_page'] ?? 20)));
    $offset  = ($page - 1) * $perPage;

    if (strlen($q) < 1) Response::error('검색어를 입력해주세요.');
    if (mb_strlen($q) > 100) Response::error('검색어가 너무 깁니다.');

    $conditions = ['(f.user_id = ? OR f.is_team = 1)', 'f.deleted_at IS NULL'];
    $params     = [(int)$user['id']];

    // 파일명 검색
    $likeQ = '%' . $q . '%';
    $conditions[] = '(f.name LIKE ? OR f.original_name LIKE ?)';
    $params[] = $likeQ;
    $params[] = $likeQ;

    if ($type) { $conditions[] = 'f.file_type = ?'; $params[] = $type; }
    if ($folder) { $conditions[] = 'f.folder_id = ?'; $params[] = $folder; }

    $where     = implode(' AND ', $conditions);
    $countSql  = "SELECT COUNT(*) as cnt FROM files f WHERE $where";
    $total     = (int)Database::fetch($countSql, $params)['cnt'];

    $params[]  = $perPage;
    $params[]  = $offset;
    $files     = Database::fetchAll(
        "SELECT f.id, f.uuid, f.name, f.original_name, f.size, f.mime_type, f.file_type,
                f.is_starred, f.is_team, f.created_at, f.updated_at, f.thumbnail_path,
                fo.name as folder_name, fo.id as folder_id
         FROM files f
         LEFT JOIN folders fo ON f.folder_id = fo.id
         WHERE $where ORDER BY f.updated_at DESC LIMIT ? OFFSET ?",
        $params
    );

    // 고객 폴더 검색 (본인 폴더 + 팀 공용 폴더)
    $folderConditions = ['(user_id = ? OR is_team = 1)', 'deleted_at IS NULL'];
    $folderParams     = [(int)$user['id']];
    $folderConditions[] = '(name LIKE ? OR customer_name LIKE ?)';
    $folderParams[] = $likeQ;
    $folderParams[] = $likeQ;
    $folders = Database::fetchAll(
        "SELECT id, name, color, icon, is_customer_folder, is_team, customer_name, customer_birth,
                created_at, updated_at
         FROM folders WHERE " . implode(' AND ', $folderConditions) . " LIMIT 10",
        $folderParams
    );

    Response::success([
        'files'   => $files,
        'folders' => $folders,
        'total'   => $total,
        'page'    => $page,
        'per_page'=> $perPage,
        'pages'   => max(1, (int)ceil($total / $perPage)),
    ]);
}

// ─── Trash ────────────────────────────────────────────────────────
function routeTrash(string $method, ?string $id, ?string $action): void {
    require_once __DIR__ . '/handlers/trash.php';
    handleTrash($method, $id, $action);
}

// ─── Notes ────────────────────────────────────────────────────────
function routeNotes(string $method, ?string $id): void {
    require_once __DIR__ . '/handlers/notes.php';
    handleNotes($method, $id);
}

// ─── Shares ───────────────────────────────────────────────────────
function routeShares(string $method, ?string $id): void {
    require_once __DIR__ . '/handlers/shares.php';
    handleShares($method, $id);
}

// ─── Stats ────────────────────────────────────────────────────────
function routeStats(string $method): void {
    requireMethod('GET');
    $user = Auth::require();
    $uid  = (int)$user['id'];

    $storageInfo = Database::fetch(
        'SELECT storage_used, storage_quota FROM users WHERE id=?', [$uid]
    );
    $fileCount = Database::fetch(
        'SELECT COUNT(*) as cnt FROM files WHERE user_id=? AND deleted_at IS NULL', [$uid]
    );
    $folderCount = Database::fetch(
        'SELECT COUNT(*) as cnt FROM folders WHERE user_id=? AND deleted_at IS NULL', [$uid]
    );
    $recentFiles = Database::fetchAll(
        'SELECT id, uuid, name, original_name, size, mime_type, file_type, thumbnail_path,
                last_accessed, updated_at
         FROM files WHERE user_id=? AND deleted_at IS NULL
         ORDER BY COALESCE(last_accessed, updated_at) DESC LIMIT 8',
        [$uid]
    );
    $filesByType = Database::fetchAll(
        'SELECT file_type, COUNT(*) as cnt, SUM(size) as total_size
         FROM files WHERE user_id=? AND deleted_at IS NULL GROUP BY file_type',
        [$uid]
    );
    $trashCount = Database::fetch(
        'SELECT COUNT(*) as cnt FROM files WHERE user_id=? AND deleted_at IS NOT NULL', [$uid]
    );

    Response::success([
        'storage' => [
            'used'    => (int)$storageInfo['storage_used'],
            'quota'   => (int)$storageInfo['storage_quota'],
            'percent' => $storageInfo['storage_quota'] > 0
                ? round(($storageInfo['storage_used'] / $storageInfo['storage_quota']) * 100, 1)
                : 0,
        ],
        'counts' => [
            'files'   => (int)$fileCount['cnt'],
            'folders' => (int)$folderCount['cnt'],
            'trash'   => (int)$trashCount['cnt'],
        ],
        'recent_files'  => $recentFiles,
        'files_by_type' => $filesByType,
    ]);
}
