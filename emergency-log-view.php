<?php
/**
 * CV AI Debug Assistant - Emergency Rescue Viewer
 *
 * Standalone file by design (must work even if WordPress itself is broken),
 * so it cannot rely on WP core functions for auth, rate limiting, or output
 * escaping - everything here is self-contained plain PHP.
 */

// --- Configuration ---------------------------------------------------------
define( 'CV_AID_RESCUE_MAX_ATTEMPTS', 5 );      // Failed attempts allowed before lockout.
define( 'CV_AID_RESCUE_LOCKOUT_SECONDS', 900 ); // Lockout duration once max attempts is hit (15 min).
define( 'CV_AID_RESCUE_ATTEMPT_WINDOW', 900 );  // Failed attempts older than this (and not locked) are forgotten.

// 1. Try to load the hashed password from the secret config file
if ( file_exists( __DIR__ . '/rescue-config.php' ) ) {
    require_once __DIR__ . '/rescue-config.php'; // Defines CV_RESCUE_PASS (a password_hash() value)
}

session_start();

if ( isset( $_GET['logout'] ) ) {
    $_SESSION = array();
    session_destroy();
    header( 'Location: ' . strtok( $_SERVER['REQUEST_URI'], '?' ) );
    exit;
}

// --- Rate limiting -----------------------------------------------------
// A flat file keyed by hashed IP address, since this page must keep working
// even if the WordPress DB (and therefore WP transients) is unreachable.
// The file is a valid PHP script that exits immediately unless a constant
// only this script defines is present, so a direct HTTP request to it
// returns nothing - it can only be read via PHP's include().
//
// Known limitations (documented intentionally, not hidden):
//  - Per-IP only: a distributed attack across many IPs isn't slowed down.
//  - If the plugin directory isn't writable, lockout state can't persist,
//    so attempts silently go untracked rather than locking the admin out.
//  - flock() may be unreliable on some networked filesystems (e.g. NFS);
//    acceptable here since a missed lock only risks losing one attempt
//    count, not corrupting the file structurally (we always rewrite whole).

function cv_aid_rescue_get_client_ip() {
    // REMOTE_ADDR is used deliberately instead of X-Forwarded-For / X-Real-IP,
    // which are attacker-controlled headers unless your specific proxy is
    // known to strip and overwrite them.
    return isset( $_SERVER['REMOTE_ADDR'] ) ? $_SERVER['REMOTE_ADDR'] : '0.0.0.0';
}

function cv_aid_rescue_load_attempts( $file ) {
    if ( ! file_exists( $file ) ) return array();
    if ( ! defined( 'CV_AID_LOCKOUT_ACCESS' ) ) define( 'CV_AID_LOCKOUT_ACCESS', true );
    $data = include $file;
    return is_array( $data ) ? $data : array();
}

function cv_aid_rescue_save_attempts( $file, $data ) {
    $export  = var_export( $data, true );
    $content = "<?php\n"
             . "// Auto-generated rescue lockout state. Do not edit by hand.\n"
             . "if ( ! defined( 'CV_AID_LOCKOUT_ACCESS' ) ) { exit; }\n"
             . "return {$export};\n";

    $fp = fopen( $file, 'c' );
    if ( ! $fp ) return false;

    $ok = false;
    if ( flock( $fp, LOCK_EX ) ) {
        ftruncate( $fp, 0 );
        rewind( $fp );
        fwrite( $fp, $content );
        fflush( $fp );
        flock( $fp, LOCK_UN );
        $ok = true;
    }
    fclose( $fp );
    return $ok;
}

function cv_aid_rescue_prune_attempts( $attempts, $now ) {
    foreach ( $attempts as $hash => $entry ) {
        $locked_until  = isset( $entry['locked_until'] ) ? $entry['locked_until'] : 0;
        $first_attempt = isset( $entry['first_attempt'] ) ? $entry['first_attempt'] : 0;

        // Drop entries whose lockout (if any) has expired AND whose attempt
        // window has also expired - i.e. nothing worth remembering anymore.
        if ( $locked_until < $now && ( $now - $first_attempt ) > CV_AID_RESCUE_ATTEMPT_WINDOW ) {
            unset( $attempts[ $hash ] );
        }
    }
    return $attempts;
}

$lockout_file = __DIR__ . '/rescue-lockout.php';
$ip_hash      = hash( 'sha256', cv_aid_rescue_get_client_ip() );
$now          = time();

$attempts = cv_aid_rescue_load_attempts( $lockout_file );
$attempts = cv_aid_rescue_prune_attempts( $attempts, $now );

$is_locked = isset( $attempts[ $ip_hash ] ) && $attempts[ $ip_hash ]['locked_until'] > $now;

