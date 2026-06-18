<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Koshvayra_Streaming_Handler {

    private $provider_manager = null;

    public function __construct() {
        $this->provider_manager = Koshvayra_AI_Provider_Manager::instance();
    }

    public function handle_streaming_request( $question, $history = array(), $system_context = '' ) {
        $api_key = Koshvayra_Settings::get_api_key();

        if ( '' === $api_key ) {
            return new WP_Error( 'missing_api_key', 'NVIDIA API key is missing.', array( 'status' => 500 ) );
        }

        $provider = $this->provider_manager->get_active_provider();

        if ( ! $provider ) {
            return new WP_Error( 'no_provider', 'No AI provider configured.', array( 'status' => 500 ) );
        }

        $provider->set_api_key( $api_key );

        $messages = array(
            array(
                'role'    => 'system',
                'content' => $system_context,
            ),
        );

        foreach ( $history as $message ) {
            $messages[] = $message;
        }

        $messages[] = array(
            'role'    => 'user',
            'content' => $question,
        );

        $appearance   = Koshvayra_Settings::get_appearance();
        $tools        = null;

        if ( ! empty( $appearance['tool_calling_enabled'] ) && class_exists( 'Koshvayra_Tools' ) ) {
            $tools_obj = new Koshvayra_Tools();
            $tools     = $tools_obj->get_tool_schemas();
        }

        $body = $provider->build_chat_payload( $messages, $tools, true );

        $args = array(
            'body'        => wp_json_encode( $body ),
            'headers'     => $provider->get_headers(),
            'timeout'     => 60,
            'stream'      => true,
            'blocking'    => false,
        );

        $response = wp_remote_post( $provider->get_endpoint(), $args );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        return array(
            'stream'  => true,
            'body'    => $response,
            'tools'   => $tools,
        );
    }

    public function parse_stream_response( $chunks ) {
        $full_content  = '';
        $tool_calls    = array();
        $final_data    = null;

        if ( ! is_resource( $chunks['body'] ) && ! $chunks['body'] instanceof WP_HTTP_Requests_Response ) {
            return new WP_Error( 'invalid_stream', 'Invalid stream response.' );
        }

        if ( $chunks['body'] instanceof WP_HTTP_Requests_Response ) {
            $body = $chunks['body']->get_body();

            if ( is_string( $body ) ) {
                $lines = explode( "\n", $body );

                foreach ( $lines as $line ) {
                    $line = trim( $line );

                    if ( empty( $line ) ) {
                        continue;
                    }

                    $chunk_data = $this->parse_line( $line );

                    if ( null === $chunk_data ) {
                        continue;
                    }

                    if ( true === $chunk_data['done'] ) {
                        $final_data = $chunk_data;
                        break;
                    }

                    $full_content .= $chunk_data['content'];
                }
            }
        }

        return array(
            'content'    => $full_content,
            'tool_calls' => $tool_calls,
            'done'       => null !== $final_data,
        );
    }

    private function parse_line( $line ) {
        if ( 0 !== strpos( $line, 'data: ' ) ) {
            return null;
        }

        $json_str = trim( substr( $line, 6 ) );

        if ( '[DONE]' === $json_str ) {
            return array( 'done' => true, 'content' => '' );
        }

        $data = json_decode( $json_str, true );

        if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $data ) ) {
            return null;
        }

        $content = '';

        if ( isset( $data['choices'][0]['delta']['content'] ) ) {
            $content = $data['choices'][0]['delta']['content'];
        }

        return array(
            'done'    => false,
            'content' => $content,
            'raw'     => $data,
        );
    }

    public function get_provider() {
        return $this->provider_manager->get_active_provider();
    }
}