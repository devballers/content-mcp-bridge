<?php
namespace ContentMcpBridge\Abilities;

use WP_Error;

/**
 * Reads and writes the Elementor element tree of one post. Shared by the
 * text abilities (Elementor) and the block abilities (ElementorLayout) so
 * both store the tree the same way and drop the same caches afterwards.
 */
class ElementorTree {
    public const META_KEY = '_elementor_data';

    private const CSS_META_KEY = '_elementor_css';

    private const ELEMENT_CACHE_META_KEY = '_elementor_element_cache';

    /**
     * Elementor stores the tree as a JSON string inside meta. Reading it
     * with get_post_meta() rather than Elementor's own document API keeps
     * this working when the page is edited outside the Elementor editor.
     *
     * @return array<int, mixed>|WP_Error
     */
    public static function read(int $postId) {
        $raw = get_post_meta($postId, self::META_KEY, true);

        if (!is_string($raw) || trim($raw) === '') {
            return new WP_Error('not_elementor', "Post {$postId} has no Elementor content.");
        }

        $tree = json_decode($raw, true);

        if (!is_array($tree)) {
            return new WP_Error('invalid_elementor_data', "The Elementor data on post {$postId} is not valid JSON and was left untouched.");
        }

        return $tree;
    }

    /**
     * Re-encodes with the same flags Elementor itself uses. Unescaped
     * slashes and unicode matter: re-encoding them differently would
     * rewrite every string in the tree, turning a one-word edit into a
     * whole-page diff.
     *
     * @param array<int, mixed> $tree
     * @return true|WP_Error
     */
    public static function write(int $postId, array $tree) {
        $json = wp_json_encode($tree, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if (!is_string($json)) {
            return new WP_Error('encode_failed', 'Could not re-encode the Elementor data; the post was left untouched.');
        }

        // update_post_meta() runs the value through stripslashes, which
        // would corrupt escaped sequences inside the JSON, so the slashes
        // are added back first — the same round-trip Elementor performs.
        update_post_meta($postId, self::META_KEY, wp_slash($json));

        return true;
    }

    /**
     * Drops the generated CSS and the cached element markup so the next
     * page view rebuilds both from the new tree. Without this the edit is
     * stored but the page keeps rendering what it rendered before.
     */
    public static function flush(int $postId): void {
        delete_post_meta($postId, self::CSS_META_KEY);
        delete_post_meta($postId, self::ELEMENT_CACHE_META_KEY);

        if (class_exists('\Elementor\Plugin')) {
            $plugin = \Elementor\Plugin::$instance;

            if (isset($plugin->files_manager)) {
                $plugin->files_manager->clear_cache();
            }
        }
    }
}
