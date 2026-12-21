<?php

declare(strict_types=1);

namespace ParadoxLabs\TokenBase\Test\Unit\Observer\AdminNotification;

use Magento\Framework\Filesystem\Io\File;
use Magento\Framework\Module\Dir;
use Magento\Framework\Module\ModuleListInterface;
use Magento\Framework\UrlInterface;
use ParadoxLabs\TokenBase\Helper\Data;
use ParadoxLabs\TokenBase\Observer\AdminNotification\Feed;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for the TokenBase update feed URL, module version lookup, and cache key.
 */
class FeedTest extends TestCase
{
    private Data|MockObject $helper;
    private Dir|MockObject $moduleDir;
    private File|MockObject $fileHandler;
    private ModuleListInterface|MockObject $moduleList;

    /**
     * @var string[] Module name => version ('' = composer.json without version, null = unreadable)
     */
    private array $versions = [];

    /**
     * @var string[]
     */
    private array $dirLookups = [];

    private string $baseUrl = 'https://Shop.Example.com/';

    protected function setUp(): void
    {
        $this->helper      = $this->createMock(Data::class);
        $this->moduleDir   = $this->createMock(Dir::class);
        $this->fileHandler = $this->createMock(File::class);
        $this->moduleList  = $this->createMock(ModuleListInterface::class);

        $this->moduleDir->method('getDir')->willReturnCallback(
            function (string $module): string {
                $this->dirLookups[] = $module;

                if (!array_key_exists($module, $this->versions)) {
                    throw new \InvalidArgumentException('Module ' . $module . ' is not registered');
                }

                return '/mod/' . $module;
            }
        );

        $this->fileHandler->method('read')->willReturnCallback(
            function (string $path): string {
                $module  = substr($path, strlen('/mod/'), -strlen('/composer.json'));
                $version = $this->versions[$module];

                if ($version === null) {
                    throw new \RuntimeException('unreadable');
                }

                return $version === '' ? '{"name":"x"}' : json_encode(['version' => $version]);
            }
        );
    }

    /**
     * @param array $methods code => payment config
     * @param string[] $modules
     * @return Feed
     */
    private function createFeed(array $methods, array $modules = []): Feed
    {
        $this->helper->method('getPaymentMethods')->willReturn($methods);
        $this->helper->method('getAllMethods')->willReturn(array_keys($methods));
        $this->moduleList->method('getNames')->willReturn($modules);

        return $this->buildFeed(Feed::class);
    }

    /**
     * @param class-string<Feed> $class
     * @return Feed
     */
    private function buildFeed(string $class): Feed
    {
        // Feed's parent constructor dependencies are only used by paths we don't exercise; stub the cache manager.
        $reflection = new \ReflectionClass($class);
        /** @var Feed $feed */
        $feed = $reflection->newInstanceWithoutConstructor();

        $props = [
            'helper'      => $this->helper,
            'moduleDir'   => $this->moduleDir,
            'fileHandler' => $this->fileHandler,
        ];
        foreach ($props as $name => $value) {
            $prop = new \ReflectionProperty(Feed::class, $name);
            $prop->setValue($feed, $value);
        }

        $prop = new \ReflectionProperty(Feed::class, 'moduleList');
        $prop->setValue($feed, $this->moduleList);
        $prop = new \ReflectionProperty(Feed::class, 'moduleVersions');
        $prop->setValue($feed, []);

        $urlBuilder = $this->createMock(UrlInterface::class);
        $urlBuilder->method('getBaseUrl')->willReturn($this->baseUrl);
        $prop = new \ReflectionProperty(Feed::class, 'urlBuilder');
        $prop->setValue($feed, $urlBuilder);

        return $feed;
    }

    private function parse(string $url): array
    {
        $this->assertStringStartsWith('https://store.paradoxlabs.com/updates.php?', $url);
        parse_str((string)parse_url($url, PHP_URL_QUERY), $query);

        return $query;
    }

