<?php
namespace ContentMcpBridge\Abilities;

use ContentMcpBridge\AuditLog;
use ContentMcpBridge\Integrations\Multilingual;
use ContentMcpBridge\Integrations\Wpml;
use WP_Error;
use WP_Term;

/**
 * Navigation menus: list and read them, create a menu, add, edit, move and
 * remove its items, and assign a menu to a theme location.
 *
 * WordPress gates all of this behind edit_theme_options, which also opens
 * the Customizer, widgets and theme settings. The abilities check a
 * capability of their own instead, granted to the AI Content Editor role
 * only while the integration is enabled, so the role gets menus and
 * nothing else.
 *
 * Deleting a whole menu is left to wp-admin on purpose.
 *
 * On a WPML site every menu belongs to one language and WPML rewrites
 * term lookups to the current language's version, so each menu is read
 * and written inside its own language (see inLanguage()).
 */
class Navigation implements AbilityGroup {
    public const CAPABILITY = 'content_mcp_bridge_manage_menus';

    private const ITEM_TYPES = [
        'post'   => 'post_type',
        'term'   => 'taxonomy',
        'custom' => 'custom',
    ];

    public function registerReadOnly(): void {
        $this->register(
            'list-menus',
            'List navigation menus',
            'Lists the site\'s navigation menus (ID, name, item count, language on a WPML site, the theme locations each is shown in) and the menu locations the theme offers.',
            [],
            [],
            [$this, 'listMenus'],
            true
        );

        $this->register(
            'get-menu',
            'Get navigation menu',
            'Returns one navigation menu with all its items in display order. Each item has its ID, label, what it links to (type post, term or custom, plus object, object_id and url), its parent_id (0 = top level) and its position among its siblings.',
            [
                'menu' => [
                    'type'        => 'string',
                    'description' => 'Menu ID, slug or name, from list-menus.',
                ],
            ],
            ['menu'],
            [$this, 'getMenu'],
            true
        );
    }

