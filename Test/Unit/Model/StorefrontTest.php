<?php

namespace Bluebarry\Bluebarry\Test\Unit\Model;

use Bluebarry\Bluebarry\Model\Api\Client;
use Bluebarry\Bluebarry\Model\Api\Response;
use Bluebarry\Bluebarry\Model\Config;
use Bluebarry\Bluebarry\Model\Storefront;
use Magento\Framework\App\CacheInterface;
use Magento\Framework\Event\ManagerInterface;
use Magento\Framework\FlagManager;
use Magento\Framework\Lock\LockManagerInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\Store\Model\Website;
use PHPUnit\Framework\TestCase;

class StorefrontTest extends TestCase
{
    private const TENANT = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    private const PROFILE = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

    private array $flag = [];
    private array $checks = [];
    private array $cache = [];
    private int $purges = 0;
    private array $purged = [];
    /** @var callable|null */
    private $onGet;
    private array $answers = [];
    private bool $locked = false;
    /** How often the flags were read from the database. */
    private int $flagReads = 0;
    /** @var callable|null runs once, when a page is about to cache the product checks it read */
    private $beforeChecksSave;

    public function testReadsSearchForTheWebsite_AndPurgesThePagesOnceWhenItChanges(): void
    {
        $storefront = $this->storefront();
        $this->answers = [$this->answer(['profileId' => strtoupper(self::PROFILE), 'resultsPage' => true]), $this->answer(['profileId' => self::PROFILE, 'resultsPage' => true])];

        $this->assertSame('v1', $storefront->refresh($this->website(1)));
        $this->assertSame(['profileId' => self::PROFILE, 'resultsPage' => true], $storefront->search(1, self::TENANT));
        $this->assertSame(1, $this->purges);

        $storefront->refresh($this->website(1)); // unchanged: the page cache stays
        $this->assertSame(1, $this->purges);
    }

    public function testOnlyTheTenantItWasReadForGetsIt(): void
    {
        $storefront = $this->storefront();
        $this->answers = [$this->answer(['profileId' => self::PROFILE, 'resultsPage' => false])];
        $storefront->refresh($this->website(1));

        // A store view that reports to another company.
        $this->assertNull($storefront->search(1, 'cccccccc-cccc-4ccc-8ccc-cccccccccccc'));
    }

    public function testABadAnswerKeepsWhatTheStoreHad(): void
    {
        $storefront = $this->storefront();
        $this->answers = [$this->answer(['profileId' => self::PROFILE, 'resultsPage' => false]), new Response(503, ''), $this->answer(null, 'dddddddd-dddd-4ddd-8ddd-dddddddddddd')];
        $storefront->refresh($this->website(1));

        $this->assertNull($storefront->refresh($this->website(1)));
        $this->assertNull($storefront->refresh($this->website(1))); // another company's settings
        $this->assertSame(self::PROFILE, $storefront->search(1, self::TENANT)['profileId']);
    }

    public function testSearchOffAndADisconnectedWebsiteAreForgotten(): void
    {
        $storefront = $this->storefront();
        $this->answers = [$this->answer(['profileId' => self::PROFILE, 'resultsPage' => false]), $this->answer(null)];
        $storefront->refresh($this->website(1));
        $storefront->refresh($this->website(1));
        $this->assertNull($storefront->search(1, self::TENANT));

        $this->storefront(connected: false)->refresh($this->website(1));
        $this->assertNull($this->storefront(connected: false)->search(1, self::TENANT));
        $this->assertArrayNotHasKey('search', $this->flag[1]);
    }

    public function testOnlyAnExplicitNullSwitchesSearchOff(): void
    {
        $storefront = $this->storefront();
        $this->answers = [
            $this->answer(['profileId' => self::PROFILE, 'resultsPage' => false]),
            new Response(200, (string) json_encode(['tenantId' => self::TENANT, 'version' => 'v2'])), // no search at all
            new Response(200, (string) json_encode(['tenantId' => self::TENANT, 'search' => ['profileId' => 'nope'], 'version' => 'v2'])),
            new Response(200, (string) json_encode(['tenantId' => self::TENANT, 'search' => 'on', 'version' => 'v2'])),
            new Response(200, (string) json_encode(['tenantId' => self::TENANT, 'search' => ['profileId' => self::PROFILE, 'resultsPage' => 'true'], 'version' => 'v2'])),
        ];
        $storefront->refresh($this->website(1));

        $this->assertNull($storefront->refresh($this->website(1)));
        $this->assertNull($storefront->refresh($this->website(1)));
        $this->assertNull($storefront->refresh($this->website(1)));
        $this->assertNull($storefront->refresh($this->website(1)));
        $this->assertSame(self::PROFILE, $storefront->search(1, self::TENANT)['profileId']);
    }

