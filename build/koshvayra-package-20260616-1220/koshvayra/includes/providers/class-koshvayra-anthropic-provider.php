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

    public function build_chat_payload( $messages, $tools = null, $stream = false ) {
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
            'stream'     => (bool) $stream,
        );

        if ( '' !== $system_message ) {
            $body['system'] = $system_message;
        }

        if ( ! empty( $tools ) && is_array( $tools ) ) {
            $anthropic_tools = $this->convert_tools_to_anthropic_format( $tools );
            if ( ! empty( $anthropic_tools ) ) {
                $body['tools'] = $anthropic_tools;
            }
        }

        return $body;
    }

    private function convert_tools_to_anthropic_format( $tools ) {
        $anthropic_tools = array();

        foreach ( $tools as $tool ) {
            if ( ! isset( $tool['function'] ) ) {
                continue;
            }

            $func = $tool['function'];

            $anthropic_tools[] = array(
                'name'        => isset( $func['name'] ) ? $func['name'] : '',
                'description' => isset( $func['description'] ) ? $func['description'] : '',
                'input_schema' => isset( $func['parameters'] ) ? $func['parameters'] : array(
                    'type'       => 'object',
                    'properties' => array(),
                ),
            );
        }

        return $anthropic_tools;
    }

    public function parse_response( $response_body ) {
        if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $response_body ) ) {
            return new WP_Error( 'invalid_response', 'Invalid response from Anthropic API.' );
        }

        $content = '';
        $tool_calls = array();

        if ( isset( $response_body['content'] ) && is_array( $response_body['content'] ) ) {
            foreach ( $response_body['content'] as $block ) {
                if ( 'text' === $block['type'] && isset( $block['text'] ) ) {
                    $content .= $block['text'];
                } elseif ( 'tool_use' === $block['type'] ) {
                    $tool_calls[] = array(
                        'id'       => isset( $block['id'] ) ? $block['id'] : '',
                        'type'     => 'function',
                        'function' => array(
                            'name'      => isset( $block['name'] ) ? $block['name'] : '',
                            'arguments' => isset( $block['input'] ) ? wp_json_encode( $block['input'] ) : '{}',
                        ),
                    );
                }
            }
        }

        return array(
            'content'    => trim( $content ),
            'tool_calls' => $tool_calls,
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