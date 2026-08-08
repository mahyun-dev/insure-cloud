<?php
/**
 * API Bootstrap - 공통 초기화
 * 모든 api/ 파일에서 require_once
 */

// 비밀키(JWT_SECRET/STORAGE_KEY)가 설정되지 않았다면 요청을 처리하지 않는다
ic_assert_secrets();

// CORS (허용 목록에 있는 Origin만 반영)
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && in_array($origin, ALLOWED_ORIGINS, true)) {
    header('Access-Control-Allow-Origin: ' . $origin);
    header('Vary: Origin');
    header('Access-Control-Allow-Credentials: true');
}
header('Access-Control-Allow-Methods: GET, POST, PUT, DELETE, PATCH, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization, X-CSRF-Token, X-Share-Password');
header('Access-Control-Max-Age: 86400');

// 보안 헤더 (토큰이 담긴 URL이 Referer로 유출되는 것을 막고 스니핑/프레이밍 방지)
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');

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

// ─── 팀 자료실 접근 제어 헬퍼 ─────────────────────────────────────
// 읽기: 본인 소유 또는 팀 공용이면 가능
function fetchAccessibleFolder(int $fid, int $uid, bool $includeDeleted = false): ?array {
    $deletedCond = $includeDeleted ? 'deleted_at IS NOT NULL' : 'deleted_at IS NULL';
    $row = Database::fetch(
        "SELECT * FROM folders WHERE id=? AND (user_id=? OR is_team=1) AND $deletedCond",
        [$fid, $uid]
    );
    return $row ?: null;
}

function fetchAccessibleFile(int $fid, int $uid, bool $includeDeleted = false): ?array {
    $deletedCond = $includeDeleted ? 'deleted_at IS NOT NULL' : 'deleted_at IS NULL';
    $row = Database::fetch(
        "SELECT * FROM files WHERE id=? AND (user_id=? OR is_team=1) AND $deletedCond",
        [$fid, $uid]
    );
    return $row ?: null;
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
