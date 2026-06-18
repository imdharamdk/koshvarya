<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once KOSHVAYRA_PLUGIN_DIR . 'includes/providers/class-koshvayra-ai-provider.php';

class Koshvayra_NVIDIA_Provider extends Koshvayra_AI_Provider {

    const ENDPOINT = 'https://integrate.api.nvidia.com/v1/chat/completions';

    public function get_name() {
        return 'nvidia';
    }

    public function get_endpoint() {
        return self::ENDPOINT;
    }

    public function get_default_model() {
        return 'meta/llama-3.1-8b-instruct';
    }

    public function build_chat_payload( $messages, $tools = null, $stream = false ) {
        $body = array(
            'model'       => $this->model,
            'messages'    => $messages,
            'max_tokens'  => max( 128, min( 1024, (int) apply_filters( 'koshvayra_nvidia_max_tokens', 420 ) ) ),
            'temperature' => 0.2,
            'top_p'       => 0.7,
            'stream'      => (bool) $stream,
        );

        if ( ! empty( $tools ) && is_array( $tools ) ) {
            $body['tools'] = $tools;
        }

        return $body;
    }

    public function parse_response( $response_body ) {
        if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $response_body ) ) {
            return new WP_Error( 'invalid_response', 'Invalid response from NVIDIA API.' );
        }

        if ( ! isset( $response_body['choices'][0]['message'] ) ) {
            return new WP_Error( 'unexpected_response', 'Unexpected response from NVIDIA API.' );
        }

        $message = $response_body['choices'][0]['message'];

        return array(
            'content'     => isset( $message['content'] ) ? trim( (string) $message['content'] ) : '',
            'tool_calls'  => isset( $message['tool_calls'] ) ? $message['tool_calls'] : array(),
            'raw'         => $response_body,
        );
    }

    public function parse_stream_chunk( $chunk_line ) {
        if ( empty( $chunk_line ) || 0 !== strpos( $chunk_line, 'data: ' ) ) {
            return null;
        }

        $json_str = trim( substr( $chunk_line, 6 ) );

        if ( '[DONE]' === $json_str ) {
            return array(
                'done'       => true,
                'content'    => '',
                'raw'        => null,
            );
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
            'done'       => false,
            'content'    => $content,
            'raw'        => $data,
        );
    }

    public function get_headers() {
        return array(
            'Content-Type'  => 'application/json',
            'Authorization' => 'Bearer ' . $this->api_key,
        );
    }
}