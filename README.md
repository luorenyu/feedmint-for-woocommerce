# FeedVane for WooCommerce

Lightweight, HPOS-native **multi-feed product catalogs** (**Google Shopping XML**, **Meta Catalog XML**, **Merchant TSV**) and **pre-flight Google Merchant Center (GMC) checks** for WooCommerce — zero Google Ads OAuth permissions required, zero SKU limits, zero global wp-admin banners.

- **Free Cloud Live URL & Store Trust Checker:** https://feedvane.xianyuhouse.site
- **Support & Web Bug Report Form:** https://feedvane.xianyuhouse.site/support.html
- **Support Email:** xianyuhouse@gmail.com
- **License:** GPL-2.0-or-later

## Features (100% Free Local Plugin — v1.2.2)

- **Full official Google Product Taxonomy (5,595 entries):** bundled offline `taxonomy-with-ids.en-US.txt` with fast AJAX search by ID or path keyword.
- **Full Apparel & EU attributes:** `g:gender`, `g:age_group`, `g:material`, `g:pattern`, `g:unit_pricing_measure`, `g:unit_pricing_base_measure`, `g:product_type`, `g:custom_label_0`..`4`, `g:multipack`, `g:is_bundle`, and optional flat `<g:shipping>` rules.
- **Multi-feed profiles & atomic Action Scheduler builder:** keep your primary `default` Google Shopping feed URL unchanged while adding cloned/custom **Google RSS 2.0 XML**, **Meta Catalog XML**, and **Merchant TSV** feeds built in 100-product ID-cursor batches via `.tmp` atomic swaps under `wp-content/uploads/feedvane-for-woocommerce/`.
- **Strict privacy & sanitization:** excludes published password-protected products (and variations of protected parents) across all formats, and sanitizes all remote cloud audit responses before storage.
- **IF/THEN rules, Title Optimizer & complex product types:** filter by category, tag, price, stock, or image; compose titles (`{title}`, `{brand}`, `{color}`, `{size}`, `{sku}`) with brand deduplication, promo stripping, and ALL CAPS fixing; auto custom labels (`price_tier`, `on-sale`, `low-stock`) with 3-product live preview; `grouped`, `bundle`, and `composite` product support.
- **Inline Bulk Fixer:** filterable table editor with live GS1 Mod-10 check-digit badges, "Fill Blank Rows on Page", and Save & Rebuild.
- **Context-isolated multi-language & multi-currency:** auto-detects WPML, Polylang, TranslatePress, WCML, CURCY, FOX (WOOCS), and Aelia with `try/finally` batch isolation to prevent cross-feed price leaks.
- **Opt-in variation JSON-LD fixer & safe cache purge (OFF by default):** fixes `?attribute_*` variation offers via WooCommerce structured data filters, deduplicates Yoast/Rank Math Product schema, and safely purges WP Rocket, LiteSpeed, W3 Total Cache, WP Super Cache, WP Fastest Cache, and SG Optimizer.
- **HPOS-native (`custom_order_tables`):** compatible with modern WooCommerce (`8.0+`, tested up to `11.4` on WordPress `7.2`, Plugin Check `0` errors / `0` warnings).
- **Optional Cloud Live URL & Store Trust Audit (OFF by default):** spot-check up to 20 public product URLs plus storefront policy/contact trust checks (`HTTPS`, Refund, Shipping, Privacy/Terms, Contact signals, placeholder text) to catch stale-cache mismatches and GMC Misrepresentation risks.

## Report a Bug or Request a Feature

- Open an issue in this repository: [GitHub Issues](https://github.com/luorenyu/feedvane-for-woocommerce/issues)
- Or submit without a GitHub account: https://feedvane.xianyuhouse.site/support.html
- Or email: `xianyuhouse@gmail.com`

## Download Release

Download the ready-to-install ZIP from the [Releases](https://github.com/luorenyu/feedvane-for-woocommerce/releases) page and upload it in WordPress under **Plugins → Add New → Upload Plugin**.
