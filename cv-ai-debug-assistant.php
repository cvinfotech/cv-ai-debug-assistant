<?php
/**
 * Plugin Name: CV AI Debug Assistant
 * Plugin URI: https://github.com/cv-infotech/cv-ai-debug-assistant
 * Description: View your debug.log directly in WordPress and use AI to explain and fix errors.
 * Version: 1.2.0
 * Author: CV Infotech
 * Author URI: https://cvinfotech.com
 * License: GPLv2 or later
 * Text Domain: cv-ai-debug
 */

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'CV_AID_VERSION', '1.2.0' );
define( 'CV_AID_PATH', plugin_dir_path( __FILE__ ) );
define( 'CV_AID_URL', plugin_dir_url( __FILE__ ) );

// Load components
require_once CV_AID_PATH . 'includes/class-log-reader.php';
require_once CV_AID_PATH . 'includes/class-ai-handler.php';
require_once CV_AID_PATH . 'includes/admin-menu.php';

/**
 * Writes (or clears) the standalone rescue-config.php file used by
 * emergency-log-view.php. This is the single source of truth for that
 * file's contents - both the settings-save handler and the
 * activation/upgrade routine below call this, so the two can never drift
 * out of sync with each other.
 *
 * @param string|null $hash A password_hash() digest, or null to write a
 *                           safe "no password set" placeholder.
 */
function cv_aid_write_rescue_file( $hash ) {
    $rescue_file = CV_AID_PATH . 'rescue-config.php';

    if ( $hash === null ) {
        $content = "<?php\n"
                 . "// Standalone configuration for Emergency Access\n"
                 . "// No Rescue Password has been set yet. Set one from\n"
                 . "// CV AI Debug settings in wp-admin to enable the Emergency Rescue page.\n";
    } else {
        $content = "<?php\n"
                 . "// Standalone configuration for Emergency Access\n"
                 . "// Stores a password_hash() digest only - never the plaintext password.\n"
                 . "define('CV_RESCUE_PASS', '" . addslashes( $hash ) . "');";
    }

    return file_put_contents( $rescue_file, $content );
}

/**
 * Keeps rescue-config.php in sync with what's actually in the database,
 * and migrates any legacy plaintext password (from versions before 1.1.0)
 * to a secure hash automatically, without forcing the admin to re-set it.
 *
 * Also handles the case where rescue-config.php contains a stray value
 * that was never actually configured through the plugin UI - e.g. a
 * leftover test/dev file bundled by mistake, or a file left behind after
 * a previous install. Since the database option is the source of truth,
 * anything on disk that doesn't match it is untrustworthy and gets reset.
 */
function cv_aid_sync_rescue_credentials() {
    $stored = get_option( 'cv_aid_rescue_password', '' );

    // No password has ever been set through the plugin's own settings
    // screen. Whatever is currently in rescue-config.php - including a
    // stray shipped/leftover value - did not come from this install's
    // admin, so it must not be able to grant access. Reset to "unset".
    if ( $stored === '' ) {
        cv_aid_write_rescue_file( null );
        return;
    }

    // A bcrypt hash (what password_hash() with PASSWORD_DEFAULT currently
    // produces) always starts with $2y$/$2a$/$2b$/$2x$, a 2-digit cost,
    // and is 60 characters total. Anything else stored in this option
    // predates hashing (pre-1.1.0) and is plaintext.
    $looks_hashed = (bool) preg_match( '/^\$2[ayb]\$\d{2}\$.{53}$/', $stored );

    if ( ! $looks_hashed ) {
        // Migrate: hash the existing plaintext password so the admin's
        // current Rescue Password keeps working after upgrading, it's
        // just now stored securely.
        $hash = password_hash( $stored, PASSWORD_DEFAULT );
        update_option( 'cv_aid_rescue_password', $hash );
        cv_aid_write_rescue_file( $hash );
    } else {
        // Already hashed - just make sure the standalone file matches the
        // database, in case it was ever manually edited, deleted, or lost
        // (e.g. after restoring a partial backup).
        cv_aid_write_rescue_file( $stored );
    }
}
register_activation_hook( __FILE__, 'cv_aid_sync_rescue_credentials' );

/**
 * WordPress does NOT re-run register_activation_hook() on a normal plugin
 * update (only on deactivate -> reactivate), so the migration above also
 * needs to run after an in-place update. This runs the same sync once per
 * version bump, gated by a stored version option so it doesn't re-run on
 * every single admin page load.
 */
add_action( 'admin_init', function() {
    if ( get_option( 'cv_aid_version' ) !== CV_AID_VERSION ) {
        cv_aid_sync_rescue_credentials();
        update_option( 'cv_aid_version', CV_AID_VERSION );
    }
} );

// Enqueue Assets
add_action( 'admin_enqueue_scripts', function( $hook ) {
    if ( strpos( $hook, 'cv-ai-debug' ) !== false ) {
        wp_enqueue_style( 'cv-ai-debug-style', CV_AID_URL . 'assets/style.css', array(), '1.2.0' );
        wp_enqueue_script( 'cv-ai-debug-js', CV_AID_URL . 'assets/script.js', array( 'jquery' ), '1.2.0', true );

        wp_localize_script( 'cv-ai-debug-js', 'cvAiDebug', array(
            'ajax_url' => admin_url( 'admin-ajax.php' ),
            'nonce'    => wp_create_nonce( 'cv_ai_debug_nonce' )
        ) );
    }
});