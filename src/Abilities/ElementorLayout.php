<?php
namespace ContentMcpBridge\Abilities;

use ContentMcpBridge\AuditLog;
use WP_Error;
use WP_Post;

/**
 * MCP abilities for the structure of an Elementor page: which blocks it
 * holds, adding a widget, configuring one, moving it and deleting it.
 *
 * The text abilities in Elementor deliberately reach only human-readable
 * strings. Building a page needs more than that — an image, a link, a
 * switch — so these abilities write whole settings, but only ones the
 * element's own class registers as controls, each cleaned according to its
 * control type. A setting Elementor does not know for that widget is
 * refused rather than stored, so a typo cannot leave junk in the tree, and
 * the settings that carry raw code stay out of reach altogether.
 */
class ElementorLayout implements AbilityGroup {
    /**
     * Settings that are never written here: raw HTML, CSS and attribute
     * strings would let whoever drives the MCP connection put script on
     * the site, and dynamic tags are an encoded format that the cleaning
     * below would corrupt.
     */
    private const BLOCKED_SETTINGS = [
        'html',
        'custom_css',
        'custom_attributes',
        '_attributes',
        '__dynamic__',
    ];

    /** Controls that only decorate the editor panel and hold no value. */
    private const UI_CONTROL_TYPES = [
        'section',
        'tab',
        'tabs',
        'heading',
        'divider',
        'raw_html',
        'notice',
        'alert',
        'deprecated_notice',
        'button',
    ];

    private const POSITIONS = ['before', 'after', 'inside_start', 'inside_end'];

    public function registerReadOnly(): void {
        $this->registerAbility(
            'get-elementor-structure',
            'Get Elementor structure',
            'Returns the block outline of an Elementor page: every container, section, column and widget with its id, type and a short text preview, nested as on the page. Pass element_id to also get the full settings of one element. Use the ids with add-, update-, move- and delete-elementor-element.',
            [
                'post_id'    => [
                    'type'        => 'integer',
                    'description' => 'ID of the post (language version) to read.',
                ],
                'element_id' => [
                    'type'        => 'string',
                    'description' => 'Optional. Id of one element whose full settings should be returned as well.',
                ],
            ],
            ['post_id'],
            [
                'id'       => ['type' => 'integer'],
                'elements' => ['type' => 'array'],
                'element'  => ['type' => 'object'],
            ],
            'getStructure',
            true
        );

        $this->registerAbility(
            'list-elementor-widgets',
            'List Elementor widgets',
            'Without arguments, lists the widget types registered on this site (name and title), including the theme\'s own widgets. With widget, lists the settings that widget accepts: name, control type, label, default and allowed options. Call this before add-elementor-element or update-elementor-element to learn the setting names.',
            [
                'widget' => [
                    'type'        => 'string',
                    'description' => 'Optional. Widget name, e.g. "heading" or "vt-media-content", or "container" for the layout container.',
                ],
                'tab'    => [
                    'type'        => 'string',
                    'enum'        => ['content', 'style', 'advanced', 'all'],
                    'description' => 'Which panel tab of the widget to list settings for. Defaults to "content", which is what a new block normally needs.',
                ],
            ],
            [],
            [
                'widgets'  => ['type' => 'array'],
                'widget'   => ['type' => 'string'],
                'settings' => ['type' => 'array'],
            ],
            'listWidgets',
            true
        );
    }

