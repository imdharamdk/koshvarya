<?php
/**
 * Plugin Name: Koshvayra
 * Description: A site-aware AI assistant that answers questions using the WordPress website's public content.
 * Version: 1.5.0
 * Author: Koshvayra
 * Text Domain: koshvayra
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

define( 'KOSHVAYRA_VERSION', '1.5.0' );
define( 'KOSHVAYRA_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'KOSHVAYRA_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

function koshvayra_activate() {
    require_once KOSHVAYRA_PLUGIN_DIR . 'includes/class-koshvayra-settings.php';
    require_once KOSHVAYRA_PLUGIN_DIR . 'includes/class-koshvayra-api.php';

    if ( class_exists( 'Koshvayra_Settings' ) ) {
        Koshvayra_Settings::migrate_legacy_api_key();
    }

    if ( class_exists( 'Koshvayra_API' ) ) {
        Koshvayra_API::prime_context_cache();
        Koshvayra_API::ensure_auto_training_schedule();
    }
}

function koshvayra_deactivate() {
    require_once KOSHVAYRA_PLUGIN_DIR . 'includes/class-koshvayra-api.php';

    if ( class_exists( 'Koshvayra_API' ) ) {
        Koshvayra_API::flush_context_cache();
        Koshvayra_API::clear_auto_training_schedule();
        Koshvayra_API::clear_async_reindex_jobs();
    }
}

register_activation_hook( __FILE__, 'koshvayra_activate' );
register_deactivation_hook( __FILE__, 'koshvayra_deactivate' );

/**
 * Main Koshvayra Class
 */
class Koshvayra {

    /**
     * The single instance of the class.
     */
    protected static $_instance = null;

    /**
     * Main Koshvayra Instance.
     */
    public static function instance() {
        if ( is_null( self::$_instance ) ) {
            self::$_instance = new self();
        }
        return self::$_instance;
    }

    /**
     * Constructor.
     */
    public function __construct() {
        $this->includes();
        $this->init_hooks();
    }

    /**
     * Include required core files.
     */
    private function includes() {
        require_once KOSHVAYRA_PLUGIN_DIR . 'includes/class-koshvayra-settings.php';
        require_once KOSHVAYRA_PLUGIN_DIR . 'includes/providers/class-koshvayra-ai-provider-manager.php';
        require_once KOSHVAYRA_PLUGIN_DIR . 'includes/class-koshvayra-tools.php';
        require_once KOSHVAYRA_PLUGIN_DIR . 'includes/class-koshvayra-api.php';
        require_once KOSHVAYRA_PLUGIN_DIR . 'includes/class-koshvayra-chat.php';
        require_once KOSHVAYRA_PLUGIN_DIR . 'includes/class-koshvayra-embeddings.php';
        require_once KOSHVAYRA_PLUGIN_DIR . 'includes/class-koshvayra-user-memory.php';
        require_once KOSHVAYRA_PLUGIN_DIR . 'includes/class-koshvayra-reflection-agent.php';
        require_once KOSHVAYRA_PLUGIN_DIR . 'includes/class-koshvayra-multi-agent.php';
    }

    /**
     * Hook into actions and filters.
     */
    private function init_hooks() {
        // Initialize settings, api, and chat classes
        add_action( 'plugins_loaded', array( $this, 'init_classes' ) );
    }

    /**
     * Initialize classes.
     */
    public function init_classes() {
        Koshvayra_AI_Provider_Manager::instance()->initialize_provider_from_settings();
        new Koshvayra_Settings();
        new Koshvayra_API();
        new Koshvayra_Chat();
        new Koshvayra_Embeddings();
    }
}

/**
 * Returns the main instance of Koshvayra.
 */
function koshvayra() {
    return Koshvayra::instance();
}

// Global for backwards compatibility.
$GLOBALS['koshvayra'] = koshvayra();
