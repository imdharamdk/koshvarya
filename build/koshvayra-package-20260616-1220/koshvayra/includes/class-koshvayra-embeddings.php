<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Koshvayra_Embeddings {

    const EMBEDDINGS_CACHE_KEY    = 'koshvayra_embeddings_v1';
    const EMBEDDING_MODEL         = 'nvidia/embeddings';
    const EMBEDDING_ENDPOINT      = 'https://integrate.api.nvidia.com/v1/embeddings';
    const DIMENSIONS              = 768;
    const MAX_BATCH_SIZE          = 16;

    private $embeddings_cache = null;

    public function __construct() {
        add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
    }

    public function register_rest_routes() {
        register_rest_route(
            'koshvayra/v2',
            '/embeddings/rebuild',
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'handle_rebuild_request' ),
                'permission_callback' => array( $this, 'check_admin_permission' ),
            )
        );

        register_rest_route(
            'koshvayra/v2',
            '/embeddings/status',
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'handle_status_request' ),
                'permission_callback' => '__return_true',
            )
        );
    }

    public function check_admin_permission( $request ) {
        return current_user_can( 'manage_options' );
    }

    public function handle_rebuild_request( $request ) {
        if ( ! current_user_can( 'manage_options' ) ) {
            return new WP_Error( 'forbidden', 'Admin access required.', array( 'status' => 403 ) );
        }

        $nonce = $request->get_header( 'x-koshvayra-nonce' );

        if ( empty( $nonce ) || ! wp_verify_nonce( $nonce, 'koshvayra_nonce' ) ) {
            return new WP_Error( 'invalid_nonce', 'Invalid nonce.', array( 'status' => 403 ) );
        }

        $force = (bool) $request->get_param( 'force' );

        $result = $this->rebuild_embeddings_index( $force );

        if ( is_wp_error( $result ) ) {
            return $result;
        }

        return rest_ensure_response(
            array(
                'success' => true,
                'data'    => $result,
            )
        );
    }

    public function handle_status_request( $request ) {
        $embeddings = $this->get_embeddings_cache();

        $stats = array(
            'total_vectors'  => 0,
            'last_updated'    => get_option( 'koshvayra_embeddings_version', '' ),
            'indexed_docs'    => 0,
            'dimension'       => self::DIMENSIONS,
        );

        if ( is_array( $embeddings ) && ! empty( $embeddings ) ) {
            $stats['total_vectors'] = count( $embeddings );
            $doc_ids = array();
            foreach ( $embeddings as $vector ) {
                if ( isset( $vector['document_id'] ) ) {
                    $doc_ids[ $vector['document_id'] ] = true;
                }
            }
            $stats['indexed_docs'] = count( $doc_ids );
        }

        return rest_ensure_response(
            array(
                'success' => true,
                'data'    => $stats,
            )
        );
    }

    public function rebuild_embeddings_index( $force = false ) {
        if ( ! $force ) {
            $cached = $this->get_embeddings_cache();
            if ( is_array( $cached ) && ! empty( $cached ) ) {
                return array(
                    'indexed'   => count( $cached ),
                    'skipped'   => true,
                    'timestamp' => get_option( 'koshvayra_embeddings_version', '' ),
                );
            }
        }

        $api_key = Koshvayra_Settings::get_api_key();

        if ( '' === $api_key ) {
            return new WP_Error( 'missing_api_key', 'NVIDIA API key is required for embeddings.', array( 'status' => 400 ) );
        }

        require_once KOSHVAYRA_PLUGIN_DIR . 'includes/class-koshvayra-api.php';
        $api = new Koshvayra_API( false );
        $documents = $api->get_site_documents( true );

        if ( empty( $documents ) ) {
            delete_transient( self::EMBEDDINGS_CACHE_KEY );
            update_option( 'koshvayra_embeddings_version', time(), false );
            return array(
                'indexed'   => 0,
                'skipped'   => false,
                'timestamp' => time(),
            );
        }

        $embeddings = array();
        $batches = array_chunk( $documents, self::MAX_BATCH_SIZE, true );

        foreach ( $batches as $batch ) {
            $batch_embeddings = $this->generate_batch_embeddings( $batch, $api_key );

            if ( is_wp_error( $batch_embeddings ) ) {
                continue;
            }

            $embeddings = array_merge( $embeddings, $batch_embeddings );
        }

        if ( ! empty( $embeddings ) ) {
            set_transient( self::EMBEDDINGS_CACHE_KEY, $embeddings, 12 * HOUR_IN_SECONDS );
            update_option( 'koshvayra_embeddings_version', time(), false );
        }

        return array(
            'indexed'   => count( $embeddings ),
            'skipped'   => false,
            'timestamp' => time(),
        );
    }

    private function generate_batch_embeddings( $documents, $api_key ) {
        $texts = array();

        foreach ( $documents as $document ) {
            $text = isset( $document['title'] ) ? $document['title'] : '';
            $text .= ' ' . ( isset( $document['excerpt'] ) ? $document['excerpt'] : '' );
            $text .= ' ' . ( isset( $document['content'] ) ? $document['content'] : '' );
            $text = trim( $text );

            if ( ! empty( $text ) ) {
                $texts[ $document['id'] ] = $this->limit_text( $text, 2000 );
            }
        }

        if ( empty( $texts ) ) {
            return array();
        }

        $body = array(
            'model'       => self::EMBEDDING_MODEL,
            'input'       => array_values( $texts ),
            'encoding_format' => 'float',
        );

        $args = array(
            'body'        => wp_json_encode( $body ),
            'headers'     => array(
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $api_key,
            ),
            'timeout'     => 60,
            'redirection' => 3,
        );

        $response = wp_remote_post( self::EMBEDDING_ENDPOINT, $args );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $response_code = wp_remote_retrieve_response_code( $response );
        $raw_body      = wp_remote_retrieve_body( $response );
        $data          = json_decode( $raw_body, true );

        if ( 200 !== $response_code || ! is_array( $data ) || ! isset( $data['data'] ) ) {
            return new WP_Error( 'embeddings_api_error', 'Failed to generate embeddings.' );
        }

        $results = array();
        $id_map  = array_keys( $texts );
        $id_map  = array_values( $id_map );

        foreach ( $data['data'] as $index => $embedding_data ) {
            if ( ! isset( $id_map[ $index ], $documents[ $id_map[ $index ] ] ) ) {
                continue;
            }

            $doc_id = $id_map[ $index ];
            $doc    = $documents[ $doc_id ];

            $results[] = array(
                'document_id' => (int) $doc_id,
                'title'       => isset( $doc['title'] ) ? $doc['title'] : '',
                'type'        => isset( $doc['type'] ) ? $doc['type'] : '',
                'url'         => isset( $doc['url'] ) ? $doc['url'] : '',
                'vector'      => isset( $embedding_data['embedding'] ) ? $embedding_data['embedding'] : array(),
                'text'        => isset( $texts[ $doc_id ] ) ? $texts[ $doc_id ] : '',
            );
        }

        return $results;
    }

    public function get_embeddings_cache( $force_refresh = false ) {
        if ( is_array( $this->embeddings_cache ) && ! $force_refresh ) {
            return $this->embeddings_cache;
        }

        if ( ! $force_refresh ) {
            $cached = get_transient( self::EMBEDDINGS_CACHE_KEY );
            if ( is_array( $cached ) ) {
                $this->embeddings_cache = $cached;
                return $cached;
            }
        }

        $api_key = Koshvayra_Settings::get_api_key();

        if ( '' === $api_key ) {
            return array();
        }

        $this->rebuild_embeddings_index( false );

        $this->embeddings_cache = get_transient( self::EMBEDDINGS_CACHE_KEY );

        return is_array( $this->embeddings_cache ) ? $this->embeddings_cache : array();
    }

    public function cosine_similarity( array $vec_a, array $vec_b ) {
        if ( empty( $vec_a ) || empty( $vec_b ) || count( $vec_a ) !== count( $vec_b ) ) {
            return 0.0;
        }

        $dot_product = 0.0;
        $magnitude_a = 0.0;
        $magnitude_b = 0.0;

        for ( $i = 0; $i < count( $vec_a ); $i++ ) {
            $dot_product += $vec_a[ $i ] * $vec_b[ $i ];
            $magnitude_a += $vec_a[ $i ] * $vec_a[ $i ];
            $magnitude_b += $vec_b[ $i ] * $vec_b[ $i ];
        }

        $magnitude_a = sqrt( $magnitude_a );
        $magnitude_b = sqrt( $magnitude_b );

        if ( 0.0 === $magnitude_a || 0.0 === $magnitude_b ) {
            return 0.0;
        }

        return $dot_product / ( $magnitude_a * $magnitude_b );
    }

    public function search_similar( $query, $limit = 10 ) {
        $embeddings = $this->get_embeddings_cache();

        if ( empty( $embeddings ) ) {
            return array();
        }

        $query_embedding = $this->generate_query_embedding( $query );

        if ( is_wp_error( $query_embedding ) || empty( $query_embedding ) ) {
            return array();
        }

        $scored = array();

        foreach ( $embeddings as $embedding ) {
            if ( empty( $embedding['vector'] ) ) {
                continue;
            }

            $similarity = $this->cosine_similarity( $query_embedding, $embedding['vector'] );

            if ( $similarity > 0.5 ) {
                $scored[] = array(
                    'document_id' => isset( $embedding['document_id'] ) ? (int) $embedding['document_id'] : 0,
                    'title'       => isset( $embedding['title'] ) ? $this->clean_text( $embedding['title'] ) : '',
                    'type'        => isset( $embedding['type'] ) ? $this->clean_text( $embedding['type'] ) : '',
                    'url'         => isset( $embedding['url'] ) ? esc_url_raw( $embedding['url'] ) : '',
                    'text'        => isset( $embedding['text'] ) ? $this->limit_text( $embedding['text'], 500 ) : '',
                    'score'       => $similarity,
                );
            }
        }

        usort(
            $scored,
            function ( $a, $b ) {
                if ( $a['score'] === $b['score'] ) {
                    return 0;
                }
                return ( $a['score'] > $b['score'] ) ? -1 : 1;
            }
        );

        return array_slice( $scored, 0, max( 1, (int) $limit ) );
    }

    private function generate_query_embedding( $query ) {
        $api_key = Koshvayra_Settings::get_api_key();

        if ( '' === $api_key ) {
            return new WP_Error( 'missing_api_key', 'API key required.' );
        }

        $body = array(
            'model'          => self::EMBEDDING_MODEL,
            'input'          => array( $this->clean_text( $query ) ),
            'encoding_format' => 'float',
        );

        $args = array(
            'body'        => wp_json_encode( $body ),
            'headers'     => array(
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $api_key,
            ),
            'timeout'     => 30,
        );

        $response = wp_remote_post( self::EMBEDDING_ENDPOINT, $args );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $data = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( ! is_array( $data ) || ! isset( $data['data'][0]['embedding'] ) ) {
            return new WP_Error( 'embedding_failed', 'Failed to generate query embedding.' );
        }

        return $data['data'][0]['embedding'];
    }

    public function clear_embeddings_cache() {
        delete_transient( self::EMBEDDINGS_CACHE_KEY );
        $this->embeddings_cache = null;
    }

    private function clean_text( $text ) {
        $text = is_scalar( $text ) ? (string) $text : '';
        $text = strip_shortcodes( $text );
        $text = wp_strip_all_tags( $text );
        $text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
        $text = preg_replace( '/\s+/u', ' ', $text );

        return trim( $text );
    }

    private function limit_text( $text, $limit ) {
        $text = $this->clean_text( $text );

        if ( strlen( $text ) <= $limit ) {
            return $text;
        }

        return rtrim( substr( $text, 0, max( 0, $limit - 3 ) ) ) . '...';
    }
}