<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

class Koshvayra_Chat {

    public function __construct() {
        add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_scripts' ) );
        add_action( 'wp_footer', array( $this, 'render_chat_widget' ) );
    }

    /**
     * Enqueue frontend scripts and styles.
     */
    public function enqueue_scripts() {
        $appearance = Koshvayra_Settings::get_appearance();
        $quick_actions    = apply_filters( 'koshvayra_quick_actions', $this->get_quick_actions( $appearance ) );
        $help_topics      = apply_filters( 'koshvayra_help_topics', $this->get_help_topics( $appearance ) );
        $composer_actions = apply_filters( 'koshvayra_composer_actions', $this->get_composer_actions( $appearance ) );
        $assistant_name   = '' !== $appearance['assistant_name'] ? $appearance['assistant_name'] : 'Koshvayra';
        $assistant_status = '' !== $appearance['assistant_status'] ? $appearance['assistant_status'] : __( 'Online now', 'koshvayra' );
        $welcome_message  = '' !== $appearance['welcome_message'] ? $appearance['welcome_message'] : $this->get_adaptive_welcome_message();

        wp_enqueue_style( 'koshvayra-chat-style', KOSHVAYRA_PLUGIN_URL . 'assets/css/chat.css', array(), KOSHVAYRA_VERSION );
        wp_enqueue_script( 'koshvayra-chat-script', KOSHVAYRA_PLUGIN_URL . 'assets/js/chat.js', array( 'jquery' ), KOSHVAYRA_VERSION, true );

        wp_localize_script( 'koshvayra-chat-script', 'koshvayraData', array(
            'ajax_url'        => admin_url( 'admin-ajax.php' ),
            'nonce'           => wp_create_nonce( 'koshvayra_nonce' ),
            'rest_nonce'      => wp_create_nonce( 'koshvayra_nonce' ),
            'rest_chat_url'   => esc_url_raw( rest_url( Koshvayra_API::REST_NAMESPACE . Koshvayra_API::REST_CHAT_ROUTE ) ),
            'rest_search_url' => esc_url_raw( rest_url( Koshvayra_API::REST_NAMESPACE . Koshvayra_API::REST_SEARCH_ROUTE ) ),
            'rest_config_url' => esc_url_raw( rest_url( Koshvayra_API::REST_NAMESPACE . Koshvayra_API::REST_CONFIG_ROUTE ) ),
            'session_key'     => 'koshvayra_session_' . md5( home_url( '/' ) ),
            'legacy_history_keys' => array(
                'koshvayra_history_v3_' . md5( home_url( '/' ) ),
                'koshvayra_history_v2_' . md5( home_url( '/' ) ),
                'koshvayra_history_' . md5( home_url( '/' ) ),
            ),
            'bot_avatar_url'  => esc_url_raw( $appearance['bot_avatar_url'] ),
            'user_avatar_url' => esc_url_raw( $appearance['user_avatar_url'] ),
            'welcome_message' => sanitize_text_field( $welcome_message ),
            'assistant_name'  => sanitize_text_field( $assistant_name ),
            'assistant_status'=> sanitize_text_field( $assistant_status ),
            'quick_actions'   => $this->sanitize_text_list( $quick_actions ),
            'help_topics'     => $this->sanitize_text_list( $help_topics ),
            'composer_actions'=> $this->sanitize_text_list( $composer_actions ),
            'today_label'     => __( 'Today', 'koshvayra' ),
            'search_placeholder' => __( 'Search for help topics...', 'koshvayra' ),
            'input_placeholder'  => __( 'Type a message...', 'koshvayra' ),
            'open_label'      => __( 'Open chat assistant', 'koshvayra' ),
            'close_label'     => __( 'Close chat assistant', 'koshvayra' ),
            'typing_label'    => __( 'Assistant is typing', 'koshvayra' ),
            'error_prefix'    => __( 'Error:', 'koshvayra' ),
            'generic_error'   => __( 'An error occurred while connecting to the server.', 'koshvayra' ),
            'composer_title'  => __( 'Message Shortcuts', 'koshvayra' ),
            'menu_open_help'  => __( 'Open Help', 'koshvayra' ),
            'menu_clear_chat' => __( 'Clear Conversation', 'koshvayra' ),
            'menu_close_chat' => __( 'Close Chat', 'koshvayra' ),
            'powered_by_text' => sanitize_text_field( $appearance['powered_by_text'] ),
            'search_results_enabled' => ! empty( $appearance['search_results_enabled'] ),
            'lead_capture_enabled' => ! empty( $appearance['lead_capture_enabled'] ),
            'lead_prompt'      => __( 'Leave your name, email, and what you need. The site owner can follow up from there.', 'koshvayra' ),
        ) );
    }

