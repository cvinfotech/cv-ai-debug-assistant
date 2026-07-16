<?php
/**
 * Admin Menu and Dashboard for CV AI Debug Assistant
 * Includes Rescue Password and Emergency Access Logic
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// Add the menu item to WordPress Dashboard
add_action( 'admin_menu', 'cv_aid_register_menu' );

function cv_aid_register_menu() {
    add_menu_page(
        'CV AI Debug',
        'CV AI Debug',
        'manage_options',
        'cv-ai-debug',
        'cv_aid_render_dashboard',
        'dashicons-hammer',
        '99'
    );
}

/**
 * Non-secret environment report used by the "Copy System Environment"
 * button - handy for pasting straight into an agency support ticket.
 * Deliberately excludes file paths, DB credentials, keys, and usernames.
 */
function cv_aid_get_environment_report() {
    global $wpdb;

    $lines = array(
        'WordPress Version: ' . get_bloginfo( 'version' ),
        'PHP Version: '       . PHP_VERSION,
        'MySQL Version: '     . ( method_exists( $wpdb, 'db_version' ) ? $wpdb->db_version() : 'Unknown' ),
        'Active Theme: '      . wp_get_theme()->get( 'Name' ),
        'Active Plugins: '    . count( get_option( 'active_plugins', array() ) ),
        'PHP Memory Limit: '  . ini_get( 'memory_limit' ),
        'PHP Max Execution Time: ' . ini_get( 'max_execution_time' ) . 's',
        'WP_DEBUG: '          . ( defined( 'WP_DEBUG' ) && WP_DEBUG ? 'Enabled' : 'Disabled' ),
        'Site URL: '          . site_url(),
    );

    return implode( "\n", $lines );
}

/**
 * Strips the timestamp and normalizes the line number in a log entry so
 * that the same warning firing repeatedly (with only the timestamp and/or
 * triggering line number changing) groups together as one entry.
 */
function cv_aid_normalize_log_line( $line ) {
    $normalized = preg_replace( '/^\[[^\]]+\]\s*/', '', $line );
    $normalized = preg_replace( '/on line \d+/i', 'on line N', $normalized );
    return trim( $normalized );
}

/**
 * Groups raw log lines by their normalized form and returns them
 * newest-occurrence-first, each with an occurrence count.
 *
 * @param array $logs Raw log lines (oldest first, as returned by the reader).
 * @return array List of ['line' => string, 'count' => int]
 */
function cv_aid_group_log_lines( $logs ) {
    $groups = array();
    $index  = 0;

    foreach ( $logs as $log ) {
        if ( empty( trim( $log ) ) ) continue;

        $key = cv_aid_normalize_log_line( $log );

        if ( ! isset( $groups[ $key ] ) ) {
            $groups[ $key ] = array( 'line' => $log, 'count' => 0, 'order' => $index );
        }

        $groups[ $key ]['count']++;
        $groups[ $key ]['line']  = $log; // Keep the most recent raw occurrence for display.
        $groups[ $key ]['order'] = $index;
        $index++;
    }

    usort( $groups, function( $a, $b ) {
        return $b['order'] - $a['order'];
    } );

    return $groups;
}

/**
 * Render the main dashboard
 */
