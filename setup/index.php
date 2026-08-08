<?php
/**
 * 웹 설치 마법사 — 브라우저에서 DB 설정 후 테이블 생성
 * 설치가 완료된 후엔 guard.php가 이 페이지를 404로 차단한다.
 */
require_once __DIR__ . '/guard.php';

$step  = (int)($_POST['step'] ?? $_GET['step'] ?? 0);
$error = '';
$done  = false;

if ($step === 2 && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $dbHost = trim($_POST['db_host'] ?? 'localhost');
    $dbName = trim($_POST['db_name'] ?? '');
    $dbUser = trim($_POST['db_user'] ?? '');
    $dbPass = $_POST['db_pass'] ?? '';
    $appUrl = rtrim(trim($_POST['app_url'] ?? ''), '/');
    $jwtSec = bin2hex(random_bytes(32));
    $stoKey = bin2hex(random_bytes(16));

    if (!$dbName || !$dbUser) { $error = 'DB 이름과 사용자명을 입력해주세요.'; goto render; }

    // 식별자는 SQL에 그대로 삽입되므로 허용 문자를 제한한다.
    if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $dbName)) {
        $error = 'DB 이름은 영문, 숫자, 밑줄(_)만 사용할 수 있습니다.'; goto render;
    }
    if (!preg_match('/^[A-Za-z0-9_.\-]{1,64}$/', $dbUser)) {
        $error = 'DB 사용자명 형식이 올바르지 않습니다.'; goto render;
    }
    if (!preg_match('/^[A-Za-z0-9_.\-]{1,255}$/', $dbHost)) {
        $error = 'DB 호스트 형식이 올바르지 않습니다.'; goto render;
    }
    if ($appUrl !== '' && !filter_var($appUrl, FILTER_VALIDATE_URL)) {
        $error = '앱 URL 형식이 올바르지 않습니다.'; goto render;
    }

    // DB 연결 테스트
    try {
        $pdo = new PDO("mysql:host={$dbHost};charset=utf8mb4", $dbUser, $dbPass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION
        ]);
    } catch (\PDOException $e) {
        $error = 'DB 연결 실패: ' . $e->getMessage();
        goto render;
    }

    // DB 생성 (없으면)
    try {
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec("USE `{$dbName}`");
    } catch (\PDOException $e) {
        $error = 'DB 생성/선택 실패: ' . $e->getMessage();
        goto render;
    }

    // 스키마 실행
    $schema = file_get_contents(__DIR__ . '/../database/schema.sql');
    if (!$schema) { $error = 'schema.sql 파일을 찾을 수 없습니다.'; goto render; }

    try {
        foreach (array_filter(array_map('trim', explode(';', $schema))) as $sql) {
            if ($sql) $pdo->exec($sql);
        }
    } catch (\PDOException $e) {
        $error = '테이블 생성 실패: ' . $e->getMessage();
        goto render;
    }

    // 비밀정보는 config.php가 아니라 config.local.php 에 쓴다 (VCS 제외 대상)
    $localPath = __DIR__ . '/../config/config.local.php';
    $lines = [
        '<?php',
        '// InsureCloud 로컬 설정 — 설치 마법사가 생성함 (' . date('Y-m-d H:i:s') . ')',
        '// 비밀정보가 담긴 파일입니다. Git에 추가하거나 공개하지 마세요.',
        '',
    ];
    foreach ([
        'APP_URL'     => $appUrl,
        'DB_HOST'     => $dbHost,
        'DB_NAME'     => $dbName,
        'DB_USER'     => $dbUser,
        'DB_PASS'     => $dbPass,
        'JWT_SECRET'  => $jwtSec,
        'STORAGE_KEY' => $stoKey,
    ] as $name => $value) {
        $lines[] = sprintf('define(%s, %s);', var_export($name, true), var_export($value, true));
    }
    $lines[] = "define('APP_DEBUG', false);";
    $lines[] = '';

    if (!file_put_contents($localPath, implode("\n", $lines))) {
        $error = 'config/config.local.php 쓰기 실패. FTP로 직접 생성해주세요 (config.local.example.php 참고).';
        goto render;
    }
    @chmod($localPath, 0600);

    // 업로드 디렉토리 생성
    $uploadDir = __DIR__ . '/../uploads/';
    if (!is_dir($uploadDir)) {
        mkdir($uploadDir, 0750, true);
    }

    // 관리자 계정 생성 (입력값 있으면)
    $adminEmail = trim($_POST['admin_email'] ?? '');
    $adminPass  = $_POST['admin_pass'] ?? '';
    $adminName  = trim($_POST['admin_name'] ?? '관리자');

    if ($adminEmail && $adminPass) {
        if (!filter_var($adminEmail, FILTER_VALIDATE_EMAIL)) {
            $error = '관리자 이메일 형식이 올바르지 않습니다.'; goto render;
        }
        if (strlen($adminPass) < 8) {
            $error = '관리자 비밀번호는 8자 이상이어야 합니다.'; goto render;
        }
        $hash = password_hash($adminPass, PASSWORD_BCRYPT, ['cost' => 12]);
        try {
            $pdo->prepare("INSERT INTO users (email, password_hash, name, role, `rank`) VALUES (?,?,?,?,?)")
                ->execute([$adminEmail, $hash, $adminName, 'admin', '관리자']);
        } catch (\PDOException $e) {
            // 이미 존재하면 무시
        }
    }

    $done = true;
}

