<?php
namespace ContentMcpBridge\Abilities;

use ContentMcpBridge\AuditLog;
use RankMath\Redirections\Cache;
use RankMath\Redirections\DB;
use RankMath\Redirections\Redirection;
use WP_Error;

/**
 * Rank Math redirections: list, create and trash.
 *
 * Deliberately narrower than Rank Math's own screen. Sources are exact
 * paths only (no regex/contains patterns, which can swallow whole
 * sections of a site), the homepage can't be a source, and the
 * destination has to stay on this site unless the project opts in
 * through the content_mcp_bridge_allow_external_redirects filter — an
 * MCP client that can point any URL at any other domain is an open
 * redirect waiting for a prompt injection.
 */
class Redirects implements AbilityGroup {
    private const CAPABILITY = 'rank_math_redirections';

    private const STATUS_CODES = [301, 302, 307];

    public function registerReadOnly(): void {
        wp_register_ability('content-mcp-bridge/list-redirects', [
            'label'               => 'List redirects',
            'description'         => 'Lists Rank Math redirections, newest first. Use search to check whether a URL is already redirected (matches source and destination).',
            'category'            => 'content-mcp-bridge',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'search'   => [
                        'type'        => 'string',
                        'description' => 'Text to look for in the source path or destination URL.',
                    ],
                    'status'   => [
                        'type'        => 'string',
                        'enum'        => ['any', 'active', 'inactive', 'trashed'],
                        'description' => 'Defaults to any, which leaves trashed redirects out.',
                    ],
                    'page'     => [
                        'type'    => 'integer',
                        'minimum' => 1,
                    ],
                    'per_page' => [
                        'type'    => 'integer',
                        'minimum' => 1,
                        'maximum' => 100,
                    ],
                ],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'redirects' => [
                        'type'  => 'array',
                        'items' => ['type' => 'object'],
                    ],
                    'total'     => ['type' => 'integer'],
                ],
            ],
            'execute_callback'    => [$this, 'listRedirects'],
            'permission_callback' => [$this, 'canManage'],
            'meta'                => [
                'annotations' => [
                    'readonly'    => true,
                    'destructive' => false,
                    'idempotent'  => true,
                ],
                'mcp'         => [
                    'public' => true,
                    'type'   => 'tool',
                ],
            ],
        ]);
    }

    public function registerWrite(): void {
        wp_register_ability('content-mcp-bridge/create-redirect', [
            'label'               => 'Create redirect',
            'description'         => 'Creates a Rank Math redirect (301 by default) from one exact path on this site to another URL on this site. If an active redirect already exists for the same source, its destination is updated instead. The redirect takes over the source URL even if a live page still exists there.',
            'category'            => 'content-mcp-bridge',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'source'              => [
                        'type'        => 'string',
                        'description' => 'Old URL to redirect from: a path relative to the site home (/old-article/) or a full URL on this site. The homepage cannot be redirected.',
                    ],
                    'destination'         => [
                        'type'        => 'string',
                        'description' => 'URL to redirect to: a path relative to the site home or a full URL on this site. Give either this or destination_post_id.',
                    ],
                    'destination_post_id' => [
                        'type'        => 'integer',
                        'description' => 'ID of a published post to redirect to; its current permalink is stored as the destination.',
                    ],
                    'status_code'         => [
                        'type'        => 'integer',
                        'enum'        => self::STATUS_CODES,
                        'description' => 'HTTP status. Defaults to 301 (permanent).',
                    ],
                ],
                'required'             => ['source'],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'id'               => ['type' => 'integer'],
                    'source'           => ['type' => 'string'],
                    'destination'      => ['type' => 'string'],
                    'status_code'      => ['type' => 'integer'],
                    'updated_existing' => ['type' => 'boolean'],
                    'source_post_id'   => [
                        'type'        => 'integer',
                        'description' => 'ID of a post still live at the source URL, 0 if none. Visitors to it are now redirected.',
                    ],
                ],
            ],
            'execute_callback'    => AuditLog::wrap('content-mcp-bridge/create-redirect', [$this, 'createRedirect']),
            'permission_callback' => [$this, 'canManage'],
            'meta'                => [
                'annotations' => [
                    'readonly'    => false,
                    'destructive' => false,
                    'idempotent'  => true,
                ],
                'mcp'         => [
                    'public' => true,
                    'type'   => 'tool',
                ],
            ],
        ]);

        wp_register_ability('content-mcp-bridge/trash-redirect', [
            'label'               => 'Trash redirect',
            'description'         => 'Moves a Rank Math redirect to the redirections trash, so it stops redirecting. It can be restored from Rank Math → Redirections in wp-admin.',
            'category'            => 'content-mcp-bridge',
            'input_schema'        => [
                'type'                 => 'object',
                'properties'           => [
                    'redirect_id' => [
                        'type'        => 'integer',
                        'description' => 'ID of the redirect, from list-redirects or create-redirect.',
                    ],
                ],
                'required'             => ['redirect_id'],
                'additionalProperties' => false,
            ],
            'output_schema'       => [
                'type'       => 'object',
                'properties' => [
                    'id'     => ['type' => 'integer'],
                    'status' => ['type' => 'string'],
                ],
            ],
            'execute_callback'    => AuditLog::wrap('content-mcp-bridge/trash-redirect', [$this, 'trashRedirect']),
            'permission_callback' => [$this, 'canManage'],
            'meta'                => [
                'annotations' => [
                    'readonly'    => false,
                    'destructive' => true,
                    'idempotent'  => true,
                ],
                'mcp'         => [
                    'public' => true,
                    'type'   => 'tool',
                ],
            ],
        ]);
    }

    public function canManage(): bool {
        return current_user_can(self::CAPABILITY);
    }

    public function listRedirects(array $input) {
        $result = DB::get_redirections([
            'search' => sanitize_text_field((string)(    $input['search'] ?? ''    )),
            'status' => (string)(    $input['status'] ?? 'any'    ),
            'paged'  => max(1, (int)(    $input['page'] ?? 1    )),
            'limit'  => min(100, max(1, (int)(    $input['per_page'] ?? 20    ))),
        ]);

        return [
            'redirects' => array_map([$this, 'formatRedirect'], (array)(    $result['redirections'] ?? []    )),
            'total'     => (int)(    $result['count'] ?? 0    ),
        ];
    }

    public function createRedirect(array $input) {
        $statusCode = (int)(    $input['status_code'] ?? 301    );

        if (!in_array($statusCode, self::STATUS_CODES, true)) {
            return new WP_Error('invalid_parameter', 'status_code must be 301, 302 or 307.');
        }

        $destination = $this->resolveDestination($input);

        if (is_wp_error($destination)) {
            return $destination;
        }

        // Rank Math normalises the source itself and drops it when it is
        // empty, the homepage or on another domain.
        $redirection = Redirection::from([
            'sources'     => [
                [
                    'pattern'    => (string)(    $input['source'] ?? ''    ),
                    'comparison' => 'exact',
                ],
            ],
            'url_to'      => $destination,
            'header_code' => $statusCode,
            'status'      => 'active',
        ]);

        if (!$redirection->has_sources()) {
            return new WP_Error(
                'invalid_source',
                'source must be a path or URL on this site other than the homepage.'
            );
        }

        $sources = $redirection->sources;
        $source  = (string)$sources[0]['pattern'];

        if ($this->comparable(home_url($source)) === $this->comparable($destination)) {
            return new WP_Error('redirect_loop', 'source and destination are the same URL.');
        }

        // Same lookup Rank Math's save() uses to decide between insert and update.
        $existing = DB::match_redirections_source(maybe_serialize($sources));
        $id       = (int)$redirection->save();

        if (!$id) {
            return new WP_Error('redirect_not_saved', 'Rank Math could not save the redirect.');
        }

        $sourcePost = get_post(url_to_postid(home_url($source)));

        return [
            'id'               => $id,
            'source'           => '/'.ltrim($source, '/'),
            'destination'      => $destination,
            'status_code'      => $statusCode,
            'updated_existing' => !empty($existing),
            'source_post_id'   => $sourcePost && $sourcePost->post_status === 'publish' ? $sourcePost->ID : 0, // phpcs:ignore Zend.NamingConventions.ValidVariableName
        ];
    }

    public function trashRedirect(array $input) {
        $id = (int)(    $input['redirect_id'] ?? 0    );

        if ($id < 1) {
            return new WP_Error('invalid_parameter', 'redirect_id is required.');
        }

        if (!DB::get_redirection_by_id($id)) {
            return new WP_Error('redirect_not_found', "Redirect {$id} was not found.");
        }

        if (DB::change_status([$id], 'trashed') === false) {
            return new WP_Error('redirect_not_trashed', 'Rank Math could not trash the redirect.');
        }

        Cache::purge([$id]);

        return [
            'id'     => $id,
            'status' => 'trashed',
        ];
    }

    /**
     * @return string|WP_Error
     */
    private function resolveDestination(array $input) {
        $hasUrl  = isset($input['destination']) && trim((string)$input['destination']) !== '';
        $hasPost = !empty($input['destination_post_id']);

        if ($hasUrl === $hasPost) {
            return new WP_Error('invalid_parameter', 'Give exactly one of destination or destination_post_id.');
        }

        if ($hasPost) {
            $post = PostGuard::resolve((int)$input['destination_post_id'], 'read_post');

            if (is_wp_error($post)) {
                return $post;
            }

            if ($post->post_status !== 'publish') { // phpcs:ignore Zend.NamingConventions.ValidVariableName
                return new WP_Error('destination_not_published', 'The destination post is not published.');
            }

            return (string)get_permalink($post);
        }

        $destination = trim(wp_strip_all_tags((string)$input['destination'], true));

        if (str_starts_with($destination, '/') && !str_starts_with($destination, '//')) {
            $destination = home_url($destination);
        }

        $destination = esc_url_raw($destination, ['http', 'https']);
        $host        = $destination ? $this->host($destination) : '';

        if ($host === '') {
            return new WP_Error('invalid_parameter', 'destination must be a path starting with / or a full http(s) URL.');
        }

        /**
         * Lets a project allow redirects that leave the site.
         *
         * @param bool   $allowed     Default false.
         * @param string $destination The requested destination URL.
         */
        if ($host !== $this->host(home_url()) && !apply_filters('content_mcp_bridge_allow_external_redirects', false, $destination)) {
            return new WP_Error('external_destination', 'destination must be on this site.');
        }

        return $destination;
    }

    private function host(string $url): string {
        $host = strtolower((string)wp_parse_url($url, PHP_URL_HOST));

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    /**
     * Scheme-, www-, case- and trailing-slash-insensitive form of a URL,
     * for telling whether two of them are the same address.
     */
    private function comparable(string $url): string {
        $path  = trim(urldecode((string)wp_parse_url($url, PHP_URL_PATH)), '/');
        $query = (string)wp_parse_url($url, PHP_URL_QUERY);

        return strtolower($this->host($url).'/'.$path.($query !== '' ? '?'.$query : ''));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function formatRedirect(array $row): array {
        $sources = maybe_unserialize($row['sources'] ?? []);

        return [
            'id'            => (int)(    $row['id'] ?? 0    ),
            'sources'       => array_map(static function ($source): array {
                return [
                    'pattern'    => (string)(    $source['pattern'] ?? ''    ),
                    'comparison' => (string)(    $source['comparison'] ?? 'exact'    ),
                ];
            }, is_array($sources) ? array_values($sources) : []),
            'destination'   => (string)(    $row['url_to'] ?? ''    ),
            'status_code'   => (int)(    $row['header_code'] ?? 0    ),
            'status'        => (string)(    $row['status'] ?? ''    ),
            'hits'          => (int)(    $row['hits'] ?? 0    ),
            'created'       => (string)(    $row['created'] ?? ''    ),
            'last_accessed' => (string)(    $row['last_accessed'] ?? ''    ),
        ];
    }
}