    public function testUrlResolvesMethodModuleVersions(): void
    {
        $this->versions = [
            'ParadoxLabs_TokenBase' => '5.1.1',
            'ParadoxLabs_Authnetcim' => '6.2.0',
            'ParadoxLabs_Cardinity' => '1.0.3',
        ];

        $feed = $this->createFeed(
            [
                'authnetcim' => ['group' => 'tokenbase', 'model' => 'ParadoxLabs\Authnetcim\Gateway\VirtualFacade'],
                'cardinity' => ['group' => 'tokenbase', 'model' => '\ParadoxLabs\Cardinity\Model\Method'],
            ],
            ['ParadoxLabs_Authnetcim', 'ParadoxLabs_TokenBase', 'ParadoxLabs_Cardinity']
        );

        $query = $this->parse($feed->getFeedUrl());

        $this->assertSame('authnetcim:6.2.0,cardinity:1.0.3,tokenbase:5.1.1', $query['key']);
        $this->assertSame('5.1.1', $query['version']);
        $this->assertSame(
            'ParadoxLabs_Authnetcim:6.2.0,ParadoxLabs_Cardinity:1.0.3,ParadoxLabs_TokenBase:5.1.1',
            $query['modules']
        );
    }

    /**
     * @return array<string, array{0: mixed, 1: string}>
     */
    public static function unresolvableModelProvider(): array
    {
        return [
            'missing model'         => [null, 'ParadoxLabs_Ghost'],
            'empty model'           => ['', 'ParadoxLabs_Ghost'],
            'non-string model'      => [['x'], 'ParadoxLabs_Ghost'],
            'no namespace'          => ['Facade', 'ParadoxLabs_Ghost'],
            'one segment namespace' => ['Foo\Bar', 'ParadoxLabs_Ghost'],
            'unregistered module'   => ['Vendor\Missing\Model', 'ParadoxLabs_Ghost'],
            'unreadable file'       => ['Vendor\Broken\Model', 'ParadoxLabs_Ghost'],
            'no version in file'    => ['Vendor\Nover\Model', 'ParadoxLabs_Ghost'],
        ];
    }

    /**
     * @dataProvider unresolvableModelProvider
     */
    #[DataProvider('unresolvableModelProvider')]
    public function testUnresolvableMethodFallsBackToBareCode(mixed $model, string $unused): void
    {
        $this->versions = [
            'ParadoxLabs_TokenBase' => '5.1.1',
            'Vendor_Broken' => null,
            'Vendor_Nover' => '',
        ];

        $config = ['group' => 'tokenbase'];
        if ($model !== null) {
            $config['model'] = $model;
        }

        $feed  = $this->createFeed(['ghost' => $config]);
        $query = $this->parse($feed->getFeedUrl());

        $this->assertSame('ghost,tokenbase:5.1.1', $query['key']);
    }

    public function testEmptyTokenBaseVersionSendsBareKey(): void
    {
        $this->versions = ['ParadoxLabs_TokenBase' => ''];

        $query = $this->parse($this->createFeed([])->getFeedUrl());

        $this->assertSame('tokenbase', $query['key']);
        $this->assertSame('', $query['version']);
    }

    public function testModulesFilteredSortedAndBareWhenVersionUnknown(): void
    {
        $this->versions = [
            'ParadoxLabs_TokenBase' => '5.1.1',
            'ParadoxLabs_Zeta' => '2.0.0',
            'ParadoxLabs_Alpha' => '1.0.0',
            'ParadoxLabs_NoVersion' => '',
        ];

        $feed = $this->createFeed(
            [],
            [
                'Magento_Catalog',
                'ParadoxLabs_Zeta',
                'Other_ParadoxLabs_Thing',
                'ParadoxLabs_TokenBase',
                'ParadoxLabs_NoVersion',
                'ParadoxLabs_Alpha',
                'ParadoxLabs_Unregistered',
            ]
        );

        $query = $this->parse($feed->getFeedUrl());

        $this->assertSame(
            'ParadoxLabs_Alpha:1.0.0,ParadoxLabs_NoVersion,ParadoxLabs_TokenBase:5.1.1,'
            . 'ParadoxLabs_Unregistered,ParadoxLabs_Zeta:2.0.0',
            $query['modules']
        );
    }

