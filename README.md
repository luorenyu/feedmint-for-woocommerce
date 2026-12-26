# FeedMint for WooCommerce

Lightweight, HPOS-native **Google Shopping XML feeds** and **pre-flight Google Merchant Center (GMC) checks** for WooCommerce — zero Google Ads OAuth permissions required, zero SKU limits, zero global wp-admin banners.

- **Free Cloud Live URL Checker & Site:** https://feedmint.xianyuhouse.site
- **Support & Web Bug Report Form:** https://feedmint.xianyuhouse.site/support.html
- **Support Email:** xianyuhouse@gmail.com
- **License:** GPL-2.0-or-later

## Features (100% Free Local Plugin)

- **Atomic Action Scheduler XML builder:** generates Google Shopping RSS 2.0 XML in 100-product batches via `.tmp` swap so failures never blank out your live feed.
- **HPOS-native (`custom_order_tables`):** compatible with modern WooCommerce (`8.0+`, tested up to `11.4`).
- **Missing GMC fields built in:** product & variation GTIN (falls back to WooCommerce 9.2+ `_global_unique_id`), MPN (optional SKU fallback), Brand (falls back to core `product_brand` taxonomy), condition, bundled offline Google Product Category taxonomy subset, scalar `g:video_link`, `g:custom_label_0`, and exclude toggle.
- **GS1 check-digit validation:** validates GTIN-8/12/13/14 and automatically emits `<g:identifier_exists>no</g:identifier_exists>` when valid identifiers are absent.
- **Local static pre-flight audit:** 0–100 GMC Readiness Score with Critical vs. Warning issue rows and direct WooCommerce edit links.
- **Optional Cloud Live Check (OFF by default):** spot-check up to 20 public product URLs from outside WordPress to catch stale page-cache price/stock mismatches and conflicting SEO JSON-LD schema.

## Report a Bug or Request a Feature

- Open an issue in this repository: [GitHub Issues](https://github.com/luorenyu/feedmint-for-woocommerce/issues)
- Or submit without a GitHub account: https://feedmint.xianyuhouse.site/support.html
- Or email: `xianyuhouse@gmail.com`

## Download Release

Download the ready-to-install ZIP from the [Releases](https://github.com/luorenyu/feedmint-for-woocommerce/releases) page and upload it in WordPress under **Plugins → Add New → Upload Plugin**.
