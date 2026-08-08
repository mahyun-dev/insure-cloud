<?php
/**
 * Folders Handler
 * GET    /api/folders             → 폴더 목록
 * POST   /api/folders             → 폴더 생성
 * GET    /api/folders/{id}        → 폴더 상세 (하위 폴더+파일 포함)
 * PUT    /api/folders/{id}        → 폴더 수정
 * DELETE /api/folders/{id}        → 폴더 삭제 (휴지통)
 * POST   /api/folders/customer    → 신규 고객 폴더 일괄 생성
 * POST   /api/folders/{id}/star   → 즐겨찾기 토글
 */
function handleFolders(string $method, ?string $id, ?string $action): void {
    $user = Auth::require();
    $uid  = (int)$user['id'];

    // 특수 액션
    if ($method === 'POST' && $id === 'customer') {
        createCustomerFolder($uid);
        return;
    }

    if ($id && $action === 'star') {
        toggleFolderStar($method, (int)$id, $user);
        return;
    }

    if (!$id) {
        if ($method === 'GET') {
            if (($_GET['team'] ?? '') === '1') { listTeamFolders($user); return; }
            listFolders($uid);
            return;
        }
        if ($method === 'POST') { createFolder($user);     return; }
        Response::methodNotAllowed();
    }

    $fid = (int)$id;
    if ($method === 'GET')    { getFolder($fid, $user);    return; }
    if ($method === 'PUT')    { updateFolder($fid, $user); return; }
    if ($method === 'DELETE') { deleteFolder($fid, $user); return; }

    Response::methodNotAllowed();
}

// ─── 팀 공용 자료실 루트 폴더 목록 ─────────────────────────────────
function listTeamFolders(array $user): void {
    // 지사장 이상이 처음 방문하면 '템플릿' 폴더 자동 생성 (보장분석표 양식 보관용)
    if (Auth::canManageTeam($user)) {
        $tpl = Database::fetch(
            "SELECT id FROM folders WHERE is_team=1 AND parent_id IS NULL AND name='템플릿' AND deleted_at IS NULL LIMIT 1"
        );
        if (!$tpl) {
            Database::insert(
                'INSERT INTO folders (user_id, parent_id, name, color, icon, is_team) VALUES (?, NULL, ?, ?, ?, 1)',
                [(int)$user['id'], '템플릿', '#8B5CF6', 'template']
            );
        }
    }

    $folders = Database::fetchAll(
        "SELECT f.*, u.name as owner_name,
                (SELECT COUNT(*) FROM files fi WHERE fi.folder_id=f.id AND fi.deleted_at IS NULL) as file_count,
                (SELECT COUNT(*) FROM folders sf WHERE sf.parent_id=f.id AND sf.deleted_at IS NULL) as subfolder_count
         FROM folders f
         LEFT JOIN users u ON f.user_id=u.id
         WHERE f.is_team=1 AND f.parent_id IS NULL AND f.deleted_at IS NULL
         ORDER BY f.is_starred DESC, f.sort_order ASC, f.name ASC"
    );

    // 팀 자료실 루트에 직접 올린 파일
    $files = Database::fetchAll(
        "SELECT id, uuid, name, original_name, size, mime_type, file_type, is_starred, is_team,
                thumbnail_path, created_at, updated_at
         FROM files
         WHERE is_team=1 AND folder_id IS NULL AND deleted_at IS NULL
         ORDER BY updated_at DESC LIMIT 100"
    );

    Response::success([
        'folders'  => $folders,
        'files'    => $files,
        'can_edit' => Auth::canManageTeam($user),
    ]);
}

