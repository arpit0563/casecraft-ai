=== CaseCraft AI ===
Contributors: casecraftai
Tags: woocommerce, product customizer, phone case, designer, print on demand
Requires at least: 6.4
Tested up to: 7.0
Requires PHP: 8.2
Stable tag: 1.0.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A production-grade phone case designer for WooCommerce: customers customize covers right on your product page and you receive print-ready 300 DPI artwork.

== Description ==

CaseCraft AI turns any WooCommerce product into a customizable phone case with a full-featured, Fabric.js-powered 2D designer — no page builder required, works with Astra, Gutenberg and any standards-compliant theme.

**For your customers**

* Select phone brand and model from a catalog you control
* Upload multiple images (JPG/PNG/WebP), drag, resize, rotate, zoom, flip, crop, duplicate, delete
* Add text with Google Fonts, font size/color/alignment, curved text, emoji support
* Full layer management: bring forward, send backward, visibility, lock
* Undo/redo, snap-to-center, keyboard shortcuts, touch gestures (pinch zoom, two-finger rotate)
* Live preview on a true-to-scale mockup with a visible printable area
* Save designs to their account, or design as a guest and order immediately

**For you (admin)**

* Dashboard with catalog health, design stats and a setup checklist
* Phone brands and models management (per-model extra pricing, enable/disable)
* PNG mockup + printable mask uploads with a drag-to-define printable area editor
* Assign allowed models per WooCommerce product
* Customer designs screen: previews, status filters, print-ready PNG downloads
* Designs panel on every order (classic and HPOS order screens)
* Settings: output DPI, upload limits, allowed file types, Google Fonts key, accent color, guest access, caching, data retention, uninstall behavior

**Print pipeline**

* Print-ready transparent PNG rendered at exactly `round(mm / 25.4 × DPI)` pixels
* Server-side verification, metadata stripping, pHYs DPI stamping
* Printable mask composition so ink never falls outside the printable area
* Previews in cart, checkout, order details and admin

**Architecture & standards**

* Custom database tables (brands, models, mockups, designs) with prepared SQL everywhere
* REST API (`casecraft/v1`) with admin-ajax fallback for restrictive hosts
* HPOS compatible, Cart/Checkout blocks compatible, multisite compatible
* Translation ready (`casecraft-ai` text domain), RTL ready, child-theme template overrides
* Security: nonces, capability checks, sanitization, escaping, content-sniffed upload validation, hashed guest tokens, rate limiting, path-traversal-proof storage
* Performance: transient-cached catalogs, conditionally loaded assets, lazy designer boot

== Installation ==

1. Install and activate WooCommerce (required).
2. Upload the `casecraft-ai` folder to `/wp-content/plugins/`, or install the ZIP via Plugins → Add New.
3. Activate CaseCraft AI. The setup dashboard opens automatically.
4. Add brands → add models → upload a mockup and define its printable area.
5. Edit a WooCommerce product and enable the customizer in the CaseCraft AI tab.
6. Visit the product page and design.

Optional: set a Google Fonts API key under CaseCraft AI → Settings for higher font-catalog rate limits (fonts work without it).

== Frequently Asked Questions ==

= Does it require Elementor, Divi or any page builder? =
No. CaseCraft AI is standalone and hooks into standard WooCommerce/template hooks. It works with Astra, Gutenberg, and any classic theme.

= Can guests design without an account? =
Yes (enabled by default). Guest designs are protected by a cryptographic session token stored only in the customer's browser; the server stores only its hash.

= Where are customer files stored? =
In `wp-content/uploads/casecraft-ai/` (originals, previews, print), with randomized unguessable filenames and execution-blocked hardening.

= What file formats can customers upload? =
JPG, PNG and WebP (configurable), within the size and dimension limits you set.

= How is the print file generated? =
The designer renders the artwork at the exact pixel dimensions for your configured DPI (default 300). The server verifies the dimensions, strips metadata, stamps the DPI into the PNG, and applies the printable mask if the mockup has one.

= Does deactivation delete my data? =
Never. Data is removed only when the plugin is deleted AND "Remove Data on Uninstall" was explicitly enabled in Settings.

= Is it compatible with HPOS and high-performance order storage? =
Yes. Compatibility is declared via WooCommerce's FeaturesUtil and all order access uses CRUD objects.

= Does it support multisite? =
Yes — activation, schema upgrades, retention and uninstall are all per-site aware.

== Changelog ==

= 1.0.0 =
* Initial release: full designer (images, text, Google Fonts, curved text, emoji, layers, undo/redo, crop, gestures, shortcuts), brand/model/mockup admin, per-model pricing, WooCommerce cart/checkout/order integration, REST + AJAX transport, 300 DPI print pipeline with mask composition, retention cron, uninstall handler.
