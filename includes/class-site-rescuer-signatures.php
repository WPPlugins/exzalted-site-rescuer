<?php
/**
 * Malware signatures and heuristics.
 *
 * Every signature is a regular expression used only for matching; nothing here is executed.
 * "critical" = very unlikely in legitimate code (handled by Fix everything).
 * "warning"  = suspicious; needs a human decision (never changed automatically).
 *
 * @package ExZaltedSiteRescuer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Signature sets.
 */
class Site_Rescuer_Signatures {

	/**
	 * PHP signatures.
	 *
	 * @return array List of array( severity, title, regex ).
	 */
	public static function php() {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}
		$sigs = array(
			array( 'critical', __( 'Runs an encoded payload', 'exzalted-site-rescuer' ), '/\b(?:eval|assert)\s*\(\s*(?:@\s*)?(?:base64_decode|gzinflate|gzuncompress|gzdecode|str_rot13|strrev|convert_uudecode|hex2bin|rawurldecode|urldecode)\s*\(/i' ),
			array( 'critical', __( 'Runs code sent by a visitor', 'exzalted-site-rescuer' ), '/\b(?:eval|assert|system|shell_exec|passthru|exec|popen|proc_open|pcntl_exec)\s*\(\s*(?:@\s*)?(?:stripslashes\s*\(\s*|trim\s*\(\s*)?\$_(?:POST|GET|REQUEST|COOKIE|SERVER|FILES)\b/i' ),
			array( 'critical', __( 'Calls a function name sent by a visitor', 'exzalted-site-rescuer' ), '/\$_(?:POST|GET|REQUEST|COOKIE)\s*\[[^\]]+\]\s*\(\s*\$_(?:POST|GET|REQUEST|COOKIE)/i' ),
			array( 'critical', __( 'Passes visitor input to a callback runner', 'exzalted-site-rescuer' ), '/\b(?:call_user_func(?:_array)?|array_map|array_filter|usort|register_shutdown_function)\s*\(\s*\$_(?:POST|GET|REQUEST|COOKIE)\s*\[/i' ),
			array( 'warning', __( 'Uses preg_replace /e (cannot run code on PHP 7 and later)', 'exzalted-site-rescuer' ), '/preg_replace\s*\(\s*([\'"])(.).*\2[imsxuADSUX]*e[imsxuADSUX]*\1\s*,/i' ),
			array( 'critical', __( 'Known web shell', 'exzalted-site-rescuer' ), '/(?:FilesMan|b374k|(?-i:\bWSO\s?\d\.\d)|c99shell|r57shell|IndoXploit|Alfa\s?(?:Shell|Team)|AnonymousFox|Mini\s?Shell|0byt3m1n1|Uname:\s*<|Safe_?mode:\s*<)/i' ),
			array( 'critical', __( 'Writes visitor input into a file', 'exzalted-site-rescuer' ), '/\b(?:file_put_contents|fwrite|fputs)\s*\([^;]{0,120}\$_(?:POST|GET|REQUEST|COOKIE)\b/i' ),
			array( 'critical', __( 'Loads code from a fake image or text file', 'exzalted-site-rescuer' ), '/\b(?:@?include|@?require)(?:_once)?\s*\(?\s*[\'"][^\'"]+\.(?:ico|png|jpe?g|gif|bmp|txt|css)[\'"]/i' ),
			array( 'critical', __( 'Downloads and runs remote code', 'exzalted-site-rescuer' ), '/\b(?:eval|assert)\s*\(\s*(?:@\s*)?(?:file_get_contents|wp_remote_retrieve_body|curl_exec)\s*\(/i' ),
			array( 'critical', __( 'Creates a hidden administrator', 'exzalted-site-rescuer' ), '/wp_create_user\s*\([^;]+\)\s*;[^;]{0,200}set_role\s*\(\s*[\'"]administrator/i' ),
			array( 'critical', __( 'Builds "assert"/"base64" from pieces to hide it', 'exzalted-site-rescuer' ), '/\$\w+\s*=\s*[\'"](?:ba|as)[\'"]\s*\.\s*[\'"](?:se|se6|sert)/i' ),
			array( 'critical', __( 'GLOBALS obfuscation loader', 'exzalted-site-rescuer' ), '/\$GLOBALS\s*\[\s*[\'"][a-z0-9_]{1,10}[\'"]\s*\]\s*=\s*(?:Array|array)\s*\(\s*base64_decode/i' ),
			array( 'critical', __( 'Runs a hex-encoded payload', 'exzalted-site-rescuer' ), '/(?:eval|assert)\s*\(\s*["\'](?:\\\\x[0-9a-f]{2}){20,}/i' ),
			// Techniques seen in backdoor families found on compromised live sites.
			array( 'critical', __( 'Code hidden off-screen behind whitespace', 'exzalted-site-rescuer' ), '/(?:<\?php[ \t]{20,}|(?:\t{25,}|[ \t]{120,})(?=\S[^\n]{150,}))\S[^\n]*(?:\$_(?:POST|GET|REQUEST|COOKIE|SERVER)|\beval\s*\(|base64_decode|\$GLOBALS|\bpack\s*\()/i' ),
			array( 'critical', __( 'Runs a temporary file, then deletes it to hide traces', 'exzalted-site-rescuer' ), '/\b(?:include|require)(?:_once)?\s*\(?\s*\$\w+\s*\)?\s*;\s*@\s*unlink\s*\(\s*\$\w+/i' ),
			array( 'critical', __( 'Hunts for writable temporary folders to drop code', 'exzalted-site-rescuer' ), '/sys_get_temp_dir\s*\(\s*\)[^;]{0,300}session_save_path\s*\(|session_save_path\s*\(\s*\)[^;]{0,300}sys_get_temp_dir\s*\(/i' ),
			array( 'critical', __( 'Drops code into /dev/shm and runs it', 'exzalted-site-rescuer' ), array( '/["\']\/dev\/shm["\']/', '/\b(?:include|require)(?:_once)?\b|\beval\s*\(/i' ) ),
			array( 'critical', __( 'Decodes a scrambled payload sent by a visitor', 'exzalted-site-rescuer' ), '/chr\s*\(\s*\(+\s*\(int\)\s*\$\w+\s*\)?\s*-\s*ord\s*\(/i' ),
			array( 'critical', __( 'Runs code sent by a visitor', 'exzalted-site-rescuer' ), array( '/\beval\s*\(\s*["\']\?>["\']\s*\.\s*\$\w+/i', '/\$_(?:POST|GET|REQUEST|COOKIE)\b/' ) ),
			array( 'critical', __( 'Cookie-controlled backdoor', 'exzalted-site-rescuer' ), '/isset\s*\(\s*\$_COOKIE\s*\[\s*-?\d+\s*[+\-]\s*-?\d+\s*\]\s*\)\s*&&\s*isset\s*\(\s*\$_COOKIE\s*\[/i' ),
			array( 'critical', __( 'Cookie-controlled backdoor', 'exzalted-site-rescuer' ), '/isset\s*\(\s*\$_COOKIE\s*\[\s*\d+\s*\]\s*\)\s*&&\s*isset\s*\(\s*\$_COOKIE\s*\[\s*\d+\s*\]/i' ),
			array( 'critical', __( 'Builds hidden function names from hex fragments', 'exzalted-site-rescuer' ), array( '/(?:\$\w+\s*=\s*[\'"][0-9a-f]{1,4}[\'"]\s*;\s*){8,}/i', '/\bpack\s*\(\s*[\'"]H\*/i' ) ),
			array( 'critical', __( 'Decodes hex commands sent by a visitor', 'exzalted-site-rescuer' ), '/\bpack\s*\(\s*[\'"]H\*[\'"]\s*,\s*\$_(?:POST|GET|REQUEST|COOKIE)/i' ),
			array( 'critical', __( 'Hides function names with ROT13', 'exzalted-site-rescuer' ), '/str_rot13\s*\(\s*[\'"](?:onfr64_qrpbqr|riny|nffreg|tmvasyngr|tmhapbzcerff|flfgrz|furyy_rkrp|cnffgueh|cert_ercynpr|perngr_shapgvba|svyr_chg_pbagragf|pnyy_hfre_shap)[\'"]/i' ),
			array( 'critical', __( 'Hides itself from the Plugins screen', 'exzalted-site-rescuer' ), '/unset\s*\(\s*\$\w+\s*\[\s*plugin_basename\s*\(\s*__FILE__\s*\)\s*\]\s*\)/i' ),
			array( 'critical', __( 'Hides user accounts from the Users screen', 'exzalted-site-rescuer' ), array( '/add_(?:action|filter)\s*\(\s*[\'"](?:pre_user_query|pre_get_users|users_list_table_query_args)[\'"]/i', '/user_login\s*!=|login__not_in|[\'"]exclude[\'"]|NOT\s+IN\b/i' ) ),
			array( 'critical', __( 'Writes PHP code into a temporary file', 'exzalted-site-rescuer' ), array( '/file_put_contents\s*\([^;]{0,160}[\'"]<\?php\s{0,3}[\'"]\s*\.\s*\$/i', '/\btempnam\s*\(|sys_get_temp_dir\s*\(/i' ) ),
			array( 'critical', __( 'Assembles code from other files and runs it', 'exzalted-site-rescuer' ), array( '/\beval\s*\(\s*\$\w+\s*\)/i', '/\bglob\s*\(/i', '/file_get_contents\s*\(/i' ) ),
			array( 'critical', __( 'Reinstalls and re-activates a plugin by itself', 'exzalted-site-rescuer' ), array( '/update_option\s*\(\s*[\'"]active_plugins[\'"]/i', '/file_put_contents\s*\(|\brename\s*\(/i', '/base64_decode|str_rot13|[\'"]body[\'"]/i' ) ),
			array( 'critical', __( 'Obfuscator junk code', 'exzalted-site-rescuer' ), '/(?:for\s*\(\s*\$\w+\s*=\s*0\s*;\s*\$\w+\s*<\s*0\s*;[\s\S]{0,300}?){2}/i' ),
			array( 'critical', __( 'Code broken into hundreds of tiny fragments', 'exzalted-site-rescuer' ), '/(?:["\']\s*\.\s*["\'][^"\'\n]{0,10}){120,}/' ),
			array( 'critical', __( 'Splits WordPress names to dodge scanners', 'exzalted-site-rescuer' ), '/[\'"]ABSPA[\'"]\s*\.\s*["\']TH["\']|[\'"]ABS[\'"]\s*\.\s*[\'"]PATH[\'"]/' ),
			array( 'critical', __( 'Hides JavaScript eval/atob calls in hex', 'exzalted-site-rescuer' ), '/\\\\x61\\\\x74\\\\x6f\\\\x62|\\\\x65\\\\x76\\\\x61\\\\x6c|\\\\x66\\\\x72\\\\x6f\\\\x6d\\\\x43\\\\x68\\\\x61\\\\x72/i' ),
			array( 'critical', __( 'Known backdoor family marker', 'exzalted-site-rescuer' ), array( '/\/\*\s*\d{8}:[0-9a-f]{8}\s*\*\/\s*$/', '/@error_reporting\s*\(\s*0\s*\)/' ) ),
			array( 'critical', __( 'Crawls other websites on the same server', 'exzalted-site-rescuer' ), '/\/var\/cpanel\/userdata/i' ),
			array( 'critical', __( 'Crawls other websites on the same server', 'exzalted-site-rescuer' ), array( '/range\s*\(\s*[\'"]A[\'"]\s*,\s*[\'"]Z[\'"]\s*\)/', '/\bopendir\s*\(/' ) ),
			array( 'critical', __( 'Backdoor status checker', 'exzalted-site-rescuer' ), '/[\'"]bd@@\d+@@|die\s*\(\s*[\'"]!end![\'"]\s*\)/' ),
			array( 'critical', __( 'Injects stored HTML into your homepage', 'exzalted-site-rescuer' ), array( '/\bob_start\s*\(/', '/<\/body>/i', '/is_front_page\s*\(/', '/get_option\s*\(/' ), 'mu-plugins' ),
			array( 'warning', __( 'Injects stored HTML into your homepage', 'exzalted-site-rescuer' ), array( '/\bob_start\s*\(/', '/<\/body>/i', '/is_front_page\s*\(/', '/get_option\s*\(/' ) ),
			array( 'warning', __( 'Runs code held in a variable', 'exzalted-site-rescuer' ), '/\beval\s*\(\s*(?:["\']\?>["\']\s*\.\s*)?\$\w+\s*\)/i' ),
			array( 'warning', __( 'Reads a request parameter through a disguised name', 'exzalted-site-rescuer' ), '/\$(\w+)\s*=\s*["\']\w+["\']\s*;\s*if\s*\(\s*(?:!\s*empty|isset|in_array)\s*\(\s*(?:\$_(?:POST|GET|REQUEST|COOKIE)\s*\[\s*\$\1\s*\]|\$\1\s*,\s*array_keys\s*\(\s*\$_(?:POST|GET|REQUEST|COOKIE))/i' ),
			array( 'warning', __( 'Watches login form submissions', 'exzalted-site-rescuer' ), '/isset\s*\(\s*\$_POST\s*\[\s*[\'"]log[\'"]\s*\]\s*\)\s*&&\s*isset\s*\(\s*\$_POST\s*\[\s*[\'"]pwd[\'"]/i' ),
			array( 'warning', __( 'Can log visitors in without a password', 'exzalted-site-rescuer' ), array( '/\bwp_set_auth_cookie\s*\(/', '/wp_ajax_nopriv_/', '/\$_(?:GET|POST|REQUEST)\s*\[/' ) ),
			array( 'warning', __( 'Large base64 blob', 'exzalted-site-rescuer' ), '/base64_decode\s*\(\s*[\'"][A-Za-z0-9+\/=]{1500,}[\'"]/' ),
			array( 'warning', __( 'Heavily hex-escaped string', 'exzalted-site-rescuer' ), '/(?:\\\\x[0-9a-fA-F]{2}){60,}/' ),
			array( 'warning', __( 'String built from many chr() calls', 'exzalted-site-rescuer' ), '/(?:chr\s*\(\s*\d+\s*\)\s*\.\s*){15,}/i' ),
			array( 'info', __( 'create_function (removed in PHP 8)', 'exzalted-site-rescuer' ), '/\bcreate_function\s*\(/i' ),
			array( 'info', __( 'Runs shell commands', 'exzalted-site-rescuer' ), '/\b(?:shell_exec|passthru|proc_open|popen|pcntl_exec)\s*\(/i' ),
			array( 'warning', __( 'Hidden eval with error suppression', 'exzalted-site-rescuer' ), '/@eval\s*\(/i' ),
			array( 'warning', __( 'goto-based obfuscation', 'exzalted-site-rescuer' ), '/(?:goto\s+[a-zA-Z0-9_]{4,}\s*;\s*){8,}/' ),
			array( 'warning', __( 'Compressed inline payload', 'exzalted-site-rescuer' ), '/gz(?:inflate|uncompress|decode)\s*\(\s*base64_decode\s*\(/i' ),
			array( 'warning', __( 'Accepts arbitrary file uploads', 'exzalted-site-rescuer' ), '/move_uploaded_file\s*\(\s*\$_FILES/i' ),
			array( 'warning', __( 'Extremely long line of code', 'exzalted-site-rescuer' ), '/^.{12000,}$/m' ),
		);
		$cache = apply_filters( 'site_rescuer_signatures', $sigs, 'php' );
		return $cache;
	}

	/**
	 * JavaScript signatures.
	 *
	 * @return array
	 */
	public static function js() {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}
		$sigs  = array(
			array( 'critical', __( 'Runs a character-code payload', 'exzalted-site-rescuer' ), '/eval\s*\(\s*String\.fromCharCode\s*\(/i' ),
			array( 'critical', __( 'Writes a decoded payload into the page', 'exzalted-site-rescuer' ), '/document\.write\s*\(\s*(?:unescape|atob|decodeURIComponent)\s*\(/i' ),
			array( 'critical', __( 'Script loader hidden in character codes', 'exzalted-site-rescuer' ), '/String\.fromCharCode\s*\((?:\s*\d+\s*,){40,}/' ),
			array( 'critical', __( 'Redirects visitors to a hidden address', 'exzalted-site-rescuer' ), '/(?:document\.location|window\.location(?:\.href)?)\s*=\s*(?:atob|String\.fromCharCode|unescape)\s*\(/i' ),
			array( 'critical', __( 'Hides JavaScript eval/atob calls in hex', 'exzalted-site-rescuer' ), '/\\\\x61\\\\x74\\\\x6f\\\\x62|\\\\x65\\\\x76\\\\x61\\\\x6c/i' ),
			array( 'warning', __( 'eval(atob(...))', 'exzalted-site-rescuer' ), '/eval\s*\(\s*atob\s*\(/i' ),
		);
		$cache = apply_filters( 'site_rescuer_signatures', $sigs, 'js' );
		return $cache;
	}

	/**
	 * .htaccess signatures.
	 *
	 * @return array
	 */
	public static function htaccess() {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}
		$sigs  = array(
			array( 'critical', __( 'auto_prepend/append_file injection', 'exzalted-site-rescuer' ), '/php_value\s+auto_(?:prepend|append)_file/i' ),
			array( 'critical', __( 'Redirects search-engine visitors to spam', 'exzalted-site-rescuer' ), '/RewriteCond\s+%\{HTTP_(?:REFERER|USER_AGENT)\}[^\n]*(?:google|bing|yahoo|yandex)[\s\S]{0,300}RewriteRule[^\n]*https?:\/\//i' ),
			array( 'critical', __( 'Makes images or text files run as PHP', 'exzalted-site-rescuer' ), '/(?:AddType|AddHandler|SetHandler)[^\n]*(?:php|x-httpd)[^\n]*(?:\.jpg|\.png|\.gif|\.ico|\.txt|\.css)/i' ),
			array( 'warning', __( 'Changes the PHP handler', 'exzalted-site-rescuer' ), '/(?:AddHandler|SetHandler|AddType)\s+[^\n]*(?:php|x-httpd)/i' ),
		);
		$cache = apply_filters( 'site_rescuer_signatures', $sigs, 'htaccess' );
		return $cache;
	}

	/**
	 * .user.ini / php.ini signatures.
	 *
	 * @return array
	 */
	public static function ini() {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}
		$sigs  = array(
			array( 'critical', __( 'auto_prepend_file in PHP settings', 'exzalted-site-rescuer' ), '/auto_(?:prepend|append)_file\s*=\s*\S/i' ),
		);
		$cache = apply_filters( 'site_rescuer_signatures', $sigs, 'ini' );
		return $cache;
	}

	/**
	 * Database content signatures.
	 *
	 * @return array
	 */
	public static function db() {
		static $cache = null;
		if ( null !== $cache ) {
			return $cache;
		}
		$sigs  = array(
			array( 'critical', __( 'Obfuscated injected script', 'exzalted-site-rescuer' ), '#<script[^>]*>[^<]{0,4000}?(?:eval\s*\(|String\.fromCharCode|atob\s*\(|document\.write\s*\(\s*unescape|\\\\x[0-9a-f]{2}\\\\x[0-9a-f]{2}\\\\x)[\s\S]{0,8000}?</script>#i' ),
			array( 'critical', __( 'Hidden iframe', 'exzalted-site-rescuer' ), '#<iframe[^>]+(?:display\s*:\s*none|visibility\s*:\s*hidden|width\s*=\s*["\']?[01]["\'\s>]|height\s*=\s*["\']?[01]["\'\s>])[^>]*>(?:\s*</iframe>)?#i' ),
			array( 'critical', __( 'Script from a malware traffic network', 'exzalted-site-rescuer' ), '#<script[^>]+src\s*=\s*["\']?https?://[^"\'>\s]*(?:\.(?:tk|ml|ga|cf|gq|top|xyz|click)/|/(?:tds|jquery\.min\.php|track\.php|stat\.js\?|lib\.js\?ver)|[a-z0-9]{20,}\.(?:com|net|org)/)[^>]*>\s*</script>#i' ),
			array( 'critical', __( 'PHP code stored in content', 'exzalted-site-rescuer' ), '#<\?php[\s\S]{0,300}?(?:eval|base64_decode|assert)\s*\(#i' ),
			array( 'critical', __( 'Encoded PHP code stored in the database', 'exzalted-site-rescuer' ), '#PD9waHA[A-Za-z0-9+/=]{40,}#' ),
			array( 'warning', __( 'External script in content', 'exzalted-site-rescuer' ), '#<script[^>]+src\s*=\s*["\']?https?://#i' ),
			array( 'warning', __( 'Hidden link block (SEO spam)', 'exzalted-site-rescuer' ), '#<(?:div|span|p)[^>]+style\s*=\s*["\'][^"\']*(?:display\s*:\s*none|left\s*:\s*-\d{3,}px|position\s*:\s*absolute[^"\']*top\s*:\s*-\d{3,})[^"\']*["\'][^>]*>[\s\S]{0,2000}?<a\s#i' ),
		);
		$cache = apply_filters( 'site_rescuer_signatures', $sigs, 'db' );
		return $cache;
	}

	/**
	 * Run a signature set.
	 *
	 * A signature's pattern may be a single regex or a list of regexes that must all match
	 * (the reported offset is the first pattern's). An optional fourth element limits the
	 * signature to paths containing that folder name (for example "mu-plugins").
	 *
	 * @param array  $set     Signatures.
	 * @param string $content Content.
	 * @param string $path    Optional relative path, for location-specific signatures.
	 * @return array List of array( severity, title, offset ).
	 */
	public static function match( $set, $content, $path = '' ) {
		$hits = array();
		foreach ( $set as $sig ) {
			if ( ! empty( $sig[3] ) && false === strpos( '/' . $path, '/' . $sig[3] . '/' ) ) {
				continue;
			}
			$patterns = (array) $sig[2];
			$offset   = null;
			foreach ( $patterns as $n => $re ) {
				if ( ! preg_match( $re, $content, $m, PREG_OFFSET_CAPTURE ) ) {
					$offset = null;
					break;
				}
				if ( 0 === $n ) {
					$offset = $m[0][1];
				}
			}
			if ( null !== $offset ) {
				$hits[] = array( $sig[0], $sig[1], $offset );
			}
		}
		return $hits;
	}

	/**
	 * Has the content any critical hit for this set?
	 *
	 * @param array  $set     Signatures.
	 * @param string $content Content.
	 * @return bool
	 */
	public static function has_critical( $set, $content ) {
		foreach ( self::match( $set, $content ) as $h ) {
			if ( 'critical' === $h[0] ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Pick the signature set for a file name.
	 *
	 * @param string $path Path.
	 * @return array
	 */
	public static function set_for( $path ) {
		$base = strtolower( basename( $path ) );
		if ( '.htaccess' === $base ) {
			return self::htaccess();
		}
		if ( '.user.ini' === $base || 'php.ini' === $base ) {
			return self::ini();
		}
		if ( preg_match( '/\.(?:js|mjs)$/', $base ) ) {
			return self::js();
		}
		return self::php();
	}
}
