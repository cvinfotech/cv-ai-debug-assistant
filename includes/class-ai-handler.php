<?php
if ( ! defined( 'ABSPATH' ) ) exit;

add_action( 'wp_ajax_cv_explain_error', 'cv_aid_explain_error' );

/**
 * Builds a safe, non-secret summary of the site environment to give the AI
 * better context. Deliberately excludes anything that could leak sensitive
 * data to a third-party API: no file paths, no DB credentials, no keys,
 * no usernames, no plugin/theme slugs+versions (fingerprinting risk).
 */
function cv_aid_get_safe_environment_context() {
    $wp_version   = get_bloginfo( 'version' );
    $php_version  = PHP_VERSION;
    $theme_name   = wp_get_theme()->get( 'Name' );
    $active_count = count( get_option( 'active_plugins', array() ) );

    return sprintf(
        'Site environment: WordPress %s, PHP %s, Active theme: %s, %d active plugins.',
        $wp_version,
        $php_version,
        $theme_name ? $theme_name : 'Unknown',
        $active_count
    );
}

function cv_aid_explain_error() {
    ob_start(); // Prevent warnings from breaking JSON

    check_ajax_referer( 'cv_ai_debug_nonce', 'nonce' );
    if ( ! current_user_can( 'manage_options' ) ) wp_send_json_error( 'Unauthorized' );

    $error_message = isset( $_POST['error_msg'] ) ? sanitize_text_field( $_POST['error_msg'] ) : '';
    $api_key       = get_option( 'cv_aid_openai_key' );

    if ( empty( $api_key ) ) {
        ob_clean();
        wp_send_json_error( 'Please save your OpenAI API Key first.' );
    }

    $env_context = cv_aid_get_safe_environment_context();

    $system_prompt = 'You are a WordPress expert debugging assistant. ' . $env_context . ' '
        . 'Explain the following error and provide a specific, actionable fix in 2-3 sentences. '
        . 'Only mention the WordPress/PHP version or theme above if it is directly relevant to the cause or fix '
        . '(e.g. a deprecated function, a version-specific bug, or a theme/plugin conflict). '
        . 'Do not ask the user for file paths, credentials, or any other sensitive information.';

    $response = wp_remote_post( 'https://api.openai.com/v1/chat/completions', array(
        'headers' => array(
            'Authorization' => 'Bearer ' . $api_key,
            'Content-Type'  => 'application/json'
        ),
        'body' => json_encode( array(
            'model'    => 'gpt-3.5-turbo',
            'messages' => array(
                array( 'role' => 'system', 'content' => $system_prompt ),
                array( 'role' => 'user', 'content' => $error_message )
            )
        ) ),
        'timeout' => 30
    ) );

    if ( is_wp_error( $response ) ) {
        ob_clean();
        wp_send_json_error( $response->get_error_message() );
    }

    $body = json_decode( wp_remote_retrieve_body( $response ), true );
    ob_clean(); // Clear everything before sending JSON

    if ( isset( $body['choices'][0]['message']['content'] ) ) {
        wp_send_json_success( $body['choices'][0]['message']['content'] );
    } else {
        $msg = isset( $body['error']['message'] ) ? $body['error']['message'] : 'AI Error';
        wp_send_json_error( $msg );
    }
}
