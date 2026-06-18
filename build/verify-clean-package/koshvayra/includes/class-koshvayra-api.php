<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

class Koshvayra_API {

    const CONTEXT_CACHE_KEY         = 'koshvayra_site_documents_v3';
    const CHUNK_CACHE_KEY           = 'koshvayra_site_chunks_v3';
    const REST_NAMESPACE            = 'koshvayra/v2';
    const REST_CHAT_ROUTE           = '/chat';
    const REST_SEARCH_ROUTE         = '/search';
    const REST_CONFIG_ROUTE         = '/config';
    const MAX_DOCUMENTS_IN_CONTEXT  = 8;
    const MAX_FALLBACK_DOCUMENTS    = 3;
    const MAX_CONTEXT_CHARS         = 6500;
    const MAX_CHUNKS_PER_DOCUMENT   = 14;
    const MAX_RETRIEVED_CHUNKS      = 10;
    const CHUNK_TARGET_CHARS        = 900;
    const CHUNK_OVERLAP_CHARS       = 180;
    const NVIDIA_API_URL            = 'https://integrate.api.nvidia.com/v1/chat/completions';
    const AUTO_TRAINING_CRON_HOOK   = 'koshvayra_auto_training_reindex';
    const AUTO_TRAINING_ASYNC_HOOK  = 'koshvayra_auto_training_async_reindex';
    const AUTO_TRAINING_INTERVAL    = 'koshvayra_every_six_hours';

    private $site_documents_cache = null;
    private $site_chunks_cache    = null;
    private $tools                = null;

    public function __construct( $register_hooks = true ) {
        if ( ! $register_hooks ) {
            return;
        }

        require_once KOSHVAYRA_PLUGIN_DIR . 'includes/class-koshvayra-tools.php';
        $this->tools = new Koshvayra_Tools();

        add_filter( 'cron_schedules', array( $this, 'register_cron_schedules' ) );
        add_action( self::AUTO_TRAINING_CRON_HOOK, array( $this, 'run_auto_training_reindex' ) );
        add_action( self::AUTO_TRAINING_ASYNC_HOOK, array( $this, 'run_auto_training_reindex' ) );
        add_action( 'wp_ajax_koshvayra_ask', array( $this, 'handle_ask_request' ) );
        add_action( 'wp_ajax_nopriv_koshvayra_ask', array( $this, 'handle_ask_request' ) );
        add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
        add_filter( 'rest_pre_serve_request', array( $this, 'maybe_send_headless_cors_headers' ), 10, 4 );
        add_action( 'save_post', array( $this, 'handle_content_change' ) );
        add_action( 'deleted_post', array( $this, 'handle_content_change' ) );
        add_action( 'trashed_post', array( $this, 'handle_content_change' ) );
        add_action( 'edited_terms', array( $this, 'handle_content_change' ) );
        add_action( 'update_option_blogname', array( $this, 'handle_content_change' ) );
        add_action( 'update_option_blogdescription', array( $this, 'handle_content_change' ) );

        if ( $this->is_auto_training_enabled() ) {
            $this->schedule_auto_training_reindex();
            return;
        }

        self::clear_auto_training_schedule();
        self::clear_async_reindex_jobs();
    }

    public static function prime_context_cache() {
        $api = new self( false );
        $api->warm_index( true );
    }

    public static function flush_context_cache() {
        delete_transient( self::CONTEXT_CACHE_KEY );
        delete_transient( self::CHUNK_CACHE_KEY );
    }

    public static function ensure_auto_training_schedule() {
        $api = new self( false );
        add_filter( 'cron_schedules', array( $api, 'register_cron_schedules' ) );
        $api->schedule_auto_training_reindex();
    }

    public static function clear_auto_training_schedule() {
        $timestamp = wp_next_scheduled( self::AUTO_TRAINING_CRON_HOOK );

        while ( $timestamp ) {
            wp_unschedule_event( $timestamp, self::AUTO_TRAINING_CRON_HOOK );
            $timestamp = wp_next_scheduled( self::AUTO_TRAINING_CRON_HOOK );
        }
    }

    public static function clear_async_reindex_jobs() {
        $timestamp = wp_next_scheduled( self::AUTO_TRAINING_ASYNC_HOOK );

        while ( $timestamp ) {
            wp_unschedule_event( $timestamp, self::AUTO_TRAINING_ASYNC_HOOK );
            $timestamp = wp_next_scheduled( self::AUTO_TRAINING_ASYNC_HOOK );
        }
    }

    public function clear_context_cache( $unused = null ) {
        self::flush_context_cache();
        $this->site_documents_cache = null;
        $this->site_chunks_cache    = null;
        update_option( 'koshvayra_context_version', time(), false );
    }

    public function handle_content_change( $unused = null ) {
        $this->clear_context_cache();
        $this->schedule_async_reindex();
    }

    public function run_auto_training_reindex() {
        if ( ! $this->is_auto_training_enabled() ) {
            return;
        }

        $this->warm_index( true );
    }

    public function register_cron_schedules( $schedules ) {
        if ( ! isset( $schedules[ self::AUTO_TRAINING_INTERVAL ] ) ) {
            $schedules[ self::AUTO_TRAINING_INTERVAL ] = array(
                'interval' => 6 * HOUR_IN_SECONDS,
                'display'  => __( 'Every 6 hours (Koshvayra Auto Training)', 'koshvayra' ),
            );
        }

        return $schedules;
    }

