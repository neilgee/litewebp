<?php
/**
 * Plugin Name: LiteWebP
 * Description: Resize and convert new image uploads to WebP before WordPress generates thumbnails. Existing media is untouched.
 * Version: 0.1.8
 * Update URI: https://updates.wpbeaches.com/litewebp
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * License: GPL-2.0-or-later
 * Text Domain: litewebp
 */
if (!defined('ABSPATH')) { exit; }

final class LiteWebP {
    const MAX_SOURCE_BYTES = 134217728; // 128 MiB.
    const MAX_IMAGE_CHUNKS = 4096;
    const LARGE_JPEG_MAX_PIXELS = 200000000;
    const LARGE_JPEG_DECODE_MAX_PIXELS = 32000000;
    const LARGE_JPEG_OUTPUT_MAX_PIXELS = 16000000;
    // Retain the original option key to preserve settings during the rename.
    const OPTION = 'litewebs_settings';
    const DISMISS_WARNING = 'litewebp_dismiss_engine_warning';
    public static function defaults() {
        return ['width'=>2560, 'height'=>2560, 'quality'=>82, 'jpeg'=>1, 'png'=>1, 'resize_webp'=>1, 'convert'=>1];
    }
    public static function settings() {
        return wp_parse_args(get_option(self::OPTION, []), self::defaults());
    }
    public static function init() {
        add_filter('wp_handle_upload', [__CLASS__, 'process'], 20, 2);
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_init', [__CLASS__, 'register']);
        add_action('admin_notices', [__CLASS__, 'engine_notice']);
        add_action('admin_post_' . self::DISMISS_WARNING, [__CLASS__, 'dismiss_engine_warning']);
        add_filter('plugin_action_links_' . plugin_basename(__FILE__), [__CLASS__, 'links']);
    }
    public static function links($links) {
        array_unshift($links, '<a href="' . esc_url(admin_url('options-general.php?page=litewebp')) . '">Settings</a>');
        return $links;
    }
    public static function sanitize($input) {
        $input = is_array($input) ? $input : [];
        $out = self::defaults();
        foreach (['width','height'] as $key) {
            $out[$key] = max(320, min(8192, absint($input[$key] ?? 2560)));
        }
        $out['quality'] = max(1, min(100, absint($input['quality'] ?? 82)));
        foreach (['jpeg','png','resize_webp','convert'] as $key) { $out[$key] = empty($input[$key]) ? 0 : 1; }
        return $out;
    }
    public static function register() {
        register_setting('litewebp', self::OPTION, ['type'=>'array','sanitize_callback'=>[__CLASS__, 'sanitize'],'default'=>self::defaults()]);
    }
    public static function menu() {
        add_options_page('LiteWebP', 'LiteWebP', 'manage_options', 'litewebp', [__CLASS__, 'page']);
    }
    /** Resolve the configured upload root and restrict all files to their original directory. */
    private static function upload_directory($source) {
        if (!is_string($source) || $source === '' || strpos($source, "\0") !== false || is_link($source)) { return false; }
        $uploads = wp_get_upload_dir();
        if (!empty($uploads['error']) || empty($uploads['basedir'])) { return false; }
        $base = realpath($uploads['basedir']);
        $dir = realpath(dirname($source));
        if ($base === false || $dir === false) { return false; }
        $base = rtrim(wp_normalize_path($base), '/');
        $dir_path = wp_normalize_path($dir);
        if ($base === '' || ($dir_path !== $base && strpos($dir_path, $base . '/') !== 0)) { return false; }
        return $dir;
    }
    /** A regular file at the expected path, not a symbolic link or hard-linked file. */
    private static function identity($file, $dir) {
        clearstatcache(true);
        if (is_link($file) || realpath(dirname($file)) !== $dir) { return false; }
        $resolved = realpath($file);
        if ($resolved === false || wp_normalize_path($resolved) !== wp_normalize_path($dir . DIRECTORY_SEPARATOR . basename($file))) { return false; }
        $st = @lstat($file);
        if (!$st || ($st['mode'] & 0170000) !== 0100000 || $st['nlink'] !== 1) { return false; }
        return ['dev'=>$st['dev'], 'ino'=>$st['ino']];
    }
    private static function same_file($file, $dir, $id) {
        return is_array($id) && self::identity($file, $dir) === $id;
    }
    /** Reserve the exact path exclusively; never clean up an unowned file. */
    private static function reserve($path, $dir) {
        clearstatcache(true);
        if (realpath(dirname($path)) !== $dir) { return false; }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Exclusive local file creation is required.
        $handle = @fopen($path, 'xb');
        if (!$handle) { return false; }
        $st = fstat($handle);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the reserved local stream.
        fclose($handle);
        $id = $st ? ['dev'=>$st['dev'], 'ino'=>$st['ino']] : false;
        return self::same_file($path, $dir, $id) ? $id : false;
    }
    private static function remove_owned($path, $dir, $id) {
        if (!self::same_file($path, $dir, $id)) { return false; }
        // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Exact validated file; no path-changing deletion filter.
        return @unlink($path);
    }
    /** Conservative allowance for a possible GD fallback; not a decoder sandbox. */
    private static function memory_ok($pixels, $settings) {
        $out = min($pixels, (float)$settings['width'] * $settings['height']);
        $estimate = 8 * ($pixels + $out) + 32 * 1024 * 1024;
        $limit = wp_convert_hr_to_bytes(ini_get('memory_limit'));
        $budget = $limit > 0 ? min($limit, 512 * 1024 * 1024) : 512 * 1024 * 1024;
        return memory_get_usage(true) + $estimate <= $budget;
    }
    private static function cap_imagick(&$limits) {
        if (!class_exists('Imagick')) { return; }
        foreach ([Imagick::RESOURCETYPE_MEMORY=>128*1024*1024,
                  Imagick::RESOURCETYPE_MAP=>256*1024*1024,
                  Imagick::RESOURCETYPE_DISK=>512*1024*1024] as $type=>$cap) {
            $old = Imagick::getResourceLimit($type);
            $limits[$type] = $old;
            if (!Imagick::setResourceLimit($type, min($old, $cap))) {
                throw new RuntimeException('Unable to set image resource limit');
            }
        }
    }
    public static function process($upload, $context = 'upload') {
        // Exclude sideloads/imports and any unsuccessful upload.
        if ($context !== 'upload' || !empty($upload['error']) || empty($upload['file']) || empty($upload['url'])) { return $upload; }
        $source = $upload['file'];
        $dir_real = self::upload_directory($source);
        if ($dir_real === false) { return $upload; }
        $source_id = self::identity($source, $dir_real);
        $source_size = $source_id ? @filesize($source) : false;
        if (!$source_id || !$source_size || $source_size > self::MAX_SOURCE_BYTES) { return $upload; }
        $mime = wp_get_image_mime($source);
        $s = self::settings();
        $allowed = ['image/jpeg'=>'jpeg','image/png'=>'png','image/webp'=>'resize_webp'];
        if (!isset($allowed[$mime]) || empty($s[$allowed[$mime]])) { return $upload; }
        // Animated PNG/WebP files must not be flattened. Inspect chunks without reading the entire file.
        if ($mime !== 'image/jpeg' && self::possibly_animated($source, $mime)) { return $upload; }
        $size = wp_getimagesize($source);
        if (!$size || empty($size[0]) || empty($size[1])) { return $upload; }
        $target = !empty($s['convert']) ? 'image/webp' : $mime;
        $needs_resize = $size[0] > $s['width'] || $size[1] > $s['height'];
        if (!$needs_resize && $target === $mime) { return $upload; }
        $pixels = (float)$size[0] * $size[1];
        $large = $pixels > 50000000;
        if ($large && ($mime !== 'image/jpeg' || !class_exists('Imagick') || $pixels > self::LARGE_JPEG_MAX_PIXELS)) {
            self::log('Skipped oversized image: ' . ($mime !== 'image/jpeg' ? 'format is not JPEG' : (!class_exists('Imagick') ? 'Imagick PHP extension unavailable' : '200 MP source limit exceeded')) . '.', $size);
            return $upload;
        }
        if (!$large && !self::memory_ok($pixels, $s)) {
            self::log('Skipped image: conservative decoder memory budget exceeded.', $size);
            return $upload;
        }
        $dir = dirname($source);
        $tmp = null;
        $tmp_id = false;
        $destination = null;
        $destination_id = false;
        $limits = [];
        $stage = 'prepare conversion';
        $success = false;
        try {
            $ext = $target === 'image/webp' ? 'webp' : ($target === 'image/png' ? 'png' : 'jpg');
            $candidate = $dir . '/.litewebp-' . wp_generate_uuid4() . '.' . $ext;
            $tmp_id = self::reserve($candidate, $dir_real);
            if (!$tmp_id) { return $upload; }
            $tmp = $candidate;
            $stage = 'set image resource safeguards';
            self::cap_imagick($limits);
            if (!self::same_file($source, $dir_real, $source_id)) { return $upload; }
            if ($large) {
                $stage = 'reduced-resolution JPEG conversion';
                self::large_jpeg($source, $tmp, $target, $s, $size);
            } else {
                $stage = 'open image editor';
                $editor = wp_get_image_editor($source, ['mime_type'=>$mime,'methods'=>['save','resize']]);
                if (is_wp_error($editor)) { return $upload; }
                $stage = 'apply orientation';
                // Apply camera orientation before calculating the final dimensions.
                if (method_exists($editor, 'maybe_exif_rotate')) {
                    $rotated = $editor->maybe_exif_rotate();
                    if (is_wp_error($rotated)) { return $upload; }
                }
                $dimensions = $editor->get_size();
                if ($dimensions['width'] > $s['width'] || $dimensions['height'] > $s['height']) {
                    $stage = 'resize image';
                    $result = $editor->resize($s['width'], $s['height'], false);
                    if (is_wp_error($result)) { return $upload; }
                }
                $stage = 'set quality';
                $quality = $editor->set_quality($s['quality']);
                if (is_wp_error($quality)) { return $upload; }
                $stage = 'save image';
                $saved = $editor->save($tmp, $target);
                unset($editor);
                if (is_wp_error($saved) || empty($saved['path']) || $saved['path'] !== $tmp || !is_file($tmp)) { return $upload; }
            }
            $stage = 'validate output';
            if (!self::same_file($tmp, $dir_real, $tmp_id)) { return $upload; }
            $check = wp_getimagesize($tmp);
            if (!$check || wp_get_image_mime($tmp) !== $target || !filesize($tmp) || $check[0] > $s['width'] || $check[1] > $s['height']) { return $upload; }
            // Verify the saved file can actually be decoded by WordPress.
            $verify = wp_get_image_editor($tmp);
            if (is_wp_error($verify)) { return $upload; }
            unset($verify);
            $stage = 'replace original';
            if (!self::same_file($source, $dir_real, $source_id) || !self::same_file($tmp, $dir_real, $tmp_id)) { return $upload; }
            $mode = fileperms($source);
            if ($mode !== false) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Preserve read/write bits on the owned output only.
                @chmod($tmp, $mode & 0666);
            }
            if ($target === $mime) {
                // Atomic replacement: on failure the source remains untouched.
                // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Same-directory atomic replacement of validated files.
                if (!@rename($tmp, $source)) { return $upload; }
                $tmp = null;
                $success = true;
                return $upload;
            }
            $name = pathinfo(wp_basename($source), PATHINFO_FILENAME) . '.' . $ext;
            $name = wp_unique_filename($dir, $name);
            if ($name !== wp_basename($name) || strpos($name, '\\') !== false) { return $upload; }
            $candidate = $dir . '/' . $name;
            $destination_id = self::reserve($candidate, $dir_real);
            if (!$destination_id) { return $upload; }
            $destination = $candidate;
            if (!self::same_file($destination, $dir_real, $destination_id) || !self::same_file($tmp, $dir_real, $tmp_id)) { return $upload; }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename -- Replace our exclusive destination reservation atomically.
            if (!@rename($tmp, $destination)) { return $upload; }
            $destination_id = $tmp_id;
            $tmp = null;
            if (!self::same_file($destination, $dir_real, $destination_id)) { return $upload; }
            // Construct the final upload result before deleting the original.
            $url = substr($upload['url'], 0, strrpos($upload['url'], '/') + 1) . rawurlencode($name);
            $result = array_merge($upload, ['file'=>$destination,'url'=>$url,'type'=>$target]);
            if (!self::remove_owned($source, $dir_real, $source_id)) { return $upload; }
            $destination = null;
            $success = true;
            return $result;
        } catch (Throwable $e) {
            $stage .= ' (' . get_class($e) . ')';
            return $upload;
        } finally {
            if (!$success) { self::log('Conversion skipped or failed: ' . $stage . '. Original retained.', $size); }
            elseif ($large) { self::log('Oversized JPEG processed successfully.', $size); }
            if ($tmp) { self::remove_owned($tmp, $dir_real, $tmp_id); }
            if ($destination) { self::remove_owned($destination, $dir_real, $destination_id); }
            foreach ($limits as $type=>$old) {
                try { Imagick::setResourceLimit($type, $old); }
                catch (Throwable $e) { self::log('Unable to restore image resource limit.', $size); }
            }
        }
    }
    private static function log($message, $size) {
        if (!defined('WP_DEBUG') || !WP_DEBUG) { return; }
        // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Opt-in debugging, without filenames or raw exceptions.
        error_log(sprintf('[LiteWebP] %s %d x %d px', $message, $size[0], $size[1]));
    }
    private static function large_jpeg($source, $tmp, $target, $s, $size) {
        // The hint must be set before readImage(), not after full JPEG decoding.
        // Use a square hint to accommodate EXIF rotations and asymmetric settings.
        $bound = max($s['width'], $s['height']);
        if ($bound > 4096) { throw new RuntimeException('Oversized JPEG output bound exceeds 4096 px'); }
        $image = new Imagick();
        try {
            if (!Imagick::queryFormats($target === 'image/webp' ? 'WEBP' : 'JPEG')) {
                throw new RuntimeException('Output format unavailable');
            }
            if (!$image->setOption('jpeg:size', $bound . 'x' . $bound) || !$image->readImage($source)) {
                throw new RuntimeException('Reduced JPEG decode failed');
            }
            $w = $image->getImageWidth();
            $h = $image->getImageHeight();
            if ($image->getNumberImages() !== 1 || !$w || !$h || (float)$w*$h > self::LARGE_JPEG_DECODE_MAX_PIXELS ||
                (float)$w*$h >= (float)$size[0]*$size[1]) {
                throw new RuntimeException('Reduced JPEG decode exceeded safeguard');
            }
            // Orient the reduced image before calculating the final fit.
            $orientation = $image->getImageOrientation();
            switch ($orientation) {
                case Imagick::ORIENTATION_TOPRIGHT: $image->flopImage(); break;
                case Imagick::ORIENTATION_BOTTOMRIGHT: $image->rotateImage('none', 180); break;
                case Imagick::ORIENTATION_BOTTOMLEFT: $image->flipImage(); break;
                case Imagick::ORIENTATION_LEFTTOP: $image->transposeImage(); break;
                case Imagick::ORIENTATION_RIGHTTOP: $image->rotateImage('none', 90); break;
                case Imagick::ORIENTATION_RIGHTBOTTOM: $image->transverseImage(); break;
                case Imagick::ORIENTATION_LEFTBOTTOM: $image->rotateImage('none', -90); break;
            }
            $image->setImageOrientation(Imagick::ORIENTATION_TOPLEFT);
            $image->setImagePage(0, 0, 0, 0);
            $w = $image->getImageWidth();
            $h = $image->getImageHeight();
            // Do not upscale a decoder result if the hint returned too few pixels.
            $sw = $size[0]; $sh = $size[1];
            if (in_array($orientation, [5,6,7,8], true)) { $sw = $size[1]; $sh = $size[0]; }
            $scale = min(1, $s['width']/$sw, $s['height']/$sh);
            $out_w = max(1, (int)floor($sw*$scale));
            $out_h = max(1, (int)floor($sh*$scale));
            if ($w < $out_w || $h < $out_h) { throw new RuntimeException('Reduced decode too small for requested dimensions'); }
            if ((float)$out_w*$out_h > self::LARGE_JPEG_OUTPUT_MAX_PIXELS) {
                throw new RuntimeException('Output pixel limit exceeded');
            }
            if (($w !== $out_w || $h !== $out_h) && !$image->resizeImage($out_w, $out_h, Imagick::FILTER_LANCZOS, 1)) {
                throw new RuntimeException('Resize failed');
            }
            // Convert CMYK JPEGs to RGB for WebP; preserve RGB ICC profiles where possible.
            if ($image->getImageColorspace() === Imagick::COLORSPACE_CMYK) {
                if (!$image->transformImageColorspace(Imagick::COLORSPACE_SRGB)) {
                    throw new RuntimeException('Color conversion failed');
                }
                if ($image->getImageProfiles('icc', false)) { $image->removeImageProfile('icc'); }
            }
            // Remove stale EXIF orientation and camera metadata; retain color profile.
            foreach (['exif', 'xmp', 'iptc'] as $profile) {
                if ($image->getImageProfiles($profile, false)) { $image->removeImageProfile($profile); }
            }
            if (!$image->setImageFormat($target === 'image/webp' ? 'WEBP' : 'JPEG') ||
                !$image->setImageCompressionQuality($s['quality']) || !$image->writeImage($tmp)) {
                throw new RuntimeException('Image save failed');
            }
        } finally {
            $image->clear();
        }
    }
    private static function possibly_animated($file, $mime) {
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Read bounded binary chunks, not the entire image.
        $fp = @fopen($file, 'rb');
        if (!$fp) { return true; }
        try {
            $length = filesize($file);
            $offset = $mime === 'image/png' ? 8 : 12;
            $chunks = 0;
            while ($offset + 8 <= $length && $chunks++ < self::MAX_IMAGE_CHUNKS) {
                if (fseek($fp, $offset) !== 0) { return true; }
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Bounded binary header read.
                $head = fread($fp, 8);
                if (strlen($head) !== 8) { return true; }
                if ($mime === 'image/png') {
                    $n = unpack('N', substr($head, 0, 4))[1];
                    $type = substr($head, 4, 4);
                    if ($type === 'acTL') { return true; }
                    if ($type === 'IDAT' || $type === 'IEND') { return false; }
                    $offset += 12 + $n;
                } else {
                    $type = substr($head, 0, 4);
                    $n = unpack('V', substr($head, 4, 4))[1];
                    if ($type === 'ANIM' || $type === 'ANMF') { return true; }
                    if ($type === 'VP8X') {
                        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Read a single flag byte.
                        $flag = fread($fp, 1);
                        if (strlen($flag) !== 1 || (ord($flag) & 2)) { return true; }
                    }
                    if ($type === 'VP8 ' || $type === 'VP8L') { return false; }
                    $offset += 8 + $n + ($n % 2);
                }
            }
            return true;
        } finally {
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Close the binary stream.
            fclose($fp);
        }
    }
    public static function dismiss_engine_warning() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('You do not have permission to dismiss this notice.', 'litewebp'), '', ['response' => 403]);
        }

        check_admin_referer(self::DISMISS_WARNING);
        update_user_option(get_current_user_id(), self::DISMISS_WARNING, 1);

        $settings_url = admin_url('options-general.php?page=litewebp');
        wp_safe_redirect(wp_get_referer() ?: $settings_url);
        exit;
    }

    public static function engine_notice() {
        if (!current_user_can('manage_options')) { return; }
        require_once ABSPATH . WPINC . '/class-wp-image-editor.php';
        require_once ABSPATH . WPINC . '/class-wp-image-editor-imagick.php';
        require_once ABSPATH . WPINC . '/class-wp-image-editor-gd.php';
        $imagick = WP_Image_Editor_Imagick::test() && WP_Image_Editor_Imagick::supports_mime_type('image/webp');
        $gd = WP_Image_Editor_GD::test() && WP_Image_Editor_GD::supports_mime_type('image/webp');
        if ($imagick && $gd) { return; }
        $severity = 'warning';
        if (!$imagick && !$gd) {
            $severity = 'error';
            $message = 'Neither Imagick nor GD has usable WebP support. WebP conversion is unavailable through the standard image editors. Enable a PHP image extension with WebP support.';
        } elseif (!$imagick) {
            $message = 'Imagick with WebP support is unavailable. GD can handle standard image uploads, but oversized JPEGs above 50 megapixels cannot be converted to WebP using the reduced-resolution Imagick method.';
        } else {
            $message = 'GD with WebP support is unavailable. Imagick can still process images, but the GD fallback is unavailable.';
        }
        $dismiss_link = '';
        if ($severity === 'warning') {
            if (get_user_option(self::DISMISS_WARNING)) { return; }

            $dismiss_url = wp_nonce_url(
                add_query_arg('action', self::DISMISS_WARNING, admin_url('admin-post.php')),
                self::DISMISS_WARNING
            );
            $dismiss_link = ' <a href="' . esc_url($dismiss_url) . '">' . esc_html__('Dismiss this warning', 'litewebp') . '</a>';
        }

        printf(
            '<div class="notice notice-%s"><p><strong>LiteWebP:</strong> %s <a href="%s">System information</a>%s</p></div>',
            esc_attr($severity),
            esc_html($message),
            esc_url(admin_url('options-general.php?page=litewebp')),
            $dismiss_link
        );
    }
    public static function page() {
        if (!current_user_can('manage_options')) { return; }
        $s = self::settings();
        require_once ABSPATH . WPINC . '/class-wp-image-editor.php';
        require_once ABSPATH . WPINC . '/class-wp-image-editor-imagick.php';
        require_once ABSPATH . WPINC . '/class-wp-image-editor-gd.php';
        $imagick = WP_Image_Editor_Imagick::test() && WP_Image_Editor_Imagick::supports_mime_type('image/webp');
        $gd = WP_Image_Editor_GD::test() && WP_Image_Editor_GD::supports_mime_type('image/webp');
        ?>
        <div class="wrap"><h1>LiteWebP</h1>
        <p>Resize and convert new image uploads before WordPress creates thumbnails. Existing media is never modified.</p>
        <form action="options.php" method="post">
        <?php settings_fields('litewebp'); ?>
        <h2>Image settings</h2><table class="form-table" role="presentation">
        <?php foreach (['width'=>'Maximum width','height'=>'Maximum height','quality'=>'WebP / JPEG quality'] as $key=>$label): ?>
        <tr><th scope="row"><label for="lw-<?php echo esc_attr($key); ?>"><?php echo esc_html($label); ?></label></th><td><input class="small-text" type="number" id="lw-<?php echo esc_attr($key); ?>" name="litewebs_settings[<?php echo esc_attr($key); ?>]" value="<?php echo esc_attr($s[$key]); ?>" min="<?php echo $key==='quality'?1:320; ?>" max="<?php echo $key==='quality'?100:8192; ?>" required> <?php echo $key==='quality'?'%':'px'; ?></td></tr>
        <?php endforeach; ?>
        <?php foreach (['convert'=>'Convert selected formats to WebP','jpeg'=>'Process JPEG uploads','png'=>'Process PNG uploads','resize_webp'=>'Resize oversized WebP uploads'] as $key=>$label): ?>
        <tr><th scope="row"><?php echo esc_html($label); ?></th><td><label><input type="checkbox" name="litewebs_settings[<?php echo esc_attr($key); ?>]" value="1" <?php checked($s[$key],1); ?>> Enabled</label></td></tr>
        <?php endforeach; ?>
        </table><p>Successful conversions replace the uploaded original. Failed conversions keep the original. Animated images, GIF, SVG, PDFs and sideloaded files are skipped. Images above 50 megapixels are skipped except eligible JPEGs, which use reduced-resolution Imagick decoding (up to 200 MP source, 4096 px configured maximum). If processing fails, WordPress handles the original. Files over 128 MiB, images exceeding the decoder memory budget and unsafe file paths are skipped. Conversion diagnostics are written to the PHP error log when WP_DEBUG is enabled.</p>
        <?php submit_button(); ?></form>
        <hr><h2>System information</h2><table class="widefat striped" style="max-width:650px"><tbody>
        <tr><td>PHP version</td><td><?php echo esc_html(PHP_VERSION); ?></td></tr>
        <tr><td>Imagick PHP extension</td><td><?php echo class_exists('Imagick')?'Available':'Unavailable'; ?></td></tr>
        <tr><td>Imagick WebP support</td><td><?php echo $imagick?'Available':'Unavailable'; ?></td></tr>
        <tr><td>GD WebP support</td><td><?php echo $gd?'Available':'Unavailable'; ?></td></tr>
        <tr><td>WordPress WebP support</td><td><?php echo wp_image_editor_supports(['mime_type'=>'image/webp'])?'Available':'Unavailable'; ?></td></tr>
        <tr><td>PHP memory limit</td><td><?php echo esc_html(ini_get('memory_limit')); ?></td></tr>
        </tbody></table><p>LiteWebP <?php echo esc_html(LiteWebP_Updates::VERSION); ?></p></div>
        <?php
    }
}
LiteWebP::init();

