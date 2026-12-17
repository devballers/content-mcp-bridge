<?php
namespace ContentMcpBridge;

use ContentMcpBridge\Abilities\AbilityGroup;
use ContentMcpBridge\Abilities\Diagnostics;
use ContentMcpBridge\Abilities\Elementor;
use ContentMcpBridge\Abilities\ElementorLayout;
use ContentMcpBridge\Abilities\Files;
use ContentMcpBridge\Abilities\GravityForms;
use ContentMcpBridge\Abilities\Health;
use ContentMcpBridge\Abilities\Media;
use ContentMcpBridge\Abilities\Menus;
use ContentMcpBridge\Abilities\Navigation;
use ContentMcpBridge\Abilities\PolylangStrings;
use ContentMcpBridge\Abilities\PostFields;
use ContentMcpBridge\Abilities\Posts;
use ContentMcpBridge\Abilities\Products;
use ContentMcpBridge\Abilities\ProductTabs;
use ContentMcpBridge\Abilities\Redirects;
use ContentMcpBridge\Abilities\Seo;
use ContentMcpBridge\Abilities\SiteSettings;
use ContentMcpBridge\Abilities\Strings;
use ContentMcpBridge\Abilities\Subscriptions;
use ContentMcpBridge\Abilities\Taxonomies;
use ContentMcpBridge\Abilities\Translations;
use ContentMcpBridge\Abilities\YoastKeyphrases;
use ContentMcpBridge\Abilities\YoastSocialImages;
use ContentMcpBridge\Integrations\Yoast;

class AbilityRegistrar {
    public function __construct() {
        add_action('wp_abilities_api_categories_init', [$this, 'registerCategory']);
        add_action('wp_abilities_api_init', [$this, 'registerAll']);
    }

    public function registerCategory(): void {
        wp_register_ability_category('content-mcp-bridge', [
            'label'       => 'Content MCP Bridge',
            'description' => 'Content-editing abilities exposed to an MCP client.',
        ]);
    }

    public function registerAll(): void {
        $settings = Settings::get();
        $readOnly = $settings['read_only'];
        $enabled  = $settings['integrations'];

        $this->register(new Posts(), $readOnly);
        $this->register(new Taxonomies(), $readOnly);
        $this->register(new Media(), $readOnly);
        $this->register(new Diagnostics(), $readOnly);
        $this->register(new Health(), $readOnly);

        if (Folders::isConfigured()) {
            $this->register(new Files(), $readOnly);
        }

        if (!empty($enabled['acf_fields'])) {
            $this->register(new PostFields(), $readOnly);
        }

        if (!empty($enabled['acf_site_settings'])) {
            $this->register(new SiteSettings(), $readOnly);
        }

        if (!empty($enabled['rank_math'])) {
            $this->register(new Seo(), $readOnly);
        }

        // The setting can outlive the Rank Math module it was enabled for.
        if (!empty($enabled['rank_math_redirections']) && Settings::isIntegrationDetected('rank_math_redirections')) {
            $this->register(new Redirects(), $readOnly);
        }

        if (Yoast::isEnabled() && Yoast::isReadEnabled()) {
            $this->register(new YoastKeyphrases(), $readOnly);
            $this->register(new YoastSocialImages(), $readOnly);
        }

        if (!empty($enabled['menus'])) {
            $this->register(new Navigation(), $readOnly);
        }

        if (!empty($enabled['wpml'])) {
            $this->register(new Menus(), $readOnly);
        }

        if (!empty($enabled['wpml']) || !empty($enabled['polylang'])) {
            $this->register(new Translations(), $readOnly);
        }

        if (!empty($enabled['wpml_string_translation'])) {
            $this->register(new Strings(), $readOnly);
        }

        if (!empty($enabled['polylang'])) {
            $this->register(new PolylangStrings(), $readOnly);
        }

        if (!empty($enabled['gravity_forms'])) {
            $this->register(new GravityForms(), $readOnly);
        }

        if (!empty($enabled['elementor'])) {
            $this->register(new Elementor(), $readOnly);
        }

        if (!empty($enabled['elementor_layout']) && Settings::isIntegrationDetected('elementor_layout')) {
            $this->register(new ElementorLayout(), $readOnly);
        }

        if (Settings::isIntegrationActive('woocommerce_products')) {
            $this->register(new Products(), $readOnly);
        }

        if (Settings::isIntegrationActive('booster_tabs')) {
            $this->register(new ProductTabs(), $readOnly);
        }

        // The setting can outlive the plugin it was enabled for.
        if (!empty($enabled['woocommerce_subscriptions']) && Settings::isIntegrationDetected('woocommerce_subscriptions')) {
            $this->register(new Subscriptions(), $readOnly);
        }
    }

    private function register(AbilityGroup $ability, bool $readOnly): void {
        $ability->registerReadOnly();

        if (!$readOnly) {
            $ability->registerWrite();
        }
    }
}
