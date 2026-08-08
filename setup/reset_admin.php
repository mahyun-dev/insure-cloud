<?php
/**
 * 긴급 관리자 계정 재설정 도구
 *
 * 이 도구는 인증 없이 관리자 비밀번호를 바꿀 수 있기 때문에,
 * 설치 이후엔 config/setup.unlock 파일이 있을 동안만 동작한다 (guard.php 참고).
 */

require_once __DIR__ . '/guard.php';

$done = false;
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $email = strtolower(trim($_POST['email'] ?? ''));
    $name = trim($_POST['name'] ?? '관리자');
    $password = $_POST['password'] ?? '';

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = '올바른 이메일을 입력해주세요.';
    } elseif (strlen($password) < 8) {
        $error = '비밀번호는 8자 이상이어야 합니다.';
    } else {
        try {
            $pdo = new PDO(
                sprintf('mysql:host=%s;port=%d;dbname=%s;charset=%s', DB_HOST, DB_PORT, DB_NAME, DB_CHARSET),
                DB_USER,
                DB_PASS,
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                ]
            );

            $hash = password_hash($password, PASSWORD_BCRYPT, ['cost' => BCRYPT_COST]);

            $stmt = $pdo->prepare('SELECT id FROM users WHERE email=? LIMIT 1');
            $stmt->execute([$email]);
            $user = $stmt->fetch();

            if ($user) {
                $pdo->prepare('UPDATE users
                    SET name=?, password_hash=?, role=\'admin\', `rank`=\'관리자\', is_active=1,
                        failed_login_attempts=0, locked_until=NULL, updated_at=NOW()
                    WHERE id=?')
                    ->execute([$name, $hash, (int)$user['id']]);
            } else {
                $pdo->prepare('INSERT INTO users
                    (email, password_hash, name, role, `rank`, is_active, storage_quota, failed_login_attempts)
                    VALUES (?,?,?,?,?,1,?,0)')
                    ->execute([$email, $hash, $name, 'admin', '관리자', DEFAULT_QUOTA]);
            }

            $done = true;
        } catch (Throwable $e) {
            $error = APP_DEBUG ? $e->getMessage() : '관리자 계정 재설정에 실패했습니다.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="ko">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1.0" />
  <title>관리자 계정 재설정</title>
  <style>
    body { font-family: -apple-system, BlinkMacSystemFont, 'Apple SD Gothic Neo', sans-serif; background:#0f172a; color:#e2e8f0; min-height:100vh; display:flex; align-items:center; justify-content:center; padding:20px; }
    .card { width:min(460px, 100%); background:#1e293b; border:1px solid #334155; border-radius:14px; padding:24px; }
    h1 { margin:0 0 8px; font-size:20px; }
    p { margin:0 0 16px; color:#94a3b8; font-size:14px; }
    .warn { background:#7f1d1d; border:1px solid #b91c1c; color:#fecaca; padding:10px; border-radius:8px; margin-bottom:14px; font-size:13px; }
    .ok { background:#14532d; border:1px solid #16a34a; color:#bbf7d0; padding:10px; border-radius:8px; margin-bottom:14px; font-size:13px; }
    .err { background:#7f1d1d; border:1px solid #ef4444; color:#fecaca; padding:10px; border-radius:8px; margin-bottom:14px; font-size:13px; }
    label { display:block; margin:10px 0 6px; font-size:13px; color:#cbd5e1; }
    input { width:100%; padding:10px 12px; border-radius:8px; border:1px solid #475569; background:#0f172a; color:#f8fafc; }
    button { width:100%; margin-top:14px; padding:12px; border:none; border-radius:10px; background:#2563eb; color:#fff; font-weight:700; cursor:pointer; }
    a { color:#93c5fd; text-decoration:none; }
  </style>
</head>
<body>
  <div class="card">
    <h1>관리자 계정 재설정</h1>
    <p>로그인 401 문제 복구용 도구입니다.</p>
    <div class="warn">사용 후 반드시 config/setup.unlock 파일을 삭제하여 이 도구를 다시 잠가주세요.</div>

    <?php if ($error): ?><div class="err"><?php echo htmlspecialchars($error, ENT_QUOTES, 'UTF-8'); ?></div><?php endif; ?>
    <?php if ($done): ?>
      <div class="ok">관리자 계정이 재설정되었습니다. 이제 로그인해보세요.</div>
      <p><a href="/">메인으로 이동</a></p>
    <?php else: ?>
      <form method="post">
        <label>관리자 이메일</label>
        <input type="email" name="email" required placeholder="admin@example.com" />

        <label>관리자 이름</label>
        <input type="text" name="name" value="관리자" maxlength="100" />

        <label>새 비밀번호 (8자 이상)</label>
        <input type="password" name="password" required minlength="8" />

        <button type="submit">관리자 계정 재설정</button>
      </form>
    <?php endif; ?>
  </div>
</body>
</html>
