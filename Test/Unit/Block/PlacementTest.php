<?php

namespace Bluebarry\Bluebarry\Test\Unit\Block;

use Bluebarry\Bluebarry\Block\Placement;
use Bluebarry\Bluebarry\Block\Widget\ProductCheck;
use Bluebarry\Bluebarry\Model\Catalog\PageProduct;
use Bluebarry\Bluebarry\Model\Config;
use Bluebarry\Bluebarry\Model\Storefront;
use Magento\Catalog\Model\Product;
use Magento\Csp\Helper\CspNonceProvider;
use Magento\Framework\Registry;
use Magento\Framework\View\Element\Template\Context;
use Magento\Store\Model\Store;
use Magento\Store\Model\StoreManagerInterface;
use PHPUnit\Framework\TestCase;

class PlacementTest extends TestCase
{
    private const TENANT = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';
    private const BLOCK = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';
    private const QUIZ = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';

    /** @var string[] the page's product as the catalog sync sends it */
    private array $references = ['17', '18'];
    private ?string $opensWith = '17';
    private ?int $group = 16;
    private bool $onProductPage = true;
    private ?string $tenant = self::TENANT;
    private array $placements = [];
    /** @var array<string, string> product => quiz */
    private array $checks = ['16' => self::QUIZ];
    /** @var array<string, array> quiz => its button */
    private array $buttons = [];
    private string $description = '';
    /** @var array<string, mixed> what this page's blocks registered */
    private array $registered = [];

    public function testOnAProductPageABlockRecommendsFromTheProduct_LedByTheVariantThePageOpensWith(): void
    {
        $this->assertSame([
            'data-bluebarry-recommendations' => self::BLOCK,
            'data-product-ids' => '17,18',
            'data-anchor-id' => '17',
        ], $this->placement()->getRecommendationAttributes(strtoupper(self::BLOCK)));
    }

    public function testAnywhereElseItRecommendsFromTheCart_AndStaysHiddenUntilTheCartIsKnown(): void
    {
        $this->onProductPage = false;

        $this->assertSame([
            'data-bluebarry-recommendations' => self::BLOCK,
            'data-cart-anchored' => 'true',
            'hidden' => 'hidden',
        ], $this->placement()->getRecommendationAttributes(self::BLOCK));
    }

    public function testTheBlockUnderTheCartSaysItIsOnTheCartPage_AWidgetElsewhereDoesNot(): void
    {
        $this->onProductPage = false;

        $this->assertSame([
            'data-bluebarry-recommendations' => self::BLOCK,
            'data-cart-anchored' => 'true',
            'data-placement' => 'cart',
            'hidden' => 'hidden',
        ], $this->placement(['placement' => 'cartRecommendations'])->getRecommendationAttributes(self::BLOCK));
        $this->assertArrayNotHasKey('data-placement', $this->placement(['block_id' => self::BLOCK])->getRecommendationAttributes(self::BLOCK));
    }

    public function testAProductBluebarryDoesNotKnowGetsNoBlock_RatherThanOneFromTheCart(): void
    {
        // A grouped product, or a configurable product without synced variants.
        $this->references = [];
        $this->opensWith = null;

        $this->assertNull($this->placement()->getRecommendationAttributes(self::BLOCK));
    }

    public function testNoBlockWithoutAnIdOrWithoutBluebarryOnThisStoreView(): void
    {
        $this->assertNull($this->placement()->getRecommendationAttributes('not-a-block'));
        $this->assertNull($this->placement()->getRecommendationAttributes(null));
        $this->tenant = null;
        $this->assertNull($this->placement()->getRecommendationAttributes(self::BLOCK));
    }

    public function testTheProductCheckButtonOpensTheQuizOfTheProductAsBluebarryGroupsIt_WithItsQuizsTextAndLook(): void
    {
        $this->buttons = [self::QUIZ => ['text' => 'Is this my size?', 'backgroundColor' => '#0a7f3f', 'cornerRadius' => 40, 'fullWidth' => true]];

        $check = $this->placement()->getProductCheck();
        $this->assertSame('#bluebarry:' . self::QUIZ . '/17', $check['href']);
        $this->assertSame('Is this my size?', $check['text']);
        $this->assertStringContainsString('border-radius:40px;background-color:#0a7f3f;color:#ffffff;width:100%;}', $check['css']);
        // On another page, the widget's own text wins over the quiz's.
        $this->registered = [];
        $this->assertSame('Fits me?', $this->placement()->getProductCheck(' Fits me? ')['text']);
    }

