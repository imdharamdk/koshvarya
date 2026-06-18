<?php
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class Koshvayra_Reflection_Agent {

    private $provider_manager = null;

    public function __construct() {
        $this->provider_manager = Koshvayra_AI_Provider_Manager::instance();
    }

    public function reflect_on_response( $user_question, $generated_response, $context_chunks = array() ) {
        $reflection_prompt = $this->build_reflection_prompt( $user_question, $generated_response, $context_chunks );

        $api_key = Koshvayra_Settings::get_api_key();

        if ( '' === $api_key ) {
            return array(
                'score'         => 0,
                'issues'        => array(),
                'suggestions'   => array(),
                'confidence'    => 'unknown',
                'reflection'    => '',
            );
        }

        $provider = $this->provider_manager->get_active_provider();

        if ( ! $provider ) {
            return array(
                'score'         => 0,
                'issues'        => array(),
                'suggestions'   => array(),
                'confidence'    => 'unknown',
                'reflection'    => '',
            );
        }

        $provider->set_api_key( $api_key );

        $messages = array(
            array(
                'role'    => 'system',
                'content' => 'You are a critical AI response reviewer. Evaluate the assistant\'s response for quality, accuracy, and helpfulness. Return a JSON object with: score (0-10), issues (array of problems), suggestions (array of improvements), confidence (high/medium/low), and reflection (brief explanation).',
            ),
            array(
                'role'    => 'user',
                'content' => $reflection_prompt,
            ),
        );

        $body = $provider->build_chat_payload( $messages, null, false );

        $args = array(
            'body'        => wp_json_encode( $body ),
            'headers'     => $provider->get_headers(),
            'timeout'     => 30,
        );

        $response = wp_remote_post( $provider->get_endpoint(), $args );

        if ( is_wp_error( $response ) ) {
            return array(
                'score'         => 0,
                'issues'        => array(),
                'suggestions'   => array(),
                'confidence'    => 'unknown',
                'reflection'    => 'Reflection failed: ' . $response->get_error_message(),
            );
        }

        $data = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( ! is_array( $data ) ) {
            return array(
                'score'         => 0,
                'issues'        => array(),
                'suggestions'   => array(),
                'confidence'    => 'unknown',
                'reflection'    => 'Failed to parse reflection response.',
            );
        }

        return $this->parse_reflection_response( $data, $user_question, $generated_response );
    }

    private function build_reflection_prompt( $question, $response, $chunks ) {
        $prompt  = "Evaluate this AI response:\n\n";
        $prompt .= "User Question: {$question}\n\n";
        $prompt .= "AI Response: {$response}\n\n";

        if ( ! empty( $chunks ) && is_array( $chunks ) ) {
            $prompt .= "Context used:\n";
            foreach ( array_slice( $chunks, 0, 5 ) as $chunk ) {
                $title = isset( $chunk['title'] ) ? $chunk['title'] : 'Unknown';
                $text  = isset( $chunk['text'] ) ? $this->limit_text( $chunk['text'], 200 ) : '';
                $prompt .= "- {$title}: {$text}\n";
            }
            $prompt .= "\n";
        }

        $prompt .= "Rate the response (0-10) and identify any issues. Consider:\n";
        $prompt .= "1. Does it answer the user's question?\n";
        $prompt .= "2. Is it based on the provided context?\n";
        $prompt .= "3. Is it accurate and helpful?\n";
        $prompt .= "4. Does it avoid hallucinations?\n\n";
        $prompt .= "Return your analysis as JSON.";

        return $prompt;
    }

    private function parse_reflection_response( $data, $question, $response ) {
        $content = '';

        if ( isset( $data['choices'][0]['message']['content'] ) ) {
            $content = $data['choices'][0]['message']['content'];
        }

        $content = trim( $content );

        $json_match = array();
        if ( preg_match( '/\{.*\}/s', $content, $json_match ) ) {
            $parsed = json_decode( $json_match[0], true );

            if ( is_array( $parsed ) ) {
                return array(
                    'score'       => isset( $parsed['score'] ) ? (int) $parsed['score'] : 0,
                    'issues'      => isset( $parsed['issues'] ) && is_array( $parsed['issues'] ) ? $parsed['issues'] : array(),
                    'suggestions' => isset( $parsed['suggestions'] ) && is_array( $parsed['suggestions'] ) ? $parsed['suggestions'] : array(),
                    'confidence'  => isset( $parsed['confidence'] ) ? sanitize_text_field( $parsed['confidence'] ) : 'medium',
                    'reflection'  => isset( $parsed['reflection'] ) ? sanitize_text_field( $parsed['reflection'] ) : '',
                );
            }
        }

        return array(
            'score'       => 0,
            'issues'      => $this->extract_issues_from_text( $content ),
            'suggestions' => array(),
            'confidence'  => 'low',
            'reflection'  => $content,
        );
    }

    private function extract_issues_from_text( $text ) {
        $issues = array();

        $negative_patterns = array(
            'inaccurate',
            'wrong',
            'incorrect',
            'missing',
            'unclear',
            'incomplete',
            'hallucination',
            'irrelevant',
        );

        $text_lower = strtolower( $text );

        foreach ( $negative_patterns as $pattern ) {
            if ( false !== strpos( $text_lower, $pattern ) ) {
                $issues[] = 'Possible issue detected: ' . $pattern;
            }
        }

        return $issues;
    }

    public function should_regenerate( $reflection_result ) {
        $score = isset( $reflection_result['score'] ) ? (int) $reflection_result['score'] : 0;

        if ( $score < 4 ) {
            return true;
        }

        $issues = isset( $reflection_result['issues'] ) ? $reflection_result['issues'] : array();

        if ( count( $issues ) > 3 ) {
            return true;
        }

        return false;
    }

    public function improve_response( $question, $original_response, $reflection_result ) {
        $improve_prompt = $this->build_improvement_prompt( $question, $original_response, $reflection_result );

        $api_key = Koshvayra_Settings::get_api_key();

        if ( '' === $api_key ) {
            return $original_response;
        }

        $provider = $this->provider_manager->get_active_provider();

        if ( ! $provider ) {
            return $original_response;
        }

        $provider->set_api_key( $api_key );

        $messages = array(
            array(
                'role'    => 'system',
                'content' => 'You are an AI response improver. Rewrite the response addressing the issues raised. Keep the same tone and length unless specified otherwise. Return only the improved response.',
            ),
            array(
                'role'    => 'user',
                'content' => $improve_prompt,
            ),
        );

        $body = $provider->build_chat_payload( $messages, null, false );

        $args = array(
            'body'        => wp_json_encode( $body ),
            'headers'     => $provider->get_headers(),
            'timeout'     => 30,
        );

        $response = wp_remote_post( $provider->get_endpoint(), $args );

        if ( is_wp_error( $response ) ) {
            return $original_response;
        }

        $data = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( ! is_array( $data ) || ! isset( $data['choices'][0]['message']['content'] ) ) {
            return $original_response;
        }

        return trim( $data['choices'][0]['message']['content'] );
    }

    private function build_improvement_prompt( $question, $response, $reflection ) {
        $prompt  = "Original Question: {$question}\n\n";
        $prompt .= "Original Response: {$response}\n\n";
        $prompt .= "Issues identified:\n";

        $issues = isset( $reflection['issues'] ) ? $reflection['issues'] : array();
        foreach ( $issues as $issue ) {
            $prompt .= "- {$issue}\n";
        }

        $prompt .= "\nSuggestions:\n";
        $suggestions = isset( $reflection['suggestions'] ) ? $reflection['suggestions'] : array();
        foreach ( $suggestions as $suggestion ) {
            $prompt .= "- {$suggestion}\n";
        }

        $prompt .= "\nPlease provide an improved response.";

        return $prompt;
    }

    private function limit_text( $text, $limit ) {
        $text = is_scalar( $text ) ? (string) $text : '';
        $text = wp_strip_all_tags( $text );

        if ( strlen( $text ) <= $limit ) {
            return $text;
        }

        return rtrim( substr( $text, 0, max( 0, $limit - 3 ) ) ) . '...';
    }
}