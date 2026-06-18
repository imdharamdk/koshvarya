<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Koshvayra_User_Memory {

    const MEMORY_CACHE_PREFIX   = 'koshvayra_user_mem_';
    const MEMORY_TTL            = 30 * DAY_IN_SECONDS;
    const MAX_MEMORY_ITEMS      = 50;
    const MAX_MEMORY_CHARS      = 10000;

    private $user_id       = 0;
    private $is_guest      = true;
    private $memory_data   = null;

    public function __construct( $user_id = 0 ) {
        if ( is_user_logged_in() ) {
            $this->user_id  = (int) get_current_user_id();
            $this->is_guest = false;
        } else {
            $this->user_id  = $this->get_guest_identifier();
            $this->is_guest = true;
        }

        $this->load_memory();
    }

    private function get_guest_identifier() {
        $ip_address = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
        $user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ) : '';
        $seed       = $ip_address . '|' . $user_agent;

        return 'guest_' . hash( 'sha256', $seed );
    }

    public function load_memory() {
        $cache_key = self::MEMORY_CACHE_PREFIX . $this->user_id;

        $cached = get_transient( $cache_key );

        if ( is_array( $cached ) ) {
            $this->memory_data = $cached;
            return;
        }

        $this->memory_data = $this->get_persistent_memory();
    }

    private function get_persistent_memory() {
        $stored = $this->is_guest
            ? get_site_option( 'koshvayra_guest_memory_' . $this->user_id, array() )
            : get_user_meta( $this->user_id, 'koshvayra_user_memory', true );

        if ( ! is_array( $stored ) ) {
            return array(
                'preferences'   => array(),
                'interests'    => array(),
                'interactions' => array(),
                'facts'        => array(),
                'last_seen'   => time(),
            );
        }

        return $stored;
    }

    private function persist_memory() {
        $cache_key = self::MEMORY_CACHE_PREFIX . $this->user_id;

        set_transient( $cache_key, $this->memory_data, self::MEMORY_TTL );

        if ( $this->is_guest ) {
            update_site_option( 'koshvayra_guest_memory_' . $this->user_id, $this->memory_data );
        } else {
            update_user_meta( $this->user_id, 'koshvayra_user_memory', $this->memory_data );
        }
    }

    public function set_preference( $key, $value ) {
        if ( empty( $key ) ) {
            return;
        }

        if ( ! isset( $this->memory_data['preferences'] ) ) {
            $this->memory_data['preferences'] = array();
        }

        $this->memory_data['preferences'][ sanitize_key( $key ) ] = sanitize_text_field( $value );
        $this->persist_memory();
    }

    public function get_preference( $key, $default = '' ) {
        if ( empty( $key ) || ! isset( $this->memory_data['preferences'][ $key ] ) ) {
            return $default;
        }

        return $this->memory_data['preferences'][ $key ];
    }

    public function add_interest( $interest ) {
        if ( empty( $interest ) ) {
            return;
        }

        $interest = sanitize_text_field( $interest );

        if ( ! isset( $this->memory_data['interests'] ) ) {
            $this->memory_data['interests'] = array();
        }

        $interests = array_values( array_filter( $this->memory_data['interests'] ) );

        if ( ! in_array( $interest, $interests, true ) ) {
            $interests[] = $interest;
            $interests   = array_slice( $interests, -self::MAX_MEMORY_ITEMS );
        }

        $this->memory_data['interests'] = $interests;
        $this->persist_memory();
    }

    public function get_interests() {
        return isset( $this->memory_data['interests'] ) ? $this->memory_data['interests'] : array();
    }

    public function add_interaction( $type, $data = array() ) {
        if ( empty( $type ) ) {
            return;
        }

        if ( ! isset( $this->memory_data['interactions'] ) ) {
            $this->memory_data['interactions'] = array();
        }

        $interaction = array(
            'type'      => sanitize_key( $type ),
            'data'      => is_array( $data ) ? array_map( 'sanitize_text_field', $data ) : array(),
            'timestamp' => time(),
        );

        $this->memory_data['interactions'][] = $interaction;

        $this->memory_data['interactions'] = array_slice(
            $this->memory_data['interactions'],
            -self::MAX_MEMORY_ITEMS
        );

        $this->memory_data['last_seen'] = time();
        $this->persist_memory();
    }

    public function get_recent_interactions( $type = '', $limit = 10 ) {
        $interactions = isset( $this->memory_data['interactions'] )
            ? $this->memory_data['interactions']
            : array();

        if ( ! empty( $type ) ) {
            $interactions = array_filter(
                $interactions,
                function ( $i ) use ( $type ) {
                    return isset( $i['type'] ) && $i['type'] === $type;
                }
            );
        }

        return array_slice( array_values( $interactions ), -max( 1, (int) $limit ) );
    }

    public function store_fact( $subject, $fact, $confidence = 'high' ) {
        if ( empty( $subject ) || empty( $fact ) ) {
            return;
        }

        if ( ! isset( $this->memory_data['facts'] ) ) {
            $this->memory_data['facts'] = array();
        }

        $subject_key = sanitize_key( strtolower( $subject ) );

        $this->memory_data['facts'][ $subject_key ] = array(
            'subject'   => sanitize_text_field( $subject ),
            'fact'     => sanitize_text_field( $fact ),
            'confidence' => in_array( $confidence, array( 'high', 'medium', 'low' ), true ) ? $confidence : 'high',
            'learned'  => time(),
        );

        $this->persist_memory();
    }

    public function get_fact( $subject ) {
        if ( empty( $subject ) || ! isset( $this->memory_data['facts'][ sanitize_key( strtolower( $subject ) ) ] ) ) {
            return null;
        }

        return $this->memory_data['facts'][ sanitize_key( strtolower( $subject ) ) ];
    }

    public function get_all_facts() {
        return isset( $this->memory_data['facts'] ) ? $this->memory_data['facts'] : array();
    }

    public function build_memory_context() {
        $context = '';

        $interests = $this->get_interests();
        if ( ! empty( $interests ) ) {
            $context .= "User interests: " . implode( ', ', array_slice( $interests, 0, 10 ) ) . ".\n";
        }

        $facts = $this->get_all_facts();
        if ( ! empty( $facts ) ) {
            $context .= "Known user preferences and facts:\n";
            foreach ( array_slice( $facts, 0, 10 ) as $fact ) {
                if ( isset( $fact['subject'], $fact['fact'] ) ) {
                    $context .= "- {$fact['subject']}: {$fact['fact']}\n";
                }
            }
        }

        return $context;
    }

    public function clear_memory() {
        $this->memory_data = array(
            'preferences'   => array(),
            'interests'     => array(),
            'interactions'  => array(),
            'facts'         => array(),
            'last_seen'     => time(),
        );

        $this->persist_memory();
    }

    public function get_user_id() {
        return $this->user_id;
    }

    public function is_guest_user() {
        return $this->is_guest;
    }

    public function get_last_seen() {
        return isset( $this->memory_data['last_seen'] ) ? $this->memory_data['last_seen'] : 0;
    }
}