/**
 * Native WordPress update integration for the official public GitHub repository.
 * No credentials, background auto-installation or site data sent.
 */
final class LiteWebP_Updates {
    const VERSION = '0.1.8';
    const SLUG = 'litewebp';
    const REPO = 'https://github.com/neilgee/litewebp';
    const CACHE = 'litewebp_github_release_v1';

    public static function init() {
        add_filter('update_plugins_updates.wpbeaches.com', array(__CLASS__, 'check'), 10, 4);
        add_filter('plugins_api', array(__CLASS__, 'details'), 10, 3);
        add_filter('upgrader_source_selection', array(__CLASS__, 'preserve_update_directory'), 10, 4);
    }

    /**
     * WordPress chooses the destination from the extracted directory name.
     * Preserve the installed basename (including legacy GitHub ZIP folders)
     * before the upgrader removes the old plugin or installs the new files.
     */
    public static function preserve_update_directory($source, $remote_source, $upgrader, $hook_extra) {
        if (is_wp_error($source) || !($upgrader instanceof Plugin_Upgrader) ||
            ($hook_extra['type'] ?? '') !== 'plugin' ||
            ($hook_extra['action'] ?? '') !== 'update' ||
            ($hook_extra['plugin'] ?? '') !== plugin_basename(__FILE__)) {
            return $source;
        }

        $folder = dirname(plugin_basename(__FILE__));
        // Only handle a normal single-directory plugin installation.
        if (!preg_match('/^[a-zA-Z0-9_-][a-zA-Z0-9_.-]*$/D', $folder)) {
            return new WP_Error('litewebp_update_directory', 'LiteWebP could not safely identify its installation directory.');
        }

        global $wp_filesystem;
        $source_path = untrailingslashit($source);
        $working_path = untrailingslashit($remote_source);
        // Only move the extracted plugin folder inside this upgrade's working directory.
        if (wp_normalize_path(dirname($source_path)) !== wp_normalize_path($working_path) ||
            !$wp_filesystem->is_file(trailingslashit($source_path) . 'litewebp.php')) {
            return new WP_Error('litewebp_update_package', 'LiteWebP update package has an unexpected directory structure.');
        }
        if (wp_basename($source_path) === $folder) {
            return $source;
        }

        $target = trailingslashit($working_path) . $folder;
        if ($wp_filesystem->exists($target) ||
            !$wp_filesystem->move($source_path, $target, false) ||
            !$wp_filesystem->is_file(trailingslashit($target) . 'litewebp.php')) {
            return new WP_Error('litewebp_update_directory', 'LiteWebP could not preserve its installation directory. The update was stopped.');
        }
        return trailingslashit($target);
    }

