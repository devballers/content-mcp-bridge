<?php
namespace ContentMcpBridge\Abilities;

use ContentMcpBridge\AuditLog;
use ContentMcpBridge\Integrations\Yoast;
use WP_Error;

/**
 * The social sharing images of posts and terms. Yoast's own abilities cover
 * the social titles and descriptions, but not the images.
 */
class YoastSocialImages implements AbilityGroup {
    /** Input field => Yoast meta key; the attachment ID is under "{key}-id". */
    private const IMAGES = [
        'open_graph_image_id' => 'opengraph-image',
        'twitter_image_id'    => 'twitter-image',
    ];

    public function registerReadOnly(): void {
        wp_register_ability('content-mcp-bridge/get-seo-social-images', [
            'label'               => 'Get SEO social images',
            'description'         => 'Returns the Yoast SEO images used when a post, product or term is shared on Facebook (Open Graph) or X. Empty means Yoast picks one itself, normally the main image. Pass exactly one of post_id or term_id.',
            'category'            => 'content-mcp-bridge',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => self::identifiers(),
                'additionalProperties' => false,
            ],
            'output_schema'       => self::outputSchema(),
            'execute_callback'    => AuditLog::wrap('content-mcp-bridge/get-seo-social-images', [$this, 'getImages']),
            'permission_callback' => [Yoast::class, 'canRead'],
            'meta'                => self::meta(true),
        ]);
    }

    public function registerWrite(): void {
        if (!Yoast::isWriteEnabled()) {
            return;
        }

        wp_register_ability('content-mcp-bridge/update-seo-social-images', [
            'label'               => 'Update SEO social images',
            'description'         => 'Sets the Yoast SEO images used when a post, product or term is shared on Facebook (Open Graph) or X. Social titles and descriptions are changed with yoast-seo/update-post-seo-data and yoast-seo/update-term-seo-data. Pass exactly one of post_id or term_id.',
            'category'            => 'content-mcp-bridge',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => self::identifiers() + [
                    'open_graph_image_id' => [
                        'type'        => 'integer',
                        'description' => 'Media ID of the Open Graph image. 0 clears it.',
                    ],
                    'twitter_image_id'    => [
                        'type'        => 'integer',
                        'description' => 'Media ID of the X image. 0 clears it, and X then uses the Open Graph image.',
                    ],
                ],
                'additionalProperties' => false,
            ],
            'output_schema'       => self::outputSchema(),
            'execute_callback'    => AuditLog::wrap('content-mcp-bridge/update-seo-social-images', [$this, 'updateImages']),
            'permission_callback' => [Yoast::class, 'canWrite'],
            'meta'                => self::meta(false),
        ]);
    }

    public function getImages(array $input) {
        $target = self::resolve($input);

        return is_wp_error($target) ? $target : self::read(...$target);
    }

    public function updateImages(array $input) {
        $target = self::resolve($input);

        if (is_wp_error($target)) {
            return $target;
        }

        $values = [];

        foreach (array_intersect_key(self::IMAGES, $input) as $field => $key) {
            $imageId = (int)$input[$field];

            if ($imageId && !wp_attachment_is_image($imageId)) {
                return new WP_Error('not_an_image', "Media item {$imageId} was not found or is not an image. Nothing was changed.");
            }

            $values[$key]       = $imageId ? (string)wp_get_attachment_url($imageId) : '';
            $values[$key.'-id'] = $imageId ? (string)$imageId : '';
        }

        if (!$values) {
            return new WP_Error('nothing_to_update', 'Provide open_graph_image_id and/or twitter_image_id.');
        }

        Yoast::setMeta($target[0], $target[1], $values);

        return self::read(...$target);
    }

    /**
     * @return array{0: string, 1: int}|WP_Error
     */
    private static function resolve(array $input) {
        if (empty($input['post_id']) === empty($input['term_id'])) {
            return new WP_Error('invalid_parameter', 'Pass exactly one of post_id or term_id.');
        }

        $type   = empty($input['term_id']) ? 'post' : 'term';
        $object = $type === 'post' ? PostGuard::resolve((int)$input['post_id']) : Yoast::resolveTerm((int)$input['term_id']);

        return is_wp_error($object) ? $object : [$type, (int)$input[$type.'_id']];
    }

    private static function read(string $type, int $objectId): array {
        $result = [
            'id'   => $objectId,
            'type' => $type,
        ];

        foreach (self::IMAGES as $field => $key) {
            $result[$field]                             = (int)Yoast::getMeta($type, $objectId, $key.'-id');
            $result[str_replace('_id', '_url', $field)] = Yoast::getMeta($type, $objectId, $key);
        }

        return $result;
    }

    private static function identifiers(): array {
        return [
            'post_id' => [
                'type'        => 'integer',
                'description' => 'ID of the post or product (language version).',
            ],
            'term_id' => [
                'type'        => 'integer',
                'description' => 'ID of the term (language version), e.g. a product category or brand.',
            ],
        ];
    }

    private static function outputSchema(): array {
        return [
            'type'       => 'object',
            'properties' => [
                'id'                   => ['type' => 'integer'],
                'type'                 => [
                    'type'        => 'string',
                    'description' => 'post or term.',
                ],
                'open_graph_image_id'  => ['type' => 'integer'],
                'open_graph_image_url' => ['type' => 'string'],
                'twitter_image_id'     => ['type' => 'integer'],
                'twitter_image_url'    => ['type' => 'string'],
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
