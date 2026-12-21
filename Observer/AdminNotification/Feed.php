<?php declare(strict_types=1);
/**
 * Copyright © 2015-present ParadoxLabs, Inc.
 *
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 *
 *   http://www.apache.org/licenses/LICENSE-2.0
 *
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 *
 * Need help? Try our knowledgebase and support system:
 *
 * @link https://support.paradoxlabs.com
 */

namespace ParadoxLabs\TokenBase\Observer\AdminNotification;

use Magento\AdminNotification\Model\InboxFactory;
use Magento\Backend\App\ConfigInterface;
use Magento\Framework\App\DeploymentConfig;
use Magento\Framework\App\ObjectManager;
use Magento\Framework\App\ProductMetadataInterface;
use Magento\Framework\Data\Collection\AbstractDb;
use Magento\Framework\Filesystem\Io\File;
use Magento\Framework\HTTP\Adapter\CurlFactory;
use Magento\Framework\Model\Context;
use Magento\Framework\Model\ResourceModel\AbstractResource;
use Magento\Framework\Module\Dir;
use Magento\Framework\Module\ModuleListInterface;
use Magento\Framework\Registry;
use Magento\Framework\UrlInterface;
use Override;
use ParadoxLabs\TokenBase\Helper\Data;

/**
 * Check for extension updates/notifications and add any to the system.
 */
class Feed extends \Magento\AdminNotification\Model\Feed
{
    /**
     * Cache key for this feed's last check time. Overridden by subclasses so feeds do not starve each other
     * (or Magento's own feed, which uses 'admin_notifications_lastcheck').
     */
    protected const LAST_UPDATE_CACHE_KEY = 'paradoxlabs_tokenbase_feed_lastcheck';

    /**
     * Base URL of the update feed.
     */
    protected const FEED_BASE_URL = 'https://store.paradoxlabs.com/updates.php';

    private const MODULE_PREFIX = 'ParadoxLabs_';

    /**
     * @var string[]
     */
    private array $moduleVersions = [];

    private ModuleListInterface $moduleList;

    /**
     * @param Context $context
     * @param Registry $registry
     * @param ConfigInterface $backendConfig
     * @param InboxFactory $inboxFactory
     * @param CurlFactory $curlFactory
     * @param DeploymentConfig $deploymentConfig
     * @param ProductMetadataInterface $productMetadata
     * @param UrlInterface $urlBuilder
     * @param Data $helper
     * @param Dir $moduleDir
     * @param File $fileHandler
     * @param AbstractResource|null $resource
     * @param AbstractDb|null $resourceCollection
     * @param array $data
     * @param ModuleListInterface|null $moduleList
     */
    public function __construct(
        Context $context,
        Registry $registry,
        ConfigInterface $backendConfig,
        InboxFactory $inboxFactory,
        CurlFactory $curlFactory,
        DeploymentConfig $deploymentConfig,
        ProductMetadataInterface $productMetadata,
        UrlInterface $urlBuilder,
        protected readonly Data $helper,
        protected readonly Dir $moduleDir,
        protected readonly File $fileHandler,
        ?AbstractResource $resource = null,
        ?AbstractDb $resourceCollection = null,
        array $data = [],
        ?ModuleListInterface $moduleList = null
    ) {
        parent::__construct(
            $context,
            $registry,
            $backendConfig,
            $inboxFactory,
            $curlFactory,
            $deploymentConfig,
            $productMetadata,
            $urlBuilder,
            $resource,
            $resourceCollection,
            $data
        );

        // Optional for backward compatibility with subclasses that override the constructor.
        $this->moduleList = $moduleList ?? ObjectManager::getInstance()->get(ModuleListInterface::class);
    }

    /**
     * Retrieve feed url
     *
     * @return string
     */
    #[Override]
    public function getFeedUrl()
    {
        $tokenBaseVersion = $this->getModuleVersion('ParadoxLabs_TokenBase');

        $keys   = $this->getMethodKeys();
        $keys[] = $this->formatVersioned('tokenbase', $tokenBaseVersion);

        $this->_feedUrl = static::FEED_BASE_URL . '?' . http_build_query(
            [
                'key'     => implode(',', $keys),
                'version' => $tokenBaseVersion,
                'modules' => implode(',', $this->getModuleList()),
                'site'    => $this->getSiteHash(),
            ],
            '',
            '&',
            PHP_QUERY_RFC3986
        );

        return $this->_feedUrl;
    }