    public static function check($update, $plugin_data, $plugin_file, $locales) {
        if ($plugin_file !== plugin_basename(__FILE__)) { return $update; }
        $installed = isset($plugin_data['Version']) ? (string) $plugin_data['Version'] : self::VERSION;
        $release = self::release();
        if (!$release || !version_compare($release['version'], $installed, '>')) { return false; }
        return array(
            'id' => self::REPO,
            'slug' => self::SLUG,
            'version' => $release['version'],
            'url' => self::REPO . '/releases/tag/v' . $release['version'],
            'package' => $release['package'],
            'requires' => '6.2',
            'requires_php' => '7.4',
        );
    }


    public static function details($result, $action, $args) {
        if ('plugin_information' !== $action || !is_object($args) || ($args->slug ?? '') !== self::SLUG) {
            return $result;
        }
        $release = self::release();
        $version = $release ? $release['version'] : self::VERSION;
        $url = self::REPO . '/releases/tag/v' . $version;
        $notes = $release && isset($release['notes']) ? $release['notes'] : '';
        $changelog = $notes !== '' ? '<p>' . nl2br(esc_html($notes)) . '</p>' : '';
        $changelog .= '<p><a href="' . esc_url($url) . '" target="_blank" rel="noopener noreferrer">View release on GitHub</a></p>';
        return (object) array(
            'name' => 'LiteWebP',
            'slug' => self::SLUG,
            'version' => $version,
            'author' => '<a href="https://wpbeaches.com">Neil Gowran</a>',
            'homepage' => self::REPO,
            'requires' => '6.2',
            'requires_php' => '7.4',
            'download_link' => $release ? $release['package'] : '',
            'sections' => array(
                'description' => 'Resize and convert new image uploads to WebP before WordPress generates thumbnails.',
                'changelog' => $changelog,
            ),
        );
    }