    public function registerWrite(): void {
        $this->registerAbility(
            'add-elementor-element',
            'Add Elementor element',
            'Adds a new widget (or an empty container) to an Elementor page and returns its id. Place it relative to an existing element with target_id and position; without target_id it goes to the end of the page. A widget placed at the top level of the page is wrapped in a new container automatically. Call list-elementor-widgets with the widget name first to learn its settings, and get-elementor-structure to find the target id.',
            [
                'post_id'           => [
                    'type'        => 'integer',
                    'description' => 'ID of the post (language version) to add to.',
                ],
                'type'              => [
                    'type'        => 'string',
                    'description' => 'Widget name as list-elementor-widgets reports it, e.g. "vt-media-content", or "container" for an empty layout container.',
                ],
                'settings_json'     => [
                    'type'        => 'string',
                    'description' => 'Optional. The widget settings as a JSON object, e.g. {"title":"Day one","text":"<p>…</p>","image":{"id":123},"link":{"url":"/plan/"},"reverse":true}. Image settings take {"id": attachment id}, link settings {"url": "…", "is_external": true}, switches true/false, repeating settings an array of row objects.',
                ],
                'target_id'         => [
                    'type'        => 'string',
                    'description' => 'Optional. Id of an existing element to place the new one next to or inside.',
                ],
                'position'          => [
                    'type'        => 'string',
                    'enum'        => self::POSITIONS,
                    'description' => 'Where to put it relative to target_id: "before" or "after" it, or "inside_start" / "inside_end" of a container or column. Defaults to "inside_end" for a container or column target and "after" for any other.',
                ],
                'create_if_missing' => [
                    'type'        => 'boolean',
                    'description' => 'Set true to start an Elementor layout on a post that has none yet. The post then renders its Elementor layout instead of its plain body content, so only use it on a post meant to be built with Elementor.',
                ],
            ],
            ['post_id', 'type'],
            [
                'id'         => ['type' => 'integer'],
                'element_id' => ['type' => 'string'],
                'parent_id'  => ['type' => 'string'],
                'wrapped_in' => ['type' => 'string'],
            ],
            'addElement',
            false
        );

        $this->registerAbility(
            'update-elementor-element',
            'Update Elementor element',
            'Changes settings of one existing Elementor element. Only the settings given are changed; the others stay as they are. A setting given as null is reset to the widget\'s default. Call list-elementor-widgets with the widget name to learn the setting names, and get-elementor-structure with element_id to see the current values.',
            [
                'post_id'       => [
                    'type'        => 'integer',
                    'description' => 'ID of the post (language version) to update.',
                ],
                'element_id'    => [
                    'type'        => 'string',
                    'description' => 'Id of the element, as get-elementor-structure returns it.',
                ],
                'settings_json' => [
                    'type'        => 'string',
                    'description' => 'The settings to change as a JSON object, in the same form as for add-elementor-element. A repeating setting is replaced as a whole, so send all of its rows.',
                ],
            ],
            ['post_id', 'element_id', 'settings_json'],
            [
                'id'         => ['type' => 'integer'],
                'element_id' => ['type' => 'string'],
                'settings'   => ['type' => 'object'],
            ],
            'updateElement',
            false
        );

        $this->registerAbility(
            'move-elementor-element',
            'Move Elementor element',
            'Moves an existing Elementor element, with everything inside it, to another place on the same page.',
            [
                'post_id'    => [
                    'type'        => 'integer',
                    'description' => 'ID of the post (language version) to update.',
                ],
                'element_id' => [
                    'type'        => 'string',
                    'description' => 'Id of the element to move.',
                ],
                'target_id'  => [
                    'type'        => 'string',
                    'description' => 'Id of the element to place it next to or inside.',
                ],
                'position'   => [
                    'type'        => 'string',
                    'enum'        => self::POSITIONS,
                    'description' => 'Where to put it relative to target_id: "before" or "after" it, or "inside_start" / "inside_end" of a container or column. Defaults to "inside_end" for a container or column target and "after" for any other.',
                ],
            ],
            ['post_id', 'element_id', 'target_id'],
            [
                'id'         => ['type' => 'integer'],
                'element_id' => ['type' => 'string'],
                'parent_id'  => ['type' => 'string'],
                'wrapped_in' => ['type' => 'string'],
            ],
            'moveElement',
            false
        );

        $this->registerAbility(
            'delete-elementor-element',
            'Delete Elementor element',
            'Removes one element from an Elementor page. An element that holds other elements (a container, section or column) is only removed together with them when include_children is true.',
            [
                'post_id'          => [
                    'type'        => 'integer',
                    'description' => 'ID of the post (language version) to update.',
                ],
                'element_id'       => [
                    'type'        => 'string',
                    'description' => 'Id of the element to remove.',
                ],
                'include_children' => [
                    'type'        => 'boolean',
                    'description' => 'Set true to remove an element together with everything inside it.',
                ],
            ],
            ['post_id', 'element_id'],
            [
                'id'      => ['type' => 'integer'],
                'removed' => ['type' => 'integer'],
            ],
            'deleteElement',
            false,
            true
        );
    }

