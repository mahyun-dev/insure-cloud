<?php
/**
 * Storage - 사용자 저장 용량 조회/검증/갱신
 */
class Storage {

    public static function quota(int $userId): array {
        $row = Database::fetch('SELECT storage_used, storage_quota FROM users WHERE id=?', [$userId]);
        if (!$row) Response::notFound('사용자를 찾을 수 없습니다.');
        return ['used' => (int)$row['storage_used'], 'quota' => (int)$row['storage_quota']];
    }

    // 용량 확인 후 반영될 사용량 반환 (초과 시 400 응답)
    public static function assertAvailable(int $userId, int $addBytes, int $freedBytes = 0): int {
        $q        = self::quota($userId);
        $nextUsed = $q['used'] - $freedBytes + $addBytes;
        if ($nextUsed > $q['quota']) {
            Response::error('저장 공간이 부족합니다. 현재 사용: ' . Security::formatBytes($q['used']));
        }
        return $nextUsed;
    }

    public static function set(int $userId, int $used): void {
        Database::query('UPDATE users SET storage_used=? WHERE id=?', [$used, $userId]);
    }

    public static function add(int $userId, int $bytes): void {
        if ($bytes <= 0) return;
        Database::query('UPDATE users SET storage_used=storage_used+? WHERE id=?', [$bytes, $userId]);
    }

    public static function release(int $userId, int $bytes): void {
        if ($bytes <= 0) return;
        Database::query('UPDATE users SET storage_used=GREATEST(0, storage_used-?) WHERE id=?', [$bytes, $userId]);
    }
}