    /**
     * Registers REST API routes for chat and semantic search.
     */
    public function register_rest_routes() {
        register_rest_route(
            self::REST_NAMESPACE,
            self::REST_CHAT_ROUTE,
            array(
                'methods'             => 'POST',
                'callback'            => array( $this, 'handle_chat_rest_request' ),
                'permission_callback' => array( $this, 'can_access_rest_route' ),
            )
        );

        register_rest_route(
            self::REST_NAMESPACE,
            self::REST_SEARCH_ROUTE,
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'handle_search_rest_request' ),
                'permission_callback' => array( $this, 'can_access_rest_route' ),
            )
        );

        register_rest_route(
            self::REST_NAMESPACE,
            self::REST_CONFIG_ROUTE,
            array(
                'methods'             => 'GET',
                'callback'            => array( $this, 'handle_config_rest_request' ),
                'permission_callback' => '__return_true',
            )
        );
    }

    public function can_access_rest_route( $request ) {
        $nonce = $this->get_rest_request_nonce( $request );

        if ( $this->can_accept_rest_request( $request, $nonce ) ) {
            return true;
        }

        return new WP_Error( 'koshvayra_invalid_nonce', 'Invalid security token. Please refresh the page and try again.', array( 'status' => 403 ) );
    }

    private function get_rest_request_nonce( $request ) {
        $nonce = $request->get_header( 'x-koshvayra-nonce' );

        if ( is_scalar( $nonce ) && '' !== trim( (string) $nonce ) ) {
            return sanitize_text_field( (string) $nonce );
        }

        $nonce = $request->get_header( 'x-wp-nonce' );

        if ( is_scalar( $nonce ) && '' !== trim( (string) $nonce ) ) {
            return sanitize_text_field( (string) $nonce );
        }

        $nonce = $request->get_param( 'nonce' );

        if ( is_scalar( $nonce ) && '' !== trim( (string) $nonce ) ) {
            return sanitize_text_field( (string) $nonce );
        }

        $nonce = $request->get_param( '_wpnonce' );

        if ( is_scalar( $nonce ) && '' !== trim( (string) $nonce ) ) {
            return sanitize_text_field( (string) $nonce );
        }

        return '';
    }

    private function is_request_nonce_valid( $nonce ) {
        if ( '' === $nonce ) {
            return false;
        }

        if ( wp_verify_nonce( $nonce, 'koshvayra_nonce' ) ) {
            return true;
        }

        if ( wp_verify_nonce( $nonce, 'wp_rest' ) ) {
            return true;
        }

        return false;
    }

    public function maybe_send_headless_cors_headers( $served, $result, $request, $server ) {
        if ( ! $request instanceof WP_REST_Request || ! $this->is_koshvayra_rest_route( $request ) ) {
            return $served;
        }

        $origin = $this->get_request_origin();

        if ( '' === $origin || ! $this->is_headless_origin_allowed( $origin ) ) {
            return $served;
        }

        header( 'Access-Control-Allow-Origin: ' . $origin );
        header( 'Access-Control-Allow-Methods: POST, GET, OPTIONS' );
        header( 'Access-Control-Allow-Headers: Content-Type, X-Koshvayra-Nonce, X-WP-Nonce' );
        header( 'Vary: Origin', false );

        return $served;
    }

    private function is_koshvayra_rest_route( $request ) {
        $route = $request instanceof WP_REST_Request ? $request->get_route() : '';

        return 0 === strpos( $route, '/' . self::REST_NAMESPACE . '/' );
    }

    private function is_headless_rest_enabled() {
        $appearance = Koshvayra_Settings::get_appearance();

        return ! empty( $appearance['headless_rest_enabled'] );
    }

    private function get_request_origin() {
        $origin = function_exists( 'get_http_origin' ) ? get_http_origin() : '';

        if ( '' === $origin && isset( $_SERVER['HTTP_ORIGIN'] ) && is_scalar( $_SERVER['HTTP_ORIGIN'] ) ) {
            $origin = sanitize_text_field( wp_unslash( $_SERVER['HTTP_ORIGIN'] ) );
        }

        if ( '' === $origin ) {
            return '';
        }

        return untrailingslashit( esc_url_raw( $origin ) );
    }

    private function get_headless_allowed_origins() {
        $appearance = Koshvayra_Settings::get_appearance();
        $raw        = isset( $appearance['headless_allowed_origins'] ) ? (string) $appearance['headless_allowed_origins'] : '';
        $lines      = preg_split( '/\r\n|\r|\n/', $raw );
        $origins    = array();

        foreach ( $lines as $line ) {
            $origin = untrailingslashit( esc_url_raw( trim( $line ) ) );

            if ( '' !== $origin ) {
                $origins[] = strtolower( $origin );
            }
        }

        return apply_filters( 'koshvayra_headless_allowed_origins', array_values( array_unique( $origins ) ) );
    }

    private function is_headless_origin_allowed( $origin ) {
        if ( ! $this->is_headless_rest_enabled() ) {
            return false;
        }

        $origin = strtolower( untrailingslashit( esc_url_raw( $origin ) ) );

        if ( '' === $origin ) {
            return false;
        }

        return in_array( $origin, $this->get_headless_allowed_origins(), true );
    }

    private function can_accept_rest_request( $request, $nonce ) {
        if ( $this->is_request_nonce_valid( $nonce ) ) {
            return true;
        }

        return $this->is_headless_origin_allowed( $this->get_request_origin() );
    }

    public function handle_chat_rest_request( $request ) {
        $nonce = $this->get_rest_request_nonce( $request );

        if ( ! $this->can_accept_rest_request( $request, $nonce ) ) {
            return new WP_Error( 'koshvayra_invalid_nonce', 'Invalid security token. Please refresh the page and try again.', array( 'status' => 403 ) );
        }

        $params = $request->get_json_params();
        $params = is_array( $params ) ? $params : array();

        $question = '';
        $history  = '';

        if ( isset( $params['question'] ) && is_scalar( $params['question'] ) ) {
            $question = sanitize_textarea_field( (string) $params['question'] );
        } elseif ( is_scalar( $request->get_param( 'question' ) ) ) {
            $question = sanitize_textarea_field( (string) $request->get_param( 'question' ) );
        }

        if ( isset( $params['history'] ) ) {
            if ( is_string( $params['history'] ) ) {
                $history = sanitize_textarea_field( $params['history'] );
            } elseif ( is_array( $params['history'] ) ) {
                $history = wp_json_encode( $params['history'] );
            }
        } elseif ( is_scalar( $request->get_param( 'history' ) ) ) {
            $history = sanitize_textarea_field( (string) $request->get_param( 'history' ) );
        }

        $result = $this->process_chat_request( $question, $history );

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

    public function handle_search_rest_request( $request ) {
        $nonce = $this->get_rest_request_nonce( $request );

        if ( ! $this->can_accept_rest_request( $request, $nonce ) ) {
            return new WP_Error( 'koshvayra_invalid_nonce', 'Invalid security token. Please refresh the page and try again.', array( 'status' => 403 ) );
        }

        $query = is_scalar( $request->get_param( 'q' ) ) ? sanitize_text_field( (string) $request->get_param( 'q' ) ) : '';

        if ( '' === $query ) {
            return new WP_Error( 'koshvayra_empty_query', 'Please provide a search query.', array( 'status' => 400 ) );
        }

        if ( strlen( $query ) > 300 ) {
            return new WP_Error( 'koshvayra_query_too_long', 'Search query is too long. Please keep it under 300 characters.', array( 'status' => 400 ) );
        }

        if ( $this->is_rate_limited() ) {
            return new WP_Error( 'koshvayra_rate_limited', 'Too many requests. Please wait a few minutes and try again.', array( 'status' => 429 ) );
        }

        $chunks   = $this->get_site_chunks();
        $selected = $this->retrieve_relevant_chunks( $chunks, $query );

        if ( empty( $selected ) ) {
            $selected = $this->get_fallback_chunks( $chunks );
        }

        $results = array();

        foreach ( $selected as $chunk ) {
            $results[] = array(
                'document_id' => isset( $chunk['document_id'] ) ? (int) $chunk['document_id'] : 0,
                'title'       => isset( $chunk['title'] ) ? $this->clean_text( $chunk['title'] ) : '',
                'type'        => isset( $chunk['type'] ) ? $this->clean_text( $chunk['type'] ) : '',
                'url'         => isset( $chunk['url'] ) ? esc_url_raw( $chunk['url'] ) : '',
                'section'     => isset( $chunk['section'] ) ? $this->clean_text( $chunk['section'] ) : '',
                'snippet'     => isset( $chunk['text'] ) ? $this->limit_text( $chunk['text'], 260 ) : '',
                'terms'       => isset( $chunk['terms'] ) && is_array( $chunk['terms'] ) ? array_values( array_slice( $chunk['terms'], 0, 12 ) ) : array(),
            );
        }

        return rest_ensure_response(
            array(
                'success' => true,
                'data'    => array(
                    'query'   => $query,
                    'results' => $results,
                ),
            )
        );
    }

    public function handle_config_rest_request( $request ) {
        return rest_ensure_response(
            array(
                'success' => true,
                'data'    => array(
                    'nonce'           => wp_create_nonce( 'koshvayra_nonce' ),
                    'rest_nonce'      => wp_create_nonce( 'koshvayra_nonce' ),
                    'rest_chat_url'   => esc_url_raw( rest_url( self::REST_NAMESPACE . self::REST_CHAT_ROUTE ) ),
                    'rest_search_url' => esc_url_raw( rest_url( self::REST_NAMESPACE . self::REST_SEARCH_ROUTE ) ),
                    'generated_at'    => time(),
                ),
            )
        );
    }

    private function warm_index( $force_refresh = false ) {
        $this->get_site_documents( $force_refresh );
        $this->get_site_chunks( $force_refresh );
    }

    private function is_auto_training_enabled() {
        $appearance = Koshvayra_Settings::get_appearance();

        return ! empty( $appearance['auto_training_mode'] );
    }

    private function is_tool_calling_enabled() {
        $appearance = Koshvayra_Settings::get_appearance();

        return ! empty( $appearance['tool_calling_enabled'] );
    }

    private function schedule_auto_training_reindex() {
        if ( ! $this->is_auto_training_enabled() ) {
            return;
        }

        if ( ! wp_next_scheduled( self::AUTO_TRAINING_CRON_HOOK ) ) {
            wp_schedule_event( time() + 300, self::AUTO_TRAINING_INTERVAL, self::AUTO_TRAINING_CRON_HOOK );
        }
    }

    private function schedule_async_reindex() {
        if ( ! $this->is_auto_training_enabled() ) {
            return;
        }

        if ( ! wp_next_scheduled( self::AUTO_TRAINING_ASYNC_HOOK ) ) {
            wp_schedule_single_event( time() + 30, self::AUTO_TRAINING_ASYNC_HOOK );
        }
    }

    /**
     * Gathers context about the website.
     *
     * @param string $question User question.
     * @param array  $selected_documents Selected documents used for response cache key.
     * @return string
     */
    private function get_website_context( $question, &$selected_documents = null ) {
        $appearance = Koshvayra_Settings::get_appearance();
        $site_name = $this->clean_text( get_bloginfo( 'name' ) );
        $site_desc = $this->clean_text( get_bloginfo( 'description' ) );
        $site_url  = home_url( '/' );
        $documents = $this->get_site_documents();
        $chunks    = $this->get_site_chunks();
        $selected  = $this->retrieve_relevant_chunks( $chunks, $question );

        if ( empty( $selected ) && ! $this->is_small_talk( $question ) ) {
            $selected = $this->get_fallback_chunks( $chunks );
        }

        $selected_documents = $this->collect_source_documents( $selected, $documents );

        if ( empty( $selected_documents ) && ! empty( $documents ) ) {
            $selected_documents = $this->get_fallback_documents( $documents );
        }

        $context  = "You are Koshvayra, a conversational AI assistant on the website '{$site_name}'.\n";
        $context .= "Website URL: {$site_url}\n";
        $context .= "Website description: {$site_desc}\n";
        $context .= $this->get_content_summary() . "\n";
        if ( 'english' === $appearance['language_mode'] ) {
            $context .= "Always reply in English only. If the user writes in another language, understand it and answer in English.\n";
        } elseif ( 'user' === $appearance['language_mode'] ) {
            $context .= "Reply in the visitor's language when clear. If language is unclear, use the website language.\n";
        } else {
            $context .= "Reply in the website's primary language. If the visitor uses another language, understand it and keep the answer clear.\n";
        }
        $context .= "Automatically understand the installed website details from the provided context and use those details for site-related questions.\n";
        $context .= "For site-specific questions, answer only from the website context. If context is weak or missing, say that you do not have enough website information and suggest a relevant contact or page when available.\n";
        $context .= "Keep answers concise, practical, and aligned with this site's actual content. Do not invent prices, availability, policies, or promises.\n\n";

        if ( $this->is_tool_calling_enabled() ) {
            $context .= $this->tools->get_toolsystem_instruction() . "\n\n";
        }

        $context .= "Structured website context for internal use:\n";

        if ( empty( $selected ) ) {
            $context .= "No relevant website content was retrieved for this message.\n";
            return $context;
        }

        $context .= $this->format_context_chunks( $selected );

        return $context;
    }

    private function get_content_summary() {
        $summary = array();

        foreach ( $this->get_public_post_types() as $post_type ) {
            $post_type_object = get_post_type_object( $post_type );
            $label            = $post_type_object && isset( $post_type_object->labels->name ) ? $post_type_object->labels->name : $post_type;
            $count            = wp_count_posts( $post_type );
            $published        = isset( $count->publish ) ? (int) $count->publish : 0;

            if ( $published > 0 ) {
                $summary[] = "{$label}: {$published}";
            }
        }

        if ( empty( $summary ) ) {
            return 'The site does not have published public content yet.';
        }

        return 'Published public content counts: ' . implode( ', ', $summary ) . '.';
    }

    private function get_public_post_types() {
        $post_types = get_post_types(
            array(
                'public' => true,
            ),
            'names'
        );

        $post_types = array_values( array_diff( $post_types, array( 'attachment' ) ) );

        return apply_filters( 'koshvayra_public_post_types', $post_types );
    }

    private function get_site_documents( $force_refresh = false ) {
        if ( is_array( $this->site_documents_cache ) && ! $force_refresh ) {
            return $this->site_documents_cache;
        }

        if ( ! $force_refresh ) {
            $cached_documents = get_transient( self::CONTEXT_CACHE_KEY );
            $cached_chunks    = get_transient( self::CHUNK_CACHE_KEY );

            if ( is_array( $cached_documents ) && is_array( $cached_chunks ) ) {
                $this->site_documents_cache = $cached_documents;
                $this->site_chunks_cache    = $cached_chunks;
                return $cached_documents;
            }
        }

        $post_types = $this->get_public_post_types();

        if ( empty( $post_types ) ) {
            $this->site_documents_cache = array();
            $this->site_chunks_cache    = array();
            set_transient( self::CONTEXT_CACHE_KEY, array(), 12 * HOUR_IN_SECONDS );
            set_transient( self::CHUNK_CACHE_KEY, array(), 12 * HOUR_IN_SECONDS );
            return array();
        }

        $documents      = array();
        $chunks         = array();
        $paged          = 1;
        $posts_per_page = max( 25, (int) apply_filters( 'koshvayra_index_batch_size', 100 ) );
        $max_posts      = max( 0, (int) apply_filters( 'koshvayra_max_indexed_posts', 0 ) );

        do {
            $query = new WP_Query(
                array(
                    'post_type'              => $post_types,
                    'post_status'            => 'publish',
                    'posts_per_page'         => $posts_per_page,
                    'paged'                  => $paged,
                    'orderby'                => 'modified',
                    'order'                  => 'DESC',
                    'fields'                 => 'ids',
                    'ignore_sticky_posts'    => true,
                    'no_found_rows'          => true,
                    'update_post_meta_cache' => true,
                    'update_post_term_cache' => true,
                )
            );

            if ( empty( $query->posts ) ) {
                break;
            }

            foreach ( $query->posts as $post_id ) {
                $document = $this->build_document( $post_id );

                if ( empty( $document ) ) {
                    continue;
                }

                if ( ! empty( $document['chunks'] ) && is_array( $document['chunks'] ) ) {
                    $chunks = array_merge( $chunks, $document['chunks'] );
                }

                unset( $document['chunks'] );
                $documents[] = $document;

                if ( $max_posts > 0 && count( $documents ) >= $max_posts ) {
                    break 2;
                }
            }

            $has_more = count( $query->posts ) === $posts_per_page;
            $paged++;
        } while ( $has_more );

        wp_reset_postdata();

        $this->site_documents_cache = $documents;
        $this->site_chunks_cache    = $chunks;

        set_transient( self::CONTEXT_CACHE_KEY, $documents, 12 * HOUR_IN_SECONDS );
        set_transient( self::CHUNK_CACHE_KEY, $chunks, 12 * HOUR_IN_SECONDS );

        return $documents;
    }

    private function get_site_chunks( $force_refresh = false ) {
        if ( is_array( $this->site_chunks_cache ) && ! $force_refresh ) {
            return $this->site_chunks_cache;
        }

        if ( ! $force_refresh ) {
            $cached = get_transient( self::CHUNK_CACHE_KEY );

            if ( is_array( $cached ) ) {
                $this->site_chunks_cache = $cached;
                return $cached;
            }
        }

        $this->get_site_documents( $force_refresh );

        return is_array( $this->site_chunks_cache ) ? $this->site_chunks_cache : array();
    }

    private function build_document( $post_id ) {
        $post = get_post( $post_id );

        if ( ! $post instanceof WP_Post ) {
            return null;
        }

        if ( $this->is_default_sample_post( $post ) ) {
            return null;
        }

        $post_type_object = get_post_type_object( $post->post_type );
        $post_type_label  = $post_type_object && isset( $post_type_object->labels->singular_name ) ? $post_type_object->labels->singular_name : $post->post_type;
        $raw_content      = is_scalar( $post->post_content ) ? (string) $post->post_content : '';
        $plain_content    = $this->clean_text( $raw_content );

        if ( '' === $plain_content ) {
            return null;
        }

        $excerpt = has_excerpt( $post ) ? $this->clean_text( get_the_excerpt( $post ) ) : wp_trim_words( $plain_content, 55, '' );
        $terms   = $this->get_post_terms( $post_id, $post->post_type );
        $details = $this->get_public_post_details( $post_id, $post->post_type );
        $extra   = $this->extract_structured_content( $raw_content );

        $document = array(
            'id'           => (int) $post_id,
            'type'         => $this->clean_text( $post_type_label ),
            'post_type'    => sanitize_key( $post->post_type ),
            'title'        => $this->clean_text( get_the_title( $post ) ),
            'url'          => get_permalink( $post ),
            'date'         => get_the_date( '', $post ),
            'modified'     => get_the_modified_date( '', $post ),
            'excerpt'      => $this->clean_text( $excerpt ),
            'content'      => $this->limit_text( $plain_content, 3500 ),
            'terms'        => $terms,
            'details'      => $details,
            'headings'     => array_slice( $extra['headings'], 0, 25 ),
            'faq_pairs'    => array_slice( $extra['faq_pairs'], 0, 20 ),
            'table_rows'   => array_slice( $extra['table_rows'], 0, 30 ),
            'schema_types' => array_slice( $extra['schema_types'], 0, 10 ),
        );

        $document['chunks'] = $this->build_document_chunks( $document, $plain_content );

        return $document;
    }

    private function is_default_sample_post( $post ) {
        if ( 'post' !== $post->post_type || 'Hello world!' !== get_the_title( $post ) ) {
            return false;
        }

        return false !== strpos( $post->post_content, 'Welcome to WordPress. This is your first post.' );
    }

    private function get_public_post_details( $post_id, $post_type ) {
        if ( 'product' !== $post_type ) {
            return array();
        }

        $details = array();
        $fields  = array(
            '_sku'           => 'SKU',
            '_price'         => 'Price',
            '_regular_price' => 'Regular price',
            '_sale_price'    => 'Sale price',
            '_stock_status'  => 'Stock status',
        );

        foreach ( $fields as $meta_key => $label ) {
            $value = get_post_meta( $post_id, $meta_key, true );

            if ( '' === $value || ! is_scalar( $value ) ) {
                continue;
            }

            $details[] = $label . ': ' . $this->clean_text( $value );
        }

        return $details;
    }

    private function get_post_terms( $post_id, $post_type ) {
        $terms      = array();
        $taxonomies = get_object_taxonomies( $post_type, 'objects' );

        foreach ( $taxonomies as $taxonomy ) {
            if ( empty( $taxonomy->public ) ) {
                continue;
            }

            $taxonomy_terms = wp_get_post_terms(
                $post_id,
                $taxonomy->name,
                array(
                    'fields' => 'names',
                )
            );

            if ( is_wp_error( $taxonomy_terms ) || empty( $taxonomy_terms ) ) {
                continue;
            }

            $terms = array_merge( $terms, array_map( array( $this, 'clean_text' ), $taxonomy_terms ) );
        }

        $terms = array_filter( array_unique( $terms ) );

        return array_slice( $terms, 0, 30 );
    }

    private function extract_structured_content( $html ) {
        $headings     = $this->extract_heading_lines_from_html( $html );
        $faq_pairs    = $this->extract_faq_pairs_from_html( $html );
        $table_rows   = $this->extract_table_rows_from_html( $html );
        $schema_types = $this->extract_schema_types_from_html( $html );

        if ( function_exists( 'parse_blocks' ) && false !== strpos( $html, '<!-- wp:' ) ) {
            $blocks = parse_blocks( $html );

            if ( is_array( $blocks ) ) {
                $this->walk_blocks_for_structured_data( $blocks, $headings, $faq_pairs, $table_rows );
            }
        }

        return array(
            'headings'     => array_values( array_slice( array_unique( array_filter( $headings ) ), 0, 60 ) ),
            'faq_pairs'    => array_values( array_slice( array_unique( array_filter( $faq_pairs ) ), 0, 60 ) ),
            'table_rows'   => array_values( array_slice( array_unique( array_filter( $table_rows ) ), 0, 120 ) ),
            'schema_types' => array_values( array_slice( array_unique( array_filter( $schema_types ) ), 0, 30 ) ),
        );
    }

    private function walk_blocks_for_structured_data( $blocks, &$headings, &$faq_pairs, &$table_rows ) {
        foreach ( $blocks as $block ) {
            if ( ! is_array( $block ) ) {
                continue;
            }

            $block_name = isset( $block['blockName'] ) && is_scalar( $block['blockName'] ) ? (string) $block['blockName'] : '';
            $attrs      = isset( $block['attrs'] ) && is_array( $block['attrs'] ) ? $block['attrs'] : array();
            $inner_html = isset( $block['innerHTML'] ) && is_scalar( $block['innerHTML'] ) ? (string) $block['innerHTML'] : '';

            if ( 'core/heading' === $block_name && ! empty( $attrs['content'] ) && is_scalar( $attrs['content'] ) ) {
                $headings[] = $this->clean_text( $attrs['content'] );
            }

            if ( 'core/table' === $block_name && '' !== $inner_html ) {
                $table_rows = array_merge( $table_rows, $this->extract_table_rows_from_html( $inner_html ) );
            }

            if ( 'core/details' === $block_name ) {
                $pair = $this->extract_faq_pair_from_details_block( $inner_html );

                if ( '' !== $pair ) {
                    $faq_pairs[] = $pair;
                }
            }

            if ( '' !== $inner_html && false !== strpos( strtolower( $inner_html ), 'faq' ) ) {
                $faq_pairs = array_merge( $faq_pairs, $this->extract_faq_pairs_from_html( $inner_html ) );
            }

            if ( ! empty( $block['innerBlocks'] ) && is_array( $block['innerBlocks'] ) ) {
                $this->walk_blocks_for_structured_data( $block['innerBlocks'], $headings, $faq_pairs, $table_rows );
            }
        }
    }

    private function extract_heading_lines_from_html( $html ) {
        $results = array();
        $matches = array();

        preg_match_all( '/<h([1-6])[^>]*>(.*?)<\/h\1>/is', (string) $html, $matches, PREG_SET_ORDER );

        foreach ( $matches as $match ) {
            if ( empty( $match[2] ) ) {
                continue;
            }

            $line = $this->clean_text( $match[2] );

            if ( '' !== $line ) {
                $results[] = $line;
            }
        }

        return $results;
    }

    private function extract_faq_pairs_from_html( $html ) {
        $pairs   = array();
        $details = array();

        preg_match_all( '/<details[^>]*>(.*?)<\/details>/is', (string) $html, $details, PREG_SET_ORDER );

        foreach ( $details as $detail ) {
            if ( empty( $detail[1] ) ) {
                continue;
            }

            $pair = $this->extract_faq_pair_from_details_block( $detail[1] );

            if ( '' !== $pair ) {
                $pairs[] = $pair;
            }
        }

        $qa_matches = array();
        preg_match_all( '/(?:^|\n)\s*(Q(?:uestion)?\s*[:\-]\s*.+?)\s*(?:\n|$)\s*(A(?:nswer)?\s*[:\-]\s*.+?)(?:\n|$)/i', $this->clean_text( $html ), $qa_matches, PREG_SET_ORDER );

        foreach ( $qa_matches as $match ) {
            $question = isset( $match[1] ) ? $this->clean_text( $match[1] ) : '';
            $answer   = isset( $match[2] ) ? $this->clean_text( $match[2] ) : '';

            if ( '' === $question || '' === $answer ) {
                continue;
            }

            $pairs[] = $question . ' | ' . $answer;
        }

        return array_values( array_unique( array_filter( $pairs ) ) );
    }

    private function extract_faq_pair_from_details_block( $html ) {
        $summary_match = array();
        preg_match( '/<summary[^>]*>(.*?)<\/summary>/is', (string) $html, $summary_match );

        if ( empty( $summary_match[1] ) ) {
            return '';
        }

        $question = $this->clean_text( $summary_match[1] );
        $answer   = $this->clean_text( preg_replace( '/<summary[^>]*>.*?<\/summary>/is', '', (string) $html ) );

        if ( '' === $question || '' === $answer ) {
            return '';
        }

        return $question . ' | ' . $this->limit_text( $answer, 420 );
    }

    private function extract_table_rows_from_html( $html ) {
        $rows      = array();
        $row_match = array();

        preg_match_all( '/<tr[^>]*>(.*?)<\/tr>/is', (string) $html, $row_match, PREG_SET_ORDER );

        foreach ( $row_match as $row ) {
            if ( empty( $row[1] ) ) {
                continue;
            }

            $cell_match = array();
            preg_match_all( '/<(?:th|td)[^>]*>(.*?)<\/(?:th|td)>/is', $row[1], $cell_match, PREG_SET_ORDER );

            if ( empty( $cell_match ) ) {
                continue;
            }

            $cells = array();

            foreach ( $cell_match as $cell ) {
                if ( empty( $cell[1] ) ) {
                    continue;
                }

                $value = $this->clean_text( $cell[1] );

                if ( '' !== $value ) {
                    $cells[] = $value;
                }
            }

            if ( ! empty( $cells ) ) {
                $rows[] = implode( ' | ', array_slice( $cells, 0, 8 ) );
            }
        }

        return array_values( array_unique( array_filter( $rows ) ) );
    }

    private function extract_schema_types_from_html( $html ) {
        $types   = array();
        $matches = array();

        preg_match_all( '/<script[^>]*type=["\']application\/ld\+json["\'][^>]*>(.*?)<\/script>/is', (string) $html, $matches, PREG_SET_ORDER );

        foreach ( $matches as $match ) {
            if ( empty( $match[1] ) ) {
                continue;
            }

            $json = trim( $match[1] );

            if ( '' === $json ) {
                continue;
            }

            $decoded = json_decode( $json, true );

            if ( ! is_array( $decoded ) ) {
                continue;
            }

            $types = array_merge( $types, $this->collect_schema_types_from_node( $decoded ) );
        }

        return array_values( array_unique( array_filter( $types ) ) );
    }

    private function collect_schema_types_from_node( $node ) {
        $types = array();

        if ( is_array( $node ) ) {
            if ( isset( $node['@type'] ) ) {
                if ( is_scalar( $node['@type'] ) ) {
                    $types[] = $this->clean_text( $node['@type'] );
                } elseif ( is_array( $node['@type'] ) ) {
                    foreach ( $node['@type'] as $item ) {
                        if ( is_scalar( $item ) ) {
                            $types[] = $this->clean_text( $item );
                        }
                    }
                }
            }

            foreach ( $node as $value ) {
                if ( is_array( $value ) ) {
                    $types = array_merge( $types, $this->collect_schema_types_from_node( $value ) );
                }
            }
        }

        return $types;
    }

    private function build_document_chunks( $document, $plain_content ) {
        $sections = array(
            'summary' => trim( $document['title'] . "\n" . $document['excerpt'] ),
            'details' => implode( "\n", $document['details'] ),
            'terms'   => implode( ', ', $document['terms'] ),
            'heading' => implode( "\n", $document['headings'] ),
            'faq'     => implode( "\n", $document['faq_pairs'] ),
            'table'   => implode( "\n", $document['table_rows'] ),
            'body'    => $plain_content,
        );

        $chunks = array();

        foreach ( $sections as $section => $text ) {
            $text = $this->clean_text( $text );

            if ( '' === $text ) {
                continue;
            }

            $pieces = $this->split_text_into_chunks( $text, self::CHUNK_TARGET_CHARS, self::CHUNK_OVERLAP_CHARS );

            foreach ( $pieces as $index => $piece ) {
                $chunk = $this->build_chunk_payload( $document, $section, $index, $piece );

                if ( ! empty( $chunk ) ) {
                    $chunks[] = $chunk;
                }

                if ( count( $chunks ) >= self::MAX_CHUNKS_PER_DOCUMENT ) {
                    break 2;
                }
            }
        }

        return $chunks;
    }

    private function build_chunk_payload( $document, $section, $index, $text ) {
        $text = $this->clean_text( $text );

        if ( '' === $text ) {
            return null;
        }

        $tokens = $this->tokenize( $text );

        return array(
            'chunk_id'     => (int) $document['id'] . ':' . sanitize_key( $section ) . ':' . (int) $index,
            'document_id'  => (int) $document['id'],
            'title'        => $document['title'],
            'type'         => $document['type'],
            'post_type'    => isset( $document['post_type'] ) ? $document['post_type'] : '',
            'url'          => $document['url'],
            'modified'     => $document['modified'],
            'section'      => sanitize_key( $section ),
            'terms'        => $document['terms'],
            'details'      => $document['details'],
            'schema_types' => $document['schema_types'],
            'text'         => $this->limit_text( $text, 1500 ),
            'tokens'       => $tokens,
        );
    }

    private function split_text_into_chunks( $text, $target_chars, $overlap_chars ) {
        $text = $this->clean_text( $text );

        if ( '' === $text ) {
            return array();
        }

        $length = strlen( $text );

        if ( $length <= $target_chars ) {
            return array( $text );
        }

        $chunks = array();
        $offset = 0;

        while ( $offset < $length ) {
            $slice_length = min( $target_chars, $length - $offset );
            $candidate    = substr( $text, $offset, $slice_length );

            if ( $offset + $slice_length < $length ) {
                $last_break = max(
                    strrpos( $candidate, '. ' ),
                    strrpos( $candidate, '? ' ),
                    strrpos( $candidate, '! ' ),
                    strrpos( $candidate, "\n" )
                );

                if ( false !== $last_break && $last_break > 250 ) {
                    $candidate = substr( $candidate, 0, $last_break + 1 );
                }
            }

            $candidate = $this->clean_text( $candidate );

            if ( '' !== $candidate ) {
                $chunks[] = $candidate;
            }

            $consumed = strlen( $candidate );

            if ( $consumed <= 0 ) {
                break;
            }

            $offset += max( 1, $consumed - $overlap_chars );
        }

        return array_values( array_unique( $chunks ) );
    }

    private function retrieve_relevant_chunks( $chunks, $question ) {
        if ( empty( $chunks ) ) {
            return array();
        }

        $query_tokens = $this->expand_query_tokens( $this->tokenize( $question ) );

        if ( empty( $query_tokens ) ) {
            return array();
        }

        $intent = $this->detect_query_intent( $question );
        $idf    = $this->calculate_idf( $chunks );
        $ranked = array();

        foreach ( $chunks as $chunk ) {
            $score = $this->score_chunk( $chunk, $query_tokens, $idf, $intent, $question );

            if ( $score <= 0 ) {
                continue;
            }

            $ranked[] = array(
                'score' => $score,
                'chunk' => $chunk,
            );
        }

        if ( empty( $ranked ) ) {
            return array();
        }

        usort(
            $ranked,
            function ( $a, $b ) {
                if ( $a['score'] === $b['score'] ) {
                    return 0;
                }

                return ( $a['score'] > $b['score'] ) ? -1 : 1;
            }
        );

        $limit     = max( 1, (int) apply_filters( 'koshvayra_max_retrieved_chunks', self::MAX_RETRIEVED_CHUNKS ) );
        $ranked    = array_slice( $ranked, 0, $limit );
        $documents = array();
        $selected  = array();

        foreach ( $ranked as $item ) {
            $doc_id = isset( $item['chunk']['document_id'] ) ? (int) $item['chunk']['document_id'] : 0;

            if ( isset( $documents[ $doc_id ] ) && count( $documents[ $doc_id ] ) >= 3 ) {
                continue;
            }

            if ( ! isset( $documents[ $doc_id ] ) ) {
                $documents[ $doc_id ] = array();
            }

            $documents[ $doc_id ][] = true;
            $selected[]             = $item['chunk'];

            if ( count( $selected ) >= $limit ) {
                break;
            }
        }

        return $selected;
    }

    private function calculate_idf( $chunks ) {
        $document_frequency = array();
        $chunk_count        = max( 1, count( $chunks ) );

        foreach ( $chunks as $chunk ) {
            $tokens = isset( $chunk['tokens'] ) && is_array( $chunk['tokens'] ) ? array_unique( $chunk['tokens'] ) : array();

            foreach ( $tokens as $token ) {
                if ( ! isset( $document_frequency[ $token ] ) ) {
                    $document_frequency[ $token ] = 0;
                }

                $document_frequency[ $token ]++;
            }
        }

        $idf = array();

        foreach ( $document_frequency as $token => $df ) {
            $idf[ $token ] = log( 1 + ( $chunk_count / ( 1 + $df ) ) );
        }

        return $idf;
    }

    private function score_chunk( $chunk, $query_tokens, $idf, $intent, $question ) {
        $chunk_text = isset( $chunk['text'] ) ? (string) $chunk['text'] : '';
        $title_text = isset( $chunk['title'] ) ? (string) $chunk['title'] : '';
        $terms_text = isset( $chunk['terms'] ) && is_array( $chunk['terms'] ) ? implode( ' ', $chunk['terms'] ) : '';
        $type_text  = isset( $chunk['type'] ) ? (string) $chunk['type'] : '';
        $tokens     = isset( $chunk['tokens'] ) && is_array( $chunk['tokens'] ) ? $chunk['tokens'] : $this->tokenize( $chunk_text );

        if ( empty( $tokens ) ) {
            return 0;
        }

        $token_frequency = array_count_values( $tokens );
        $score           = 0.0;

        foreach ( $query_tokens as $token ) {
            if ( empty( $token_frequency[ $token ] ) ) {
                continue;
            }

            $tf    = 1 + log( 1 + $token_frequency[ $token ] );
            $score += $tf * ( isset( $idf[ $token ] ) ? $idf[ $token ] : 1.0 );
        }

        $normalized_question = strtolower( remove_accents( $this->clean_text( $question ) ) );
        $normalized_chunk    = strtolower( remove_accents( $chunk_text ) );

        if ( '' !== $normalized_question && false !== strpos( $normalized_chunk, $normalized_question ) ) {
            $score += 8.0;
        }

        $query_text = implode( ' ', $query_tokens );
        $title_hits = $this->match_count( $query_tokens, $title_text );
        $term_hits  = $this->match_count( $query_tokens, $terms_text );
        $type_hits  = $this->match_count( $query_tokens, $type_text );

        $score += (float) $title_hits * 1.8;
        $score += (float) $term_hits * 1.1;
        $score += (float) $type_hits * 0.8;

        if ( in_array( $intent, array( 'recipe', 'food' ), true ) ) {
            $schema_types = isset( $chunk['schema_types'] ) && is_array( $chunk['schema_types'] ) ? implode( ' ', $chunk['schema_types'] ) : '';

            if ( false !== stripos( $schema_types, 'recipe' ) || false !== stripos( $type_text, 'recipe' ) ) {
                $score += 2.5;
            }
        }

        if ( in_array( $intent, array( 'faq', 'support' ), true ) && isset( $chunk['section'] ) && 'faq' === $chunk['section'] ) {
            $score += 2.0;
        }

        if ( in_array( $intent, array( 'pricing', 'commerce' ), true ) ) {
            $detail_text = isset( $chunk['details'] ) && is_array( $chunk['details'] ) ? implode( ' ', $chunk['details'] ) : '';

            if ( $this->match_count( $query_tokens, $detail_text ) > 0 ) {
                $score += 1.6;
            }
        }

        if ( '' !== $query_text && false !== strpos( strtolower( remove_accents( $title_text ) ), $query_text ) ) {
            $score += 1.2;
        }

        return $score;
    }

    private function match_count( $query_tokens, $haystack ) {
        $tokens = array_flip( $this->tokenize( $haystack ) );
        $hits   = 0;

        foreach ( $query_tokens as $token ) {
            if ( isset( $tokens[ $token ] ) ) {
                $hits++;
            }
        }

        return $hits;
    }

    private function detect_query_intent( $question ) {
        $normalized = strtolower( remove_accents( $this->clean_text( $question ) ) );

        if ( preg_match( '/\b(recipe|cook|ingredients|paneer|tomato|meal|food|dish)\b/u', $normalized ) ) {
            return 'recipe';
        }

        if ( preg_match( '/\b(price|pricing|cost|plan|plans|quote|subscription)\b/u', $normalized ) ) {
            return 'pricing';
        }

        if ( preg_match( '/\b(help|support|faq|problem|issue|contact)\b/u', $normalized ) ) {
            return 'faq';
        }

        if ( preg_match( '/\b(product|buy|stock|sku|order|shipping|delivery)\b/u', $normalized ) ) {
            return 'commerce';
        }

        return 'general';
    }

    private function expand_query_tokens( $tokens ) {
        if ( empty( $tokens ) ) {
            return array();
        }

        $synonyms = array(
            'contact'      => array( 'support', 'call', 'email', 'reach' ),
            'support'      => array( 'help', 'assist', 'contact' ),
            'price'        => array( 'pricing', 'cost', 'plan' ),
            'pricing'      => array( 'price', 'cost', 'plan' ),
            'product'      => array( 'item', 'service', 'offering' ),
            'recipe'       => array( 'cook', 'meal', 'dish', 'ingredients' ),
            'vegetarian'   => array( 'veg' ),
            'keto'         => array( 'lowcarb', 'low-carb' ),
            'allergy'      => array( 'allergies', 'allergen' ),
            'paneer'       => array( 'cottage', 'cheese' ),
            'tomato'       => array( 'tamatar' ),
            'tamatar'      => array( 'tomato' ),
            'kya'          => array( 'what' ),
            'kaise'        => array( 'how' ),
            'sahayata'     => array( 'help', 'support' ),
            'madad'        => array( 'help', 'support' ),
            'sampark'      => array( 'contact' ),
        );

        $expanded = $tokens;

        foreach ( $tokens as $token ) {
            if ( empty( $synonyms[ $token ] ) ) {
                continue;
            }

            $expanded = array_merge( $expanded, $synonyms[ $token ] );
        }

        return array_values( array_unique( array_filter( $expanded ) ) );
    }

    private function get_fallback_chunks( $chunks ) {
        if ( empty( $chunks ) ) {
            return array();
        }

        $sorted = $chunks;
        usort(
            $sorted,
            function ( $a, $b ) {
                $a_modified = isset( $a['modified'] ) ? strtotime( $a['modified'] ) : 0;
                $b_modified = isset( $b['modified'] ) ? strtotime( $b['modified'] ) : 0;

                if ( $a_modified === $b_modified ) {
                    return 0;
                }

                return ( $a_modified > $b_modified ) ? -1 : 1;
            }
        );

        $limit = max( 1, min( self::MAX_FALLBACK_DOCUMENTS, count( $sorted ) ) );

        return array_slice( $sorted, 0, $limit );
    }

    private function collect_source_documents( $chunks, $documents ) {
        if ( empty( $chunks ) || empty( $documents ) ) {
            return array();
        }

        $lookup = array();

        foreach ( $documents as $document ) {
            $lookup[ (int) $document['id'] ] = $document;
        }

        $selected = array();
        $seen     = array();

        foreach ( $chunks as $chunk ) {
            $doc_id = isset( $chunk['document_id'] ) ? (int) $chunk['document_id'] : 0;

            if ( 0 === $doc_id || isset( $seen[ $doc_id ] ) || empty( $lookup[ $doc_id ] ) ) {
                continue;
            }

            $selected[]     = $lookup[ $doc_id ];
            $seen[ $doc_id ] = true;

            if ( count( $selected ) >= self::MAX_DOCUMENTS_IN_CONTEXT ) {
                break;
            }
        }

        return $selected;
    }

    private function get_fallback_documents( $documents ) {
        if ( empty( $documents ) ) {
            return array();
        }

        return array_slice( $documents, 0, max( 1, self::MAX_FALLBACK_DOCUMENTS ) );
    }

    private function format_context_chunks( $chunks ) {
        $context = '';
        $budget  = max( 1200, (int) apply_filters( 'koshvayra_max_context_chars', self::MAX_CONTEXT_CHARS ) );

        foreach ( $chunks as $index => $chunk ) {
            $entry  = 'Context ' . ( $index + 1 ) . ': ' . ( isset( $chunk['title'] ) ? $this->clean_text( $chunk['title'] ) : 'Untitled' ) . "\n";
            $entry .= 'Type: ' . ( isset( $chunk['type'] ) ? $this->clean_text( $chunk['type'] ) : '' ) . "\n";
            $entry .= 'URL: ' . ( isset( $chunk['url'] ) ? esc_url_raw( $chunk['url'] ) : '' ) . "\n";

            if ( ! empty( $chunk['section'] ) ) {
                $entry .= 'Section: ' . $this->clean_text( $chunk['section'] ) . "\n";
            }

            if ( ! empty( $chunk['terms'] ) && is_array( $chunk['terms'] ) ) {
                $entry .= 'Terms: ' . implode( ', ', array_slice( $chunk['terms'], 0, 20 ) ) . "\n";
            }

            if ( ! empty( $chunk['details'] ) && is_array( $chunk['details'] ) ) {
                $entry .= 'Details: ' . implode( ', ', array_slice( $chunk['details'], 0, 15 ) ) . "\n";
            }

            if ( ! empty( $chunk['schema_types'] ) && is_array( $chunk['schema_types'] ) ) {
                $entry .= 'Schema: ' . implode( ', ', array_slice( $chunk['schema_types'], 0, 8 ) ) . "\n";
            }

            $entry .= 'Content: ' . ( isset( $chunk['text'] ) ? $this->clean_text( $chunk['text'] ) : '' ) . "\n\n";

            if ( strlen( $entry ) > $budget ) {
                $context .= $this->limit_text( $entry, $budget );
                break;
            }

            $context .= $entry;
            $budget  -= strlen( $entry );

            if ( $budget <= 0 ) {
                break;
            }
        }

        return $context;
    }

    private function tokenize( $text ) {
        $text = strtolower( remove_accents( $this->clean_text( $text ) ) );

        if ( '' === $text ) {
            return array();
        }

        preg_match_all( '/[\p{L}\p{N}]{2,}/u', $text, $matches );

        if ( empty( $matches[0] ) ) {
            return array();
        }

        $stop_words = array(
            'a' => true,
            'about' => true,
            'an' => true,
            'and' => true,
            'are' => true,
            'aur' => true,
            'batao' => true,
            'for' => true,
            'hai' => true,
            'hain' => true,
            'hello' => true,
            'help' => false,
            'hey' => true,
            'hi' => true,
            'hii' => true,
            'hiii' => true,
            'i' => true,
            'in' => true,
            'is' => true,
            'isme' => true,
            'it' => true,
            'ka' => true,
            'ke' => true,
            'ki' => true,
            'ko' => true,
            'kya' => true,
            'me' => true,
            'mein' => true,
            'mujhe' => true,
            'namaste' => true,
            'of' => true,
            'on' => true,
            'or' => true,
            'please' => true,
            'se' => true,
            'site' => true,
            'tell' => true,
            'thank' => true,
            'thanks' => true,
            'the' => true,
            'this' => true,
            'to' => true,
            'website' => true,
            'what' => true,
            'yo' => true,
            'you' => true,
            'your' => true,
        );

        $tokens = array();

        foreach ( $matches[0] as $token ) {
            if ( isset( $stop_words[ $token ] ) && true === $stop_words[ $token ] ) {
                continue;
            }

            $tokens[] = $token;
        }

        return array_values( array_unique( $tokens ) );
    }

    private function clean_text( $text ) {
        $text = is_scalar( $text ) ? (string) $text : '';
        $text = strip_shortcodes( $text );
        $text = wp_strip_all_tags( $text );
        $text = html_entity_decode( $text, ENT_QUOTES, get_bloginfo( 'charset' ) ? get_bloginfo( 'charset' ) : 'UTF-8' );
        $text = preg_replace( '/\s+/u', ' ', $text );

        return trim( $text );
    }

    private function limit_text( $text, $limit ) {
        $text = $this->clean_text( $text );

        if ( strlen( $text ) <= $limit ) {
            return $text;
        }

        if ( function_exists( 'mb_substr' ) ) {
            return rtrim( mb_substr( $text, 0, max( 0, $limit - 3 ) ) ) . '...';
        }

        return rtrim( substr( $text, 0, max( 0, $limit - 3 ) ) ) . '...';
    }

    private function is_small_talk( $text ) {
        $normalized = strtolower( remove_accents( $this->clean_text( $text ) ) );
        $normalized = trim( preg_replace( '/[^\p{L}\p{N}\s]+/u', '', $normalized ) );

        if ( '' === $normalized ) {
            return false;
        }

        $small_talk = array(
            'hello' => true,
            'hey' => true,
            'hi' => true,
            'hii' => true,
            'hiii' => true,
            'namaste' => true,
            'thanks' => true,
            'thank you' => true,
            'yo' => true,
        );

        return isset( $small_talk[ $normalized ] );
    }

    private function sanitize_conversation_history( $raw_history ) {
        if ( '' === $raw_history ) {
            return array();
        }

        $history = json_decode( $raw_history, true );

        if ( ! is_array( $history ) ) {
            return array();
        }

        $clean         = array();
        $history_limit = max( 1, min( 10, (int) apply_filters( 'koshvayra_history_limit', 6 ) ) );
        $history       = array_slice( $history, -$history_limit );

        foreach ( $history as $message ) {
            if ( ! is_array( $message ) || empty( $message['content'] ) ) {
                continue;
            }

            $role = isset( $message['role'] ) ? sanitize_key( $message['role'] ) : '';

            if ( 'bot' === $role ) {
                $role = 'assistant';
            }

            if ( ! in_array( $role, array( 'user', 'assistant' ), true ) ) {
                continue;
            }

            $content = $this->limit_text( sanitize_textarea_field( $message['content'] ), 1000 );

            if ( '' === $content ) {
                continue;
            }

            $clean[] = array(
                'role'    => $role,
                'content' => $content,
            );
        }

        return $clean;
    }

    private function get_response_cache_key( $question, $history, $documents ) {
        $source_fingerprint = array();

        foreach ( $documents as $document ) {
            $source_fingerprint[] = array(
                'id'       => isset( $document['id'] ) ? (int) $document['id'] : 0,
                'modified' => isset( $document['modified'] ) ? $document['modified'] : '',
            );
        }

        $fingerprint = wp_json_encode(
            array(
                'version'  => get_option( 'koshvayra_context_version', '1' ),
                'question' => $this->limit_text( $question, 1000 ),
                'history'  => $history,
                'sources'  => $source_fingerprint,
            )
        );

        return 'koshvayra_answer_' . md5( $fingerprint );
    }

    private function get_cached_response( $cache_key ) {
        $cached = get_transient( $cache_key );

        if ( is_array( $cached ) && isset( $cached['answer'], $cached['sources'] ) ) {
            return $cached;
        }

        return null;
    }

    private function set_cached_response( $cache_key, $payload ) {
        set_transient( $cache_key, $payload, 30 * MINUTE_IN_SECONDS );
    }

    private function format_source_documents( $documents ) {
        $sources = array();

        foreach ( $documents as $document ) {
            if ( empty( $document['url'] ) || empty( $document['title'] ) ) {
                continue;
            }

            $sources[] = array(
                'title' => $this->clean_text( $document['title'] ),
                'url'   => esc_url_raw( $document['url'] ),
                'type'  => isset( $document['type'] ) ? $this->clean_text( $document['type'] ) : '',
            );

            if ( count( $sources ) >= 4 ) {
                break;
            }
        }

        return $sources;
    }

    private function get_client_identifier() {
        if ( is_user_logged_in() ) {
            return 'user:' . get_current_user_id();
        }

        $ip_address = 'unknown';
        $appearance = Koshvayra_Settings::get_appearance();

        if ( ! empty( $appearance['trusted_proxy_headers'] ) && isset( $_SERVER['HTTP_X_FORWARDED_FOR'] ) && is_scalar( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
            $forwarded = sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) );
            $parts     = array_map( 'trim', explode( ',', $forwarded ) );

            if ( ! empty( $parts[0] ) ) {
                $ip_address = $parts[0];
            }
        }

        if ( 'unknown' === $ip_address && isset( $_SERVER['REMOTE_ADDR'] ) && is_scalar( $_SERVER['REMOTE_ADDR'] ) ) {
            $ip_address = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
        }

        $user_agent = ( isset( $_SERVER['HTTP_USER_AGENT'] ) && is_scalar( $_SERVER['HTTP_USER_AGENT'] ) ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
        $seed       = $ip_address . '|' . $user_agent;

        return hash( 'sha256', $seed );
    }

    private function is_rate_limited() {
        $transient_key = 'koshvayra_rate_' . $this->get_client_identifier();
        $request_count = (int) get_transient( $transient_key );
        $max_requests  = max( 10, (int) apply_filters( 'koshvayra_rate_limit_requests', 25 ) );

        if ( $request_count >= $max_requests ) {
            return true;
        }

        set_transient( $transient_key, $request_count + 1, 10 * MINUTE_IN_SECONDS );
        return false;
    }

    private function process_chat_request( $question, $raw_history = '' ) {
        $question    = is_scalar( $question ) ? sanitize_textarea_field( (string) $question ) : '';
        $raw_history = is_scalar( $raw_history ) ? sanitize_textarea_field( (string) $raw_history ) : '';

        if ( '' === $question ) {
            return new WP_Error( 'koshvayra_empty_question', 'Please provide a question.', array( 'status' => 400 ) );
        }

        if ( strlen( $question ) > 1000 ) {
            return new WP_Error( 'koshvayra_question_too_long', 'Question is too long. Please keep it under 1000 characters.', array( 'status' => 400 ) );
        }

        $provider_manager = Koshvayra_AI_Provider_Manager::instance();
        $provider_manager->initialize_provider_from_settings();
        $provider = $provider_manager->get_active_provider();

        if ( ! $provider || ! $provider_manager->has_any_api_key() ) {
            return new WP_Error( 'koshvayra_missing_api_key', 'No AI API key configured. Please add an API key in settings.', array( 'status' => 500 ) );
        }

        if ( $this->is_rate_limited() ) {
            return new WP_Error( 'koshvayra_rate_limited', 'Too many requests. Please wait a few minutes and try again.', array( 'status' => 429 ) );
        }

        $selected_documents = array();
        $history            = $this->sanitize_conversation_history( $raw_history );
        $system_context     = $this->get_website_context( $question, $selected_documents );
        $cache_key          = $this->get_response_cache_key( $question, $history, $selected_documents );
        $cached_response    = $this->get_cached_response( $cache_key );
        $appearance         = Koshvayra_Settings::get_appearance();

        if ( null !== $cached_response ) {
            return $cached_response;
        }

        if ( false !== strpos( $system_context, 'No relevant website content was retrieved' ) && ! $this->is_small_talk( $question ) ) {
            $payload = array(
                'answer'  => $this->clean_text( $appearance['fallback_response'] ),
                'sources' => array(),
            );

            $this->set_cached_response( $cache_key, $payload );
            return $payload;
        }

        $response = $this->call_ai_api( $system_context, $question, $history );

        if ( is_wp_error( $response ) ) {
            if ( $this->is_timeout_error( $response ) ) {
                return new WP_Error( 'koshvayra_timeout', 'The AI server took too long to respond. Please try again in a few seconds.', array( 'status' => 504 ) );
            }

            return new WP_Error( 'koshvayra_upstream_failed', 'The AI request failed. Please try again.', array( 'status' => 500 ) );
        }

        $payload = array(
            'answer'  => $response,
            'sources' => ! empty( $appearance['source_links_enabled'] ) ? $this->format_source_documents( $selected_documents ) : array(),
        );

        $this->set_cached_response( $cache_key, $payload );

        return $payload;
    }

    /**
     * Handles the AJAX request for questions.
     */
    public function handle_ask_request() {
        if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
            wp_send_json_error( 'Invalid request method.', 405 );
        }

        if ( false === check_ajax_referer( 'koshvayra_nonce', 'nonce', false ) ) {
            wp_send_json_error( 'Invalid security token. Please refresh the page and try again.', 403 );
        }

        $question    = ( isset( $_POST['question'] ) && ! is_array( $_POST['question'] ) ) ? sanitize_textarea_field( wp_unslash( $_POST['question'] ) ) : '';
        $raw_history = ( isset( $_POST['history'] ) && ! is_array( $_POST['history'] ) ) ? sanitize_textarea_field( wp_unslash( $_POST['history'] ) ) : '';
        $result      = $this->process_chat_request( $question, $raw_history );

        if ( is_wp_error( $result ) ) {
            $status = $result->get_error_data();
            $status = is_array( $status ) && isset( $status['status'] ) ? (int) $status['status'] : 500;
            wp_send_json_error( $result->get_error_message(), $status );
        }

        wp_send_json_success( $result );
    }

    /**
     * Calls the NVIDIA API.
     *
     * @param string $api_key
     * @param string $system_context
     * @param string $user_question
     * @param array  $history
     * @return string|WP_Error
     */
    private function call_nvidia_api( $api_key, $system_context, $user_question, $history = array() ) {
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

        $body = array(
            'model'       => apply_filters( 'koshvayra_nvidia_model', 'meta/llama-3.1-8b-instruct' ),
            'messages'    => $messages,
            'max_tokens'  => max( 128, min( 1024, (int) apply_filters( 'koshvayra_nvidia_max_tokens', 420 ) ) ),
            'temperature' => 0.2,
            'top_p'       => 0.7,
            'stream'      => false,
        );

        if ( $this->is_tool_calling_enabled() && $this->tools instanceof Koshvayra_Tools ) {
            $body['tools'] = $this->tools->get_tool_schemas();
        }

        $timeout     = max( 12, (int) apply_filters( 'koshvayra_nvidia_timeout', 25 ) );
        $max_retries = max( 0, min( 3, (int) apply_filters( 'koshvayra_nvidia_timeout_retries', 1 ) ) );
        $max_turns   = max( 1, min( 3, (int) apply_filters( 'koshvayra_max_tool_turns', 2 ) ) );
        $attempt     = 0;
        $last_error  = null;

        $args = array(
            'body'        => wp_json_encode( $body ),
            'headers'     => array(
                'Content-Type'  => 'application/json',
                'Authorization' => 'Bearer ' . $api_key,
            ),
            'timeout'     => $timeout,
            'redirection' => 3,
        );

        $tool_turn = 0;

        do {
            $response = wp_remote_post( self::NVIDIA_API_URL, $args );

            if ( is_wp_error( $response ) ) {
                $last_error = $response;

                if ( $this->is_timeout_error( $response ) && $attempt < $max_retries ) {
                    usleep( 300000 * ( $attempt + 1 ) );
                    $attempt++;
                    continue;
                }

                return $response;
            }

            $response_code = wp_remote_retrieve_response_code( $response );
            $raw_body      = wp_remote_retrieve_body( $response );
            $data          = json_decode( $raw_body, true );

            if ( 200 !== $response_code ) {
                if ( in_array( (int) $response_code, array( 408, 429, 500, 502, 503, 504 ), true ) && $attempt < $max_retries ) {
                    usleep( 300000 * ( $attempt + 1 ) );
                    $attempt++;
                    continue;
                }

                return new WP_Error( 'nvidia_api_error', 'NVIDIA API request failed.' );
            }

            if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $data ) ) {
                return new WP_Error( 'invalid_response', 'Invalid response from NVIDIA API.' );
            }

            if ( ! isset( $data['choices'][0]['message'] ) ) {
                return new WP_Error( 'unexpected_response', 'Unexpected response from NVIDIA API.' );
            }

            $message = $data['choices'][0]['message'];

            if ( isset( $message['tool_calls'] ) && is_array( $message['tool_calls'] ) ) {
                if ( $tool_turn >= $max_turns ) {
                    if ( isset( $message['content'] ) ) {
                        return trim( (string) $message['content'] ) . "\n\n[Note: Maximum tool interaction limit reached.]";
                    }
                    return new WP_Error( 'tool_limit_reached', 'Maximum tool interaction limit reached.', array( 'status' => 400 ) );
                }

                $tool_message = array(
                    'role'    => 'assistant',
                    'content' => isset( $message['content'] ) ? $message['content'] : '',
                    'tool_calls' => array(),
                );

                foreach ( $message['tool_calls'] as $tool_call ) {
                    $tool_name = isset( $tool_call['function']['name'] ) ? sanitize_key( $tool_call['function']['name'] ) : '';
                    $tool_args = isset( $tool_call['function']['arguments'] ) ? $tool_call['function']['arguments'] : array();

                    if ( '' === $tool_name ) {
                        continue;
                    }

                    $result = $this->tools->execute_tool_call( $tool_name, $tool_args );

                    if ( is_wp_error( $result ) ) {
                        $result = array(
                            'error'   => true,
                            'message' => $result->get_error_message(),
                        );
                    }

                    $tool_message['tool_calls'][] = array(
                        'id'       => isset( $tool_call['id'] ) ? sanitize_key( $tool_call['id'] ) : uniqid( 'tool_' ),
                        'type'     => 'function',
                        'function' => array(
                            'name'  => $tool_name,
                            'arguments' => wp_json_encode( $tool_args ),
                        ),
                    );

                    $messages[] = $tool_message;

                    $messages[] = array(
                        'role'         => 'tool',
                        'tool_call_id' => end( $tool_message['tool_calls'] )['id'],
                        'content'      => wp_json_encode( $result ),
                    );
                }

                $tool_turn++;
                $attempt = 0;
                $args['body'] = wp_json_encode( $body );
                continue;
            }

            if ( isset( $message['content'] ) ) {
                return trim( (string) $message['content'] );
            }

            return new WP_Error( 'unexpected_response', 'Unexpected response from NVIDIA API.' );
        } while ( $attempt <= $max_retries );

        return $last_error ? $last_error : new WP_Error( 'nvidia_request_failed', 'Unable to communicate with NVIDIA API.' );
    }

    /**
     * Detects timeout-related transport errors.
     *
     * @param WP_Error $error HTTP transport error.
     * @return bool
     */
    private function is_timeout_error( $error ) {
        if ( ! is_wp_error( $error ) ) {
            return false;
        }

        if ( 'http_request_failed' !== $error->get_error_code() ) {
            return false;
        }

        $message = strtolower( $error->get_error_message() );

        return false !== strpos( $message, 'timed out' ) || false !== strpos( $message, 'curl error 28' );
    }

    private function call_ai_api( $system_context, $user_question, $history = array() ) {
        $provider_manager = Koshvayra_AI_Provider_Manager::instance();
        $provider = $provider_manager->get_active_provider();

        if ( ! $provider ) {
            return new WP_Error( 'koshvayra_no_provider', 'No AI provider configured.' );
        }

        $provider_name = $provider->get_name();
        $messages = $provider->prepare_messages( $system_context, $history, $user_question );

        $appearance = Koshvayra_Settings::get_appearance();
        $tools = null;

        if ( ! empty( $appearance['tool_calling_enabled'] ) && $this->tools instanceof Koshvayra_Tools ) {
            $tools = $this->tools->get_tool_schemas();
        }

        $body = $provider->build_chat_payload( $messages, $tools, false );

        $timeout     = max( 12, (int) apply_filters( 'koshvayra_api_timeout', 25 ) );
        $max_retries = max( 0, min( 3, (int) apply_filters( 'koshvayra_api_timeout_retries', 1 ) ) );
        $max_turns   = max( 1, min( 3, (int) apply_filters( 'koshvayra_max_tool_turns', 2 ) ) );
        $attempt     = 0;
        $last_error  = null;

        $args = array(
            'body'        => wp_json_encode( $body ),
            'headers'     => $provider->get_headers(),
            'timeout'     => $timeout,
            'redirection' => 3,
        );

        $endpoint = $provider->get_endpoint();

        if ( 'google' === $provider_name && method_exists( $provider, 'get_endpoint_url' ) ) {
            $endpoint = $provider->get_endpoint_url( $provider->get_model() );
        }

        $tool_turn = 0;

        do {
            $response = wp_remote_post( $endpoint, $args );

            if ( is_wp_error( $response ) ) {
                $last_error = $response;

                if ( $this->is_timeout_error( $response ) && $attempt < $max_retries ) {
                    usleep( 300000 * ( $attempt + 1 ) );
                    $attempt++;
                    continue;
                }

                return $response;
            }

            $response_code = wp_remote_retrieve_response_code( $response );
            $raw_body      = wp_remote_retrieve_body( $response );
            $data          = json_decode( $raw_body, true );

            if ( 200 !== $response_code ) {
                if ( in_array( (int) $response_code, array( 408, 429, 500, 502, 503, 504 ), true ) && $attempt < $max_retries ) {
                    usleep( 300000 * ( $attempt + 1 ) );
                    $attempt++;
                    continue;
                }

                return new WP_Error( 'ai_api_error', ucfirst( $provider_name ) . ' API request failed.' );
            }

            if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $data ) ) {
                return new WP_Error( 'invalid_response', 'Invalid response from AI API.' );
            }

            $parsed = $provider->parse_response( $data );

            if ( is_wp_error( $parsed ) ) {
                return $parsed;
            }

            $message = is_array( $parsed ) ? $parsed : array();
            $content = isset( $message['content'] ) ? $message['content'] : '';
            $tool_calls = isset( $message['tool_calls'] ) ? $message['tool_calls'] : array();

            if ( ! empty( $tool_calls ) && is_array( $tool_calls ) ) {
                if ( $tool_turn >= $max_turns ) {
                    if ( '' !== $content ) {
                        return trim( $content ) . "\n\n[Note: Maximum tool interaction limit reached.]";
                    }
                    return new WP_Error( 'tool_limit_reached', 'Maximum tool interaction limit reached.', array( 'status' => 400 ) );
                }

                $tool_message = array(
                    'role'       => 'assistant',
                    'content'    => $content,
                    'tool_calls' => array(),
                );

                foreach ( $tool_calls as $tool_call ) {
                    $tool_name = isset( $tool_call['function']['name'] ) ? sanitize_key( $tool_call['function']['name'] ) : '';
                    $tool_args = isset( $tool_call['function']['arguments'] ) ? $tool_call['function']['arguments'] : array();

                    if ( is_string( $tool_args ) ) {
                        $tool_args = json_decode( $tool_args, true );
                    }

                    if ( empty( $tool_name ) ) {
                        continue;
                    }

                    $result = $this->tools->execute_tool_call( $tool_name, is_array( $tool_args ) ? $tool_args : array() );

                    if ( is_wp_error( $result ) ) {
                        $result = array(
                            'error'   => true,
                            'message' => $result->get_error_message(),
                        );
                    }

                    $tool_id = isset( $tool_call['id'] ) ? sanitize_key( $tool_call['id'] ) : uniqid( 'tool_' );

                    $tool_message['tool_calls'][] = array(
                        'id'       => $tool_id,
                        'type'     => 'function',
                        'function' => array(
                            'name'      => $tool_name,
                            'arguments' => wp_json_encode( is_array( $tool_args ) ? $tool_args : array() ),
                        ),
                    );

                    $messages[] = $tool_message;

                    $messages[] = array(
                        'role'         => 'tool',
                        'tool_call_id' => $tool_id,
                        'content'      => wp_json_encode( $result ),
                    );
                }

                $tool_turn++;
                $attempt = 0;
                $args['body'] = wp_json_encode( $body );
                continue;
            }

            if ( '' !== $content ) {
                return trim( $content );
            }

            return new WP_Error( 'unexpected_response', 'Unexpected response from AI API.' );
        } while ( $attempt <= $max_retries );

        return $last_error ? $last_error : new WP_Error( 'ai_request_failed', 'Unable to communicate with AI API.' );
    }
}
