<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Bearer 토큰 추출 및 캐시된 사용자 기반 권한 검사(DB 비의존 경로) 테스트
 */
final class AuthTokenTest extends TestCase
{
    private array $serverBackup;
    private array $getBackup;

    protected function setUp(): void
    {
        $this->serverBackup = $_SERVER;
        $this->getBackup    = $_GET;
        self::setCurrentUser(null);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->serverBackup;
        $_GET    = $this->getBackup;
        self::setCurrentUser(null);
    }

    public function testExtractsTokenFromAuthorizationHeader(): void
    {
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'HTTP_AUTHORIZATION' => 'Bearer abc.def.ghi'];

        self::assertSame('abc.def.ghi', self::extractToken());
    }

    public function testAuthorizationSchemeIsCaseInsensitive(): void
    {
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'HTTP_AUTHORIZATION' => 'bearer abc.def.ghi'];

        self::assertSame('abc.def.ghi', self::extractToken());
    }

    public function testFallsBackToRedirectHeaderOnCgiEnvironments(): void
    {
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REDIRECT_HTTP_AUTHORIZATION' => 'Bearer cgi-token'];

        self::assertSame('cgi-token', self::extractToken());
    }

    public function testAcceptsAccessTokenQueryParameterOnGetRequests(): void
    {
        $_SERVER = ['REQUEST_METHOD' => 'GET'];
        $_GET    = ['access_token' => 'query-token'];

        self::assertSame('query-token', self::extractToken());
    }

    public function testRejectsAccessTokenQueryParameterOnWriteRequests(): void
    {
        $_SERVER = ['REQUEST_METHOD' => 'POST'];
        $_GET    = ['access_token' => 'query-token'];

        self::assertNull(self::extractToken());
    }

    public function testHeaderTakesPrecedenceOverQueryParameter(): void
    {
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'HTTP_AUTHORIZATION' => 'Bearer header-token'];
        $_GET    = ['access_token' => 'query-token'];

        self::assertSame('header-token', self::extractToken());
    }

    /**
     * @dataProvider invalidHeaderProvider
     */
    public function testReturnsNullForUnusableHeaders(string $header): void
    {
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'HTTP_AUTHORIZATION' => $header];
        $_GET    = [];

        self::assertNull(self::extractToken());
    }

    public static function invalidHeaderProvider(): array
    {
        return [
            'empty'            => [''],
            'basic auth'       => ['Basic dXNlcjpwYXNz'],
            'scheme only'      => ['Bearer'],
            'scheme no token'  => ['Bearer '],
            'token without scheme' => ['abc.def.ghi'],
        ];
    }

    // ─── 캐시된 사용자 경로 ───────────────────────────────────────
    public function testRequireReturnsCachedUserWithoutDatabaseAccess(): void
    {
        $user = ['id' => 1, 'role' => 'user', 'rank' => 'FC'];
        self::setCurrentUser($user);

        self::assertSame($user, Auth::require());
    }

    public function testRequireAdminReturnsCachedAdminUser(): void
    {
        $admin = ['id' => 1, 'role' => 'admin', 'rank' => 'FC'];
        self::setCurrentUser($admin);

        self::assertSame($admin, Auth::requireAdmin());
    }

    public function testCanManageTeamFallsBackToCachedCurrentUser(): void
    {
        self::setCurrentUser(['id' => 1, 'role' => 'user', 'rank' => '지사장']);

        self::assertTrue(Auth::canManageTeam());
        self::assertFalse(Auth::canManageMembers());
    }

    public function testRequireTeamManagerReturnsCachedManager(): void
    {
        $manager = ['id' => 2, 'role' => 'user', 'rank' => '본부장'];
        self::setCurrentUser($manager);

        self::assertSame($manager, Auth::requireTeamManager());
    }

    private static function extractToken(): ?string
    {
        $method = new ReflectionMethod(Auth::class, 'extractBearerToken');
        $method->setAccessible(true);

        return $method->invoke(null);
    }

    private static function setCurrentUser(?array $user): void
    {
        $property = new ReflectionProperty(Auth::class, 'currentUser');
        $property->setAccessible(true);
        $property->setValue(null, $user);
    }
}
