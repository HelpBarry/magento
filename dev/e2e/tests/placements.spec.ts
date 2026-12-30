import { createHmac, randomUUID } from 'node:crypto';
import { expect, test, type APIRequestContext } from '@playwright/test';
import { addToCart, adminToken, collectCspViolations, magento, MOCK_API, mockApi, sql, stubAdvisor, THEME } from './helpers';

// The bluebarry elements on the store's pages (magento-internal#9): the product check button (on each
// product with a product check quiz), product chat and recommendation blocks (switched on in Studio), printed from the settings the website
// keeps, and the same elements as widgets. Only what the page's address decides is printed, so a page
// from the full page cache is right for every shopper: the cart comes from the shopper's own cart data.

const KEY = 'test-api-key';
const productId = (sku: string) => sql(`SELECT entity_id FROM catalog_product_entity WHERE sku = '${sku}'`);

async function setStorefront(settings: { placements?: object; productChecks?: Record<string, string>; productCheckButtons?: Record<string, object> }) {
  await fetch(`${MOCK_API}/__storefront`, { method: 'PUT', body: JSON.stringify({ search: null, ...settings }) });
}

/** bluebarry's command, signed like DataApi's MagentoStoreClient. */
async function refresh(request: APIRequestContext) {
  const raw = JSON.stringify({ command: 'settings.refresh' });
  const at = Math.floor(Date.now() / 1000);
  const response = await request.post('/bluebarry/command/', {
    headers: {
      'Content-Type': 'application/json',
      'X-Bluebarry-Timestamp': String(at),
      'X-Bluebarry-Signature': createHmac('sha256', KEY).update(`${at}.${raw}`).digest('hex'),
    },
    data: raw,
  });
  expect(await response.json()).toMatchObject({ ok: true });
}