function listFolders(int $uid): void {
    $hasParentParam = array_key_exists('parent_id', $_GET);
    $parentRaw = $_GET['parent_id'] ?? null;
    $parentId = ($hasParentParam && $parentRaw !== '') ? (int)$parentRaw : null;
    $onlyCustomer = isset($_GET['customer']) && $_GET['customer'] === '1';
    $onlyCustomerCategory = isset($_GET['customer_category']) && $_GET['customer_category'] === '1';

    $cond   = ['f.user_id=?', 'f.is_team=0', 'f.deleted_at IS NULL'];
    $params = [$uid];

    if ($hasParentParam && $parentRaw !== '') {
        $cond[]   = 'f.parent_id=?';
        $params[] = $parentId;
    } elseif (!$onlyCustomer) {
        $cond[] = 'f.parent_id IS NULL';
    }

    if ($onlyCustomer) {
        $cond[]   = 'f.is_customer_folder=1';
    }
    if ($onlyCustomerCategory) {
        $cond[] = 'f.parent_id IS NULL';
        $cond[] = 'f.is_customer_folder=0';
        $cond[] = "(f.icon='customer_group' OR EXISTS (SELECT 1 FROM folders cf WHERE cf.parent_id=f.id AND cf.is_customer_folder=1 AND cf.deleted_at IS NULL))";
    }

    $where   = implode(' AND ', $cond);
    $folders = Database::fetchAll(
        "SELECT f.*,
                (SELECT COUNT(*) FROM files fi WHERE fi.folder_id=f.id AND fi.deleted_at IS NULL) as file_count,
                (SELECT COUNT(*) FROM folders sf WHERE sf.parent_id=f.id AND sf.deleted_at IS NULL) as subfolder_count,
                (SELECT n.content FROM notes n WHERE n.folder_id=f.id AND n.is_pinned=1 ORDER BY n.updated_at DESC LIMIT 1) as pinned_note
         FROM folders f
         WHERE $where
         ORDER BY f.is_starred DESC, f.sort_order ASC, f.name ASC",
        $params
    );

    Response::success($folders);
}

function createFolder(array $user): void {
    requireMethod('POST');
    Security::rateLimit('folder_create', 30);
    $uid = (int)$user['id'];

    $body     = getJsonBody();
    $name     = Security::sanitizeString($body['name'] ?? '', 255);
    $parentId = isset($body['parent_id']) && $body['parent_id'] !== '' && $body['parent_id'] !== null ? (int)$body['parent_id'] : null;
    $color    = $body['color'] ?? '#4F81C7';
    $icon     = Security::sanitizeString($body['icon'] ?? 'folder', 50);
    $isTeam   = !empty($body['is_team']) ? 1 : 0;

    if (!$name) Response::error('폴더 이름을 입력해주세요.');
    if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $color)) $color = '#4F81C7';

    // 부모 폴더 접근 확인 + 팀 여부 상속
    if ($parentId) {
        $parent = fetchAccessibleFolder($parentId, $uid);
        if (!$parent) Response::error('상위 폴더를 찾을 수 없습니다.', 404);
        if (!empty($parent['is_team'])) $isTeam = 1;
    }

    // 팀 공용 폴더 생성은 지사장 이상만
    if ($isTeam && !Auth::canManageTeam($user)) {
        Response::forbidden('공용 자료실에 폴더를 만들려면 지사장 이상 직급이 필요합니다.');
    }

    // 동일 위치 중복 이름 확인 (팀 폴더는 전체 범위, 개인 폴더는 본인 범위)
    if ($isTeam) {
        $dup = Database::fetch(
            'SELECT id FROM folders WHERE is_team=1 AND parent_id' .
            ($parentId ? '=?' : ' IS NULL') . ' AND name=? AND deleted_at IS NULL',
            $parentId ? [$parentId, $name] : [$name]
        );
    } else {
        $dup = Database::fetch(
            'SELECT id FROM folders WHERE user_id=? AND is_team=0 AND parent_id' .
            ($parentId ? '=?' : ' IS NULL') . ' AND name=? AND deleted_at IS NULL',
            $parentId ? [$uid, $parentId, $name] : [$uid, $name]
        );
    }
    if ($dup) Response::error("'{$name}' 이름의 폴더가 이미 존재합니다.");

    $fid = Database::insert(
        'INSERT INTO folders (user_id, parent_id, name, color, icon, is_team) VALUES (?,?,?,?,?,?)',
        [$uid, $parentId, $name, $color, $icon, $isTeam]
    );

    Logger::folderCreate($uid, (int)$fid, $name);
    Response::created(
        Database::fetch('SELECT * FROM folders WHERE id=?', [(int)$fid]),
        '폴더가 생성되었습니다.'
    );
}

