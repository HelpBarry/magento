# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased]
### Changed
- The product check button shows on every product with a product check quiz, without a switch under Integrations > Magento > On your store. Its text, colours, corner radius and width are set per quiz on the quiz's Launch tab in bluebarry, so two quizzes (an iPhone and an iPad one, say) each have their own. The look is a stylesheet rather than inline style, so your theme's CSS for `body .bluebarry-product-check a.bluebarry-product-check__btn` wins over it. The Product check widget's own text still wins over the quiz's. A page shows one button: with the widget in a product's description, the button shows there instead of under the add to cart button.

## [2.1.2] - 2026-11-02
### Fixed
- Shoppers no longer see "Invalid Form Key. Please refresh the page." when they return after a quiz. This happened on any page opened before the theme had made its form key cookie, most visibly on Hyvä. bluebarry now makes the key itself when needed, and a refused request is answered in the background without a redirect or a message. The request also follows the store view's own address.

## [2.1.1] - 2026-11-02
### Added
- **Sync now** next to Catalog in the module settings sends your catalog to bluebarry right away, without the command line or waiting for the cron. With nothing waiting it sends the whole catalog; otherwise it sends what waits. It stops after about 20 seconds and the cron sends the rest, so clicking again carries on where it stopped.
### Changed
- The module is on Packagist: `composer require bluebarry/magento2-module` works without the Marketplace repository, and each release is available there right away. A Composer install no longer brings along the old 1.0 release zips.
- Stores > Configuration opens on Magento's General page again: the Bluebarry tab now sits below Magento's own tabs.

## [2.1.0] - 2026-10-14
### Added
- bluebarry on product and cart pages: switch on the product check button, product chat and recommendation blocks in bluebarry (Integrations > Magento > On your store). They appear under the add to cart button, below the product details and under the cart, on Luma and Hyvä, without theme changes. Pages stay in the full page cache and never wait for bluebarry.
- Five widgets to place bluebarry anywhere else (Content > Widgets, or Insert Widget in a page or block): quiz button, quiz popup, product check button, recommendations and product chat.
- The product check button, product chat and recommendations follow the variant the shopper picks, with swatches or option dropdowns on Luma and the product options on Hyvä.
- Discount codes from bluebarry: quiz and recommendation offers, a personal code from a popup or quiz, and loyalty rewards become single-use Magento coupon codes, made by the module when bluebarry asks. A quiz or popup code goes on the shopper's cart by itself. A Magento cart holds one code, so a code the shopper entered themselves is never replaced. The codes share a few cart price rules named `bluebarry: ...`; your own coupons are never changed or removed.
- Offers are checked after a product is added to the cart, never while a page loads, with a 2-second limit and at most two checks per website at a time, so a slow bluebarry cannot hold up the store.
- Codes end within five minutes of their end date through Magento's cron (`bin/magento bluebarry:discounts:clean` runs it now). Magento's own coupon usage check keeps a code single-use at checkout from Magento 2.4.6-p9, 2.4.7-p4 and 2.4.8; on older patch levels Magento counts a use after the order is placed.
- Loyalty: signed-in customers see their rewards in bluebarry's rewards panel without an emailed code.
- A quiz outside the store, on a landing page or a quiz link, can fill the Magento cart with its products and its code, and opens the cart page.
- Your categories in bluebarry, so recommendations can be limited to a category and search suggests categories. Two categories with the same name go by their path, for example "Men / Tops" and "Women / Tops".
- Search filters: **Import filters** in bluebarry turns your layered navigation filters into bluebarry's search filters, with the same names and order.
- For test stores: `app/etc/env.php` can point the storefront at another bluebarry environment (`bluebarry/advisor_url` and `bluebarry/sdk_url`). Live stores leave both unset.
### Changed
- Upgrading from 2.0: the first cron run after the upgrade sends the whole catalog again, so products carry the new category names. Quiz filters or labels written for a category name that appears twice, such as "Tops", must use the new name, such as "Men / Tops".
- The Marketplace package no longer contains developer scripts or the outdated README.pdf.
### Fixed
- On a store view other than the website's default one, product pages now name the product and variant the same way the catalog sync does, for the product check, product chat, recommendations and page tracking.

