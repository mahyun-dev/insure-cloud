<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * api/bootstrap.php 의 DB 비의존 헬퍼 함수 테스트
 */
final class ApiBootstrapTest extends TestCase
{
    private array $serverBackup;
    private array $postBackup;

    protected function setUp(): void
    {
        $this->serverBackup = $_SERVER;
        $this->postBackup   = $_POST;
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->serverBackup;
        $_POST   = $this->postBackup;
    }

    // ─── getPathSegments ──────────────────────────────────────────
    /**
     * @dataProvider requestUriProvider
     */
    public function testGetPathSegments(string $uri, array $expected): void
    {
        $_SERVER['REQUEST_URI'] = $uri;

        self::assertSame($expected, getPathSegments());
    }

    public static function requestUriProvider(): array
    {
        return [
            'resource only'        => ['/api/files', ['files']],
            'resource and id'      => ['/api/files/12', ['files', '12']],
            'resource id action'   => ['/api/files/12/download', ['files', '12', 'download']],
            'trailing slash'       => ['/api/folders/', ['folders']],
            'query string'         => ['/api/search?q=%ED%99%8D&page=2', ['search']],
            'subdirectory install' => ['/insurecloud/api/notes/3', ['notes', '3']],
            'double slashes'       => ['/api//trash//5', ['trash', '5']],
            'root'                 => ['/api/', []],
        ];
    }

    // ─── requireMethod ────────────────────────────────────────────
    public function testRequireMethodPassesForAllowedMethod(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'POST';

        requireMethod('GET', 'POST');

        $this->addToAssertionCount(1); // Response::methodNotAllowed 로 종료되지 않음
    }

    // ─── getJsonBody ──────────────────────────────────────────────
    public function testGetJsonBodyFallsBackToPostForFormRequests(): void
    {
        $_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
        $_POST                   = ['name' => '홍길동'];

        self::assertSame(['name' => '홍길동'], getJsonBody());
    }

    public function testGetJsonBodyFallsBackToPostWhenContentTypeMissing(): void
    {
        unset($_SERVER['CONTENT_TYPE']);
        $_POST = ['a' => '1'];

        self::assertSame(['a' => '1'], getJsonBody());
    }

    // ─── canWriteItem / assertWritable ────────────────────────────
    /**
     * @dataProvider writePermissionProvider
     */
    public function testCanWriteItem(array $item, array $user, bool $expected): void
    {
        self::assertSame($expected, canWriteItem($item, $user));
    }

    public static function writePermissionProvider(): array
    {
        $fc      = ['id' => 1, 'role' => 'user', 'rank' => 'FC'];
        $manager = ['id' => 2, 'role' => 'user', 'rank' => '지사장'];
        $admin   = ['id' => 3, 'role' => 'admin', 'rank' => 'FC'];

        return [
            'owner of personal item'        => [['user_id' => 1, 'is_team' => 0], $fc, true],
            'other user personal item'      => [['user_id' => 99, 'is_team' => 0], $fc, false],
            'string id matches owner'       => [['user_id' => '1', 'is_team' => 0], $fc, true],
            'team item as FC'               => [['user_id' => 1, 'is_team' => 1], $fc, false],
            'team item as 지사장'            => [['user_id' => 99, 'is_team' => 1], $manager, true],
            'team item as admin'            => [['user_id' => 99, 'is_team' => 1], $admin, true],
            'personal item of another user' => [['user_id' => 1, 'is_team' => 0], $admin, false],
        ];
    }

    public function testAssertWritablePassesForOwner(): void
    {
        assertWritable(['user_id' => 5, 'is_team' => 0], ['id' => 5, 'role' => 'user', 'rank' => 'FC']);

        $this->addToAssertionCount(1); // Response::forbidden 으로 종료되지 않음
    }

    public function testAssertWritablePassesForTeamManagerOnTeamItem(): void
    {
        assertWritable(['user_id' => 9, 'is_team' => 1], ['id' => 5, 'role' => 'user', 'rank' => '본부장']);

        $this->addToAssertionCount(1);
    }
}
