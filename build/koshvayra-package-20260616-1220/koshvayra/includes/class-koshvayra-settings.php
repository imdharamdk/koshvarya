<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

class Koshvayra_Settings {

    public static function get_appearance_defaults() {
        return array(
            'header_background'  => '#0a2458',
            'header_text'        => '#ffffff',
            'widget_background'  => '#f8fbff',
            'border_color'       => '#c7d4e5',
            'bot_bubble'         => '#edf3ff',
            'bot_text'           => '#12243b',
            'user_bubble'        => '#0f4ed8',
            'user_text'          => '#ffffff',
            'input_background'   => '#ffffff',
            'button_background'  => '#0f4ed8',
            'button_text'        => '#ffffff',
            'widget_position'    => 'right',
            'widget_width'       => 420,
            'border_radius'      => 18,
            'bot_avatar_url'     => '',
            'user_avatar_url'    => '',
            'assistant_name'      => 'Koshvayra',
            'assistant_status'    => 'Online now',
            'welcome_message'     => '',
            'language_mode'       => 'site',
            'fallback_response'   => 'I do not have enough website information to answer that confidently. Please use the contact page or ask about guitars, the workshop, or custom build options.',
            'quick_actions'       => '',
            'help_topics'         => '',
            'composer_actions'    => '',
            'search_results_enabled' => 1,
            'source_links_enabled' => 1,
            'lead_capture_enabled' => 0,
            'lead_recipient_email' => '',
            'trusted_proxy_headers' => 0,
            'auto_training_mode' => 1,
            'headless_rest_enabled' => 0,
            'headless_allowed_origins' => '',
            'powered_by_enabled' => 0,
            'powered_by_text'    => 'Powered by Koshvayra',
            'powered_by_url'     => '',
            'tool_calling_enabled' => 1,
            'ai_provider'        => 'nvidia',
            'streaming_enabled'  => 0,
            'embeddings_enabled' => 0,
            'nvidia_model'       => 'meta/llama-3.1-8b-instruct',
            'openai_model'       => 'gpt-4o-mini',
            'anthropic_model'    => 'claude-sonnet-4-20250514',
            'google_model'       => 'gemini-2.0-flash',
        );
    }

    public static function get_appearance() {
        $saved = get_option( 'koshvayra_appearance', array() );

        if ( ! is_array( $saved ) ) {
            $saved = array();
        }

        return wp_parse_args( $saved, self::get_appearance_defaults() );
    }

    public static function get_api_key( $provider = 'nvidia' ) {
        self::migrate_legacy_api_key();

        $option_key = 'koshvayra_api_key';

        if ( 'openai' === $provider ) {
            $option_key = 'koshvayra_openai_api_key';
        } elseif ( 'anthropic' === $provider ) {
            $option_key = 'koshvayra_anthropic_api_key';
        } elseif ( 'google' === $provider ) {
            $option_key = 'koshvayra_google_api_key';
        }

        $api_key = get_option( $option_key, '' );
        $api_key = is_scalar( $api_key ) ? (string) $api_key : '';

        return sanitize_text_field( $api_key );
    }

    public static function get_provider_api_keys() {
        return array(
            'nvidia'    => self::get_api_key( 'nvidia' ),
            'openai'    => self::get_api_key( 'openai' ),
            'anthropic' => self::get_api_key( 'anthropic' ),
            'google'    => self::get_api_key( 'google' ),
        );
    }

    public static function migrate_legacy_api_key() {
        return;
    }

    public function __construct() {
        add_action( 'admin_menu', array( $this, 'add_settings_page' ) );
        add_action( 'admin_init', array( $this, 'register_settings' ) );
        add_action( 'admin_post_koshvayra_rebuild_index', array( $this, 'handle_rebuild_index' ) );
        add_action( 'update_option_koshvayra_appearance', array( $this, 'handle_appearance_update' ), 10, 2 );
    }

    public function add_settings_page() {
        add_options_page(
            'Koshvayra',
            'Koshvayra',
            'manage_options',
            'koshvayra',
            array( $this, 'settings_page_html' )
        );
    }

