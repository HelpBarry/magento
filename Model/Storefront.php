<?php

namespace Bluebarry\Bluebarry\Model;

use Bluebarry\Bluebarry\Model\Api\Client;
use Magento\Framework\App\Cache\Type\Config as ConfigCache;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\DataObject;
use Magento\Framework\DataObject\IdentityInterface;
use Magento\Framework\Event\ManagerInterface as EventManager;
use Magento\Framework\FlagManager;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Api\Data\WebsiteInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * What each website shows from bluebarry, chosen in Studio: search (the search box's configuration
 * and whether bluebarry's results replace the catalog search results page), the elements on product
 * and cart pages (Block\Placement), which products have a product check quiz, and each quiz's button.
 *
 * Kept here, read from bluebarry with the website's API key every hour and whenever bluebarry
 * asks (Controller\Command\Index, "settings.refresh"), so a shopper's page never waits for bluebarry.
 * When it changes, the pages that print it leave the full page cache (and Varnish) by their tag.
 */
class Storefront
{
    public const FLAG = 'bluebarry_storefront';

    /**
     * Which products have a product check quiz, per website: a store can have thousands, so they are
     * kept apart from the settings every page reads, and only product pages with the button read them.
     */
    public const CHECKS_FLAG = 'bluebarry_product_checks';

    /**
     * The elements Studio can switch on. The product check button has no switch: it shows on every
     * product with a product check quiz, as that quiz sets it up (productCheckButton()).
     */
    private const PLACEMENTS = ['productChat', 'productRecommendations', 'cartRecommendations'];

    /** The cache tag of every page that prints the settings (Block\Advisor), per website: cacheTag(). */
    public const CACHE_TAG = 'bluebarry_storefront';

    /** How long after a change a page may still have kept the old settings. */
    private const SETTLE = 1800;

    /** How long a page that rendered the old settings may still take to reach the page cache. */
    private const RENDER = 60;

    /**
     * @var Config
     */
    private $config;

    /**
     * @var Client
     */
    private $client;

    /**
     * @var StoreManagerInterface
     */
    private $storeManager;

    /**
     * @var FlagManager
     */
    private $flags;

    /**
     * @var EventManager
     */
    private $events;

    /**
     * @var CacheInterface
     */
    private $cache;

    /**
     * @var LockManagerInterface
     */
    private $locks;

    /**
     * @param Config $config
     * @param Client $client
     * @param StoreManagerInterface $storeManager
     * @param FlagManager $flags
     * @param EventManager $events
     * @param CacheInterface $cache
     * @param LockManagerInterface $locks
     */
    public function __construct(
        Config $config,
        Client $client,
        StoreManagerInterface $storeManager,
        FlagManager $flags,
        EventManager $events,
        CacheInterface $cache,
        LockManagerInterface $locks
    ) {
        $this->config = $config;
        $this->client = $client;
        $this->storeManager = $storeManager;
        $this->flags = $flags;
        $this->events = $events;
        $this->cache = $cache;
        $this->locks = $locks;
    }

    /**
     * Search for a website: its profile and whether the results page is bluebarry's, or null while off.
     * Only for the Tenant ID the settings were read for.
     *
     * @param int|string $websiteId
     * @param string $tenantId the store view's
     * @return array{profileId: string, resultsPage: bool}|null
     */
    public function search($websiteId, string $tenantId): ?array
    {
        $settings = $this->cached()[(int) $websiteId] ?? null;
        if (!$settings || strtolower((string) ($settings['tenantId'] ?? '')) !== strtolower($tenantId)) {
            return null;
        }
        return $settings['search'] ?? null;
    }

    /**
     * An element Studio switched on for a website, or null while it is off: productChat,
     * productRecommendations and cartRecommendations (with recommendationId).
     * Only for the Tenant ID the settings were read for.
     *
     * @param int|string $websiteId
     * @param string $tenantId the store view's
     * @param string $name
     * @return array|null
     */
    public function placement($websiteId, string $tenantId, string $name): ?array
    {
        $settings = $this->cached()[(int) $websiteId] ?? null;
        if (!$settings || strtolower((string) ($settings['tenantId'] ?? '')) !== strtolower($tenantId)) {
            return null;
        }
        $placement = $settings['placements'][$name] ?? null;
        return is_array($placement) ? $placement : null;
    }

    /**
     * The product check quiz of a product (as bluebarry groups it: a configurable product's own id),
     * or null when it has none. Only for the Tenant ID the settings were read for.
     *
     * @param int|string $websiteId
     * @param string $tenantId the store view's
     * @param string $productId
     * @return string|null the quiz's id
     */
    public function productCheck($websiteId, string $tenantId, string $productId): ?string
    {
        $settings = $this->cached()[(int) $websiteId] ?? null;
        if (!$settings || empty($settings['checks']) || strtolower((string) ($settings['tenantId'] ?? '')) !== strtolower($tenantId)) {
            return null;
        }
        $checks = $this->checks((int) $websiteId, (string) $settings['checks']);
        // Read for other settings than the pages have now: a refresh is saving them. No button until
        // both agree again.
        if (($checks['version'] ?? null) !== $settings['checks']) {
            return null;
        }
        $quiz = $checks['products'][$productId] ?? null;
        return is_string($quiz) ? $quiz : null;
    }

    /**
     * The text and look a product check quiz set for its button, or an empty array for the defaults.
     * Only for the Tenant ID the settings were read for.
     *
     * @param int|string $websiteId
     * @param string $tenantId the store view's
     * @param string $quizId
     * @return array{text?: string, backgroundColor?: string, textColor?: string, cornerRadius?: int, fullWidth?: bool}
     */
    public function productCheckButton($websiteId, string $tenantId, string $quizId): array
    {
        $settings = $this->cached()[(int) $websiteId] ?? null;
        if (!$settings || strtolower((string) ($settings['tenantId'] ?? '')) !== strtolower($tenantId)) {
            return [];
        }
        $button = $settings['buttons'][strtolower($quizId)] ?? null;
        return is_array($button) ? $button : [];
    }

    /**
     * Reads every connected website's settings (the cron).
     *
     * @return void
     */
    public function refreshAll(): void
    {
        foreach ($this->storeManager->getWebsites() as $website) {
            try {
                $this->refresh($website);
            } catch (\Exception $e) {
                // One website's trouble never keeps the others' settings stale; tried again next run.
            }
        }
    }

    /**
     * Reads a website's settings from bluebarry, and clears the pages that print them when they changed.
     *
     * @param WebsiteInterface $website
     * @param int $timeout seconds the read may take, at most 10
     * @return string|null the settings' version, or null when they could not be read
     */
    public function refresh(WebsiteInterface $website, int $timeout = 10): ?string
    {
        $websiteId = (int) $website->getId();
        // When this read started, before the credentials are read: a read (or disconnect) that began
        // later and saved already wins over this one.
        $started = self::now();
        $tenantId = $this->config->getWebsiteTenantId($websiteId);
        $apiKey = $this->config->getWebsiteApiKey($websiteId);
        if ($tenantId === null || $apiKey === null) {
            $this->save($websiteId, null, $started);
            return null;
        }
        $response = $this->client->get('/data/magento/storefront', $apiKey, max(1, min(10, $timeout)));
        $answer = $response->isSuccess() ? json_decode($response->getBody(), true) : null;
        if (!is_array($answer) || strtolower((string) ($answer['tenantId'] ?? '')) !== strtolower($tenantId)) {
            return null; // kept as it was: a bad answer never switches a store's search off
        }
        if (!array_key_exists('search', $answer)) {
            return null;
        }
        // Only an explicit null switches search off; anything else unexpected keeps what the store has.
        $search = null;
        if (is_array($answer['search']) && Visitor::isUuid($answer['search']['profileId'] ?? null)
            && is_bool($answer['search']['resultsPage'] ?? null)) {
            $search = [
                'profileId' => strtolower($answer['search']['profileId']),
                'resultsPage' => $answer['search']['resultsPage'],
            ];
        } elseif ($answer['search'] !== null) {
            return null;
        }
        $version = (string) ($answer['version'] ?? '');
        $settings = ['tenantId' => strtolower($tenantId), 'version' => $version, 'search' => $search];
        $placements = self::placements($answer['placements'] ?? null);
        if ($placements) {
            $settings['placements'] = $placements;
        }
        // One per quiz, so few: kept with what every page reads, and a change purges the pages.
        $buttons = self::productCheckButtons($answer['productCheckButtons'] ?? null);
        if ($buttons) {
            $settings['buttons'] = $buttons;
        }
        $checks = self::productChecks($answer['productChecks'] ?? null);
        if ($checks) {
            // The pages know the checks by this: they change with any product's quiz.
            $settings['checks'] = hash('sha256', (string) json_encode($checks));
        }
        $this->save($websiteId, $settings, $started, $checks);
        return $version;
    }

    /**
     * The elements switched on, as the module keeps them: only known ones, only while on, with only
     * the fields it prints. A bluebarry from before placements sends none.
     *
     * @param mixed $answer
     * @return array
     */
    private static function placements($answer): array
    {
        $placements = [];
        foreach (self::PLACEMENTS as $name) {
            $placement = is_array($answer) ? ($answer[$name] ?? null) : null;
            if (!is_array($placement) || ($placement['enabled'] ?? null) !== true) {
                continue;
            }
            if ($name === 'productChat') {
                $placements[$name] = [];
            } elseif (Visitor::isUuid($placement['recommendationId'] ?? null)) {
                $placements[$name] = ['recommendationId' => strtolower($placement['recommendationId'])];
            }
        }
        return $placements;
    }

    /**
     * Quiz id => the fields of its button it set, each checked, as the look goes into a stylesheet.
     *
     * @param mixed $answer
     * @return array<string, array>
     */
    private static function productCheckButtons($answer): array
    {
        $buttons = [];
        foreach (is_array($answer) ? $answer : [] as $quiz => $button) {
            if (!Visitor::isUuid((string) $quiz) || !is_array($button)) {
                continue;
            }
            $kept = [];
            $text = is_string($button['text'] ?? null) ? trim($button['text']) : '';
            if ($text !== '') {
                $kept['text'] = function_exists('mb_substr') ? mb_substr($text, 0, 60) : substr($text, 0, 60);
            }
            foreach (['backgroundColor', 'textColor'] as $color) {
                if (is_string($button[$color] ?? null) && preg_match('/^#[0-9a-f]{6}$/i', $button[$color])) {
                    $kept[$color] = strtolower($button[$color]);
                }
            }
            if (is_int($button['cornerRadius'] ?? null)) {
                $kept['cornerRadius'] = min(40, max(0, $button['cornerRadius']));
            }
            if (($button['fullWidth'] ?? null) === true) {
                $kept['fullWidth'] = true;
            }
            $buttons[strtolower((string) $quiz)] = $kept;
        }
        ksort($buttons, SORT_STRING);
        return $buttons;
    }

    /**
     * Product id => quiz id, for the products bluebarry names with a number and a quiz it names with
     * an id, in the product's order so the same checks are the same text.
     *
     * @param mixed $answer
     * @return array<string, string>
     */
    private static function productChecks($answer): array
    {
        $checks = [];
        foreach (is_array($answer) ? $answer : [] as $product => $quiz) {
            if (ctype_digit((string) $product) && Visitor::isUuid($quiz)) {
                $checks[(string) $product] = strtolower($quiz);
            }
        }
        ksort($checks, SORT_STRING);
        return $checks;
    }

    /**
     * The cache tag of the pages that print a website's settings.
     *
     * @param int $websiteId
     * @return string
     */
    public static function cacheTag(int $websiteId): string
    {
        return self::CACHE_TAG . '_' . $websiteId;
    }

    /**
     * @param int $websiteId
     * @param array|null $settings
     * @param int $started when the read began, in milliseconds
     * @param array<string, string> $checks product id => quiz id
     * @return void
     */
    private function save(int $websiteId, ?array $settings, int $started, array $checks = []): void
    {
        // Websites refresh on their own (the cron, bluebarry's commands): one writes at a time, so
        // none saves over another's newer settings. Not now: the next refresh saves them.
        if (!$this->locks->lock(self::FLAG, 10)) {
            return;
        }
        try {
            if ((int) ($this->state()[$websiteId]['fetched'] ?? 0) <= $started) {
                // Before the settings that name them, so a page never reads settings whose checks
                // are not there yet.
                $this->writeChecks($websiteId, $settings['checks'] ?? null, $checks);
            }
            $this->write($websiteId, $settings, $started);
        } finally {
            $this->locks->unlock(self::FLAG);
        }
    }

    /**
     * @param int $websiteId
     * @param string|null $version the settings' name for these checks, or null when there are none
     * @param array<string, string> $checks
     * @return void
     */
    private function writeChecks(int $websiteId, ?string $version, array $checks): void
    {
        $all = $this->flags->getFlagData(self::CHECKS_FLAG);
        $all = is_array($all) ? $all : [];
        $before = $all[$websiteId]['version'] ?? null;
        if ($before === $version) {
            return;
        }
        if ($version === null) {
            unset($all[$websiteId]);
        } else {
            $all[$websiteId] = ['version' => $version, 'products' => $checks];
        }
        $this->flags->saveFlag(self::CHECKS_FLAG, $all);
        if (is_string($before)) {
            // Only to free the space: no page with the new settings reads the old checks' entry.
            $this->cache->remove(self::checksKey($websiteId, $before));
        }
    }

    /**
     * A website's product checks as product pages read them: from Magento's cache, so rendering one
     * costs no query.
     *
     * @param int $websiteId
     * @param string $version the checks the page's settings name
     * @return array{version?: string, products?: array<string, string>}
     */
    private function checks(int $websiteId, string $version): array
    {
        $key = self::checksKey($websiteId, $version);
        $cached = $this->cache->load($key);
        if (is_string($cached) && is_array($decoded = json_decode($cached, true))) {
            return $decoded;
        }
        $all = $this->flags->getFlagData(self::CHECKS_FLAG);
        $checks = is_array($all) && is_array($all[$websiteId] ?? null) ? $all[$websiteId] : [];
        if (($checks['version'] ?? null) === $version) {
            $this->cache->save((string) json_encode($checks), $key, [ConfigCache::CACHE_TAG]);
        }
        return $checks;
    }

    /**
     * Where a version of a website's checks is cached. Each version has its own entry: a page that read
     * the checks before a refresh and caches them after it fills the old version's entry, which pages
     * with the new settings never read.
     *
     * @param int $websiteId
     * @param string $version
     * @return string
     */
    private static function checksKey(int $websiteId, string $version): string
    {
        return self::CHECKS_FLAG . '_' . $websiteId . '_' . $version;
    }

    /**
     * @param int $websiteId
     * @param array|null $settings
     * @param int $started when the read began, in milliseconds
     * @return void
     */
    private function write(int $websiteId, ?array $settings, int $started): void
    {
        $state = $this->state();
        $before = $state[$websiteId] ?? null;
        if ((int) ($before['fetched'] ?? 0) > $started) {
            return; // decided later already: newer settings, or a disconnect or reconnect since
        }
        // Not connected is kept too, with when that was decided: a read begun before a disconnect must
        // not bring the website's search back.
        $next = $settings ?? [];
        if ($before !== null && self::content($before) === self::content($next)) {
            $cached = $this->cache->load(self::FLAG);
            $age = time() - (int) ($before['written'] ?? 0);
            if (empty($before['settled']) && $age >= self::RENDER) {
                // A page that rendered the old settings during the change can reach the page cache
                // after its purge, whatever the settings cache holds now: purged once more, later.
                $state[$websiteId]['settled'] = true;
                $this->flags->saveFlag(self::FLAG, $state);
            } elseif (is_string($cached) && json_decode($cached, true) == $state) {
                return; // pages read what is saved
            } elseif (!is_string($cached) && $age >= self::SETTLE) {
                // A page that read the settings while they changed may have kept the old ones: in the
                // settings cache (it differs) or only in the page cache (the settings cache is gone then).
                // Long after a change, a missing entry is just a cold cache.
                return;
            }
        } else {
            $state[$websiteId] = $next + ['fetched' => $started, 'written' => time()];
            if ($before === null && $next === []) {
                // A website that never had settings shows none either way: its pages stay cached.
                $state[$websiteId]['settled'] = true;
                $this->flags->saveFlag(self::FLAG, $state);
                $this->cache->save((string) json_encode($state), self::FLAG, [ConfigCache::CACHE_TAG]);
                return;
            }
            $this->flags->saveFlag(self::FLAG, $state);
        }
        $this->cache->remove(self::FLAG);
        $this->purge($websiteId);
    }

    /**
     * The website's pages leave the built-in page cache and Varnish: the same event Magento's own
     * saves use, with the tag only that website's pages carry.
     *
     * @param int $websiteId
     * @return void
     */
    private function purge(int $websiteId): void
    {
        $this->events->dispatch('clean_cache_by_tags', ['object' => new class ($websiteId) extends DataObject implements IdentityInterface {
            /**
             * @var int
             */
            private $websiteId;

            /**
             * @param int $websiteId
             */
            public function __construct(int $websiteId)
            {
                parent::__construct();
                $this->websiteId = $websiteId;
            }

            /**
             * @return string[]
             */
            public function getIdentities()
            {
                return [Storefront::cacheTag($this->websiteId)];
            }
        }]);
    }

    /**
     * Milliseconds: exact in the flag's and the cache's JSON, which Magento writes with 14 digits.
     *
     * @return int
     */
    private static function now(): int
    {
        return (int) round(microtime(true) * 1000);
    }

    /**
     * What a website shows, without when it was read, saved and purged again.
     *
     * @param array $settings
     * @return array
     */
    private static function content(array $settings): array
    {
        return array_diff_key($settings, ['fetched' => true, 'written' => true, 'settled' => true]);
    }

    /**
     * The settings as pages read them: from Magento's cache, so rendering a page costs no query.
     *
     * @return array
     */
    private function cached(): array
    {
        $cached = $this->cache->load(self::FLAG);
        if (is_string($cached) && is_array($decoded = json_decode($cached, true))) {
            return $decoded;
        }
        $state = $this->state();
        $this->cache->save((string) json_encode($state), self::FLAG, [ConfigCache::CACHE_TAG]);
        return $state;
    }

    /**
     * @return array
     */
    private function state(): array
    {
        $state = $this->flags->getFlagData(self::FLAG);
        return is_array($state) ? $state : [];
    }
}
