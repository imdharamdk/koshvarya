<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Koshvayra_Tools {

    const CACHE_KEY_PREFIX = 'koshvayra_tool_cache_';
    const CACHE_TTL       = 5 * MINUTE_IN_SECONDS;

    private $tool_registry = array();
    private $tool_results  = array();

    public function __construct() {
        $this->register_default_tools();
    }

    private function register_default_tools() {
        $this->register_tool(
            'search_posts',
            'Search WordPress posts by keyword',
            array(
                'type'       => 'object',
                'properties' => array(
                    'query' => array(
                        'type'        => 'string',
                        'description' => 'The search query to find posts',
                    ),
                    'limit' => array(
                        'type'        => 'integer',
                        'description' => 'Maximum number of results (default 5, max 20)',
                        'default'     => 5,
                    ),
                ),
                'required'   => array( 'query' ),
            )
        );

        $this->register_tool(
            'get_post',
            'Get detailed information about a specific WordPress post',
            array(
                'type'       => 'object',
                'properties' => array(
                    'post_id' => array(
                        'type'        => 'integer',
                        'description' => 'The WordPress post ID',
                    ),
                ),
                'required'   => array( 'post_id' ),
            )
        );

        $this->register_tool(
            'search_pages',
            'Search WordPress pages by keyword',
            array(
                'type'       => 'object',
                'properties' => array(
                    'query' => array(
                        'type'        => 'string',
                        'description' => 'The search query to find pages',
                    ),
                    'limit' => array(
                        'type'        => 'integer',
                        'description' => 'Maximum number of results (default 5, max 20)',
                        'default'     => 5,
                    ),
                ),
                'required'   => array( 'query' ),
            )
        );

        $this->register_tool(
            'get_page_details',
            'Get detailed information about a specific WordPress page',
            array(
                'type'       => 'object',
                'properties' => array(
                    'page_id' => array(
                        'type'        => 'integer',
                        'description' => 'The WordPress page ID',
                    ),
                ),
                'required'   => array( 'page_id' ),
            )
        );

        $this->register_tool(
            'search_products',
            'Search WooCommerce products by keyword',
            array(
                'type'       => 'object',
                'properties' => array(
                    'query' => array(
                        'type'        => 'string',
                        'description' => 'The search query to find products',
                    ),
                    'limit' => array(
                        'type'        => 'integer',
                        'description' => 'Maximum number of results (default 5, max 20)',
                        'default'     => 5,
                    ),
                ),
                'required'   => array( 'query' ),
            )
        );

        $this->register_tool(
            'get_product_details',
            'Get detailed information about a specific WooCommerce product',
            array(
                'type'       => 'object',
                'properties' => array(
                    'product_id' => array(
                        'type'        => 'integer',
                        'description' => 'The WooCommerce product ID',
                    ),
                ),
                'required'   => array( 'product_id' ),
            )
        );

        $this->register_tool(
            'get_website_info',
            'Get information about the website',
            array(
                'type'       => 'object',
                'properties' => array(),
            )
        );

        $this->register_tool(
            'get_current_time',
            'Get the current date and time',
            array(
                'type'       => 'object',
                'properties' => array(),
            )
        );

        $this->register_tool(
            'submit_contact_form',
            'Submit a contact or lead form',
            array(
                'type'       => 'object',
                'properties' => array(
                    'name'    => array(
                        'type'        => 'string',
                        'description' => 'Contact person name',
                    ),
                    'email'   => array(
                        'type'        => 'string',
                        'description' => 'Contact email address',
                    ),
                    'message' => array(
                        'type'        => 'string',
                        'description' => 'The contact message or inquiry',
                    ),
                ),
                'required'   => array( 'name', 'email', 'message' ),
            )
        );
    }

    public function register_tool( $name, $description, $parameters ) {
        $this->tool_registry[ $name ] = array(
            'name'        => $name,
            'description' => $description,
            'parameters'  => $parameters,
        );
    }

    public function get_tool_schemas() {
        $schemas = array();

        foreach ( $this->tool_registry as $tool ) {
            $schemas[] = array(
                'type'       => 'function',
                'function'   => array(
                    'name'        => $tool['name'],
                    'description' => $tool['description'],
                    'parameters'  => $tool['parameters'],
                ),
            );
        }

        return $schemas;
    }

    public function get_toolsystem_instruction() {
        $schemas = $this->get_tool_schemas();
        $lines   = array(
            'You have access to the following tools. Use them when needed to answer user questions:',
            '',
        );

        foreach ( $schemas as $schema ) {
            $func                = $schema['function'];
            $lines[] = '- ' . $func['name'] . ': ' . $func['description'];
            if ( ! empty( $func['parameters']['properties'] ) ) {
                foreach ( $func['parameters']['properties'] as $prop_name => $prop_info ) {
                    $required = in_array( $prop_name, $func['parameters']['required'], true );
                    $type     = isset( $prop_info['type'] ) ? $prop_info['type'] : 'any';
                    $desc     = isset( $prop_info['description'] ) ? $prop_info['description'] : '';
                    $req_str  = $required ? ' (required)' : ' (optional)';
                    $lines[]  = '  - ' . $prop_name . ': ' . $type . $req_str . ' - ' . $desc;
                }
            }
            $lines[] = '';
        }

        $lines[] = 'When a user asks something that requires information from these tools,';
        $lines[] = 'YOU MUST respond with a tool call in this exact format:';
        $lines[] = '';
        $lines[] = 'TOOL_CALL:{"name":"tool_name","arguments":{"param1":"value1","param2":"value2"}}';
        $lines[] = '';
        $lines[] = 'After receiving tool results, incorporate the information into your response.';
        $lines[] = 'Do NOT make up information. Use tools to get accurate real-time data.';
        $lines[] = 'You can call multiple tools if needed for complex questions.';

        return implode( "\n", $lines );
    }

    public function execute_tool_call( $tool_name, $arguments ) {
        if ( ! isset( $this->tool_registry[ $tool_name ] ) ) {
            return new WP_Error( 'koshvayra_unknown_tool', 'Unknown tool: ' . $tool_name, array( 'status' => 400 ) );
        }

        $cache_key = self::CACHE_KEY_PREFIX . $tool_name . '_' . md5( wp_json_encode( $arguments ) );
        $cached    = get_transient( $cache_key );

        if ( false !== $cached ) {
            return $cached;
        }

        $result = call_user_func_array( array( $this, 'execute_' . $tool_name ), array( $arguments ) );

        if ( ! is_wp_error( $result ) ) {
            set_transient( $cache_key, $result, self::CACHE_TTL );
        }

        return $result;
    }

    private function execute_search_posts( $args ) {
        $query = isset( $args['query'] ) ? sanitize_text_field( $args['query'] ) : '';
        $limit = isset( $args['limit'] ) ? absint( $args['limit'] ) : 5;
        $limit = max( 1, min( 20, $limit ) );

        if ( '' === $query ) {
            return new WP_Error( 'koshvayra_empty_query', 'Search query is required', array( 'status' => 400 ) );
        }

        $query = new WP_Query(
            array(
                'post_type'              => 'post',
                'post_status'            => 'publish',
                's'                      => $query,
                'posts_per_page'         => $limit,
                'orderby'                => 'relevance',
                'ignore_sticky_posts'    => true,
                'no_found_rows'          => true,
                'update_post_meta_cache' => false,
                'update_post_term_cache' => false,
            )
        );

        $results = array();

        foreach ( $query->posts as $post ) {
            $results[] = array(
                'id'       => $post->ID,
                'title'    => get_the_title( $post ),
                'excerpt'  => get_the_excerpt( $post ),
                'url'      => get_permalink( $post ),
                'date'     => get_the_date( '', $post ),
            );
        }

        wp_reset_postdata();

        return array(
            'query'   => $query,
            'count'   => count( $results ),
            'results' => $results,
        );
    }

    private function execute_get_post( $args ) {
        $post_id = isset( $args['post_id'] ) ? absint( $args['post_id'] ) : 0;

        if ( $post_id <= 0 ) {
            return new WP_Error( 'koshvayra_invalid_post_id', 'Valid post ID is required', array( 'status' => 400 ) );
        }

        $post = get_post( $post_id );

        if ( ! $post instanceof WP_Post || 'publish' !== $post->post_status ) {
            return new WP_Error( 'koshvayra_post_not_found', 'Post not found or not published', array( 'status' => 404 ) );
        }

        $terms = array();
        foreach ( get_object_taxonomies( $post->post_type, 'objects' ) as $taxonomy ) {
            if ( empty( $taxonomy->public ) ) {
                continue;
            }
            $term_names = wp_get_post_terms( $post_id, $taxonomy->name, array( 'fields' => 'names' ) );
            if ( ! is_wp_error( $term_names ) && ! empty( $term_names ) ) {
                $terms = array_merge( $terms, $term_names );
            }
        }

        return array(
            'id'          => $post->ID,
            'title'       => get_the_title( $post ),
            'content'     => wp_trim_words( wp_strip_all_tags( $post->post_content ), 150, '...' ),
            'excerpt'     => get_the_excerpt( $post ),
            'url'         => get_permalink( $post ),
            'date'        => get_the_date( '', $post ),
            'modified'    => get_the_modified_date( '', $post ),
            'author'      => get_the_author_meta( 'display_name', $post->post_author ),
            'terms'       => array_slice( array_unique( $terms ), 0, 15 ),
        );
    }

    private function execute_search_pages( $args ) {
        $query = isset( $args['query'] ) ? sanitize_text_field( $args['query'] ) : '';
        $limit = isset( $args['limit'] ) ? absint( $args['limit'] ) : 5;
        $limit = max( 1, min( 20, $limit ) );

        if ( '' === $query ) {
            return new WP_Error( 'koshvayra_empty_query', 'Search query is required', array( 'status' => 400 ) );
        }

        $query = new WP_Query(
            array(
                'post_type'              => 'page',
                'post_status'            => 'publish',
                's'                      => $query,
                'posts_per_page'         => $limit,
                'orderby'                => 'relevance',
                'ignore_sticky_posts'    => true,
                'no_found_rows'          => true,
                'update_post_meta_cache' => false,
                'update_post_term_cache' => false,
            )
        );

        $results = array();

        foreach ( $query->posts as $post ) {
            $results[] = array(
                'id'      => $post->ID,
                'title'   => get_the_title( $post ),
                'excerpt' => get_the_excerpt( $post ),
                'url'     => get_permalink( $post ),
            );
        }

        wp_reset_postdata();

        return array(
            'query'   => $query,
            'count'   => count( $results ),
            'results' => $results,
        );
    }

    private function execute_get_page_details( $args ) {
        $page_id = isset( $args['page_id'] ) ? absint( $args['page_id'] ) : 0;

        if ( $page_id <= 0 ) {
            return new WP_Error( 'koshvayra_invalid_page_id', 'Valid page ID is required', array( 'status' => 400 ) );
        }

        $post = get_post( $page_id );

        if ( ! $post instanceof WP_Post || 'page' !== $post->post_type || 'publish' !== $post->post_status ) {
            return new WP_Error( 'koshvayra_page_not_found', 'Page not found or not published', array( 'status' => 404 ) );
        }

        return array(
            'id'          => $post->ID,
            'title'       => get_the_title( $post ),
            'content'     => wp_trim_words( wp_strip_all_tags( $post->post_content ), 150, '...' ),
            'url'         => get_permalink( $post ),
            'date'        => get_the_date( '', $post ),
            'modified'    => get_the_modified_date( '', $post ),
        );
    }

    private function execute_search_products( $args ) {
        if ( ! function_exists( 'wc_get_products' ) ) {
            return new WP_Error( 'koshvayra_woo_not_active', 'WooCommerce is not active', array( 'status' => 400 ) );
        }

        $query = isset( $args['query'] ) ? sanitize_text_field( $args['query'] ) : '';
        $limit = isset( $args['limit'] ) ? absint( $args['limit'] ) : 5;
        $limit = max( 1, min( 20, $limit ) );

        if ( '' === $query ) {
            return new WP_Error( 'koshvayra_empty_query', 'Search query is required', array( 'status' => 400 ) );
        }

        $products = wc_get_products(
            array(
                'limit'   => $limit,
                'status'  => 'publish',
                'return'  => 'objects',
                's'       => $query,
            )
        );

        $results = array();

        foreach ( $products as $product ) {
            $results[] = array(
                'id'          => $product->get_id(),
                'name'        => $product->get_name(),
                'price'       => $product->get_price(),
                'status'      => $product->get_stock_status(),
                'description' => wp_trim_words( $product->get_description(), 50, '...' ),
                'url'         => get_permalink( $product->get_id() ),
            );
        }

        return array(
            'query'   => $query,
            'count'   => count( $results ),
            'results' => $results,
        );
    }

    private function execute_get_product_details( $args ) {
        if ( ! function_exists( 'wc_get_product' ) ) {
            return new WP_Error( 'koshvayra_woo_not_active', 'WooCommerce is not active', array( 'status' => 400 ) );
        }

        $product_id = isset( $args['product_id'] ) ? absint( $args['product_id'] ) : 0;

        if ( $product_id <= 0 ) {
            return new WP_Error( 'koshvayra_invalid_product_id', 'Valid product ID is required', array( 'status' => 400 ) );
        }

        $product = wc_get_product( $product_id );

        if ( ! $product ) {
            return new WP_Error( 'koshvayra_product_not_found', 'Product not found', array( 'status' => 404 ) );
        }

        $details = array(
            'id'          => $product->get_id(),
            'name'        => $product->get_name(),
            'type'        => $product->get_type(),
            'status'      => $product->get_status(),
            'price'       => $product->get_price(),
            'regular_price' => $product->get_regular_price(),
            'sale_price'  => $product->get_sale_price(),
            'sku'         => $product->get_sku(),
            'stock'       => $product->get_stock_quantity(),
            'stock_status'=> $product->get_stock_status(),
            'description' => $product->get_description(),
            'short_description' => $product->get_short_description(),
            'url'         => get_permalink( $product->get_id() ),
            'image'       => wp_get_attachment_image_url( $product->get_image_id(), 'medium' ),
        );

        if ( $product->is_type( 'variable' ) ) {
            $variations = array();
            foreach ( $product->get_children() as $child_id ) {
                $variation = wc_get_product( $child_id );
                if ( $variation ) {
                    $variations[] = array(
                        'id'    => $child_id,
                        'sku'   => $variation->get_sku(),
                        'price' => $variation->get_price(),
                        'stock' => $variation->get_stock_quantity(),
                    );
                }
            }
            $details['variations'] = $variations;
        }

        return $details;
    }

    private function execute_get_website_info( $args ) {
        return array(
            'name'        => get_bloginfo( 'name' ),
            'description' => get_bloginfo( 'description' ),
            'url'         => home_url( '/' ),
            'admin_email' => get_option( 'admin_email' ),
        );
    }

    private function execute_get_current_time( $args ) {
        return array(
            'datetime' => current_time( 'mysql' ),
            'timestamp' => time(),
            'timezone'  => wp_timezone_string(),
            'date'      => date_i18n( 'l, F j, Y' ),
            'time'      => date_i18n( 'g:i a' ),
        );
    }

    private function execute_submit_contact_form( $args ) {
        $name    = isset( $args['name'] ) ? sanitize_text_field( $args['name'] ) : '';
        $email   = isset( $args['email'] ) ? sanitize_email( $args['email'] ) : '';
        $message = isset( $args['message'] ) ? sanitize_textarea_field( $args['message'] ) : '';

        if ( '' === $name || '' === $email || '' === $message ) {
            return new WP_Error( 'koshvayra_invalid_form', 'Name, email, and message are required', array( 'status' => 400 ) );
        }

        if ( ! is_email( $email ) ) {
            return new WP_Error( 'koshvayra_invalid_email', 'Valid email address is required', array( 'status' => 400 ) );
        }

        $appearance  = Koshvayra_Settings::get_appearance();
        $recipient   = ! empty( $appearance['lead_recipient_email'] ) ? $appearance['lead_recipient_email'] : get_option( 'admin_email' );

        $subject = sprintf( '[Koshvayra Lead] Contact from %s', $name );
        $body    = sprintf(
            "Name: %s\nEmail: %s\n\nMessage:\n%s",
            $name,
            $email,
            $message
        );

        $sent = wp_mail( $recipient, $subject, $body );

        if ( ! $sent ) {
            return new WP_Error( 'koshvayra_mail_failed', 'Failed to send email. Please try again later.', array( 'status' => 500 ) );
        }

        return array(
            'success' => true,
            'message' => 'Your message has been sent successfully.',
        );
    }

    public function process_tool_calls_from_response( $response_content ) {
        $this->tool_results = array();

        $pattern = '/TOOL_CALL:\{"name":"([^"]+)","arguments":(\{[^}]*\})\}/';
        $matches = array();

        if ( ! preg_match_all( $pattern, $response_content, $matches, PREG_SET_ORDER ) ) {
            return array( false, $response_content );
        }

        $processed_content = $response_content;

        foreach ( $matches as $match ) {
            $tool_name = sanitize_key( $match[1] );
            $args_json = $match[2];
            $args      = json_decode( $args_json, true );

            if ( ! is_array( $args ) ) {
                $args = array();
            }

            $result = $this->execute_tool_call( $tool_name, $args );

            if ( is_wp_error( $result ) ) {
                $result = array(
                    'error' => true,
                    'message' => $result->get_error_message(),
                );
            }

            $this->tool_results[ $tool_name ] = $result;

            $result_json  = wp_json_encode( $result );
            $result_placeholder = '[TOOL_RESULT:' . $tool_name . ']' . base64_encode( $result_json ) . '[/TOOL_RESULT]';
            $processed_content = str_replace( $match[0], $result_placeholder, $processed_content );
        }

        return array( true, $processed_content );
    }

    public function get_injected_tool_results() {
        $injected = array();

        foreach ( $this->tool_results as $tool_name => $result ) {
            $injected[] = array(
                'tool' => $tool_name,
                'result' => $result,
            );
        }

        return $injected;
    }

    public function format_tool_results_for_prompt() {
        if ( empty( $this->tool_results ) ) {
            return '';
        }

        $lines = array(
            '',
            '---TOOL RESULTS---',
        );

        foreach ( $this->tool_results as $tool_name => $result ) {
            $lines[] = '[' . $tool_name . ']';
            $lines[] = wp_json_encode( $result, JSON_PRETTY_PRINT );
            $lines[] = '';
        }

        $lines[] = '---END TOOL RESULTS---';
        $lines[] = '';

        return implode( "\n", $lines );
    }
}