    public function register_settings() {
        register_setting(
            'koshvayra_options',
            'koshvayra_api_key',
            array(
                'type'              => 'string',
                'sanitize_callback' => array( $this, 'sanitize_api_key' ),
                'default'           => '',
            )
        );

        register_setting(
            'koshvayra_options',
            'koshvayra_openai_api_key',
            array(
                'type'              => 'string',
                'sanitize_callback' => array( $this, 'sanitize_api_key' ),
                'default'           => '',
            )
        );

        register_setting(
            'koshvayra_options',
            'koshvayra_anthropic_api_key',
            array(
                'type'              => 'string',
                'sanitize_callback' => array( $this, 'sanitize_api_key' ),
                'default'           => '',
            )
        );

        register_setting(
            'koshvayra_options',
            'koshvayra_google_api_key',
            array(
                'type'              => 'string',
                'sanitize_callback' => array( $this, 'sanitize_api_key' ),
                'default'           => '',
            )
        );

        register_setting(
            'koshvayra_options',
            'koshvayra_appearance',
            array(
                'type'              => 'array',
                'sanitize_callback' => array( $this, 'sanitize_appearance' ),
                'default'           => self::get_appearance_defaults(),
            )
        );
    }

    public function sanitize_api_key( $value ) {
        $value = is_scalar( $value ) ? (string) $value : '';

        return sanitize_text_field( wp_unslash( $value ) );
    }

