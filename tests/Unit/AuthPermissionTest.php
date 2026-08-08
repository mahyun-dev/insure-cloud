<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * DB 접근이 없는 권한 판정 로직(직급/역할 기반)만 검증한다.
 */
final class AuthPermissionTest extends TestCase
{
    /**
     * @dataProvider teamManagerProvider
     */
    public function testCanManageTeam(array $user, bool $expected): void
    {
        self::assertSame($expected, Auth::canManageTeam($user));
    }

    public static function teamManagerProvider(): array
    {
        return [
            'admin role'      => [['role' => 'admin', 'rank' => 'FC'], true],
            '지사장'           => [['role' => 'user', 'rank' => '지사장'], true],
            '본부장'           => [['role' => 'user', 'rank' => '본부장'], true],
            '관리자 rank'      => [['role' => 'user', 'rank' => '관리자'], true],
            'FC'              => [['role' => 'user', 'rank' => 'FC'], false],
            '팀장'             => [['role' => 'user', 'rank' => '팀장'], false],
            'rank 없음'        => [['role' => 'user'], false],
            'role 없음'        => [['rank' => '지사장'], true],
            '빈 배열'          => [[], false],
        ];
    }

    /**
     * @dataProvider memberManagerProvider
     */
    public function testCanManageMembers(array $user, bool $expected): void
    {
        self::assertSame($expected, Auth::canManageMembers($user));
    }

    public static function memberManagerProvider(): array
    {
        return [
            'admin role'  => [['role' => 'admin', 'rank' => 'FC'], true],
            '관리자 rank'  => [['role' => 'user', 'rank' => '관리자'], true],
            '지사장'       => [['role' => 'user', 'rank' => '지사장'], false],
            'FC'          => [['role' => 'user', 'rank' => 'FC'], false],
            '빈 배열'      => [[], false],
        ];
    }
}