    /**
     * Stable, anonymous per-site identifier: a truncated hash of the base URL. It makes each site's feed request
     * distinct, so the update server's edge cache holds responses per site rather than sharing them between sites
     * with the same extensions and versions.
     *
     * @return string
     */
    protected function getSiteHash(): string
    {
        try {
            $baseUrl = strtolower(rtrim((string)$this->urlBuilder->getBaseUrl(), '/'));
        } catch (\Throwable $e) {
            return '';
        }

        return $baseUrl !== '' ? substr(hash('sha256', $baseUrl), 0, 16) : '';
    }

    /**
     * Get 'code:version' (or bare 'code') for each tokenbase payment method.
     *
     * @return string[]
     */
    protected function getMethodKeys(): array
    {
        $paymentMethods = $this->helper->getPaymentMethods();
        $keys           = [];

        foreach ($this->helper->getAllMethods() as $code) {
            $model  = $paymentMethods[$code]['model'] ?? '';
            $module = $this->getModuleNameFromClass($model);

            $keys[] = $this->formatVersioned(
                (string)$code,
                $module !== '' ? $this->getModuleVersion($module) : ''
            );
        }

        return $keys;
    }

    /**
     * Get all enabled ParadoxLabs modules as 'Module_Name:version', sorted by name.
     *
     * @return string[]
     */
    protected function getModuleList(): array
    {
        $names = [];

        foreach ($this->moduleList->getNames() as $name) {
            if (str_starts_with((string)$name, self::MODULE_PREFIX)) {
                $names[] = (string)$name;
            }
        }

        sort($names, SORT_STRING);

        $modules = [];
        foreach ($names as $name) {
            $modules[] = $this->formatVersioned($name, $this->getModuleVersion($name));
        }

        return $modules;
    }

    /**
     * Derive a module name from a class name: first two namespace segments joined by '_'.
     *
     * @param mixed $class
     * @return string
     */
    private function getModuleNameFromClass(mixed $class): string
    {
        if (!is_string($class) || $class === '') {
            return '';
        }

        $parts = explode('\\', ltrim($class, '\\'));

        if (count($parts) < 3 || $parts[0] === '' || $parts[1] === '') {
            return '';
        }

        return $parts[0] . '_' . $parts[1];
    }

    /**
     * Join a name and version as 'name:version'; bare name if the version is empty.
     *
     * @param string $name
     * @param string $version
     * @return string
     */
    protected function formatVersioned(string $name, string $version): string
    {
        return $version !== '' ? $name . ':' . $version : $name;
    }

    /**
     * Get version of the specified module from its composer.json.
     *
     * @param string $module
     * @return string
     */
    public function getModuleVersion($module)
    {
        if (isset($this->moduleVersions[$module])) {
            return $this->moduleVersions[$module];
        }

        try {
            $composerFile = $this->fileHandler->read(
                $this->moduleDir->getDir($module) . '/composer.json'
            );

            $composer = json_decode((string)$composerFile, true);
            $version  = is_array($composer) ? (string)($composer['version'] ?? '') : '';
        } catch (\Throwable $e) {
            $version = '';
        }

        $this->moduleVersions[$module] = $version;

        return $version;
    }

    /**
     * Retrieve Update Frequency
     *
     * @return int
     */
    #[Override]
    public function getFrequency()
    {
        // If frequency is 0 (or AdminNotification is disabled), default to checking daily.
        return parent::getFrequency() ?: 86400;
    }

    /**
     * Retrieve last update time, from this feed's own cache key.
     *
     * @return int|string|false
     */
    #[Override]
    public function getLastUpdate()
    {
        return $this->_cacheManager->load(static::LAST_UPDATE_CACHE_KEY);
    }

    /**
     * Set last update time (now), in this feed's own cache key. The entry lives as long as the check frequency;
     * the cache's default lifetime (two hours) would otherwise force a check sooner than a longer frequency allows.
     *
     * @return $this
     */
    #[Override]
    public function setLastUpdate()
    {
        $this->_cacheManager->save(
            (string)time(),
            static::LAST_UPDATE_CACHE_KEY,
            [],
            (int)$this->getFrequency(),
        );

        return $this;
    }
}
