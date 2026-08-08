<?php
/**
 * PWA 아이콘 생성기
 * 브라우저에서 /setup/make_icons.php 접속 → assets/icons/ 에 PNG 파일 생성
 * GD 라이브러리 필요 (닷홈 기본 지원)
 *
 * 설치 이후엔 config/setup.unlock 파일이 있을 동안만 접근 가능 (guard.php 참고).
 */
require_once __DIR__ . '/guard.php';

$sizes = [72, 96, 128, 144, 152, 192, 384, 512];
$iconDir = __DIR__ . '/../assets/icons/';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!extension_loaded('gd')) {
        die(json_encode(['ok' => false, 'msg' => 'GD 라이브러리가 없습니다.']));
    }
    if (!is_dir($iconDir)) mkdir($iconDir, 0750, true);

    $generated = [];
    foreach ($sizes as $size) {
        $img = imagecreatetruecolor($size, $size);
        imagesavealpha($img, true);

        // 배경: 둥근 사각형 시뮬레이션 (전체 배경)
        $bg = imagecolorallocate($img, 30, 64, 175); // #1E40AF
        imagefill($img, 0, 0, $bg);

        // 로고 그래프 라인 (파형)
        $white = imagecolorallocate($img, 255, 255, 255);
        $accent = imagecolorallocate($img, 96, 165, 250); // #60A5FA

        $pad = (int)($size * 0.25);
        $midY = (int)($size * 0.60);

        // 폴리라인 좌표 (M 14 36 L 21 20 L 28 32 L 35 22 L 42 36 → 비율로 변환)
        $pts = [
            [14/56, 36/56],
            [21/56, 20/56],
            [28/56, 32/56],
            [35/56, 22/56],
            [42/56, 36/56],
        ];

        for ($i = 0; $i < count($pts) - 1; $i++) {
            $x1 = (int)($pts[$i][0] * $size);
            $y1 = (int)($pts[$i][1] * $size);
            $x2 = (int)($pts[$i+1][0] * $size);
            $y2 = (int)($pts[$i+1][1] * $size);
            $th = max(2, (int)($size * 0.045));
            imagesetthickness($img, $th);
            imageline($img, $x1, $y1, $x2, $y2, $white);
        }

        // 끝점 원 (accent)
        $cx = (int)(42/56 * $size);
        $cy = (int)(36/56 * $size);
        $r  = max(2, (int)($size * 0.055));
        imagefilledellipse($img, $cx, $cy, $r*2, $r*2, $accent);

        $file = $iconDir . 'icon-' . $size . '.png';
        imagepng($img, $file, 9);
        imagedestroy($img);
        $generated[] = $size;
    }

    header('Content-Type: application/json');
    echo json_encode(['ok' => true, 'generated' => $generated]);
    exit;
}
?>
<!DOCTYPE html>
<html lang="ko">
<head>
  <meta charset="UTF-8" />
  <meta name="viewport" content="width=device-width,initial-scale=1.0" />
  <title>아이콘 생성 — InsureCloud</title>
  <style>
    body { font-family: -apple-system, sans-serif; background: #0F172A; color: #F1F5F9;
           display: flex; align-items: center; justify-content: center; min-height: 100vh; }
    .card { background: #1E293B; border-radius: 20px; padding: 40px; max-width: 420px; width: 100%;
            text-align: center; border: 1px solid #2D3B55; }
    h2 { margin-bottom: 12px; color: #60A5FA; }
    p  { color: #94A3B8; font-size: 14px; margin-bottom: 28px; }
    .btn { padding: 16px 32px; background: #2563EB; color: white; border: none; border-radius: 12px;
           font-size: 16px; font-weight: 700; cursor: pointer; }
    #status { margin-top: 20px; font-size: 14px; color: #94A3B8; }
    .ok { color: #86EFAC; } .err { color: #FCA5A5; }
  </style>
</head>
<body>
<div class="card">
  <h2>PWA 아이콘 생성</h2>
  <p>GD 라이브러리를 사용해 InsureCloud 아이콘을 생성합니다.<br />
     assets/icons/ 폴더에 72~512px PNG 파일이 만들어집니다.</p>
  <button class="btn" onclick="generate()">아이콘 생성하기</button>
  <div id="status"></div>
</div>
<script>
async function generate() {
  document.getElementById('status').textContent = '생성 중...';
  const res = await fetch('', { method: 'POST' });
  const data = await res.json();
  const el = document.getElementById('status');
  if (data.ok) {
    el.className = 'ok';
    el.textContent = '✅ ' + data.generated.join(', ') + 'px 아이콘 생성 완료!';
  } else {
    el.className = 'err';
    el.textContent = '❌ ' + data.msg;
  }
}
</script>
</body>
</html>