function createCustomerFolder(int $uid): void {
    requireMethod('POST');
    $body         = getJsonBody();
    $customerName = Security::sanitizeString($body['customer_name'] ?? '', 100);
    $birth        = Security::sanitizeString($body['birth'] ?? '', 10);
    $phone        = Security::sanitizeString($body['phone'] ?? '', 20);
    $parentId     = isset($body['parent_id']) && $body['parent_id'] !== '' ? (int)$body['parent_id'] : null;
    $categoryName = Security::sanitizeString($body['category_name'] ?? '', 100);
    $templateFileId = isset($body['analysis_template_file_id']) ? (int)$body['analysis_template_file_id'] : null;
    $color        = $body['color'] ?? '#4F81C7';

    if (!$customerName) Response::error('고객 이름을 입력해주세요.');
    if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $color)) $color = '#4F81C7';

    // 카테고리명이 전달되었고 parent_id가 없으면 루트 카테고리 폴더를 자동 사용/생성
    if ($parentId === null && $categoryName) {
        $existingCategory = Database::fetch(
            'SELECT id FROM folders
             WHERE user_id=? AND parent_id IS NULL AND is_customer_folder=0 AND name=? AND deleted_at IS NULL
             LIMIT 1',
            [$uid, $categoryName]
        );
        if ($existingCategory) {
            $parentId = (int)$existingCategory['id'];
        } else {
            $parentId = (int)Database::insert(
                'INSERT INTO folders (user_id, parent_id, name, color, icon, is_customer_folder)
                 VALUES (?, NULL, ?, ?, ?, 0)',
                [$uid, $categoryName, '#64748B', 'customer_group']
            );
        }
    }

    // 부모 폴더 소유권 확인
    if ($parentId !== null) {
        $parent = Database::fetch(
            'SELECT id FROM folders WHERE id=? AND user_id=? AND deleted_at IS NULL',
            [$parentId, $uid]
        );
        if (!$parent) Response::error('상위 분류 폴더를 찾을 수 없습니다.', 404);
    }

    // 기초 폴더명 생성 (이름_생년월일)
    $folderName = $birth ? "{$customerName}_{$birth}" : $customerName;

    // 중복 확인
    $dupSql = 'SELECT id FROM folders WHERE user_id=? AND name=? AND deleted_at IS NULL AND parent_id';
    $dupParams = [$uid, $folderName];
    if ($parentId === null) {
        $dupSql .= ' IS NULL';
    } else {
        $dupSql .= '=?';
        $dupParams[] = $parentId;
    }
    $dup = Database::fetch($dupSql, $dupParams);
    if ($dup) Response::error("'{$folderName}' 고객 폴더가 이미 존재합니다.");

    Database::beginTransaction();
    try {
        // 루트 고객 폴더 생성
        $rootId = Database::insert(
            'INSERT INTO folders (user_id, parent_id, name, color, icon, is_customer_folder,
                                  customer_name, customer_birth, customer_phone)
             VALUES (?, ?, ?, ?, ?,1,?,?,?)',
            [$uid, $parentId, $folderName, $color, 'person', $customerName, $birth, $phone]
        );

        // 표준 하위 폴더 생성 (인적사항/보장분석은 파일로 생성)
        $subFolders = [
            ['3.제안서', '#66BB6A', 'description'],
            ['4.청약서', '#FFA726', 'assignment'],
            ['5.기타자료', '#AB47BC', 'folder'],
        ];

        foreach ($subFolders as [$name, $subColor, $icon]) {
            Database::insert(
                'INSERT INTO folders (user_id, parent_id, name, color, icon) VALUES (?,?,?,?,?)',
                [$uid, (int)$rootId, $name, $subColor, $icon]
            );
        }

        $generatedSize = 0;
        $generatedSize += createCustomerInfoTextFile($uid, (int)$rootId, $customerName, $birth, $phone);
        $generatedSize += createAnalysisExcelFile($uid, (int)$rootId, $templateFileId);
        if ($generatedSize > 0) {
            Database::query('UPDATE users SET storage_used=storage_used+? WHERE id=?', [$generatedSize, $uid]);
        }

        Database::commit();
        Logger::folderCreate($uid, (int)$rootId, $folderName);

        $created = Database::fetch(
            'SELECT f.*,
                    (SELECT COUNT(*) FROM folders sf WHERE sf.parent_id=f.id) as subfolder_count
             FROM folders f WHERE f.id=?',
            [(int)$rootId]
        );
        Response::created($created, "'{$customerName}' 고객 폴더가 생성되었습니다.");

    } catch (\Throwable $e) {
        Database::rollback();
        throw $e;
    }
}

