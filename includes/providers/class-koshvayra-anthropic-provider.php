<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once KOSHVAYRA_PLUGIN_DIR . 'includes/providers/class-koshvayra-ai-provider.php';

class Koshvayra_Anthropic_Provider extends Koshvayra_AI_Provider {

    const ENDPOINT = 'https://api.anthropic.com/v1/messages';

    public function get_name() {
        return 'anthropic';
    }

    public function get_endpoint() {
        return self::ENDPOINT;
    }

    public function get_default_model() {
        return 'claude-sonnet-4-20250514';
    }

    public function build_chat_payload( $messages ) {
        $system_message = '';
        $chat_messages = array();

        foreach ( $messages as $msg ) {
            if ( 'system' === $msg['role'] ) {
                $system_message = $msg['content'];
            } else {
                $chat_messages[] = $msg;
            }
        }

        $body = array(
            'model'      => $this->model,
            'messages'   => $chat_messages,
            'max_tokens' => max( 128, min( 4096, (int) apply_filters( 'koshvayra_anthropic_max_tokens', 1024 ) ) ),
            'temperature' => 0.2,
            'stream'     => false,
        );

        if ( '' !== $system_message ) {
            $body['system'] = $system_message;
        }

        return $body;
    }

    public function parse_response( $response_body ) {
        if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $response_body ) ) {
            return new WP_Error( 'invalid_response', 'Invalid response from Anthropic API.' );
        }

        $content = '';
        if ( isset( $response_body['content'] ) && is_array( $response_body['content'] ) ) {
            foreach ( $response_body['content'] as $block ) {
                if ( 'text' === $block['type'] && isset( $block['text'] ) ) {
                    $content .= $block['text'];
                }
            }
        }

        return array(
            'content'    => trim( $content ),
            'raw'        => $response_body,
        );
    }

    public function parse_stream_chunk( $chunk_line ) {
        if ( empty( $chunk_line ) || 0 !== strpos( $chunk_line, 'data: ' ) ) {
            return null;
        }

        $json_str = trim( substr( $chunk_line, 6 ) );

        if ( '[DONE]' === $json_str ) {
            return array(
                'done'    => true,
                'content' => '',
                'raw'     => null,
            );
        }

        $data = json_decode( $json_str, true );

        if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $data ) ) {
            return null;
        }

        $content = '';

        if ( isset( $data['content_block']['text'] ) ) {
            $content = $data['content_block']['text'];
        }

        return array(
            'done'    => false,
            'content' => $content,
            'raw'     => $data,
        );
    }

    public function get_headers() {
        return array(
            'Content-Type'   => 'application/json',
            'x-api-key'      => $this->api_key,
            'anthropic-version' => '2023-06-01',
        );
    }
}
