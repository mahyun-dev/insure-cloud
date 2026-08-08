<?php
/**
 * 공유 파일 접근 페이지
 * URL: /share/{token}
 */
require_once __DIR__ . '/config/config.php';

spl_autoload_register(function (string $class) {
    $file = __DIR__ . '/src/' . $class . '.php';
    if (file_exists($file)) require_once $file;
});

// 공유 링크는 URL에 토큰/비밀번호가 포함될 수 있으므로 Referer 유출을 막는다
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');

$token = $_GET['token'] ?? preg_replace('#.*/share/([^?/]+).*#', '$1', $_SERVER['REQUEST_URI']);
$token = preg_replace('/[^a-f0-9]/', '', $token);

if (!$token) {
    http_response_code(404);
    die('잘못된 공유 링크입니다.');
}

// 직접 다운로드 요청
if (isset($_GET['dl'])) {
    $password = $_GET['password'] ?? '';
    $share = Database::fetch(
        'SELECT fs.*, f.original_name, f.name, f.size, f.mime_type, f.storage_path, f.deleted_at
         FROM file_shares fs JOIN files f ON fs.file_id=f.id
         WHERE fs.token=? AND fs.is_active=1',
        [$token]
    );

    if (!$share || ($share['expires_at'] && strtotime($share['expires_at']) < time()) || $share['deleted_at']) {
        http_response_code(410); die('만료된 링크입니다.');
    }

    if ($share['password_hash'] && !password_verify($password, $share['password_hash'])) {
        http_response_code(401); die('비밀번호가 올바르지 않습니다.');
    }

    if ($share['download_limit'] && $share['download_count'] >= $share['download_limit']) {
        http_response_code(403); die('다운로드 한도를 초과했습니다.');
    }

    Database::query('UPDATE file_shares SET download_count=download_count+1 WHERE id=?', [$share['id']]);
    FileManager::serve($share['storage_path'], $share['original_name'], $share['mime_type'], false);
}

// 공유 정보 조회
$share = null;
$error = null;
$needPassword = false;

try {
    $row = Database::fetch(
        'SELECT fs.*, f.original_name, f.name, f.size, f.mime_type, f.deleted_at
         FROM file_shares fs JOIN files f ON fs.file_id=f.id
         WHERE fs.token=? AND fs.is_active=1',
        [$token]
    );

    if (!$row || $row['deleted_at']) { $error = '파일을 찾을 수 없거나 삭제되었습니다.'; }
    elseif ($row['expires_at'] && strtotime($row['expires_at']) < time()) { $error = '공유 링크가 만료되었습니다.'; }
    elseif ($row['download_limit'] && $row['download_count'] >= $row['download_limit']) { $error = '다운로드 한도에 도달했습니다.'; }
    else {
        $share = $row;
        $needPassword = !empty($share['password_hash']);
    }
} catch (\Throwable $e) {
    $error = '오류가 발생했습니다.';
}