    public function registerWrite(): void {
        $this->register(
            'create-menu',
            'Create navigation menu',
            'Creates a new, empty navigation menu. It is not shown anywhere until it is assigned to a theme location with set-menu-location (or used by a widget or block).',
            [
                'name'     => [
                    'type'        => 'string',
                    'description' => 'Menu name. Must not already be in use.',
                ],
                'language' => [
                    'type'        => 'string',
                    'description' => 'WPML sites only: language code of the new menu. Defaults to the site\'s default language. To translate an existing menu use translate-menu instead.',
                ],
            ],
            ['name'],
            [$this, 'createMenu']
        );

        $this->register(
            'add-menu-item',
            'Add menu item',
            'Adds an item to a navigation menu: a link to a published post or page (type post), to a taxonomy term (type term) or to any URL (type custom). Placed last among its siblings unless position is given. Calling it twice adds the item twice.',
            [
                'menu'      => [
                    'type'        => 'string',
                    'description' => 'Menu ID, slug or name, from list-menus.',
                ],
                'type'      => [
                    'type'        => 'string',
                    'enum'        => array_keys(self::ITEM_TYPES),
                    'description' => 'What the item links to.',
                ],
                'object_id' => [
                    'type'        => 'integer',
                    'description' => 'Post ID (type post) or term ID (type term). On a WPML site it must be the version in the menu\'s language.',
                ],
                'taxonomy'  => [
                    'type'        => 'string',
                    'description' => 'Taxonomy of the term, e.g. category. Required for type term.',
                ],
                'url'       => [
                    'type'        => 'string',
                    'description' => 'Link for type custom: a full http(s) URL, a path starting with /, an #anchor, or a mailto:/tel: link.',
                ],
                'title'     => [
                    'type'        => 'string',
                    'description' => 'Label shown in the menu. Required for type custom. For post and term items leave it out to follow the title of the page or term.',
                ],
                'parent_id' => [
                    'type'        => 'integer',
                    'description' => 'ID of the menu item (in the same menu) to nest this one under. 0 or omitted = top level.',
                ],
                'position'  => [
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'Place among the items sharing the same parent, 1 = first. Omit to add it last.',
                ],
                'new_tab'   => [
                    'type'        => 'boolean',
                    'description' => 'Open the link in a new tab. Default false.',
                ],
                'classes'   => [
                    'type'        => 'string',
                    'description' => 'Optional CSS classes for the item, space-separated.',
                ],
            ],
            ['menu', 'type'],
            [$this, 'addItem']
        );

        $this->register(
            'update-menu-item',
            'Update menu item',
            'Changes a navigation menu item: its label, the URL of a custom link, new_tab, CSS classes, and where it sits. Give parent_id to nest it under another item (0 = top level) and/or position to reorder it among its siblings; its sub-items move with it. Only the fields given are changed. To link the item to a different page or term, delete it and add a new one.',
            [
                'item_id'   => [
                    'type'        => 'integer',
                    'description' => 'ID of the menu item, from get-menu.',
                ],
                'title'     => [
                    'type'        => 'string',
                    'description' => 'New label. An empty string makes a post or term item follow the title of its page or term again.',
                ],
                'url'       => [
                    'type'        => 'string',
                    'description' => 'New link. Custom items only.',
                ],
                'parent_id' => [
                    'type'        => 'integer',
                    'description' => 'ID of the menu item to nest this one under, 0 for top level. Without position the item goes last under the new parent.',
                ],
                'position'  => [
                    'type'        => 'integer',
                    'minimum'     => 1,
                    'description' => 'New place among the items sharing the same parent, 1 = first.',
                ],
                'new_tab'   => ['type' => 'boolean'],
                'classes'   => [
                    'type'        => 'string',
                    'description' => 'CSS classes, space-separated. Replaces the existing ones.',
                ],
            ],
            ['item_id'],
            [$this, 'updateItem'],
            false,
            false,
            true
        );

        $this->register(
            'delete-menu-item',
            'Delete menu item',
            'Permanently removes one item from a navigation menu (menu items have no trash). Its sub-items are kept and move up to the deleted item\'s parent. The page, term or URL it linked to is not touched. Returns the deleted item so it can be added again.',
            [
                'item_id' => [
                    'type'        => 'integer',
                    'description' => 'ID of the menu item, from get-menu.',
                ],
            ],
            ['item_id'],
            [$this, 'deleteItem'],
            false,
            true
        );

        $this->register(
            'set-menu-location',
            'Assign menu to theme location',
            'Shows a navigation menu in one of the theme\'s menu locations (see list-menus for the locations), replacing whichever menu was there. Returns the previously assigned menu ID so the change can be reverted. On a WPML site assign the default-language menu; its translations follow automatically.',
            [
                'location' => [
                    'type'        => 'string',
                    'description' => 'Location slug from list-menus, e.g. primary.',
                ],
                'menu'     => [
                    'type'        => 'string',
                    'description' => 'Menu ID, slug or name.',
                ],
            ],
            ['location', 'menu'],
            [$this, 'setLocation'],
            false,
            false,
            true
        );
    }

