<?php
namespace ContentMcpBridge\Integrations;

use ContentMcpBridge\Abilities\PostGuard;
use ContentMcpBridge\Abilities\Taxonomies;
use ContentMcpBridge\AuditLog;
use ContentMcpBridge\Settings;
use WP_Error;
use WP_Term;

/**
 * Opens Yoast SEO's own post and term abilities to the AI Content Editor role.
 *
 * Yoast gates reading behind capabilities that also allow writing:
 * wpseo_manage_options (the score abilities) opens all Yoast settings, and
 * wpseo_edit_advanced_metadata (get-…-seo-data) opens update-…-seo-data.
 * Instead of granting either, the role gets capabilities of our own, one for
 * reading and one for writing, accepted by the abilities listed here only.
 *
 * Users who pass Yoast's own check are unaffected.
 */
class Yoast {
    public const CAPABILITY = 'content_mcp_bridge_read_yoast_seo';
    public const WRITE_CAPABILITY = 'content_mcp_bridge_edit_yoast_seo';

    private const POST_DATA_ABILITY = 'yoast-seo/get-post-seo-data';
    private const TERM_DATA_ABILITY = 'yoast-seo/get-term-seo-data';

    /** Ability name => resolver that returns the input with a checked ID, or a WP_Error. */
    private const UPDATE_ABILITIES = [
        'yoast-seo/update-post-seo-data' => 'resolvePostInput',
        'yoast-seo/update-term-seo-data' => 'resolveTermInput',
    ];

    /** These report on the most recently modified posts of type "post" only. */
    private const SCORE_ABILITIES = [
        'yoast-seo/get-seo-scores',
        'yoast-seo/get-readability-scores',
        'yoast-seo/get-inclusive-language-scores',
    ];

    public function __construct() {
        add_filter('wp_register_ability_args', [$this, 'openAbility'], 10, 2);
    }

    public static function isEnabled(): bool {
        return defined('WPSEO_VERSION');
    }

    public static function isPremium(): bool {
        return defined('WPSEO_PREMIUM_VERSION') || defined('WPSEO_PREMIUM_FILE');
    }

    public static function isReadEnabled(): bool {
        $integrations = Settings::get()['integrations'];

        return !empty($integrations['yoast']) || !empty($integrations['yoast_write']);
    }

    public static function isWriteEnabled(): bool {
        $settings = Settings::get();

        return !$settings['read_only'] && !empty($settings['integrations']['yoast_write']);
    }

    public static function canRead(): bool {
        return self::isReadEnabled() && current_user_can(self::CAPABILITY);
    }