    public function sanitize_appearance( $value ) {
        $defaults = self::get_appearance_defaults();
        $value    = is_array( $value ) ? wp_unslash( $value ) : array();
        $clean    = array();
        $colors   = array(
            'header_background',
            'header_text',
            'widget_background',
            'border_color',
            'bot_bubble',
            'bot_text',
            'user_bubble',
            'user_text',
            'input_background',
            'button_background',
            'button_text',
        );

        foreach ( $colors as $key ) {
            $color        = isset( $value[ $key ] ) ? sanitize_hex_color( $value[ $key ] ) : '';
            $clean[ $key ] = $color ? $color : $defaults[ $key ];
        }

        $position = isset( $value['widget_position'] ) ? sanitize_key( $value['widget_position'] ) : $defaults['widget_position'];
        $clean['widget_position'] = in_array( $position, array( 'left', 'right' ), true ) ? $position : $defaults['widget_position'];

        $clean['widget_width']  = isset( $value['widget_width'] ) ? min( 520, max( 300, absint( $value['widget_width'] ) ) ) : $defaults['widget_width'];
        $clean['border_radius'] = isset( $value['border_radius'] ) ? min( 24, max( 0, absint( $value['border_radius'] ) ) ) : $defaults['border_radius'];

        $clean['bot_avatar_url']     = isset( $value['bot_avatar_url'] ) ? esc_url_raw( $value['bot_avatar_url'] ) : '';
        $clean['user_avatar_url']    = isset( $value['user_avatar_url'] ) ? esc_url_raw( $value['user_avatar_url'] ) : '';
        $clean['assistant_name']      = isset( $value['assistant_name'] ) ? sanitize_text_field( $value['assistant_name'] ) : $defaults['assistant_name'];
        $clean['assistant_status']    = isset( $value['assistant_status'] ) ? sanitize_text_field( $value['assistant_status'] ) : $defaults['assistant_status'];
        $clean['welcome_message']     = isset( $value['welcome_message'] ) ? sanitize_text_field( $value['welcome_message'] ) : '';
        $language_mode                = isset( $value['language_mode'] ) ? sanitize_key( $value['language_mode'] ) : $defaults['language_mode'];
        $clean['language_mode']       = in_array( $language_mode, array( 'site', 'english', 'user' ), true ) ? $language_mode : $defaults['language_mode'];
        $clean['fallback_response']   = isset( $value['fallback_response'] ) ? sanitize_textarea_field( $value['fallback_response'] ) : $defaults['fallback_response'];
        $clean['quick_actions']       = isset( $value['quick_actions'] ) ? $this->sanitize_multiline_text( $value['quick_actions'], 8 ) : '';
        $clean['help_topics']         = isset( $value['help_topics'] ) ? $this->sanitize_multiline_text( $value['help_topics'], 12 ) : '';
        $clean['composer_actions']    = isset( $value['composer_actions'] ) ? $this->sanitize_multiline_text( $value['composer_actions'], 8 ) : '';
        $clean['search_results_enabled'] = ! empty( $value['search_results_enabled'] ) ? 1 : 0;
        $clean['source_links_enabled'] = ! empty( $value['source_links_enabled'] ) ? 1 : 0;
        $clean['lead_capture_enabled'] = ! empty( $value['lead_capture_enabled'] ) ? 1 : 0;
        $clean['lead_recipient_email'] = isset( $value['lead_recipient_email'] ) ? sanitize_email( $value['lead_recipient_email'] ) : '';
        $clean['trusted_proxy_headers'] = ! empty( $value['trusted_proxy_headers'] ) ? 1 : 0;
        $clean['auto_training_mode'] = ! empty( $value['auto_training_mode'] ) ? 1 : 0;
        $clean['headless_rest_enabled'] = ! empty( $value['headless_rest_enabled'] ) ? 1 : 0;
        $clean['headless_allowed_origins'] = isset( $value['headless_allowed_origins'] ) ? $this->sanitize_allowed_origins( $value['headless_allowed_origins'] ) : '';
        $clean['powered_by_enabled'] = ! empty( $value['powered_by_enabled'] ) ? 1 : 0;
        $clean['powered_by_text']    = isset( $value['powered_by_text'] ) ? sanitize_text_field( $value['powered_by_text'] ) : $defaults['powered_by_text'];
        $clean['powered_by_url']     = isset( $value['powered_by_url'] ) ? esc_url_raw( $value['powered_by_url'] ) : '';

        if ( '' === $clean['powered_by_text'] ) {
            $clean['powered_by_text'] = $defaults['powered_by_text'];
        }

        $clean['tool_calling_enabled'] = ! empty( $value['tool_calling_enabled'] ) ? 1 : 0;
        $clean['ai_provider'] = isset( $value['ai_provider'] ) ? sanitize_key( $value['ai_provider'] ) : $defaults['ai_provider'];
        $clean['streaming_enabled'] = ! empty( $value['streaming_enabled'] ) ? 1 : 0;
        $clean['embeddings_enabled'] = ! empty( $value['embeddings_enabled'] ) ? 1 : 0;

        $provider_models = array(
            'nvidia'    => 'meta/llama-3.1-8b-instruct',
            'openai'    => 'gpt-4o-mini',
            'anthropic' => 'claude-sonnet-4-20250514',
            'google'    => 'gemini-2.0-flash',
        );

        foreach ( $provider_models as $provider => $default_model ) {
            $model_key = $provider . '_model';
            if ( isset( $value[ $model_key ] ) && ! empty( $value[ $model_key ] ) ) {
                $clean[ $model_key ] = sanitize_text_field( $value[ $model_key ] );
            } else {
                $clean[ $model_key ] = $default_model;
            }
        }

        return $clean;
    }

    public function sanitize_allowed_origins( $value ) {
        $value = is_scalar( $value ) ? (string) wp_unslash( $value ) : '';
        $lines = preg_split( '/\r\n|\r|\n/', $value );
        $origins = array();

        foreach ( $lines as $line ) {
            $origin = trim( $line );

            if ( '' === $origin ) {
                continue;
            }

            $origin = untrailingslashit( esc_url_raw( $origin ) );

            if ( preg_match( '#^https?://[^/\s]+$#i', $origin ) ) {
                $origins[] = $origin;
            }
        }

        return implode( "\n", array_values( array_unique( $origins ) ) );
    }

    private function sanitize_multiline_text( $value, $limit ) {
        $value = is_scalar( $value ) ? (string) wp_unslash( $value ) : '';
        $lines = preg_split( '/\r\n|\r|\n/', $value );
        $clean = array();

        foreach ( $lines as $line ) {
            $text = sanitize_text_field( trim( $line ) );

            if ( '' === $text ) {
                continue;
            }

            $clean[] = $text;

            if ( count( $clean ) >= $limit ) {
                break;
            }
        }

        return implode( "\n", array_values( array_unique( $clean ) ) );
    }

