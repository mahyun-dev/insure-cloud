<?php
/**
 * Response - JSON API 응답 헬퍼
 */
class Response {

    public static function json(mixed $data, int $status = 200): never {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function success(mixed $data = null, string $message = 'success', int $status = 200): never {
        self::json([
            'success' => true,
            'message' => $message,
            'data'    => $data,
        ], $status);
    }

    public static function created(mixed $data = null, string $message = '생성되었습니다.'): never {
        self::success($data, $message, 201);
    }

    public static function error(string $message, int $status = 400, mixed $errors = null): never {
        $body = ['success' => false, 'message' => $message];
        if ($errors !== null) $body['errors'] = $errors;
        self::json($body, $status);
    }

    public static function unauthorized(string $message = '인증이 필요합니다.'): never {
        self::error($message, 401);
    }

    public static function forbidden(string $message = '접근 권한이 없습니다.'): never {
        self::error($message, 403);
    }

    public static function notFound(string $message = '요청한 리소스를 찾을 수 없습니다.'): never {
        self::error($message, 404);
    }

    public static function methodNotAllowed(): never {
        self::error('허용되지 않는 메서드입니다.', 405);
    }

    public static function tooManyRequests(): never {
        header('Retry-After: 60');
        self::error('요청이 너무 많습니다. 잠시 후 다시 시도해주세요.', 429);
    }

    public static function serverError(string $message = '서버 오류가 발생했습니다.'): never {
        self::error($message, 500);
    }
}
