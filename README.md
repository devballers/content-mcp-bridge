# Content MCP Bridge

Exposes WordPress content-editing abilities (posts, media, taxonomy terms, ACF
fields, WooCommerce products, Rank Math and Yoast SEO, WPML or Polylang post/term/string translations (menus
WPML-only), Gravity Forms
entries) to an MCP client such as Claude, scoped to one WordPress user, a
chosen set of post types, and whichever integrations you enable.

## Trashing posts

`trash-post` moves a post or page of an enabled post type to the WordPress
trash (restorable from wp-admin; nothing is deleted permanently) and returns
the URL it had. It refuses the front page, posts page and privacy policy page,
pages that still have child pages, and sites where the trash is disabled.
Only the given language version is trashed.

## Redirects

With the **Rank Math redirections** integration enabled (needs Rank Math's
Redirections module), the AI Content Editor role gets the
`rank_math_redirections` capability and the MCP client can:

- `list-redirects` — search existing redirects by source or destination
- `create-redirect` — 301 (or 302/307) from one exact path to a URL or a
  published post (`destination_post_id`); an existing redirect for the same
  source is updated rather than duplicated
- `trash-redirect` — move a redirect to Rank Math's redirections trash

Sources are exact paths only and never the homepage. Destinations must be on
the same site; to allow external ones, return `true` from the
`content_mcp_bridge_allow_external_redirects` filter.

Together these cover moving an article: create the new post, `trash-post` the
old one, then `create-redirect` from its `previous_url` to the new post.

## Yoast SEO

Two separate integrations, enabled independently.

**Yoast SEO** (read-only) opens Yoast's own read abilities to the AI user
(which ones exist depends on the Yoast version and on the analyses enabled in
its settings) and adds one for keyphrases:

- `yoast-seo/get-post-seo-data` — SEO title, meta description, focus keyphrase
  and scores of posts, by `post_id`, `permalink` or `title`; limited to the
  enabled post types
- `yoast-seo/get-term-seo-data` — the same for a term (category, product
  category, brand) by `term_id` or `permalink`, where the taxonomy belongs to
  an enabled post type
- `yoast-seo/get-seo-scores`, `get-readability-scores`,
  `get-inclusive-language-scores` — the most recently modified posts (type
  `post` only, which has to be enabled). The only parameter is the optional
  `number_of_posts` (1–100)

- `content-mcp-bridge/get-post-keyphrases`, `get-term-keyphrases` — the focus
  keyphrase, its synonyms, and the related keyphrases with theirs
- `content-mcp-bridge/get-seo-social-images` — the Open Graph and X images of
  a post or term

**Yoast SEO editing** includes the above and adds, unless read-only mode is on:

- `yoast-seo/update-post-seo-data` — Yoast's own: SEO title, meta description,
  canonical, indexing, social and schema fields of a post of an enabled type
- `yoast-seo/update-term-seo-data` — the same for a term, by `term_id`
- `content-mcp-bridge/update-post-keyphrases`, `update-term-keyphrases` —
  `focus_keyphrase`, `keyphrase_synonyms` (a list) and/or `related_keyphrases`
  (up to four, each with its own `synonyms`). The last two need Yoast SEO
  Premium, and each list given replaces the current one
- `content-mcp-bridge/update-seo-social-images` — the Open Graph and X images
  of a post or term, as media IDs

Yoast calculates scores in the WordPress editor, so a score reflects a change
made here only after the post is opened and saved there.

The role gets capabilities of this plugin's own instead of Yoast's
`wpseo_edit_advanced_metadata` and `wpseo_manage_options`: the former would
allow writing where only reading is enabled, the latter opens Yoast's settings.

## Navigation menus

With the **Navigation menus** integration enabled, the MCP client can manage
the site's menus:

- `list-menus` — every menu with its item count, language (WPML) and theme
  locations, plus the locations the theme offers
- `get-menu` — one menu's items in display order, with parent and position
- `create-menu` — a new, empty menu
- `add-menu-item` — a link to a published post/page of an enabled post type,
  to a term, or to a custom URL; optionally nested under another item
  (`parent_id`) and at a given `position` among its siblings
- `update-menu-item` — label, custom URL, new tab, CSS classes, and moving:
  `parent_id` and/or `position`; sub-items move along
- `delete-menu-item` — removes one item (permanent; menu items have no
  trash). Its sub-items move up a level
