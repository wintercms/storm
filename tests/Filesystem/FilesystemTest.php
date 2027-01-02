<?php

use Winter\Storm\Filesystem\Filesystem;

class FilesystemTest extends TestCase
{
    protected ?Filesystem $filesystem = null;

    public function setUp(): void
    {
        $this->filesystem = new Filesystem();
    }

    public function testUnique()
    {
        $cases = [
            // Free paths are returned as provided
            ['winter.cms', 'winter.cms', []],
            ['winter.cms', 'winter.cms', ['winter_1.cms']],

            // The first free number is used
            ['winter_1.cms', 'winter.cms', ['winter.cms']],
            ['winter_2.cms', 'winter.cms', ['winter.cms', 'winter_1.cms', 'winter_3.cms']],
            ['winter_1_1.cms', 'winter_1.cms', ['winter_1.cms']],

            // Only the name changes, whichever directory separator is used
            ['/media/v1.2/winter_1.cms', '/media/v1.2/winter.cms', ['/media/v1.2/winter.cms']],
            ['media\\v1.2\\winter_1.cms', 'media\\v1.2\\winter.cms', ['media\\v1.2\\winter.cms']],

            // Only the last extension is an extension, and not every name has one
            ['winter.tar_1.gz', 'winter.tar.gz', ['winter.tar.gz']],
            ['v1.2/README_1', 'v1.2/README', ['v1.2/README']],
            ['media/.htaccess_1', 'media/.htaccess', ['media/.htaccess']],
            ['été_1.txt', 'été.txt', ['été.txt']],
        ];

        foreach ($cases as [$expected, $path, $taken]) {
            $this->assertSame($expected, $this->filesystem->unique($path, fn ($path) => in_array($path, $taken, true)));
        }
    }

    public function testUniqueWithSeparator()
    {
        $this->assertSame('winter 1.cms', $this->filesystem->unique('winter.cms', fn ($path) => $path === 'winter.cms', ' '));
    }

    public function testUniqueDirectory()
    {
        $exists = fn ($path) => in_array($path, ['media/v1.2', 'media/v1.2_1'], true);

        $this->assertSame('media/v1.2_2', $this->filesystem->unique('media/v1.2', $exists, directory: true));
    }

    /**
     * Whether two names are the same file is up to the callback, as it depends on where they are stored
     */
    public function testUniqueLeavesTheComparisonToTheCallback()
    {
        $exists = fn ($path) => in_array(strtolower($path), ['winter.cms', 'winter_1.cms'], true);

        $this->assertSame('WINTER_2.cms', $this->filesystem->unique('WINTER.cms', $exists));
    }

    /**
     * @dataProvider providePathsForIsAbsolutePath
     * @see Symfony\Component\Filesystem\Tests\FilesystemTest::testIsAbsolutePath
     */
    public function testIsAbsolutePath($path, $expectedResult)
    {
        $result = $this->filesystem->isAbsolutePath($path);

        $this->assertEquals($expectedResult, $result);
    }

    public function providePathsForIsAbsolutePath()
    {
        return [
            ['/var/lib', true],
            ['c:\\\\var\\lib', true],
            ['\\var\\lib', true],
            ['var/lib', false],
            ['../var/lib', false],
            ['', false],
        ];
    }

    /**
     * @dataProvider provideSizesForSizeToBytes
     */
    public function testSizeToBytes($input, $expectedBytes)
    {
        $result = $this->filesystem->sizeToBytes($input);

        $this->assertEquals($expectedBytes, $result);
    }

    public function provideSizesForSizeToBytes()
    {
        return [
            ['1 byte', '1'],
            ['1024 bytes', '1024'],
            ['1 KB', '1024'],
            ['1 MB', '1048576'],
            ['2.5 MB', '2621440'],
            ['1 GB', '1073741824'],
            ['1.5 GB', '1610612736'],
            ['2G', '2147483648'],    // PHP shorthand
            ['512M', '536870912'],   // PHP shorthand
            ['256K', '262144'],      // PHP shorthand
        ];
    }

    /**
     * @dataProvider provideBytesForSizeToString
     */
    public function testSizeToString($bytes, $expectedString)
    {
        $result = $this->filesystem->sizeToString($bytes);

        $this->assertEquals($expectedString, $result);
    }

    public function provideBytesForSizeToString()
    {
        return [
            [1, '1 byte'],
            [512, '512 bytes'],
            [1024, '1.00 KB'],
            [1536, '1.50 KB'],
            [1048576, '1.00 MB'],
            [1572864, '1.50 MB'],
            [1073741824, '1.00 GB'],
            [1610612736, '1.50 GB'],
        ];
    }

    /**
     * @dataProvider provideInvalidSizesForSizeToBytes
     */
    public function testSizeToBytesInvalidInput($input)
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->filesystem->sizeToBytes($input);
    }

    public function provideInvalidSizesForSizeToBytes()
    {
        return [
            ['-1G'],               // Negative value
            ['abc MB'],            // Invalid numeric value
            ['1.5 XB'],            // Unsupported unit
            ['gigabyte'],          // Unsupported unit without value
            [''],                  // Empty string
            ['1.23.45 MB'],        // Malformed input
        ];
    }
}
