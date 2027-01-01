<?php

namespace Winter\Storm\Tests\Database\Attach;

use Exception;
use Winter\Storm\Database\Attach\File;
use Winter\Storm\Database\Attach\Resizer;
use Winter\Storm\Support\Str;
use Winter\Storm\Tests\TestCase;

/**
 * Covers the resize mode a generated thumbnail is named with.
 *
 * `getThumbFilename()` includes the `mode` option in the name of the thumbnail, so only the modes the resizer supports may appear there.
 */
class FileThumbModeTest extends TestCase
{
    protected const MODES = ['exact', 'portrait', 'landscape', 'auto', 'crop', 'fit'];

    protected ?File $storedFile = null;

    public function tearDown(): void
    {
        // Removes the stored attachment along with its thumbnails
        $this->storedFile?->afterDelete();

        parent::tearDown();
    }

    protected function fixturePath(): string
    {
        return dirname(__DIR__, 2) . '/fixtures/attach/avatar.png';
    }

    /** `getThumbFilename()` reads nothing but the id and the file name, so nothing is stored. */
    protected function makeFile(): File
    {
        $file = new File();

        $file->id = 7;
        $file->file_name = 'avatar.png';

        return $file;
    }

    protected function makeStoredFile(): File
    {
        $file = (new File())->fromFile($this->fixturePath(), 'avatar.png');
        $file->id = 7;

        return $this->storedFile = $file;
    }

    /** Names of the thumbnails on disk next to the attachment. */
    protected function storedThumbs(File $file): array
    {
        return array_map('basename', glob(dirname($file->getLocalPath()) . '/thumb_7_*'));
    }

    //
    // Falls back to `auto`
    //

    public function testUnsupportedModesFallBackToAuto(): void
    {
        $file = $this->makeFile();

        foreach (['', '0', 'cover', 'crop ', "crop\0", "crop\n", 'my.name', 'a/b', '../a', '\\..\\a', 'crop_1'] as $mode) {
            $this->assertEquals(
                'thumb_7_100_100_0_0_auto.png',
                $file->getThumbFilename(100, 100, ['mode' => $mode]),
                json_encode($mode) . ' must not reach the thumbnail filename'
            );
        }
    }

    public function testNonStringModesFallBackToAuto(): void
    {
        $file = $this->makeFile();

        foreach ([null, true, false, 0, 1, 1.5, [], ['crop'], new \stdClass()] as $mode) {
            $this->assertEquals(
                'thumb_7_100_100_0_0_auto.png',
                $file->getThumbFilename(100, 100, ['mode' => $mode]),
                get_debug_type($mode) . ' must not reach the thumbnail filename'
            );
        }
    }

    /** The options may also be given as just the mode. */
    public function testTheModeShorthandIsHandledTheSameWay(): void
    {
        $file = $this->makeFile();

        $this->assertEquals('thumb_7_100_100_0_0_auto.png', $file->getThumbFilename(100, 100, 'my.name'));
        $this->assertEquals('thumb_7_100_100_0_0_crop.png', $file->getThumbFilename(100, 100, 'crop'));
    }

    /** The image is resized as `auto` and stored under that name, rather than replaced by the broken image placeholder. */
    public function testAnUnsupportedModeStillProducesAThumbnail(): void
    {
        $file = $this->makeStoredFile();

        $response = $file->outputThumb(20, 20, ['mode' => 'my.name'], true);

        $this->assertEquals(['thumb_7_20_20_0_0_auto.png'], $this->storedThumbs($file));
        $this->assertEquals([20, 20], array_slice(getimagesizefromstring($response->getContent()), 0, 2));
        $this->assertStringEndsWith('/thumb_7_20_20_0_0_auto.png', $file->getThumb(20, 20, ['mode' => 'my.name']));
    }

    //
    // Existing thumbnails keep their names
    //

    public function testSupportedModesAreKept(): void
    {
        $file = $this->makeFile();

        foreach (self::MODES as $mode) {
            $expected = "thumb_7_640_480_0_0_{$mode}.jpg";

            foreach ([$mode, strtoupper($mode), ucfirst($mode), Str::of($mode)] as $given) {
                $this->assertEquals(
                    $expected,
                    $file->getThumbFilename(640, 480, ['mode' => $given, 'extension' => 'jpg'])
                );
            }
        }

        $this->assertEquals('thumb_7_640_480_0_0_auto.png', $file->getThumbFilename(640, 480));
    }

    //
    // The list of modes and the resizer must not drift apart
    //

    public function testTheModesMatchWhatTheResizerSupports(): void
    {
        foreach (File::$thumbModes as $mode) {
            $this->assertInstanceOf(
                Resizer::class,
                Resizer::open($this->fixturePath())->resize(10, 10, ['mode' => $mode])
            );
        }

        try {
            Resizer::open($this->fixturePath())->resize(10, 10, ['mode' => 'my.name']);
        } catch (Exception $ex) {
            $this->assertStringEndsWith(
                'Accepted types: ' . implode(', ', File::$thumbModes) . '.',
                $ex->getMessage()
            );

            return;
        }

        $this->fail('The resizer must reject a mode outside the list');
    }
}