    private function split_saved_lines( $value ) {
        $value = is_scalar( $value ) ? (string) $value : '';

        if ( '' === trim( $value ) ) {
            return array();
        }

        return $this->sanitize_text_list( preg_split( '/\r\n|\r|\n/', $value ) );
    }

    private function get_featured_titles() {
        $titles = array();
        $query  = new WP_Query(
            array(
                'post_type'              => $this->get_public_post_types(),
                'post_status'            => 'publish',
                'posts_per_page'         => 4,
                'orderby'                => 'modified',
                'order'                  => 'DESC',
                'fields'                 => 'ids',
                'ignore_sticky_posts'    => true,
                'no_found_rows'          => true,
                'update_post_meta_cache' => false,
                'update_post_term_cache' => false,
            )
        );

        foreach ( $query->posts as $post_id ) {
            $title = sanitize_text_field( get_the_title( $post_id ) );

            if ( '' !== $title ) {
                $titles[] = $title;
            }
        }

        wp_reset_postdata();

        return array_values( array_unique( $titles ) );
    }

    private function get_public_post_types() {
        $post_types = get_post_types( array( 'public' => true ), 'names' );

        return array_values( array_diff( $post_types, array( 'attachment' ) ) );
    }

    private function get_site_label() {
        $site_name = sanitize_text_field( get_bloginfo( 'name' ) );

        return '' !== $site_name ? $site_name : __( 'this website', 'koshvayra' );
    }

    private function get_adaptive_welcome_message() {
        return sprintf(
            /* translators: %s: Site name. */
            __( 'Hello! I can help you explore %s using the public information on this website.', 'koshvayra' ),
            $this->get_site_label()
        );
    }

    private function get_quick_actions( $appearance ) {
        $saved = $this->split_saved_lines( $appearance['quick_actions'] );

        if ( ! empty( $saved ) ) {
            return $saved;
        }

        $actions = array(
            /* translators: %s: Site name/label */
            sprintf( __( 'Explore %s', 'koshvayra' ), $this->get_site_label() ),
            __( 'Show contact options', 'koshvayra' ),
        );

        foreach ( array_slice( $this->get_featured_titles(), 0, 2 ) as $title ) {
            /* translators: %s: Page/post title */
            $actions[] = sprintf( __( 'Ask about %s', 'koshvayra' ), $title );
        }

        return $actions;
    }

    private function get_help_topics( $appearance ) {
        $saved = $this->split_saved_lines( $appearance['help_topics'] );

        if ( ! empty( $saved ) ) {
            return $saved;
        }

        $site_label = $this->get_site_label();
        $topics     = array(
            /* translators: %s: Site name */
            sprintf( __( 'What does %s offer?', 'koshvayra' ), $site_label ),
            /* translators: %s: Site name */
            sprintf( __( 'How can I contact %s?', 'koshvayra' ), $site_label ),
            __( 'Can you summarize this website?', 'koshvayra' ),
        );

        foreach ( array_slice( $this->get_featured_titles(), 0, 3 ) as $title ) {
            /* translators: %s: Page/post title */
            $topics[] = sprintf( __( 'Tell me about %s', 'koshvayra' ), $title );
        }

        return $topics;
    }

    private function get_composer_actions( $appearance ) {
        $saved = $this->split_saved_lines( $appearance['composer_actions'] );

        if ( ! empty( $saved ) ) {
            return $saved;
        }

        return array(
            __( 'Summarize this page', 'koshvayra' ),
            __( 'Show contact options', 'koshvayra' ),
            __( 'Explain the main offerings', 'koshvayra' ),
            __( 'Share the latest updates', 'koshvayra' ),
        );
    }

