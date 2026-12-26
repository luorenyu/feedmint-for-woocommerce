=== FeedMint for WooCommerce ===
Contributors: xianyuhouse
Tags: woocommerce, google-shopping, product-feed, gtin, merchant-center
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Google Shopping RSS 2.0 XML feeds for WooCommerce with HPOS, atomic Action Scheduler builds, GS1 GTIN checks, and local pre-flight audits.

== Description ==

FeedMint for WooCommerce generates clean, valid Google Shopping RSS 2.0 XML product feeds with zero Google Ads OAuth lock-in, zero storefront script/schema output, and zero bloated background queries.

**100% Free Local Plugin Features (No License Key Required):**

* **WooCommerce HPOS & Action Scheduler Native:** Declares full `custom_order_tables` compatibility and builds XML feeds in 100-product chunks.
* **Atomic File Swaps:** Builds into a temporary `.xml.tmp.<run_id>` file, validates XML well-formedness, and atomically replaces the live feed so a failed build never blanks out your URL.
* **Product & Variation GMC Fields:** Adds GTIN (with WooCommerce 9.2+ `_global_unique_id` fallback), MPN (optional SKU fallback), Brand (with `product_brand` taxonomy fallback), Condition, Google Product Category (bundled offline taxonomy autocomplete), readable color/size labels, up to 5 `g:additional_image_link` gallery images, `g:shipping_weight`, `g:video_link`, `g:custom_label_0`, and per-item exclusion.
* **GS1 Mod-10 Check-Digit Validation:** Validates GTIN-8/12/13/14, never emits empty `<g:gtin/>` tags, and automatically outputs `<g:identifier_exists>no</g:identifier_exists>` when valid GTIN and brand+MPN pair are absent.
* **Tax & Currency Fidelity:** Uses `wc_get_price_to_display()` respecting `woocommerce_tax_display_shop` and your store base currency.
* **Zero SEO Schema Conflicts:** Outputs zero HTML, CSS, JavaScript, or JSON-LD on storefront pages.
* **Local Static Pre-Flight Auditor:** Calculates a 0-100 GMC Readiness Score with Critical and Warning findings and direct WooCommerce Edit links (capped at 500 stored rows so `wp_options` never bloats).
* **Optional Opt-In Live URL Check:** Explicitly off by default. On request, triggers a remote public-URL check to catch stale-cache price mismatches, availability drift, duplicate JSON-LD schema conflicts, and broken product images.

**No affiliation disclaimer:** FeedMint for WooCommerce is an independent plugin and is not affiliated with, endorsed by, or sponsored by Google LLC or Automattic / WooCommerce.

== Installation ==

1. Upload the `feedmint-for-woocommerce` folder to `/wp-content/plugins/` or install the ZIP in WordPress Admin.
2. Activate the plugin through the **Plugins** screen in WordPress.
3. Open **WooCommerce -> FeedMint** to configure defaults, map categories, and click **Rebuild Feed Now**.
4. Copy the generated XML URL into Google Merchant Center as a Scheduled Fetch feed.

== External Services ==

This plugin operates completely locally by default and never contacts any external server automatically.

When a store administrator **explicitly clicks** "Run Free 20-SKU Live Check" (or polls an active audit run) inside **WooCommerce -> FeedMint -> 3. Live URL Check (Cloud)**, the plugin connects to the FeedMint Cloud Auditor API hosted at:

* **Endpoint Domain:** `https://feedmint.xianyuhouse.site`
* **Data Transmitted:** Your public XML feed URL (for example, `https://example.com/wp-content/uploads/feedmint/google-shopping-xxxxxxxxxxxx.xml`), request source label (`wp-plugin`), and—only if manually configured—a least-privilege per-store authentication token (`fm_st_...`) or audit `runId`.
* **Data NOT Transmitted:** Zero customer PII, zero order data, zero user emails, zero wp-admin passwords, and no Agency master license keys.
* **Purpose:** Fetch your publicly accessible XML feed and public product URLs as an outside visitor to detect stale-cache price/availability mismatches, conflicting JSON-LD schema, and broken images.
* **Privacy Policy:** https://feedmint.xianyuhouse.site/privacy.html
* **Terms of Service:** https://feedmint.xianyuhouse.site/terms.html
* **Support & Bug Reports:** https://github.com/luorenyu/feedmint-for-woocommerce/issues | https://feedmint.xianyuhouse.site/support.html | xianyuhouse@gmail.com

== Frequently Asked Questions ==

= Does this plugin require a license key or Google Ads OAuth? =
No. All local WooCommerce XML generation, GS1 validation, and pre-flight auditing features are 100% free with no SKU caps or license key gate.

= Will this conflict with Yoast SEO or Rank Math schema? =
No. FeedMint outputs zero frontend HTML, JavaScript, CSS, or JSON-LD on storefront pages.

= Does it work with WooCommerce HPOS? =
Yes. It declares full `custom_order_tables` compatibility on `before_woocommerce_init`.

== Changelog ==

= 1.1.0 =
* Fixed expired and future scheduled sale prices so `g:sale_price` is only emitted while actively on sale.
* Switched feed pagination from offset to ID-cursor (`last_product_id`) and added `start_manual_build()` to keep manual rebuilds responsive on larger catalogs.
* Resolved readable taxonomy term names for `g:color` and `g:size`, added up to 5 `<g:additional_image_link>` gallery images, and emitted `<g:shipping_weight>` (`lbs` normalized to `lb`).
* Upgraded Tab 3 persisted Live URL Check table to display full KPI metrics, Feed vs Live mismatch diffs, fix hints, safe URL links, and live async batch progress.
* Raised category mapping list cap to 500 terms and refined native WordPress admin styling with zero external assets.

= 1.0.0 =
* Initial release with Action Scheduler chunked atomic Google Shopping RSS 2.0 XML builds, HPOS compatibility, GS1 GTIN validator, bundled offline Google Product Taxonomy subset, local static pre-flight auditor, and opt-in Cloud Live URL check tab.