if ( isset( $_POST['password'] ) ) {
    if ( $is_locked ) {
        $remaining_minutes = (int) ceil( ( $attempts[ $ip_hash ]['locked_until'] - $now ) / 60 );
        $error = "Too many failed attempts. Try again in {$remaining_minutes} minute(s).";
    } elseif ( defined( 'CV_RESCUE_PASS' ) && password_verify( $_POST['password'], CV_RESCUE_PASS ) ) {
        // Regenerate the session ID on successful auth to prevent session
        // fixation (an attacker pre-setting a known session ID before login).
        session_regenerate_id( true );
        $_SESSION['cv_rescue_auth'] = true;

        // Successful login clears this IP's failure history.
        if ( isset( $attempts[ $ip_hash ] ) ) {
            unset( $attempts[ $ip_hash ] );
            cv_aid_rescue_save_attempts( $lockout_file, $attempts );
        }
    } else {
        if ( ! isset( $attempts[ $ip_hash ] ) ) {
            $attempts[ $ip_hash ] = array( 'count' => 0, 'first_attempt' => $now, 'locked_until' => 0 );
        }
        $attempts[ $ip_hash ]['count']++;

        if ( $attempts[ $ip_hash ]['count'] >= CV_AID_RESCUE_MAX_ATTEMPTS ) {
            $attempts[ $ip_hash ]['locked_until'] = $now + CV_AID_RESCUE_LOCKOUT_SECONDS;
        }

        cv_aid_rescue_save_attempts( $lockout_file, $attempts );

        if ( $attempts[ $ip_hash ]['locked_until'] > $now ) {
            $lockout_minutes = (int) ceil( CV_AID_RESCUE_LOCKOUT_SECONDS / 60 );
            $error = "Too many failed attempts. Locked out for {$lockout_minutes} minutes.";
        } else {
            $remaining_attempts = max( 0, CV_AID_RESCUE_MAX_ATTEMPTS - $attempts[ $ip_hash ]['count'] );
            $error = "Incorrect Rescue Password. {$remaining_attempts} attempt(s) remaining before lockout.";
        }
    }
}

// Recompute after possibly just triggering a lockout above.
$now       = time();
$is_locked = isset( $attempts[ $ip_hash ] ) && $attempts[ $ip_hash ]['locked_until'] > $now;
$lockout_remaining_minutes = $is_locked ? (int) ceil( ( $attempts[ $ip_hash ]['locked_until'] - $now ) / 60 ) : 0;

$is_authenticated = isset( $_SESSION['cv_rescue_auth'] ) && $_SESSION['cv_rescue_auth'] === true;

// Define where the log is (relative to this file)
$log_path = __DIR__ . '/../../debug.log';
?>
<!DOCTYPE html>
<html>
<head>
    <title>CV Emergency Rescue</title>
    <!-- Prevent search engines from indexing or following links from this page -->
    <meta name="robots" content="noindex, nofollow, noarchive, nosnippet">
    <style>
        body { font-family: -apple-system, system-ui, sans-serif; background: #f0f2f5; padding: 50px; line-height: 1.5; }
        .container { max-width: 800px; margin: 0 auto; background: #fff; padding: 40px; border-radius: 12px; box-shadow: 0 10px 25px rgba(0,0,0,0.05); }
        .terminal { background: #1a1a1a; color: #00ff41; padding: 20px; border-radius: 8px; font-family: monospace; font-size: 13px; max-height: 500px; overflow-y: auto; white-space: pre-wrap; }
        .error-box { background: #fbe9e9; color: #d63638; padding: 15px; border-radius: 6px; margin-bottom: 20px; text-align: center; }
        .lockout-box { background: #fff4e5; color: #8a5300; padding: 20px; border-radius: 6px; text-align: center; border: 1px solid #ffb900; }
        input[type="password"] { padding: 12px; width: 100%; box-sizing: border-box; border: 1px solid #ddd; border-radius: 6px; margin-bottom: 10px; font-size: 16px; }
        .btn { width: 100%; padding: 12px; background: #2271b1; color: #fff; border: none; border-radius: 6px; font-size: 16px; cursor: pointer; font-weight: 600; }
        .btn:hover { background: #135e96; }
        .btn:disabled { background: #a7aaad; cursor: not-allowed; }
    </style>
</head>
<body>

<div class="container">
    <?php if ( ! defined( 'CV_RESCUE_PASS' ) ): ?>
        <div class="error-box">
            <strong>Error:</strong> No Rescue Password set. Please set one in the Plugin Settings while the site is working.
        </div>
    <?php elseif ( $is_locked ): ?>
        <div style="text-align: center;">
            <h2 style="margin-top:0;">CV Emergency Rescue</h2>
            <div class="lockout-box">
                <strong>🔒 Too many failed attempts.</strong><br>
                Please wait <strong><?php echo (int) $lockout_remaining_minutes; ?> minute(s)</strong> before trying again.
            </div>
        </div>
    <?php elseif ( ! $is_authenticated ): ?>
        <div style="text-align: center;">
            <h2 style="margin-top:0;">CV Emergency Rescue</h2>
            <p style="color:#646970;">Site crashed? Enter your <strong>Rescue Password</strong> to see the logs.</p>

            <form method="post">
                <?php if ( isset( $error ) ) echo '<div style="color:#d63638; margin-bottom:10px;">' . htmlspecialchars( $error ) . '</div>'; ?>
                <input type="password" name="password" placeholder="Rescue Password" autofocus>
                <button type="submit" class="btn">View Error Logs</button>
            </form>
        </div>
    <?php else: ?>
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:20px;">
            <h2 style="margin:0;">Emergency Log View</h2>
            <a href="?logout=1" style="color:#d63638; text-decoration:none; font-weight:600;">Logout</a>
        </div>

        <?php
        if ( file_exists( $log_path ) ) {
            $content     = file_get_contents( $log_path );
            $lines       = explode( "\n", trim( $content ) );
            $last_lines  = array_slice( $lines, -50 );
            echo '<div class="terminal">' . htmlspecialchars( implode( "\n", array_reverse( $last_lines ) ) ) . '</div>';
        } else {
            echo '<div class="error-box">Debug log not found at ' . htmlspecialchars( $log_path ) . '</div>';
        }
        ?>
    <?php endif; ?>
</div>

</body>
</html>
