<?php
namespace ContentMcpBridge\Abilities;

use ContentMcpBridge\AuditLog;
use ContentMcpBridge\Integrations\Yoast;
use WP_Error;

/**
 * The focus keyphrase and its synonyms, which Yoast's own
 * update-post-seo-data ability doesn't cover.
 */
class YoastKeyphrases implements AbilityGroup {
    private const FOCUS_META = '_yoast_wpseo_focuskw';

    /**
     * Yoast SEO Premium: a JSON list of comma-separated strings. The first
     * belongs to the focus keyphrase, the rest to the related keyphrases.
     */
    private const SYNONYMS_META = '_yoast_wpseo_keywordsynonyms';

    public function registerReadOnly(): void {
        wp_register_ability('content-mcp-bridge/get-post-keyphrases', [
            'label'               => 'Get post keyphrases',
            'description'         => 'Returns the Yoast SEO focus keyphrase of a post and the synonyms of that keyphrase.',
            'category'            => 'content-mcp-bridge',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'post_id' => [
                        'type'        => 'integer',
                        'description' => 'ID of the post (language version) to read.',
                    ],
                ],
                'required'             => ['post_id'],
                'additionalProperties' => false,
            ],
            'output_schema'       => self::outputSchema(),
            'execute_callback'    => AuditLog::wrap('content-mcp-bridge/get-post-keyphrases', [$this, 'getPostKeyphrases']),
            'permission_callback' => static fn (): bool => Yoast::canRead(),
            'meta'                => self::meta(true),
        ]);
    }

    public function registerWrite(): void {
        if (!Yoast::isWriteEnabled()) {
            return;
        }

        wp_register_ability('content-mcp-bridge/update-post-keyphrases', [
            'label'               => 'Update post keyphrases',
            'description'         => 'Sets the Yoast SEO focus keyphrase of a post and/or the synonyms of that keyphrase. Only the fields provided change; an empty value clears the field. Synonyms need Yoast SEO Premium. Yoast recalculates the SEO score only when the post is next opened and saved in the WordPress editor.',
            'category'            => 'content-mcp-bridge',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'post_id'            => [
                        'type'        => 'integer',
                        'description' => 'ID of the post (language version) to update.',
                    ],
                    'focus_keyphrase'    => [
                        'type'        => 'string',
                        'description' => 'The focus keyphrase. An empty string clears it.',
                    ],
                    'keyphrase_synonyms' => [
                        'type'        => 'array',
                        'items'       => ['type' => 'string'],
                        'description' => 'All synonyms of the focus keyphrase; replaces the current ones. An empty list clears them.',
                    ],
                ],
                'required'             => ['post_id'],
                'additionalProperties' => false,
            ],
            'output_schema'       => self::outputSchema(),
            'execute_callback'    => AuditLog::wrap('content-mcp-bridge/update-post-keyphrases', [$this, 'updatePostKeyphrases']),
            'permission_callback' => static fn (): bool => Yoast::canWrite(),
            'meta'                => self::meta(false),
        ]);
    }

    public function getPostKeyphrases(array $input) {
        $post = PostGuard::resolve((int)(    $input['post_id'] ?? 0    ));

        return is_wp_error($post) ? $post : self::read($post->ID); // phpcs:ignore Zend.NamingConventions.ValidVariableName
    }

    public function updatePostKeyphrases(array $input) {
        $post = PostGuard::resolve((int)(    $input['post_id'] ?? 0    ));

        if (is_wp_error($post)) {
            return $post;
        }

        $postId = $post->ID; // phpcs:ignore Zend.NamingConventions.ValidVariableName

        if (!isset($input['focus_keyphrase']) && !isset($input['keyphrase_synonyms'])) {
            return new WP_Error('nothing_to_update', 'Provide focus_keyphrase and/or keyphrase_synonyms.');
        }

        // Checked before anything is written, so a refusal changes nothing.
        if (isset($input['keyphrase_synonyms']) && !Yoast::isPremium()) {
            return new WP_Error('premium_required', 'Keyphrase synonyms need Yoast SEO Premium, which is not active on this site. Nothing was changed.');
        }

        if (isset($input['focus_keyphrase'])) {
            self::write($postId, self::FOCUS_META, sanitize_text_field($input['focus_keyphrase']));
        }

        if (isset($input['keyphrase_synonyms'])) {
            $all    = self::storedSynonyms($postId);
            $all[0] = implode(', ', self::split(implode(',', array_map('sanitize_text_field', $input['keyphrase_synonyms']))));

            self::write($postId, self::SYNONYMS_META, array_filter($all) ? wp_json_encode($all, JSON_UNESCAPED_UNICODE) : '');
        }

        return self::read($postId);
    }

    private static function read(int $postId): array {
        return [
            'id'                 => $postId,
            'focus_keyphrase'    => (string)get_post_meta($postId, self::FOCUS_META, true),
            'keyphrase_synonyms' => self::split(self::storedSynonyms($postId)[0]),
            'synonyms_supported' => Yoast::isPremium(),
        ];
    }

    private static function write(int $postId, string $key, string $value): void {
        if ($value === '') {
            delete_post_meta($postId, $key);

            return;
        }

        // update_post_meta() unslashes, which would corrupt the JSON.
        update_post_meta($postId, $key, wp_slash($value));
    }

    /**
     * @return string[] Always has index 0, the focus keyphrase's synonyms.
     */
    private static function storedSynonyms(int $postId): array {
        $stored = json_decode((string)get_post_meta($postId, self::SYNONYMS_META, true), true);
        $stored = is_array($stored) ? array_values($stored) : [];
        $stored = array_map(static fn ($item): string => is_string($item) ? $item : '', $stored);

        return $stored ?: [''];
    }

    /**
     * @return string[]
     */
    private static function split(string $synonyms): array {
        return array_values(array_unique(array_filter(array_map('trim', explode(',', $synonyms)), 'strlen')));
    }

    private static function outputSchema(): array {
        return [
            'type'       => 'object',
            'properties' => [
                'id'                 => ['type' => 'integer'],
                'focus_keyphrase'    => ['type' => 'string'],
                'keyphrase_synonyms' => [
                    'type'  => 'array',
                    'items' => ['type' => 'string'],
                ],
                'synonyms_supported' => [
                    'type'        => 'boolean',
                    'description' => 'Whether Yoast SEO Premium is active, which synonyms need.',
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
