<?php

namespace Winter\Storm\Tests\Database\Attach;

use Illuminate\Http\Response;
use Winter\Storm\Database\Attach\File;
use Winter\Storm\Tests\TestCase;

/**
 * Covers the size in the name of the thumbnail that `outputThumb()` reads.
 *
 * `getThumb()` stores a thumbnail under integer sizes, so `outputThumb()` has to read it back under the same ones whatever type it was given.
 */
class FileThumbSizeTest extends TestCase
{
    protected File $file;

    public function setUp(): void
    {
        parent::setUp();

        $this->file = (new File())->fromFile(dirname(__DIR__, 2) . '/fixtures/attach/avatar.png', 'avatar.png');
        $this->file->id = 7;
    }

    public function tearDown(): void
    {
        // Removes the stored attachment along with its thumbnails
        $this->file->afterDelete();

        parent::tearDown();
    }

    protected function thumbPath(string $name): string
    {
        return dirname($this->file->getLocalPath()) . '/' . $name;
    }

    /** Names of the thumbnails on disk next to the attachment. */
    protected function storedThumbs(): array
    {
        return array_map('basename', glob($this->thumbPath('thumb_7_*')));
    }

    protected function assertServes(string $name, Response $response): void
    {
        $this->assertEquals([$name], $this->storedThumbs());
        $this->assertStringContainsString($name, $response->headers->get('Content-Disposition'));
        $this->assertStringEqualsFile($this->thumbPath($name), $response->getContent());
    }

    /** @dataProvider sizes */
    public function testTheStoredThumbnailIsTheOneServed($width, $height, string $expected): void
    {
        $this->assertServes($expected, $this->file->outputThumb($width, $height, [], true));
    }

    public static function sizes(): array
    {
        return [
            'integers' => [20, 30, 'thumb_7_20_30_0_0_auto.png'],
            'numeric strings' => ['20', '30', 'thumb_7_20_30_0_0_auto.png'],
            'zero' => [0, 20, 'thumb_7_0_20_0_0_auto.png'],
            'zero string' => ['20', '0', 'thumb_7_20_0_0_0_auto.png'],
            'null' => [null, 20, 'thumb_7_0_20_0_0_auto.png'],
            'auto' => [20, 'auto', 'thumb_7_20_0_0_0_auto.png'],
            'float' => [20.5, 30, 'thumb_7_20_30_0_0_auto.png'],
            'width with a suffix' => ['20px', 30, 'thumb_7_20_30_0_0_auto.png'],
            'height with a suffix' => [20, '30px', 'thumb_7_20_30_0_0_auto.png'],
        ];
    }

    /** A file that happens to match the size as it was given is not the thumbnail that was generated. */
    public function testAFileNamedAfterTheGivenSizeIsNotServed(): void
    {
        file_put_contents($this->thumbPath('thumb_7_20_30px_0_0_auto.png'), 'other file');

        $response = $this->file->outputThumb(20, '30px', [], true);

        $this->assertStringEqualsFile($this->thumbPath('thumb_7_20_30_0_0_auto.png'), $response->getContent());
    }
}
