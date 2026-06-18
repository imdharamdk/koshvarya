<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

require_once KOSHVAYRA_PLUGIN_DIR . 'includes/class-koshvayra-reflection-agent.php';

abstract class Koshvayra_Base_Agent {

    protected $name        = 'base_agent';
    protected $capability = 'general';
    protected $provider_manager = null;

    public function __construct() {
        $this->provider_manager = Koshvayra_AI_Provider_Manager::instance();
    }

    abstract public function get_name();

    abstract public function get_capability();

    abstract public function can_handle( $query, $context = array() );

    abstract protected function execute_internal( $query, $context = array() );

    public function run( $query, $context = array() ) {
        if ( ! $this->can_handle( $query, $context ) ) {
            return new WP_Error(
                'agent_cannot_handle',
                'This agent cannot handle the given query.',
                array( 'status' => 400 )
            );
        }

        return $this->execute_internal( $query, $context );
    }

    protected function call_llm( $messages, $tools = null ) {
        $api_key = Koshvayra_Settings::get_api_key();

        if ( '' === $api_key ) {
            return new WP_Error( 'missing_api_key', 'API key missing.' );
        }

        $provider = $this->provider_manager->get_active_provider();

        if ( ! $provider ) {
            return new WP_Error( 'no_provider', 'No AI provider available.' );
        }

        $provider->set_api_key( $api_key );

        $body    = $provider->build_chat_payload( $messages, $tools, false );
        $args    = array(
            'body'        => wp_json_encode( $body ),
            'headers'     => $provider->get_headers(),
            'timeout'     => 30,
        );
        $response = wp_remote_post( $provider->get_endpoint(), $args );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $data = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( ! is_array( $data ) || ! isset( $data['choices'][0]['message'] ) ) {
            return new WP_Error( 'invalid_response', 'Invalid response from AI provider.' );
        }

        return $data['choices'][0]['message'];
    }

    protected function clean_text( $text ) {
        $text = is_scalar( $text ) ? (string) $text : '';
        $text = strip_shortcodes( $text );
        $text = wp_strip_all_tags( $text );
        $text = html_entity_decode( $text, ENT_QUOTES, 'UTF-8' );
        $text = preg_replace( '/\s+/u', ' ', $text );

        return trim( $text );
    }
}

class Koshvayra_Planner_Agent extends Koshvayra_Base_Agent {

    protected $name        = 'planner';
    protected $capability  = 'planning';

    public function get_name() {
        return $this->name;
    }

    public function get_capability() {
        return $this->capability;
    }

    public function can_handle( $query, $context = array() ) {
        return true;
    }

    protected function execute_internal( $query, $context = array() ) {
        $system_prompt = "You are a planning agent. Analyze the user's query and create a structured plan with steps. " .
                        "Identify: 1) What the user wants, 2) What information is needed, 3) What tools/actions to use, 4) How to format the response. " .
                        "Return a JSON object with: goal, steps (array of step descriptions), required_capabilities (array), estimated_complexity (low/medium/high).";

        $messages = array(
            array(
                'role'    => 'system',
                'content' => $system_prompt,
            ),
            array(
                'role'    => 'user',
                'content' => "Analyze this query and create a plan: {$query}",
            ),
        );

        $result = $this->call_llm( $messages );

        if ( is_wp_error( $result ) ) {
            return $result;
        }

        $content = isset( $result['content'] ) ? $result['content'] : '';

        return $this->parse_plan( $content, $query );
    }

    private function parse_plan( $content, $original_query ) {
        $json_match = array();

        if ( preg_match( '/\{.*\}/s', $content, $json_match ) ) {
            $parsed = json_decode( $json_match[0], true );

            if ( is_array( $parsed ) ) {
                return array(
                    'goal'                  => isset( $parsed['goal'] ) ? $parsed['goal'] : $original_query,
                    'steps'                => isset( $parsed['steps'] ) && is_array( $parsed['steps'] ) ? $parsed['steps'] : array(),
                    'required_capabilities' => isset( $parsed['required_capabilities'] ) && is_array( $parsed['required_capabilities'] ) ? $parsed['required_capabilities'] : array(),
                    'complexity'            => isset( $parsed['estimated_complexity'] ) ? $parsed['estimated_complexity'] : 'medium',
                );
            }
        }

        return array(
            'goal'                  => $original_query,
            'steps'                 => array( 'Provide a direct answer' ),
            'required_capabilities' => array( 'general' ),
            'complexity'            => 'low',
        );
    }
}

class Koshvayra_Search_Agent extends Koshvayra_Base_Agent {

    protected $name        = 'search';
    protected $capability  = 'search';

    public function get_name() {
        return $this->name;
    }

    public function get_capability() {
        return $this->capability;
    }

