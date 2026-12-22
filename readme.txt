=== LiteWebP ===
Tags: webp, images, upload, resizing, performance
Requires at least: 6.2
Requires PHP: 7.4
Stable tag: 0.1.8
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Resize and convert new image uploads to WebP before WordPress generates thumbnails.

== Description ==
LiteWebP processes new JPEG and PNG uploads, and can resize oversized WebP uploads. Existing media, sideloads, SVG, GIF, animated images and PDFs are untouched. Successful conversions replace the uploaded original; failed or skipped conversions retain it for WordPress to handle. Image processing is local. WordPress update checks contact the official public GitHub repository.

Requires WordPress with an image editor that supports the requested output format. Imagick with WebP support is required for reduced-resolution processing of eligible JPEGs above 50 megapixels.

== Installation ==
1. Install and activate the plugin.
2. Go to Settings > LiteWebP.
3. Configure maximum dimensions, quality and allowed formats.

== Changelog ==
= 0.1.8 =
* Preserve the existing plugin directory during standard WordPress updates to prevent invalid plugin paths and unintended deactivation.
* Document the one-time migration for legacy installations running older versions.
* Correct the version displayed on the settings page.

= 0.1.7 =
* Let administrators dismiss the WebP fallback notice for their account on each site.
* Keep the error visible when neither image editor supports WebP.

= 0.1.6 =
* Maintenance release to verify native WordPress upgrade installation. No changes to core plugin functionality.

= 0.1.5 =
* Add native WordPress update checks for official GitHub releases, cached for 12 hours.
* Validate stable release tags and exact version-specific ZIP URLs; cache failed requests briefly.

= 0.1.4 =
* Validate upload directory boundaries and regular file identity before replacements and cleanup.
* Reserve temporary and destination files exclusively; reject symbolic links and hard-linked files.
* Apply bounded Imagick resource limits to both conversion paths and restore them afterward.
* Add a conservative standard-decoder memory budget, a 128 MiB source limit and bounded animation inspection.
* Limit diagnostic logging to WP_DEBUG and avoid raw exception messages.
* Add WordPress readme metadata; preserve existing settings.

= 0.1.3 =
* Add native administrator notices for unavailable Imagick or GD WebP support.
