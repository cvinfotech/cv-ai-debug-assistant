=== CV AI Debug Assistant ===
Contributors: cvinfotech
Tags: debug, log, ai, openai, developer-tools
Requires at least: 5.0
Tested up to: 6.4
Stable tag: 1.2.0
License: GPLv2 or later

View your WordPress debug.log directly in your dashboard and get instant explanations and fixes powered by AI.

== Description ==

CV AI Debug Assistant is a developer's best friend. Instead of wasting time searching through thousands of lines of log files via FTP, you can view the most recent errors directly in your admin area.

With a single click, the plugin sends the error to OpenAI to provide a plain-English explanation and a suggested code fix, enriched with your site's WordPress/PHP version and active theme for more relevant answers.

If your site goes down entirely, the standalone Emergency Rescue page lets you view recent log entries via a password even when the WordPress admin is unreachable.

= Features =
* Real-time monitoring of the WordPress debug.log.
* Efficient chunk-based 'Tail' reading with a safety cap - stays fast and responsive even on very large (500MB+) log files.
* Duplicate error grouping - repeated warnings collapse into a single entry with an occurrence count instead of cluttering the terminal view.
* AI-powered error analysis enriched with safe, non-sensitive environment context (WP version, PHP version, active theme) for more accurate fixes. Requires an OpenAI API Key.
* One-click "Copy System Environment" report for support tickets - no more manually gathering PHP/WordPress/theme details.
* Password-protected Emergency Rescue page for viewing logs when wp-admin is inaccessible, with hashed password storage, no-index headers, and per-IP lockout after repeated failed attempts.
* Clean terminal-style interface.

== Installation ==

1. Upload the plugin folder to the `/wp-content/plugins/` directory.
2. Activate the plugin through the 'Plugins' menu in WordPress.
3. Go to the 'CV AI Debug' menu.
4. Add your OpenAI API Key and ensure `WP_DEBUG_LOG` is enabled in your wp-config.php.
5. (Recommended) Set a Rescue Password so you can access logs via the Emergency URL if the site ever goes down. Bookmark the Emergency Rescue URL shown on the settings page once it's set.

== Frequently Asked Questions ==

= Does this work with any theme? =
Yes, it works regardless of your theme or active plugins.

= Is my API Key safe? =
Yes, the key is stored locally in your database and is only used to communicate with OpenAI's official API. Note that log content you click "Ask AI" on is sent to OpenAI to generate a fix.

= Is my Rescue Password safe? =
The Rescue Password is never stored in plaintext. It is hashed with PHP's `password_hash()` both in the database and in the standalone `rescue-config.php` file used for emergency access. The Emergency Rescue page is also marked no-index/no-follow so search engines won't crawl or list it. For an extra layer of protection, agencies should still restrict access to the Emergency Rescue URL at the server level (e.g. IP allow-listing) where possible.

= What happens if I leave the Rescue Password field blank when saving settings? =
Nothing changes. Since the real password can never be redisplayed once hashed, the field is always shown blank - leaving it empty and saving preserves your existing Rescue Password rather than clearing it.

= Does the Emergency Rescue page have brute-force protection? =
Yes. After 5 failed password attempts from the same IP address, that IP is locked out for 15 minutes. This is tracked in a small local file rather than the WordPress database, so it keeps working even if the database itself is the reason your site is down. Two things worth knowing: the lockout is per-IP, so it doesn't slow down an attack spread across many IP addresses, and if the plugin's folder isn't writable by PHP, lockout state can't be saved (login itself still works, it just won't be rate-limited on that host). For sensitive/high-value sites, we still recommend also restricting the Emergency Rescue URL at the server or firewall level (e.g. IP allow-listing) as an additional layer, and using a long, unique Rescue Password.

== Changelog ==

= 1.2.0 =
* Security: rescue-config.php now ships in a safe "no password set" state, and is automatically kept in sync with the database on activation and on every version upgrade. Any stray or leftover value found in that file that wasn't actually set through the plugin's own settings screen is reset - it can no longer grant access on its own.
* Security: Upgrading from a version older than 1.1.0 (plaintext rescue password) now automatically migrates the existing password to a secure hash in place, so a previously-configured Rescue Password keeps working after the update instead of silently breaking or being reset without warning.
* Security: Added per-IP rate limiting to the Emergency Rescue page. 5 failed password attempts locks that IP out for 15 minutes. Implemented as a self-contained file-based store (not WP transients/DB) so it keeps working even if WordPress or its database is unreachable - the exact scenario this page exists for.
* Security: Added a bundled `.htaccess` (Apache) denying direct HTTP access to `rescue-config.php` and `rescue-lockout.php` as a defense-in-depth layer on top of their existing PHP-level guards. Nginx hosts should add an equivalent rule in their server config, since Nginx does not read `.htaccess` files.
* Enhancement: Successful login on the Emergency Rescue page now clears that IP's failure history immediately.

= 1.1.0 =
* Security: Rescue Password is now stored as a `password_hash()` digest instead of plaintext, both in the database and in `rescue-config.php`. Verified with `password_verify()`.
* Security: Emergency Rescue page now regenerates the session ID on successful login to prevent session fixation.
* Security: Emergency Rescue page now sends `noindex, nofollow, noarchive, nosnippet` meta directives to keep it out of search engine results.
* Performance: `read_last_lines()` rewritten to read in 8KB reverse chunks with a 5MB search cap, instead of reading one byte at a time. Prevents timeouts on very large log files or files with abnormally long single lines.
* Feature: Duplicate/repeated log entries are now grouped with an occurrence count badge instead of listed individually.
* Feature: Added a "Copy System Environment" button that copies a support-ticket-ready report (WP/PHP/MySQL version, theme, memory limit, WP_DEBUG status) to the clipboard.
* Enhancement: AI system prompt now includes safe, non-sensitive site environment context (WordPress version, PHP version, active theme) for more relevant explanations and fixes. File paths, credentials, and plugin/theme version fingerprints are deliberately excluded from what is sent to OpenAI.

= 1.0.0 =
* Initial release.