function createCustomerInfoTextFile(int $uid, int $folderId, string $customerName, string $birth, string $phone): int {
    $lines = [
        '고객명: ' . $customerName,
        '생년월일: ' . ($birth ?: ''),
        '연락처: ' . ($phone ?: ''),
        '',
        '메모:',
    ];
    $content = implode("\n", $lines) . "\n";

    return createGeneratedFileRecord(
        $uid,
        $folderId,
        '1.인적사항',
        '인적사항.txt',
        'txt',
        'text/plain',
        '인적사항',
        $content
    );
}

function createAnalysisExcelFile(int $uid, int $folderId, ?int $templateFileId = null): int {
    $template = null;

    // 0순위: 명시적으로 지정된 템플릿 파일
    if ($templateFileId) {
        $template = Database::fetch(
            'SELECT * FROM files WHERE id=? AND (user_id=? OR is_team=1) AND deleted_at IS NULL LIMIT 1',
            [$templateFileId, $uid]
        );
    }

    // 1순위: '템플릿' 폴더(공용 자료실 또는 개인) 안의 보장분석 엑셀 파일
    if (!$template) {
        $template = Database::fetch(
            "SELECT f.* FROM files f
             JOIN folders fo ON f.folder_id=fo.id
             WHERE fo.name='템플릿' AND (fo.is_team=1 OR fo.user_id=?)
               AND fo.deleted_at IS NULL AND f.deleted_at IS NULL
               AND (f.original_name LIKE '%.xlsx' OR f.original_name LIKE '%.xls')
               AND (f.name LIKE '%보장분석%' OR f.original_name LIKE '%보장분석%' OR f.file_type='보장분석표')
             ORDER BY fo.is_team DESC, f.updated_at DESC LIMIT 1",
            [$uid]
        );
    }

    // 2순위: 공용 자료실 어딘가의 보장분석표
    if (!$template) {
        $template = Database::fetch(
            "SELECT * FROM files
             WHERE is_team=1 AND deleted_at IS NULL AND file_type='보장분석표'
               AND (original_name LIKE '%.xlsx' OR original_name LIKE '%.xls')
             ORDER BY updated_at DESC LIMIT 1"
        );
    }

    // 3순위: 본인 파일 중 '빈'/'템플릿' 이름의 보장분석표
    if (!$template) {
        $template = Database::fetch(
            'SELECT * FROM files
             WHERE user_id=? AND deleted_at IS NULL AND file_type=\'보장분석표\'
               AND (name LIKE ? OR original_name LIKE ? OR name LIKE ? OR original_name LIKE ?)
             ORDER BY updated_at DESC LIMIT 1',
            [$uid, '%빈%', '%빈%', '%템플릿%', '%템플릿%']
        );
    }

    if (!$template) {
        $template = Database::fetch(
            'SELECT * FROM files
             WHERE user_id=? AND deleted_at IS NULL AND file_type=\'보장분석표\'
             ORDER BY updated_at DESC LIMIT 1',
            [$uid]
        );
    }

    $bytes = null;
    $ext   = 'xlsx';
    $mime  = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    if ($template && !empty($template['storage_path']) && is_file($template['storage_path'])) {
        $bytes  = file_get_contents($template['storage_path']);
        $srcExt = strtolower(pathinfo((string)$template['original_name'], PATHINFO_EXTENSION));
        if ($srcExt === 'xls') {
            $ext  = 'xls';
            $mime = 'application/vnd.ms-excel';
        }
    }
    if ($bytes === null || $bytes === false || $bytes === '') {
        $bytes = generateBlankXlsxBytes();
        $ext   = 'xlsx';
        $mime  = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    }
    if ($bytes === null || $bytes === false) {
        $bytes = '';
    }

    return createGeneratedFileRecord(
        $uid,
        $folderId,
        '2.보장분석표',
        '보장분석표.' . $ext,
        $ext,
        $mime,
        '보장분석표',
        $bytes
    );
}