    private function sanitize_text_list( $items ) {
        if ( ! is_array( $items ) ) {
            return array();
        }

        $clean = array();

        foreach ( $items as $item ) {
            if ( ! is_scalar( $item ) ) {
                continue;
            }

            $text = sanitize_text_field( (string) $item );

            if ( '' !== $text ) {
                $clean[] = $text;
            }
        }

        return array_values( array_unique( $clean ) );
    }

    private function get_widget_style( $appearance ) {
        $styles = array(
            '--koshvayra-header-bg:' . $appearance['header_background'],
            '--koshvayra-header-text:' . $appearance['header_text'],
            '--koshvayra-widget-bg:' . $appearance['widget_background'],
            '--koshvayra-border:' . $appearance['border_color'],
            '--koshvayra-bot-bg:' . $appearance['bot_bubble'],
            '--koshvayra-bot-text:' . $appearance['bot_text'],
            '--koshvayra-user-bg:' . $appearance['user_bubble'],
            '--koshvayra-user-text:' . $appearance['user_text'],
            '--koshvayra-input-bg:' . $appearance['input_background'],
            '--koshvayra-button-bg:' . $appearance['button_background'],
            '--koshvayra-button-text:' . $appearance['button_text'],
            '--koshvayra-width:' . absint( $appearance['widget_width'] ) . 'px',
            '--koshvayra-radius:' . absint( $appearance['border_radius'] ) . 'px',
            '--koshvayra-help-bg:' . $appearance['bot_bubble'],
        );

        return implode( ';', $styles );
    }

    private function render_avatar_content( $avatar_url, $fallback_label ) {
        if ( ! empty( $avatar_url ) ) {
            echo '<img src="' . esc_url( $avatar_url ) . '" alt="" />';
            return;
        }

        echo esc_html( $fallback_label );
    }