## [2.0.0] - 2026-09-30
### Added
- Orders in bluebarry: each order is sent once it is paid (a new purchase when placed within 14 days) and again when it is refunded or cancelled; bluebarry's Orders page imports the last 12 months, per website, in batches. A checkout where the shopper gave an email (or is signed in) is sent a minute later for the abandoned checkout flow, and again once it became an order. All from the cron's `bluebarry_orders` group, never while a shopper waits; `bin/magento bluebarry:orders:sync [--import]` runs it now. Orders and conversions are keyed by the order number.
- Page tracking for bluebarry's SDK: each page says what it is (product and the variant it opens with, category, search, cart, checkout) and gives product chat its product or category. Only what the address decides, so it is right from the full page cache; the cart comes from the shopper's own customer data. Every add to the cart is noted in a short-lived cookie that the SDK reports. With Magento's cookie restriction mode on, nothing is tracked or noted until the shopper allowed cookies.
- Search from bluebarry: switching search on in bluebarry (Search > Launch) points every connected website's search box at that configuration, and **Full results page** makes bluebarry's results replace Magento's catalog search results page (Magento's results stay for visitors without JavaScript). The settings are read from bluebarry every 10 minutes and right away when bluebarry asks through `bluebarry/command` (signed with the website's API key); the pages that print them leave the full page cache and Varnish by their tag.
- Add to cart from bluebarry: the quiz, the search widget and recommendation blocks add through `bluebarry/cart/add` (bluebarry's SDK calls it), which adds each line the way the product page would: a configurable product's variant with its options, a bundle with its default selections. It needs the form key, reports sold-out and missing lines, and the mini-cart updates on Luma and Hyvä.
- Catalog sync: once a website is connected, its products, variants, attributes, categories, prices, sale prices, images and stock go to bluebarry, so no product feed is needed. Changes are queued as they happen (one insert, including imports and mass actions) and sent by a cron job in its own group; the whole catalog is sent on connecting and every night. **Catalog** on the settings page shows what is still waiting, and `bin/magento bluebarry:catalog:sync [--all]` sends it on demand.
- **API Key** setting (encrypted, per website) that connects the website to bluebarry. Saving the settings checks the connection and shows the result; **Connection** shows the last check per website. The module reports in daily from Magento's cron and after an upgrade, so bluebarry shows the store as connected, and `module:uninstall --remove-data` (or clearing a website's credentials) tells bluebarry the store is gone.
- Every paid order from a shopper who used bluebarry is recorded, not only quiz orders: search, recommendations, product chat and popups attribute through the visitor's `bb_uid` cookie, and the buyer's email is identified on every recorded order.
- Conversions are sent from the background with retries (after 1, 4, 9 and 16 minutes), and a cron job in the `bluebarry_orders` group sends what no queue consumer picked up. It stops starting new deliveries after 40 seconds, leaving the rest due for the next run. `bin/magento bluebarry:conversions:send-due` runs that job on demand.
- Installation notes for zero-downtime deployments: flush the cache once the previous release's PHP processes (cron jobs, queue consumers, PHP-FPM workers) have stopped, or orders from a first install aren't tracked until the next cache rebuild.
### Changed
- An order counts once it's paid in full (processing or complete, with nothing left due); bank transfer, check and cash on delivery orders count once they're invoiced, also when they were shipped first. With Magento's cookie restriction mode on, an order is only linked when the shopper allowed cookies.
- Conversion amounts follow the same definition as bluebarry's other integrations: line amounts after discounts, and a grand total that includes tax and shipping. Items are named by their catalog product id (the variant for a configurable product).
### Fixed
- Dynamic bundle catalog prices match Magento's guest storefront minimum, including fixed selection quantities, available stock, child tier prices, parent discounts, currency conversion and each selection's tax and rounding. Percentage discounts follow Magento 2.4.7's rounding and preserve the special-price fallback when Magento ignores a 100% parent tier.
- Adding a bundle to the cart includes the sole available selection of a required dropdown or radio option, even when it is not marked as the default.
- Simple products in custom multi-source inventory stocks use the quantity available after reservations, so cancelling the last reserved unit restores their reported availability while Magento's inventory consumer catches up. Stock thresholds and backorder settings still apply.
- Product deletions remain pending for a connected website whose API key is temporarily unreadable. Other websites continue syncing, and the affected website receives the deletions when its key is restored.
- Queuing the whole catalog holds the same lock as catalog sync, preserving pending deletions and progress. A busy `bluebarry:catalog:sync --all` reports that the catalog is locked instead of overwriting a running sync's state.
- Clearing or invalidating a guest checkout email withdraws its pending delivery. Delivery history is retained across withdrawals and interrupted sends so an accepted checkout still completes when an order is placed. Corrected and autofilled emails are retried.
- An explicit product-chat opt-out is preserved while the shared advisor SDK continues loading for other enabled features.
- Magento's Content Security Policy allows connections to the Bluebarry API and search hosts, preventing their bootstrap requests from being blocked.
- Magento 2.4.6 through 2.4.9 compatibility covers console command return types, store-specific stock configuration and generated cart-cookie metadata factories.
- Configurable products and bundles are reported once, at the price the shopper paid. Their child lines are no longer sent as extra items, and dynamic-price bundles no longer double the reported revenue.
- Conversions are reported in the order's currency instead of always EUR.
- "Write conversion requests to debug log" now works in production mode: the requests are written to `var/log/bluebarry.log`, which Magento's production mode does not suppress. Errors also still go to `system.log`.
- Conversions are no longer lost on shops without RabbitMQ. The conversion queue now uses the shop's own queue connection (RabbitMQ when configured, otherwise the MySQL queue) instead of requiring RabbitMQ.

## [1.0.3] - 2026-09-24
### Fixed
- Changed the AMQP conversion queue binding to a wildcard topic so first-install deployments do not fail during `setup:upgrade` when a live release refreshes the communication configuration.

## [1.0.2] - 2026-05-18
### Added
- Sends a best-effort Bluebarry identify request after post-checkout conversion processing to link the customer email to the quiz session.

### Fixed
- Renamed the storefront session update POST parameter from `session_id` to `bb_session_id` to avoid WAF/OWASP session-fixation false positives while preserving existing session storage behavior.
- Aligned the Magento module setup version with the Composer package version.

## [1.0.1] - 2026-03-16
### Fixed
- Fixed tax percentage being sent as string instead of number.
- Removed unnecessary type cast.

## [1.0.0] - 2025-05-12
### Added
- Initial release of Bluebarry Magento 2 integration
- Advisor script injection on storefront
- Conversion tracking and reporting to Bluebarry API
- Admin configuration for Tenant ID and debug logging
