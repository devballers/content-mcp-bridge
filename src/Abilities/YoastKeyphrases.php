<?php
namespace ContentMcpBridge\Abilities;

use ContentMcpBridge\AuditLog;
use ContentMcpBridge\Integrations\Yoast;
use WP_Error;

/**
 * Focus keyphrase, related keyphrases and their synonyms, of posts and of
 * terms. Yoast's own abilities don't change any of these.
 */
class YoastKeyphrases implements AbilityGroup {
    /** The limit of Yoast SEO Premium's own editor. */
    private const MAX_RELATED = 4;

    private const FOCUS = 'focuskw';

    /** Yoast SEO Premium: a JSON list of {"keyword": "…", "score": "…"}. */
    private const RELATED = 'focuskeywords';

    /**
     * Yoast SEO Premium: a JSON list of comma-separated strings. The first
     * belongs to the focus keyphrase, the rest to the related keyphrases in
     * their order.
     */
    private const SYNONYMS = 'keywordsynonyms';

    public function registerReadOnly(): void {
        wp_register_ability('content-mcp-bridge/get-post-keyphrases', [
            'label'               => 'Get post keyphrases',
            'description'         => 'Returns the Yoast SEO focus keyphrase of a post or product and its synonyms, plus the related keyphrases with theirs.',
            'category'            => 'content-mcp-bridge',
            'input_schema'        => self::inputSchema(self::postIdentifier()),
            'output_schema'       => self::outputSchema(),
            'execute_callback'    => AuditLog::wrap('content-mcp-bridge/get-post-keyphrases', [$this, 'getPostKeyphrases']),
            'permission_callback' => [Yoast::class, 'canRead'],
            'meta'                => self::meta(true),
        ]);

        wp_register_ability('content-mcp-bridge/get-term-keyphrases', [
            'label'               => 'Get term keyphrases',
            'description'         => 'Returns the Yoast SEO focus keyphrase of a term (category, product category, brand) and its synonyms, plus the related keyphrases with theirs.',
            'category'            => 'content-mcp-bridge',
            'input_schema'        => self::inputSchema(self::termIdentifier()),
            'output_schema'       => self::outputSchema(),
            'execute_callback'    => AuditLog::wrap('content-mcp-bridge/get-term-keyphrases', [$this, 'getTermKeyphrases']),
            'permission_callback' => [Yoast::class, 'canRead'],
            'meta'                => self::meta(true),
        ]);
    }

    public function registerWrite(): void {
        if (!Yoast::isWriteEnabled()) {
            return;
        }

        $note = 'Only the fields provided change; an empty value clears the field. Synonyms and related keyphrases need Yoast SEO Premium. Yoast recalculates the SEO score only when the %s is next opened and saved in WordPress.';

        wp_register_ability('content-mcp-bridge/update-post-keyphrases', [
            'label'               => 'Update post keyphrases',
            'description'         => 'Sets the Yoast SEO focus keyphrase of a post or product, the synonyms of that keyphrase and/or the related keyphrases. '.sprintf($note, 'post'),
            'category'            => 'content-mcp-bridge',
            'input_schema'        => self::inputSchema(self::postIdentifier(), self::keyphraseProperties()),
            'output_schema'       => self::outputSchema(),
            'execute_callback'    => AuditLog::wrap('content-mcp-bridge/update-post-keyphrases', [$this, 'updatePostKeyphrases']),
            'permission_callback' => [Yoast::class, 'canWrite'],
            'meta'                => self::meta(false),
        ]);

        wp_register_ability('content-mcp-bridge/update-term-keyphrases', [
            'label'               => 'Update term keyphrases',
            'description'         => 'Sets the Yoast SEO focus keyphrase of a term (category, product category, brand), the synonyms of that keyphrase and/or the related keyphrases. '.sprintf($note, 'term'),
            'category'            => 'content-mcp-bridge',
            'input_schema'        => self::inputSchema(self::termIdentifier(), self::keyphraseProperties()),
            'output_schema'       => self::outputSchema(),
            'execute_callback'    => AuditLog::wrap('content-mcp-bridge/update-term-keyphrases', [$this, 'updateTermKeyphrases']),
            'permission_callback' => [Yoast::class, 'canWrite'],
            'meta'                => self::meta(false),
        ]);
    }