$fileSize  = $share ? Security::formatBytes((int)$share['size']) : '';
$fileName  = $share ? htmlspecialchars($share['original_name'] ?? $share['name'], ENT_QUOTES, 'UTF-8') : '';
$expiresAt = ($share && $share['expires_at']) ? date('Y.m.d H:i', strtotime($share['expires_at'])) : '무기한';
?>
<!DOCTYPE html>
<html lang="ko">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>파일 공유 — InsureCloud</title>
  <style>
    *, *::before, *::after { box-sizing: border-box; margin: 0; padding: 0; }
    body { font-family: -apple-system, BlinkMacSystemFont, 'Apple SD Gothic Neo', 'Noto Sans KR', sans-serif;
           min-height: 100dvh; display: flex; align-items: center; justify-content: center;
           background: #0F172A; padding: 20px; }
    .card { background: #1E293B; border-radius: 20px; padding: 32px; max-width: 400px; width: 100%;
            box-shadow: 0 20px 60px rgba(0,0,0,.5); border: 1px solid #2D3B55; text-align: center; }
    .logo { display: flex; align-items: center; justify-content: center; gap: 8px;
            margin-bottom: 28px; }
    .logo svg { width: 36px; height: 36px; }
    .logo span { font-size: 18px; font-weight: 800; color: #60A5FA; }
    .file-icon { font-size: 64px; margin-bottom: 16px; }
    .file-name { font-size: 18px; font-weight: 700; color: #F1F5F9; margin-bottom: 8px; word-break: break-all; }
    .file-meta { font-size: 13px; color: #94A3B8; margin-bottom: 24px; }
    .meta-row { display: flex; justify-content: space-between; padding: 8px 0;
                border-bottom: 1px solid #2D3B55; font-size: 13px; color: #CBD5E1; }
    .meta-row:last-child { border-bottom: none; }
    .meta-label { color: #94A3B8; }
    .btn { width: 100%; padding: 16px; border-radius: 12px; font-size: 16px; font-weight: 700;
           cursor: pointer; border: none; margin-top: 8px; }
    .btn-primary { background: #2563EB; color: white; }
    .btn-primary:hover { background: #1D4ED8; }
    .btn-primary:active { transform: scale(.97); }
    .input { width: 100%; padding: 12px 16px; background: #0F172A; border: 1.5px solid #2D3B55;
             border-radius: 10px; color: #F1F5F9; font-size: 15px; margin-bottom: 12px; outline: none; }
    .input:focus { border-color: #2563EB; }
    .error { color: #EF4444; font-size: 14px; margin-bottom: 12px; }
    .expiry { font-size: 12px; color: #64748B; margin-top: 16px; }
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

  <?php if ($error): ?>
    <div class="file-icon">🔒</div>
    <div class="file-name" style="color:#EF4444"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
    <p class="file-meta">링크가 만료되었거나 유효하지 않습니다.</p>

  <?php elseif ($needPassword): ?>
    <div class="file-icon">🔐</div>
    <div class="file-name"><?= $fileName ?></div>
    <div class="file-meta"><?= $fileSize ?> · 만료: <?= htmlspecialchars($expiresAt) ?></div>
    <p style="color:#94A3B8;font-size:13px;margin-bottom:16px">이 파일은 비밀번호로 보호되어 있습니다.</p>
    <form method="GET">
      <input type="hidden" name="token" value="<?= htmlspecialchars($token, ENT_QUOTES) ?>" />
      <input type="hidden" name="dl" value="1" />
      <input type="password" name="password" class="input" placeholder="비밀번호 입력" required autofocus />
      <button type="submit" class="btn btn-primary">🔓 잠금 해제 후 다운로드</button>
    </form>

  <?php else: ?>
    <div class="file-icon">
      <?php
      $mime = $share['mime_type'] ?? '';
      if (strpos($mime, 'image/') === 0) echo '🖼️';
      elseif ($mime === 'application/pdf') echo '📄';
      else echo '📎';
      ?>
    </div>
    <div class="file-name"><?= $fileName ?></div>
    <div class="file-meta"><?= $fileSize ?></div>

    <div style="background:#0F172A;border-radius:12px;padding:4px 12px;margin-bottom:20px">
      <div class="meta-row">
        <span class="meta-label">다운로드 횟수</span>
        <span><?= (int)$share['download_count'] ?><?= $share['download_limit'] ? ' / ' . (int)$share['download_limit'] : '' ?>회</span>
      </div>
      <div class="meta-row">
        <span class="meta-label">만료</span>
        <span><?= htmlspecialchars($expiresAt) ?></span>
      </div>
    </div>

    <a href="?token=<?= htmlspecialchars($token, ENT_QUOTES) ?>&dl=1" class="btn btn-primary" style="display:block;text-decoration:none;padding:16px">
      ⬇ 파일 다운로드
    </a>

    <div class="expiry">InsureCloud에서 공유된 파일입니다.</div>
  <?php endif; ?>
</div>
</body>
</html>
