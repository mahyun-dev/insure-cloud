<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Logger 는 감사 로그 실패가 비즈니스 로직을 중단시키지 않아야 한다.
 * 테스트 환경에는 DB 가 없으므로 모든 호출이 조용히 무시되는지 검증한다.
 */
final class LoggerTest extends TestCase
{
    protected function setUp(): void
    {
        $_SERVER['REMOTE_ADDR']     = '198.51.100.10';
        $_SERVER['HTTP_USER_AGENT'] = str_repeat('UA', 400);
    }

    public function testLogSwallowsDatabaseFailures(): void
    {
        Logger::log('CUSTOM_ACTION', 1, 'file', 2, ['name' => '보장분석표.pdf']);

        $this->addToAssertionCount(1);
    }

    public function testLogAcceptsMinimalArguments(): void
    {
        Logger::log('ANONYMOUS_ACTION');

        $this->addToAssertionCount(1);
    }

    /**
     * @dataProvider helperProvider
     */
    public function testHelpersDoNotThrow(callable $call): void
    {
        $call();

        $this->addToAssertionCount(1);
    }

    public static function helperProvider(): array
    {
        return [
            'login'        => [fn () => Logger::login(1)],
            'logout'       => [fn () => Logger::logout(1)],
            'fileUpload'   => [fn () => Logger::fileUpload(1, 2, '제안서.pdf')],
            'fileDownload' => [fn () => Logger::fileDownload(1, 2, '제안서.pdf')],
            'fileDelete'   => [fn () => Logger::fileDelete(1, 2, '제안서.pdf')],
            'fileShare'    => [fn () => Logger::fileShare(1, 2, 'share-token')],
            'folderCreate' => [fn () => Logger::folderCreate(1, 3, '홍길동_900101')],
            'folderDelete' => [fn () => Logger::folderDelete(1, 3, '홍길동_900101')],
        ];
    }
}
