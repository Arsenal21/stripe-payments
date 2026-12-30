# Plugin Tests: what is covered

This file lists what the **Plugin Tests** GitHub Actions workflow checks, and what isn't covered yet.
Update it in the same commit when you add or change a test.

## How to run

GitHub > Actions > **Plugin Tests (ASP Main)** > Run workflow. Choose the branch and tick the test groups to run (all are ticked by default).
The workflow file is [.github/workflows/plugin-tests-main.yml](../.github/workflows/plugin-tests-main.yml).
Run it before a release and after bigger changes.

A separate, light workflow, [.github/workflows/php-compatibility-test.yml](../.github/workflows/php-compatibility-test.yml), runs on every push and pull request to master
(it activates the plugin, runs two shortcodes, and checks with [check-version.php](check-version.php) that the version number is the same in the
plugin header, the `WP_ASP_PLUGIN_VERSION` constant, the readme's `Stable tag:` and the newest changelog heading; a `= WIP x.y.z =` heading can be
above it). The version check is here because the release commit usually comes after the full tests. A pull request can't be merged until it passes, so keep it fast; full tests go in the Plugin Tests workflow.

| Group | What it is | PHP versions | Files |
|---|---|---|---|
| Lint | PHP syntax check of the plugin and the test files (the Stripe PHP library in `includes/stripe` is skipped) | 7.4, 8.5 | (in the workflow) |
| PHPUnit | Tests with the WordPress test library and a real database | 7.4, 8.4 | [phpunit/](phpunit/) |
| Endpoint tests | A real WordPress site with the plugin and a fake Stripe API: sends the checkout requests over HTTP and checks the database | 7.4, 8.4 | [e2e/](e2e/) |

Which group a new test belongs in:
- Plugin functions and classes that need WordPress and the database: **PHPUnit**.
- The code runs from an incoming request (the payment AJAX calls, the payment processing after checkout) and ends with `exit` or `wp_die()`: **Endpoint tests**.

PHPUnit converts PHP notices and warnings into test failures, so a notice in the plugin code fails the test that runs it.
The test files must stay PHP 7.4-compatible (the oldest PHP version in the workflow).

---

## Endpoint tests ([e2e/run-endpoint-tests.php](e2e/run-endpoint-tests.php))

The site is set up with WP-CLI; [e2e/setup-site.php](e2e/setup-site.php) saves the settings and creates the products, the coupons
two pages with the `[accept_stripe_payment]` shortcode and a page with `[asp_product tax="20"]`.
[e2e/mu-plugin-fake-stripe-api.php](e2e/mu-plugin-fake-stripe-api.php) is a fake Stripe API (customers, PaymentIntents with confirm/capture/cancel, charges)
that answers both the Stripe PHP SDK and the plugin's own API client. It also answers the reCAPTCHA and hCaptcha verification
(the token `e2e-captcha-pass` is solved) and keeps the emails instead of sending them.
There is no browser, so every PaymentIntent is paid as soon as it is created (or authorized, for authorize-only products);
the runner adds PaymentIntents in other states directly (needs 3D Secure, not paid, declined card).
The tests send the same requests as a checkout in the browser: load the payment popup (page load signature and nonces),
create the PaymentIntent (`asp_pp_create_pi`), then submit the payment form (`asp_process_ipn`).
Some tests use a browser session (cookies): the checkout result page, the captcha, the 3D Secure return and the admin's orders page.

The main tests run twice: with the Stripe PHP SDK (the default) and with the plugin's own API client ("Don't use Stripe PHP SDK").

**A purchase**
- The create PaymentIntent request with the correct amount creates the PaymentIntent (amount in cents, currency, product ID) and an incomplete order.
- The payment completes the same order (paid, title with the quantity and total, the charge ID), counts it in the daily transaction counter,
  sends the buyer and seller emails and redirects to the checkout result page.
- Submitting the same payment again doesn't create another order or send the emails again.
- The checkout result page shows the order (thank you, product, transaction ID); after a rejected payment it shows the error.
- 3 items (quantity chosen by the buyer); stock control (more items than in stock are rejected, the stock goes down after the payment);
  a coupon (the coupon check request, the discounted total, the redemption count, the coupon code in the PaymentIntent metadata); JPY (no cents).