function cv_aid_render_dashboard() {
    $log_path = CV_AID_Log_Reader::get_log_path();

    // --- 1. HANDLE FORM ACTIONS ---

    // Action: Save Settings (API Key and Rescue Password)
    if ( isset( $_POST['cv_aid_save_settings'] ) ) {
        if ( check_admin_referer( 'cv_aid_action', 'cv_aid_nonce' ) ) {
            // Save OpenAI Key
            $api_key = sanitize_text_field( $_POST['openai_key'] );
            update_option( 'cv_aid_openai_key', $api_key );

            // Save Rescue Password - only if the admin actually typed a new
            // one. The field is never pre-filled with the real password
            // (it can't be - we only store a hash), so an empty submission
            // means "leave it unchanged," not "clear it."
            $rescue_pass_input = isset( $_POST['rescue_pass'] ) ? trim( $_POST['rescue_pass'] ) : '';

            if ( $rescue_pass_input !== '' ) {
                $rescue_pass_hash = password_hash( $rescue_pass_input, PASSWORD_DEFAULT );
                update_option( 'cv_aid_rescue_password', $rescue_pass_hash );

                // CRITICAL: Write the HASH (never the plaintext password) to
                // the standalone file used for Emergency Access, so it can
                // verify credentials even if the rest of WordPress is broken.
                cv_aid_write_rescue_file( $rescue_pass_hash );
            }

            echo '<div class="updated"><p>Settings saved successfully. Emergency Rescue File updated.</p></div>';
        }
    }

    // Action: Remove API Key
    if ( isset( $_POST['cv_aid_remove_key'] ) ) {
        if ( check_admin_referer( 'cv_aid_action', 'cv_aid_nonce' ) ) {
            delete_option( 'cv_aid_openai_key' );
            echo '<div class="updated"><p>OpenAI API Key removed.</p></div>';
        }
    }

    // Action: Clear Debug Log
    if ( isset( $_POST['cv_aid_clear_log'] ) ) {
        if ( check_admin_referer( 'cv_aid_action', 'cv_aid_nonce' ) ) {
            if ( $log_path && file_exists( $log_path ) ) {
                file_put_contents( $log_path, '' );
                echo '<div class="updated"><p>Debug log cleared successfully!</p></div>';
            }
        }
    }

    // --- 2. GET CURRENT DATA ---
    $api_key      = get_option( 'cv_aid_openai_key' );
    $rescue_hash  = get_option( 'cv_aid_rescue_password' ); // password_hash() digest, or empty if never set
    $logs         = CV_AID_Log_Reader::read_last_lines( 50 );
    $grouped_logs = $logs ? cv_aid_group_log_lines( $logs ) : array();
    $debug_active = defined( 'WP_DEBUG' ) && WP_DEBUG && defined( 'WP_DEBUG_LOG' ) && WP_DEBUG_LOG;
    $rescue_url   = CV_AID_URL . 'emergency-log-view.php';

    ?>
    <style>
        .cv-aid-wrap { max-width: 1100px; margin-top: 20px; }
        .cv-header { background: #fff; padding: 20px; border: 1px solid #ccd0d4; border-radius: 4px; display: flex; align-items: center; justify-content: space-between; margin-bottom: 20px; }
        .cv-card { background: #fff; padding: 20px; border: 1px solid #ccd0d4; border-radius: 4px; margin-bottom: 20px; }
        .cv-terminal { background: #1a1a1a; color: #00ff41; border-radius: 6px; padding: 15px; font-family: 'Consolas', 'Monaco', monospace; font-size: 13px; line-height: 1.5; max-height: 500px; overflow-y: auto; border: 1px solid #333; }
        .cv-log-line { border-bottom: 1px solid #2a2a2a; padding: 10px 0; display: flex; justify-content: space-between; align-items: flex-start; }
        .cv-log-text { word-break: break-all; margin-right: 15px; flex-grow: 1; }
        .cv-log-badge { display: inline-block; background: #d63638; color: #fff; font-family: -apple-system, system-ui, sans-serif; font-size: 11px; font-weight: 700; padding: 2px 7px; border-radius: 10px; margin-right: 8px; vertical-align: middle; }
        #ai-response-wrapper { display: none; margin-bottom: 20px; background: #f0f6fb; border-left: 4px solid #2271b1; padding: 20px; border-radius: 0 4px 4px 0; }
        .rescue-notice { background: #fff8e5; border-left: 4px solid #ffb900; padding: 15px; margin-top: 15px; }
        .btn-danger { color: #d63638 !important; border-color: #d63638 !important; }
        .btn-danger:hover { background: #fbe9e9 !important; }
        .cv-header-actions { display: flex; align-items: center; gap: 10px; }
    </style>

    <div class="wrap cv-aid-wrap">

        <!-- Header -->
        <div class="cv-header">
            <div>
                <h1 style="margin:0;">CV AI Debug Assistant</h1>
                <p style="margin:5px 0 0;">Status: <?php echo $debug_active ? '<span style="color:#00a32a; font-weight:bold;">● Active</span>' : '<span style="color:#d63638; font-weight:bold;">● Inactive (Check wp-config.php)</span>'; ?>
                | File: <code><?php echo esc_html( $log_path ? basename( $log_path ) : 'Not Found' ); ?></code></p>
            </div>
            <div class="cv-header-actions">
                <button type="button" id="cv-copy-env-btn" class="button">📋 Copy System Environment</button>
                <img src="https://www.cvinfotech.com/logo-transparent.png" style="height: 35px;">
            </div>
        </div>

        <!-- Hidden report source for the Copy System Environment button -->
        <textarea id="cv-env-report" readonly style="position:absolute; left:-9999px; top:-9999px;"><?php echo esc_textarea( cv_aid_get_environment_report() ); ?></textarea>

        <!-- Settings Form -->
        <div class="cv-card">
            <form method="post">
                <?php wp_nonce_field( 'cv_aid_action', 'cv_aid_nonce' ); ?>

                <table class="form-table">
                    <tr>
                        <th scope="row">OpenAI API Key</th>
                        <td>
                            <input type="password" name="openai_key" value="<?php echo esc_attr( $api_key ); ?>" class="regular-text" placeholder="sk-...">
                            <?php if ( $api_key ) : ?>
                                <input type="submit" name="cv_aid_remove_key" class="button btn-danger" value="Remove Key" onclick="return confirm('Delete API Key?');">
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row">Rescue Password</th>
                        <td>
                            <input type="password" name="rescue_pass" value="" class="regular-text" autocomplete="new-password"
                                placeholder="<?php echo $rescue_hash ? 'A password is currently set - enter a new one to change it' : 'Set a unique password'; ?>">
                            <p class="description">Used to access logs via the Emergency URL if your site crashes. Stored as a secure hash - it cannot be displayed back here.</p>
                        </td>
                    </tr>
                </table>

                <div style="margin-top:15px; display:flex; justify-content:space-between;">
                    <input type="submit" name="cv_aid_save_settings" class="button button-primary" value="Save All Settings">
                    <input type="submit" name="cv_aid_clear_log" class="button" value="Clear Debug Log" onclick="return confirm('This will empty your debug.log file. Continue?');">
                </div>
            </form>

            <?php if ( $rescue_hash ) : ?>
                <div class="rescue-notice">
                    <strong>🚨 Emergency Rescue URL:</strong><br>
                    <code><a href="<?php echo esc_url( $rescue_url ); ?>" target="_blank"><?php echo esc_url( $rescue_url ); ?></a></code>
                    <p style="margin:5px 0 0;"><small>Bookmark this! If you get a "White Screen of Death," use this link and your Rescue Password to see the error.</small></p>
                </div>
            <?php endif; ?>
        </div>

        <!-- AI Output (Hidden by default) -->
        <div id="ai-response-wrapper">
            <h3 style="margin-top:0;">🤖 AI Analysis & Solution</h3>
            <div id="ai-text">AI is thinking...</div>
        </div>

        <!-- Terminal View -->
        <div class="cv-terminal">
            <?php if ( ! empty( $grouped_logs ) ) : ?>
                <?php foreach ( $grouped_logs as $group ) :
                    $log   = $group['line'];
                    $count = $group['count'];
                ?>
                    <div class="cv-log-line">
                        <div class="cv-log-text">
                            <?php if ( $count > 1 ) : ?>
                                <span class="cv-log-badge">×<?php echo (int) $count; ?></span>
                            <?php endif; ?>
                            <?php echo esc_html( $log ); ?>
                        </div>
                        <button class="button cv-ask-ai" data-error="<?php echo esc_attr( $log ); ?>" <?php echo empty( $api_key ) ? 'disabled' : ''; ?>>Ask AI</button>
                    </div>
                <?php endforeach; ?>
            <?php else : ?>
                <div style="padding: 40px; text-align: center; color: #888;">
                    No log entries found. Ensure <code>WP_DEBUG_LOG</code> is enabled.
                </div>
            <?php endif; ?>
        </div>

        <p class="description" style="margin-top:15px;">Developed by <strong>CV Infotech</strong> for internal and community use.</p>
    </div>

    <script>
    (function() {
        var btn = document.getElementById( 'cv-copy-env-btn' );
        var src = document.getElementById( 'cv-env-report' );
        if ( ! btn || ! src ) return;

        btn.addEventListener( 'click', function() {
            var text = src.value;
            var done = function() {
                var original = btn.textContent;
                btn.textContent = '✅ Copied!';
                setTimeout( function() { btn.textContent = original; }, 2000 );
            };

            if ( navigator.clipboard && navigator.clipboard.writeText ) {
                navigator.clipboard.writeText( text ).then( done ).catch( function() {
                    cvAidFallbackCopy( src, done );
                } );
            } else {
                cvAidFallbackCopy( src, done );
            }
        } );

        function cvAidFallbackCopy( el, cb ) {
            el.style.position = 'static';
            el.select();
            try { document.execCommand( 'copy' ); } catch ( e ) {}
            el.style.position = 'absolute';
            el.style.left = '-9999px';
            cb();
        }
    })();
    </script>
    <?php
}
