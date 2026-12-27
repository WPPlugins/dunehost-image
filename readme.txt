=== DuneHost Image ===
Contributors: dunehost
Tags: image optimization, webp, avif, media, performance
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.0.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Optimize JPEG and PNG uploads locally into smaller modern formats, without external services, credits, or processing quotas.

== Description ==

DuneHost Image optimizes images on your own WordPress server using its available image engines. AVIF is preferred when supported, with WebP fallback. No image content leaves your website for an external optimization service.

Why DuneHost Image: optimization runs entirely on your own server — no external optimization service, no account, no credits or per-image quotas, and no telemetry, so your images never leave your site. The entire existing Media Library can be bulk-optimized without a quota, originals are always preserved and can be re-optimized or exported at any time, and nothing is ever deleted automatically. The admin interface is fully translated with complete Arabic/RTL support for Arabic-speaking site owners.

Free features:

* Optimize new JPEG and PNG Media Library images automatically, when enabled.
* Scan and bulk-optimize existing Media Library images with no per-image quota.
* Resize oversized uploads using a configurable maximum dimension.
* Preserve original image files for recovery and re-optimization.
* Regenerate WordPress attachment metadata and responsive image sizes.
* Re-optimize already processed images after changing image settings.
* Show local image engine compatibility, space savings and original inventory.
* Export preserved original files as a ZIP archive; manual original cleanup uses conservative reference checks and requires administrator confirmation.

The separately distributed DuneHost Image Pro add-on adds uploads-wide scanning, site usage audits, database and theme/CSS reference analysis, active image reference migration, scheduled audits, and administrator-reviewed cleanup candidates. The code for these features is not inside this free package.

Images and cleanup candidates are never deleted automatically. Verify backups before modifying important production media.

DuneHost Image is developed by DuneHost LLC (Limited Liability Company), Shams Media City, UAE. Licence No. 2649121.01. Formation No. 2649121.

== Installation ==

1. Install and activate DuneHost Image from Plugins > Add New.
2. Open DuneHost > Images and review system compatibility.
3. Choose the preferred format and automatic-upload settings.
4. Optionally scan existing images and optimize them in batches.

The Pro add-on, if purchased, installs separately. Existing free settings and Media Library data are retained.

== Privacy ==

DuneHost Image makes no external requests and contacts no third-party service. Images are processed locally on your server; settings, optimization results and preserved originals stay in your WordPress installation. There is no account, licence check, telemetry, tracking or phone-home.

== Frequently Asked Questions ==

= Is image processing free? =

Yes. Local automatic and Media Library optimization has no usage credits or artificial limits. Your server must support an image output format.

= Does the plugin upload my images to DuneHost? =

No. Image optimization uses the local WordPress image editor on your own server.

= Do you delete original files? =

Never automatically. The plugin preserves originals and requires an administrator to confirm any deletion. A ZIP backup can be downloaded first.

= What happens when I uninstall the plugin? =

Plugin settings and optimization records are removed. Your media files, including optimized images and preserved originals, are left untouched.

== Screenshots ==

1. Image optimization status, savings report and automatic optimization controls.
2. Scan and bulk-optimize existing Media Library images.
3. Advanced tools: image settings, system compatibility and original image management.

== Changelog ==

= 1.0.1 =
* Maintenance release addressing WordPress.org review feedback: all registered action, hook and nonce names now use the full dunehost_image_ prefix.
* Reference handling in the directory build is database-only: image references are updated in post content, metadata and options, and references found only inside theme or plugin files are reported to the administrator for manual updating instead of being modified.
* The shared DuneHost admin menu now sits at a lower position in the dashboard menu.
* Fixed a temporary export ZIP not being deleted after download; temporary exports are now cleaned up on every exit path.
* Bundled translation files removed from the package; translations are delivered through WordPress.org language packs.

= 1.0.0 =
* Initial WordPress.org release.
* Local, credit-free optimization of JPEG and PNG uploads into AVIF/WebP with fallback, using the server's own image engines. No external service, account, or usage quota.
* Automatic optimization of new uploads, scan and bulk-optimize of existing Media Library images, configurable maximum dimension for oversized uploads, and re-optimization after changing settings.
* Original files preserved for recovery, with ZIP export of preserved originals and administrator-confirmed manual cleanup using conservative reference checks. Images are never deleted automatically.
* Attachment metadata and responsive image sizes regenerated after optimization; local engine compatibility, space savings, and original inventory reporting.
* Security: oversized sources rejected before decoding (32 MiB file, 10000 px per side, 50 megapixel caps; filterable), sniffed MIME type verified against the image header, and animated PNGs refused.
* Arabic/RTL admin interface included.
