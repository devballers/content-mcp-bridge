<?php
namespace ContentMcpBridge\Integrations;

use ContentMcpBridge\Abilities\PostGuard;
use ContentMcpBridge\AuditLog;
use ContentMcpBridge\Settings;
use WP_Error;

/**
 * Opens Yoast SEO's own post abilities to the AI Content Editor role.
 *
 * Yoast gates reading behind capabilities that also allow writing:
 * wpseo_manage_options (the score abilities) opens all Yoast settings, and
 * wpseo_edit_advanced_metadata (get-post-seo-data) opens update-post-seo-data.
 * Instead of granting either, the role gets capabilities of our own, one for
 * reading and one for writing, accepted by the abilities listed here only.
 *
 * Users who pass Yoast's own check are unaffected.
 */
class Yoast {
    public const CAPABILITY = 'content_mcp_bridge_read_yoast_seo';
    public const WRITE_CAPABILITY = 'content_mcp_bridge_edit_yoast_seo';

    private const POST_DATA_ABILITY = 'yoast-seo/get-post-seo-data';
    private const UPDATE_ABILITY = 'yoast-seo/update-post-seo-data';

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
        if ($name === self::UPDATE_ABILITY) {
            return self::openUpdate($args);
        }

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

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private static function openUpdate(array $args): array {
        $yoastPermission = $args['permission_callback'] ?? null;
        $execute         = $args['execute_callback'] ?? null;

        if (!is_callable($yoastPermission) || !is_callable($execute)) {
            return $args;
        }

        $args['permission_callback'] = static function ($input = null) use ($yoastPermission) {
            $allowed = $yoastPermission($input);

            return $allowed === true || !self::canWrite() ? $allowed : true;
        };

        $guarded = AuditLog::wrap(self::UPDATE_ABILITY, static function (array $input) use ($execute) {
            // Resolved to an ID here, so the post that is checked is
            // certain to be the one Yoast then updates.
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

            return $execute($input);
        });

        $args['execute_callback'] = static function ($input = null) use ($execute, $guarded, $yoastPermission) {
            return $yoastPermission($input) === true ? $execute($input) : $guarded((array)$input);
        };

        return $args;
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
