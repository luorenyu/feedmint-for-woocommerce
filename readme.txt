=== FeedVane for WooCommerce ===
Contributors: xianyuhouse
Tags: woocommerce, google-shopping, product-feed, gtin, merchant-center
Requires at least: 6.2
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.2.2
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Multi-channel WooCommerce product feeds with full Google taxonomy, Bulk Fixer, HPOS, atomic builds, and opt-in live price and trust audits.

== Description ==

FeedVane for WooCommerce generates clean, valid product feeds for Google Shopping (RSS 2.0 XML), Meta/Facebook/Instagram Commerce XML, and Google/Merchant TSV with zero Google Ads OAuth lock-in and zero bloated background queries.

**100% Free Local Plugin Features (No License Key Required):**

* **Full 5,595 Official Google Product Taxonomy:** Bundled offline `taxonomy-with-ids.en-US.txt` with fast AJAX fuzzy search across Feed Setup, Category Mapping, product editor, and Bulk Fixer.
* **Multi-Feed Profiles & Channels:** Keep your primary `google-shopping-<12-hex>.xml` feed unchanged while creating, cloning, and managing independent Google RSS XML, Meta Catalog XML, and Merchant TSV feeds.
* **Apparel, EU & High-Conversion Attributes:** Supports `g:gender`, `g:age_group`, `g:material`, `g:pattern`, `g:unit_pricing_measure`, `g:unit_pricing_base_measure`, `g:product_type`, `g:custom_label_0`..`4`, `g:multipack`, `g:is_bundle`, optional flat `g:shipping`, readable `color`/`size` taxonomy terms, up to 5 `g:additional_image_link` images, `g:shipping_weight`, and `g:video_link`.
* **IF/THEN Rules & Title Optimizer:** Per-feed category/tag/price/stock/image exclusions, `{title}`/`{brand}`/`{color}`/`{size}`/`{sku}` templates, smart brand deduplication, promotional phrase stripping, ALL CAPS fixing, auto custom labels, and live 3-product rule preview.
* **Complex WooCommerce Product Types:** Supports simple, variable, grouped (optional child expansion without duplicates), bundle, and composite products.
* **Bulk Fixer Tab & Guided Onboarding:** Inline table editor with filters, category search, 25/page pagination, live GS1 Mod-10 check-digit badges, "Fill Blank Rows on Page", and Save & Rebuild.
* **Context-Isolated Multi-Language & Multi-Currency:** Auto-detects WPML, Polylang, TranslatePress, WCML, CURCY, FOX (WOOCS), and Aelia with `try/finally` context restoration per batch.
* **Opt-In Storefront Schema Fixer & Safe Cache Purge:** Strictly OFF by default. When explicitly enabled, fixes variable product `?attribute_...` JSON-LD offer mismatch, suppresses duplicate WooCommerce Product schema alongside Yoast SEO or Rank Math, and safely purges supported page caches (WP Rocket, LiteSpeed, W3 Total Cache, WP Super Cache, WP Fastest Cache, SG Optimizer) when installed.
* **WooCommerce HPOS & Atomic Action Scheduler Builds:** Declares full `custom_order_tables` compatibility, uses ID-cursor pagination, writes to `.tmp.<run_id>`, validates well-formedness, and swaps atomically.
* **Local Pre-Flight Auditor & Optional Cloud Live Check:** 0-100 GMC Readiness Score (including `APPAREL_MISSING_REQUIRED_ATTR`) capped at 500 stored rows, plus strictly opt-in Live URL & Store Trust Audit.

**No affiliation disclaimer:** FeedVane for WooCommerce is an independent plugin and is not affiliated with, endorsed by, or sponsored by Google LLC, Meta Platforms, or Automattic / WooCommerce.

== Installation ==

1. Upload the `feedvane-for-woocommerce` folder to `/wp-content/plugins/` or install the ZIP in WordPress Admin.
2. Activate the plugin through the **Plugins** screen in WordPress.
3. Open **WooCommerce -> FeedVane** to follow the 3-step setup, configure feeds and rules, and click **Rebuild Feed Now**.
4. Copy the generated feed URL into Google Merchant Center or Meta Commerce Manager.

== External Services ==

This plugin operates completely locally by default and never contacts any external server automatically.

When a store administrator **explicitly clicks** "Run Free 20-SKU Live Check" (or polls an active audit run) inside **WooCommerce -> FeedVane -> 4. Live URL & Trust Audit (Cloud)**, the plugin connects to the FeedVane Cloud Auditor API hosted at:

* **Endpoint Domain:** `https://feedvane.xianyuhouse.site`
* **Data Transmitted:** Your public feed URL (for example, `https://example.com/wp-content/uploads/feedvane-for-woocommerce/google-shopping-xxxxxxxxxxxx.xml`), request source label (`wp-plugin`), and—only if manually configured—a least-privilege per-store authentication token (`fv_st_...`) or audit `runId`.
* **Data NOT Transmitted:** Zero customer PII, zero order data, zero user emails, zero wp-admin passwords, and no Agency master license keys.
* **Purpose:** Fetch your publicly accessible XML feed, public product URLs, and (optionally as part of the explicit audit) your public homepage and linked policy/contact pages (refund, shipping, privacy, terms, contact; max 6 requests) as an outside visitor to detect stale-cache price/availability mismatches, conflicting JSON-LD schema, broken images, and GMC Misrepresentation policy gaps.
* **Privacy Policy:** https://feedvane.xianyuhouse.site/privacy.html
* **Terms of Service:** https://feedvane.xianyuhouse.site/terms.html
* **Support & Bug Reports:** https://github.com/luorenyu/feedvane-for-woocommerce/issues | https://feedvane.xianyuhouse.site/support.html | xianyuhouse@gmail.com