    public function getPostKeyphrases(array $input) {
        $post = PostGuard::resolve((int)(    $input['post_id'] ?? 0    ));

        return is_wp_error($post) ? $post : self::read('post', $post->ID); // phpcs:ignore Zend.NamingConventions.ValidVariableName
    }

    public function getTermKeyphrases(array $input) {
        $term = Yoast::resolveTerm((int)(    $input['term_id'] ?? 0    ));

        return is_wp_error($term) ? $term : self::read('term', (int)$term->term_id); // phpcs:ignore Zend.NamingConventions.ValidVariableName
    }

    public function updatePostKeyphrases(array $input) {
        $post = PostGuard::resolve((int)(    $input['post_id'] ?? 0    ));

        return is_wp_error($post) ? $post : self::update('post', $post->ID, $input); // phpcs:ignore Zend.NamingConventions.ValidVariableName
    }

    public function updateTermKeyphrases(array $input) {
        $term = Yoast::resolveTerm((int)(    $input['term_id'] ?? 0    ));

        return is_wp_error($term) ? $term : self::update('term', (int)$term->term_id, $input); // phpcs:ignore Zend.NamingConventions.ValidVariableName
    }

    private static function update(string $type, int $objectId, array $input) {
        $changesPremium = isset($input['keyphrase_synonyms']) || isset($input['related_keyphrases']);

        if (!isset($input['focus_keyphrase']) && !$changesPremium) {
            return new WP_Error('nothing_to_update', 'Provide focus_keyphrase, keyphrase_synonyms and/or related_keyphrases.');
        }

        // Checked before anything is written, so a refusal changes nothing.
        if ($changesPremium && !Yoast::isPremium()) {
            return new WP_Error('premium_required', 'Synonyms and related keyphrases need Yoast SEO Premium, which is not active on this site. Nothing was changed.');
        }

        $values = [];

        if (isset($input['focus_keyphrase'])) {
            $values[self::FOCUS] = sanitize_text_field($input['focus_keyphrase']);
        }

        if ($changesPremium) {
            $synonyms = self::storedSynonyms($type, $objectId);

            if (isset($input['keyphrase_synonyms'])) {
                $synonyms[0] = self::join($input['keyphrase_synonyms']);
            }

            if (isset($input['related_keyphrases'])) {
                $scores   = array_column(self::storedRelated($type, $objectId), 'score', 'keyword');
                $related  = [];
                $synonyms = [$synonyms[0]];

                foreach ($input['related_keyphrases'] as $item) {
                    $keyphrase = sanitize_text_field((string)(    $item['keyphrase'] ?? ''    ));

                    if ($keyphrase === '') {
                        return new WP_Error('invalid_parameter', 'A related keyphrase cannot be empty. Nothing was changed.');
                    }

                    $related[]  = [
                        'keyword' => $keyphrase,
                        'score'   => $scores[$keyphrase] ?? '',
                    ];
                    $synonyms[] = self::join($item['synonyms'] ?? []);
                }

                $values[self::RELATED] = $related ? wp_json_encode($related, JSON_UNESCAPED_UNICODE) : '';
            }

            $values[self::SYNONYMS] = array_filter($synonyms, 'strlen') ? wp_json_encode($synonyms, JSON_UNESCAPED_UNICODE) : '';
        }

        Yoast::setMeta($type, $objectId, $values);

        return self::read($type, $objectId);
    }

    private static function read(string $type, int $objectId): array {
        $synonyms = self::storedSynonyms($type, $objectId);
        $related  = [];

        foreach (self::storedRelated($type, $objectId) as $index => $item) {
            $related[] = [
                'keyphrase' => $item['keyword'],
                'synonyms'  => self::split($synonyms[$index + 1] ?? ''),
            ];
        }

        return [
            'id'                 => $objectId,
            'focus_keyphrase'    => Yoast::getMeta($type, $objectId, self::FOCUS),
            'keyphrase_synonyms' => self::split($synonyms[0]),
            'related_keyphrases' => $related,
            'synonyms_supported' => Yoast::isPremium(),
        ];
    }

