<?php
/**
 * Logger - 감사 로그
 */
class Logger {

    public static function log(
        string  $action,
        ?int    $userId      = null,
        ?string $resourceType = null,
        ?int    $resourceId   = null,
        array   $details      = []
    ): void {
        try {
            Database::query(
                'INSERT INTO audit_logs (user_id, action, resource_type, resource_id, ip_address, user_agent, details)
                 VALUES (?,?,?,?,?,?,?)',
                [
                    $userId,
                    $action,
                    $resourceType,
                    $resourceId,
                    Security::getIp(),
                    substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500),
                    !empty($details) ? json_encode($details, JSON_UNESCAPED_UNICODE) : null,
                ]
            );
        } catch (\Throwable $e) {
            // 로그 실패가 비즈니스 로직에 영향 주지 않도록
        }
    }

    public static function login(int $userId): void {
        self::log('LOGIN', $userId, 'user', $userId);
    }

    public static function logout(int $userId): void {
        self::log('LOGOUT', $userId, 'user', $userId);
    }

    public static function fileUpload(int $userId, int $fileId, string $fileName): void {
        self::log('FILE_UPLOAD', $userId, 'file', $fileId, ['name' => $fileName]);
    }

    public static function fileDownload(int $userId, int $fileId, string $fileName): void {
        self::log('FILE_DOWNLOAD', $userId, 'file', $fileId, ['name' => $fileName]);
    }

    public static function fileDelete(int $userId, int $fileId, string $fileName): void {
        self::log('FILE_DELETE', $userId, 'file', $fileId, ['name' => $fileName]);
    }

    public static function fileShare(int $userId, int $fileId, string $token): void {
        self::log('FILE_SHARE', $userId, 'file', $fileId, ['token' => $token]);
    }

    public static function folderCreate(int $userId, int $folderId, string $name): void {
        self::log('FOLDER_CREATE', $userId, 'folder', $folderId, ['name' => $name]);
    }

    public static function folderDelete(int $userId, int $folderId, string $name): void {
        self::log('FOLDER_DELETE', $userId, 'folder', $folderId, ['name' => $name]);
    }
}