function createGeneratedFileRecord(
    int $uid,
    int $folderId,
    string $name,
    string $originalName,
    string $ext,
    string $mime,
    string $fileType,
    string $content
): int {
    $uuid = Security::generateUuid();
    $storagePath = Security::buildStoragePath($uid, $uuid, $ext);
    $dir = dirname($storagePath);

    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
        @file_put_contents($dir . '/.htaccess', "Options -Indexes\nphp_flag engine off\ndeny from all\n");
    }

    file_put_contents($storagePath, $content);
    $size = filesize($storagePath);
    $checksum = hash_file('sha256', $storagePath);

    Database::insert(
        'INSERT INTO files (user_id, folder_id, uuid, name, original_name, storage_path,
                            size, mime_type, file_type, checksum, thumbnail_path)
         VALUES (?,?,?,?,?,?,?,?,?,?,NULL)',
        [$uid, $folderId, $uuid, $name, $originalName, $storagePath, $size, $mime, $fileType, $checksum]
    );

    return (int)$size;
}

function generateBlankXlsxBytes(): ?string {
    if (!class_exists('ZipArchive')) {
        return null;
    }

    $tmp = tempnam(sys_get_temp_dir(), 'xlsx_');
    if ($tmp === false) {
        return null;
    }

    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        @unlink($tmp);
        return null;
    }

    $zip->addFromString('[Content_Types].xml',
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
        . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
        . '<Default Extension="xml" ContentType="application/xml"/>'
        . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
        . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
        . '</Types>'
    );
    $zip->addFromString('_rels/.rels',
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
        . '</Relationships>'
    );
    $zip->addFromString('xl/workbook.xml',
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
        . '<sheets><sheet name="보장분석표" sheetId="1" r:id="rId1"/></sheets>'
        . '</workbook>'
    );
    $zip->addFromString('xl/_rels/workbook.xml.rels',
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
        . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
        . '</Relationships>'
    );
    $zip->addFromString('xl/worksheets/sheet1.xml',
        '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
        . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
        . '<sheetData/>'
        . '</worksheet>'
    );

    $zip->close();
    $bytes = file_get_contents($tmp);
    @unlink($tmp);

    return $bytes === false ? null : $bytes;
}

