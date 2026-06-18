<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once KOSHVAYRA_PLUGIN_DIR . 'includes/providers/class-koshvayra-ai-provider.php';
require_once KOSHVAYRA_PLUGIN_DIR . 'includes/providers/class-koshvayra-nvidia-provider.php';
require_once KOSHVAYRA_PLUGIN_DIR . 'includes/providers/class-koshvayra-openai-provider.php';
require_once KOSHVAYRA_PLUGIN_DIR . 'includes/providers/class-koshvayra-anthropic-provider.php';
require_once KOSHVAYRA_PLUGIN_DIR . 'includes/providers/class-koshvayra-googleai-provider.php';

class Koshvayra_AI_Provider_Manager {

    private static $instance = null;

    private $providers = array();

    private $active_provider_name = 'nvidia';

    private function __construct() {
        $this->register_default_providers();
    }

    public static function instance() {
        if ( is_null( self::$instance ) ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function register_default_providers() {
        $this->register_provider( new Koshvayra_NVIDIA_Provider() );
        $this->register_provider( new Koshvayra_OpenAI_Provider() );
        $this->register_provider( new Koshvayra_Anthropic_Provider() );
        $this->register_provider( new Koshvayra_GoogleAI_Provider() );
    }

    public function register_provider( Koshvayra_AI_Provider $provider ) {
        $name = $provider->get_name();

        if ( empty( $name ) ) {
            return false;
        }

        $this->providers[ $name ] = $provider;

        return true;
    }

    public function get_provider( $name = '' ) {
        if ( '' === $name ) {
            $name = $this->active_provider_name;
        }

        if ( ! isset( $this->providers[ $name ] ) ) {
            return null;
        }

        return $this->providers[ $name ];
    }

    public function get_active_provider() {
        return $this->get_provider( $this->active_provider_name );
    }

    public function set_active_provider( $name ) {
        if ( ! isset( $this->providers[ $name ] ) ) {
            return false;
        }

        $this->active_provider_name = $name;

        return true;
    }

    public function get_provider_names() {
        return array_keys( $this->providers );
    }

    public function has_provider( $name ) {
        return isset( $this->providers[ $name ] );
    }

    public function initialize_provider_from_settings() {
        $appearance = Koshvayra_Settings::get_appearance();
        $provider_name = isset( $appearance['ai_provider'] ) ? sanitize_key( $appearance['ai_provider'] ) : 'nvidia';

        $provider_api_keys = $this->get_all_provider_api_keys();
        $api_key = isset( $provider_api_keys[ $provider_name ] ) ? $provider_api_keys[ $provider_name ] : '';

        $provider = $this->get_provider( $provider_name );

        if ( ! $provider ) {
            $provider = $this->get_provider( 'nvidia' );
            $provider_name = 'nvidia';
            $api_key = isset( $provider_api_keys['nvidia'] ) ? $provider_api_keys['nvidia'] : '';
        }

        if ( $provider && '' !== $api_key ) {
            $provider->set_api_key( $api_key );

            $model_key = $provider_name . '_model';
            if ( isset( $appearance[ $model_key ] ) && ! empty( $appearance[ $model_key ] ) ) {
                $provider->set_model( sanitize_text_field( $appearance[ $model_key ] ) );
            } else {
                $provider->set_model( $provider->get_default_model() );
            }

            $this->set_active_provider( $provider_name );
        }
    }

    public function get_all_provider_api_keys() {
        $api_keys = array(
            'nvidia'    => Koshvayra_Settings::get_api_key( 'nvidia' ),
            'openai'    => get_option( 'koshvayra_openai_api_key', '' ),
            'anthropic' => get_option( 'koshvayra_anthropic_api_key', '' ),
            'google'    => get_option( 'koshvayra_google_api_key', '' ),
        );

        return array_filter( $api_keys, function( $key ) {
            return ! empty( $key );
        } );
    }

    public function has_any_api_key() {
        $keys = $this->get_all_provider_api_keys();
        return ! empty( $keys );
    }

    public function get_available_providers_with_keys() {
        $providers = array();
        $api_keys = $this->get_all_provider_api_keys();

        foreach ( $this->providers as $name => $provider ) {
            $providers[ $name ] = array(
                'name'    => $provider->get_name(),
                'label'   => $this->get_provider_label( $name ),
                'has_key' => isset( $api_keys[ $name ] ) && '' !== $api_keys[ $name ],
                'models'  => $this->get_provider_models( $name ),
            );
        }

        return $providers;
    }

    private function get_provider_label( $name ) {
        $labels = array(
            'nvidia'    => 'NVIDIA NIM',
            'openai'    => 'OpenAI (ChatGPT)',
            'anthropic' => 'Anthropic (Claude)',
            'google'    => 'Google AI (Gemini)',
        );

        return isset( $labels[ $name ] ) ? $labels[ $name ] : ucfirst( $name );
    }

    private function get_provider_models( $name ) {
        $models = array(
            'nvidia' => array(
                'meta/llama-3.1-8b-instruct'  => 'Llama 3.1 8B',
                'meta/llama-3.1-70b-instruct' => 'Llama 3.1 70B',
                'meta/llama-3.1-405b-instruct'=> 'Llama 3.1 405B',
                'mistralai/mixtral-8x7b-instruct-v0.1' => 'Mixtral 8x7B',
                'nvidia/llama-3.1-nemotron-70b-instruct' => 'Nemotron 70B',
            ),
            'openai' => array(
                'gpt-4o-mini'      => 'GPT-4o Mini',
                'gpt-4o'           => 'GPT-4o',
                'gpt-4-turbo'      => 'GPT-4 Turbo',
                'gpt-3.5-turbo'    => 'GPT-3.5 Turbo',
            ),
            'anthropic' => array(
                'claude-sonnet-4-20250514'     => 'Claude Sonnet 4',
                'claude-3-5-sonnet-20241022'   => 'Claude 3.5 Sonnet',
                'claude-3-5-haiku-20241022'    => 'Claude 3.5 Haiku',
                'claude-3-opus-20240229'       => 'Claude 3 Opus',
            ),
            'google' => array(
                'gemini-2.0-flash'              => 'Gemini 2.0 Flash',
                'gemini-1.5-flash'              => 'Gemini 1.5 Flash',
                'gemini-1.5-pro'               => 'Gemini 1.5 Pro',
                'gemini-1.5-flash-8b'          => 'Gemini 1.5 Flash 8B',
            ),
        );

        return isset( $models[ $name ] ) ? $models[ $name ] : array();
    }
}