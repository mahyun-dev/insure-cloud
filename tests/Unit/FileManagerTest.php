<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class FileManagerTest extends TestCase
{
    private const THUMB_USER_ID = 4242;

    private string $workDir;

    protected function setUp(): void
    {
        $this->workDir = sys_get_temp_dir() . '/ic-filemanager-' . bin2hex(random_bytes(4));
        mkdir($this->workDir, 0750, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->workDir . '/*') ?: [] as $file) {
            if (is_file($file)) unlink($file);
        }
        if (is_dir($this->workDir)) rmdir($this->workDir);

        // 썸네일 테스트가 생성한 디렉토리 정리
        $thumbDir = UPLOAD_DIR . self::THUMB_USER_ID . '/thumbs/';
        foreach (glob($thumbDir . '*') ?: [] as $file) {
            unlink($file);
        }
        if (is_dir($thumbDir)) rmdir($thumbDir);
        if (is_dir(UPLOAD_DIR . self::THUMB_USER_ID)) rmdir(UPLOAD_DIR . self::THUMB_USER_ID);
    }

    // ─── delete ───────────────────────────────────────────────────
    public function testDeleteRemovesStorageFileAndThumbnail(): void
    {
        $file  = $this->makeFile('doc.pdf');
        $thumb = $this->makeFile('doc_thumb.jpg');

        FileManager::delete($file, $thumb);

        self::assertFileDoesNotExist($file);
        self::assertFileDoesNotExist($thumb);
    }

    public function testDeleteWithoutThumbnailOnlyRemovesStorageFile(): void
    {
        $file = $this->makeFile('doc.pdf');

        FileManager::delete($file);

        self::assertFileDoesNotExist($file);
    }

    public function testDeleteIsIdempotentForMissingPaths(): void
    {
        FileManager::delete($this->workDir . '/missing.pdf', $this->workDir . '/missing_thumb.jpg');
        FileManager::delete('', null);

        $this->addToAssertionCount(1); // 예외 없이 통과
    }

    public function testDeleteIgnoresDirectoryPaths(): void
    {
        FileManager::delete($this->workDir);

        self::assertDirectoryExists($this->workDir);
    }

    // ─── isImage ──────────────────────────────────────────────────
    /**
     * @dataProvider mimeProvider
     */
    public function testIsImage(string $mime, bool $expected): void
    {
        self::assertSame($expected, self::callPrivate('isImage', [$mime]));
    }

    public static function mimeProvider(): array
    {
        return [
            'jpeg'  => ['image/jpeg', true],
            'png'   => ['image/png', true],
            'webp'  => ['image/webp', true],
            'pdf'   => ['application/pdf', false],
            'text'  => ['text/plain', false],
            'empty' => ['', false],
        ];
    }

    // ─── detectFileType ───────────────────────────────────────────
    /**
     * 파일명 키워드가 MIME 기반 분류보다 우선한다.
     *
     * @dataProvider fileTypeProvider
     */
    public function testDetectFileType(string $name, string $ext, string $mime, string $expected): void
    {
        self::assertSame($expected, self::callPrivate('detectFileType', [$name, $ext, $mime]));
    }

    public static function fileTypeProvider(): array
    {
        return [
            '보장분석표'          => ['보장분석표_홍길동.pdf', 'pdf', 'application/pdf', '보장분석표'],
            '보장분석 축약'        => ['보장분석_홍길동.pdf', 'pdf', 'application/pdf', '보장분석표'],
            '인적사항'            => ['인적사항_홍길동.jpg', 'jpg', 'image/jpeg', '인적사항'],
            '제안서'              => ['가입제안서_KB.pdf', 'pdf', 'application/pdf', '제안서'],
            '청약서'              => ['청약서_삼성.pdf', 'pdf', 'application/pdf', '청약서'],
            '키워드 없는 PDF'      => ['약관.pdf', 'pdf', 'application/pdf', 'PDF'],
            '키워드 없는 이미지'    => ['photo.png', 'png', 'image/png', '이미지'],
            '기타 형식'            => ['data.csv', 'csv', 'text/csv', '기타'],
        ];
    }

    public function testDetectFileTypeIsCaseInsensitiveForAsciiKeywords(): void
    {
        self::assertSame('PDF', self::callPrivate('detectFileType', ['REPORT.PDF', 'pdf', 'application/pdf']));
    }

    // ─── generateThumbnail ────────────────────────────────────────
    /**
     * @requires extension gd
     */
    public function testGenerateThumbnailScalesJpegDownPreservingAspectRatio(): void
    {
        $src = $this->makeJpeg('big.jpg', 900, 300);

        $thumb = self::callPrivate('generateThumbnail', [$src, 'uuid-jpeg', self::THUMB_USER_ID]);

        self::assertIsString($thumb);
        self::assertFileExists($thumb);
        self::assertStringEndsWith('/uuid-jpeg_thumb.jpg', $thumb);

        [$w, $h, $type] = getimagesize($thumb);
        self::assertSame(IMAGETYPE_JPEG, $type);
        self::assertSame(THUMBNAIL_WIDTH, $w);
        self::assertSame(100, $h);

        unlink($thumb);
    }

    /**
     * @requires extension gd
     */
    public function testGenerateThumbnailHandlesPngWithTransparency(): void
    {
        $src   = $this->makePng('logo.png', 200, 400);
        $thumb = self::callPrivate('generateThumbnail', [$src, 'uuid-png', self::THUMB_USER_ID]);

        self::assertIsString($thumb);
        [$w, $h] = getimagesize($thumb);
        self::assertSame(150, $w);
        self::assertSame(THUMBNAIL_HEIGHT, $h);

        unlink($thumb);
    }

    /**
     * @requires extension gd
     */
    public function testGenerateThumbnailReturnsNullForUnsupportedImageType(): void
    {
        $src = $this->workDir . '/image.bmp';
        $img = imagecreatetruecolor(50, 50);
        imagebmp($img, $src);
        imagedestroy($img);

        self::assertNull(self::callPrivate('generateThumbnail', [$src, 'uuid-bmp', self::THUMB_USER_ID]));
    }

    // ─── applyExifRotation ────────────────────────────────────────
    /**
     * @requires extension gd
     * @dataProvider orientationProvider
     */
    public function testApplyExifRotationSwapsDimensionsForQuarterTurns(int $orientation, int $expectedW, int $expectedH): void
    {
        $img = imagecreatetruecolor(40, 20);

        $rotated = self::callPrivate('applyExifRotation', [$img, $orientation]);

        self::assertSame($expectedW, imagesx($rotated));
        self::assertSame($expectedH, imagesy($rotated));
    }

    public static function orientationProvider(): array
    {
        return [
            'normal (1)'      => [1, 40, 20],
            '180 degrees (3)' => [3, 40, 20],
            '90 cw (6)'       => [6, 20, 40],
            '90 ccw (8)'      => [8, 20, 40],
            'unknown (5)'     => [5, 40, 20],
        ];
    }

    private function makeJpeg(string $name, int $w, int $h): string
    {
        $path = $this->workDir . '/' . $name;
        $img  = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, 10, 120, 240));
        imagejpeg($img, $path, 90);
        imagedestroy($img);

        return $path;
    }

    private function makePng(string $name, int $w, int $h): string
    {
        $path = $this->workDir . '/' . $name;
        $img  = imagecreatetruecolor($w, $h);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, imagecolorallocatealpha($img, 0, 0, 0, 127));
        imagepng($img, $path);
        imagedestroy($img);

        return $path;
    }

    private function makeFile(string $name): string
    {
        $path = $this->workDir . '/' . $name;
        file_put_contents($path, 'content');

        return $path;
    }

    /** @param array<int, mixed> $args */
    private static function callPrivate(string $method, array $args): mixed
    {
        $ref = new ReflectionMethod(FileManager::class, $method);
        $ref->setAccessible(true);

        return $ref->invokeArgs(null, $args);
    }
}