    public function testWhileAnotherWebsiteSavesNothingIsSavedOverIt(): void
    {
        $this->locked = true;
        $this->answers = [$this->answer(['profileId' => self::PROFILE, 'resultsPage' => false])];
        $this->storefront()->refresh($this->website(1));

        $this->assertSame([], $this->flag);
    }

    public function testOldSettingsCachedByAPageDuringAChangeAreCleared(): void
    {
        $storefront = $this->storefront();
        $this->answers = [$this->answer(['profileId' => self::PROFILE, 'resultsPage' => false]), $this->answer(['profileId' => self::PROFILE, 'resultsPage' => false])];
        $storefront->refresh($this->website(1));
        $this->cache[Storefront::FLAG] = '[]'; // a page read the flag before it was saved, and cached it after
        $purges = $this->purges;

        $storefront->refresh($this->website(1)); // unchanged in bluebarry
        $this->assertSame(self::PROFILE, $storefront->search(1, self::TENANT)['profileId']);
        $this->assertSame($purges + 1, $this->purges);
    }

    public function testOnlyTheWebsitesOwnPagesArePurged(): void
    {
        $this->answers = [$this->answer(['profileId' => self::PROFILE, 'resultsPage' => false])];
        $this->storefront()->refresh($this->website(2));

        $this->assertSame([[Storefront::cacheTag(2)]], $this->purged);
    }

    public function testAnOlderReadNeverReplacesNewerSettings(): void
    {
        $storefront = $this->storefront();
        $old = $this->answer(['profileId' => self::PROFILE, 'resultsPage' => false]);
        $newer = $this->answer(['profileId' => self::PROFILE, 'resultsPage' => true]);
        // The cron's read is on its way when bluebarry's command reads the newer settings and saves them.
        $this->answers = [$old, $newer];
        $this->onGet = fn () => $storefront->refresh($this->website(1));

        $storefront->refresh($this->website(1));

        $this->assertTrue($storefront->search(1, self::TENANT)['resultsPage']);
    }

    public function testPagesArePurgedAgainWhenTheSettingsCacheIsGoneRightAfterAChange(): void
    {
        $storefront = $this->storefront();
        $this->answers = [$this->answer(['profileId' => self::PROFILE, 'resultsPage' => false]), $this->answer(['profileId' => self::PROFILE, 'resultsPage' => false])];
        $storefront->refresh($this->website(1));
        $purges = $this->purges;
        // A page read the old settings before the change and went into the page cache after the purge.
        unset($this->cache[Storefront::FLAG]);

        $storefront->refresh($this->website(1));

        $this->assertSame($purges + 1, $this->purges);
    }

    public function testAChangeIsPurgedOnceMoreAMinuteLater_ForPagesStillRenderingDuringIt(): void
    {
        $storefront = $this->storefront();
        $same = fn () => $this->answer(['profileId' => self::PROFILE, 'resultsPage' => false]);
        $this->answers = [$same(), $same(), $same(), $same()];
        $storefront->refresh($this->website(1));
        $storefront->search(1, self::TENANT); // a page refilled the settings cache
        $storefront->refresh($this->website(1)); // right away: a page may still be rendering
        $this->assertSame(1, $this->purges);

        // A page that rendered the old settings reached the page cache after the purge.
        $this->flag[1]['written'] -= 61;
        unset($this->cache[Storefront::FLAG]);
        $storefront->search(1, self::TENANT); // the settings cache is current
        $storefront->refresh($this->website(1));
        $this->assertSame(2, $this->purges);

        $storefront->search(1, self::TENANT);
        $storefront->refresh($this->website(1)); // and only once
        $this->assertSame(2, $this->purges);
        $this->assertSame(self::PROFILE, $storefront->search(1, self::TENANT)['profileId']);
    }

    public function testAWebsiteThatWasNeverConnectedPurgesNothing(): void
    {
        $storefront = $this->storefront(connected: false);

        $storefront->refresh($this->website(1));
        $this->flag[1]['written'] -= 61;
        $this->cache[Storefront::FLAG] = (string) json_encode($this->flag);
        $storefront->refresh($this->website(1));

        $this->assertSame(0, $this->purges);
        $this->assertNull($storefront->search(1, self::TENANT));
    }

