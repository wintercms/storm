<?php

use Winter\Storm\Filesystem\Filesystem;
use Winter\Storm\Halcyon\Datasource\FileDatasource;
use Winter\Storm\Halcyon\Datasource\Resolver;
use Winter\Storm\Halcyon\MemoryCacheManager;
use Winter\Storm\Halcyon\Model;
use Winter\Storm\Tests\TestCase;

class HalcyonCacheTest extends TestCase
{
    protected $datasource;

    protected $targetFile;

    protected $themesPath;

    public function setUp(): void
    {
        parent::setUp();

        include_once __DIR__.'/../fixtures/halcyon/models/Page.php';

        $this->datasource = new class(__DIR__.'/../fixtures/halcyon/themes/theme1', new Filesystem) extends FileDatasource {
            public $selectOneCalls = 0;

            public function selectOne(string $dirName, string $fileName, string $extension): ?array
            {
                $this->selectOneCalls++;

                return parent::selectOne($dirName, $fileName, $extension);
            }
        };

        $resolver = new Resolver(['theme1' => $this->datasource]);
        $resolver->setDefaultDatasource('theme1');
        Model::setDatasourceResolver($resolver);
        Model::setCacheManager(new MemoryCacheManager($this->app));

        @unlink($this->targetFile = __DIR__.'/../fixtures/halcyon/themes/theme1/pages/cachetest.htm');
    }

    public function tearDown(): void
    {
        @unlink($this->targetFile);
        if ($this->themesPath) {
            (new Filesystem)->deleteDirectory($this->themesPath);
        }
        Model::unsetCacheManager();

        parent::tearDown();
    }

    public function testMissingTemplateIsServedFromCache()
    {
        $this->assertNull(HalcyonTestPage::remember(10)->find('cachetest'));
        $this->assertNull(HalcyonTestPage::remember(10)->find('cachetest'));

        // A new request starts with an empty memory cache and reads the external cache store
        Model::getCacheManager()->driver()->flushInternalCache();
        $this->assertNull(HalcyonTestPage::remember(10)->find('cachetest'));

        $this->assertEquals(1, $this->datasource->selectOneCalls);
    }

    public function testCachedMissIsBustedWhenTemplateIsCreated()
    {
        $this->assertNull(HalcyonTestPage::remember(10)->find('cachetest'));

        file_put_contents($this->targetFile, "title = \"Created\"\n==\n<p>Created</p>");

        $page = HalcyonTestPage::remember(10)->find('cachetest');
        $this->assertNotNull($page);
        $this->assertEquals('Created', $page->title);
        $this->assertEquals(2, $this->datasource->selectOneCalls);
    }

    public function testExistingTemplateIsServedFromCache()
    {
        $this->assertEquals('hello', HalcyonTestPage::remember(10)->find('home')->title);
        $this->assertEquals('hello', HalcyonTestPage::remember(10)->find('home')->title);

        $this->assertEquals(1, $this->datasource->selectOneCalls);
    }

    public function testDatasourcesWithIdenticallyNamedTemplatesDoNotShareCacheEntries()
    {
        $this->useTwoThemesWithMatchingModificationTimes();

        $this->assertSame('<p>First</p>', HalcyonTestPage::on('first')->remember(10)->find('home')->markup);
        $this->assertSame('<p>Second</p>', HalcyonTestPage::on('second')->remember(10)->find('home')->markup);

        // A new request starts with an empty memory cache and reads the external cache store
        Model::getCacheManager()->driver()->flushInternalCache();
        $this->assertSame('<p>First</p>', HalcyonTestPage::on('first')->remember(10)->find('home')->markup);
        $this->assertSame('<p>Second</p>', HalcyonTestPage::on('second')->remember(10)->find('home')->markup);
    }

    /**
     * Modification times are only compared when a single template is selected, so nothing else
     * would stop a cached list from being served to another datasource.
     */
    public function testDatasourcesDoNotShareCachedLists()
    {
        $this->useTwoThemesWithMatchingModificationTimes();

        $this->assertSame(['<p>First</p>'], HalcyonTestPage::on('first')->remember(10)->get()->pluck('markup')->all());
        $this->assertSame(['<p>Second</p>'], HalcyonTestPage::on('second')->remember(10)->get()->pluck('markup')->all());
    }

    protected function useTwoThemesWithMatchingModificationTimes(): void
    {
        $this->themesPath = sys_get_temp_dir() . '/halcyon-cache-' . bin2hex(random_bytes(4));

        $files = new Filesystem;
        $modified = time() - 60;
        $datasources = [];

        foreach (['first' => 'First', 'second' => 'Second'] as $theme => $title) {
            $files->makeDirectory($this->themesPath . '/' . $theme . '/pages', 0755, true);
            $files->put($this->themesPath . '/' . $theme . '/pages/home.htm', "<p>$title</p>");
            touch($this->themesPath . '/' . $theme . '/pages/home.htm', $modified);

            $datasources[$theme] = new FileDatasource($this->themesPath . '/' . $theme, $files);
        }

        Model::setDatasourceResolver(new Resolver($datasources));
    }
}