    public function testQueryIsRfc3986Encoded(): void
    {
        $this->versions = ['ParadoxLabs_TokenBase' => '5.1.1 beta+1'];

        $url = $this->createFeed([])->getFeedUrl();

        $this->assertStringContainsString('key=tokenbase%3A5.1.1%20beta%2B1', $url);
        $this->assertStringContainsString('&version=5.1.1%20beta%2B1&', $url);
        $this->assertStringNotContainsString('+', $url);
        $this->assertSame('tokenbase:5.1.1 beta+1', $this->parse($url)['key']);
    }

    public function testSiteHashIsStableAndAnonymous(): void
    {
        $this->versions = ['ParadoxLabs_TokenBase' => '5.1.1'];

        $query = $this->parse($this->createFeed([])->getFeedUrl());

        $this->assertSame(substr(hash('sha256', 'https://shop.example.com'), 0, 16), $query['site']);
        $this->assertStringNotContainsString('example', http_build_query($query));
    }

    public function testSiteHashOmittedWithoutBaseUrl(): void
    {
        $this->versions = ['ParadoxLabs_TokenBase' => '5.1.1'];
        $this->baseUrl  = '';

        $this->assertSame('', $this->parse($this->createFeed([])->getFeedUrl())['site']);
    }

    public function testModuleVersionIsMemoizedIncludingFailures(): void
    {
        $this->versions = ['ParadoxLabs_TokenBase' => '5.1.1'];
        $feed = $this->createFeed([]);

        $this->assertSame('5.1.1', $feed->getModuleVersion('ParadoxLabs_TokenBase'));
        $this->assertSame('5.1.1', $feed->getModuleVersion('ParadoxLabs_TokenBase'));
        $this->assertSame('', $feed->getModuleVersion('ParadoxLabs_Missing'));
        $this->assertSame('', $feed->getModuleVersion('ParadoxLabs_Missing'));

        $this->assertSame(['ParadoxLabs_TokenBase', 'ParadoxLabs_Missing'], $this->dirLookups);
    }

    public function testCacheKeyIsOwnAndOverridable(): void
    {
        $cache = new class {
            public array $saved = [];
            public array $loaded = [];
            public array $lifetimes = [];

            public function load(string $key): string
            {
                $this->loaded[] = $key;

                return '123';
            }

            public function save(
                string $data,
                string $key,
                array $tags = [],
                ?int $lifetime = null,
            ): void {
                $this->saved[$key]     = $data;
                $this->lifetimes[$key] = $lifetime;
            }
        };

        $feed = $this->buildFeed(Feed::class);
        $prop = new \ReflectionProperty(\Magento\AdminNotification\Model\Feed::class, '_cacheManager');
        $prop->setValue($feed, $cache);

        $config = $this->createMock(\Magento\Backend\App\ConfigInterface::class);
        $config->method('getValue')->willReturnOnConsecutiveCalls('6', null);
        $prop = new \ReflectionProperty(\Magento\AdminNotification\Model\Feed::class, '_backendConfig');
        $prop->setValue($feed, $config);

        $this->assertSame('123', $feed->getLastUpdate());
        $this->assertSame($feed, $feed->setLastUpdate());
        $this->assertSame(['paradoxlabs_tokenbase_feed_lastcheck'], $cache->loaded);
        $this->assertSame(['paradoxlabs_tokenbase_feed_lastcheck'], array_keys($cache->saved));
        $this->assertSame(['paradoxlabs_tokenbase_feed_lastcheck' => 21600], $cache->lifetimes);

        // No frequency configured: the entry lives for the daily fallback.
        $feed->setLastUpdate();
        $this->assertSame(['paradoxlabs_tokenbase_feed_lastcheck' => 86400], $cache->lifetimes);
    }
}
