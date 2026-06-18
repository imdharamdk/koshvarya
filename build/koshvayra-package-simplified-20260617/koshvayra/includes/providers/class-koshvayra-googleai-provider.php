<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once KOSHVAYRA_PLUGIN_DIR . 'includes/providers/class-koshvayra-ai-provider.php';

class Koshvayra_GoogleAI_Provider extends Koshvayra_AI_Provider {

    const ENDPOINT = 'https://generativelanguage.googleapis.com/v1beta/models';

    private $api_key_override = '';

    public function get_name() {
        return 'google';
    }

    public function get_endpoint() {
        return self::ENDPOINT;
    }

    public function get_default_model() {
        return 'gemini-2.0-flash';
    }

    public function set_api_key( $api_key ) {
        parent::set_api_key( $api_key );
        $this->api_key_override = $api_key;
    }

    public function get_endpoint_url( $model = '' ) {
        $model = '' !== $model ? $model : $this->model;
        $key   = '' !== $this->api_key_override ? $this->api_key_override : $this->api_key;
        return self::ENDPOINT . '/' . $model . ':generateContent?key=' . $key;
    }

    public function build_chat_payload( $messages ) {
        $contents = array();
        $system_instruction = '';

        foreach ( $messages as $msg ) {
            if ( 'system' === $msg['role'] ) {
                $system_instruction = $msg['content'];
                continue;
            }

            $role = 'user' === $msg['role'] ? 'user' : 'model';

            $contents[] = array(
                'role'  => $role,
                'parts' => array(
                    array( 'text' => $msg['content'] ),
                ),
            );
        }

        $body = array(
            'contents'   => $contents,
            'generation_config' => array(
                'max_output_tokens' => max( 128, min( 8192, (int) apply_filters( 'koshvayra_google_max_tokens', 2048 ) ) ),
                'temperature'        => 0.2,
                'top_p'             => 0.7,
            ),
        );

        if ( '' !== $system_instruction ) {
            $body['system_instruction'] = array(
                'parts' => array(
                    array( 'text' => $system_instruction ),
                ),
            );
        }

        return $body;
    }

    public function parse_response( $response_body ) {
        if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $response_body ) ) {
            return new WP_Error( 'invalid_response', 'Invalid response from Google AI API.' );
        }

        $content = '';
        if ( isset( $response_body['candidates'][0]['content']['parts'] ) ) {
            foreach ( $response_body['candidates'][0]['content']['parts'] as $part ) {
                if ( isset( $part['text'] ) && '' !== $part['text'] ) {
                    $content .= $part['text'];
                }
            }
        }

        return array(
            'content'    => trim( $content ),
            'raw'        => $response_body,
        );
    }

    public function parse_stream_chunk( $chunk_line ) {
        if ( empty( $chunk_line ) ) {
            return null;
        }

        $data = json_decode( $chunk_line, true );

        if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $data ) ) {
            return null;
        }

        if ( isset( $data['done'] ) && true === $data['done'] ) {
            return array(
                'done'    => true,
                'content' => '',
                'raw'     => null,
            );
        }

        $content = '';

        if ( isset( $data['candidates'][0]['content']['parts'][0]['text'] ) ) {
            $content = $data['candidates'][0]['content']['parts'][0]['text'];
        }

        return array(
            'done'    => false,
            'content' => $content,
            'raw'     => $data,
        );
    }

    public function get_headers() {
        return array(
            'Content-Type' => 'application/json',
        );
    }
}