== Frequently Asked Questions ==

= Does this plugin require a license key or Google Ads OAuth? =
No. All local WooCommerce multi-feed generation, full taxonomy search, Bulk Fixer, GS1 validation, and pre-flight auditing features are 100% free with no SKU caps or license key gate.

= Will this modify my storefront or conflict with Yoast SEO / Rank Math? =
No by default. Both `fix_variation_jsonld` and `dedupe_product_schema` are strictly OFF unless you explicitly enable them in **1. Feeds & Setup**. FeedVane never outputs frontend CSS, JavaScript, or raw `<script type="application/ld+json">` tags.

= Does it work with WooCommerce HPOS? =
Yes. It declares full `custom_order_tables` compatibility on `before_woocommerce_init`.

== Changelog ==

= 1.2.2 =
* Rebranded plugin name, slug, text domain, options, metadata keys, uploads directory (`wp-content/uploads/feedvane-for-woocommerce`), and endpoints to **FeedVane for WooCommerce** (`feedvane-for-woocommerce`).
* Added strict allowlist sanitization (`Cloud_Bridge::sanitize_cloud_report()`) for all decoded Cloud Auditor API responses before saving to `wp_options` or returning JSON.
* Excluded password-protected published products, variations of protected parents, and protected grouped parents/children across Google RSS XML, Meta XML, Merchant TSV, local auditing, rule previews, and Bulk Fixer.

= 1.2.1 =
* Chained Tab 4 `Purge Cache & Re-Check` to purge page cache first and then automatically trigger the live 20-SKU re-check with step-by-step status and honest failure reporting.
* Added accessible Show/Hide toggle button on the Tab 4 optional Store-Scoped Token input.
* Added visible inline sub-labels for Tab 1 Price Tier and On-Sale/Low-Stock auto custom labels, prevented mid-hash wrapping in the feed URL box, and kept 3-product preview prices on one line.
* Widened Tab 2 Bulk Fixer `Google Taxonomy`, `Brand`, and `MPN` columns with safe horizontal scroll on narrower screens.
* Replaced literal `(?)` on Tab 3 `GMC Readiness Score` with a WordPress dashicon info tooltip and aligned `Edit` / `Bulk Fix` buttons side-by-side.
* Clarified Tab 5 `Currency Plugins` empty state to `None (Base: <currency>)`.
* Aligned WooCommerce Product Editor `Video Link` input width, widened `Google Product Category`, shortened `Is Bundle` option text to prevent chevron clipping, and tidied multi-line field labels.

= 1.2.0 =
* Bundled the full 5,595-entry official Google Product Taxonomy with fast AJAX fuzzy search across Setup, Category Mapping, Product Editor, and Bulk Fixer.
* Added Apparel, EU, and high-conversion attributes (`g:gender`, `g:age_group`, `g:material`, `g:pattern`, `g:unit_pricing_measure`, `g:unit_pricing_base_measure`, `g:product_type`, `g:custom_label_0`..`4`, `g:multipack`, `g:is_bundle`, optional flat `g:shipping`) and `APPAREL_MISSING_REQUIRED_ATTR` local audit warning.
* Added Multi-Feed Profiles with Google RSS 2.0 XML, Meta Catalog XML, and Google/Merchant TSV channels while preserving the default feed path unchanged.
* Added IF/THEN feed rules, Title Optimizer (brand dedupe, promo stripping, ALL CAPS fix), auto custom labels, and live 3-product preview AJAX endpoint.
* Added grouped (optional child expansion without duplicates), bundle, and composite product support.
* Added opt-in (OFF by default) Storefront Variation JSON-LD Auto-Fixer, Yoast/Rank Math Product schema deduplicator, and safe multi-plugin cache purge helper with logs.
* Added context-isolated multi-language and multi-currency engine (WPML, Polylang, TranslatePress, WCML, CURCY, FOX, Aelia) with `try/finally` restoration.
* Upgraded admin UI to 5 native WordPress tabs adding Bulk Fixer (with live GS1 Mod-10 badges and Fill Blank Rows), 3-step onboarding, Store Trust audit card, and environment diagnostics.

= 1.1.0 =
* Fixed expired and future scheduled sale prices so `g:sale_price` is only emitted while actively on sale.
* Switched feed pagination from offset to ID-cursor (`last_product_id`) and added `start_manual_build()` to keep manual rebuilds responsive on larger catalogs.
* Resolved readable taxonomy term names for `g:color` and `g:size`, added up to 5 `<g:additional_image_link>` gallery images, and emitted `<g:shipping_weight>` (`lbs` normalized to `lb`).
* Upgraded Tab 3 persisted Live URL Check table to display full KPI metrics, Feed vs Live mismatch diffs, fix hints, safe URL links, and live async batch progress.
* Raised category mapping list cap to 500 terms and refined native WordPress admin styling with zero external assets.

= 1.0.0 =
* Initial release with Action Scheduler chunked atomic Google Shopping RSS 2.0 XML builds, HPOS compatibility, GS1 GTIN validator, bundled offline Google Product Taxonomy subset, local static pre-flight auditor, and opt-in Cloud Live URL check tab.