    /**
     * Render the chat widget HTML in the footer.
     */
    public function render_chat_widget() {
        $appearance     = Koshvayra_Settings::get_appearance();
        $position_class = 'left' === $appearance['widget_position'] ? ' is-left' : ' is-right';
        $widget_style   = $this->get_widget_style( $appearance );
        $bot_avatar_url = esc_url_raw( $appearance['bot_avatar_url'] );
        $assistant_name = '' !== $appearance['assistant_name'] ? $appearance['assistant_name'] : 'Koshvayra';
        $assistant_status = '' !== $appearance['assistant_status'] ? $appearance['assistant_status'] : __( 'Online now', 'koshvayra' );

        ?>
        <div id="koshvayra-chat-widget" class="koshvayra-chat-widget<?php echo esc_attr( $position_class ); ?>" style="<?php echo esc_attr( $widget_style ); ?>">
            <section id="koshvayra-chat-panel" class="koshvayra-chat-panel" aria-hidden="true">
                <header class="koshvayra-chat-header">
                    <div class="koshvayra-chat-profile">
                        <span class="koshvayra-chat-avatar bot is-header" aria-hidden="true">
                            <?php $this->render_avatar_content( $bot_avatar_url, 'K' ); ?>
                            <span class="koshvayra-chat-status-dot"></span>
                        </span>
                        <span class="koshvayra-chat-profile-text">
                            <span class="koshvayra-chat-title"><?php echo esc_html( $assistant_name ); ?></span>
                            <span class="koshvayra-chat-status"><?php echo esc_html( $assistant_status ); ?></span>
                        </span>
                    </div>
                    <div class="koshvayra-chat-actions">
                        <button id="koshvayra-chat-menu-toggle" type="button" class="koshvayra-icon-button" aria-label="<?php echo esc_attr__( 'Menu', 'koshvayra' ); ?>" aria-controls="koshvayra-chat-menu" aria-expanded="false">
                            <span aria-hidden="true">&bull;&bull;&bull;</span>
                        </button>
                        <button id="koshvayra-chat-close" type="button" class="koshvayra-icon-button" aria-label="<?php echo esc_attr__( 'Close chat', 'koshvayra' ); ?>">
                            <span aria-hidden="true">&times;</span>
                        </button>
                    </div>
                </header>
                <div id="koshvayra-chat-menu" class="koshvayra-action-menu" hidden>
                    <button type="button" class="koshvayra-action-item" data-action="open-help"><?php echo esc_html__( 'Open Help', 'koshvayra' ); ?></button>
                    <button type="button" class="koshvayra-action-item" data-action="clear-chat"><?php echo esc_html__( 'Clear Conversation', 'koshvayra' ); ?></button>
                    <button type="button" class="koshvayra-action-item" data-action="close-chat"><?php echo esc_html__( 'Close Chat', 'koshvayra' ); ?></button>
                </div>

                <div class="koshvayra-chat-search-wrap">
                    <input type="text" id="koshvayra-chat-search" class="koshvayra-chat-search" placeholder="<?php echo esc_attr__( 'Search for help topics...', 'koshvayra' ); ?>" aria-label="<?php echo esc_attr__( 'Search help topics', 'koshvayra' ); ?>" />
                </div>

                <nav class="koshvayra-chat-tabs" aria-label="<?php echo esc_attr__( 'Assistant sections', 'koshvayra' ); ?>">
                    <button type="button" class="koshvayra-tab is-active" data-tab="chat" aria-selected="true"><?php echo esc_html__( 'Chat', 'koshvayra' ); ?></button>
                    <button type="button" class="koshvayra-tab" data-tab="help" aria-selected="false"><?php echo esc_html__( 'Help', 'koshvayra' ); ?></button>
                </nav>

                <div class="koshvayra-chat-content">
                    <div class="koshvayra-chat-view is-active" data-view="chat">
                        <div class="koshvayra-chat-day"><?php echo esc_html__( 'Today', 'koshvayra' ); ?></div>
                        <div class="koshvayra-chat-messages" id="koshvayra-chat-messages" aria-live="polite"></div>
                    </div>
                    <div class="koshvayra-chat-view" data-view="help">
                        <div class="koshvayra-help-list" id="koshvayra-help-list"></div>
                    </div>
                </div>

                <footer class="koshvayra-chat-footer-wrap">
                    <div class="koshvayra-quick-actions" id="koshvayra-quick-actions"></div>
                    <div id="koshvayra-attach-panel" class="koshvayra-attach-panel" hidden>
                        <div class="koshvayra-attach-title"><?php echo esc_html__( 'Message Shortcuts', 'koshvayra' ); ?></div>
                        <div class="koshvayra-attach-actions" id="koshvayra-attach-actions"></div>
                    </div>
                    <div class="koshvayra-chat-input-area">
                        <button id="koshvayra-chat-attach" type="button" aria-label="<?php echo esc_attr__( 'Add message option', 'koshvayra' ); ?>" aria-controls="koshvayra-attach-panel" aria-expanded="false">+</button>
                        <textarea id="koshvayra-chat-input" rows="1" maxlength="1000" placeholder="<?php echo esc_attr__( 'Type a message...', 'koshvayra' ); ?>" aria-label="<?php echo esc_attr__( 'Type a message', 'koshvayra' ); ?>" autocomplete="off"></textarea>
                        <button id="koshvayra-chat-send" type="button" aria-label="<?php echo esc_attr__( 'Send message', 'koshvayra' ); ?>">&rarr;</button>
                    </div>
                    <?php if ( ! empty( $appearance['powered_by_enabled'] ) ) : ?>
                        <div class="koshvayra-chat-footer">
                            <?php if ( ! empty( $appearance['powered_by_url'] ) ) : ?>
                                <a href="<?php echo esc_url( $appearance['powered_by_url'] ); ?>" target="_blank" rel="noopener noreferrer"><?php echo esc_html( $appearance['powered_by_text'] ); ?></a>
                            <?php else : ?>
                                <span><?php echo esc_html( $appearance['powered_by_text'] ); ?></span>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </footer>
            </section>

            <button id="koshvayra-chat-launcher" class="koshvayra-chat-launcher" type="button" aria-controls="koshvayra-chat-panel" aria-expanded="false" aria-label="<?php echo esc_attr__( 'Open chat assistant', 'koshvayra' ); ?>">
                <span class="koshvayra-icon-chat" aria-hidden="true">&#128172;</span>
                <span class="koshvayra-icon-close" aria-hidden="true">&times;</span>
            </button>
        </div>
        <?php
    }
}