    public static function canWrite(): bool {
        return self::isWriteEnabled() && current_user_can(self::WRITE_CAPABILITY);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function openAbility($args, $name) {
        if (isset(self::UPDATE_ABILITIES[$name])) {
            return self::openUpdate($args, $name);
        }

        $isData = in_array($name, [self::POST_DATA_ABILITY, self::TERM_DATA_ABILITY], true);

        if (!$isData && !in_array($name, self::SCORE_ABILITIES, true)) {
            return $args;
        }

        $yoastPermission = $args['permission_callback'] ?? null;

        if (!is_callable($yoastPermission)) {
            return $args;
        }

        $args['permission_callback'] = static function ($input = null) use ($yoastPermission, $isData) {
            $allowed = $yoastPermission($input);

            if ($allowed === true || !self::canRead()) {
                return $allowed;
            }

            return $isData || (Settings::isPostTypeAllowed('post') && current_user_can('edit_others_posts'));
        };

        $execute = $args['execute_callback'] ?? null;

        if ($isData && is_callable($execute)) {
            $args['execute_callback'] = static function ($input = null) use ($execute, $yoastPermission, $name) {
                $result = $execute($input);

                if (!is_array($result) || $yoastPermission($input) === true) {
                    return $result;
                }

                return $name === self::TERM_DATA_ABILITY
                    ? self::onlyEnabledTaxonomy($result)
                    : self::onlyEnabledPostTypes($result);
            };
        }

        return $args;
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private static function openUpdate(array $args, string $name): array {
        $yoastPermission = $args['permission_callback'] ?? null;
        $execute         = $args['execute_callback'] ?? null;

        if (!is_callable($yoastPermission) || !is_callable($execute)) {
            return $args;
        }

        $args['permission_callback'] = static function ($input = null) use ($yoastPermission) {
            $allowed = $yoastPermission($input);

            return $allowed === true || !self::canWrite() ? $allowed : true;
        };

        $guarded = AuditLog::wrap($name, static function (array $input) use ($execute, $name) {
            $input = self::{self::UPDATE_ABILITIES[$name]}($input);

            return is_wp_error($input) ? $input : $execute($input);
        });

        $args['execute_callback'] = static function ($input = null) use ($execute, $guarded, $yoastPermission) {
            return $yoastPermission($input) === true ? $execute($input) : $guarded((array)$input);
        };

        return $args;
    }

    /**
     * A permalink is resolved to an ID here, so the post that is checked is
     * certain to be the one Yoast then updates.
     *
     * @return array<string, mixed>|WP_Error
     */
    private static function resolvePostInput(array $input) {
        $postId = (int)(    $input['post_id'] ?? 0    );

        if (!$postId && !empty($input['permalink'])) {
            $postId = url_to_postid($input['permalink']);

            if (!$postId) {
                return new WP_Error('post_not_found', 'No post was found for this permalink. Pass post_id instead.');
            }
        }

        $post = PostGuard::resolve($postId);

        if (is_wp_error($post)) {
            return $post;
        }

        unset($input['permalink']);
        $input['post_id'] = $postId;

        return $input;
    }

    /**
     * @return array<string, mixed>|WP_Error
     */
    private static function resolveTermInput(array $input) {
        // WordPress can't look a term up by URL, so there'd be no telling
        // which term Yoast is about to update.
        if (empty($input['term_id'])) {
            return new WP_Error('invalid_parameter', 'Pass term_id; updating a term by permalink is not supported here.');
        }

        $term = self::resolveTerm((int)$input['term_id']);

        if (is_wp_error($term)) {
            return $term;
        }

        unset($input['permalink']);

        return $input;
    }

    /**
     * A term the user may edit, of a taxonomy attached to an enabled post type.
     *
     * @return WP_Term|WP_Error
     */
    public static function resolveTerm(int $termId) {
        // Not get_term(), which WPML redirects to the current language.
        $term = $termId ? WP_Term::get_instance($termId) : false;

        if (!$term || is_wp_error($term)) {
            return new WP_Error('term_not_found', "Term {$termId} was not found.");
        }

        $taxonomy = Taxonomies::resolve($term->taxonomy);

        if (is_wp_error($taxonomy)) {
            return $taxonomy;
        }

        if (!current_user_can('edit_term', $termId)) {
            return new WP_Error('permission_denied', 'You do not have permission to edit this term.');
        }

        return $term;
    }

    /**
     * @param string $type "post" or "term".
     * @param string $key  Yoast's field name without its prefix, e.g. focuskw.
     */
    public static function getMeta(string $type, int $objectId, string $key): string {
        if ($type === 'post') {
            return (string)get_post_meta($objectId, '_yoast_wpseo_'.$key, true);
        }

        return (string)(    self::termMeta($objectId)['wpseo_'.$key] ?? ''    );
    }

    /**
     * @param string $type "post" or "term".
     * @param array<string, string> $values Keyed like getMeta(); an empty value clears the field.
     */
    public static function setMeta(string $type, int $objectId, array $values): void {
        if ($type === 'post') {
            foreach ($values as $key => $value) {
                if ($value === '') {
                    delete_post_meta($objectId, '_yoast_wpseo_'.$key);
                } else {
                    // update_post_meta() unslashes, which would corrupt JSON.
                    update_post_meta($objectId, '_yoast_wpseo_'.$key, wp_slash($value));
                }
            }

            return;
        }

        $meta = self::termMeta($objectId);

        foreach ($values as $key => $value) {
            // Yoast decodes these two without checking for an empty string.
            $meta['wpseo_'.$key] = $value === '' && in_array($key, ['focuskeywords', 'keywordsynonyms'], true) ? '[]' : $value;
        }

        // Replaces everything stored for the term, hence the merge above.
        \WPSEO_Taxonomy_Meta::set_values($objectId, WP_Term::get_instance($objectId)->taxonomy, $meta);

        self::rebuildTermIndexable($objectId);
    }

    /**
     * @return array<string, string>
     */
    private static function termMeta(int $termId): array {
        // Passed as an object: given an ID, Yoast looks the term up through
        // get_term_by(), which WPML redirects to the current language.
        $term = WP_Term::get_instance($termId);

        return (array)\WPSEO_Taxonomy_Meta::get_term_meta($term, $term->taxonomy);
    }

    /**
     * Yoast serves the site from its own "indexable" copy, which follows
     * post meta by itself but not term meta.
     */
    private static function rebuildTermIndexable(int $termId): void {
        $watcher = \Yoast\WP\SEO\Integrations\Watchers\Indexable_Term_Watcher::class;

        if (function_exists('YoastSEO') && class_exists($watcher)) {
            YoastSEO()->classes->get($watcher)->build_indexable($termId);
        }
    }

    /**
     * @param array<string, mixed> $term
     * @return array<string, mixed>|WP_Error
     */
    private static function onlyEnabledTaxonomy(array $term) {
        $taxonomy = Taxonomies::resolve((string)(    $term['taxonomy'] ?? ''    ));

        return is_wp_error($taxonomy) ? $taxonomy : $term;
    }

    /**
     * Yoast itself already drops posts the user can't edit; this adds the
     * plugin's own post type setting on top.
     *
     * @param array<int, array<string, mixed>> $posts
     * @return array<int, array<string, mixed>>
     */
    private static function onlyEnabledPostTypes(array $posts): array {
        return array_values(array_filter($posts, static function ($post): bool {
            $postType = is_array($post) ? get_post_type((int)(    $post['post_id'] ?? 0    )) : false;

            return $postType && Settings::isPostTypeAllowed($postType);
        }));
    }
}