    /**
     * @return string[] Always has index 0, the focus keyphrase's synonyms.
     */
    private static function storedSynonyms(string $type, int $objectId): array {
        $stored = json_decode(Yoast::getMeta($type, $objectId, self::SYNONYMS), true);
        $stored = is_array($stored) ? array_values($stored) : [];
        $stored = array_map(static fn ($item): string => is_string($item) ? $item : '', $stored);

        return $stored ?: [''];
    }

    /**
     * @return array<int, array{keyword: string, score: mixed}>
     */
    private static function storedRelated(string $type, int $objectId): array {
        $stored = json_decode(Yoast::getMeta($type, $objectId, self::RELATED), true);

        // Empty rows are kept: synonyms are matched to rows by position.
        return array_map(static fn ($item): array => [
            'keyword' => is_array($item) ? (string)(    $item['keyword'] ?? ''    ) : '',
            'score'   => is_array($item) ? $item['score'] ?? '' : '',
        ], is_array($stored) ? array_values($stored) : []);
    }

    /**
     * @param string[] $synonyms
     */
    private static function join(array $synonyms): string {
        return implode(', ', self::split(implode(',', array_map('sanitize_text_field', $synonyms))));
    }

    /**
     * @return string[]
     */
    private static function split(string $synonyms): array {
        return array_values(array_unique(array_filter(array_map('trim', explode(',', $synonyms)), 'strlen')));
    }

    private static function postIdentifier(): array {
        return [
            'post_id' => [
                'type'        => 'integer',
                'description' => 'ID of the post or product (language version).',
            ],
        ];
    }

    private static function termIdentifier(): array {
        return [
            'term_id' => [
                'type'        => 'integer',
                'description' => 'ID of the term (language version).',
            ],
        ];
    }

    private static function keyphraseProperties(): array {
        return [
            'focus_keyphrase'    => [
                'type'        => 'string',
                'description' => 'The focus keyphrase. An empty string clears it.',
            ],
            'keyphrase_synonyms' => [
                'type'        => 'array',
                'items'       => ['type' => 'string'],
                'description' => 'All synonyms of the focus keyphrase; replaces the current ones. An empty list clears them.',
            ],
            'related_keyphrases' => [
                'type'        => 'array',
                'maxItems'    => self::MAX_RELATED,
                'items'       => [
                    'type'                 => 'object',
                    'properties'           => [
                        'keyphrase' => ['type' => 'string'],
                        'synonyms'  => [
                            'type'  => 'array',
                            'items' => ['type' => 'string'],
                        ],
                    ],
                    'required'             => ['keyphrase'],
                    'additionalProperties' => false,
                ],
                'description' => 'All related keyphrases with their synonyms; replaces the current ones, so include those to keep. An empty list clears them.',
            ],
        ];
    }

    private static function inputSchema(array $identifier, array $properties = []): array {
        return [
            'type'                 => 'object',
            'properties'           => $identifier + $properties,
            'required'             => array_keys($identifier),
            'additionalProperties' => false,
        ];
    }

    private static function outputSchema(): array {
        $synonyms = [
            'type'  => 'array',
            'items' => ['type' => 'string'],
        ];

        return [
            'type'       => 'object',
            'properties' => [
                'id'                 => ['type' => 'integer'],
                'focus_keyphrase'    => ['type' => 'string'],
                'keyphrase_synonyms' => $synonyms,
                'related_keyphrases' => [
                    'type'  => 'array',
                    'items' => [
                        'type'       => 'object',
                        'properties' => [
                            'keyphrase' => ['type' => 'string'],
                            'synonyms'  => $synonyms,
                        ],
                    ],
                ],
                'synonyms_supported' => [
                    'type'        => 'boolean',
                    'description' => 'Whether Yoast SEO Premium is active, which synonyms and related keyphrases need.',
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