    public function testAReadBegunBeforeADisconnectDoesNotBringSearchBack(): void
    {
        $storefront = $this->storefront();
        $this->answers = [$this->answer(['profileId' => self::PROFILE, 'resultsPage' => false])];
        // The cron's read is on its way when the settings save disconnects the website.
        $this->onGet = fn () => $this->storefront(connected: false)->refresh($this->website(1));

        $storefront->refresh($this->website(1));

        $this->assertNull($storefront->search(1, self::TENANT));
    }

    public function testADisconnectObservedBeforeAReconnectDoesNotSwitchSearchOff(): void
    {
        // The disconnect saw the missing key first, but saves after the reconnect's read.
        $late = new \ReflectionMethod(Storefront::class, 'write');
        $disconnectSeenAt = (int) round(microtime(true) * 1000) - 1000;
        $storefront = $this->storefront();
        $this->answers = [$this->answer(['profileId' => self::PROFILE, 'resultsPage' => false])];
        $storefront->refresh($this->website(1));

        $late->invoke($storefront, 1, null, $disconnectSeenAt);

        $this->assertSame(self::PROFILE, $storefront->search(1, self::TENANT)['profileId']);
    }

    public function testKeepsTheElementsSwitchedOn_AsTheModulePrintsThem(): void
    {
        $storefront = $this->storefront();
        $this->answers = [$this->answer(null, self::TENANT, ['version' => 'p1', 'placements' => [
            // From a bluebarry before each quiz set its own button: it has no switch now.
            'productCheck' => ['enabled' => true, 'buttonText' => '  Is this my size?  '],
            'productChat' => ['enabled' => true, 'somethingNewer' => 1],
            'productRecommendations' => ['enabled' => true, 'recommendationId' => strtoupper(self::PROFILE)],
            // Off, without a block, and one this module does not know: none is kept.
            'cartRecommendations' => ['enabled' => false, 'recommendationId' => self::PROFILE],
            'somethingNewer' => ['enabled' => true],
        ]])];

        $storefront->refresh($this->website(1));

        $this->assertNull($storefront->placement(1, self::TENANT, 'productCheck'));
        $this->assertSame([], $storefront->placement(1, self::TENANT, 'productChat'));
        $this->assertSame(['recommendationId' => self::PROFILE], $storefront->placement(1, self::TENANT, 'productRecommendations'));
        $this->assertNull($storefront->placement(1, self::TENANT, 'cartRecommendations'));
        $this->assertNull($storefront->placement(1, self::TENANT, 'somethingNewer'));
        $this->assertSame(['productChat', 'productRecommendations'], array_keys($this->flag[1]['placements']));
        // A store view that reports to another company, and another website.
        $this->assertNull($storefront->placement(1, 'cccccccc-cccc-4ccc-8ccc-cccccccccccc', 'productChat'));
        $this->assertNull($storefront->placement(2, self::TENANT, 'productChat'));
        $this->assertSame(1, $this->purges);
    }

