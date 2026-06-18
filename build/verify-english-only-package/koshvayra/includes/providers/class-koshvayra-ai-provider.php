<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

abstract class Koshvayra_AI_Provider {

    protected $api_key = '';
    protected $model  = 'meta/llama-3.1-8b-instruct';

    abstract public function get_name();

    abstract public function get_endpoint();

    abstract public function get_default_model();

    public function __construct( $api_key = '' ) {
        $this->api_key = $api_key;
    }

    public function set_api_key( $api_key ) {
        $this->api_key = $api_key;
    }

    public function set_model( $model ) {
        $this->model = $model;
    }

    public function get_model() {
        return $this->model;
    }

    protected function get_headers() {
        return array(
            'Content-Type'  => 'application/json',
            'Authorization' => 'Bearer ' . $this->api_key,
        );
    }

    abstract public function build_chat_payload( $messages, $tools = null, $stream = false );

    abstract public function parse_response( $response_body );

    abstract public function parse_stream_chunk( $chunk_line );

    public function validate_api_key() {
        return ! empty( $this->api_key );
    }

    protected function prepare_messages( $system_context, $history, $user_question ) {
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
            'content' => $user_question,
        );

        return $messages;
    }
}