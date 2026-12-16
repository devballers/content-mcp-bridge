<?php
namespace ContentMcpBridge\Integrations;

use ContentMcpBridge\Settings;

/**
 * Opens Yoast SEO's own read abilities to the AI Content Editor role.
 *
 * Yoast gates reading behind capabilities that also allow writing:
 * wpseo_manage_options (the score abilities) opens all Yoast settings, and
 * wpseo_edit_advanced_metadata (get-post-seo-data) opens update-post-seo-data.
 * Instead of granting either, the role gets a capability of our own that is
 * accepted by the read abilities listed here and nothing else.
 *
 * Users who pass Yoast's own check are unaffected.
 */
class Yoast {
    public const CAPABILITY = 'content_mcp_bridge_read_yoast_seo';

    private const POST_DATA_ABILITY = 'yoast-seo/get-post-seo-data';

    /** These report on the most recently modified posts of type "post" only. */
    private const SCORE_ABILITIES = [
        'yoast-seo/get-seo-scores',
        'yoast-seo/get-readability-scores',
        'yoast-seo/get-inclusive-language-scores',
    ];

    public function __construct() {
        add_filter('wp_register_ability_args', [$this, 'openReadAbility'], 10, 2);
    }

    public static function isEnabled(): bool {
        return defined('WPSEO_VERSION');
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    public function openReadAbility($args, $name) {
        $isPostData = $name === self::POST_DATA_ABILITY;

        if (!$isPostData && !in_array($name, self::SCORE_ABILITIES, true)) {
            return $args;
        }

        $yoastPermission = $args['permission_callback'] ?? null;

        if (!is_callable($yoastPermission)) {
            return $args;
        }

        $args['permission_callback'] = static function ($input = null) use ($yoastPermission, $isPostData) {
            $allowed = $yoastPermission($input);

            if ($allowed === true || !self::canRead()) {
                return $allowed;
            }

            return $isPostData || (Settings::isPostTypeAllowed('post') && current_user_can('edit_others_posts'));
        };

        $execute = $args['execute_callback'] ?? null;

        if ($isPostData && is_callable($execute)) {
            $args['execute_callback'] = static function ($input = null) use ($execute, $yoastPermission) {
                $result = $execute($input);

                if (!is_array($result) || $yoastPermission($input) === true) {
                    return $result;
                }

                return self::onlyEnabledPostTypes($result);
            };
        }

        return $args;
    }

    private static function canRead(): bool {
        return !empty(Settings::get()['integrations']['yoast']) && current_user_can(self::CAPABILITY);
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
