<?php

namespace Bluebarry\Bluebarry\Block;

use Bluebarry\Bluebarry\Model\Catalog\PageProduct;
use Bluebarry\Bluebarry\Model\Config;
use Bluebarry\Bluebarry\Model\Storefront;
use Bluebarry\Bluebarry\Model\Visitor;
use Magento\Catalog\Model\Product;
use Magento\Csp\Helper\CspNonceProvider;
use Magento\Framework\Registry;
use Magento\Framework\View\Element\Template;
use Magento\Framework\View\Element\Template\Context;

/**
 * The bluebarry elements on the store's pages: the product check button, product chat and
 * recommendation blocks. What shows where is switched on in bluebarry (Integrations > Magento > On
 * your store), and the product check button on each product check quiz's Launch tab; the module keeps
 * that (Model\Storefront) and prints each element from a layout block,
 * so a shopper's page never waits for bluebarry. The markup is the same the Shopify theme blocks
 * print, so the SDK picks it up unchanged. Widgets (Block\Widget) put the same elements anywhere else.
 *
 * Only what the page's address decides is printed, so a page from the full page cache is right for
 * every shopper: what is in the cart comes from the shopper's own customer data, in the SDK. The
 * pages carry the settings' cache tag through the head block (Block\Advisor), which is on all of them.
 */
class Placement extends Template
{
    /** The button's text when neither Studio nor the widget sets one: translated per store view (i18n). */
    public const DEFAULT_TEXT = 'Is this right for me?';

    /** Registry keys: the layout block, or a widget, printed the product check button on this page. */
    private const PRODUCT_CHECK_BY_LAYOUT = 'bluebarry_product_check_by_layout';
    private const PRODUCT_CHECK_BY_WIDGET = 'bluebarry_product_check_by_widget';

    /**
     * @var Storefront
     */
    protected $storefront;

    /**
     * @var PageProduct
     */
    protected $pageProduct;

    /**
     * @var Config
     */
    protected $config;

    /**
     * @var Registry
     */
    protected $registry;

    /**
     * @var CspNonceProvider
     */
    protected $cspNonceProvider;

    /**
     * @param Context $context
     * @param Storefront $storefront
     * @param PageProduct $pageProduct
     * @param Config $config
     * @param Registry $registry
     * @param CspNonceProvider $cspNonceProvider
     * @param array $data
     */
    public function __construct(
        Context $context,
        Storefront $storefront,
        PageProduct $pageProduct,
        Config $config,
        Registry $registry,
        CspNonceProvider $cspNonceProvider,
        array $data = []
    ) {
        $this->storefront = $storefront;
        $this->pageProduct = $pageProduct;
        $this->config = $config;
        $this->registry = $registry;
        $this->cspNonceProvider = $cspNonceProvider;
        parent::__construct($context, $data);
    }

    /**
     * An element Studio switched on for this store view's website, or null while it is off.
     *
     * @param string $name
     * @return array|null
     */
    public function getPlacement(string $name): ?array
    {
        $tenantId = $this->tenantId();
        return $tenantId === null ? null : $this->storefront->placement($this->websiteId(), $tenantId, $name);
    }

    /**
     * The product check button of the product this page is for: where it leads, what it says and its
     * stylesheet, or null for a product without a product check quiz. The link opens the quiz for the
     * variant the page opens with; the page's script follows the one the shopper picks
     * (getPickableVariants()). The look its quiz set is a stylesheet rather than inline style, so the
     * theme's CSS for `body .bluebarry-product-check a.bluebarry-product-check__btn` wins, as on CCV Shop.
     * One button per page: the layout block and a widget each keep the other from adding a second, and
     * the layout block leaves it to the Product check widget in the product's own content. A widget
     * never stops another, since a render of the description can be thrown away (structured data).
     *
     * @param string $text the button's own text; empty for the one its quiz set, then the default
     * @return array{href: string, text: string, css: string}|null
     */
    public function getProductCheck(string $text = ''): ?array
    {
        $product = $this->product();
        $tenantId = $this->tenantId();
        $widget = $this->isProductCheckWidget();
        if ($product === null || $tenantId === null
            || $this->registry->registry($widget ? self::PRODUCT_CHECK_BY_LAYOUT : self::PRODUCT_CHECK_BY_WIDGET)
            || (!$widget && self::placesProductCheckWidget($product))) {
            return null;
        }
        $reference = $this->pageProduct->defaultReference($product);
        if ($reference === null) {
            return null;
        }
        // The product as bluebarry groups it: the quiz is assigned to that one.
        $group = $this->pageProduct->groupId($product) ?? (int) $product->getId();
        $quiz = $this->storefront->productCheck($this->websiteId(), $tenantId, (string) $group);
        if ($quiz === null) {
            return null;
        }
        $button = $this->storefront->productCheckButton($this->websiteId(), $tenantId, $quiz);
        $text = trim($text);
        if ($text === '') {
            $text = (string) ($button['text'] ?? '');
        }
        $selector = '.bluebarry-product-check a.bluebarry-product-check__btn';
        $css = ':where(.bluebarry-product-check){margin:12px 0}'
            . $selector . ',' . $selector . ':where(:hover,:focus,:visited,:active){'
            . 'display:inline-block;box-sizing:border-box;padding:12px 24px;font-family:inherit;font-size:16px;font-weight:600;'
            . 'line-height:1.3;text-align:center;text-decoration:none;cursor:pointer;border:none;'
            . 'border-radius:' . (int) ($button['cornerRadius'] ?? 4) . 'px;'
            . 'background-color:' . ($button['backgroundColor'] ?? '#121212') . ';'
            . 'color:' . ($button['textColor'] ?? '#ffffff') . ';'
            . (!empty($button['fullWidth']) ? 'width:100%;' : '') . '}';
        $this->registry->register($widget ? self::PRODUCT_CHECK_BY_WIDGET : self::PRODUCT_CHECK_BY_LAYOUT, true, true);
        return [
            'href' => '#bluebarry:' . $quiz . '/' . $reference,
            'text' => $text !== '' ? $text : (string) __(self::DEFAULT_TEXT),
            'css' => $css,
        ];
    }

