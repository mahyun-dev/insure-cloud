<?php
/**
 * Response 는 exit 로 요청을 종료하므로 별도 PHP 프로세스에서 실행한다.
 *
 * 사용법: php response_runner.php <method> [json-encoded-args]
 * 출력:  <응답 본문>@@STATUS:<HTTP 상태코드>
 */

declare(strict_types=1);

require __DIR__ . '/../../src/Response.php';

$method = $argv[1] ?? '';
$args   = isset($argv[2]) ? json_decode($argv[2], true) : [];

register_shutdown_function(static function (): void {
    echo '@@STATUS:' . http_response_code();
});

Response::$method(...$args);
