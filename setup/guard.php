<?php
/**
 * setup/ 접근 제어
 *
 * setup/ 안의 도구(설치 마법사, 관리자 재설정, 아이콘 생성기)는 인증 없이 실행되며
 * 설정 파일 덮어쓰기 / 관리자 계정 생성이 가능하므로, 설치가 끝난 뒤에는 반드시 차단되어야 한다.
 *
 * 규칙:
 *  1) 아직 설치되지 않았으면 (DB 접속정보/비밀키 미설정) 접근 허용 — 최초 설치용
 *  2) 설치 후에는 config/setup.unlock 파일이 있을 때만 접근 허용
 *     (FTP/파일관리자로 직접 만들어야 하므로 외부 공격자는 만들 수 없다)
 *  3) 그 외에는 404
 */
require_once __DIR__ . '/../config/config.php';

function require_setup_access(): void {
    $unlockFile = __DIR__ . '/../config/setup.unlock';

    if (!ic_is_configured() || is_file($unlockFile)) {
        return;
    }

    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="ko"><meta charset="utf-8">'
       . '<title>404 Not Found</title>'
       . '<p>요청한 페이지를 찾을 수 없습니다.</p>';
    exit;
}

require_setup_access();