    public function testKeepsEachQuizsButton_OnlyWhatCanGoIntoAStylesheet_AndAChangePurgesThePages(): void
    {
        $quiz = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';
        $storefront = $this->storefront();
        $this->answers = [
            $this->answer(null, self::TENANT, ['version' => 'b1', 'productCheckButtons' => [
                strtoupper($quiz) => ['text' => '  Past dit bij mij?  ', 'backgroundColor' => '#0A7F3F', 'textColor' => 'red;}body{display:none', 'cornerRadius' => 99, 'fullWidth' => true],
                'not-a-quiz' => ['text' => 'Nope'],
            ]]),
            $this->answer(null, self::TENANT, ['version' => 'b2', 'productCheckButtons' => [$quiz => ['text' => 'Past dit?']]]),
        ];

        $storefront->refresh($this->website(1));

        $this->assertSame(['text' => 'Past dit bij mij?', 'backgroundColor' => '#0a7f3f', 'cornerRadius' => 40, 'fullWidth' => true],
            $storefront->productCheckButton(1, self::TENANT, $quiz));
        $this->assertSame([$quiz], array_keys($this->flag[1]['buttons']));
        $this->assertSame([], $storefront->productCheckButton(1, 'cccccccc-cccc-4ccc-8ccc-cccccccccccc', $quiz));
        $this->assertSame([], $storefront->productCheckButton(1, self::TENANT, 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee'));
        $purges = $this->purges;

        $storefront->refresh($this->website(1));

        $this->assertSame(['text' => 'Past dit?'], $storefront->productCheckButton(1, self::TENANT, $quiz));
        $this->assertSame($purges + 1, $this->purges);
    }

    public function testARecommendationPlacementWithoutABlockIsNotKept(): void
    {
        $storefront = $this->storefront();
        $this->answers = [$this->answer(null, self::TENANT, ['placements' => [
            'productRecommendations' => ['enabled' => true, 'recommendationId' => 'not-an-id'],
            'cartRecommendations' => ['enabled' => true],
            'productCheck' => ['enabled' => 'yes'],
        ]])];

        $storefront->refresh($this->website(1));

        $this->assertArrayNotHasKey('placements', $this->flag[1]);
    }

    public function testABluebarryFromBeforePlacementsSwitchesNoneOn(): void
    {
        $storefront = $this->storefront();
        $this->answers = [$this->answer(['profileId' => self::PROFILE, 'resultsPage' => false])];

        $storefront->refresh($this->website(1));

        $this->assertNull($storefront->placement(1, self::TENANT, 'productChat'));
        $this->assertNull($storefront->productCheck(1, self::TENANT, '10'));
        $this->assertSame([], $this->checks);
    }

    public function testProductChecksAreKeptApartFromWhatEveryPageReads_AndThePagesLeaveTheCacheWhenTheyChange(): void
    {
        $quiz = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';
        $storefront = $this->storefront();
        $checks = ['16' => strtoupper($quiz), '10' => $quiz, 'not-a-product' => $quiz, '11' => 'not-a-quiz'];
        $this->answers = [
            $this->answer(null, self::TENANT, ['version' => 'c1', 'productChecks' => $checks]),
            $this->answer(null, self::TENANT, ['version' => 'c1', 'productChecks' => ['10' => $quiz, '16' => $quiz]]),
            $this->answer(null, self::TENANT, ['version' => 'c2', 'productChecks' => ['16' => $quiz]]),
            $this->answer(null, self::TENANT, ['version' => 'c3', 'productChecks' => []]),
        ];

        $storefront->refresh($this->website(1));
        $this->assertSame($quiz, $storefront->productCheck(1, self::TENANT, '10'));
        $this->assertSame($quiz, $storefront->productCheck(1, self::TENANT, '16'));
        $this->assertNull($storefront->productCheck(1, self::TENANT, '11'));
        $this->assertNull($storefront->productCheck(1, 'cccccccc-cccc-4ccc-8ccc-cccccccccccc', '10'));
        // What every page reads only names them.
        $this->assertSame(hash('sha256', (string) json_encode(['10' => $quiz, '16' => $quiz])), $this->flag[1]['checks']);
        $this->assertSame(['10' => $quiz, '16' => $quiz], $this->checks[1]['products']);
        $this->assertSame(1, $this->purges);

        $storefront->refresh($this->website(1)); // the same checks in another order: nothing changed
        $this->assertSame(1, $this->purges);

        $storefront->refresh($this->website(1)); // one product's quiz taken away
        $this->assertNull($storefront->productCheck(1, self::TENANT, '10'));
        $this->assertSame($quiz, $storefront->productCheck(1, self::TENANT, '16'));
        $this->assertSame(2, $this->purges);

        $storefront->refresh($this->website(1)); // the last one
        $this->assertNull($storefront->productCheck(1, self::TENANT, '16'));
        $this->assertArrayNotHasKey('checks', $this->flag[1]);
        $this->assertArrayNotHasKey(1, $this->checks);
    }

    public function testChecksThatAreNotTheSettingsOwnGiveNoButton(): void
    {
        $quiz = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';
        $storefront = $this->storefront();
        $this->answers = [$this->answer(null, self::TENANT, ['version' => 'c1', 'productChecks' => ['10' => $quiz]])];
        $storefront->refresh($this->website(1));

        // Another website's refresh is saving newer checks while this page renders.
        $this->checks[1]['version'] = 'newer';

        $this->assertNull($storefront->productCheck(1, self::TENANT, '10'));
        // Not cached as the settings' checks either: the next page reads them again.
        $this->assertSame([], $this->cachedChecks());
    }

    public function testAPageThatCachesOldChecksAfterARefreshDoesNotHideTheNewButtons(): void
    {
        $old = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';
        $new = 'eeeeeeee-eeee-4eee-8eee-eeeeeeeeeeee';
        $storefront = $this->storefront();
        $this->answers = [
            $this->answer(null, self::TENANT, ['version' => 'c1', 'productChecks' => ['10' => $old]]),
            $this->answer(null, self::TENANT, ['version' => 'c2', 'productChecks' => ['10' => $new, '11' => $new]]),
            $this->answer(null, self::TENANT, ['version' => 'c2', 'productChecks' => ['10' => $new, '11' => $new]]),
        ];
        $storefront->refresh($this->website(1));

        // A product page misses the checks cache and reads the old checks. Before it caches them, a
        // refresh saves new checks and settings; the page then caches what it read.
        $this->beforeChecksSave = fn () => $this->storefront()->refresh($this->website(1));
        $this->assertSame($old, $storefront->productCheck(1, self::TENANT, '10'));
        $this->assertSame(['10' => $new, '11' => $new], $this->checks[1]['products']);

        // The next pages have the new settings and read the new checks, not what that page cached.
        $this->assertSame($new, $storefront->productCheck(1, self::TENANT, '10'));
        $this->assertSame($new, $storefront->productCheck(1, self::TENANT, '11'));

        // Refreshing the same settings again changes nothing, and the buttons stay.
        $storefront->refresh($this->website(1));
        $this->assertSame($new, $storefront->productCheck(1, self::TENANT, '11'));
        // Read from the cache now: a product page costs no query.
        $this->flagReads = 0;
        $this->assertSame($new, $storefront->productCheck(1, self::TENANT, '10'));
        $this->assertSame(0, $this->flagReads);
    }

    /**
     * @return array<string, string> the product check entries in the cache
     */
    private function cachedChecks(): array
    {
        return array_filter($this->cache, fn ($id) => str_starts_with($id, Storefront::CHECKS_FLAG), ARRAY_FILTER_USE_KEY);
    }

    public function testADisconnectedWebsiteForgetsItsElementsAndChecks(): void
    {
        $quiz = 'dddddddd-dddd-4ddd-8ddd-dddddddddddd';
        $this->answers = [$this->answer(null, self::TENANT, ['placements' => ['productChat' => ['enabled' => true]], 'productChecks' => ['10' => $quiz]])];
        $this->storefront()->refresh($this->website(1));

        $disconnected = $this->storefront(connected: false);
        $disconnected->refresh($this->website(1));

        $this->assertNull($disconnected->placement(1, self::TENANT, 'productChat'));
        $this->assertNull($disconnected->productCheck(1, self::TENANT, '10'));
        $this->assertArrayNotHasKey(1, $this->checks);
    }

    private function answer(?array $search, string $tenant = self::TENANT, array $more = []): Response
    {
        return new Response(200, (string) json_encode($more + ['tenantId' => $tenant, 'search' => $search, 'version' => $search ? 'v1' : 'v0']));
    }

    private function website(int $id): Website
    {
        $website = $this->createStub(Website::class);
        $website->method('getId')->willReturn($id);
        return $website;
    }

    private function storefront(bool $connected = true): Storefront
    {
        $config = $this->createStub(Config::class);
        $config->method('getWebsiteTenantId')->willReturn($connected ? self::TENANT : null);
        $config->method('getWebsiteApiKey')->willReturn($connected ? 'key' : null);
        $client = $this->createStub(Client::class);
        $client->method('get')->willReturnCallback(function () {
            $answer = array_shift($this->answers);
            if ($this->onGet) {
                $onGet = $this->onGet;
                $this->onGet = null;
                usleep(2000); // the other read begins later
                $onGet();
            }
            return $answer;
        });
        $flags = $this->createStub(FlagManager::class);
        $flags->method('getFlagData')->willReturnCallback(function ($code) {
            $this->flagReads++;
            return $code === Storefront::CHECKS_FLAG ? $this->checks : $this->flag;
        });
        $flags->method('saveFlag')->willReturnCallback(function ($code, $data) {
            if ($code === Storefront::CHECKS_FLAG) {
                $this->checks = $data;
            } else {
                $this->flag = $data;
            }
            return true;
        });
        $events = $this->createStub(ManagerInterface::class);
        $events->method('dispatch')->willReturnCallback(function ($name, $data) {
            if ($name === 'clean_cache_by_tags') {
                $this->purged[] = $data['object']->getIdentities();
                $this->purges++;
            }
        });
        $cache = $this->createStub(CacheInterface::class);
        $cache->method('load')->willReturnCallback(fn ($id) => $this->cache[$id] ?? false);
        $cache->method('save')->willReturnCallback(function ($data, $id) {
            if ($this->beforeChecksSave && str_starts_with($id, Storefront::CHECKS_FLAG)) {
                $beforeChecksSave = $this->beforeChecksSave;
                $this->beforeChecksSave = null;
                $beforeChecksSave();
            }
            $this->cache[$id] = $data;
            return true;
        });
        $cache->method('remove')->willReturnCallback(function ($id) {
            unset($this->cache[$id]);
            return true;
        });
        $locks = $this->createStub(LockManagerInterface::class);
        $locks->method('lock')->willReturnCallback(fn () => !$this->locked);
        return new Storefront($config, $client, $this->createStub(StoreManagerInterface::class), $flags, $events, $cache, $locks);
    }
}