    /**
     * The variants a shopper can pick on this product page that bluebarry has for its product, for the
     * script that has the product check, product chat and recommendation blocks follow the pick. None
     * on any other page, for a product with one or none, or without bluebarry on this store view.
     *
     * @return string[]
     */
    public function getPickableVariants(): array
    {
        $product = $this->product();
        if ($product === null || $this->tenantId() === null) {
            return [];
        }
        $variants = $this->pageProduct->references($product);
        return count($variants) > 1 ? $variants : [];
    }

    /**
     * The attributes of a recommendation block's element. On a product page it recommends from that
     * product (all its variants) and leads with the variant the page opens with; anywhere else from
     * the cart, which the SDK fills in from the shopper's own cart and keeps current: until then, and
     * while the cart is empty, the element stays hidden. A product page whose product bluebarry does
     * not know (a grouped product, a configurable product without synced variants) shows none: the
     * cart is no stand-in for the product the shopper is looking at. The block under the cart says so,
     * so bluebarry counts what it brings in as from the cart page (a widget elsewhere is from its page).
     *
     * @param string|null $blockId
     * @return array<string, string>|null null without a block to show
     */
    public function getRecommendationAttributes(?string $blockId): ?array
    {
        if (!Visitor::isUuid($blockId) || $this->tenantId() === null) {
            return null;
        }
        $attributes = ['data-bluebarry-recommendations' => strtolower((string) $blockId)];
        $product = $this->product();
        $references = $product === null ? [] : $this->pageProduct->references($product);
        if ($product !== null && !$references) {
            return null;
        }
        if ($references) {
            $attributes['data-product-ids'] = implode(',', $references);
            $anchor = $this->pageProduct->defaultReference($product);
            if ($anchor !== null) {
                $attributes['data-anchor-id'] = $anchor;
            }
        } else {
            $attributes['data-cart-anchored'] = 'true';
            if ($this->getData('placement') === 'cartRecommendations') {
                $attributes['data-placement'] = 'cart';
            }
            $attributes['hidden'] = 'hidden';
        }
        return $attributes;
    }

    /**
     * Whether bluebarry is set up for this store view: without it, no element shows.
     *
     * @return bool
     */
    public function isConnected(): bool
    {
        return $this->tenantId() !== null;
    }

    /**
     * A quiz's id as the SDK takes it, or null for anything else.
     *
     * @param mixed $quiz
     * @return string|null
     */
    public function quizId($quiz): ?string
    {
        return $this->tenantId() !== null && is_string($quiz) && Visitor::isUuid(trim($quiz)) ? strtolower(trim($quiz)) : null;
    }

    /**
     * The nonce an inline script needs under Magento's Content Security Policy.
     *
     * @return string
     */
    public function getNonce(): string
    {
        return $this->cspNonceProvider->generateNonce();
    }

    /**
     * Whether this block is a Product check widget rather than the layout block. The widget overrides it.
     *
     * @return bool
     */
    protected function isProductCheckWidget(): bool
    {
        return false;
    }

    /**
     * Whether the product's description or short description places the Product check widget itself.
     *
     * @param Product $product
     * @return bool
     */
    private static function placesProductCheckWidget(Product $product): bool
    {
        $content = (string) $product->getData('description') . (string) $product->getData('short_description');
        // The editor may store the type's backslashes escaped.
        return (bool) preg_match('/type="[^"]*Widget\\\\+ProductCheck"/', $content);
    }

    /**
     * The product this page is for, or null on any other page.
     *
     * @return Product|null
     */
    protected function product(): ?Product
    {
        $product = $this->registry->registry('current_product');
        return $product instanceof Product && $product->getId() ? $product : null;
    }

    /**
     * The Tenant ID of this store view, or null while bluebarry is not set up for it.
     *
     * @return string|null
     */
    protected function tenantId(): ?string
    {
        return $this->config->getTenantId($this->_storeManager->getStore()->getId());
    }

    /**
     * @return int
     */
    protected function websiteId(): int
    {
        return (int) $this->_storeManager->getStore()->getWebsiteId();
    }
}