    public function handle_appearance_update( $old_value, $new_value ) {
        if ( ! class_exists( 'Koshvayra_API' ) ) {
            return;
        }

        $enabled = is_array( $new_value ) && ! empty( $new_value['auto_training_mode'] );

        if ( $enabled ) {
            Koshvayra_API::ensure_auto_training_schedule();
            Koshvayra_API::prime_context_cache();
            return;
        }

        Koshvayra_API::clear_auto_training_schedule();
        Koshvayra_API::clear_async_reindex_jobs();
    }

    public function handle_rebuild_index() {
        check_admin_referer( 'koshvayra_rebuild_index' );

        if ( ! current_user_can( 'manage_options' ) ) {
            wp_die( esc_html__( 'You do not have permission to rebuild the Koshvayra index.', 'koshvayra' ) );
        }

        if ( class_exists( 'Koshvayra_API' ) ) {
            Koshvayra_API::prime_context_cache();
        }

        wp_safe_redirect(
            add_query_arg(
                array(
                    'page'                => 'koshvayra',
                    'koshvayra_rebuilt'   => 1,
                    'koshvayra_rebuilt_at'=> time(),
                    '_wpnonce'            => wp_create_nonce( 'koshvayra_rebuilt_notice' ),
                ),
                admin_url( 'options-general.php' )
            )
        );
        exit;
    }

    private function get_index_status() {
        if ( ! class_exists( 'Koshvayra_API' ) ) {
            return array(
                'documents' => 0,
                'chunks'    => 0,
                'updated'   => '',
            );
        }

        $documents = get_transient( Koshvayra_API::CONTEXT_CACHE_KEY );
        $chunks    = get_transient( Koshvayra_API::CHUNK_CACHE_KEY );

        return array(
            'documents' => is_array( $documents ) ? count( $documents ) : 0,
            'chunks'    => is_array( $chunks ) ? count( $chunks ) : 0,
            'updated'   => get_option( 'koshvayra_context_version', '' ),
        );
    }