- `set-menu-location` — shows a menu in a theme location and returns the menu
  it replaced

Deleting a whole menu stays in wp-admin. The AI Content Editor role doesn't
get `edit_theme_options` for this — the abilities check a capability of their
own, `content_mcp_bridge_manage_menus`, so the Customizer, widgets and theme
settings stay closed.

On a WPML site each menu has a language: items must link to content in the
menu's language, and locations take the default-language menu (translations
follow). `translate-menu` (WPML integration) still creates the translated
copy of a menu. Polylang assigns menus to locations per language, so
`set-menu-location` is refused there.

## Taxonomy abilities

`list-taxonomies`, `list-terms`, `create-term`, `update-term` (name, slug,
description, parent) and `delete-term` (optionally with `reassign_to`, which
moves every object of the deleted term onto another term first). On a
multilingual site each ability operates on exactly the language version whose
ID you pass; deleting a term removes only that language version. Descriptions
may contain the same HTML as posts.

## ACF field abilities

`get-post-fields` returns a post's ACF values and, as `available_fields`, every
field that applies to the post (name, type, choices, sub-fields, flexible
layouts) — including fields with no value yet, so a newly created post can be
filled in. `update-post-field` writes one field by dot-notation path and works
on posts where the field has never been saved.

## Elementor abilities

Two separate integrations, enabled independently:

**Elementor (page text content)** — `get-elementor-content` lists the text
nodes of a page and `update-elementor-text` replaces one. Nothing but text can
be reached this way.

**Elementor blocks** — builds and rearranges the page itself:

- `get-elementor-structure` — the outline of containers, sections, columns and
  widgets with their ids; with `element_id`, one element's full settings
- `list-elementor-widgets` — the widget types registered on the site, the
  theme's own included; with `widget`, the settings that widget accepts
- `add-elementor-element` — adds a widget or an empty container before, after
  or inside an existing element. A widget placed at the top level is wrapped
  in a container (or a one-column section on sites without containers).
  `create_if_missing` starts a layout on a post that has none
- `update-elementor-element` — changes settings of one element
- `move-elementor-element`, `delete-elementor-element`

Settings are checked against the controls the widget's own class registers:
an unknown setting is refused, and each value is cleaned by its control type
(text, rich text, link, image, switch, repeater rows). Settings that hold raw
code — the HTML widget's `html`, custom CSS, custom attributes — and dynamic
tags cannot be written and have to be set in Elementor.

## Translation abilities

With the **WPML** integration enabled:

- `get-post-translations` / `create-post-translation` — post and page translations
- `get-term-translations` / `create-term-translation` — taxonomy term
  translations (categories, and custom taxonomies like `destination`). Parent
  terms are resolved to their translated counterpart so hierarchy is preserved,
  and re-running updates the existing translation rather than duplicating it.
- `link-term-translations` — attaches an already existing term to another
  term's translation group under a given language, without creating anything.
  Use it to merge two terms that were created separately into one group, or
  to correct a term stored under the wrong language.
- `list-terms` with `with_translations: true` — every term in a taxonomy plus
  its per-language translation status, to find what still needs translating
- `translate-menu` — navigation menu translation

With the **WPML String Translation** integration enabled (needs the separate
WPML String Translation plugin, which stores strings in `icl_strings` rather
than in posts):

- `list-string-contexts` — the string contexts/domains on the site with counts
- `list-strings` — strings with their original value and per-language
  translation status, filterable by context, free-text search and status
  (`untranslated`, `translated`, `needs_update`)
- `translate-string` — saves a translation for one string in one language,
  through WPML's own `icl_add_string_translation()` so caches and status
  bookkeeping stay correct

With the **Polylang** integration enabled, the same translation abilities are
registered against Polylang's APIs instead: post and term translations link
through `pll_save_post_translations()` / `pll_save_term_translations()`, and
the string abilities read and write each language's `polylang_mo` store the
way the Languages → Translations screen does. Polylang strings have no
database id — `translate-string` identifies them by their original text.
`translate-menu` stays WPML-only: Polylang handles menus per language through
theme menu locations, so there is nothing to translate post-by-post.

## Site health & monitoring

`get-site-health` (always registered, read-only) returns a health report:
WordPress, PHP and database versions, installed plugins with available
updates, and checks for settings that are often wrong or forgotten at launch:

- search engines discouraged, `WP_DEBUG` on or displaying errors, file editor enabled
- placeholder admin email, published "Hello world!" / "Sample Page", default timezone
- overdue WP-Cron events, list of administrators
- Gravity Forms: forms without active notifications, notifications to
  placeholder addresses or from an address outside the site's domain, no spam
  protection, missing license key
- ACF field groups defined in code but not yet synced
- WP Rocket caching/license, Rank Math sitemap module, Imagify API key

Each check has a status of `ok`, `warning`, `critical` or `unknown`.

The same report is available to an external monitoring dashboard at
`GET /wp-json/content-mcp-bridge/v1/health`, authenticated with an
`X-Monitor-Key` header. The site generates and stores its own key on first
use; to use your own instead, set `CONTENT_MCP_BRIDGE_MONITOR_KEY` (32+
letters, digits or dashes) in `.env`, the environment, or as a
`wp-config.php` constant (an invalid value is ignored, with a warning on the
settings page). Settings → Content MCP Bridge → Monitoring shows the key in
use.

The monitor key is deliberately separate from `CONTENT_MCP_BRIDGE_KEY`: it can
only read the health report, so a dashboard holding keys for many sites can't
edit any of them.

Monitoring doesn't need MCP Adapter, so the plugin can be installed on any
site just for the dashboard. The MCP abilities and the settings page only load
when MCP Adapter is active.

### Registering with the dashboard automatically

Set both of these (environment or `wp-config.php` constants):

- `CONTENT_MCP_BRIDGE_DASHBOARD_URL`: the dashboard's base URL
- `CONTENT_MCP_BRIDGE_ENROLL_TOKEN`: the shared enroll token configured on the dashboard

The site then posts its URL, name and monitor key to `{dashboard}/api/enroll`
once a day through WP-Cron, and again right away when the monitor key
changes. Only sites whose `wp_get_environment_type()` is `production` enroll.
WordPress treats a site without `WP_ENVIRONMENT_TYPE` as production, so set
it on local and staging copies (or keep the enroll token out of their
environment). The dashboard verifies the key by calling the health route back
before storing it, and new sites wait for approval there. The settings page
shows the last attempt.

## Debug folders