    public function canManage(): bool {
        return current_user_can(self::CAPABILITY);
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function listMenus(array $input): array {
        $menus = [];

        foreach ($this->menuLanguages() as $language) {
            $found = $this->inLanguage($language, static function () {
                return wp_get_nav_menus();
            });

            foreach ((array)$found as $menu) {
                $menus[(int)$menu->term_id] = $menu; // phpcs:ignore Zend.NamingConventions.ValidVariableName
            }
        }

        $registered = get_registered_nav_menus();
        $assigned   = $this->assignedLocations();
        $locations  = [];

        foreach ($registered as $slug => $description) {
            $locations[] = [
                'location'    => (string)$slug,
                'description' => (string)$description,
                'menu_id'     => (int)(    $assigned[$slug] ?? 0    ),
            ];
        }

        return [
            'menus'     => array_values(array_map(function (WP_Term $menu) use ($assigned): array {
                return $this->formatMenu($menu, $assigned);
            }, $menus)),
            'locations' => $locations,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public function getMenu(array $input) {
        $resolved = $this->resolveMenu((string)(    $input['menu'] ?? ''    ));

        if (is_wp_error($resolved)) {
            return $resolved;
        }

        [$menu, $language] = $resolved;

        return $this->inLanguage($language, function () use ($menu): array {
            return [
                'menu'  => $this->formatMenu($menu, $this->assignedLocations()),
                'items' => $this->formatItems((int)$menu->term_id), // phpcs:ignore Zend.NamingConventions.ValidVariableName
            ];
        });
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public function createMenu(array $input) {
        $name = trim(sanitize_text_field((string)(    $input['name'] ?? ''    )));

        if ($name === '') {
            return new WP_Error('invalid_parameter', 'name is required.');
        }

        $language = '';

        if (Wpml::isEnabled()) {
            $language = (string)(    $input['language'] ?? ''    ) ?: Wpml::getDefaultLanguage();

            if (!array_key_exists($language, Wpml::getAllActiveLanguages())) {
                return new WP_Error('invalid_language', "Language '{$language}' is not active on this site.");
            }
        }

        return $this->inLanguage($language, function () use ($name, $language) {
            $menuId = wp_create_nav_menu($name);

            if (is_wp_error($menuId)) {
                return $menuId;
            }

            $menu = get_term((int)$menuId, 'nav_menu');

            if ($language) {
                do_action('wpml_set_element_language_details', [
                    'element_id'           => (int)$menu->term_taxonomy_id, // phpcs:ignore Zend.NamingConventions.ValidVariableName
                    'element_type'         => 'tax_nav_menu',
                    'trid'                 => apply_filters('wpml_element_trid', null, (int)$menu->term_taxonomy_id, 'tax_nav_menu') ?: false, // phpcs:ignore Zend.NamingConventions.ValidVariableName
                    'language_code'        => $language,
                    'source_language_code' => null,
                ]);
            }

            return $this->formatMenu($menu, []);
        });
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public function addItem(array $input) {
        $resolved = $this->resolveMenu((string)(    $input['menu'] ?? ''    ));

        if (is_wp_error($resolved)) {
            return $resolved;
        }

        [$menu, $language] = $resolved;
        $menuId            = (int)$menu->term_id; // phpcs:ignore Zend.NamingConventions.ValidVariableName

        return $this->inLanguage($language, function () use ($input, $menuId, $language) {
            $target = $this->resolveTarget($input, $language);

            if (is_wp_error($target)) {
                return $target;
            }

            $parentId = max(0, (int)(    $input['parent_id'] ?? 0    ));

            if ($parentId && !$this->itemIsInMenu($parentId, $menuId)) {
                return new WP_Error('invalid_parent', "parent_id {$parentId} is not an item of this menu.");
            }

            $itemId = wp_update_nav_menu_item($menuId, 0, $target + [
                'menu-item-title'     => sanitize_text_field((string)(    $input['title'] ?? ''    )),
                'menu-item-status'    => 'publish',
                'menu-item-parent-id' => $parentId,
                'menu-item-target'    => !empty($input['new_tab']) ? '_blank' : '',
                'menu-item-classes'   => sanitize_text_field((string)(    $input['classes'] ?? ''    )),
            ]);

            if (is_wp_error($itemId)) {
                return $itemId;
            }

            $itemId = (int)$itemId;

            $this->refreshItemCount($menuId);

            if ($language) {
                do_action('wpml_set_element_language_details', [
                    'element_id'           => $itemId,
                    'element_type'         => 'post_nav_menu_item',
                    'trid'                 => apply_filters('wpml_element_trid', null, $itemId, 'post_nav_menu_item') ?: false,
                    'language_code'        => $language,
                    'source_language_code' => null,
                ]);
            }

            $this->place($menuId, $itemId, $parentId, isset($input['position']) ? (int)$input['position'] : null);

            return [
                'menu_id' => $menuId,
                'item'    => $this->findFormattedItem($menuId, $itemId),
            ];
        });
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public function updateItem(array $input) { // phpcs:ignore Generic.Metrics.CyclomaticComplexity
        $resolved = $this->resolveItem((int)(    $input['item_id'] ?? 0    ));

        if (is_wp_error($resolved)) {
            return $resolved;
        }

        [$item, $menuId, $language] = $resolved;
        $itemId                     = (int)$item->ID;

        return $this->inLanguage($language, function () use ($input, $item, $itemId, $menuId) { // phpcs:ignore Generic.Metrics.CyclomaticComplexity
            // Raw stored values, not wp_setup_nav_menu_item()'s display
            // versions: wp_update_nav_menu_item() rewrites every field, so
            // whatever is passed back must be exactly what was saved.
            $type          = (string)get_post_meta($itemId, '_menu_item_type', true);
            $currentParent = (int)get_post_meta($itemId, '_menu_item_menu_item_parent', true);
            $url           = (string)get_post_meta($itemId, '_menu_item_url', true);
            $parentId      = $currentParent;

            if (array_key_exists('url', $input)) {
                if ($type !== 'custom') {
                    return new WP_Error('invalid_parameter', 'url can only be changed on custom link items. Delete this item and add a new one to link somewhere else.');
                }

                $url = $this->cleanUrl((string)$input['url']);

                if (is_wp_error($url)) {
                    return $url;
                }
            }

            if (array_key_exists('title', $input) && $type === 'custom' && trim((string)$input['title']) === '') {
                return new WP_Error('invalid_parameter', 'A custom link item needs a title.');
            }

            if (array_key_exists('parent_id', $input)) {
                $parentId = max(0, (int)$input['parent_id']);

                if ($parentId && !$this->itemIsInMenu($parentId, $menuId)) {
                    return new WP_Error('invalid_parent', "parent_id {$parentId} is not an item of this menu.");
                }

                if ($parentId && $this->isSelfOrDescendant($parentId, $itemId)) {
                    return new WP_Error('invalid_parent', 'An item cannot be nested under itself or one of its own sub-items.');
                }
            }

            $target = array_key_exists('new_tab', $input)
                ? (    !empty($input['new_tab']) ? '_blank' : ''    )
                : (string)get_post_meta($itemId, '_menu_item_target', true);

            $classes = array_key_exists('classes', $input)
                ? sanitize_text_field((string)$input['classes'])
                : implode(' ', array_filter((array)get_post_meta($itemId, '_menu_item_classes', true)));

            $saved = wp_update_nav_menu_item($menuId, $itemId, [
                'menu-item-object-id'   => (int)get_post_meta($itemId, '_menu_item_object_id', true),
                'menu-item-object'      => (string)get_post_meta($itemId, '_menu_item_object', true),
                'menu-item-type'        => $type,
                'menu-item-parent-id'   => $parentId,
                'menu-item-position'    => (int)$item->menu_order, // phpcs:ignore Zend.NamingConventions.ValidVariableName
                'menu-item-title'       => array_key_exists('title', $input) ? sanitize_text_field((string)$input['title']) : $item->post_title, // phpcs:ignore Zend.NamingConventions.ValidVariableName
                'menu-item-url'         => $url,
                'menu-item-description' => $item->post_content, // phpcs:ignore Zend.NamingConventions.ValidVariableName
                'menu-item-attr-title'  => $item->post_excerpt, // phpcs:ignore Zend.NamingConventions.ValidVariableName
                'menu-item-target'      => $target,
                'menu-item-classes'     => $classes,
                'menu-item-xfn'         => (string)get_post_meta($itemId, '_menu_item_xfn', true),
                'menu-item-status'      => $item->post_status, // phpcs:ignore Zend.NamingConventions.ValidVariableName
            ]);

            if (is_wp_error($saved)) {
                return $saved;
            }

            if (isset($input['position']) || $parentId !== $currentParent) {
                $this->place($menuId, $itemId, $parentId, isset($input['position']) ? (int)$input['position'] : null);
            }

            return [
                'menu_id' => $menuId,
                'item'    => $this->findFormattedItem($menuId, $itemId),
            ];
        });
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public function deleteItem(array $input) {
        $resolved = $this->resolveItem((int)(    $input['item_id'] ?? 0    ));

        if (is_wp_error($resolved)) {
            return $resolved;
        }

        [$item, $menuId, $language] = $resolved;
        $itemId                     = (int)$item->ID;

        return $this->inLanguage($language, function () use ($itemId, $menuId) {
            $deleted  = $this->findFormattedItem($menuId, $itemId);
            $parentId = (int)get_post_meta($itemId, '_menu_item_menu_item_parent', true);
            $moved    = [];

            foreach ($this->items($menuId) as $other) {
                if ((int)$other->menu_item_parent === $itemId) { // phpcs:ignore Zend.NamingConventions.ValidVariableName
                    update_post_meta((int)$other->ID, '_menu_item_menu_item_parent', (string)$parentId);
                    clean_post_cache((int)$other->ID);

                    $moved[] = (int)$other->ID;
                }
            }

            if (!wp_delete_post($itemId, true)) {
                return new WP_Error('item_not_deleted', "Menu item {$itemId} could not be deleted.");
            }

            $this->refreshItemCount($menuId);

            return [
                'menu_id'        => $menuId,
                'deleted'        => $deleted,
                'moved_children' => $moved,
            ];
        });
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public function setLocation(array $input) {
        $location   = (string)(    $input['location'] ?? ''    );
        $registered = get_registered_nav_menus();

        if (!isset($registered[$location])) {
            return new WP_Error(
                'invalid_location',
                $registered
                    ? "Location '{$location}' does not exist. Available: ".implode(', ', array_keys($registered)).'.'
                    : 'The active theme registers no menu locations.'
            );
        }

        if (Multilingual::isPolylang()) {
            return new WP_Error('not_supported', 'Polylang assigns menus to locations per language; do this in Appearance → Menus.');
        }

        $resolved = $this->resolveMenu((string)(    $input['menu'] ?? ''    ));

        if (is_wp_error($resolved)) {
            return $resolved;
        }

        [$menu, $language] = $resolved;
        $default           = Wpml::isEnabled() ? Wpml::getDefaultLanguage() : '';

        if ($language && $language !== $default) {
            return new WP_Error(
                'invalid_parameter',
                "Menu '{$menu->name}' is in '{$language}'. Assign the '{$default}' menu to the location; WPML shows its translations in the other languages."
            );
        }

        return $this->inLanguage($default, static function () use ($menu, $location): array {
            $assigned = get_nav_menu_locations();
            $previous = (int)(    $assigned[$location] ?? 0    );

            $assigned[$location] = (int)$menu->term_id; // phpcs:ignore Zend.NamingConventions.ValidVariableName
            set_theme_mod('nav_menu_locations', $assigned);

            return [
                'location'         => $location,
                'menu_id'          => (int)$menu->term_id, // phpcs:ignore Zend.NamingConventions.ValidVariableName
                'previous_menu_id' => $previous,
            ];
        });
    }

    /**
     * @param array<string, mixed>  $properties
     * @param string[]              $required
     */
    private function register(
        string $name,
        string $label,
        string $description,
        array $properties,
        array $required,
        callable $callback,
        bool $readonly = false,
        bool $destructive = false,
        bool $idempotent = false
    ): void {
        $id          = 'content-mcp-bridge/'.$name;
        $inputSchema = [
            'type'                 => 'object',
            // An empty PHP array would serialise as a JSON list.
            'properties'           => $properties ?: new \stdClass(),
            'additionalProperties' => false,
        ];

        if ($required) {
            $inputSchema['required'] = $required;
        }

        wp_register_ability($id, [
            'label'               => $label,
            'description'         => $description,
            'category'            => 'content-mcp-bridge',
            'input_schema'        => $inputSchema,
            'output_schema'       => ['type' => 'object'],
            'execute_callback'    => $readonly ? $callback : AuditLog::wrap($id, $callback),
            'permission_callback' => [$this, 'canManage'],
            'meta'                => [
                'annotations' => [
                    'readonly'    => $readonly,
                    'destructive' => $destructive,
                    'idempotent'  => $readonly || $idempotent,
                ],
                'mcp'         => [
                    'public' => true,
                    'type'   => 'tool',
                ],
            ],
        ]);
    }

    /**
     * Runs $callback with WPML switched to $language, so term lookups are
     * not rewritten to another language's version of the menu.
     *
     * @return mixed
     */
    private function inLanguage(string $language, callable $callback) {
        if ($language === '' || !Wpml::isEnabled()) {
            return $callback();
        }

        $previous = Wpml::getCurrentLanguage();

        Wpml::switchLanguage($language);

        try {
            return $callback();
        } finally {
            Wpml::switchLanguage($previous);
        }
    }

    /**
     * Languages a menu can be in: every active WPML language, or a single
     * '' where menus have no language (no WPML; Polylang ties menus to
     * languages through locations instead).
     *
     * @return string[]
     */
    private function menuLanguages(): array {
        return Wpml::isEnabled() ? array_map('strval', array_keys(Wpml::getAllActiveLanguages())) : [''];
    }

    private function menuLanguage(int $menuId): string {
        return Wpml::isEnabled() ? Translations::termLanguage($menuId, 'nav_menu') : '';
    }

    /**
     * @return array{0: WP_Term, 1: string}|WP_Error The menu and its language ('' when it has none).
     */
    private function resolveMenu(string $reference) {
        $reference = trim($reference);

        if ($reference === '') {
            return new WP_Error('invalid_parameter', 'menu is required.');
        }

        $languages = $this->menuLanguages();

        // An ID says which language it is in; a name or slug is looked up
        // in each language in turn.
        if (ctype_digit($reference) && $this->menuLanguage((int)$reference) !== '') {
            $languages = [$this->menuLanguage((int)$reference)];
        }

        foreach ($languages as $language) {
            $menu = $this->inLanguage($language, static function () use ($reference) {
                return wp_get_nav_menu_object($reference);
            });

            if ($menu instanceof WP_Term) {
                return [$menu, $this->menuLanguage((int)$menu->term_id)]; // phpcs:ignore Zend.NamingConventions.ValidVariableName
            }
        }

        return new WP_Error('menu_not_found', "Menu '{$reference}' was not found. Use list-menus to see the menus.");
    }

    /**
     * @return array{0: \WP_Post, 1: int, 2: string}|WP_Error The item, its menu ID and the menu's language.
     */
    private function resolveItem(int $itemId) {
        global $wpdb;

        if ($itemId < 1) {
            return new WP_Error('invalid_parameter', 'item_id is required.');
        }

        $item = get_post($itemId);

        if (!$item || $item->post_type !== 'nav_menu_item') { // phpcs:ignore Zend.NamingConventions.ValidVariableName
            return new WP_Error('item_not_found', "Menu item {$itemId} was not found. Use get-menu to see a menu's items.");
        }

        // Straight from the database: WPML filters term queries by language.
        $menuId = (int)$wpdb->get_var($wpdb->prepare(
            "SELECT tt.term_id FROM {$wpdb->term_relationships} tr
            INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
            WHERE tr.object_id = %d AND tt.taxonomy = 'nav_menu' LIMIT 1",
            $itemId
        ));

        if (!$menuId) {
            return new WP_Error('item_not_found', "Menu item {$itemId} does not belong to a menu.");
        }

        return [$item, $menuId, $this->menuLanguage($menuId)];
    }

    /**
     * Validates what a new item links to and returns the matching
     * wp_update_nav_menu_item() arguments.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    private function resolveTarget(array $input, string $language) {
        $type     = (string)(    $input['type'] ?? ''    );
        $objectId = (int)(    $input['object_id'] ?? 0    );

        if (!isset(self::ITEM_TYPES[$type])) {
            return new WP_Error('invalid_parameter', 'type must be post, term or custom.');
        }

        if ($type === 'custom') {
            if (trim((string)(    $input['title'] ?? ''    )) === '') {
                return new WP_Error('invalid_parameter', 'title is required for a custom link.');
            }

            $url = $this->cleanUrl((string)(    $input['url'] ?? ''    ));

            if (is_wp_error($url)) {
                return $url;
            }

            return [
                'menu-item-type' => 'custom',
                'menu-item-url'  => $url,
            ];
        }

        if ($objectId < 1) {
            return new WP_Error('invalid_parameter', "object_id is required for type {$type}.");
        }

        if ($type === 'post') {
            $post = PostGuard::resolve($objectId, 'read_post');

            if (is_wp_error($post)) {
                return $post;
            }

            if ($post->post_status !== 'publish') { // phpcs:ignore Zend.NamingConventions.ValidVariableName
                return new WP_Error('target_not_published', "Post {$objectId} is not published.");
            }

            $mismatch = $this->languageMismatch(
                $language,
                $language ? Multilingual::getPostLanguage($objectId, $post->post_type) : '', // phpcs:ignore Zend.NamingConventions.ValidVariableName
                $objectId,
                $post->post_type // phpcs:ignore Zend.NamingConventions.ValidVariableName
            );

            if ($mismatch) {
                return $mismatch;
            }

            return [
                'menu-item-type'      => 'post_type',
                'menu-item-object'    => $post->post_type, // phpcs:ignore Zend.NamingConventions.ValidVariableName
                'menu-item-object-id' => $objectId,
            ];
        }

        $taxonomy = Taxonomies::resolve((string)(    $input['taxonomy'] ?? ''    ));

        if (is_wp_error($taxonomy)) {
            return $taxonomy;
        }

        // Checked before get_term(): WPML would hand back the menu
        // language's version of the term instead of the one asked for.
        $mismatch = $this->languageMismatch(
            $language,
            $language ? Translations::termLanguage($objectId, $taxonomy->name) : '',
            $objectId,
            $taxonomy->name
        );

        if ($mismatch) {
            return $mismatch;
        }

        $term = get_term($objectId, $taxonomy->name);

        if (!$term || is_wp_error($term)) {
            return new WP_Error('term_not_found', "Term {$objectId} was not found in taxonomy '{$taxonomy->name}'.");
        }

        return [
            'menu-item-type'      => 'taxonomy',
            'menu-item-object'    => $taxonomy->name,
            'menu-item-object-id' => (int)$term->term_id, // phpcs:ignore Zend.NamingConventions.ValidVariableName
        ];
    }

    /**
     * A menu only links to content in its own language. Content without a
     * language (a post type or taxonomy WPML does not translate) is fine.
     */
    private function languageMismatch(string $menuLanguage, string $targetLanguage, int $objectId, string $objectType): ?WP_Error {
        if ($menuLanguage === '' || $targetLanguage === '' || $targetLanguage === $menuLanguage) {
            return null;
        }

        $translated = (int)apply_filters('wpml_object_id', $objectId, $objectType, false, $menuLanguage);
        $hint       = $translated && $translated !== $objectId
            ? "Use its '{$menuLanguage}' version, ID {$translated}."
            : "It has no '{$menuLanguage}' translation yet."
        ;

        return new WP_Error(
            'language_mismatch',
            "The menu is in '{$menuLanguage}' but {$objectType} {$objectId} is in '{$targetLanguage}'. {$hint}"
        );
    }

    /**
     * @return string|WP_Error
     */
    private function cleanUrl(string $url) {
        $url   = trim(wp_strip_all_tags($url, true));
        $clean = $url === '' ? '' : esc_url_raw($url, ['http', 'https', 'mailto', 'tel']);

        if ($clean === '') {
            return new WP_Error('invalid_parameter', 'url must be a full http(s) URL, a path starting with /, an #anchor, or a mailto:/tel: link.');
        }

        return $clean;
    }

    /**
     * Every item of a menu in display order, drafts included.
     *
     * @return object[]
     */
    private function items(int $menuId): array {
        return (array)(    wp_get_nav_menu_items($menuId, ['post_status' => 'any']) ?: []    );
    }

    /**
     * Recounts a menu's items right away. WordPress skips reading the items
     * of a menu whose stored count is 0, and the count lags behind while
     * term counting is deferred (bulk imports, some CLI and cron contexts),
     * which would make a menu look empty straight after its first item.
     */
    private function refreshItemCount(int $menuId): void {
        $menu = get_term($menuId, 'nav_menu');

        if ($menu instanceof WP_Term) {
            wp_update_term_count_now([(int)$menu->term_taxonomy_id], 'nav_menu'); // phpcs:ignore Zend.NamingConventions.ValidVariableName
        }
    }

    private function itemIsInMenu(int $itemId, int $menuId): bool {
        foreach ($this->items($menuId) as $item) {
            if ((int)$item->ID === $itemId) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether $candidateId is $itemId or sits somewhere below it.
     */
    private function isSelfOrDescendant(int $candidateId, int $itemId): bool {
        $seen = [];

        while ($candidateId && !isset($seen[$candidateId])) {
            if ($candidateId === $itemId) {
                return true;
            }

            $seen[$candidateId] = true;
            $candidateId        = (int)get_post_meta($candidateId, '_menu_item_menu_item_parent', true);
        }

        return false;
    }

    /**
     * Puts an item at a 1-based position among the children of $parentId
     * (null = last) and renumbers the whole menu depth-first, the order
     * WordPress itself stores: every item directly followed by its
     * sub-items. The item's parent must already be saved.
     */
    private function place(int $menuId, int $itemId, int $parentId, ?int $position): void {
        global $wpdb;

        $items    = $this->items($menuId);
        $current  = [];
        $children = [];

        foreach ($items as $item) {
            $current[(int)$item->ID] = (int)$item->menu_order; // phpcs:ignore Zend.NamingConventions.ValidVariableName
        }

        foreach ($items as $item) {
            if ((int)$item->ID === $itemId) {
                continue;
            }

            // An item whose parent is gone is shown at the top level.
            $parent              = (int)$item->menu_item_parent; // phpcs:ignore Zend.NamingConventions.ValidVariableName
            $parent              = isset($current[$parent]) ? $parent : 0;
            $children[$parent][] = (int)$item->ID;
        }

        $siblings = $children[$parentId] ?? [];
        $index    = $position === null ? count($siblings) : max(0, min(count($siblings), $position - 1));

        array_splice($siblings, $index, 0, [$itemId]);

        $children[$parentId] = $siblings;

        $ordered = [];
        $walk    = static function (int $parent) use (&$walk, &$ordered, $children): void {
            foreach ($children[$parent] ?? [] as $id) {
                $ordered[] = $id;
                $walk($id);
            }
        };

        $walk(0);

        foreach ($ordered as $index => $id) {
            if (    ($current[$id] ?? 0) === $index + 1    ) {
                continue;
            }

            $wpdb->update($wpdb->posts, ['menu_order' => $index + 1], ['ID' => $id]);
            clean_post_cache($id);
        }
    }

    /**
     * @return array<string, int> Location slug => menu ID, in the default language.
     */
    private function assignedLocations(): array {
        $assigned = $this->inLanguage(Wpml::isEnabled() ? Wpml::getDefaultLanguage() : '', static function () {
            return get_nav_menu_locations();
        });

        return array_map('intval', (array)$assigned);
    }

    /**
     * @param array<string, int> $assigned
     * @return array<string, mixed>
     */
    private function formatMenu(WP_Term $menu, array $assigned): array {
        $menuId   = (int)$menu->term_id; // phpcs:ignore Zend.NamingConventions.ValidVariableName
        $language = $this->menuLanguage($menuId);

        // A translated menu is shown wherever its default-language original is assigned.
        $sourceId = $language
            ? (int)apply_filters('wpml_object_id', $menuId, 'nav_menu', true, Wpml::getDefaultLanguage())
            : $menuId;

        $entry = [
            'id'         => $menuId,
            'name'       => $menu->name,
            'slug'       => $menu->slug,
            'item_count' => (int)$menu->count,
            'locations'  => array_map('strval', array_keys($assigned, $sourceId, true)),
        ];

        if ($language) {
            $entry['language'] = $language;
        }

        return $entry;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function formatItems(int $menuId): array {
        $formatted = [];
        $counters  = [];
        $ids       = [];
        $items     = $this->items($menuId);

        foreach ($items as $item) {
            $ids[(int)$item->ID] = true;
        }

        foreach ($items as $item) {
            $parent = (int)$item->menu_item_parent; // phpcs:ignore Zend.NamingConventions.ValidVariableName
            $shown  = isset($ids[$parent]) ? $parent : 0;

            $counters[$shown] = (    $counters[$shown] ?? 0    ) + 1;

            $entry = [
                'id'        => (int)$item->ID,
                'title'     => (string)$item->title,
                'type'      => (string)(    array_search($item->type, self::ITEM_TYPES, true) ?: $item->type    ),
                'object'    => (string)$item->object,
                'object_id' => $item->type === 'custom' ? 0 : (int)$item->object_id, // phpcs:ignore Zend.NamingConventions.ValidVariableName
                'url'       => (string)$item->url,
                'parent_id' => $parent,
                'position'  => $counters[$shown],
                'new_tab'   => $item->target === '_blank',
                'classes'   => implode(' ', array_filter((array)$item->classes)),
            ];

            if ($item->post_status !== 'publish') { // phpcs:ignore Zend.NamingConventions.ValidVariableName
                $entry['status'] = (string)$item->post_status; // phpcs:ignore Zend.NamingConventions.ValidVariableName
            }

            if (!empty($item->_invalid)) {
                $entry['broken'] = 'The page or term this item linked to no longer exists.';
            }

            $formatted[] = $entry;
        }

        return $formatted;
    }

    /**
     * @return array<string, mixed>
     */
    private function findFormattedItem(int $menuId, int $itemId): array {
        foreach ($this->formatItems($menuId) as $entry) {
            if ($entry['id'] === $itemId) {
                return $entry;
            }
        }

        return ['id' => $itemId];
    }
}
