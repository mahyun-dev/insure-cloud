<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

/**
 * Response 의 모든 메서드는 exit 로 종료되므로 별도 PHP 프로세스에서 실행하고
 * 출력된 본문과 상태코드를 검증한다.
 */
final class ResponseTest extends TestCase
{
    public function testJsonEncodesPayloadWithoutEscapingUnicodeOrSlashes(): void
    {
        [$body, $status] = self::runResponse('json', [['name' => '홍길동', 'url' => 'https://a/b']]);

        self::assertSame('{"name":"홍길동","url":"https://a/b"}', $body);
        self::assertSame(200, $status);
    }

    public function testJsonHonoursCustomStatusCode(): void
    {
        [, $status] = self::runResponse('json', [['ok' => true], 418]);

        self::assertSame(418, $status);
    }

    public function testSuccessWrapsDataWithDefaultMessage(): void
    {
        [$body, $status] = self::runResponse('success', [['id' => 1]]);

        self::assertSame(
            ['success' => true, 'message' => 'success', 'data' => ['id' => 1]],
            json_decode($body, true)
        );
        self::assertSame(200, $status);
    }

    public function testSuccessAcceptsCustomMessageAndStatus(): void
    {
        [$body, $status] = self::runResponse('success', [null, '완료되었습니다.', 202]);

        self::assertSame('완료되었습니다.', json_decode($body, true)['message']);
        self::assertNull(json_decode($body, true)['data']);
        self::assertSame(202, $status);
    }

    public function testCreatedReturns201(): void
    {
        [$body, $status] = self::runResponse('created', [['id' => 9]]);
        $decoded = json_decode($body, true);

        self::assertTrue($decoded['success']);
        self::assertSame('생성되었습니다.', $decoded['message']);
        self::assertSame(['id' => 9], $decoded['data']);
        self::assertSame(201, $status);
    }

    public function testErrorDefaultsToBadRequestAndOmitsErrorsKey(): void
    {
        [$body, $status] = self::runResponse('error', ['잘못된 요청']);
        $decoded = json_decode($body, true);

        self::assertFalse($decoded['success']);
        self::assertSame('잘못된 요청', $decoded['message']);
        self::assertArrayNotHasKey('errors', $decoded);
        self::assertSame(400, $status);
    }

    public function testErrorIncludesValidationErrorsWhenProvided(): void
    {
        [$body] = self::runResponse('error', ['검증 실패', 422, ['password' => '너무 짧습니다.']]);

        self::assertSame(['password' => '너무 짧습니다.'], json_decode($body, true)['errors']);
    }

    /**
     * @dataProvider statusHelperProvider
     */
    public function testStatusHelpers(string $method, int $expectedStatus, string $expectedMessage): void
    {
        [$body, $status] = self::runResponse($method, []);
        $decoded = json_decode($body, true);

        self::assertSame($expectedStatus, $status);
        self::assertFalse($decoded['success']);
        self::assertSame($expectedMessage, $decoded['message']);
    }

    public static function statusHelperProvider(): array
    {
        return [
            'unauthorized'      => ['unauthorized', 401, '인증이 필요합니다.'],
            'forbidden'         => ['forbidden', 403, '접근 권한이 없습니다.'],
            'notFound'          => ['notFound', 404, '요청한 리소스를 찾을 수 없습니다.'],
            'methodNotAllowed'  => ['methodNotAllowed', 405, '허용되지 않는 메서드입니다.'],
            'tooManyRequests'   => ['tooManyRequests', 429, '요청이 너무 많습니다. 잠시 후 다시 시도해주세요.'],
            'serverError'       => ['serverError', 500, '서버 오류가 발생했습니다.'],
        ];
    }

    /**
     * @dataProvider customMessageHelperProvider
     */
    public function testStatusHelpersAcceptCustomMessage(string $method, int $expectedStatus): void
    {
        [$body, $status] = self::runResponse($method, ['커스텀 메시지']);

        self::assertSame($expectedStatus, $status);
        self::assertSame('커스텀 메시지', json_decode($body, true)['message']);
    }

    public static function customMessageHelperProvider(): array
    {
        return [
            'unauthorized' => ['unauthorized', 401],
            'forbidden'    => ['forbidden', 403],
            'notFound'     => ['notFound', 404],
            'serverError'  => ['serverError', 500],
        ];
    }

    /**
     * @param array<int, mixed> $args
     * @return array{0: string, 1: int}
     */
    private static function runResponse(string $method, array $args): array
    {
        $cmd = sprintf(
            '%s %s %s %s',
            escapeshellarg(PHP_BINARY),
            escapeshellarg(__DIR__ . '/../fixtures/response_runner.php'),
            escapeshellarg($method),
            escapeshellarg(json_encode($args, JSON_UNESCAPED_UNICODE))
        );

        $output = shell_exec($cmd);
        self::assertIsString($output, 'Response 러너 실행에 실패했습니다.');

        $parts = explode('@@STATUS:', $output);
        self::assertCount(2, $parts, "예상치 못한 러너 출력: $output");

        return [$parts[0], (int) $parts[1]];
    }
}
