# LiteWebP

Lightweight automatic WebP conversion and image resizing for WordPress.

LiteWebP optimises new image uploads before WordPress generates thumbnails, helping reduce image file sizes and storage requirements without bulk-processing your existing media library.

## Features

- Automatically convert new JPEG and PNG uploads to WebP.
- Resize oversized images to configurable maximum dimensions.
- Optionally resize existing-format WebP uploads.
- Configurable image quality and supported input formats.
- Preserve animated PNG and WebP images without flattening them.
- Leave existing media, sideloads, GIFs, SVGs and PDFs untouched.
- Support WordPress image editors with GD or Imagick where compatible.
- Reduced-resolution processing of eligible large JPEGs using Imagick.
- Validate converted images before replacing the uploaded original.
- Retain the original upload if conversion fails or is skipped.
- Built-in native WordPress update notifications from GitHub.
- No additional updater plugin, API keys, subscriptions or remote image processing.

## Requirements

- WordPress 6.2 or later.
- PHP 7.4 or later.
- A WordPress-compatible image editor supporting the requested output format.
- Imagick with WebP support for eligible JPEGs above 50 megapixels.

## Installation

### Manual installation

1. Download [litewebp.zip](https://github.com/neilgee/litewebp/releases/latest/download/litewebp.zip).
2. Navigate to Plugins → Add New → Upload Plugin.
3. Upload and activate the plugin.
4. Navigate to Settings → LiteWebP.
5. Configure maximum dimensions, image quality and supported formats.

### WP-CLI installation

```bash
wp plugin install https://github.com/neilgee/litewebp/releases/latest/download/litewebp.zip --activate
```

### Updating an older installation

**Before updating versions earlier than 0.1.8:** if the installed folder is named `litewebp-main` (or another nonstandard name), migrate it to `litewebp` first. Deactivate the old plugin, rename its folder only if `wp-content/plugins/litewebp` does not already exist, then reactivate `litewebp`. Settings are retained. If both folders exist, check which version is installed before removing any duplicate.

```bash
wp plugin install https://github.com/neilgee/litewebp/releases/latest/download/litewebp.zip --force
```

### Future updates

Versions 0.1.5 and later include a built-in GitHub update checker. From 0.1.8, the active plugin also preserves its existing installation folder during standard WordPress plugin upgrades; the official release ZIP uses `litewebp`. Always use the release ZIP rather than GitHub's source-code archive. Updates are available through the standard WordPress Plugins screen or WP-CLI:

```bash
wp plugin update litewebp
```

## How it works

LiteWebP processes supported new uploads before WordPress creates its thumbnail sizes. When conversion succeeds, the optimised image replaces the uploaded original, and WordPress generates its image sizes from that file. Keep separate copies of original images if you need them for future editing.

If processing fails or an image exceeds the supported resource limits, the original upload is retained for WordPress to handle normally.

## Default settings

| Setting | Default |
|---|---|
| Maximum width | 2560 px |
| Maximum height | 2560 px |
| Image quality | 82 |
| JPEG processing | Enabled |
| PNG processing | Enabled |
| WebP resizing | Enabled |
| WebP conversion | Enabled |

## Security and resource management

LiteWebP validates image types, upload directory boundaries and file identity, reserves temporary files exclusively, and applies image-processing resource limits. It verifies converted images before replacing originals and cleans up temporary files. Diagnostic logging is limited to when WP_DEBUG is enabled.

Image processing takes place locally on your server. Update checks contact the official public GitHub repository and cache successful responses for 12 hours.

## Releases

See the [release history](https://github.com/neilgee/litewebp/releases) for downloads and version-specific changes.

## Related plugins

- [LiteCrawler](https://github.com/neilgee/litecrawler) — lightweight sitemap-based cache warming and maintenance for WordPress websites running LiteSpeed Cache.

## Philosophy

Lightweight, focused and simple. No unnecessary features or external image-processing services.

## License

GPL-2.0-or-later.
