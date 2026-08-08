<?php
/**
 * FileManager - 파일 저장/삭제/썸네일 처리
 */
class FileManager {

    public static function save(array $uploadedFile, int $userId, ?int $folderId, array $meta = []): array {
        $ext      = strtolower(pathinfo($uploadedFile['name'], PATHINFO_EXTENSION));
        $uuid     = Security::generateUuid();
        $path     = self::prepareStoragePath($userId, $uuid, $ext);

        if (!move_uploaded_file($uploadedFile['tmp_name'], $path)) {
            Response::error('파일 저장에 실패했습니다.');
        }

        $finfo    = finfo_open(FILEINFO_MIME_TYPE);
        $mime     = finfo_file($finfo, $path);
        finfo_close($finfo);

        $checksum = hash_file('sha256', $path);
        $size     = filesize($path);
        $fileType = $meta['file_type'] ?? self::detectFileType($uploadedFile['name'], $ext, $mime);

        $thumbPath = null;
        if (self::isImage($mime)) {
            $thumbPath = self::generateThumbnail($path, $uuid, $userId);
        }

        return [
            'uuid'           => $uuid,
            'name'           => $meta['name'] ?? pathinfo($uploadedFile['name'], PATHINFO_FILENAME),
            'original_name'  => $uploadedFile['name'],
            'storage_path'   => $path,
            'size'           => $size,
            'mime_type'      => $mime,
            'file_type'      => $fileType,
            'checksum'       => $checksum,
            'thumbnail_path' => $thumbPath,
            'folder_id'      => $folderId,
        ];
    }

    // 앱이 직접 생성하는 파일(텍스트 문서, 보장분석표 템플릿 등) 저장
    public static function writeGenerated(int $userId, string $ext, string $content): array {
        $uuid = Security::generateUuid();
        $path = self::prepareStoragePath($userId, $uuid, $ext);

        if (file_put_contents($path, $content) === false) {
            Response::serverError('파일 저장에 실패했습니다.');
        }

        return [
            'uuid'         => $uuid,
            'storage_path' => $path,
            'size'         => (int)filesize($path),
            'checksum'     => hash_file('sha256', $path),
        ];
    }

    // 저장 경로 확보 (디렉토리 생성 + PHP 실행 차단)
    private static function prepareStoragePath(int $userId, string $uuid, string $ext): string {
        $path = Security::buildStoragePath($userId, $uuid, $ext);
        $dir  = dirname($path);

        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
            file_put_contents($dir . '/.htaccess', "Options -Indexes\nphp_flag engine off\ndeny from all\n");
        }

        return $path;
    }

    public static function delete(string $storagePath, ?string $thumbnailPath = null): void {
        if ($storagePath && is_file($storagePath)) {
            unlink($storagePath);
        }
        if ($thumbnailPath && is_file($thumbnailPath)) {
            unlink($thumbnailPath);
        }
    }

    public static function serve(string $storagePath, string $fileName, string $mime, bool $inline = false): never {
        if (!is_file($storagePath)) {
            Response::notFound('파일을 찾을 수 없습니다.');
        }

        $disposition = $inline ? 'inline' : 'attachment';
        $safeFileName = rawurlencode($fileName);

        header('Content-Type: ' . $mime);
        header("Content-Disposition: {$disposition}; filename*=UTF-8''{$safeFileName}");
        header('Content-Length: ' . filesize($storagePath));
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, no-cache');
        header('Pragma: no-cache');

        // 스트리밍으로 큰 파일 처리
        $fp = fopen($storagePath, 'rb');
        while (!feof($fp)) {
            echo fread($fp, 8192);
            flush();
        }
        fclose($fp);
        exit;
    }

    private static function generateThumbnail(string $srcPath, string $uuid, int $userId): ?string {
        if (!extension_loaded('gd')) return null;

        $thumbDir  = UPLOAD_DIR . $userId . '/thumbs/';
        if (!is_dir($thumbDir)) mkdir($thumbDir, 0750, true);

        $thumbPath = $thumbDir . $uuid . '_thumb.jpg';

        [$w, $h, $type] = getimagesize($srcPath);
        if (!$w || !$h) return null;

        $src = match ($type) {
            IMAGETYPE_JPEG => imagecreatefromjpeg($srcPath),
            IMAGETYPE_PNG  => imagecreatefrompng($srcPath),
            IMAGETYPE_GIF  => imagecreatefromgif($srcPath),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? imagecreatefromwebp($srcPath) : null,
            default        => null,
        };

        if (!$src) return null;

        // EXIF 회전 보정
        if ($type === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $exif = @exif_read_data($srcPath);
            if ($exif && isset($exif['Orientation'])) {
                $src = self::applyExifRotation($src, (int)$exif['Orientation']);
                [$w, $h] = [imagesx($src), imagesy($src)];
            }
        }

        // 비율 유지 썸네일
        $ratio = min(THUMBNAIL_WIDTH / $w, THUMBNAIL_HEIGHT / $h);
        $nw    = (int)($w * $ratio);
        $nh    = (int)($h * $ratio);
        $thumb = imagecreatetruecolor($nw, $nh);

        // PNG 투명도 처리
        if ($type === IMAGETYPE_PNG) {
            imagealphablending($thumb, false);
            imagesavealpha($thumb, true);
            $bg = imagecolorallocatealpha($thumb, 255, 255, 255, 127);
            imagefill($thumb, 0, 0, $bg);
        }

        imagecopyresampled($thumb, $src, 0, 0, 0, 0, $nw, $nh, $w, $h);
        imagejpeg($thumb, $thumbPath, 85);
        imagedestroy($src);
        imagedestroy($thumb);

        return $thumbPath;
    }

    private static function applyExifRotation(\GdImage $img, int $orientation): \GdImage {
        return match ($orientation) {
            3 => imagerotate($img, 180, 0),
            6 => imagerotate($img, -90, 0),
            8 => imagerotate($img, 90, 0),
            default => $img,
        };
    }

    private static function isImage(string $mime): bool {
        return str_starts_with($mime, 'image/');
    }

    private static function detectFileType(string $originalName, string $ext, string $mime): string {
        $lower = mb_strtolower($originalName);
        if (str_contains($lower, '보장분석') || str_contains($lower, '보장분석표')) return '보장분석표';
        if (str_contains($lower, '인적사항')) return '인적사항';
        if (str_contains($lower, '제안서') || str_contains($lower, '제안')) return '제안서';
        if (str_contains($lower, '청약서') || str_contains($lower, '청약')) return '청약서';
        if ($mime === 'application/pdf') return 'PDF';
        if (str_starts_with($mime, 'image/')) return '이미지';
        return '기타';
    }
}
