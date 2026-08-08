<?php
/**
 * API Bootstrap - 공통 초기화
 * 모든 api/ 파일에서 require_once
 */

// CORS (API 응답용)
header('Access-Control-Allow-Origin: ' . (APP_URL));
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, PATCH, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-CSRF-Token');
header('Access-Control-Allow-Credentials: true');
header('Access-Control-Max-Age: 86400');

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// JSON body 파싱
function getJsonBody(): array {
    $contentType = $_SERVER['CONTENT_TYPE'] ?? '';
    if (strpos($contentType, 'application/json') !== false) {
        $body = json_decode(file_get_contents('php://input'), true);
        return is_array($body) ? $body : [];
    }
    return $_POST;
}

// 요청 메서드 확인
function requireMethod(string ...$methods): void {
    if (!in_array($_SERVER['REQUEST_METHOD'], $methods, true)) {
        Response::methodNotAllowed();
    }
}

// URL 세그먼트 파싱
function getPathSegments(): array {
    $path    = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
    $base    = '/api/';
    $relPath = ltrim(substr($path, strpos($path, $base) + strlen($base)), '/');
    return array_values(array_filter(explode('/', $relPath)));
}

// 페이지네이션 요청 파라미터 (page / per_page / offset)
function paginationParams(int $defaultPerPage = 20, int $maxPerPage = 50, int $minPerPage = 10): array {
    $page    = max(1, (int)($_GET['page'] ?? 1));
    $perPage = min($maxPerPage, max($minPerPage, (int)($_GET['per_page'] ?? $defaultPerPage)));
    return ['page' => $page, 'per_page' => $perPage, 'offset' => ($page - 1) * $perPage];
}

// 페이지네이션 응답 메타 (total 기준)
function paginationMeta(int $total, array $pagination): array {
    return [
        'total'    => $total,
        'page'     => $pagination['page'],
        'per_page' => $pagination['per_page'],
        'pages'    => max(1, (int)ceil($total / $pagination['per_page'])),
    ];
}

// 정렬 요청 파라미터 (화이트리스트 컬럼 + 방향)
function sortParams(array $allowedColumns, string $defaultColumn = 'updated_at'): array {
    $col = in_array($_GET['sort'] ?? '', $allowedColumns, true) ? $_GET['sort'] : $defaultColumn;
    $dir = ($_GET['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
    return [$col, $dir];
}

// ─── 팀 자료실 접근 제어 헬퍼 ─────────────────────────────────────
// 읽기: 본인 소유 또는 팀 공용이면 가능
function fetchAccessibleItem(string $table, int $id, int $uid, bool $includeDeleted = false): ?array {
    $deletedCond = $includeDeleted ? 'deleted_at IS NOT NULL' : 'deleted_at IS NULL';
    $row = Database::fetch(
        "SELECT * FROM $table WHERE id=? AND (user_id=? OR is_team=1) AND $deletedCond",
        [$id, $uid]
    );
    return $row ?: null;
}

function fetchAccessibleFolder(int $fid, int $uid, bool $includeDeleted = false): ?array {
    return fetchAccessibleItem('folders', $fid, $uid, $includeDeleted);
}

function fetchAccessibleFile(int $fid, int $uid, bool $includeDeleted = false): ?array {
    return fetchAccessibleItem('files', $fid, $uid, $includeDeleted);
}

// 쓰기: 팀 공용 항목은 지사장 이상, 개인 항목은 소유자만
function canWriteItem(array $item, array $user): bool {
    if (!empty($item['is_team'])) return Auth::canManageTeam($user);
    return (int)$item['user_id'] === (int)$user['id'];
}

function assertWritable(array $item, array $user): void {
    if (!canWriteItem($item, $user)) {
        Response::forbidden(!empty($item['is_team'])
            ? '공용 자료실은 지사장 이상만 수정/삭제할 수 있습니다.'
            : '이 항목에 대한 권한이 없습니다.');
    }
}

// 즐겨찾기 토글 (folders / files 공통)
function respondToggleStar(string $table, array $item, array $user): void {
    if (!empty($item['is_team'])) assertWritable($item, $user);

    $newVal = $item['is_starred'] ? 0 : 1;
    Database::query("UPDATE $table SET is_starred=? WHERE id=?", [$newVal, (int)$item['id']]);
    Response::success(['is_starred' => (bool)$newVal]);
}

// 대상 폴더 접근 확인 후 팀 공용 여부 상속 (업로드/생성 공통)
function inheritTeamFlagFromFolder(
    ?int $folderId,
    int $uid,
    int $isTeam,
    string $forbiddenMessage,
    array $user,
    string $notFoundMessage = '폴더를 찾을 수 없습니다.'
): int {
    if ($folderId) {
        $folder = fetchAccessibleFolder($folderId, $uid);
        if (!$folder) Response::error($notFoundMessage, 404);
        if (!empty($folder['is_team'])) $isTeam = 1;
    }
    if ($isTeam && !Auth::canManageTeam($user)) {
        Response::forbidden($forbiddenMessage);
    }
    return $isTeam;
}