    public function settings_page_html() {
        // Check user capabilities
        if ( ! current_user_can( 'manage_options' ) ) {
            return;
        }

        $appearance = self::get_appearance();
        $api_key        = self::get_api_key();
        $openai_key     = self::get_api_key( 'openai' );
        $anthropic_key  = self::get_api_key( 'anthropic' );
        $google_key     = self::get_api_key( 'google' );
        $index_status   = $this->get_index_status();
        $color_fields = array(
            'header_background' => 'Header Background',
            'header_text'       => 'Header Text',
            'widget_background' => 'Widget Background',
            'border_color'      => 'Border',
            'bot_bubble'        => 'Bot Bubble',
            'bot_text'          => 'Bot Text',
            'user_bubble'       => 'User Bubble',
            'user_text'         => 'User Text',
            'input_background'  => 'Input Background',
            'button_background' => 'Button Background',
            'button_text'       => 'Button Text',
        );

        ?>
        <div class="wrap">
            <h1><?php echo esc_html( get_admin_page_title() ); ?></h1>
            <?php
            $show_rebuilt_notice = (
                ! empty( $_GET['koshvayra_rebuilt'] )
                && isset( $_GET['_wpnonce'] )
                && wp_verify_nonce( sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ), 'koshvayra_rebuilt_notice' )
            );
            ?>
            <?php if ( $show_rebuilt_notice ) : ?>
                <div class="notice notice-success is-dismissible">
                    <p><?php echo esc_html__( 'Koshvayra knowledge index rebuilt.', 'koshvayra' ); ?></p>
                </div>
            <?php endif; ?>
            <div class="koshvayra-admin-card">
                <h2><?php echo esc_html__( 'Knowledge Status', 'koshvayra' ); ?></h2>
                <p>
                    <?php
                    printf(
                        /* translators: 1: indexed document count, 2: indexed search chunk count. */
                        esc_html__( 'Indexed documents: %1$d. Search chunks: %2$d.', 'koshvayra' ),
                        absint( $index_status['documents'] ),
                        absint( $index_status['chunks'] )
                    );
                    ?>
                </p>
                <form action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" method="post">
                    <?php wp_nonce_field( 'koshvayra_rebuild_index' ); ?>
                    <input type="hidden" name="action" value="koshvayra_rebuild_index" />
                    <?php submit_button( 'Rebuild Knowledge Index', 'secondary', 'submit', false ); ?>
                </form>
            </div>
            <form action="options.php" method="post">
                <?php
                // Output security fields for the registered setting
                settings_fields( 'koshvayra_options' );
                // Output setting sections and their fields
                do_settings_sections( 'koshvayra_options' );
                ?>
                <table class="form-table" role="presentation">
                    <tr>
                        <th scope="row"><label for="koshvayra_ai_provider">AI Provider</label></th>
                        <td>
                            <select id="koshvayra_ai_provider" name="koshvayra_appearance[ai_provider]">
                                <option value="nvidia" <?php selected( $appearance['ai_provider'], 'nvidia' ); ?>>NVIDIA NIM (Default)</option>
                                <option value="openai" <?php selected( $appearance['ai_provider'], 'openai' ); ?>>OpenAI (ChatGPT)</option>
                                <option value="anthropic" <?php selected( $appearance['ai_provider'], 'anthropic' ); ?>>Anthropic (Claude)</option>
                                <option value="google" <?php selected( $appearance['ai_provider'], 'google' ); ?>>Google AI (Gemini)</option>
                            </select>
                            <p class="description">Select the AI provider to use for chat responses.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">NVIDIA API Key</th>
                        <td>
                            <input type="password" id="koshvayra_api_key" name="koshvayra_api_key" value="<?php echo esc_attr( $api_key ); ?>" class="regular-text" />
                            <p class="description">Enter your NVIDIA API key. Get one at <a href="https://console.anthropic.com/" target="_blank" rel="noopener noreferrer">NVIDIA NGC</a>.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">OpenAI API Key</th>
                        <td>
                            <input type="password" id="koshvayra_openai_api_key" name="koshvayra_openai_api_key" value="<?php echo esc_attr( $openai_key ); ?>" class="regular-text" />
                            <p class="description">Enter your OpenAI API key. Get one at <a href="https://platform.openai.com/api-keys" target="_blank" rel="noopener noreferrer">OpenAI Platform</a>.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Anthropic API Key</th>
                        <td>
                            <input type="password" id="koshvayra_anthropic_api_key" name="koshvayra_anthropic_api_key" value="<?php echo esc_attr( $anthropic_key ); ?>" class="regular-text" />
                            <p class="description">Enter your Anthropic API key. Get one at <a href="https://console.anthropic.com/" target="_blank" rel="noopener noreferrer">Anthropic Console</a>.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Google AI API Key</th>
                        <td>
                            <input type="password" id="koshvayra_google_api_key" name="koshvayra_google_api_key" value="<?php echo esc_attr( $google_key ); ?>" class="regular-text" />
                            <p class="description">Enter your Google AI API key. Get one at <a href="https://aistudio.google.com/app/apikey" target="_blank" rel="noopener noreferrer">Google AI Studio</a>.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="koshvayra_nvidia_model">Provider Model</label></th>
                        <td>
                            <select id="koshvayra_nvidia_model" name="koshvayra_appearance[nvidia_model]">
                                <option value="meta/llama-3.1-8b-instruct" <?php selected( $appearance['nvidia_model'], 'meta/llama-3.1-8b-instruct' ); ?>>Llama 3.1 8B (Fast)</option>
                                <option value="meta/llama-3.1-70b-instruct" <?php selected( $appearance['nvidia_model'], 'meta/llama-3.1-70b-instruct' ); ?>>Llama 3.1 70B</option>
                                <option value="meta/llama-3.1-405b-instruct" <?php selected( $appearance['nvidia_model'], 'meta/llama-3.1-405b-instruct' ); ?>>Llama 3.1 405B</option>
                                <option value="mistralai/mixtral-8x7b-instruct-v0.1" <?php selected( $appearance['nvidia_model'], 'mistralai/mixtral-8x7b-instruct-v0.1' ); ?>>Mixtral 8x7B</option>
                                <option value="nvidia/llama-3.1-nemotron-70b-instruct" <?php selected( $appearance['nvidia_model'], 'nvidia/llama-3.1-nemotron-70b-instruct' ); ?>>Nemotron 70B</option>
                            </select>
                            <p class="description">Select the NVIDIA model. Llama 3.1 8B is fastest for most use cases.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="koshvayra_openai_model">OpenAI Model</label></th>
                        <td>
                            <select id="koshvayra_openai_model" name="koshvayra_appearance[openai_model]">
                                <option value="gpt-4o-mini" <?php selected( $appearance['openai_model'], 'gpt-4o-mini' ); ?>>GPT-4o Mini (Fast)</option>
                                <option value="gpt-4o" <?php selected( $appearance['openai_model'], 'gpt-4o' ); ?>>GPT-4o</option>
                                <option value="gpt-4-turbo" <?php selected( $appearance['openai_model'], 'gpt-4-turbo' ); ?>>GPT-4 Turbo</option>
                                <option value="gpt-3.5-turbo" <?php selected( $appearance['openai_model'], 'gpt-3.5-turbo' ); ?>>GPT-3.5 Turbo</option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="koshvayra_anthropic_model">Anthropic Model</label></th>
                        <td>
                            <select id="koshvayra_anthropic_model" name="koshvayra_appearance[anthropic_model]">
                                <option value="claude-sonnet-4-20250514" <?php selected( $appearance['anthropic_model'], 'claude-sonnet-4-20250514' ); ?>>Claude Sonnet 4 (Latest)</option>
                                <option value="claude-3-5-sonnet-20241022" <?php selected( $appearance['anthropic_model'], 'claude-3-5-sonnet-20241022' ); ?>>Claude 3.5 Sonnet</option>
                                <option value="claude-3-5-haiku-20241022" <?php selected( $appearance['anthropic_model'], 'claude-3-5-haiku-20241022' ); ?>>Claude 3.5 Haiku (Fast)</option>
                                <option value="claude-3-opus-20240229" <?php selected( $appearance['anthropic_model'], 'claude-3-opus-20240229' ); ?>>Claude 3 Opus</option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="koshvayra_google_model">Google AI Model</label></th>
                        <td>
                            <select id="koshvayra_google_model" name="koshvayra_appearance[google_model]">
                                <option value="gemini-2.0-flash" <?php selected( $appearance['google_model'], 'gemini-2.0-flash' ); ?>>Gemini 2.0 Flash (Fast)</option>
                                <option value="gemini-1.5-flash" <?php selected( $appearance['google_model'], 'gemini-1.5-flash' ); ?>>Gemini 1.5 Flash</option>
                                <option value="gemini-1.5-pro" <?php selected( $appearance['google_model'], 'gemini-1.5-pro' ); ?>>Gemini 1.5 Pro</option>
                                <option value="gemini-1.5-flash-8b" <?php selected( $appearance['google_model'], 'gemini-1.5-flash-8b' ); ?>>Gemini 1.5 Flash 8B</option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="koshvayra_assistant_name">Assistant Name</label></th>
                        <td>
                            <input type="text" id="koshvayra_assistant_name" name="koshvayra_appearance[assistant_name]" value="<?php echo esc_attr( $appearance['assistant_name'] ); ?>" class="regular-text" />
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="koshvayra_assistant_status">Assistant Status</label></th>
                        <td>
                            <input type="text" id="koshvayra_assistant_status" name="koshvayra_appearance[assistant_status]" value="<?php echo esc_attr( $appearance['assistant_status'] ); ?>" class="regular-text" />
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="koshvayra_welcome_message">Welcome Message</label></th>
                        <td>
                            <input type="text" id="koshvayra_welcome_message" name="koshvayra_appearance[welcome_message]" value="<?php echo esc_attr( $appearance['welcome_message'] ); ?>" class="large-text" />
                            <p class="description">Leave empty to generate an adaptive welcome message from the site title and public content.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="koshvayra_language_mode">Reply Language</label></th>
                        <td>
                            <select id="koshvayra_language_mode" name="koshvayra_appearance[language_mode]">
                                <option value="site" <?php selected( $appearance['language_mode'], 'site' ); ?>>Use site language</option>
                                <option value="user" <?php selected( $appearance['language_mode'], 'user' ); ?>>Match visitor language</option>
                                <option value="english" <?php selected( $appearance['language_mode'], 'english' ); ?>>English only</option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="koshvayra_fallback_response">Unknown Answer Fallback</label></th>
                        <td>
                            <textarea id="koshvayra_fallback_response" name="koshvayra_appearance[fallback_response]" rows="3" class="large-text"><?php echo esc_textarea( $appearance['fallback_response'] ); ?></textarea>
                            <p class="description">Used when the assistant cannot find relevant website context.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="koshvayra_quick_actions">Quick Actions</label></th>
                        <td>
                            <textarea id="koshvayra_quick_actions" name="koshvayra_appearance[quick_actions]" rows="4" class="large-text" placeholder="One action per line"><?php echo esc_textarea( $appearance['quick_actions'] ); ?></textarea>
                            <p class="description">Leave empty to auto-generate actions from published pages and public post types.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="koshvayra_help_topics">Help Topics</label></th>
                        <td>
                            <textarea id="koshvayra_help_topics" name="koshvayra_appearance[help_topics]" rows="5" class="large-text" placeholder="One question per line"><?php echo esc_textarea( $appearance['help_topics'] ); ?></textarea>
                            <p class="description">Leave empty to auto-generate questions from the website's visible content.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="koshvayra_composer_actions">Message Shortcuts</label></th>
                        <td>
                            <textarea id="koshvayra_composer_actions" name="koshvayra_appearance[composer_actions]" rows="4" class="large-text" placeholder="One shortcut per line"><?php echo esc_textarea( $appearance['composer_actions'] ); ?></textarea>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Answer Experience</th>
                        <td>
                            <label>
                                <input type="checkbox" name="koshvayra_appearance[search_results_enabled]" value="1" <?php checked( $appearance['search_results_enabled'], 1 ); ?> />
                                Show website search results in the widget help tab
                            </label>
                            <br />
                            <label>
                                <input type="checkbox" name="koshvayra_appearance[source_links_enabled]" value="1" <?php checked( $appearance['source_links_enabled'], 1 ); ?> />
                                Return source links with AI answers
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Lead Capture</th>
                        <td>
                            <label>
                                <input type="checkbox" name="koshvayra_appearance[lead_capture_enabled]" value="1" <?php checked( $appearance['lead_capture_enabled'], 1 ); ?> />
                                Enable lead/contact handoff prompts
                            </label>
                            <p>
                                <input type="email" name="koshvayra_appearance[lead_recipient_email]" value="<?php echo esc_attr( $appearance['lead_recipient_email'] ); ?>" class="regular-text" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>" />
                            </p>
                            <p class="description">When enabled, the widget can guide visitors to leave contact details. Email delivery can be wired to this recipient in a follow-up workflow.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Tool Calling</th>
                        <td>
                            <label>
                                <input type="checkbox" name="koshvayra_appearance[tool_calling_enabled]" value="1" <?php checked( $appearance['tool_calling_enabled'], 1 ); ?> />
                                Enable tool calling for real-time data access
                            </label>
                            <p class="description">Allows the AI to search posts, pages, products, and more in real-time to answer user questions.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Colors</th>
                        <td>
                            <div class="koshvayra-admin-grid">
                                <?php foreach ( $color_fields as $key => $label ) : ?>
                                    <label>
                                        <span><?php echo esc_html( $label ); ?></span>
                                        <input type="color" name="koshvayra_appearance[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $appearance[ $key ] ); ?>" />
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Auto Training Mode</th>
                        <td>
                            <label>
                                <input type="checkbox" name="koshvayra_appearance[auto_training_mode]" value="1" <?php checked( $appearance['auto_training_mode'], 1 ); ?> />
                                Enable automatic knowledge refresh (recommended)
                            </label>
                            <p class="description">Refreshes website knowledge every 6 hours and shortly after public content updates.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Headless Frontend REST Access</th>
                        <td>
                            <label>
                                <input type="checkbox" name="koshvayra_appearance[headless_rest_enabled]" value="1" <?php checked( $appearance['headless_rest_enabled'], 1 ); ?> />
                                Allow approved headless frontends to call the chat REST API without a WordPress nonce
                            </label>
                            <p class="description">Enable this when the chat widget runs on an Astro, Next.js, or Vercel frontend instead of the WordPress theme.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Rate Limiting</th>
                        <td>
                            <label>
                                <input type="checkbox" name="koshvayra_appearance[trusted_proxy_headers]" value="1" <?php checked( $appearance['trusted_proxy_headers'], 1 ); ?> />
                                Trust proxy IP headers such as X-Forwarded-For
                            </label>
                            <p class="description">Leave disabled unless the site is behind a trusted proxy/CDN that sanitizes these headers.</p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="koshvayra_headless_allowed_origins">Allowed Headless Origins</label></th>
                        <td>
                            <textarea id="koshvayra_headless_allowed_origins" name="koshvayra_appearance[headless_allowed_origins]" rows="4" class="large-text code" placeholder="https://omashri.vercel.app"><?php echo esc_textarea( $appearance['headless_allowed_origins'] ); ?></textarea>
                            <p class="description">Add one origin per line, without a trailing slash. Example: <code>https://omashri.vercel.app</code></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="koshvayra_widget_position">Widget Position</label></th>
                        <td>
                            <select id="koshvayra_widget_position" name="koshvayra_appearance[widget_position]">
                                <option value="right" <?php selected( $appearance['widget_position'], 'right' ); ?>>Right</option>
                                <option value="left" <?php selected( $appearance['widget_position'], 'left' ); ?>>Left</option>
                            </select>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="koshvayra_widget_width">Widget Width</label></th>
                        <td>
                            <input type="number" id="koshvayra_widget_width" name="koshvayra_appearance[widget_width]" value="<?php echo esc_attr( $appearance['widget_width'] ); ?>" min="300" max="520" step="10" />
                            <span>px</span>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="koshvayra_border_radius">Border Radius</label></th>
                        <td>
                            <input type="number" id="koshvayra_border_radius" name="koshvayra_appearance[border_radius]" value="<?php echo esc_attr( $appearance['border_radius'] ); ?>" min="0" max="24" />
                            <span>px</span>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="koshvayra_bot_avatar_url">Bot Avatar URL</label></th>
                        <td>
                            <input type="url" id="koshvayra_bot_avatar_url" name="koshvayra_appearance[bot_avatar_url]" value="<?php echo esc_url( $appearance['bot_avatar_url'] ); ?>" class="regular-text" />
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><label for="koshvayra_user_avatar_url">User Avatar URL</label></th>
                        <td>
                            <input type="url" id="koshvayra_user_avatar_url" name="koshvayra_appearance[user_avatar_url]" value="<?php echo esc_url( $appearance['user_avatar_url'] ); ?>" class="regular-text" />
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Optional Footer</th>
                        <td>
                            <label>
                                <input type="checkbox" name="koshvayra_appearance[powered_by_enabled]" value="1" <?php checked( $appearance['powered_by_enabled'], 1 ); ?> />
                                Show custom powered-by footer
                            </label>
                            <p>
                                <input type="text" name="koshvayra_appearance[powered_by_text]" value="<?php echo esc_attr( $appearance['powered_by_text'] ); ?>" class="regular-text" />
                            </p>
                            <p>
                                <input type="url" name="koshvayra_appearance[powered_by_url]" value="<?php echo esc_url( $appearance['powered_by_url'] ); ?>" class="regular-text" placeholder="https://example.com" />
                            </p>
                            <p class="description">This footer is disabled by default.</p>
                        </td>
                    </tr>
                </table>
                <?php
                // Output save settings button
                submit_button( 'Save Settings' );
                ?>
            </form>
        </div>
        <style>
            .koshvayra-admin-grid {
                display: grid;
                grid-template-columns: repeat(auto-fit, minmax(180px, 1fr));
                gap: 12px;
                max-width: 920px;
            }

            .koshvayra-admin-grid label {
                display: flex;
                align-items: center;
                justify-content: space-between;
                gap: 10px;
            }

            .koshvayra-admin-card {
                background: #fff;
                border: 1px solid #dcdcde;
                border-radius: 6px;
                margin: 16px 0;
                max-width: 920px;
                padding: 16px;
            }

            .koshvayra-admin-card h2 {
                margin-top: 0;
            }
        </style>
        <?php
    }
}
