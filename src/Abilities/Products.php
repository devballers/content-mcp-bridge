<?php
namespace ContentMcpBridge\Abilities;

use ContentMcpBridge\AuditLog;
use ContentMcpBridge\Integrations\Multilingual;
use ContentMcpBridge\Settings;
use WC_Product;
use WC_Product_Attribute;
use WP_Error;

/**
 * The parts of a WooCommerce product that update-post can't reach because
 * WooCommerce keeps them in protected meta: gallery, attributes, reviews.
 * Everything is saved through WC_Product, so WooCommerce's own caches and
 * the lookup table behind the product filters stay correct.
 */
class Products implements AbilityGroup {
    /** Term meta holding a term's image, as set on WooCommerce's own screens. */
    private const TERM_IMAGE_META = [
        'product_cat'   => 'thumbnail_id',
        'product_brand' => 'thumbnail_id',
    ];

    public function registerReadOnly(): void {
        wp_register_ability('content-mcp-bridge/get-product-details', [
            'label'               => 'Get product details',
            'description'         => 'Returns a WooCommerce product\'s gallery images in display order, its attributes with their values and visibility, and whether reviews are allowed. Categories, brands and texts are returned by get-post.',
            'category'            => 'content-mcp-bridge',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'product_id' => [
                        'type'        => 'integer',
                        'description' => 'ID of the product (language version) to read.',
                    ],
                ],
                'required'             => ['product_id'],
                'additionalProperties' => false,
            ],
            'output_schema'       => self::detailsSchema(),
            'execute_callback'    => AuditLog::wrap('content-mcp-bridge/get-product-details', [$this, 'getProductDetails']),
            'permission_callback' => [self::class, 'canEdit'],
            'meta'                => self::meta(true, true),
        ]);

        wp_register_ability('content-mcp-bridge/list-product-attributes', [
            'label'               => 'List product attributes',
            'description'         => 'Lists the shop\'s global product attributes (Products → Attributes). Only these can be used in product filters. Use list-terms with the returned taxonomy to see an attribute\'s existing values.',
            'category'            => 'content-mcp-bridge',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'search' => [
                        'type'        => 'string',
                        'description' => 'Only attributes whose name or slug contains this text.',
                    ],
                ],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'attributes' => [
                        'type'  => 'array',
                        'items' => self::attributeSchema(),
                    ],
                ],
            ],
            'execute_callback'    => AuditLog::wrap('content-mcp-bridge/list-product-attributes', [$this, 'listProductAttributes']),
            'permission_callback' => [self::class, 'canEdit'],
            'meta'                => self::meta(true, true),
        ]);

        wp_register_ability('content-mcp-bridge/get-product-term', [
            'label'               => 'Get product term',
            'description'         => 'Returns one product category, brand, tag or attribute value in full, including its description and, for categories and brands, its image (a brand\'s logo).',
            'category'            => 'content-mcp-bridge',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'taxonomy' => [
                        'type'        => 'string',
                        'description' => 'Taxonomy slug, e.g. product_cat or product_brand. See list-taxonomies.',
                    ],
                    'term_id'  => [
                        'type'        => 'integer',
                        'description' => 'ID of the term.',
                    ],
                ],
                'required'             => ['taxonomy', 'term_id'],
                'additionalProperties' => false,
            ],
            'output_schema'       => self::termSchema(),
            'execute_callback'    => AuditLog::wrap('content-mcp-bridge/get-product-term', [$this, 'getProductTerm']),
            'permission_callback' => [self::class, 'canEdit'],
            'meta'                => self::meta(true, true),
        ]);
    }

    public function registerWrite(): void {
        wp_register_ability('content-mcp-bridge/update-product-details', [
            'label'               => 'Update product details',
            'description'         => 'Changes a WooCommerce product\'s gallery, attributes and/or whether reviews are allowed. Only the fields provided change. Everything is checked first, so a refused call changes nothing on the product.',
            'category'            => 'content-mcp-bridge',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'product_id'        => [
                        'type'        => 'integer',
                        'description' => 'ID of the product (language version) to update.',
                    ],
                    'gallery_image_ids' => [
                        'type'        => 'array',
                        'items'       => ['type' => 'integer'],
                        'description' => 'The whole gallery as media IDs in display order; replaces the current gallery. To add an image or reorder, send the full new list. An empty list clears it. The main image is set with set-featured-image.',
                    ],
                    'reviews_allowed'   => [
                        'type'        => 'boolean',
                        'description' => 'Whether customers can review the product.',
                    ],
                    'attributes'        => [
                        'type'        => 'array',
                        'description' => 'Attributes to add or change. The product\'s other attributes are untouched.',
                        'items'       => [
                            'type'                 => 'object',
                            'properties'           => [
                                'name'      => [
                                    'type'        => 'string',
                                    'description' => 'Name, slug or taxonomy of a global attribute (see list-product-attributes), or the name of a custom one.',
                                ],
                                'values'    => [
                                    'type'        => 'array',
                                    'items'       => ['type' => 'string'],
                                    'description' => 'All values by name; replaces the attribute\'s current values on this product. Values a global attribute doesn\'t have yet are created. Required for an attribute the product doesn\'t have yet.',
                                ],
                                'visible'   => [
                                    'type'        => 'boolean',
                                    'description' => 'Show on the product page. Default true for a new attribute.',
                                ],
                                'position'  => [
                                    'type'        => 'integer',
                                    'description' => 'Order among the product\'s attributes, from 0. A new attribute goes last by default.',
                                ],
                                'custom'    => [
                                    'type'        => 'boolean',
                                    'description' => 'Allow adding an attribute that exists on this product only. It can\'t be used in product filters; prefer create-product-attribute.',
                                ],
                            ],
                            'required'             => ['name'],
                            'additionalProperties' => false,
                        ],
                    ],
                    'remove_attributes' => [
                        'type'        => 'array',
                        'items'       => ['type' => 'string'],
                        'description' => 'Names, slugs or taxonomies of attributes to take off this product.',
                    ],
                ],
                'required'             => ['product_id'],
                'additionalProperties' => false,
            ],
            'output_schema'       => self::detailsSchema(),
            'execute_callback'    => AuditLog::wrap('content-mcp-bridge/update-product-details', [$this, 'updateProductDetails']),
            'permission_callback' => [self::class, 'canEdit'],
            'meta'                => self::meta(false, true),
        ]);

        wp_register_ability('content-mcp-bridge/create-product-attribute', [
            'label'               => 'Create product attribute',
            'description'         => 'Creates a global product attribute that any product and the product filters can use. Check list-product-attributes first. Assign it to products with update-product-details.',
            'category'            => 'content-mcp-bridge',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'name' => [
                        'type'        => 'string',
                        'description' => 'Attribute name as shown to customers.',
                    ],
                    'slug' => [
                        'type'        => 'string',
                        'description' => 'Slug, up to 28 characters. Generated from the name when omitted.',
                    ],
                ] + self::attributeOptionProperties(),
                'required'             => ['name'],
                'additionalProperties' => false,
            ],
            'output_schema'       => self::attributeSchema(),
            'execute_callback'    => AuditLog::wrap('content-mcp-bridge/create-product-attribute', [$this, 'createProductAttribute']),
            'permission_callback' => [self::class, 'canManageTerms'],
            'meta'                => self::meta(false, false),
        ]);

        wp_register_ability('content-mcp-bridge/update-product-attribute', [
            'label'               => 'Update product attribute',
            'description'         => 'Changes a global product attribute\'s name, value order or archive setting, for every product that uses it. The slug can\'t be changed. Rename single values with update-term.',
            'category'            => 'content-mcp-bridge',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'attribute_id' => [
                        'type'        => 'integer',
                        'description' => 'ID from list-product-attributes.',
                    ],
                    'name'         => [
                        'type'        => 'string',
                        'description' => 'New name.',
                    ],
                ] + self::attributeOptionProperties(),
                'required'             => ['attribute_id'],
                'additionalProperties' => false,
            ],
            'output_schema'       => self::attributeSchema(),
            'execute_callback'    => AuditLog::wrap('content-mcp-bridge/update-product-attribute', [$this, 'updateProductAttribute']),
            'permission_callback' => [self::class, 'canManageTerms'],
            'meta'                => self::meta(false, true),
        ]);

        wp_register_ability('content-mcp-bridge/set-product-term-image', [
            'label'               => 'Set product term image',
            'description'         => 'Sets the image of a product category or brand (a brand\'s logo) to an image from the media library. Names and descriptions are changed with update-term.',
            'category'            => 'content-mcp-bridge',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'taxonomy'      => [
                        'type'        => 'string',
                        'description' => 'product_cat or product_brand.',
                    ],
                    'term_id'       => [
                        'type'        => 'integer',
                        'description' => 'ID of the category or brand.',
                    ],
                    'attachment_id' => [
                        'type'        => 'integer',
                        'description' => 'Media ID of the image. 0 removes the current image.',
                    ],
                ],
                'required'             => ['taxonomy', 'term_id', 'attachment_id'],
                'additionalProperties' => false,
            ],
            'output_schema'       => self::termSchema(),
            'execute_callback'    => AuditLog::wrap('content-mcp-bridge/set-product-term-image', [$this, 'setProductTermImage']),
            'permission_callback' => [self::class, 'canEdit'],
            'meta'                => self::meta(false, true),
        ]);
    }

    public static function canEdit(): bool {
        return Settings::isPostTypeAllowed('product') && current_user_can('edit_products');
    }

    /** The capability WooCommerce itself asks for on Products → Attributes. */
    public static function canManageTerms(): bool {
        return self::canEdit() && current_user_can('manage_product_terms');
    }

    /**
     * @return WC_Product|WP_Error
     */
    public static function resolveProduct(int $productId) {
        $post = PostGuard::resolve($productId);

        if (is_wp_error($post)) {
            return $post;
        }

        $product = $post->post_type === 'product' ? wc_get_product($post->ID) : null; // phpcs:ignore Zend.NamingConventions.ValidVariableName

        return $product ?: new WP_Error('not_a_product', "Post {$productId} is not a WooCommerce product.");
    }

    public function getProductDetails(array $input) {
        $product = self::resolveProduct((int)(    $input['product_id'] ?? 0    ));

        return is_wp_error($product) ? $product : self::describe($product);
    }

    public function updateProductDetails(array $input) {
        $product = self::resolveProduct((int)(    $input['product_id'] ?? 0    ));

        if (is_wp_error($product)) {
            return $product;
        }

        if (!array_intersect_key($input, array_flip(['gallery_image_ids', 'reviews_allowed', 'attributes', 'remove_attributes']))) {
            return new WP_Error('nothing_to_update', 'Provide gallery_image_ids, reviews_allowed, attributes and/or remove_attributes.');
        }

        if (isset($input['gallery_image_ids'])) {
            $imageIds = array_values(array_unique(array_map('intval', $input['gallery_image_ids'])));

            foreach ($imageIds as $imageId) {
                if (!wp_attachment_is_image($imageId)) {
                    return new WP_Error('not_an_image', "Media item {$imageId} was not found or is not an image. Nothing was changed.");
                }
            }

            $product->set_gallery_image_ids($imageIds);
        }

        if (isset($input['reviews_allowed'])) {
            $product->set_reviews_allowed((bool)$input['reviews_allowed']);
        }

        if (!empty($input['attributes']) || !empty($input['remove_attributes'])) {
            // Values are looked up and created in the product's own language.
            $attributes = self::inProductLanguage($product, static function () use ($product, $input) {
                return self::changedAttributes($product, $input['attributes'] ?? [], $input['remove_attributes'] ?? []);
            });

            if (is_wp_error($attributes)) {
                return $attributes;
            }

            $product->set_attributes($attributes);
        }

        $product->save();

        return self::describe(wc_get_product($product->get_id()));
    }

    public function listProductAttributes(array $input): array {
        $search     = mb_strtolower(trim((string)(    $input['search'] ?? ''    )));
        $attributes = [];

        foreach (wc_get_attribute_taxonomies() as $row) {
            if ($search !== '' && !str_contains(mb_strtolower($row->attribute_label.' '.$row->attribute_name), $search)) {
                continue;
            }

            $attributes[] = self::describeAttribute((int)$row->attribute_id);
        }

        return ['attributes' => $attributes];
    }

    public function createProductAttribute(array $input) {
        $name = sanitize_text_field((string)(    $input['name'] ?? ''    ));

        foreach (wc_get_attribute_taxonomies() as $row) {
            if (mb_strtolower($row->attribute_label) === mb_strtolower($name)) {
                return new WP_Error('attribute_exists', "Attribute '{$name}' already exists (ID {$row->attribute_id}, taxonomy pa_{$row->attribute_name}).");
            }
        }

        $id = wc_create_attribute(wp_slash([
            'name'         => $name,
            'slug'         => sanitize_text_field((string)(    $input['slug'] ?? ''    )),
            'order_by'     => $input['order_by'] ?? 'menu_order',
            'has_archives' => !empty($input['has_archives']),
        ]));

        return is_wp_error($id) ? $id : self::describeAttribute($id);
    }

    public function updateProductAttribute(array $input) {
        $id      = (int)(    $input['attribute_id'] ?? 0    );
        $current = wc_get_attribute($id);

        if (!$current) {
            return new WP_Error('attribute_not_found', "Product attribute {$id} was not found.");
        }

        if (!array_intersect_key($input, array_flip(['name', 'order_by', 'has_archives']))) {
            return new WP_Error('nothing_to_update', 'Provide name, order_by and/or has_archives.');
        }

        // Every field is passed, as WooCommerce resets the ones left out.
        $updated = wc_update_attribute($id, wp_slash([
            'name'         => isset($input['name']) ? sanitize_text_field($input['name']) : $current->name,
            'slug'         => $current->slug,
            'type'         => $current->type,
            'order_by'     => $input['order_by'] ?? $current->order_by,
            'has_archives' => $input['has_archives'] ?? $current->has_archives,
        ]));

        return is_wp_error($updated) ? $updated : self::describeAttribute($id);
    }

    public function getProductTerm(array $input) {
        $term = self::resolveTerm($input);

        return is_wp_error($term) ? $term : self::describeTerm($term);
    }

    public function setProductTermImage(array $input) {
        $term = self::resolveTerm($input);

        if (is_wp_error($term)) {
            return $term;
        }

        $termId  = (int)$term->term_id; // phpcs:ignore Zend.NamingConventions.ValidVariableName
        $metaKey = self::termImageMetaKey($term->taxonomy);

        if ($metaKey === '') {
            return new WP_Error('invalid_parameter', "Taxonomy '{$term->taxonomy}' has no term image this ability knows of.");
        }

        if (!current_user_can(get_taxonomy($term->taxonomy)->cap->edit_terms) || !current_user_can('edit_term', $termId)) {
            return new WP_Error('cannot_update', 'You are not allowed to edit terms in this taxonomy.');
        }

        $imageId = (int)(    $input['attachment_id'] ?? 0    );

        if ($imageId && !wp_attachment_is_image($imageId)) {
            return new WP_Error('not_an_image', "Media item {$imageId} was not found or is not an image.");
        }

        if ($imageId) {
            update_term_meta($termId, $metaKey, $imageId);
        } else {
            delete_term_meta($termId, $metaKey);
        }

        return self::describeTerm($term);
    }

    /**
     * @return object|WP_Error
     */
    private static function resolveTerm(array $input) {
        $taxonomy = Taxonomies::resolve((string)(    $input['taxonomy'] ?? ''    ));

        if (is_wp_error($taxonomy)) {
            return $taxonomy;
        }

        if (!in_array('product', (array)$taxonomy->object_type, true)) { // phpcs:ignore Zend.NamingConventions.ValidVariableName
            return new WP_Error('invalid_parameter', "Taxonomy '{$taxonomy->name}' is not a product taxonomy.");
        }

        $termId = (int)(    $input['term_id'] ?? 0    );
        $term   = Translations::rawTerm($termId, $taxonomy->name);

        if (!$term) {
            return new WP_Error('term_not_found', "Term {$termId} was not found in taxonomy '{$taxonomy->name}'.");
        }

        $term->taxonomy = $taxonomy->name;

        return $term;
    }

    private static function termImageMetaKey(string $taxonomy): string {
        /**
         * For brand plugins that use a taxonomy of their own: add it with
         * the term meta key that holds the logo's attachment ID.
         */
        $keys = (array)apply_filters('content_mcp_bridge_term_image_meta', self::TERM_IMAGE_META);

        return (string)(    $keys[$taxonomy] ?? ''    );
    }

    /**
     * @param object $term
     */
    private static function describeTerm($term): array {
        $termId  = (int)$term->term_id; // phpcs:ignore Zend.NamingConventions.ValidVariableName
        $metaKey = self::termImageMetaKey($term->taxonomy);
        $imageId = $metaKey ? (int)get_term_meta($termId, $metaKey, true) : 0;

        return [
            'id'          => $termId,
            'taxonomy'    => $term->taxonomy,
            'name'        => $term->name,
            'slug'        => $term->slug,
            'description' => (string)$term->description,
            'parent_id'   => (int)$term->parent,
            'count'       => (int)$term->count,
            'image_id'    => $imageId,
            'image_url'   => $imageId ? (string)wp_get_attachment_url($imageId) : '',
        ];
    }

    private static function describe(WC_Product $product): array {
        $attributes = [];

        foreach ($product->get_attributes('edit') as $attribute) {
            if (!$attribute instanceof WC_Product_Attribute) {
                continue;
            }

            $global       = $attribute->is_taxonomy();
            $attributes[] = [
                'name'           => $global ? wc_attribute_label($attribute->get_name()) : $attribute->get_name(),
                'taxonomy'       => $global ? $attribute->get_name() : '',
                'global'         => $global,
                'values'         => $global ? array_values(wp_list_pluck($attribute->get_terms() ?: [], 'name')) : array_values($attribute->get_options()),
                'visible'        => (bool)$attribute->get_visible(),
                'for_variations' => (bool)$attribute->get_variation(),
                'position'       => (int)$attribute->get_position(),
            ];
        }

        return [
            'id'              => $product->get_id(),
            'type'            => $product->get_type(),
            'main_image_id'   => (int)$product->get_image_id('edit'),
            'gallery'         => array_map(static fn ($id): array => [
                'id'  => (int)$id,
                'url' => (string)wp_get_attachment_url($id),
                'alt' => (string)get_post_meta($id, '_wp_attachment_image_alt', true),
            ], array_values($product->get_gallery_image_ids('edit'))),
            'reviews_allowed' => (bool)$product->get_reviews_allowed('edit'),
            'attributes'      => $attributes,
        ];
    }

    /**
     * The product's full new attribute list. Creates missing values of
     * global attributes, but only once everything else has been checked.
     *
     * @param array<int, array<string, mixed>> $changes
     * @param string[] $removals
     * @return WC_Product_Attribute[]|WP_Error
     */
    private static function changedAttributes(WC_Product $product, array $changes, array $removals) {
        $attributes = [];

        foreach ($product->get_attributes('edit') as $key => $attribute) {
            if ($attribute instanceof WC_Product_Attribute) {
                $attributes[$key] = clone $attribute;
            }
        }

        foreach ($removals as $name) {
            $key = self::findOnProduct($attributes, $name);

            if ($key === null) {
                return new WP_Error('attribute_not_found', "The product has no attribute '{$name}'. Nothing was changed.");
            }

            if ($attributes[$key]->get_variation()) {
                return new WP_Error('attribute_in_use', "Attribute '{$name}' is used for the product's variations and has to be removed in wp-admin. Nothing was changed.");
            }

            unset($attributes[$key]);
        }

        $globalValues = [];

        foreach ($changes as $change) {
            $name   = sanitize_text_field((string)(    $change['name'] ?? ''    ));
            $key    = $name === '' ? null : self::findOnProduct($attributes, $name);
            $values = isset($change['values'])
                ? array_values(array_unique(array_filter(array_map('sanitize_text_field', $change['values']), 'strlen')))
                : null;

            if ($name === '') {
                return new WP_Error('invalid_parameter', 'Every attribute needs a name. Nothing was changed.');
            }

            if ($values === [] || ($key === null && $values === null)) {
                return new WP_Error('invalid_parameter', "Attribute '{$name}' needs at least one value. Use remove_attributes to take it off the product. Nothing was changed.");
            }

            if ($key === null) {
                $attribute = self::newAttribute($name, !empty($change['custom']));

                if (is_wp_error($attribute)) {
                    return $attribute;
                }

                $positions = array_map(static fn ($item): int => (int)$item->get_position(), $attributes);

                $attribute->set_position($positions ? max($positions) + 1 : 0);
                $attribute->set_visible(true);

                $key              = sanitize_title($attribute->get_name());
                $attributes[$key] = $attribute;
            }

            $attribute = $attributes[$key];

            if (isset($change['visible'])) {
                $attribute->set_visible((bool)$change['visible']);
            }

            if (isset($change['position'])) {
                $attribute->set_position((int)$change['position']);
            }

            if ($values === null) {
                continue;
            }

            if (!$attribute->is_taxonomy()) {
                if (str_contains(implode('', $values), WC_DELIMITER)) {
                    return new WP_Error('invalid_parameter', 'Values of a custom attribute cannot contain "'.WC_DELIMITER.'". Nothing was changed.');
                }

                $attribute->set_options($values);

                continue;
            }

            $refusal = self::termRefusal($attribute->get_name(), $values);

            if ($refusal) {
                return $refusal;
            }

            $globalValues[$key] = $values;
        }

        foreach ($globalValues as $key => $values) {
            $termIds = self::termIds($attributes[$key]->get_name(), $values);

            if (is_wp_error($termIds)) {
                return $termIds;
            }

            $attributes[$key]->set_options($termIds);
        }

        return array_values($attributes);
    }

    /**
     * @param WC_Product_Attribute[] $attributes
     */
    private static function findOnProduct(array $attributes, string $name): ?string {
        $taxonomy = self::globalTaxonomy($name);
        $name     = mb_strtolower(trim($name));

        foreach ($attributes as $key => $attribute) {
            $matches = $attribute->is_taxonomy()
                ? $attribute->get_name() === $taxonomy
                : mb_strtolower($attribute->get_name()) === $name;

            if ($matches) {
                return (string)$key;
            }
        }

        return null;
    }

    /**
     * @return string Taxonomy of the global attribute with this name, slug or taxonomy.
     */
    private static function globalTaxonomy(string $name): string {
        $name = mb_strtolower(trim($name));

        foreach (wc_get_attribute_taxonomies() as $row) {
            $taxonomy = wc_attribute_taxonomy_name($row->attribute_name);

            if (in_array($name, [$taxonomy, $row->attribute_name, mb_strtolower($row->attribute_label)], true)) {
                return $taxonomy;
            }
        }

        return '';
    }

    /**
     * @return WC_Product_Attribute|WP_Error
     */
    private static function newAttribute(string $name, bool $allowCustom) {
        $taxonomy  = self::globalTaxonomy($name);
        $attribute = new WC_Product_Attribute();

        if ($taxonomy !== '') {
            $attribute->set_id(wc_attribute_taxonomy_id_by_name($taxonomy));
            $attribute->set_name($taxonomy);

            return $attribute;
        }

        if (!$allowCustom) {
            return new WP_Error(
                'attribute_not_found',
                "There is no global attribute '{$name}'. Use list-product-attributes, create it with create-product-attribute, or pass custom: true to add it to this product only. Nothing was changed."
            );
        }

        $attribute->set_name($name);

        return $attribute;
    }

    /**
     * @param string[] $values
     */
    private static function termRefusal(string $taxonomy, array $values): ?WP_Error {
        $object = get_taxonomy($taxonomy);

        if (!$object) {
            return new WP_Error('invalid_parameter', "Taxonomy '{$taxonomy}' does not exist.");
        }

        if (!current_user_can($object->cap->assign_terms)) {
            return new WP_Error('cannot_assign_terms', "You are not allowed to assign '{$taxonomy}' terms.");
        }

        foreach ($values as $value) {
            if (!self::findTerm($taxonomy, $value) && !current_user_can($object->cap->edit_terms)) {
                return new WP_Error('cannot_create', "Value '{$value}' doesn't exist in '{$taxonomy}' and you are not allowed to create it.");
            }
        }

        return null;
    }

    /**
     * By name only: a value such as "12" is a name here, not a term ID.
     */
    private static function findTerm(string $taxonomy, string $value): int {
        $language = Multilingual::isEnabled() ? Multilingual::getCurrentLanguage() : '';
        $terms    = get_terms([
            'taxonomy'   => $taxonomy,
            'name'       => $value,
            'hide_empty' => false,
        ]);

        foreach (is_array($terms) ? $terms : [] as $term) {
            $termId       = (int)$term->term_id; // phpcs:ignore Zend.NamingConventions.ValidVariableName
            $termLanguage = $language && Multilingual::isPolylang() ? Multilingual::getTermLanguage($termId, $taxonomy) : '';

            // Attributes that aren't translated have no language.
            if ($termLanguage === '' || $termLanguage === $language) {
                return $termId;
            }
        }

        return 0;
    }

    /**
     * @param string[] $values
     * @return int[]|WP_Error
     */
    private static function termIds(string $taxonomy, array $values) {
        $termIds = [];

        foreach ($values as $value) {
            $termId = self::findTerm($taxonomy, $value);

            if (!$termId) {
                $created = wp_insert_term(wp_slash($value), $taxonomy);

                if (is_wp_error($created)) {
                    return $created;
                }

                $termId = (int)$created['term_id'];
            }

            $termIds[] = $termId;
        }

        return array_values(array_unique($termIds));
    }

    private static function inProductLanguage(WC_Product $product, callable $callback) {
        $language = Multilingual::isEnabled() ? Multilingual::getPostLanguage($product->get_id(), 'product') : '';

        if ($language === '') {
            return $callback();
        }

        $previous = Multilingual::getCurrentLanguage();
        Multilingual::switchLanguage($language);

        try {
            return $callback();
        } finally {
            Multilingual::switchLanguage($previous);
        }
    }

    /**
     * Read from the table rather than through get_taxonomy(): an attribute
     * created in this request isn't registered as a taxonomy yet.
     */
    private static function describeAttribute(int $id): array {
        $attribute = wc_get_attribute($id);

        return [
            'id'           => $id,
            'name'         => $attribute->name,
            'taxonomy'     => $attribute->slug,
            'order_by'     => $attribute->order_by,
            'has_archives' => (bool)$attribute->has_archives,
        ];
    }

    private static function attributeOptionProperties(): array {
        return [
            'order_by'     => [
                'type'        => 'string',
                'enum'        => ['menu_order', 'name', 'name_num', 'id'],
                'description' => 'How values are sorted: menu_order (custom order, the default), name, name_num (numeric) or id.',
            ],
            'has_archives' => [
                'type'        => 'boolean',
                'description' => 'Whether each value gets its own public page. Not needed for filters. Default false.',
            ],
        ];
    }

    private static function attributeSchema(): array {
        return [
            'type'       => 'object',
            'properties' => [
                'id'           => ['type' => 'integer'],
                'name'         => ['type' => 'string'],
                'taxonomy'     => ['type' => 'string'],
                'order_by'     => ['type' => 'string'],
                'has_archives' => ['type' => 'boolean'],
            ],
        ];
    }

    private static function termSchema(): array {
        return [
            'type'       => 'object',
            'properties' => [
                'id'          => ['type' => 'integer'],
                'taxonomy'    => ['type' => 'string'],
                'name'        => ['type' => 'string'],
                'slug'        => ['type' => 'string'],
                'description' => ['type' => 'string'],
                'parent_id'   => ['type' => 'integer'],
                'count'       => ['type' => 'integer'],
                'image_id'    => ['type' => 'integer'],
                'image_url'   => ['type' => 'string'],
            ],
        ];
    }

    private static function detailsSchema(): array {
        return [
            'type'       => 'object',
            'properties' => [
                'id'              => ['type' => 'integer'],
                'type'            => ['type' => 'string'],
                'main_image_id'   => ['type' => 'integer'],
                'gallery'         => [
                    'type'  => 'array',
                    'items' => [
                        'type'       => 'object',
                        'properties' => [
                            'id'  => ['type' => 'integer'],
                            'url' => ['type' => 'string'],
                            'alt' => ['type' => 'string'],
                        ],
                    ],
                ],
                'reviews_allowed' => ['type' => 'boolean'],
                'attributes'      => [
                    'type'  => 'array',
                    'items' => [
                        'type'       => 'object',
                        'properties' => [
                            'name'           => ['type' => 'string'],
                            'taxonomy'       => [
                                'type'        => 'string',
                                'description' => 'Empty for an attribute that exists on this product only.',
                            ],
                            'global'         => ['type' => 'boolean'],
                            'values'         => [
                                'type'  => 'array',
                                'items' => ['type' => 'string'],
                            ],
                            'visible'        => ['type' => 'boolean'],
                            'for_variations' => ['type' => 'boolean'],
                            'position'       => ['type' => 'integer'],
                        ],
                    ],
                ],
            ],
        ];
    }

    private static function meta(bool $readOnly, bool $idempotent): array {
        return [
            'annotations' => [
                'readonly'    => $readOnly,
                'destructive' => false,
                'idempotent'  => $idempotent,
            ],
            'mcp'         => [
                'public' => true,
                'type'   => 'tool',
            ],
        ];
    }
}