    public function testAQuizWithoutItsOwnButtonGetsTheDefaultLook(): void
    {
        $check = $this->placement()->getProductCheck();

        $this->assertSame(Placement::DEFAULT_TEXT, $check['text']);
        $this->assertStringContainsString('border-radius:4px;background-color:#121212;color:#ffffff;}', $check['css']);
    }

    public function testOneProductCheckButtonPerPage_TheWidgetAfterTheLayoutBlockPrintsNone(): void
    {
        $this->assertNotNull($this->placement()->getProductCheck());
        $this->assertNull($this->placement([], ProductCheck::class)->getProductCheck());
    }

    public function testTheLayoutBlockLeavesTheButtonToTheWidgetInTheProductsDescription(): void
    {
        $this->description = '<p>{{widget type="Bluebarry\\\\Bluebarry\\\\Block\\\\Widget\\\\ProductCheck" text="Fits?"}}</p>';

        $this->assertNull($this->placement()->getProductCheck());
        // A render of the description that is thrown away (structured data) leaves the visible one its button.
        $this->assertNotNull($this->placement([], ProductCheck::class)->getProductCheck('Fits?'));
        $this->assertSame('Fits?', $this->placement([], ProductCheck::class)->getProductCheck('Fits?')['text']);
    }

    public function testAWidgetsButtonKeepsTheLayoutBlockFromAddingASecond(): void
    {
        $this->assertNotNull($this->placement([], ProductCheck::class)->getProductCheck());
        $this->assertNull($this->placement()->getProductCheck());
    }

    public function testTheVariantsToFollowAreTheOnesBluebarryHasForTheProduct(): void
    {
        $this->assertSame(['17', '18'], $this->placement()->getPickableVariants());
    }

    public function testNothingToFollowWithOneVariant_OffAProductPage_OrWithoutBluebarry(): void
    {
        $this->references = ['16'];
        $this->assertSame([], $this->placement()->getPickableVariants());

        $this->references = ['17', '18'];
        $this->onProductPage = false;
        $this->assertSame([], $this->placement()->getPickableVariants());

        $this->onProductPage = true;
        $this->tenant = null;
        $this->assertSame([], $this->placement()->getPickableVariants());
    }

    private function placement(array $data = [], string $class = Placement::class): Placement
    {
        $store = $this->createStub(Store::class);
        $store->method('getId')->willReturn(1);
        $store->method('getWebsiteId')->willReturn(1);
        $stores = $this->createStub(StoreManagerInterface::class);
        $stores->method('getStore')->willReturn($store);
        $context = $this->createStub(Context::class);
        $context->method('getStoreManager')->willReturn($stores);

        $product = $this->createStub(Product::class);
        $product->method('getId')->willReturn(16);
        $product->method('getData')->willReturnCallback(fn ($key) => $key === 'description' ? $this->description : null);
        $registry = $this->createStub(Registry::class);
        $registry->method('registry')->willReturnCallback(fn ($key) => $key === 'current_product'
            ? ($this->onProductPage ? $product : null)
            : $this->registered[$key] ?? null);
        $registry->method('register')->willReturnCallback(function ($key, $value) { $this->registered[$key] = $value; });

        $pageProduct = $this->createStub(PageProduct::class);
        $pageProduct->method('references')->willReturnCallback(fn () => $this->references);
        $pageProduct->method('defaultReference')->willReturnCallback(fn () => $this->opensWith);
        $pageProduct->method('groupId')->willReturnCallback(fn () => $this->group);

        $storefront = $this->createStub(Storefront::class);
        $storefront->method('placement')->willReturnCallback(fn ($website, $tenant, $name) => $this->placements[$name] ?? null);
        $storefront->method('productCheck')->willReturnCallback(fn ($website, $tenant, $productId) => $this->checks[$productId] ?? null);
        $storefront->method('productCheckButton')->willReturnCallback(fn ($website, $tenant, $quiz) => $this->buttons[$quiz] ?? []);
        $config = $this->createStub(Config::class);
        $config->method('getTenantId')->willReturnCallback(fn () => $this->tenant);

        return new $class($context, $storefront, $pageProduct, $config, $registry, $this->createStub(CspNonceProvider::class), $data);
    }
}
