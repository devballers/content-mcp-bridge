<?php
namespace ContentMcpBridge\Abilities;

use ContentMcpBridge\AuditLog;
use WP_Error;

/**
 * Booster for WooCommerce's per-product custom tabs. Booster has no API for
 * them, so this reads and writes the same post meta its product edit screen
 * does, with the same clean-up (wp_kses_post).
 */
class ProductTabs implements AbilityGroup {
    private const PREFIX = '_wcj_custom_product_tabs_';

    private const TOTAL_META = self::PREFIX.'local_total_number';

    private const MAX_TABS = 20;

    /** Field name => meta key part. Each key ends with "_local_{number}". */
    private const FIELDS = [
        'title'              => 'title',
        'key'                => 'key',
        'priority'           => 'priority',
        'content'            => 'content',
        'link'               => 'link',
        'open_in_new_window' => 'link_new_tab',
    ];

    public static function isAvailable(): bool {
        return function_exists('wc_get_product')
            && function_exists('wcj_get_option')
            && get_option('wcj_product_tabs_enabled') === 'yes'
            && get_option('wcj_custom_product_tabs_local_enabled', 'yes') === 'yes';
    }

    public function registerReadOnly(): void {
        wp_register_ability('content-mcp-bridge/get-product-tabs', [
            'label'               => 'Get product tabs',
            'description'         => 'Returns a product\'s own custom tabs from Booster for WooCommerce: title, key, priority, HTML content and link.',
            'category'            => 'content-mcp-bridge',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'product_id' => [
                        'type'        => 'integer',
                        'description' => 'ID of the product to read.',
                    ],
                ],
                'required'             => ['product_id'],
                'additionalProperties' => false,
            ],
            'output_schema'       => self::outputSchema(),
            'execute_callback'    => AuditLog::wrap('content-mcp-bridge/get-product-tabs', [$this, 'getProductTabs']),
            'permission_callback' => [Products::class, 'canEdit'],
            'meta'                => self::meta(true),
        ]);
    }

    public function registerWrite(): void {
        wp_register_ability('content-mcp-bridge/update-product-tabs', [
            'label'               => 'Update product tabs',
            'description'         => 'Adds or changes a product\'s own custom tabs in Booster for WooCommerce, e.g. a specification table. Tabs are identified by number, starting from 1; only the fields provided change and other tabs are untouched.',
            'category'            => 'content-mcp-bridge',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'product_id' => [
                        'type'        => 'integer',
                        'description' => 'ID of the product to update.',
                    ],
                    'tabs'       => [
                        'type'  => 'array',
                        'items' => [
                            'type'                 => 'object',
                            'properties'           => [
                                'number'             => [
                                    'type'        => 'integer',
                                    'minimum'     => 1,
                                    'maximum'     => self::MAX_TABS,
                                    'description' => 'Which tab: 1 is the first.',
                                ],
                                'title'              => [
                                    'type'        => 'string',
                                    'description' => 'Tab title. A tab without a title isn\'t shown.',
                                ],
                                'key'                => [
                                    'type'        => 'string',
                                    'description' => 'Tab key, unique on the product. Default local_{number}.',
                                ],
                                'priority'           => [
                                    'type'        => 'integer',
                                    'minimum'     => 1,
                                    'description' => 'Order among the product\'s tabs, lowest first. Default 50 for the first tab, 51 for the second, and so on.',
                                ],
                                'content'            => [
                                    'type'        => 'string',
                                    'description' => 'Tab content as HTML, tables included. Scripts, styles and forms are removed.',
                                ],
                                'link'               => [
                                    'type'        => 'string',
                                    'description' => 'URL the tab opens instead of showing content. Usually empty.',
                                ],
                                'open_in_new_window' => [
                                    'type'        => 'boolean',
                                    'description' => 'Whether the link opens in a new window. Default false.',
                                ],
                            ],
                            'required'             => ['number'],
                            'additionalProperties' => false,
                        ],
                    ],
                    'total_tabs' => [
                        'type'        => 'integer',
                        'minimum'     => 1,
                        'maximum'     => self::MAX_TABS,
                        'description' => 'Total number of custom tabs. Grows by itself when a higher tab number is written. Lowering it hides the last tabs but keeps their data.',
                    ],
                ],
                'required'             => ['product_id'],
                'additionalProperties' => false,
            ],
            'output_schema'       => self::outputSchema(),
            'execute_callback'    => AuditLog::wrap('content-mcp-bridge/update-product-tabs', [$this, 'updateProductTabs']),
            'permission_callback' => [Products::class, 'canEdit'],
            'meta'                => self::meta(false),
        ]);
    }

    public function getProductTabs(array $input) {
        $productId = self::resolve((int)(    $input['product_id'] ?? 0    ));

        return is_wp_error($productId) ? $productId : self::read($productId);
    }

    public function updateProductTabs(array $input) {
        $productId = self::resolve((int)(    $input['product_id'] ?? 0    ));

        if (is_wp_error($productId)) {
            return $productId;
        }

        $changes = $input['tabs'] ?? [];

        if (!$changes && !isset($input['total_tabs'])) {
            return new WP_Error('nothing_to_update', 'Provide tabs and/or total_tabs.');
        }

        $numbers = array_map('intval', array_column($changes, 'number'));

        if (count($numbers) !== count(array_unique($numbers))) {
            return new WP_Error('invalid_parameter', 'Each tab number can be given only once. Nothing was changed.');
        }

        $highest = $numbers ? max($numbers) : 0;
        $total   = (int)(    $input['total_tabs'] ?? max(self::total($productId), $highest)    );

        if ($total < $highest) {
            return new WP_Error('invalid_parameter', "total_tabs is {$total}, but tab {$highest} was given. Nothing was changed.");
        }

        // Booster's free version allows one; asked the way Booster asks.
        $limit = (int)apply_filters('booster_option', 1, self::MAX_TABS);

        if ($total > $limit && $total > self::total($productId)) {
            return new WP_Error('tab_limit', "This site's Booster version allows {$limit} custom tab(s) per product. Nothing was changed.");
        }

        $tabs = [];

        for ($number = 1; $number <= $total; $number++) {
            $tabs[$number] = self::readTab($productId, $number);
        }

        foreach ($changes as $change) {
            $number = (int)$change['number'];
            $tab    = self::clean($change) + $tabs[$number];

            if ($tab['key'] === '') {
                $tab['key'] = 'local_'.$number;
            }

            if ($tab['title'] === '' && ($tab['content'] !== '' || $tab['link'] !== '')) {
                return new WP_Error('invalid_parameter', "Tab {$number} needs a title, or Booster won't show it. Nothing was changed.");
            }

            $tabs[$number] = $tab;
        }

        $keys = array_column(array_filter($tabs, static fn (array $tab): bool => $tab['title'] !== ''), 'key');

        if (count($keys) !== count(array_unique($keys))) {
            return new WP_Error('invalid_parameter', 'Two tabs would have the same key, so only one would be shown. Nothing was changed.');
        }

        foreach ($numbers as $number) {
            foreach (self::FIELDS as $field => $part) {
                $value = $tabs[$number][$field];
                $value = is_bool($value) ? ($value ? 'yes' : 'no') : (string)$value;

                update_post_meta($productId, self::PREFIX.$part.'_local_'.$number, wp_slash($value));
            }
        }

        update_post_meta($productId, self::TOTAL_META, (string)$total);
        clean_post_cache($productId);

        return self::read($productId);
    }

    /**
     * On a WPML site Booster shows the default-language product's tabs on
     * every translation, so that is the product to work on.
     *
     * @return int|WP_Error
     */
    private static function resolve(int $productId) {
        $product = Products::resolveProduct($productId);

        if (is_wp_error($product) || !function_exists('wcj_maybe_get_product_id_wpml')) {
            return is_wp_error($product) ? $product : $productId;
        }

        $sourceId = (int)wcj_maybe_get_product_id_wpml($productId);

        if (!$sourceId || $sourceId === $productId) {
            return $productId;
        }

        $source = Products::resolveProduct($sourceId);

        return is_wp_error($source) ? $source : $sourceId;
    }

    private static function total(int $productId): int {
        $total = (int)get_post_meta($productId, self::TOTAL_META, true);

        return $total ?: max(1, (int)apply_filters('booster_option', 1, get_option('wcj_custom_product_tabs_local_total_number_default', 1)));
    }

    private static function read(int $productId): array {
        $total = self::total($productId);
        $tabs  = [];

        for ($number = 1; $number <= $total; $number++) {
            $tabs[] = ['number' => $number] + self::readTab($productId, $number);
        }

        return [
            'product_id' => $productId,
            'total_tabs' => $total,
            'tabs'       => $tabs,
        ];
    }

    /**
     * Empty key and priority are returned as the defaults Booster applies.
     */
    private static function readTab(int $productId, int $number): array {
        $stored = [];

        foreach (self::FIELDS as $field => $part) {
            $stored[$field] = (string)get_post_meta($productId, self::PREFIX.$part.'_local_'.$number, true);
        }

        $stored['key']                = $stored['key'] !== '' ? $stored['key'] : 'local_'.$number;
        $stored['priority']           = (int)$stored['priority'] ?: 49 + $number;
        $stored['open_in_new_window'] = $stored['open_in_new_window'] === 'yes';

        return $stored;
    }

    /**
     * @param array<string, mixed> $change
     * @return array<string, mixed> Only the fields that were given.
     */
    private static function clean(array $change): array {
        $clean = [];

        foreach (array_intersect_key($change, self::FIELDS) as $field => $value) {
            $clean[$field] = match ($field) {
                'content'            => wp_kses_post(self::withoutCode((string)$value)),
                'link'               => esc_url_raw(trim((string)$value)),
                'key'                => sanitize_key((string)$value),
                'priority'           => (int)$value,
                'open_in_new_window' => (bool)$value,
                default              => sanitize_text_field((string)$value),
            };
        }

        return $clean;
    }

    /**
     * wp_kses_post() removes only the tags and would leave the code as text.
     */
    private static function withoutCode(string $html): string {
        return (string)preg_replace('#<(script|style)\b[^>]*>.*?</\1\s*>#is', '', $html);
    }

    private static function outputSchema(): array {
        return [
            'type'       => 'object',
            'properties' => [
                'product_id' => [
                    'type'        => 'integer',
                    'description' => 'The product the tabs belong to. On a WPML site always the default-language version, whose tabs Booster shows on every translation.',
                ],
                'total_tabs' => ['type' => 'integer'],
                'tabs'       => [
                    'type'  => 'array',
                    'items' => [
                        'type'       => 'object',
                        'properties' => [
                            'number'             => ['type' => 'integer'],
                            'title'              => ['type' => 'string'],
                            'key'                => ['type' => 'string'],
                            'priority'           => ['type' => 'integer'],
                            'content'            => ['type' => 'string'],
                            'link'               => ['type' => 'string'],
                            'open_in_new_window' => ['type' => 'boolean'],
                        ],
                    ],
                ],
            ],
        ];
    }

    private static function meta(bool $readOnly): array {
        return [
            'annotations' => [
                'readonly'    => $readOnly,
                'destructive' => false,
                'idempotent'  => true,
            ],
            'mcp'         => [
                'public' => true,
                'type'   => 'tool',
            ],
        ];
    }
}
