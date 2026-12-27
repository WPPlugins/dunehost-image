<?php
if (!defined('ABSPATH')) exit;

/** Encoder boundary shared by every Dune conversion path. */
final class Dune_Image_Encoding {
    /** Require an installed Imagick AVIF coder, not only WordPress/GD support. */
    public static function avif_encoder_available() {
        if (!class_exists('Imagick') || !is_callable(array('Imagick', 'queryFormats'))) return false;
        try {
            $formats = Imagick::queryFormats('AVIF');
        } catch (Throwable $error) {
            return false;
        }
        return is_array($formats) && in_array('AVIF', array_map('strtoupper', $formats), true);
    }

    /**
     * Reject decompression bombs before any Imagick/GD decode.
     *
     * Header-only checks: file size, sniffed MIME (must be JPEG/PNG and agree
     * with the parsed header), pixel dimensions and total pixel count.
     * getimagesize()/wp_get_image_mime() parse headers; neither decodes pixels.
     * Caps are filterable for sites with a genuine large-format workflow:
     * dune_image_max_source_bytes, dune_image_max_source_dimension,
     * dune_image_max_source_pixels. Returns true or WP_Error.
     */
    public static function preflight($source) {
        if (!is_string($source) || $source === '' || is_link($source) || !is_file($source)) {
            return new WP_Error('dunehost_image_source_unreadable', 'Image source is not a readable file; original preserved.');
        }
        $max_bytes = (int) apply_filters('dune_image_max_source_bytes', 32 * 1024 * 1024);
        $max_dimension = (int) apply_filters('dune_image_max_source_dimension', 10000);
        $max_pixels = (int) apply_filters('dune_image_max_source_pixels', 50000000);
        clearstatcache(true, $source);
        $bytes = filesize($source);
        if ($bytes === false || $bytes <= 0) {
            return new WP_Error('dunehost_image_source_unreadable', 'Image source is empty or unreadable; original preserved.');
        }
        if ($max_bytes > 0 && $bytes > $max_bytes) {
            return new WP_Error('dunehost_image_source_too_large', 'Image file exceeds the maximum size for safe decoding; original preserved.');
        }
        $info = @getimagesize($source);
        if (!is_array($info) || empty($info[0]) || empty($info[1]) || empty($info['mime'])) {
            return new WP_Error('dunehost_image_source_not_image', 'Image header could not be verified; original preserved.');
        }
        $mime = $info['mime'];
        if (!in_array($mime, array('image/jpeg', 'image/png'), true)) {
            return new WP_Error('dunehost_image_source_unsupported', 'Only JPEG and PNG sources are decoded; original preserved.');
        }
        // Sniffed MIME must agree with the parsed header (polyglot/mismatch guard).
        if (function_exists('wp_get_image_mime') && wp_get_image_mime($source) !== $mime) {
            return new WP_Error('dunehost_image_source_mime_mismatch', 'Image type could not be verified; original preserved.');
        }
        $width = (int) $info[0];
        $height = (int) $info[1];
        if ($max_dimension > 0 && ($width > $max_dimension || $height > $max_dimension)) {
            return new WP_Error('dunehost_image_source_dimensions', 'Image dimensions exceed the maximum for safe decoding; original preserved.');
        }
        if ($max_pixels > 0 && $width > intdiv($max_pixels, max(1, $height))) {
            return new WP_Error('dunehost_image_source_pixels', 'Image pixel count exceeds the maximum for safe decoding; original preserved.');
        }
        // Animated PNGs decode frame-by-frame; a small file can expand hugely.
        if ($mime === 'image/png' && self::png_is_animated($source)) {
            return new WP_Error('dunehost_image_source_animated', 'Animated PNG sources are not decoded; original preserved.');
        }
        return true;
    }

    /** True if an acTL chunk appears before the first IDAT (APNG spec order). */
    private static function png_is_animated($source) {
        // Bounded header-only reads; fail closed if we cannot inspect the file.
        $signature = file_get_contents($source, false, null, 0, 8); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Bounded binary header parsing of a local image file.
        if ($signature !== "\x89PNG\r\n\x1a\n") return true;
        $offset = 8;
        // Bound the scan: acTL must precede IDAT, normally within a few KB.
        for ($i = 0; $i < 64; $i++) {
            $header = file_get_contents($source, false, null, $offset, 8); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Bounded binary header parsing of a local image file.
            if (!is_string($header) || strlen($header) < 8) return true;
            $length = unpack('N', substr($header, 0, 4))[1];
            $type = substr($header, 4, 4);
            if ($type === 'acTL') return true;
            if ($type === 'IDAT' || $type === 'IEND') return false;
            if ($length > 16 * 1024 * 1024) return true;
            $offset += 8 + $length + 4;
        }
        return true;
    }

    public static function editor($source, $target) {
        $preflight = self::preflight($source);
        if (is_wp_error($preflight)) return $preflight;
        $editor = wp_get_image_editor($source);
        if (is_wp_error($editor)) return $editor;
        // Advertised GD AVIF support is not proof the encoder can safely run.
        // Check the selected driver, not merely the presence of Imagick.
        if ($target === 'image/avif' &&
            (!($editor instanceof WP_Image_Editor_Imagick) || !self::avif_encoder_available())) {
            return new WP_Error('dunehost_image_avif_driver', 'The selected editor cannot encode AVIF; trying WebP.');
        }
        return $editor;
    }

    public static function save($editor, $destination, $target) {
        try {
            $saved = $editor->save($destination, $target);
        } catch (Throwable $error) {
            $saved = new WP_Error('dunehost_image_encoder_failure', 'Image encoding failed.');
        }
        clearstatcache(true, $destination);
        if (!is_wp_error($saved) && is_array($saved)
            && !empty($saved['path']) && $saved['path'] === $destination
            && !is_link($destination) && is_file($destination)
            && filesize($destination) > 0
            && isset($saved['mime-type']) && $saved['mime-type'] === $target
            && function_exists('wp_get_image_mime') && wp_get_image_mime($destination) === $target) {
            return $saved;
        }
        // Only the caller's fresh UUID candidate is ours to remove. Never follow
        // or delete a different path supplied by an editor result.
        if (!is_link($destination) && is_file($destination)) wp_delete_file($destination);
        return new WP_Error('dunehost_image_encoder_output', 'Encoder produced no usable candidate; original preserved.');
    }
}