test.describe('placements from Studio', () => {
  test.describe.configure({ mode: 'serial' });
  const quiz = randomUUID();
  const productBlock = randomUUID();
  const cartBlock = randomUUID();
  let simple = '';
  let configurable = '';
  let variants: string[] = [];
  let cmsPageId = 0;

  test.beforeAll(() => {
    magento('config:set', 'bluebarry_module/general/api_key', KEY);
    simple = productId('bb-simple');
    configurable = productId('bb-configurable');
    variants = [productId('bb-configurable-blue'), productId('bb-configurable-red')].sort((a, b) => Number(a) - Number(b));
  });

  test.beforeEach(async () => {
    await mockApi.reset();
  });

  test.afterAll(async ({ request }) => {
    await mockApi.reset();
    if (cmsPageId) {
      await request.delete(`/rest/V1/cmsPage/${cmsPageId}`, { headers: { Authorization: `Bearer ${await adminToken(request)}` } });
    }
    sql("DELETE FROM core_config_data WHERE path = 'bluebarry_module/general/api_key'");
    sql("DELETE FROM flag WHERE flag_code IN ('bluebarry_storefront', 'bluebarry_product_checks', 'bluebarry_catalog')");
    magento('cache:flush');
  });

  test('nothing shows until Studio switches it on, or a quiz is assigned', async ({ page, request }) => {
    await setStorefront({});
    await refresh(request);
    await stubAdvisor(page, null, { visitor: false });

    await page.goto('/bb-simple.html'); // cached without any element
    await expect(page.locator('#product-addtocart-button')).toBeVisible();
    await expect(page.locator('.bluebarry-product-check, [data-bluebarry-product-chat-embed], [data-bluebarry-recommendations]')).toHaveCount(0);
  });

  test('switched on in Studio, the elements reach product pages, including ones already cached', async ({ page, request }) => {
    const violations = await collectCspViolations(page);
    await setStorefront({
      placements: {
        productChat: { enabled: true },
        productRecommendations: { enabled: true, recommendationId: productBlock.toUpperCase() },
        // Off, and one bluebarry does not know: neither is printed.
        cartRecommendations: { enabled: false, recommendationId: cartBlock },
        somethingNewer: { enabled: true },
      },
      // The quiz is assigned to the product as bluebarry groups it: the configurable product, not its variants.
      productChecks: { [configurable]: quiz },
      // Its button, set on the quiz: no store switch.
      productCheckButtons: { [quiz]: { text: 'Is this my size?', backgroundColor: '#0a7f3f', cornerRadius: 40 } },
    });
    await refresh(request);
    await stubAdvisor(page, null, { visitor: false });

    // A configurable product: the button opens the quiz for the variant the page opens with.
    await page.goto('/bb-configurable.html');
    const button = page.locator('.bluebarry-product-check__btn');
    await expect(button).toHaveText('Is this my size?');
    await expect(button).toHaveAttribute('href', `#bluebarry:${quiz}/${variants[0]}`);
    await expect(button).toHaveCSS('background-color', 'rgb(10, 127, 63)');
    await expect(button).toHaveCSS('border-top-left-radius', '40px');
    await expect(page.locator('[data-bluebarry-product-chat-embed]')).toHaveCount(1);
    const recommendations = page.locator('[data-bluebarry-recommendations]');
    await expect(recommendations).toHaveAttribute('data-bluebarry-recommendations', productBlock);
    // From the product: all its variants, leading with the one the page opens with.
    await expect(recommendations).toHaveAttribute('data-product-ids', variants.join(','));
    await expect(recommendations).toHaveAttribute('data-anchor-id', variants[0]);
    await expect(recommendations).not.toHaveAttribute('data-cart-anchored', /.*/);

    // A product without a product check quiz has no button; the rest shows.
    await page.goto('/bb-simple.html');
    await expect(page.locator('#product-addtocart-button')).toBeVisible();
    await expect(page.locator('.bluebarry-product-check')).toHaveCount(0);
    await expect(page.locator('[data-bluebarry-product-chat-embed]')).toHaveCount(1);
    await expect(page.locator('[data-bluebarry-recommendations]')).toHaveAttribute('data-product-ids', simple);

    // Nothing of this is on the cart page: its recommendations are off.
    await page.goto('/checkout/cart/');
    await expect(page.locator('[data-bluebarry-recommendations]')).toHaveCount(0);
    expect(await violations()).toEqual([]);
  });

  test('the product check, product chat and recommendations follow the variant the shopper picks', async ({ page, request }) => {
    const violations = await collectCspViolations(page);
    await setStorefront({
      placements: {
        productChat: { enabled: true },
        productRecommendations: { enabled: true, recommendationId: productBlock },
      },
      productChecks: { [configurable]: quiz },
    });
    await refresh(request);
    await stubAdvisor(page, null, { visitor: false });
    // The SDK's chat widget and recommendation blocks take a variant change from a change event on the document.
    await page.addInitScript(() => {
      (window as any).__variantEvents = 0;
      document.addEventListener('change', (event) => { if (event.target === document) (window as any).__variantEvents++; });
    });
    const red = productId('bb-configurable-red');
    const blue = productId('bb-configurable-blue');
    const button = page.locator('.bluebarry-product-check__btn');
    const recommendations = page.locator('[data-bluebarry-recommendations]');
    const events = () => page.evaluate(() => (window as any).__variantEvents);
    /** Everything names this variant: the picked one, or the one the page opens with. */
    async function following(variant: string) {
      await expect(button).toHaveAttribute('href', `#bluebarry:${quiz}/${variant}`);
      await expect(recommendations).toHaveAttribute('data-anchor-id', variant);
      await expect.poll(() => page.evaluate(() => (window as any).barry.chat.variantReference)).toBe(variant);
    }

    // Luma's option select, Hyvä's options.
    await page.goto('/bb-configurable.html');
    await following(variants[0]);
    expect(await events()).toBe(0);
    const select = page.locator('select[name^="super_attribute"]').first();
    await select.selectOption({ label: 'BB Red' });
    await following(red);
    await select.selectOption({ label: 'BB Blue' });
    await following(blue);
    // A choice taken back: the variant the page opens with again.
    await select.selectOption({ index: 0 });
    await following(variants[0]);
    // Announced only when the variant they name changes: of the three steps, one names the variant
    // they already named (picking the page's own, or clearing back to it after picking it).
    expect(await events()).toBe(2);

    // An item's options page opens with its saved options, without a change.
    await addToCart(page, 'bb-configurable', { color: 'BB Red' });
    const cart = await page.evaluate(async () => {
      const response = await fetch('/customer/section/load/?sections=cart&force_new_section_timestamp=true', { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
      return (await response.json()).cart;
    });
    await page.goto(cart.items[0].configure_url);
    await following(red);
    expect(await violations()).toEqual([]);

    if (THEME !== 'luma') return;
    // Luma's swatches: color shown as text swatches for a moment.
    const color = sql("SELECT attribute_id FROM eav_attribute WHERE attribute_code = 'color' AND entity_type_id = 4");
    const before = sql(`SELECT IFNULL(additional_data, 'NULL') FROM catalog_eav_attribute WHERE attribute_id = ${color}`);
    const options = sql(`SELECT o.option_id, v.value FROM eav_attribute_option o JOIN eav_attribute_option_value v ON v.option_id = o.option_id AND v.store_id = 0 WHERE o.attribute_id = ${color} AND v.value IN ('BB Red', 'BB Blue')`)
      .split('\n').map((row) => row.split('\t'));
    try {
      sql(`UPDATE catalog_eav_attribute SET additional_data = '{"swatch_input_type":"text","update_product_preview_image":"0","use_product_image_for_swatch":"0"}' WHERE attribute_id = ${color}`);
      sql(`INSERT INTO eav_attribute_option_swatch (option_id, store_id, type, value) VALUES ${options.map(([id, label]) => `(${id}, 0, 0, '${label}')`).join(', ')}`);
      magento('cache:flush');
      await page.goto('/bb-configurable.html');
      const swatch = (label: string) => page.locator(`.swatch-attribute.color .swatch-option[data-option-label="${label}"]`);
      await following(variants[0]);
      await swatch('BB Red').click();
      await following(red);
      await swatch('BB Blue').click();
      await following(blue);
      await swatch('BB Blue').click(); // unselected
      await following(variants[0]);
    } finally {
      sql(`UPDATE catalog_eav_attribute SET additional_data = ${before === 'NULL' ? 'NULL' : `'${before}'`} WHERE attribute_id = ${color}`);
      sql(`DELETE FROM eav_attribute_option_swatch WHERE option_id IN (${options.map(([id]) => id).join(', ')})`);
      magento('cache:flush');
    }
  });

  test('a page without product chat or recommendation blocks announces no variant change', async ({ page, request }) => {
    await setStorefront({});
    await refresh(request);
    await stubAdvisor(page, null, { visitor: false });
    await page.addInitScript(() => {
      (window as any).barry = { chat: false }; // product chat switched off on this store
      (window as any).__variantEvents = 0;
      document.addEventListener('change', (event) => { if (event.target === document) (window as any).__variantEvents++; });
    });

    await page.goto('/bb-configurable.html');
    await expect(page.locator('#product-addtocart-button')).toBeVisible();
    await expect(page.locator('.bluebarry-product-check, [data-bluebarry-recommendations]')).toHaveCount(0);
    await page.locator('select[name^="super_attribute"]').first().selectOption({ label: 'BB Red' });
    await page.waitForTimeout(500);
    expect(await page.evaluate(() => (window as any).__variantEvents)).toBe(0);
    expect(await page.evaluate(() => (window as any).barry.chat)).toBe(false);
  });

  test('a quiz taken off a product takes its button off the page', async ({ page, request }) => {
    await setStorefront({ productChecks: { [simple]: quiz } });
    await refresh(request);
    await stubAdvisor(page, null, { visitor: false });

    await page.goto('/bb-simple.html');
    // Without a button of its quiz's own, the default text and look.
    await expect(page.locator('.bluebarry-product-check__btn')).toHaveText('Is this right for me?');
    await expect(page.locator('.bluebarry-product-check__btn')).toHaveCSS('background-color', 'rgb(18, 18, 18)');
    await expect(page.locator('.bluebarry-product-check__btn')).toHaveAttribute('href', `#bluebarry:${quiz}/${simple}`);
    await page.goto('/bb-configurable.html');
    await expect(page.locator('#product-addtocart-button')).toBeVisible();
    await expect(page.locator('.bluebarry-product-check')).toHaveCount(0);

    await setStorefront({ productChecks: {} });
    await refresh(request);
    await page.goto('/bb-simple.html');
    await expect(page.locator('#product-addtocart-button')).toBeVisible();
    await expect(page.locator('.bluebarry-product-check')).toHaveCount(0);
  });

  test('the cart block waits for the cart, which the shopper\'s own cart data names by variant', async ({ page, request }) => {
    await setStorefront({ placements: { cartRecommendations: { enabled: true, recommendationId: cartBlock } } });
    await refresh(request);
    await stubAdvisor(page, null);

    await addToCart(page, 'bb-configurable', { color: 'BB Red' });
    const cart = await page.evaluate(async () => {
      const response = await fetch('/customer/section/load/?sections=cart&force_new_section_timestamp=true', { headers: { 'X-Requested-With': 'XMLHttpRequest' } });
      return (await response.json()).cart;
    });
    // The variant, as the catalog sync names it: not the configurable product the line shows.
    expect(cart.bluebarry_references).toEqual([productId('bb-configurable-red')]);

    await page.goto('/checkout/cart/');
    const block = page.locator('[data-bluebarry-recommendations]');
    await expect(block).toHaveAttribute('data-bluebarry-recommendations', cartBlock);
    await expect(block).toHaveAttribute('data-cart-anchored', 'true');
    // So bluebarry counts it as the cart page's block, like Shopify's cart template.
    await expect(block).toHaveAttribute('data-placement', 'cart');
    // Hidden until the SDK has filled in the cart (the stub SDK never does).
    await expect(block).toBeHidden();
  });

  test('widgets place the same elements anywhere', async ({ page, request }) => {
    const violations = await collectCspViolations(page);
    await setStorefront({});
    await refresh(request);
    const widget = (type: string, parameters: Record<string, string>) =>
      `{{widget type="Bluebarry\\Bluebarry\\Block\\Widget\\${type}" ${Object.entries(parameters).map(([name, value]) => `${name}="${value}"`).join(' ')}}}`;
    const created = await request.post('/rest/V1/cmsPage', {
      headers: { Authorization: `Bearer ${await adminToken(request)}` },
      data: {
        page: {
          identifier: `bb-widgets-${Date.now()}`,
          title: 'bluebarry widgets',
          page_layout: '1column',
          active: true,
          content: [
            widget('QuizButton', { quiz: quiz.toUpperCase(), text: 'Find my bike' }),
            widget('QuizButton', { quiz: 'not-a-quiz', text: 'Never shown' }),
            widget('QuizPopup', { quiz, trigger: 'delay', delay: '0', cooldown: '7' }),
            widget('Recommendations', { block_id: cartBlock }),
            widget('ProductChat', {}),
            // Not a product page: no product, no button.
            widget('ProductCheck', { text: 'Never shown' }),
          ].join('\n'),
        },
      },
    });
    expect(created.status(), await created.text()).toBe(200);
    const cmsPage = await created.json();
    cmsPageId = cmsPage.id;

    await stubAdvisor(page, null, { visitor: false });
    // The SDK's own opener, to see what the popup widget asks for.
    await page.addInitScript(() => {
      (window as any).__opened = [];
      (window as any).barry = { openAdvisor: (...args: unknown[]) => (window as any).__opened.push(args) };
    });
    await page.goto(`/${cmsPage.identifier}`);

    const button = page.locator('.bluebarry-simple-quiz-button__btn');
    await expect(button).toHaveCount(1);
    await expect(button).toHaveText('Find my bike');
    await expect(button).toHaveAttribute('href', `#bluebarry:${quiz}`);
    await expect(page.locator('[data-bluebarry-recommendations]')).toHaveAttribute('data-cart-anchored', 'true');
    await expect(page.locator('[data-bluebarry-recommendations]')).not.toHaveAttribute('data-placement', /.*/);
    await expect(page.locator('[data-bluebarry-product-chat-embed]')).toHaveCount(1);
    await expect(page.locator('.bluebarry-product-check')).toHaveCount(0);
    await expect.poll(() => page.evaluate(() => (window as any).__opened)).toEqual([
      [quiz, undefined, { displayType: 'Dialog', pageContext: { source: 'quiz-popup-widget' } }],
    ]);
    // Once per cooldown: not again on the next page view.
    await page.reload();
    await expect(button).toHaveCount(1);
    await page.waitForTimeout(1500);
    expect(await page.evaluate(() => (window as any).__opened)).toEqual([]);
    expect(await violations()).toEqual([]);
  });
});
