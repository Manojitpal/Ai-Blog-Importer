<?php
/**
 * Plugin Name: AI Blog Importer
 * Description: Generates a blog post (title, body, and tags) from a topic using Google Gemini, OpenAI (ChatGPT), or Anthropic (Claude) and saves it as a draft or published post.
 * Version: 1.0.0
 * Author: Manojit Paul
 * License: GPL v2 or later
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit; // Exit if accessed directly.
}

class AI_Blog_Importer {

    private const OPTION_PROVIDER = 'aibi_ai_provider';
    private const OPTION_API_KEY  = 'aibi_ai_api_key';

    public function __construct() {
        add_action( 'admin_menu', array( $this, 'register_admin_page' ) );
        add_action( 'admin_init', array( $this, 'handle_form_submissions' ) );
    }

    /**
     * Supported AI providers and their default models.
     */
    private function get_providers() {
        return array(
            'gemini' => array(
                'label' => 'Google Gemini',
                'model' => 'gemini-3.5-flash-lite',
            ),
            'openai' => array(
                'label' => 'OpenAI (ChatGPT)',
                'model' => 'gpt-4o-mini',
            ),
            'claude' => array(
                'label' => 'Anthropic (Claude)',
                'model' => 'claude-3-5-haiku-latest',
            ),
        );
    }

    /**
     * Register the single top-level admin page.
     */
    public function register_admin_page() {
        add_menu_page(
            'AI Blog Importer',
            'AI Blog Importer',
            'publish_posts',
            'ai-blog-importer',
            array( $this, 'render_admin_page' ),
            'dashicons-edit-page',
            25
        );
    }

    /**
     * Handle API settings saving and blog post generation requests.
     */
    public function handle_form_submissions() {
        if ( ! is_admin() || ! current_user_can( 'publish_posts' ) ) {
            return;
        }

        // 1. Save API Settings
        if ( isset( $_POST['aibi_save_settings'] ) ) {
            check_admin_referer( 'aibi_save_settings_action', 'aibi_save_settings_nonce' );

            $providers = $this->get_providers();
            $provider  = isset( $_POST['aibi_provider'] ) ? sanitize_key( wp_unslash( $_POST['aibi_provider'] ) ) : 'gemini';
            if ( ! array_key_exists( $provider, $providers ) ) {
                $provider = 'gemini';
            }

            $api_key = isset( $_POST['aibi_api_key'] ) ? sanitize_text_field( wp_unslash( $_POST['aibi_api_key'] ) ) : '';

            update_option( self::OPTION_PROVIDER, $provider );
            update_option( self::OPTION_API_KEY, $api_key );

            add_settings_error(
                'aibi_messages',
                'aibi_settings_saved',
                'API settings saved successfully.',
                'updated'
            );
        }

        // 2. Generate & Create Post
        if ( isset( $_POST['aibi_generate_post'] ) ) {
            check_admin_referer( 'aibi_generate_action', 'aibi_generate_nonce' );

            $topic   = isset( $_POST['aibi_topic'] ) ? sanitize_text_field( wp_unslash( $_POST['aibi_topic'] ) ) : '';
            $status  = isset( $_POST['aibi_status'] ) && 'publish' === $_POST['aibi_status'] ? 'publish' : 'draft';
            $api_key = get_option( self::OPTION_API_KEY, '' );

            // Fallback to v1.0 option if upgraded
            if ( empty( $api_key ) ) {
                $api_key = get_option( 'aibi_gemini_api_key', '' );
            }

            if ( empty( $api_key ) ) {
                add_settings_error( 'aibi_messages', 'aibi_no_key', 'Please save your AI API key first.', 'error' );
                return;
            }

            if ( empty( $topic ) ) {
                add_settings_error( 'aibi_messages', 'aibi_no_topic', 'Please enter a blog topic.', 'error' );
                return;
            }

            $provider  = get_option( self::OPTION_PROVIDER, 'gemini' );
            $generated = $this->generate_post_with_ai( $topic, $provider, $api_key );

            if ( is_wp_error( $generated ) ) {
                add_settings_error( 'aibi_messages', 'aibi_api_error', $generated->get_error_message(), 'error' );
                return;
            }

            $post_id = wp_insert_post(
                array(
                    'post_title'   => sanitize_text_field( $generated['title'] ),
                    'post_content' => wp_kses_post( $generated['content'] ),
                    'post_status'  => $status,
                    'post_type'    => 'post',
                    'post_author'  => get_current_user_id(),
                    'tags_input'   => array_map( 'sanitize_text_field', $generated['tags'] ),
                ),
                true
            );

            if ( is_wp_error( $post_id ) ) {
                add_settings_error( 'aibi_messages', 'aibi_insert_error', $post_id->get_error_message(), 'error' );
                return;
            }

            $edit_link = get_edit_post_link( $post_id );
            $view_link = get_permalink( $post_id );
            $message   = sprintf(
                'Post created (%s): <strong>%s</strong> — <a href="%s">Edit Post</a> | <a href="%s" target="_blank">View Post</a>',
                esc_html( ucfirst( $status ) ),
                esc_html( $generated['title'] ),
                esc_url( $edit_link ),
                esc_url( $view_link )
            );

            add_settings_error( 'aibi_messages', 'aibi_post_created', $message, 'updated' );
        }
    }

    /**
     * Route the request to the selected AI provider and return structured post data.
     */
    private function generate_post_with_ai( $topic, $provider, $api_key ) {
        $providers = $this->get_providers();
        if ( ! isset( $providers[ $provider ] ) ) {
            $provider = 'gemini';
        }

        $model = $providers[ $provider ]['model'];

        $system_instruction = 'You are an expert blog writer and SEO editor. '
            . 'Write clear, engaging, well-structured blog posts formatted in clean HTML '
            . '(using <h2>, <h3>, <p>, <ul>, <li>, and <strong> tags — do NOT include <h1> or <html>/<body> wrappers). '
            . 'You MUST return ONLY a valid JSON object with exactly three keys: '
            . '"title" (string), "content" (HTML string), and "tags" (array of 3 to 5 short strings). '
            . 'Do not include markdown code fences or any extra text outside the JSON.';

        $user_prompt = sprintf(
            'Write a comprehensive, original blog post about the following topic: "%s". '
            . 'Include an engaging title, 400–600 words of structured HTML body content with subheadings, '
            . 'and 3 to 5 concise, relevant WordPress tags.',
            $topic
        );

        if ( 'gemini' === $provider ) {
            $raw_text = $this->call_gemini_api( $model, $api_key, $system_instruction, $user_prompt );
        } elseif ( 'claude' === $provider ) {
            $raw_text = $this->call_claude_api( $model, $api_key, $system_instruction, $user_prompt );
        } else {
            $raw_text = $this->call_openai_api( $model, $api_key, $system_instruction, $user_prompt );
        }

        if ( is_wp_error( $raw_text ) ) {
            return $raw_text;
        }

        // Clean possible markdown fences (```json ... ```)
        $cleaned = trim( $raw_text );
        $cleaned = preg_replace( '/^```(?:json)?\s*/i', '', $cleaned );
        $cleaned = preg_replace( '/\s*```$/', '', $cleaned );

        $parsed = json_decode( $cleaned, true );

        if ( ! is_array( $parsed ) || empty( $parsed['title'] ) || empty( $parsed['content'] ) ) {
            return new WP_Error( 'invalid_json', 'The AI response could not be parsed into a valid blog post. Please try again.' );
        }

        $parsed['tags'] = isset( $parsed['tags'] ) && is_array( $parsed['tags'] ) ? $parsed['tags'] : array();

        return $parsed;
    }

    /**
     * Call Google Gemini REST API.
     */
    private function call_gemini_api( $model, $api_key, $system_instruction, $user_prompt ) {
        $endpoint = sprintf(
            'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent',
            rawurlencode( $model )
        );

        $payload = array(
            'system_instruction' => array(
                'parts' => array( array( 'text' => $system_instruction ) ),
            ),
            'contents'           => array(
                array(
                    'role'  => 'user',
                    'parts' => array( array( 'text' => $user_prompt ) ),
                ),
            ),
            'generationConfig'   => array(
                'temperature'      => 0.7,
                'responseMimeType' => 'application/json',
            ),
        );

        $response = wp_remote_post(
            $endpoint,
            array(
                'timeout' => 45,
                'headers' => array(
                    'Content-Type'   => 'application/json',
                    'x-goog-api-key' => $api_key,
                ),
                'body'    => wp_json_encode( $payload ),
            )
        );

        if ( is_wp_error( $response ) ) {
            return new WP_Error( 'api_request_failed', 'HTTP request failed: ' . $response->get_error_message() );
        }

        $status_code = wp_remote_retrieve_response_code( $response );
        $body        = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( 200 !== $status_code ) {
            $err_msg = $body['error']['message'] ?? 'Unexpected API error (HTTP ' . $status_code . ').';
            return new WP_Error( 'api_error', 'Gemini API Error: ' . $err_msg );
        }

        return $body['candidates'][0]['content']['parts'][0]['text'] ?? '';
    }

    /**
     * Call OpenAI Chat Completions API.
     */
    private function call_openai_api( $model, $api_key, $system_instruction, $user_prompt ) {
        $payload = array(
            'model'           => $model,
            'temperature'     => 0.7,
            'response_format' => array( 'type' => 'json_object' ),
            'messages'        => array(
                array( 'role' => 'system', 'content' => $system_instruction ),
                array( 'role' => 'user', 'content' => $user_prompt ),
            ),
        );

        $response = wp_remote_post(
            'https://api.openai.com/v1/chat/completions',
            array(
                'timeout' => 45,
                'headers' => array(
                    'Content-Type'  => 'application/json',
                    'Authorization' => 'Bearer ' . $api_key,
                ),
                'body'    => wp_json_encode( $payload ),
            )
        );

        if ( is_wp_error( $response ) ) {
            return new WP_Error( 'api_request_failed', 'HTTP request failed: ' . $response->get_error_message() );
        }

        $status_code = wp_remote_retrieve_response_code( $response );
        $body        = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( 200 !== $status_code ) {
            $err_msg = $body['error']['message'] ?? 'Unexpected API error (HTTP ' . $status_code . ').';
            return new WP_Error( 'api_error', 'OpenAI API Error: ' . $err_msg );
        }

        return $body['choices'][0]['message']['content'] ?? '';
    }

    /**
     * Call Anthropic Claude Messages API.
     */
    private function call_claude_api( $model, $api_key, $system_instruction, $user_prompt ) {
        $payload = array(
            'model'      => $model,
            'max_tokens' => 2048,
            'system'     => $system_instruction,
            'messages'   => array(
                array(
                    'role'    => 'user',
                    'content' => $user_prompt,
                ),
            ),
        );

        $response = wp_remote_post(
            'https://api.anthropic.com/v1/messages',
            array(
                'timeout' => 45,
                'headers' => array(
                    'Content-Type'      => 'application/json',
                    'x-api-key'         => $api_key,
                    'anthropic-version' => '2023-06-01',
                ),
                'body'    => wp_json_encode( $payload ),
            )
        );

        if ( is_wp_error( $response ) ) {
            return new WP_Error( 'api_request_failed', 'HTTP request failed: ' . $response->get_error_message() );
        }

        $status_code = wp_remote_retrieve_response_code( $response );
        $body        = json_decode( wp_remote_retrieve_body( $response ), true );

        if ( 200 !== $status_code ) {
            $err_msg = $body['error']['message'] ?? 'Unexpected API error (HTTP ' . $status_code . ').';
            return new WP_Error( 'api_error', 'Claude API Error: ' . $err_msg );
        }

        return $body['content'][0]['text'] ?? '';
    }

    /**
     * Render the plugin admin page HTML.
     */
    public function render_admin_page() {
        $providers      = $this->get_providers();
        $saved_provider = get_option( self::OPTION_PROVIDER, 'gemini' );
        if ( ! array_key_exists( $saved_provider, $providers ) ) {
            $saved_provider = 'gemini';
        }
        $saved_key = get_option( self::OPTION_API_KEY, get_option( 'aibi_gemini_api_key', '' ) );
        ?>
        <div class="wrap">
            <h1>AI Blog Importer</h1>
            <?php settings_errors( 'aibi_messages' ); ?>

            <!-- API Configuration -->
            <div class="card" style="max-width: 680px; padding: 16px; margin-bottom: 20px;">
                <h2>1. API Configuration</h2>
                <form method="post">
                    <?php wp_nonce_field( 'aibi_save_settings_action', 'aibi_save_settings_nonce' ); ?>
                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row"><label for="aibi_provider">AI Provider</label></th>
                            <td>
                                <select id="aibi_provider" name="aibi_provider">
                                    <?php foreach ( $providers as $key => $info ) : ?>
                                        <option value="<?php echo esc_attr( $key ); ?>" <?php selected( $saved_provider, $key ); ?>>
                                            <?php echo esc_html( $info['label'] ); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="aibi_api_key">AI API Key</label></th>
                            <td>
                                <input type="password" id="aibi_api_key" name="aibi_api_key"
                                       value="<?php echo esc_attr( $saved_key ); ?>"
                                       class="regular-text" placeholder="Paste your API key here..." required />
                                <p class="description">Supports Google Gemini, OpenAI (ChatGPT), and Anthropic (Claude) API keys.</p>
                            </td>
                        </tr>
                    </table>
                    <?php submit_button( 'Save API Settings', 'secondary', 'aibi_save_settings', false ); ?>
                </form>
            </div>

            <!-- Blog Generator Form -->
            <div class="card" style="max-width: 680px; padding: 16px;">
                <h2>2. Generate &amp; Import Blog Post</h2>
                <form method="post">
                    <?php wp_nonce_field( 'aibi_generate_action', 'aibi_generate_nonce' ); ?>
                    <table class="form-table" role="presentation">
                        <tr>
                            <th scope="row"><label for="aibi_topic">Blog Topic</label></th>
                            <td>
                                <input type="text" id="aibi_topic" name="aibi_topic"
                                       class="large-text"
                                       placeholder="e.g., How Edge Computing Improves Website Speed" required />
                            </td>
                        </tr>
                        <tr>
                            <th scope="row"><label for="aibi_status">Post Status</label></th>
                            <td>
                                <select id="aibi_status" name="aibi_status">
                                    <option value="draft">Save as Draft</option>
                                    <option value="publish">Publish Immediately</option>
                                </select>
                            </td>
                        </tr>
                    </table>
                    <?php submit_button( 'Generate & Save Post', 'primary', 'aibi_generate_post' ); ?>
                </form>
            </div>
        </div>
        <?php
    }
}

new AI_Blog_Importer();