render:
?>
<!DOCTYPE html>
<html lang="ko">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>InsureCloud 설치</title>
  <style>
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    body { font-family: -apple-system, BlinkMacSystemFont, 'Apple SD Gothic Neo', sans-serif;
           min-height: 100vh; background: #0F172A; display: flex; align-items: center; justify-content: center; padding: 20px; }
    .card { background: #1E293B; border-radius: 20px; padding: 40px; max-width: 520px; width: 100%;
            box-shadow: 0 20px 60px rgba(0,0,0,.5); border: 1px solid #2D3B55; }
    .logo { display: flex; align-items: center; gap: 10px; margin-bottom: 32px; }
    .logo svg { width: 40px; height: 40px; }
    .logo span { font-size: 22px; font-weight: 800; color: #60A5FA; }
    h2 { font-size: 20px; font-weight: 700; color: #F1F5F9; margin-bottom: 8px; }
    p { font-size: 14px; color: #94A3B8; margin-bottom: 24px; }
    .form-group { margin-bottom: 16px; }
    label { display: block; font-size: 13px; font-weight: 600; color: #94A3B8; margin-bottom: 6px; }
    input { width: 100%; padding: 12px 16px; background: #0F172A; border: 1.5px solid #2D3B55;
            border-radius: 10px; color: #F1F5F9; font-size: 15px; outline: none; }
    input:focus { border-color: #2563EB; }
    .btn { width: 100%; padding: 16px; border-radius: 12px; background: #2563EB; color: white;
           font-size: 16px; font-weight: 700; cursor: pointer; border: none; margin-top: 8px; }
    .btn:hover { background: #1D4ED8; }
    .error { background: rgba(239,68,68,.15); border: 1px solid rgba(239,68,68,.3); color: #FCA5A5;
             padding: 12px 16px; border-radius: 10px; font-size: 14px; margin-bottom: 16px; }
    .success { background: rgba(34,197,94,.15); border: 1px solid rgba(34,197,94,.3); color: #86EFAC;
               padding: 16px; border-radius: 10px; font-size: 14px; margin-bottom: 16px; line-height: 1.6; }
    .divider { border: none; border-top: 1px solid #2D3B55; margin: 24px 0; }
    .section-title { font-size: 12px; font-weight: 700; color: #64748B; text-transform: uppercase;
                     letter-spacing: .5px; margin-bottom: 16px; }
    code { background: #0F172A; padding: 2px 8px; border-radius: 4px; font-size: 12px; color: #60A5FA; }
  </style>
</head>
<body>
<div class="card">
  <div class="logo">
    <svg viewBox="0 0 56 56" fill="none"><rect width="56" height="56" rx="14" fill="#1E40AF"/>
      <path d="M14 36L21 20L28 32L35 22L42 36" stroke="white" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/>
      <circle cx="42" cy="36" r="3" fill="#60A5FA"/>
    </svg>
    <span>InsureCloud</span>
  </div>

  <?php if ($done): ?>
    <h2>✅ 설치 완료!</h2>
    <div class="success">
      <p>InsureCloud가 성공적으로 설치되었습니다.</p>
      <p style="margin-top:8px">⚠️ 보안을 위해 <code>setup/</code> 폴더를 삭제하거나 접근을 차단하세요.</p>
    </div>
    <a href="/" style="display:block;text-align:center;padding:16px;background:#2563EB;color:white;border-radius:12px;font-weight:700;text-decoration:none;margin-top:8px">
      🚀 InsureCloud 시작
    </a>

  <?php else: ?>
    <h2>InsureCloud 설치</h2>
    <p>데이터베이스를 설정하고 테이블을 생성합니다.</p>

    <?php if ($error): ?><div class="error">❌ <?= htmlspecialchars($error) ?></div><?php endif; ?>

    <form method="POST">
      <input type="hidden" name="step" value="2" />

      <p class="section-title">데이터베이스 설정</p>
      <div class="form-group">
        <label>DB 호스트</label>
        <input name="db_host" value="<?= htmlspecialchars($_POST['db_host'] ?? 'localhost') ?>" placeholder="localhost" />
      </div>
      <div class="form-group">
        <label>DB 이름 <span style="color:#EF4444">*</span></label>
        <input name="db_name" value="<?= htmlspecialchars($_POST['db_name'] ?? '') ?>" placeholder="닷홈 DB명" required />
      </div>
      <div class="form-group">
        <label>DB 사용자명 <span style="color:#EF4444">*</span></label>
        <input name="db_user" value="<?= htmlspecialchars($_POST['db_user'] ?? '') ?>" placeholder="닷홈 DB 사용자명" required />
      </div>
      <div class="form-group">
        <label>DB 비밀번호</label>
        <input type="password" name="db_pass" placeholder="DB 비밀번호" />
      </div>
      <div class="form-group">
        <label>앱 URL</label>
        <input name="app_url" value="<?= htmlspecialchars($_POST['app_url'] ?? 'https://' . ($_SERVER['HTTP_HOST'] ?? 'yourdomain.com')) ?>" placeholder="https://yourdomain.dothome.co.kr" />
      </div>

      <hr class="divider" />
      <p class="section-title">관리자 계정 (선택)</p>
      <div class="form-group">
        <label>이메일</label>
        <input type="email" name="admin_email" placeholder="admin@example.com" />
      </div>
      <div class="form-group">
        <label>이름</label>
        <input name="admin_name" value="관리자" />
      </div>
      <div class="form-group">
        <label>비밀번호</label>
        <input type="password" name="admin_pass" placeholder="8자 이상" />
      </div>

      <button type="submit" class="btn">⚡ 설치 시작</button>
    </form>
  <?php endif; ?>
</div>
</body>
</html>