- `[accept_stripe_payment price="10"]` (the amount is checked, the order is paid) and `[accept_stripe_payment price="0"]` (the buyer's amount).
- A donation with a minimum amount (below it is rejected; the order has the buyer's amount).
- Tax by billing country (a US buyer pays the tax, a German buyer doesn't) and shipping by shipping country, through to the paid order.
- Authorize only: the order is authorized, then the admin captures (paid) or cancels (canceled) it from the orders page, and the order keeps its charge data.
- 3D Secure: the return request (`asp_next_action_results`, after the form is saved with `asp_pp_save_form_data`) confirms the PaymentIntent and completes the order.
- A 100% coupon: the coupon check gives a "free_" transaction ID and the order is paid with $0.00.
- A product sold in a fixed quantity of 2: the buyer can't change the quantity (the price of 1 item is rejected; the order is for 2 items).
- The security report of December 2026 about variations (fixed after 2.1.8), with a product whose price is made up by the variations
  (a dropdown group and a checkbox group with a - $5 option): Pro with two checkbox options is paid; rejected before the payment and by the
  payment processing: the negative option repeated 8 times, two options of a dropdown group, an option that doesn't exist;
  a negative `asp_amount` with a small payment; the free transaction ID of a 20% coupon with no variation, with Pro, and with Pro and a negative amount
  (the free order is created as incomplete before the check, so the test checks that it isn't paid). A 100% coupon still gives a free order for Pro.
- A skipped required variation (fixed after 2.2.0): the popup sends the choices by group ID (`pvar_ids`); a payment with no variation choice at all
  (the dropdown group is required) is rejected before the payment and by the payment processing.
- The security report of December 2026 about the popup (fixed after 2.1.8): the payment popup doesn't contain the product's download link
  or the variations' links, and the popup of a draft product returns 404 without the link.
- The security report of December 2026 (fixed after 2.1.7, stored XSS): a payment form with its own download link (`asp_item_url`: a `javascript:` link
  with a double quote, or another site's file) still gives the product's link in the order, on the checkout result page and in the buyer email.

**Rejected before the PaymentIntent is created**
- An amount lower than the product total (and no PaymentIntent is created), a different currency, a wrong nonce, a wrong security token
  (the popup makes it from the browser's User-Agent and the product's button key; the tests send a fixed User-Agent),
  a product whose payment popup wasn't loaded (page load signature), an unknown coupon (coupon check request).
- A coupon only for another product, a coupon for a product with coupons turned off (a coupon only for this product is accepted).
- The 21st request from the same IP address; the daily transaction limit.
- A product with no saved product type: the correct amount is accepted, a lower amount is rejected.

**Rejected by the payment processing** (with paid PaymentIntents added to the fake Stripe API directly)
- A payment lower than the product total, a payment in another currency, a payment made for another product,
  a PaymentIntent that doesn't exist (no fatal error), a payment form with a wrong nonce, a PaymentIntent without a payment,
  a made-up "free_" transaction ID, the "free_" transaction ID of a coupon that isn't 100%. None of them creates an order or sends an email.
- The security report of November 2026 (fixed after 2.1.5): a flat coupon worth less than the whole order (it was compared with one item's price)
  with a quantity of -1 or 1; a donation with any coupon (it was compared with a price of 0); a quantity of -1 (and the stock doesn't change);
  a donation payment lower than the minimum amount. A quantity of -1 or 0 is also rejected before the PaymentIntent is created.
- A free donation shows a clear error ("A coupon can't be used to make a donation free."); the coupon check rejects a 100% coupon
  for a donation, and accepts a partial one.
- A PaymentIntent with a declined (failed) charge: no order, no email, the error on the checkout result page.
- A "processing" PaymentIntent with a pending charge (payment methods that confirm later, like ACH) still completes the order.

**Payment and customer IDs** (the security report of December 2026 about `asp_pp_confirm_pi`, fixed after 2.2.0)
- The confirm request with an empty ID, "undefined", an ID with another API URL (`pi_.../cancel`) or an array is rejected without a Stripe request,
  and no order is changed (it changed the newest order to "error", also a paid one).
- The create PaymentIntent request (`pi`, `cust_id`) and the 3D Secure return reject an ID with another API URL without a Stripe request.
- A payment form with an empty payment ID shows the error (it matched any completed order).
- A Stripe error doesn't change an authorized order; it changes an incomplete order to "error", and the order is paid after a second try.
- The error email is only sent when the option is on.
- The `asp_pp_payment_error` action, which had no handler (PHP fatal error), is removed.

**Session** (once, after the two rounds, with the removed "Don't Use Cookie" setting still saved as on; fixed after 2.1.9)
- A page with a buy button and the checkout result page without an order don't set the session cookie; the payment popup sets it (a random ID, HttpOnly)
  and the next requests keep it. A cookie in another format is replaced.
- The buyer sees the order on the checkout result page; a visitor without a session and another buyer don't.
- The checkout result page has the no-cache headers, with and without an order.
- The 3D Secure return completes the order in the buyer's session.
- The popup uses the tax of `[asp_product tax="20"]` from its URL; a changed tax is ignored.

**Shortcode tax** (once, after the session tests; fixed after 2.1.9), with `[asp_product tax="20"]` for a product with 10% tax
- The amount with the 20% tax is accepted, and the order and the buyer email have that total, also after 3D Secure.
- Rejected before the payment: the product's 10% tax, a changed tax, and the 20% tax without the shortcode's signed tax.
  The payment processing rejects a payment with only the product's tax, and one without tax with a changed tax.

**Captcha** (once, after the two rounds; reCAPTCHA, then hCaptcha)
- The create PaymentIntent request is rejected without the captcha and after a wrong captcha token; it succeeds after the solved captcha.

**PHP errors**: a PHP fatal error on the test site fails the tests; the plugin's PHP warnings and notices are listed in the output.

## PHPUnit ([phpunit/tests/](phpunit/tests/))

**Plugin smoke test** (test-plugin-smoke.php)
- The plugin loads.
- Activation saves the default settings (test mode, USD) and the hashing key, and creates the checkout result and products pages.
- Activating again (as a plugin update does) doesn't create the pages twice, keeps the saved settings and adds missing settings with their defaults.
- The products and orders post types and the main shortcodes are registered.
- A product shows the payment form, the buy button, the price, the tax amount and the total with tax.
- A wrong product ID (not a number, or a post that isn't a product) shows an error and no button.
- `[accept_stripe_payment]` needs the `name` parameter, and shows a buy button when it has one.
- `[asp_show_all_products]` lists a product.

**Price calculation** (test-price-calculation.php). The expected amounts are exact, because the plugin compares amounts in cents with `!=`.
- Price, quantity (the product quantity, or the buyer's quantity), tax (rounded to the cent), shipping (once per order, not per item).
- Prices that aren't exact in floating point (0.29, 1.15) become whole cents.
- Zero-decimal currencies (JPY, KRW, VND, MGA) aren't multiplied by 100; the default currency is used when the product has none.
- Flat and percent surcharge (percent of the total with tax).
- Shipping by region (country, state, city, without case) and tax by region.
- Coupons: percent (tax on the discounted amount), fixed per item, fixed per order, a discount larger than the price (total 0, never negative), JPY coupons.
- Price formatting: symbol position, separators, prices in cents.

**Amount check before the PaymentIntent is created** (test-amount-validation.php, `validate_total_amount()`)
- The correct amount is accepted; a lower or higher amount is rejected with the expected and submitted amounts.
- The product quantity is used when the buyer sends none; the amount must match the buyer's quantity.
- A valid coupon lowers the expected amount; the discounted amount without the coupon, an unknown coupon and an expired coupon are rejected.
- The coupon's product rules are checked too (fixed after 2.1.5): a coupon only for other products, and coupons turned off for the product, are rejected.
- Price variations (also a group name with `_`, and variations that make up the whole price).
- The variation choice (fixed after 2.1.8): checkbox options and a negative option chosen once are accepted; a repeated option, two options of a
  dropdown or radio group, and options or groups that don't exist are rejected; two groups with the same name each get their own option.
- A skipped required variation (fixed after 2.2.0): a dropdown or radio group with no choice is rejected; a checkbox group can be left empty;
  choices sent by group ID work for groups with the same name; a group with no saved display type is an optional checkbox group (as in the popup).
- Tax by billing country, shipping by country, the surcharge, a JPY amount.
- The `[asp_product]` shortcode's tax (fixed after 2.1.9): the signed tax is used for the amount, an invalid one is ignored,
  and the tax for the buyer's country replaces it (like in the popup).
- The order quantity (fixed after 2.1.5): the product's quantity when the buyer can't change it; otherwise a whole number of 1 or more.
- The type used for the amount check (fixed after 2.1.5): a product with no saved type is checked as `one_time` when it has a price
  (or the variations make up the price) and as `donation` when the buyer enters the amount; a saved type and subscription products are kept.

**Coupons** (test-coupons.php, `check_coupon()`)
- A valid coupon is accepted; spaces around the code are ignored.
- Rejected with the right message: unknown code, empty code, inactive, before the start date, expired, redemption limit reached,
  coupons turned off (in the settings or for the product), a coupon only for other products. A rejected coupon doesn't stay applied.
- The product's coupon setting overrides the general setting.

**Orders** (test-orders.php, `ASP_Order_Item`)
- A new order is a pending "[Test Mode] [Incomplete]" order with the PaymentIntent ID and the product ID; a logged-in buyer's order is linked to the user.
- An order is found by its PaymentIntent ID; an empty value doesn't find any order (fixed after 2.2.0).
- The format check of submitted Stripe IDs (`ASP_Utils::is_valid_stripe_id()`).
- Status changes are saved as order events, without HTML.
- A paid order gets the title and the order details (transaction, product, quantity, price, tax, total, buyer); a failed payment stays pending with the failure details.
- Orders can be turned off in the settings.

**Emails** (test-emails.php)
- No emails when they are turned off.
- The buyer email goes to the buyer with the product details (and the download link), and without the admin order link.
- The merge tags are replaced (names, email, transaction, item, price, tax, total, card, coupon, download link).
- The HTML email type.
- The seller email goes to the seller, with Reply-To set to the buyer and a link to the order.

**`[accept_stripe_payment]` products** (test-shortcode-products.php)
- The shortcode saves its product (name, price, tax, total) and it gets the amount check; without a price it's checked as a donation.
- The shipping is saved as entered; a product saved by an older version (shipping in cents) is corrected.

**`[asp_show_all_products]`** (test-all-products-shortcode.php; the tests set `$_GET` and `REQUEST_URI` for the request)
- The security report of November 2026 (fixed after 2.1.6, reflected XSS): the exact request from the report, and every template placeholder
  sent as a parameter name (`_%search_result_text%_=1`), don't add attributes (`on...`, `autofocus`) to any element, and the placeholders aren't kept in the links.
- A search term with a double quote and placeholders is shown as entered in the search field and as escaped text in the result text.
- A search lists the matching product ("Search results for").
- The "Clear search" link keeps the other parameters (sorting, language) and removes the search and the page number; the pagination links keep the search.
- Only the sort dropdown options (`id`, `title`, `price` with `asc`/`desc`) are passed to WP_Query; anything else uses the shortcode's sorting.
- Sorting by price works with the test table prefix (`wptests_`) and sorts by the cents too (10.20 before 10.50).
- The search form keeps the sorting, and the sort form keeps the search, in hidden inputs, together with the page's other parameters
  (`page_id` with plain permalinks, a language) and without the page number; a placeholder or a quote in a kept value stays as it is.
- An array in the search or sort parameter (`asp_search[]=x`) doesn't cause a PHP error.
- The shortcode works twice in one request.

**Download link** (test-download-link.php)
- The order's download link is the product's link (`get_download_url()`); a link sent in the payment form (`asp_item_url`) is ignored,
  also for a product without a link, and an array doesn't cause a PHP error.
- The Secure Downloads placeholder (`asp-sd-process`) is still replaced by the add-on's `asp_item_url_process` filter; without the add-on it gives no link.
- The checkout result page (the default page, and a customized page with `{item_url}` and `{download_url}`) and `[asp_show_my_transactions]`
  escape the link with `esc_url()`, for orders saved before the fix.

**Session** (test-session.php, `ASP_Session`)
- The data is kept for the same cookie; a visitor without the cookie or with another one doesn't get it, also when the removed "Don't Use Cookie" setting is saved as on.
- Only a cookie in the plugin's format (32 characters, 0-9 and a-f) is accepted.
- `[asp_product tax="20"]` doesn't start a session; its tax is signed for the product, so a changed tax or the tax of another product is ignored.
- The checkout result page is recognized (the shortcodes in the content, or the page from the settings) to send the no-cache headers.

**IP address** (test-ip-address.php)
- The connection address (REMOTE_ADDR) is used when there is no X-Forwarded-For header; the first X-Forwarded-For address is used when there is one (see Decisions).
- The `asp_get_user_ip_address` filter can change the address.

---

## Known issues (tests that report without failing)

A test for a known or suspected bug runs, but doesn't fail the workflow, so the output shows on every run whether the problem still happens:
- Endpoint tests: the issue is in `KNOWN_ISSUES` in [e2e/run-endpoint-tests.php](e2e/run-endpoint-tests.php); its checks print
  `KNOWN ISSUE (still happens)` or `KNOWN ISSUE NOW PASSES`.
- PHPUnit: the test calls `markTestIncomplete()` when the bug happens (shown as incomplete, with the reason); any other wrong result fails.

The commit that fixes an issue removes it from `KNOWN_ISSUES` (or the `markTestIncomplete()` part), so its test becomes a normal test.
"Unconfirmed" means the tests show what the code does with the fake Stripe API, but it isn't reproduced with real Stripe in a browser yet.

There are none at the moment.

Fixed after 2.1.9:
- With "Don't Use Cookie" on, the session's transient had no visitor ID, so all visitors shared one session: the checkout result page showed the last
  buyer's order for up to an hour, and the form data of two buyers could mix. The setting is removed, the cookie is only set when a checkout starts,
  and a visitor without it has no session.
- `[asp_product tax="20"]` only changed the tax shown in the popup. The amount check before the payment and the payment processing used the product's
  tax, so the payment failed. Both now get the shortcode's tax, signed, from the popup (`btn_uniq_id`).

Fixed after 2.1.8:
- Security: the payment popup, which anyone can open before paying, had the product's download link (base64, in the `item_url` field and the
  page data) and the variations' links (report of December 2026). The popup now sends the link only as the Secure Downloads placeholder
  (`asp-sd-process`), never the variations' links, and the popup of a draft, pending or scheduled product is only for users who can edit it.
- Security: free and underpaid orders through variations (report of December 2026, ASP-013/014 and SP-217-001).
  The variations weren't checked (a negative-priced option could be repeated, a dropdown group could get several options),
  the buyer's amount (`asp_amount`, used when the product has no price) could be negative, and the free order check compared the coupon
  with the product's price before the variations were added (a product priced by its variations has a price of 0, so any coupon passed).
  `ASPVariations::resolve_selections()` now checks the choice before the payment and in the payment processing, a negative amount is rejected,
  and the payment processing checks a free order again after the variations and the amount are added.

Fixed after 2.1.7:
- Security: stored XSS through the download link (report of December 2026). `get_download_url()` used the payment form's `asp_item_url` (base64)
  as the order's download link, and the checkout result page put it in `href="{item_url}"` without escaping. The link now always comes from the
  product (only the Secure Downloads placeholder `asp-sd-process` is accepted from the form), and it is escaped with `esc_url()` where it is shown.

Fixed after 2.1.6:
- Security: reflected XSS in `[asp_show_all_products]` (report of November 2026). The template placeholders were replaced one after another,
  so a placeholder in a parameter name of the "Clear search" URL was replaced with the search text, whose double quote closed the href.
  Each template part is now filled in a single `strtr()` pass, the links keep only parameter names made of letters, numbers, `_` and `-`,
  and the search text is escaped with `esc_html()` / `esc_attr()`.
- The template was loaded with `include_once`, so a second `[asp_show_all_products]` in the same request showed an empty list.
- `asp_search[]=x` or `asp-sortby[]=x` caused a PHP error (`stripslashes()` of an array).
- Sorting by price used the table name `wp_posts`, so it gave a database error on sites with another table prefix, and it ignored the cents.
- The search and sort forms submitted only their own field, so a search lost the sorting (and the other way round),
  and with plain permalinks both lost `page_id`.

Fixed after 2.1.5 (their tests are normal tests now):
- Security: a declined card completed a paid order (reproduced with real Stripe in test mode). The payment processing now requires the
  PaymentIntent status `succeeded`, `requires_capture` (authorize only) or `processing` (payment methods that confirm later, like ACH),
  and a charge that didn't fail.
- The coupon's product rules in the amount check, and the amount check for products with no saved type.
- Capture and Cancel on the orders page saved `$intent->charges->data[0]` as the order's charge, which is empty with the Stripe API version the plugin uses;
  they now save the PaymentIntent's latest charge (`latest_charge`).
- With "Don't use Stripe PHP SDK", Capture and Cancel failed ("Funds already captured or refunded"), because the saved charge (a Stripe SDK object)
  was read before the SDK classes were loaded.
- `[accept_stripe_payment shipping="5"]` saved the shipping in cents ($500.00); it is saved as entered now, and a product saved by an older version
  is corrected the next time the shortcode is shown.

## Decisions (behavior that is kept on purpose)

- **The visitor's IP address comes from the X-Forwarded-For header when there is one** (`ASP_Utils::get_user_ip_address()`).
  A visitor can send any value in that header, so the limit of 20 create PaymentIntent requests per IP address (and the page load signature, which is per IP address)
  can be bypassed by changing it on each request. It is kept because sites behind a proxy (a load balancer, Varnish, Cloudflare without the real IP restored)
  only see the proxy's address otherwise, and all their buyers would share one limit. The daily transaction limit and the captcha options still apply.
  The `asp_get_user_ip_address` filter lets a site use another address. Decided in November 2026.
- **The `[asp_product]` shortcode's tax isn't mandatory.** It is signed, so it can't be changed, but a buyer can open the product's payment popup
  without it and pay with the product's own tax. That is a normal purchase of the product (its popup URL is public, and the product can have buttons
  with and without the parameter), so the server can't tell that the shortcode's tax was left out. A tax that every buyer must pay belongs in the
  product's settings. Decided in December 2026.

---

## Not covered yet (ideas for new tests)

Checkout
- Price variations and the surcharge over the endpoints (the calculation is covered by PHPUnit).
- Enterprise reCAPTCHA; the daily limit with captcha.
- Saving the settings page (the sanitize callback needs the whole settings form).

Needs a real browser (a possible later phase with Playwright and Stripe test mode)
- The payment popup's JavaScript: the Stripe card field, the 3D Secure popup, error messages, the total updating with variations and the address.
- The donation amount field accepts the amount with the currency symbol or code ("£6", "6 GBP"; `strip_currency_from_amount()` in pp-handler.js, added after 2.1.6). Checked manually for now.

Manual
- Apple Pay / Google Pay; real email delivery; how the admin pages look.

Later
- The add-ons (for example the Subscriptions add-on and its webhooks), tested with the core plugin installed.

## Stock allocation before fulfillment

- PHPUnit test-stock.php checks durable deductions without order posts, shortages without inventory changes, held payments after restocking, last-unit allocation, and interrupted fulfillment.
- The admin database warning: no warning on the test database (InnoDB) with a stock-controlled product, and the saved result (1 day, cleared when a product is saved) is used instead of checking again.
- Paid and free orders use the same transaction-backed allocation in the current checkout. Shortages and interrupted fulfillment create a private Stock review order even when ordinary order creation is disabled.
- Completion hooks, download handling, coupon redemption and success emails run only after successful allocation. Refunds and interrupted deliveries require merchant reconciliation.
- Inventory and the decision record require InnoDB options/postmeta tables. Unsupported storage engines or database failures stop fulfillment for review.
- The legacy HTTP checkout is disabled by process_ipn.php::init(); the earlier experimental pre-charge reservations were removed.
- Live Stripe, simultaneous independent database connections, database fault injection, and interrupted delivery hooks still need integration verification.

- Stock review orders retain variation IDs/names/prices, billing and shipping addresses, and custom fields in their private order details. Download URLs are removed. Repeated holds preserve recorded details and do not resend the administrator notice.

- Merchant stock-review acceptance uses two confirmations. An initial attempt deducts the full quantity or asks for a shortage override. The explicit override rechecks stock and leaves it unchanged only if still insufficient.
- If stock control is disabled before acceptance, fulfillment skips both stock deduction and the shortage confirmation; interrupted attempts still require manual reconciliation.
- Regression coverage includes repeated acceptance, restocking before the override, and blocking interrupted fulfillment from being repeated. Live admin AJAX, payment verification and email delivery need integration testing.


- Accept and fulfill verifies the current Stripe payment and charge before inventory or delivery. Full and partial refunds and failed verification block acceptance. Free orders use their saved record. Live Stripe integration remains to be verified.