function getFolder(int $fid, array $user): void {
    $uid    = (int)$user['id'];
    $folder = fetchAccessibleFolder($fid, $uid);
    if (!$folder) Response::notFound('폴더를 찾을 수 없습니다.');

    $isTeam = !empty($folder['is_team']);

    // 하위 폴더 (팀 폴더는 소유자 무관하게 전체)
    $subFolders = Database::fetchAll(
        'SELECT f.*,
                (SELECT COUNT(*) FROM files fi WHERE fi.folder_id=f.id AND fi.deleted_at IS NULL) as file_count
         FROM folders f WHERE f.parent_id=? AND f.deleted_at IS NULL ORDER BY f.sort_order, f.name',
        [$fid]
    );

    // 파일 목록
    $page    = max(1, (int)($_GET['page'] ?? 1));
    $perPage = min(100, max(10, (int)($_GET['per_page'] ?? 30)));
    $offset  = ($page - 1) * $perPage;
    $sortCol = in_array($_GET['sort'] ?? '', ['name','size','created_at','updated_at']) ? $_GET['sort'] : 'updated_at';
    $sortDir = ($_GET['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
    $typeFilter = $_GET['type'] ?? null;

    // 팀 폴더 안의 파일은 모두에게 보임, 개인 폴더는 본인 것만
    $fCond   = ['folder_id=?', 'deleted_at IS NULL'];
    $fParams = [$fid];
    if (!$isTeam) { array_unshift($fCond, 'user_id=?'); array_unshift($fParams, $uid); }
    if ($typeFilter) { $fCond[] = 'file_type=?'; $fParams[] = $typeFilter; }
    $fWhere = implode(' AND ', $fCond);

    $totalFiles = (int)Database::fetch("SELECT COUNT(*) as cnt FROM files WHERE $fWhere", $fParams)['cnt'];
    $fParams[]  = $perPage;
    $fParams[]  = $offset;
    $files = Database::fetchAll(
        "SELECT id, uuid, name, original_name, size, mime_type, file_type, is_starred, is_team,
                thumbnail_path, created_at, updated_at, download_count, version
         FROM files WHERE $fWhere ORDER BY {$sortCol} {$sortDir} LIMIT ? OFFSET ?",
        $fParams
    );

    // 핀 메모
    $notes = Database::fetchAll(
        'SELECT * FROM notes WHERE folder_id=? AND user_id=? ORDER BY is_pinned DESC, updated_at DESC',
        [$fid, $uid]
    );

    // 브레드크럼 (경로)
    $breadcrumb = [];
    $cur = $folder;
    while ($cur) {
        array_unshift($breadcrumb, ['id' => $cur['id'], 'name' => $cur['name']]);
        if ($cur['parent_id']) {
            $cur = Database::fetch(
                'SELECT id, name, parent_id FROM folders WHERE id=?', [(int)$cur['parent_id']]
            );
        } else {
            $cur = null;
        }
    }

    Response::success([
        'folder'     => $folder,
        'subfolders' => $subFolders,
        'files'      => $files,
        'total_files'=> $totalFiles,
        'page'       => $page,
        'per_page'   => $perPage,
        'pages'      => max(1, (int)ceil($totalFiles / $perPage)),
        'notes'      => $notes,
        'breadcrumb' => $breadcrumb,
        'can_edit'   => canWriteItem($folder, $user),
    ]);
}

function updateFolder(int $fid, array $user): void {
    requireMethod('PUT');
    $uid    = (int)$user['id'];
    $folder = fetchAccessibleFolder($fid, $uid);
    if (!$folder) Response::notFound('폴더를 찾을 수 없습니다.');
    assertWritable($folder, $user);

    $body  = getJsonBody();
    $name  = isset($body['name']) ? Security::sanitizeString($body['name'], 255) : $folder['name'];
    $color = isset($body['color']) && preg_match('/^#[0-9A-Fa-f]{6}$/', $body['color']) ? $body['color'] : $folder['color'];
    $icon  = isset($body['icon']) ? Security::sanitizeString($body['icon'], 50) : $folder['icon'];
    $customerName  = isset($body['customer_name']) ? Security::sanitizeString($body['customer_name'], 100) : $folder['customer_name'];
    $customerBirth = isset($body['customer_birth']) ? Security::sanitizeString($body['customer_birth'], 10) : $folder['customer_birth'];
    $customerPhone = isset($body['customer_phone']) ? Security::sanitizeString($body['customer_phone'], 20) : $folder['customer_phone'];

    if (!$name) Response::error('폴더 이름을 입력해주세요.');

    Database::query(
        'UPDATE folders SET name=?, color=?, icon=?, customer_name=?, customer_birth=?, customer_phone=? WHERE id=?',
        [$name, $color, $icon, $customerName, $customerBirth, $customerPhone, $fid]
    );

    Response::success(
        Database::fetch('SELECT * FROM folders WHERE id=?', [$fid]),
        '폴더가 수정되었습니다.'
    );
}

function deleteFolder(int $fid, array $user): void {
    requireMethod('DELETE');
    $uid    = (int)$user['id'];
    $folder = fetchAccessibleFolder($fid, $uid);
    if (!$folder) Response::notFound('폴더를 찾을 수 없습니다.');
    assertWritable($folder, $user);

    $permanent = ($_GET['permanent'] ?? '0') === '1';

    if ($permanent) {
        // 영구 삭제 - 하위 파일도 모두 삭제
        $files = Database::fetchAll(
            'SELECT storage_path, thumbnail_path FROM files WHERE folder_id=?', [$fid]
        );
        Database::query('DELETE FROM folders WHERE id=?', [$fid]);
        foreach ($files as $f) {
            FileManager::delete($f['storage_path'], $f['thumbnail_path']);
        }
    } else {
        // 소프트 삭제 (휴지통)
        Database::query('UPDATE folders SET deleted_at=NOW() WHERE id=?', [$fid]);
        Database::query(
            'UPDATE files SET deleted_at=NOW() WHERE folder_id=? AND deleted_at IS NULL', [$fid]
        );
    }

    Logger::folderDelete($uid, $fid, $folder['name']);
    Response::success(null, $permanent ? '폴더가 영구 삭제되었습니다.' : '폴더가 휴지통으로 이동되었습니다.');
}

function toggleFolderStar(string $method, int $fid, array $user): void {
    requireMethod('POST');
    $uid    = (int)$user['id'];
    $folder = fetchAccessibleFolder($fid, $uid);
    if (!$folder) Response::notFound();
    if (!empty($folder['is_team'])) assertWritable($folder, $user);

    $newVal = $folder['is_starred'] ? 0 : 1;
    Database::query('UPDATE folders SET is_starred=? WHERE id=?', [$newVal, $fid]);
    Response::success(['is_starred' => (bool)$newVal]);
}