    /**
     * @param array<string, mixed> $properties
     * @param string[]             $required
     * @param array<string, mixed> $output
     */
    private function registerAbility(
        string $name,
        string $label,
        string $description,
        array $properties,
        array $required,
        array $output,
        string $method,
        bool $readOnly,
        bool $destructive = false
    ): void {
        $id          = 'content-mcp-bridge/'.$name;
        $inputSchema = [
            'type'                 => 'object',
            'properties'           => $properties,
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
            'output_schema'       => [
                'type'       => 'object',
                'properties' => $output,
            ],
            'execute_callback'    => AuditLog::wrap($id, [$this, $method]),
            'permission_callback' => function (): bool {
                return current_user_can('edit_posts');
            },
            'meta'                => [
                'annotations' => [
                    'readonly'    => $readOnly,
                    'destructive' => $destructive,
                    'idempotent'  => $readOnly,
                ],
                'mcp'         => [
                    'public' => true,
                    'type'   => 'tool',
                ],
            ],
        ]);
    }

    /**
     * @param array<string, mixed>|null $input
     * @return array<string, mixed>|WP_Error
     */
    public function getStructure($input) {
        $input = is_array($input) ? $input : [];
        $post  = PostGuard::resolve((int)(    $input['post_id'] ?? 0    ));

        if (is_wp_error($post)) {
            return $post;
        }

        $tree = ElementorTree::read($post->ID);

        if (is_wp_error($tree)) {
            return $tree;
        }

        $result = [
            'id'       => $post->ID,
            'elements' => $this->outline($tree),
        ];

        $elementId = trim((string)(    $input['element_id'] ?? ''    ));

        if ($elementId !== '') {
            $path = $this->findPath($tree, $elementId);

            if ($path === null) {
                return $this->unknownElement($elementId, $post->ID);
            }

            $element = $this->elementAt($tree, $path);

            $result['element'] = [
                'id'       => $elementId,
                'type'     => (string)(    $element['elType'] ?? ''    ),
                'widget'   => (string)(    $element['widgetType'] ?? ''    ),
                'settings' => (object)(    is_array($element['settings'] ?? null) ? $element['settings'] : []    ),
            ];
        }

        return $result;
    }

    /**
     * @param array<string, mixed>|null $input
     * @return array<string, mixed>|WP_Error
     */
    public function listWidgets($input) {
        $input  = is_array($input) ? $input : [];
        $widget = trim((string)(    $input['widget'] ?? ''    ));

        if ($widget === '') {
            $types = $this->widgetTypes();

            if (is_wp_error($types)) {
                return $types;
            }

            $widgets = [];

            foreach ($types as $name => $type) {
                $widgets[] = [
                    'name'       => (string)$name,
                    'title'      => (string)$type->get_title(),
                    'categories' => array_values((array)$type->get_categories()),
                ];
            }

            return ['widgets' => $widgets];
        }

        $controls = $this->controlsFor($widget === 'container' ? 'container' : 'widget', $widget);

        if (is_wp_error($controls)) {
            return $controls;
        }

        $tab      = (string)(    $input['tab'] ?? 'content'    );
        $settings = [];

        foreach ($controls as $name => $control) {
            if (!is_array($control) || !$this->isWritable((string)$name, $control)) {
                continue;
            }

            if ($tab !== 'all' && ($control['tab'] ?? 'content') !== $tab) {
                continue;
            }

            $settings[] = $this->describeControl((string)$name, $control);
        }

        return [
            'widget'   => $widget,
            'settings' => $settings,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public function addElement(array $input) {
        $post = PostGuard::resolve((int)(    $input['post_id'] ?? 0    ));

        if (is_wp_error($post)) {
            return $post;
        }

        $type = trim((string)(    $input['type'] ?? ''    ));

        if ($type === '') {
            return new WP_Error('missing_type', 'type is required: a widget name from list-elementor-widgets, or "container".');
        }

        $isContainer = $type === 'container';
        $controls    = $this->controlsFor($isContainer ? 'container' : 'widget', $type);

        if (is_wp_error($controls)) {
            return $controls;
        }

        $settings = $this->decodeSettings($input['settings_json'] ?? '', true);

        if (is_wp_error($settings)) {
            return $settings;
        }

        $settings = $this->sanitizeSettings($settings, $controls);

        if (is_wp_error($settings)) {
            return $settings;
        }

        $tree  = ElementorTree::read($post->ID);
        $isNew = false;

        if (is_wp_error($tree)) {
            if ($tree->get_error_code() !== 'not_elementor') {
                return $tree;
            }

            $startable = $this->canStartLayout($post, !empty($input['create_if_missing']));

            if (is_wp_error($startable)) {
                return $startable;
            }

            $tree  = [];
            $isNew = true;
        }

        // A null means "reset to default", which on a new element is the
        // same as not setting it at all.
        $settings = array_filter($settings, static fn ($value): bool => $value !== null);

        $element = [
            'id'       => $this->newId($tree),
            'elType'   => $isContainer ? 'container' : 'widget',
            'settings' => $settings,
            'elements' => [],
        ];

        if ($isContainer) {
            $element['isInner'] = false;
        } else {
            $element['widgetType'] = $type;
        }

        $placed = $this->place($tree, $element, trim((string)(    $input['target_id'] ?? ''    )), (string)(    $input['position'] ?? ''    ), $post->ID);

        if (is_wp_error($placed)) {
            return $placed;
        }

        $written = ElementorTree::write($post->ID, $tree);

        if (is_wp_error($written)) {
            return $written;
        }

        if ($isNew) {
            $this->markAsElementor($post);
        }

        ElementorTree::flush($post->ID);

        return [
            'id'         => $post->ID,
            'element_id' => $element['id'],
        ] + $placed;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public function updateElement(array $input) {
        $post = PostGuard::resolve((int)(    $input['post_id'] ?? 0    ));

        if (is_wp_error($post)) {
            return $post;
        }

        $elementId = trim((string)(    $input['element_id'] ?? ''    ));
        $tree      = ElementorTree::read($post->ID);

        if (is_wp_error($tree)) {
            return $tree;
        }

        $path = $this->findPath($tree, $elementId);

        if ($elementId === '' || $path === null) {
            return $this->unknownElement($elementId, $post->ID);
        }

        $element  = $this->elementAt($tree, $path);
        $elType   = (string)(    $element['elType'] ?? ''    );
        $controls = $this->controlsFor($elType, (string)(    $element['widgetType'] ?? ''    ));

        if (is_wp_error($controls)) {
            return $controls;
        }

        $changes = $this->decodeSettings($input['settings_json'] ?? '', false);

        if (is_wp_error($changes)) {
            return $changes;
        }

        $changes = $this->sanitizeSettings($changes, $controls);

        if (is_wp_error($changes)) {
            return $changes;
        }

        $settings = is_array($element['settings'] ?? null) ? $element['settings'] : [];

        foreach ($changes as $key => $value) {
            if ($value === null) {
                unset($settings[$key]);
            } else {
                $settings[$key] = $value;
            }
        }

        $target             = &$this->elementRef($tree, $path);
        $target['settings'] = $settings;
        unset($target);

        $written = ElementorTree::write($post->ID, $tree);

        if (is_wp_error($written)) {
            return $written;
        }

        ElementorTree::flush($post->ID);

        return [
            'id'         => $post->ID,
            'element_id' => $elementId,
            'settings'   => (object)$settings,
        ];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public function moveElement(array $input) {
        $post = PostGuard::resolve((int)(    $input['post_id'] ?? 0    ));

        if (is_wp_error($post)) {
            return $post;
        }

        $elementId = trim((string)(    $input['element_id'] ?? ''    ));
        $targetId  = trim((string)(    $input['target_id'] ?? ''    ));
        $tree      = ElementorTree::read($post->ID);

        if (is_wp_error($tree)) {
            return $tree;
        }

        $path = $this->findPath($tree, $elementId);

        if ($elementId === '' || $path === null) {
            return $this->unknownElement($elementId, $post->ID);
        }

        if ($targetId === '') {
            return new WP_Error('missing_target', 'target_id is required: the element to move next to or into.');
        }

        $element = $this->elementAt($tree, $path);

        if ($targetId === $elementId || $this->findPath([$element], $targetId) !== null) {
            return new WP_Error('invalid_target', 'An element cannot be moved next to or into itself.');
        }

        if (($element['elType'] ?? '') === 'column') {
            return new WP_Error('unsupported_element', 'Columns cannot be moved here: their widths depend on the section they sit in. Rearrange columns in Elementor directly.');
        }

        $formerParent = $this->parentId($tree, $path);

        $this->removeAt($tree, $path);

        $placed = $this->place($tree, $element, $targetId, (string)(    $input['position'] ?? ''    ), $post->ID);

        if (is_wp_error($placed)) {
            return $placed;
        }

        $this->pruneEmptyWrapper($tree, $formerParent);

        $written = ElementorTree::write($post->ID, $tree);

        if (is_wp_error($written)) {
            return $written;
        }

        ElementorTree::flush($post->ID);

        return [
            'id'         => $post->ID,
            'element_id' => $elementId,
        ] + $placed;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>|WP_Error
     */
    public function deleteElement(array $input) {
        $post = PostGuard::resolve((int)(    $input['post_id'] ?? 0    ));

        if (is_wp_error($post)) {
            return $post;
        }

        $elementId = trim((string)(    $input['element_id'] ?? ''    ));
        $tree      = ElementorTree::read($post->ID);

        if (is_wp_error($tree)) {
            return $tree;
        }

        $path = $this->findPath($tree, $elementId);

        if ($elementId === '' || $path === null) {
            return $this->unknownElement($elementId, $post->ID);
        }

        $element = $this->elementAt($tree, $path);
        $count   = $this->countElements([$element]);

        if ($count > 1 && empty($input['include_children'])) {
            $inside = $count - 1;

            return new WP_Error('has_children', "Element '{$elementId}' holds {$inside} other element(s). Pass include_children true to remove it together with them.");
        }

        if (($element['elType'] ?? '') === 'column') {
            return new WP_Error('unsupported_element', 'Columns cannot be removed here: the remaining columns would keep their old widths. Remove columns in Elementor directly.');
        }

        $formerParent = $this->parentId($tree, $path);

        $this->removeAt($tree, $path);
        $this->pruneEmptyWrapper($tree, $formerParent);

        $written = ElementorTree::write($post->ID, $tree);

        if (is_wp_error($written)) {
            return $written;
        }

        ElementorTree::flush($post->ID);

        return [
            'id'      => $post->ID,
            'removed' => $count,
        ];
    }

    /**
     * Puts an element into the tree relative to a target, wrapping a widget
     * that would otherwise land where Elementor does not allow one: the
     * page's top level only holds containers and sections.
     *
     * @param array<int, mixed>    $tree
     * @param array<string, mixed> $element
     * @return array<string, string>|WP_Error
     */
    private function place(array &$tree, array $element, string $targetId, string $position, int $postId) {
        if ($position !== '' && !in_array($position, self::POSITIONS, true)) {
            return new WP_Error('invalid_position', "position must be one of: ".implode(', ', self::POSITIONS).'.');
        }

        $isWidget = ($element['elType'] ?? '') === 'widget';

        if ($targetId === '') {
            if ($position !== '') {
                return new WP_Error('missing_target', 'position needs a target_id to be relative to.');
            }

            $parentPath = [];
            $index      = count($tree);
        } else {
            $targetPath = $this->findPath($tree, $targetId);

            if ($targetPath === null) {
                return $this->unknownElement($targetId, $postId);
            }

            $target     = $this->elementAt($tree, $targetPath);
            $targetType = (string)(    $target['elType'] ?? ''    );
            $holds      = in_array($targetType, ['container', 'column'], true);

            if ($position === '') {
                $position = $holds ? 'inside_end' : 'after';
            }

            if ($position === 'inside_start' || $position === 'inside_end') {
                if ($targetType === 'section') {
                    $columns = implode(', ', array_filter(array_map(
                        static fn ($column): string => is_array($column) ? (string)(    $column['id'] ?? ''    ) : '',
                        (array)(    $target['elements'] ?? []    )
                    )));

                    return new WP_Error('invalid_target', "'{$targetId}' is a section; place the element inside one of its columns instead: {$columns}.");
                }

                if (!$holds) {
                    return new WP_Error('invalid_target', "'{$targetId}' is a {$targetType} and cannot hold other elements. Use position \"before\" or \"after\".");
                }

                $parentPath = $targetPath;
                $index      = $position === 'inside_start' ? 0 : count((array)(    $target['elements'] ?? []    ));
            } else {
                $parentPath = array_slice($targetPath, 0, -1);
                $index      = (int)end($targetPath) + ($position === 'after' ? 1 : 0);
            }
        }

        $parent     = $parentPath === [] ? null : $this->elementAt($tree, $parentPath);
        $parentType = $parent === null ? 'root' : (string)(    $parent['elType'] ?? ''    );
        $result     = ['parent_id' => $parent === null ? '' : (string)(    $parent['id'] ?? ''    )];

        if ($parentType === 'section') {
            return new WP_Error('invalid_target', "'{$targetId}' is a column, so only another column can sit beside it. Use position \"inside_start\" or \"inside_end\" to place the element in the column.");
        }

        if (!$isWidget && $parentType === 'column') {
            return new WP_Error('invalid_target', 'A container cannot be placed inside a column. Place it at the top level of the page or inside another container.');
        }

        if ($isWidget && $parentType === 'root') {
            $element              = $this->wrap($element, $tree);
            $result['wrapped_in'] = (string)$element['id'];
            $result['parent_id']  = $element['elType'] === 'section'
                ? (string)$element['elements'][0]['id']
                : (string)$element['id'];
        }

        $children = &$this->childrenRef($tree, $parentPath);
        array_splice($children, $index, 0, [$element]);
        unset($children);

        return $result;
    }

    /**
     * Wraps a widget in the kind of top-level element the page already
     * uses: a container on flexbox-container sites, a one-column section
     * on older ones.
     *
     * @param array<string, mixed> $widget
     * @param array<int, mixed>    $tree
     * @return array<string, mixed>
     */
    private function wrap(array $widget, array $tree): array {
        // The widget is not in the tree yet, so its id has to be kept out
        // of the way of the wrapper ids by hand.
        $taken = [$widget];

        if ($this->usesContainers($tree)) {
            return [
                'id'       => $this->newId(array_merge($tree, $taken)),
                'elType'   => 'container',
                'settings' => [],
                'elements' => [$widget],
                'isInner'  => false,
            ];
        }

        $column = [
            'id'       => $this->newId(array_merge($tree, $taken)),
            'elType'   => 'column',
            'settings' => ['_column_size' => 100, '_inline_size' => null],
            'elements' => [$widget],
            'isInner'  => false,
        ];

        return [
            'id'       => $this->newId(array_merge($tree, [$column])),
            'elType'   => 'section',
            'settings' => [],
            'elements' => [$column],
            'isInner'  => false,
        ];
    }

    /**
     * @param array<int, mixed> $tree
     */
    private function usesContainers(array $tree): bool {
        foreach ($tree as $element) {
            if (is_array($element) && ($element['elType'] ?? '') === 'section') {
                return false;
            }

            if (is_array($element) && ($element['elType'] ?? '') === 'container') {
                return true;
            }
        }

        try {
            return (bool)\Elementor\Plugin::$instance->experiments->is_feature_active('container');
        } catch (\Throwable $error) {
            return true;
        }
    }

    /**
     * Whether a post without Elementor data may be given some. Switching a
     * post to Elementor replaces what visitors see of its body content, so
     * it takes an explicit flag and a post type Elementor is enabled for.
     *
     * @return true|WP_Error
     */
    private function canStartLayout(WP_Post $post, bool $requested) {
        if (!$requested) {
            return new WP_Error('not_elementor', "Post {$post->ID} has no Elementor content yet. Pass create_if_missing true to start an Elementor layout on it; the post will then render that layout instead of its plain body content.");
        }

        if (!post_type_supports($post->post_type, 'elementor')) { // phpcs:ignore Zend.NamingConventions.ValidVariableName
            return new WP_Error('elementor_not_supported', "Elementor is not enabled for the '{$post->post_type}' post type (Elementor → Settings → Post Types).");
        }

        return true;
    }

    private function markAsElementor(WP_Post $post): void {
        update_post_meta($post->ID, '_elementor_edit_mode', 'builder');

        if (!get_post_meta($post->ID, '_elementor_template_type', true)) {
            update_post_meta($post->ID, '_elementor_template_type', $post->post_type === 'page' ? 'wp-page' : 'wp-post'); // phpcs:ignore Zend.NamingConventions.ValidVariableName
        }

        if (defined('ELEMENTOR_VERSION')) {
            update_post_meta($post->ID, '_elementor_version', ELEMENTOR_VERSION);
        }
    }

    /**
     * @param mixed $raw
     * @return array<string, mixed>|WP_Error
     */
    private function decodeSettings($raw, bool $optional) {
        $raw = trim((string)$raw);

        if ($raw === '') {
            return $optional ? [] : new WP_Error('invalid_settings', 'settings_json is required: a JSON object of setting names and values.');
        }

        $settings = json_decode($raw, true);

        if (!is_array($settings) || ($settings !== [] && array_is_list($settings))) {
            return new WP_Error('invalid_settings', 'settings_json must be a JSON object of setting names and values, e.g. {"title":"Day one"}.');
        }

        return $settings;
    }

    /**
     * Keeps only settings the element registers as controls and cleans each
     * value by its control type. A null value is passed through as null so
     * the caller can drop the setting.
     *
     * @param array<string, mixed> $values
     * @param array<string, mixed> $controls
     * @return array<string, mixed>|WP_Error
     */
    private function sanitizeSettings(array $values, array $controls) {
        $clean = [];

        foreach ($values as $key => $value) {
            $key = (string)$key;

            if (in_array($key, self::BLOCKED_SETTINGS, true)) {
                return new WP_Error('blocked_setting', "Setting '{$key}' holds raw code or dynamic tags and cannot be written over MCP. Set it in Elementor directly.");
            }

            if ($key === '__globals__') {
                if (!is_array($value)) {
                    return new WP_Error('invalid_value', "'__globals__' takes an object of setting names and global ids.");
                }

                $clean[$key] = $this->cleanDeep($value);
                continue;
            }

            $control = $controls[$key] ?? null;

            if (!is_array($control) || !$this->isWritable($key, $control)) {
                return new WP_Error('unknown_setting', "This element has no setting '{$key}'. Call list-elementor-widgets with the widget name (and tab \"all\" for style and advanced settings) to see the settings it accepts.");
            }

            if ($value === null) {
                $clean[$key] = null;
                continue;
            }

            $value = $this->sanitizeValue($key, $value, $control);

            if (is_wp_error($value)) {
                return $value;
            }

            $clean[$key] = $value;
        }

        return $clean;
    }

    /**
     * @param mixed                $value
     * @param array<string, mixed> $control
     * @return mixed|WP_Error
     */
    private function sanitizeValue(string $key, $value, array $control) {
        $type = (string)(    $control['type'] ?? ''    );

        switch ($type) {
            case 'text':
                if (!is_scalar($value)) {
                    return new WP_Error('invalid_value', "Setting '{$key}' takes a text string.");
                }

                return sanitize_text_field((string)$value);

            case 'textarea':
            case 'wysiwyg':
                if (!is_scalar($value)) {
                    return new WP_Error('invalid_value', "Setting '{$key}' takes a text string.");
                }

                return wp_kses_post((string)$value);

            case 'switcher':
                if (is_bool($value)) {
                    return $value ? (string)(    $control['return_value'] ?? 'yes'    ) : '';
                }

                return sanitize_text_field((string)(    is_scalar($value) ? $value : ''    ));

            case 'url':
                return $this->sanitizeUrl($key, $value);

            case 'media':
                return $this->sanitizeMedia($key, $value);

            case 'gallery':
                if (!is_array($value) || !array_is_list($value)) {
                    return new WP_Error('invalid_value', "Setting '{$key}' takes an array of images, each {\"id\": attachment id}.");
                }

                $images = [];

                foreach ($value as $image) {
                    $image = $this->sanitizeMedia($key, $image);

                    if (is_wp_error($image)) {
                        return $image;
                    }

                    $images[] = $image;
                }

                return $images;

            case 'repeater':
                return $this->sanitizeRows($key, $value, $control);
        }

        // Selects, colours, numbers, sliders, dimensions, icons and the
        // like: short machine values with no markup in them.
        return is_array($value) ? $this->cleanDeep($value) : $this->cleanScalar($value);
    }

    /**
     * @param mixed $value
     * @return array<string, mixed>|WP_Error
     */
    private function sanitizeUrl(string $key, $value) {
        if (is_string($value)) {
            $value = ['url' => $value];
        }

        if (!is_array($value)) {
            return new WP_Error('invalid_value', "Setting '{$key}' takes a link object, e.g. {\"url\":\"/about/\",\"is_external\":false}.");
        }

        // custom_attributes is left empty on purpose: it is a free-form
        // attribute string, the same hole the blocked settings close.
        return [
            'url'               => esc_url_raw(trim((string)(    $value['url'] ?? ''    ))),
            'is_external'       => empty($value['is_external']) ? '' : 'on',
            'nofollow'          => empty($value['nofollow']) ? '' : 'on',
            'custom_attributes' => '',
        ];
    }

    /**
     * @param mixed $value
     * @return array<string, mixed>|WP_Error
     */
    private function sanitizeMedia(string $key, $value) {
        if (is_int($value) || (is_string($value) && ctype_digit($value))) {
            $value = ['id' => (int)$value];
        }

        if (!is_array($value)) {
            return new WP_Error('invalid_value', "Setting '{$key}' takes an image object, e.g. {\"id\": 123} with a media library attachment id.");
        }

        $id  = absint($value['id'] ?? 0);
        $url = esc_url_raw(trim((string)(    $value['url'] ?? ''    )));

        if ($id) {
            $attachmentUrl = wp_get_attachment_url($id);

            if (!$attachmentUrl) {
                return new WP_Error('unknown_attachment', "Setting '{$key}': there is no media library attachment with id {$id}.");
            }

            $url = (string)$attachmentUrl;
        }

        $media = [
            'id'  => $id ?: '',
            'url' => $url,
        ];

        foreach (['alt', 'size', 'source'] as $extra) {
            if (isset($value[$extra]) && is_scalar($value[$extra])) {
                $media[$extra] = sanitize_text_field((string)$value[$extra]);
            }
        }

        return $media;
    }

    /**
     * @param mixed                $value
     * @param array<string, mixed> $control
     * @return array<int, array<string, mixed>>|WP_Error
     */
    private function sanitizeRows(string $key, $value, array $control) {
        if (!is_array($value) || !array_is_list($value)) {
            return new WP_Error('invalid_value', "Setting '{$key}' repeats, so it takes an array of row objects.");
        }

        // Elementor has keyed a repeater's fields by name in some versions
        // and listed them in others.
        $fields = [];

        foreach ((array)(    $control['fields'] ?? []    ) as $name => $field) {
            if (is_array($field)) {
                $fields[(string)(    $field['name'] ?? $name    )] = $field;
            }
        }

        $rows = [];

        foreach ($value as $row) {
            if (!is_array($row)) {
                return new WP_Error('invalid_value', "Each row of '{$key}' must be an object of that row's settings.");
            }

            $rowId = (string)(    $row['_id'] ?? ''    );
            unset($row['_id']);

            $clean = $this->sanitizeSettings($row, $fields);

            if (is_wp_error($clean)) {
                return $clean;
            }

            $clean        = array_filter($clean, static fn ($item): bool => $item !== null);
            $clean['_id'] = preg_match('/^[a-f0-9]{7}$/', $rowId) ? $rowId : $this->randomId();
            $rows[]       = $clean;
        }

        return $rows;
    }

    /**
     * @param array<mixed> $value
     * @return array<mixed>
     */
    private function cleanDeep(array $value): array {
        $clean = [];

        foreach ($value as $key => $item) {
            $key         = is_int($key) ? $key : sanitize_text_field((string)$key);
            $clean[$key] = is_array($item) ? $this->cleanDeep($item) : $this->cleanScalar($item);
        }

        return $clean;
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    private function cleanScalar($value) {
        if (is_string($value)) {
            return sanitize_text_field($value);
        }

        return is_scalar($value) || $value === null ? $value : '';
    }

    /**
     * @param array<string, mixed> $control
     */
    private function isWritable(string $name, array $control): bool {
        $type = (string)(    $control['type'] ?? ''    );

        return $type !== ''
            && $type !== 'code'
            && !in_array($type, self::UI_CONTROL_TYPES, true)
            && !in_array($name, self::BLOCKED_SETTINGS, true);
    }

    /**
     * @param array<string, mixed> $control
     * @return array<string, mixed>
     */
    private function describeControl(string $name, array $control): array {
        $described = [
            'name'  => $name,
            'type'  => (string)(    $control['type'] ?? ''    ),
            'label' => wp_strip_all_tags((string)(    $control['label'] ?? ''    )),
        ];

        $default = $control['default'] ?? null;

        if ($default !== null && $default !== '' && $default !== []) {
            $described['default'] = $default;
        }

        if (!empty($control['options']) && is_array($control['options'])) {
            $described['options'] = array_map('strval', array_keys($control['options']));
        }

        if (($control['type'] ?? '') === 'repeater') {
            $described['row_settings'] = [];

            foreach ((array)(    $control['fields'] ?? []    ) as $fieldName => $field) {
                $fieldName = (string)(    is_array($field) ? ($field['name'] ?? $fieldName) : $fieldName    );

                if (is_array($field) && $fieldName !== '_id' && $this->isWritable($fieldName, $field)) {
                    $described['row_settings'][] = $this->describeControl($fieldName, $field);
                }
            }
        }

        return $described;
    }

    /**
     * @return array<string, object>|WP_Error
     */
    private function widgetTypes() {
        if (!class_exists('\Elementor\Plugin')) {
            return new WP_Error('elementor_missing', 'Elementor is not active.');
        }

        try {
            return (array)\Elementor\Plugin::$instance->widgets_manager->get_widget_types();
        } catch (\Throwable $error) {
            return new WP_Error('elementor_error', 'Elementor could not list its widgets: '.$error->getMessage());
        }
    }

    /**
     * The controls an element of this type registers, straight from its
     * own class, so the theme's and other plugins' widgets are covered
     * without this plugin knowing about them.
     *
     * @return array<string, mixed>|WP_Error
     */
    private function controlsFor(string $elType, string $widgetType) {
        if (!class_exists('\Elementor\Plugin')) {
            return new WP_Error('elementor_missing', 'Elementor is not active.');
        }

        try {
            $plugin = \Elementor\Plugin::$instance;
            $type   = $elType === 'widget'
                ? $plugin->widgets_manager->get_widget_types($widgetType)
                : $plugin->elements_manager->get_element_types($elType);

            if (!is_object($type)) {
                $name = $elType === 'widget' ? $widgetType : $elType;

                return new WP_Error('unknown_widget', "There is no Elementor element type '{$name}' on this site. Call list-elementor-widgets to see the available widgets.");
            }

            $controls = $type->get_controls();
        } catch (\Throwable $error) {
            return new WP_Error('elementor_error', 'Elementor could not load the settings of this element type: '.$error->getMessage());
        }

        return is_array($controls) ? $controls : [];
    }

    /**
     * @param array<int, mixed> $elements
     * @return array<int, array<string, mixed>>
     */
    private function outline(array $elements): array {
        $outline = [];

        foreach ($elements as $element) {
            if (!is_array($element)) {
                continue;
            }

            $item = [
                'id'   => (string)(    $element['id'] ?? ''    ),
                'type' => (string)(    $element['elType'] ?? ''    ),
            ];

            if (!empty($element['widgetType'])) {
                $item['widget'] = (string)$element['widgetType'];
            }

            $preview = $this->preview($element['settings'] ?? []);

            if ($preview !== '') {
                $item['preview'] = $preview;
            }

            if (!empty($element['elements']) && is_array($element['elements'])) {
                $item['children'] = $this->outline($element['elements']);
            }

            $outline[] = $item;
        }

        return $outline;
    }

    /**
     * A few words of an element's own text, enough to tell which block on
     * the page an id stands for.
     *
     * @param mixed $settings
     */
    private function preview($settings): string {
        if (!is_array($settings)) {
            return '';
        }

        foreach (['title', 'heading', 'eyebrow', 'editor', 'text', 'description', 'title_text', 'description_text', 'caption'] as $key) {
            $value = $settings[$key] ?? null;

            if (!is_string($value)) {
                continue;
            }

            $text = trim((string)preg_replace('/\s+/', ' ', wp_strip_all_tags($value)));

            if ($text !== '') {
                return mb_strlen($text) > 80 ? mb_substr($text, 0, 80).'…' : $text;
            }
        }

        return '';
    }

    /**
     * The position of an element as the list of indexes leading to it from
     * the top of the tree.
     *
     * @param array<int, mixed> $elements
     * @param int[]             $prefix
     * @return int[]|null
     */
    private function findPath(array $elements, string $id, array $prefix = []): ?array {
        if ($id === '') {
            return null;
        }

        foreach ($elements as $index => $element) {
            if (!is_array($element)) {
                continue;
            }

            $path = array_merge($prefix, [$index]);

            if ((string)(    $element['id'] ?? ''    ) === $id) {
                return $path;
            }

            if (!empty($element['elements']) && is_array($element['elements'])) {
                $found = $this->findPath($element['elements'], $id, $path);

                if ($found !== null) {
                    return $found;
                }
            }
        }

        return null;
    }

    /**
     * @param array<int, mixed> $tree
     * @param int[]             $path
     * @return array<string, mixed>
     */
    private function elementAt(array $tree, array $path): array {
        return $this->elementRef($tree, $path);
    }

    /**
     * @param array<int, mixed> $tree
     * @param int[]             $path
     * @return array<string, mixed>
     */
    private function &elementRef(array &$tree, array $path): array {
        $index    = array_pop($path);
        $children = &$this->childrenRef($tree, $path);

        return $children[$index];
    }

    /**
     * The list of child elements at a path, by reference; the empty path
     * is the top level of the page.
     *
     * @param array<int, mixed> $tree
     * @param int[]             $path
     * @return array<int, mixed>
     */
    private function &childrenRef(array &$tree, array $path): array {
        $children = &$tree;

        foreach ($path as $index) {
            if (!isset($children[$index]['elements']) || !is_array($children[$index]['elements'])) {
                $children[$index]['elements'] = [];
            }

            $children = &$children[$index]['elements'];
        }

        return $children;
    }

    /**
     * @param array<int, mixed> $tree
     * @param int[]             $path
     */
    private function removeAt(array &$tree, array $path): void {
        $index    = array_pop($path);
        $children = &$this->childrenRef($tree, $path);

        array_splice($children, array_search($index, array_keys($children), true), 1);
    }

    /**
     * @param array<int, mixed> $tree
     * @param int[]             $path
     */
    private function parentId(array $tree, array $path): string {
        array_pop($path);

        return $path === [] ? '' : (string)(    $this->elementAt($tree, $path)['id'] ?? ''    );
    }

    /**
     * Removes the wrapper a widget leaves behind once it is moved away or
     * deleted: a container with nothing in it and no settings of its own,
     * or the one-column section around such a column. That is exactly what
     * place() creates around a top-level widget, and left in place it
     * shows up as an empty band on the page. A wrapper someone has styled
     * is kept.
     *
     * @param array<int, mixed> $tree
     */
    private function pruneEmptyWrapper(array &$tree, string $wrapperId): void {
        $path = $this->findPath($tree, $wrapperId);

        if ($path === null) {
            return;
        }

        $wrapper = $this->elementAt($tree, $path);

        if (!empty($wrapper['elements'])) {
            return;
        }

        if (($wrapper['elType'] ?? '') === 'container' && empty($wrapper['settings'])) {
            $this->removeAt($tree, $path);
            return;
        }

        if (($wrapper['elType'] ?? '') !== 'column' || count($path) < 2) {
            return;
        }

        $sectionPath = array_slice($path, 0, -1);
        $section     = $this->elementAt($tree, $sectionPath);

        if (count((array)(    $section['elements'] ?? []    )) === 1 && empty($section['settings'])) {
            $this->removeAt($tree, $sectionPath);
        }
    }

    /**
     * @param array<int, mixed> $elements
     */
    private function countElements(array $elements): int {
        $count = 0;

        foreach ($elements as $element) {
            if (is_array($element)) {
                $count += 1 + $this->countElements((array)(    $element['elements'] ?? []    ));
            }
        }

        return $count;
    }

    /**
     * @param array<int, mixed> $tree
     */
    private function newId(array $tree): string {
        do {
            $id = $this->randomId();
        } while ($this->findPath($tree, $id) !== null);

        return $id;
    }

    /** Elementor's own element ids are seven hex characters. */
    private function randomId(): string {
        return substr(bin2hex(random_bytes(4)), 0, 7);
    }

    private function unknownElement(string $elementId, int $postId): WP_Error {
        return new WP_Error('unknown_element', "No element '{$elementId}' on post {$postId}. Check the id against get-elementor-structure output.");
    }
}