To let the MCP client look at files on the server while debugging (a log
directory, a theme's source), list the folders in `CONTENT_MCP_BRIDGE_FOLDERS`.
Nothing on disk is readable until you do, and the abilities below aren't
registered at all.

```php
// wp-config.php
define('CONTENT_MCP_BRIDGE_FOLDERS', [
    'logs'  => '/var/log/my-site',
    'theme' => WP_CONTENT_DIR.'/themes/my-theme',
]);
```

```
# .env or the environment: comma-separated, name=path
CONTENT_MCP_BRIDGE_FOLDERS=logs=/var/log/my-site,theme=wp-content/themes/my-theme
```

A path without a name is named after its last segment, and a relative path is
resolved against `ABSPATH`. Settings → Content MCP Bridge → Debug Folders shows
what is in effect, including entries that were ignored and why.

- `list-files` — the configured folders, or the contents of one directory
- `read-file` — a text file by line range, or its last N lines with `tail`
  (up to 2000 lines / 256 KB per call)
- `search-files` — case-insensitive text search across a folder, optionally
  limited to a subdirectory, one file or one extension

Access is read-only and can't leave the folder: `../` and symlinks pointing
outside it are refused. Credentials files are withheld even inside an allowed
folder (`.env*`, `wp-config*.php`, `.htpasswd`, `auth.json`, `.npmrc`,
`.netrc`, SSH keys, `*.pem`/`*.key`/`*.p12`/`*.pfx`, and the `.git`, `.ssh`,
`.aws`, `.gnupg` directories). Everything else in a folder is readable by
anyone who has the server URL, so point this at specific directories rather
than a project root, and keep database dumps and backups out of them.

The list lives in config rather than on the settings page deliberately:
changing what the server URL can read on disk should take access to the
server itself, not just a wp-admin login.

## WooCommerce products

Products are posts of type `product`: enable that post type to create and edit
them with the post abilities, and to assign categories and brands through
`terms` (`product_cat`, `product_brand`). Brands and categories themselves are
created and edited with the [taxonomy abilities](#taxonomy-abilities). The
role then gets the shop's `manage_`, `edit_`, `delete_` and
`assign_product_terms` capabilities.

The **WooCommerce products** integration adds:

- `get-product-details` — gallery, attributes and whether reviews are allowed
- `update-product-details` — `gallery_image_ids` (the whole gallery in display
  order), `reviews_allowed`, `attributes` (values, visibility, order) and
  `remove_attributes`. Values a global attribute doesn't have yet are created;
  an attribute for one product only needs `custom: true`
- `list-product-attributes`, `create-product-attribute`,
  `update-product-attribute` — global attributes, the ones product filters can
  use. Adding a filter to the shop's layout stays in wp-admin
- `get-product-term`, `set-product-term-image` — a category or brand with its
  description and image (logo). For a brand plugin with a taxonomy of its own,
  add it to the `content_mcp_bridge_term_image_meta` filter as
  `taxonomy => term meta key`

While it's enabled, products made with `create-post` start with reviews off
unless `comment_status` is `open`.

## Booster for WooCommerce custom tabs

With the **Booster for WooCommerce custom tabs** integration enabled (needs
Booster's Product Tabs module with per-product tabs on, and the `product` post
type enabled):

- `get-product-tabs` — a product's own tabs
- `update-product-tabs` — adds or changes tabs by number: `title`, `key`,
  `priority`, `content` (HTML, tables included), `link` and
  `open_in_new_window`, plus `total_tabs`. A new tab gets the key
  `local_{number}` and priority 50 (51, 52, …) unless given

Booster's free version allows one tab per product. On a WPML site Booster shows
the default-language product's tabs on every translation, so those are the
ones read and written.

## WooCommerce Subscriptions

With the **WooCommerce Subscriptions** integration enabled, the MCP client can
read subscriptions. There are no write abilities: changing a subscription's
status, dates or payment method stays in wp-admin.

- `list-subscriptions` — filter by status, customer, billing email, creation
  date or manual renewal, or pass `order_id` to get the subscriptions an order
  belongs to
- `get-subscription` — one subscription in full: schedule and dates, line
  items, payment method with its stored references (Stripe customer and source
  IDs, saved payment tokens), every related order, and optionally its custom
  fields
- `find-orders-without-subscription` — scans the orders in a date range for
  ones that contain a subscription product but aren't linked to a subscription

Enabling it grants the AI Content Editor role `read_private_shop_subscriptions`
and `read_private_shop_orders`, so the server URL can then read every
customer's subscriptions and orders, including names and email addresses.

## Requirements

- WordPress 6.5+
- PHP 8.0+
- For the MCP abilities: the **[MCP Adapter](https://github.com/wordpress/mcp-adapter)**
  plugin, installed and active (monitoring works without it). This plugin doesn't declare it as a Composer dependency (see
  [Installing MCP Adapter](#installing-mcp-adapter) below for why) — add it to
  your own project's `composer.json` `require`, and activate it separately in
  wp-admin.

### Installing MCP Adapter

Resolving `wordpress/mcp-adapter` from Packagist normally (`"wordpress/mcp-adapter":
"^0.5.0"` with no extra repository) installs it from its raw git source — which
depends on `wordpress/php-mcp-schema` and needs its own internal
`composer install` run inside its installed folder (`--working-dir=wp/plugins/mcp-adapter`
or wherever it lands) before it'll actually load. Skip that step entirely by
requiring MCP Adapter's own pre-built release zip instead — the same artifact
its README tells you to download and drop into `wp-content/plugins` directly,
already self-contained with its dependencies bundled:

```json
"repositories": [
    {
        "type": "package",
        "package": {
            "name": "wordpress/mcp-adapter",
            "version": "0.5.0",
            "type": "wordpress-plugin",
            "dist": {
                "type": "zip",
                "url": "https://github.com/WordPress/mcp-adapter/releases/download/v0.5.0/mcp-adapter.zip"
            },
            "require": {
                "composer/installers": "^2.2.0"
            }
        }
    }
],
"require": {
    "wordpress/mcp-adapter": "*"
}
```

Because this is declared inline (not resolved from Packagist), it needs updating
by hand — version number and download URL both — whenever you want a newer MCP
Adapter release; same maintenance shape as any other pinned zip-based package
(e.g. WPML's packages in this ecosystem's typical `composer.json`).

## Installing via Composer

This repo doesn't merge into your project's own `vendor/autoload.php` — like
`wordpress/mcp-adapter`, it's installed as its own WordPress plugin directory
(`wp-content/plugins/content-mcp-bridge`) via Composer's `wordpress-plugin`
installer type. Your project's `composer.json` needs a matching
`installer-paths` entry (most Bedrock-style setups already have one):

```json
"extra": {
    "installer-paths": {
        "wp-content/plugins/{$name}/": ["type:wordpress-plugin"]
    }
}
```

### From the GitHub repo (recommended)

This repo lives at `github.com/devballers/content-mcp-bridge`, tagged
starting at `v0.1.0`. GitHub's HTTPS clone URLs are genuinely anonymous even
for a plain `git` repository type, so requiring it is a single block with no
deploy key or SSH setup involved:

```json
"repositories": [
    { "type": "git", "url": "https://github.com/devballers/content-mcp-bridge.git" }
],
"require": {
    "devballers/content-mcp-bridge": "^0.2"
}
```

Run `composer update devballers/content-mcp-bridge`.

### Installing a specific version without Composer

Every tagged release also publishes a self-contained zip — the same pattern
as [MCP Adapter's own releases](#installing-mcp-adapter) above. Grab
`content-mcp-bridge.zip` from that tag's page under
[Releases](https://github.com/devballers/content-mcp-bridge/releases) and
drop it straight into `wp-content/plugins/`.

## Versioning

Releases are tagged `vX.Y.Z` on GitHub. Each tag publishes its own zip at a
version-specific URL:

```
https://github.com/devballers/content-mcp-bridge/releases/download/vX.Y.Z/content-mcp-bridge.zip
```

Composer resolves the same tags automatically through the `git` repository
above — `^0.2` pins to the latest `0.2.x` release, an exact tag like `0.2.2`
pins to that build precisely. A release workflow rejects any tag that
doesn't match the `Version:` header in `content-mcp-bridge.php`, so the
header, the git tag, and the release URL can never drift apart.

### Local development against an uncommitted clone

If you're editing the plugin itself alongside a consuming project, a `path`
repository is faster than round-tripping through git:

```json
"repositories": [
    { "type": "path", "url": "/absolute/path/to/content-mcp-bridge" }
],
"require": {
    "devballers/content-mcp-bridge": "@dev"
}
```

## Setup after activation

1. Activate **MCP Adapter**, then **Content MCP Bridge**, in wp-admin → Plugins
   (see [Installing MCP Adapter](#installing-mcp-adapter) above for the
   recommended way to require it).
2. Go to **Users → Add New** (or edit an existing account) and assign it the
   **AI Content Editor** role that this plugin creates. This is the account
   every MCP request runs as — never assign it Administrator.
3. Visit **Settings → Content MCP Bridge**:
   - Click **Generate a new key** and set the value as `CONTENT_MCP_BRIDGE_KEY`,
     then reload the page. Where that goes depends on how your project is
     configured:
     - **Plain WordPress installs**: add
       `define('CONTENT_MCP_BRIDGE_KEY', '<value>');` to `wp-config.php`.
       The constant takes precedence over the environment when both are set.
     - **Projects with a `.env` file** (e.g. via `vlucas/phpdotenv`): add
       `CONTENT_MCP_BRIDGE_KEY=<value>` there — this populates `$_ENV`, which
       the plugin reads directly.
     - **Host-panel environment variables** also work: the plugin falls back
       to `getenv()`, which picks up real process env vars (and `putenv()`)
       that never reach `$_ENV`.
   - Pick the AI content user you created in step 2 from the dropdown (only
     accounts with the AI Content Editor role are listed).
   - Choose which post types can be listed/read/edited over MCP, whether
     read-only mode should disable all write abilities, and which detected
     integrations (navigation menus, WPML, Rank Math, Rank Math redirections, Yoast SEO, ACF, Elementor, Gravity Forms, WooCommerce products, Booster tabs, WooCommerce Subscriptions) to expose.
   - Once a key and user are both set, the page shows the live **Server
     URL** — paste that into Claude's "Remote MCP server URL" field.

The AI Content Editor role's actual WordPress capabilities are computed
automatically from whichever post types/integrations you enable above — it
only ever has exactly what's needed for the currently-enabled settings, and
is kept in sync whenever you change them.
