<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * 테스트 환경에는 MySQL 이 없으므로 연결 실패 시의 계약(RuntimeException 전파)을 검증한다.
 *
 * @requires extension pdo_mysql
 */
final class DatabaseTest extends TestCase
{
    public function testGetInstanceThrowsRuntimeExceptionWhenConnectionFails(): void
    {
        $this->expectException(RuntimeException::class);

        Database::getInstance();
    }

    public function testDebugModeExposesUnderlyingDriverMessage(): void
    {
        self::assertTrue(APP_DEBUG, '테스트 부트스트랩은 APP_DEBUG=true 를 가정한다.');

        try {
            Database::getInstance();
            self::fail('RuntimeException 이 발생해야 합니다.');
        } catch (RuntimeException $e) {
            self::assertStringStartsWith('DB connection failed:', $e->getMessage());
        }
    }

    /**
     * 모든 헬퍼는 자체적으로 예외를 삼키지 않고 호출자에게 전파해야 한다.
     *
     * @dataProvider helperProvider
     */
    public function testHelpersPropagateConnectionFailure(callable $call): void
    {
        $this->expectException(RuntimeException::class);

        $call();
    }

    public static function helperProvider(): array
    {
        return [
            'query'            => [fn () => Database::query('SELECT 1')],
            'fetch'            => [fn () => Database::fetch('SELECT 1')],
            'fetchAll'         => [fn () => Database::fetchAll('SELECT 1')],
            'insert'           => [fn () => Database::insert('INSERT INTO t VALUES (?)', [1])],
            'update'           => [fn () => Database::update('UPDATE t SET a=?', [1])],
            'beginTransaction' => [fn () => Database::beginTransaction()],
            'commit'           => [fn () => Database::commit()],
            'rollback'         => [fn () => Database::rollback()],
        ];
    }
}