    private static function release() {
        $cached = get_site_transient(self::CACHE);
        if (is_array($cached)) { return $cached ?: false; }

        $response = wp_safe_remote_get('https://api.github.com/repos/neilgee/litewebp/releases/latest', array(
            'timeout' => 5,
            'redirection' => 0,
            'sslverify' => true,
            'limit_response_size' => 262144,
            'user-agent' => 'litewebp/' . self::VERSION,
            'headers' => array('Accept' => 'application/vnd.github+json'),
        ));
        // Cache failures briefly, not for the full successful-check interval.
        if (is_wp_error($response) || 200 !== wp_remote_retrieve_response_code($response)) {
            set_site_transient(self::CACHE, array(), 30 * MINUTE_IN_SECONDS);
            return false;
        }
        $data = json_decode(wp_remote_retrieve_body($response), true);
        if (!is_array($data) || !empty($data['draft']) || !empty($data['prerelease']) ||
            !isset($data['tag_name']) || !is_string($data['tag_name']) ||
            !preg_match('/^v([0-9]+\.[0-9]+\.[0-9]+)$/D', $data['tag_name'], $matches) ||
            empty($data['assets']) || !is_array($data['assets'])) {
            set_site_transient(self::CACHE, array(), 30 * MINUTE_IN_SECONDS);
            return false;
        }
        $package = self::REPO . '/releases/download/' . $data['tag_name'] . '/' . self::SLUG . '.zip';
        foreach ($data['assets'] as $asset) {
            if (is_array($asset) && ($asset['name'] ?? '') === self::SLUG . '.zip' &&
                ($asset['state'] ?? '') === 'uploaded' &&
                ($asset['browser_download_url'] ?? '') === $package) {
                $notes = isset($data['body']) && is_string($data['body']) ? substr($data['body'], 0, 16000) : '';
                $result = array('version' => $matches[1], 'package' => $package, 'notes' => $notes);
                set_site_transient(self::CACHE, $result, 12 * HOUR_IN_SECONDS);
                return $result;
            }
        }
        set_site_transient(self::CACHE, array(), 30 * MINUTE_IN_SECONDS);
        return false;
    }
}
LiteWebP_Updates::init();
