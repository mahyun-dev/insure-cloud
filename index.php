<?php
/**
 * index.php — SPA 진입점
 * 정적 HTML을 서빙하거나 API 요청을 라우팅
 */
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

// API 요청 → api/index.php로
if (strpos($uri, '/api/') === 0) {
    require_once __DIR__ . '/api/index.php';
    exit;
}

// 공유 페이지
if (strpos($uri, '/share/') === 0) {
    $_GET['token'] = ltrim(substr($uri, strlen('/share/')), '/');
    require_once __DIR__ . '/share.php';
    exit;
}

// 설치 페이지
if (strpos($uri, '/setup') === 0) {
    require_once __DIR__ . '/setup/index.php';
    exit;
}

// SPA — index.html 서빙
$html = __DIR__ . '/index.html';
if (file_exists($html)) {
    header('Content-Type: text/html; charset=utf-8');
    header('Referrer-Policy: no-referrer');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    readfile($html);
} else {
    http_response_code(500);
    echo '설치가 필요합니다. /setup 을 방문하세요.';
}