    public function can_handle( $query, $context = array() ) {
        $search_terms = array( 'find', 'search', 'look up', 'get information', 'what is', 'who is', 'where is', 'how do', 'show me' );
        $query_lower  = strtolower( $this->clean_text( $query ) );

        foreach ( $search_terms as $term ) {
            if ( false !== strpos( $query_lower, $term ) ) {
                return true;
            }
        }

        return false;
    }

    protected function execute_internal( $query, $context = array() ) {
        $embeddings = new Koshvayra_Embeddings();
        $results    = $embeddings->search_similar( $query, 5 );

        if ( empty( $results ) && isset( $context['chunks'] ) ) {
            $results = $this->keyword_search_fallback( $query, $context['chunks'] );
        }

        return array(
            'agent'   => $this->name,
            'query'   => $query,
            'results' => $results,
            'count'   => count( $results ),
        );
    }

    private function keyword_search_fallback( $query, $chunks ) {
        if ( empty( $chunks ) ) {
            return array();
        }

        $query_tokens = array_filter( preg_split( '/\s+/', strtolower( $this->clean_text( $query ) ) ) );
        $scored       = array();

        foreach ( $chunks as $chunk ) {
            $text   = isset( $chunk['text'] ) ? strtolower( $this->clean_text( $chunk['text'] ) ) : '';
            $score  = 0;

            foreach ( $query_tokens as $token ) {
                if ( false !== strpos( $text, $token ) ) {
                    $score++;
                }
            }

            if ( $score > 0 ) {
                $scored[] = array(
                    'document_id' => isset( $chunk['document_id'] ) ? (int) $chunk['document_id'] : 0,
                    'title'       => isset( $chunk['title'] ) ? $chunk['title'] : '',
                    'type'        => isset( $chunk['type'] ) ? $chunk['type'] : '',
                    'url'         => isset( $chunk['url'] ) ? $chunk['url'] : '',
                    'text'        => isset( $chunk['text'] ) ? $this->limit_text( $chunk['text'], 300 ) : '',
                    'score'       => $score,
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

        return array_slice( $scored, 0, 5 );
    }

    private function limit_text( $text, $limit ) {
        $text = $this->clean_text( $text );

        if ( strlen( $text ) <= $limit ) {
            return $text;
        }

        return rtrim( substr( $text, 0, max( 0, $limit - 3 ) ) ) . '...';
    }
}

class Koshvayra_Support_Agent extends Koshvayra_Base_Agent {

    protected $name        = 'support';
    protected $capability  = 'support';

    public function get_name() {
        return $this->name;
    }

    public function get_capability() {
        return $this->capability;
    }

    public function can_handle( $query, $context = array() ) {
        $support_terms = array( 'help', 'support', 'contact', 'issue', 'problem', 'faq', 'question', 'ask' );
        $query_lower   = strtolower( $this->clean_text( $query ) );

        foreach ( $support_terms as $term ) {
            if ( false !== strpos( $query_lower, $term ) ) {
                return true;
            }
        }

        return false;
    }

    protected function execute_internal( $query, $context = array() ) {
        $faq_pairs = isset( $context['faq_pairs'] ) ? $context['faq_pairs'] : array();

        $chunks = isset( $context['chunks'] ) ? $context['chunks'] : array();

        $support_chunks = array_filter(
            $chunks,
            function ( $chunk ) {
                return isset( $chunk['section'] ) && 'faq' === $chunk['section'];
            }
        );

        if ( empty( $support_chunks ) && ! empty( $chunks ) ) {
            $support_chunks = array_slice( $chunks, 0, 3 );
        }

        return array(
            'agent'       => $this->name,
            'query'       => $query,
            'faq_matches' => array_slice( $faq_pairs, 0, 5 ),
            'chunks'     => array_slice( $support_chunks, 0, 3 ),
        );
    }
}

class Koshvayra_Commerce_Agent extends Koshvayra_Base_Agent {

    protected $name        = 'commerce';
    protected $capability  = 'commerce';

    public function get_name() {
        return $this->name;
    }

    public function get_capability() {
        return $this->capability;
    }

    public function can_handle( $query, $context = array() ) {
        $commerce_terms = array( 'price', 'product', 'buy', 'order', 'stock', 'shop', 'cart', 'checkout', 'cost' );
        $query_lower    = strtolower( $this->clean_text( $query ) );

        foreach ( $commerce_terms as $term ) {
            if ( false !== strpos( $query_lower, $term ) ) {
                return true;
            }
        }

        return false;
    }

    protected function execute_internal( $query, $context = array() ) {
        $chunks = isset( $context['chunks'] ) ? $context['chunks'] : array();

        $product_chunks = array_filter(
            $chunks,
            function ( $chunk ) {
                $type = isset( $chunk['type'] ) ? strtolower( $chunk['type'] ) : '';
                return in_array( $type, array( 'product', 'variation' ), true ) ||
                       false !== strpos( $type, 'product' );
            }
        );

        $price_related = array_filter(
            $chunks,
            function ( $chunk ) {
                $text = strtolower( $this->clean_text( isset( $chunk['text'] ) ? $chunk['text'] : '' ) );
                return false !== strpos( $text, 'price' ) ||
                       false !== strpos( $text, 'cost' ) ||
                       false !== strpos( $text, '$' );
            }
        );

        return array(
            'agent'          => $this->name,
            'query'          => $query,
            'product_chunks' => array_slice( $product_chunks, 0, 5 ),
            'price_related'  => array_slice( $price_related, 0, 3 ),
        );
    }
}

class Koshvayra_Orchestrator {

    private static $instance = null;

    private $agents = array();

    private $planner = null;

    private $provider_manager = null;

    private function __construct() {
        $this->provider_manager = Koshvayra_AI_Provider_Manager::instance();
        $this->register_agents();
    }

    public static function instance() {
        if ( is_null( self::$instance ) ) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    private function register_agents() {
        $this->planner = new Koshvayra_Planner_Agent();

        $this->agents = array(
            'search'   => new Koshvayra_Search_Agent(),
            'support'  => new Koshvayra_Support_Agent(),
            'commerce' => new Koshvayra_Commerce_Agent(),
        );
    }

    public function orchestrate( $query, $context = array() ) {
        $plan = $this->planner->run( $query, $context );

        $capabilities = array();

        if ( is_array( $plan ) && isset( $plan['required_capabilities'] ) ) {
            $capabilities = $plan['required_capabilities'];
        } elseif ( is_wp_error( $plan ) ) {
            $capabilities = array( 'general' );
        }

        $agent_results = array();

        foreach ( $capabilities as $capability ) {
            $agent = $this->get_agent_for_capability( $capability );

            if ( $agent ) {
                $result = $agent->run( $query, $context );

                if ( ! is_wp_error( $result ) ) {
                    $agent_results[ $agent->get_name() ] = $result;
                }
            }
        }

        if ( empty( $agent_results ) ) {
            return $this->synthesize_direct_response( $query, $context );
        }

        return $this->synthesize_multi_agent_response( $query, $agent_results, $context );
    }

    private function get_agent_for_capability( $capability ) {
        $capability_map = array(
            'search'   => 'search',
            'lookup'   => 'search',
            'information' => 'search',
            'support'  => 'support',
            'help'     => 'support',
            'commerce' => 'commerce',
            'product'  => 'commerce',
            'pricing'  => 'commerce',
        );

        $agent_key = isset( $capability_map[ $capability ] ) ? $capability_map[ $capability ] : '';

        if ( '' === $agent_key || ! isset( $this->agents[ $agent_key ] ) ) {
            return null;
        }

        return $this->agents[ $agent_key ];
    }

    private function synthesize_multi_agent_response( $query, $agent_results, $context = array() ) {
        $system_prompt = "You are a synthesis agent. Combine the results from multiple specialized agents into a coherent, helpful response. " .
                        "Use only the information provided by the agents. Do not make up information. " .
                        "Format your response clearly, citing sources when available.";

        $results_summary = wp_json_encode( $agent_results );

        $messages = array(
            array(
                'role'    => 'system',
                'content' => $system_prompt,
            ),
            array(
                'role'    => 'user',
                'content' => "Query: {$query}\n\nAgent Results:\n{$results_summary}\n\nProvide a synthesized response.",
            ),
        );

        $api_key = Koshvayra_Settings::get_api_key();

        if ( '' === $api_key ) {
            return new WP_Error( 'missing_api_key', 'API key missing for synthesis.' );
        }

        $provider = $this->provider_manager->get_active_provider();

        if ( ! $provider ) {
            return new WP_Error( 'no_provider', 'No AI provider available.' );
        }

        $provider->set_api_key( $api_key );

        $body    = $provider->build_chat_payload( $messages, null, false );
        $args    = array(
            'body'        => wp_json_encode( $body ),
            'headers'     => $provider->get_headers(),
            'timeout'     => 30,
        );

        $response = wp_remote_post( $provider->get_endpoint(), $args );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $data = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( ! is_array( $data ) || ! isset( $data['choices'][0]['message']['content'] ) ) {
            return new WP_Error( 'synthesis_failed', 'Failed to synthesize response.' );
        }

        return array(
            'answer'       => trim( $data['choices'][0]['message']['content'] ),
            'agent_used'   => array_keys( $agent_results ),
            'is_synthesized' => true,
        );
    }

    private function synthesize_direct_response( $query, $context = array() ) {
        return array(
            'answer'         => '',
            'agent_used'     => array(),
            'is_synthesized' => false,
            'needs_llm'      => true,
        );
    }

    public function get_available_agents() {
        $agent_info = array();

        foreach ( $this->agents as $key => $agent ) {
            $agent_info[ $key ] = array(
                'name'       => $agent->get_name(),
                'capability' => $agent->get_capability(),
            );
        }

        return $agent_info;
    }
}