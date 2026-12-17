<?php
namespace ContentMcpBridge;

/**
 * A dedicated "AI Content Editor" role, kept in sync with exactly the
 * capabilities the currently-enabled post types and integrations need —
 * nothing more, nothing left over from a setting that was later turned off.
 *
 * Recomputed on activation, immediately after settings are saved, and on
 * admin_init as a safety net (e.g. after another plugin registers a new
 * custom post type on the same site).
 */
class Role {
    public const SLUG = 'ai_content_editor';
    public const LABEL = 'AI Content Editor';

    public function __construct() {
        add_action('admin_init', [self::class, 'sync']);
        // The first save ever adds the option instead of updating it.
        add_action('add_option_'.Settings::OPTION_KEY, [self::class, 'sync']);
        add_action('update_option_'.Settings::OPTION_KEY, [self::class, 'sync']);
    }

    public static function onActivate(): void {
        self::ensureRoleExists();
        self::sync();
    }

    private static function ensureRoleExists(): void {
        if (!get_role(self::SLUG)) {
            add_role(self::SLUG, self::LABEL, ['read' => true]);
        }
    }

    public static function sync(): void {
        self::ensureRoleExists();

        $role = get_role(self::SLUG);

        if (!$role) {
            return;
        }

        $needed = self::neededCapabilities();

        foreach (array_keys($role->capabilities) as $cap) {
            if ($cap !== 'read' && !in_array($cap, $needed, true)) {
                $role->remove_cap($cap);
            }
        }

        foreach ($needed as $cap) {
            if (!$role->has_cap($cap)) {
                $role->add_cap($cap);
            }
        }
    }

    /**
     * @return string[]
     */
    private static function neededCapabilities(): array {
        $settings = Settings::get();

        // Media abilities always operate on attachments regardless of the
        // enabled_post_types setting, so their capabilities are unconditional.
        $caps = array_merge(
            ['read', 'edit_posts', 'upload_files'],
            self::postTypeCapabilities('attachment')
        );

        foreach ($settings['enabled_post_types'] as $postType) {
            $caps = array_merge($caps, self::postTypeCapabilities($postType));
        }

        $caps = array_merge($caps, self::taxonomyCapabilities($settings['enabled_post_types']));

        // A capability of our own rather than edit_theme_options, which
        // would also open the Customizer, widgets and theme settings.
        if (!empty($settings['integrations']['menus'])) {
            $caps[] = Abilities\Navigation::CAPABILITY;
        }

        if (!empty($settings['integrations']['rank_math'])) {
            $caps[] = 'rank_math_onpage_general';
        }

        if (!empty($settings['integrations']['rank_math_redirections'])) {
            $caps[] = 'rank_math_redirections';
        }

        // A capability of our own rather than Yoast's, which would also open
        // its settings, and writing where only reading was enabled.
        if (Integrations\Yoast::isReadEnabled()) {
            $caps[] = Integrations\Yoast::CAPABILITY;
        }

        if (Integrations\Yoast::isWriteEnabled()) {
            $caps[] = Integrations\Yoast::WRITE_CAPABILITY;
        }

        if (!empty($settings['integrations']['gravity_forms'])) {
            $caps[] = 'gravityforms_view_entries';
            $caps[] = 'gravityforms_edit_forms';
            $caps[] = 'gravityforms_create_form';
        }

        if (!empty($settings['integrations']['wpml_string_translation'])) {
            $caps[] = 'wpml_manage_string_translation';
        }

        // Read-only: enough to see every customer's subscriptions and
        // orders, not to edit them.
        if (!empty($settings['integrations']['woocommerce_subscriptions'])) {
            $caps[] = 'read_private_shop_subscriptions';
            $caps[] = 'read_private_shop_orders';
        }

        $caps = array_merge($caps, self::thirdPartyCapabilities());

        return array_values(array_unique(array_filter($caps)));
    }

    /**
     * Capabilities needed to reach other plugins' own MCP abilities (a
     * separate "rank-math"/"wp-rocket"/"imagify" ability namespace, not
     * anything content-mcp-bridge registers itself). Each block is gated
     * on that specific plugin actually being active, so nothing phantom
     * gets granted for a plugin a given project doesn't use. These are
     * narrow, plugin-scoped capabilities — unlike manage_options, which
     * stays a deliberate, explicit, per-project decision (see Settings.php)
     * rather than something this method grants automatically.
     *
     * @return string[]
     */
    private static function thirdPartyCapabilities(): array {
        $caps = [];

        if (class_exists('RankMath')) {
            $caps = array_merge($caps, [
                'rank_math_site_analysis',
                'rank_math_link_builder',
                'rank_math_analytics',
                'rank_math_onpage_analysis',
            ]);
        }

        if (defined('WP_ROCKET_VERSION')) {
            $caps[] = 'rocket_manage_options';
        }

        if (defined('IMAGIFY_VERSION')) {
            $caps[] = 'imagify_optimize_files';
        }

        return $caps;
    }

    /**
     * Pulls every capability string mapped by the taxonomies attached to
     * the enabled post types (manage_terms/manage_categories, edit_terms,
     * delete_terms, assign_terms — including custom ones like
     * manage_product_terms), matching the gate the taxonomy abilities
     * apply: enabling a post type exposes its taxonomies, nothing else.
     *
     * @param string[] $enabledPostTypes
     * @return string[]
     */
    private static function taxonomyCapabilities(array $enabledPostTypes): array {
        $caps = [];

        foreach (get_taxonomies([], 'objects') as $taxonomy) {
            if (!array_intersect($enabledPostTypes, (array)$taxonomy->object_type)) { // phpcs:ignore Zend.NamingConventions.ValidVariableName
                continue;
            }

            $caps = array_merge($caps, array_map('strval', (array)$taxonomy->cap));
        }

        return array_values(array_unique($caps));
    }

    /**
     * Pulls every capability string a post type's registration maps to
     * (edit_posts, edit_others_posts, publish_posts, delete_posts, ...),
     * so custom post types with their own capability_type are handled the
     * same way as built-in ones — no hardcoded capability names needed.
     *
     * @return string[]
     */
    private static function postTypeCapabilities(string $postType): array {
        $object = get_post_type_object($postType);

        if (!$object) {
            return [];
        }

        return array_values(array_unique(array_map('strval', (array)$object->cap)));
    }
}
