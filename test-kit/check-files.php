<?php
/**
 * Cielo License conformance test kit, part 1: checks a plugin's files against the
 * integration standard (docs/STANDARD.md). Needs PHP 7.4+, no WordPress.
 *
 *     php test-kit/check-files.php path/to/acme-widgets
 *
 * Prints PASS, WARN or FAIL per rule and exits 1 when anything fails.
 *
 * @package Cielo_License_Test_Kit
 */

// phpcs:disable -- A command-line tool, not WordPress code.
if ( 'cli' !== PHP_SAPI ) {
	exit;
}
$dir = isset( $argv[1] ) ? rtrim( $argv[1], '/' ) : '';
if ( '' === $dir || ! is_dir( $dir ) ) {
	fwrite( STDERR, "usage: php check-files.php <plugin folder>\n" );
	exit( 2 );
}
$dir    = realpath( $dir );
$counts = array( 'PASS' => 0, 'WARN' => 0, 'FAIL' => 0 );
function say( $result, $rule, $why = '' ) {
	global $counts;
	$counts[ $result ]++;
	echo $result . ' ' . $rule . ( '' !== $why && 'PASS' !== $result ? ': ' . $why : '' ) . "\n";
}
function rule( $ok, $rule, $why = '', $else = 'FAIL' ) {
	say( $ok ? 'PASS' : $else, $rule, $why );
	return (bool) $ok;
}
/** PHP source without comments, so a line that is only mentioned does not count. */
function code( $file ) {
	$out = '';
	foreach ( token_get_all( (string) file_get_contents( $file ) ) as $t ) {
		$out .= is_array( $t ) ? ( in_array( $t[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ? ' ' : $t[1] ) : $t;
	}
	return $out;
}
function sdk_version( $loader ) {
	return is_readable( $loader ) && preg_match( "/version_compare\( '(\d+\.\d+\.\d+)', \\\$GLOBALS/", (string) file_get_contents( $loader ), $m ) ? $m[1] : '';
}

/* The main file: the one with a Plugin Name header. */
$main = '';
foreach ( glob( $dir . '/*.php' ) as $file ) {
	if ( preg_match( '/^[ \t\/*#@]*Plugin Name:\s*\S/mi', (string) file_get_contents( $file, false, null, 0, 8192 ) ) ) {
		$main = $file;
		break;
	}
}
if ( ! rule( '' !== $main, 'main plugin file found' ) ) {
	exit( 1 );
}
$header = (string) file_get_contents( $main, false, null, 0, 8192 );
$code   = code( $main );

/* Section 2: the SDK folder, unchanged. */
$sdk     = $dir . '/cielo-license';
$repo    = dirname( __DIR__ );
$sources = array(
	'cielo-license.php'              => $repo . '/sdk/cielo-license.php',
	'class-cielo-license-sdk.php'    => $repo . '/sdk/class-cielo-license-sdk.php',
	'class-cielo-license-client.php' => $repo . '/examples/license-client/class-cielo-license-client.php',
);
$missing = array();
foreach ( $sources as $name => $source ) {
	if ( ! is_readable( $sdk . '/' . $name ) ) {
		$missing[] = $name;
	}
}
if ( rule( ! $missing, 'ships the SDK in cielo-license/', 'missing ' . implode( ', ', $missing ) ) ) {
	$theirs = sdk_version( $sdk . '/cielo-license.php' );
	$ours   = sdk_version( $sources['cielo-license.php'] );
	rule( '' !== $theirs && version_compare( $theirs, '1.2.0', '>=' ), 'SDK is 1.2.0 or later', 'it is ' . ( $theirs ? $theirs : 'unknown' ) );
	if ( $theirs === $ours && '' !== $ours ) {
		$changed = array();
		foreach ( $sources as $name => $source ) {
			if ( str_replace( "\r\n", "\n", (string) file_get_contents( $sdk . '/' . $name ) ) !== str_replace( "\r\n", "\n", (string) file_get_contents( $source ) ) ) {
				$changed[] = $name;
			}
		}
		rule( ! $changed, "SDK $theirs is unchanged", 'changed: ' . implode( ', ', $changed ) );
	} else {
		say( 'WARN', 'SDK is unchanged', "not compared: the plugin ships $theirs, this kit has $ours" );
	}
}

/* Section 3: cielo-license.json. */
$json   = is_readable( $dir . '/cielo-license.json' ) ? json_decode( (string) file_get_contents( $dir . '/cielo-license.json' ), true ) : null;
$slug   = '';
$keys   = array();
if ( rule( is_array( $json ), 'cielo-license.json is next to the main file and is valid JSON' ) ) {
	$slug   = isset( $json['slug'] ) && is_string( $json['slug'] ) ? $json['slug'] : '';
	$client = isset( $json['client'] ) && is_array( $json['client'] ) ? $json['client'] : array();
	rule( (bool) preg_match( '/^[a-z0-9\-]+$/', $slug ), 'slug is lower case letters, digits and -', "it is \"$slug\"" );
	rule( basename( $dir ) === $slug, 'slug is the plugin\'s folder name', "folder \"" . basename( $dir ) . "\", slug \"$slug\"", 'WARN' );
	rule( ! empty( $json['name'] ), 'name is set' );
	$servers = isset( $client['servers'] ) && is_array( $client['servers'] ) ? $client['servers'] : array();
	rule( $servers && $servers === array_filter( $servers, function ( $s ) { return is_string( $s ) && 0 === strpos( $s, 'https://' ); } ), 'client.servers lists https addresses' );
	rule( count( $servers ) > 1, 'client.servers has a fallback address', 'only one address', 'WARN' );
	$public = isset( $client['public_keys'] ) && is_array( $client['public_keys'] ) ? $client['public_keys'] : array();
	$bad    = ! $public;
	foreach ( $public as $kid => $key ) {
		$raw = is_string( $key ) ? base64_decode( $key, true ) : false;
		$bad = $bad || false === $raw || 32 !== strlen( $raw ) || substr( hash( 'sha256', $raw ), 0, 16 ) !== (string) $kid;
	}
	rule( ! $bad, 'client.public_keys holds the store\'s keys under their own ids' );
	$keys = isset( $client['premium_features'] ) ? $client['premium_features'] : array();
	$good = is_array( $keys );
	foreach ( $good ? $keys : array() as $key ) {
		$good = $good && is_string( $key ) && preg_match( '/^[a-z0-9]+(-[a-z0-9]+)*$/', $key );
	}
	rule( $good, 'client.premium_features is a list of keys (lower case, digits, -)' );
	$keys = $good ? $keys : array();
	rule( ! $keys || ( ! empty( $client['premium_off'] ) && is_string( $client['premium_off'] ) ), 'client.premium_off says what "off" means' );
	rule( ! isset( $client['closed_off'] ) || is_string( $client['closed_off'] ), 'client.closed_off is one sentence, or left out' );
	rule( ! isset( $client['local_mode'] ) || in_array( $client['local_mode'], array( 'full', 'free' ), true ), 'client.local_mode is full or free' );
	rule( ! preg_match( '/CIELO-[A-Z0-9]{20}|"(updates_end|license_key|secret)"/i', (string) file_get_contents( $dir . '/cielo-license.json' ) ), 'no license key, Support ends date or secret in it' );
}

/* Section 4: registering. */
rule( (bool) preg_match( '/^[ \t\/*#@]*Update URI:\s*https?:\/\/\S+/mi', $header ), 'Update URI in the header' );
rule( (bool) preg_match( '/^[ \t\/*#@]*Version:\s*\d/mi', $header ), 'Version in the header' );
rule( 1 === preg_match_all( '/\bcielo_license_register\s*\(/', $code ), 'the main file calls cielo_license_register() once' );
rule( false !== strpos( $code, 'cielo-license/cielo-license.php' ), 'the main file loads cielo-license/cielo-license.php' );
rule( ! preg_match( '/cielo_license_register\s*\([^;]*[\'"](servers?|public_keys)[\'"]\s*=>/s', $code ), 'the store\'s address and key are not overridden in code' );

/* Section 9: uninstall. */
$uninstall = is_readable( $dir . '/uninstall.php' ) ? code( $dir . '/uninstall.php' ) : '';
rule( (bool) preg_match( '/\bcielo_license_uninstall\s*\(/', $uninstall ), 'uninstall.php frees the license (cielo_license_uninstall)' );

/* Sections 1, 5, 6, 8: only the SDK talks to the store or reads the license. */
$found = array( 'api' => array(), 'option' => array(), 'client' => array(), 'updater' => array() );
$asked = array();
$loose = array();
$stops = false; // Whether it asks cielo_license_stopped().
$option = str_replace( '-', '_', $slug ) . '_license';
$walk   = new RecursiveIteratorIterator(
	new RecursiveCallbackFilterIterator(
		new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
		function ( $f ) use ( $sdk ) {
			return $f->getPathname() !== $sdk && ! in_array( $f->getFilename(), array( '.git', 'node_modules', 'tests', 'test' ), true );
		}
	)
);
foreach ( $walk as $f ) {
	if ( 'php' !== strtolower( $f->getExtension() ) || 'cielo-license-probes.php' === $f->getFilename() ) {
		continue;
	}
	$text = code( $f->getPathname() );
	$name = substr( $f->getPathname(), strlen( $dir ) + 1 );
	if ( false !== strpos( $text, 'cielo-licenses/v1' ) ) {
		$found['api'][] = $name;
	}
	if ( '' !== $slug && preg_match( '/\b(get|update|add|delete)_(site_)?option\s*\(\s*[\'"]' . preg_quote( $option, '/' ) . '(_offers|_terms|_moves|_reach)?[\'"]/', $text ) ) {
		$found['option'][] = $name;
	}
	if ( preg_match( '/class\s+\w*License_Client\b/', $text ) ) {
		$found['client'][] = $name;
	}
	if ( preg_match( '/pre_set_site_transient_update_plugins|site_transient_update_plugins|upgrader_pre_download/', $text ) ) {
		$found['updater'][] = $name;
	}
	$stops = $stops || preg_match( '/\bcielo_license_stopped\s*\(/', $text );
	if ( preg_match_all( '/\bcielo_license_allowed\s*\(\s*([^,()]+),\s*([^,()]+)\)/', $text, $m, PREG_SET_ORDER ) ) {
		foreach ( $m as $call ) {
			if ( preg_match( '/^[\'"]([^\'"]+)[\'"]$/', trim( $call[2] ), $k ) ) {
				$asked[ $k[1] ] = true;
			} else {
				$loose[] = $name;
			}
		}
	}
}
rule( ! $found['api'], 'no other code calls the license server', implode( ', ', $found['api'] ) );
rule( ! $found['option'], 'no other code reads the saved license', implode( ', ', $found['option'] ) );
rule( ! $found['client'], 'no second license client', implode( ', ', $found['client'] ) );
rule( ! $found['updater'], 'no second updater', implode( ', ', $found['updater'] ), 'WARN' );
$undeclared = array_diff( array_keys( $asked ), $keys );
rule( ! $undeclared, 'every feature asked about is in client.premium_features', implode( ', ', $undeclared ) );
$unused = array_diff( $keys, array_keys( $asked ) );
if ( $unused && $loose ) {
	say( 'WARN', 'every declared feature is asked about', implode( ', ', $unused ) . ' not found; some calls in ' . implode( ', ', array_unique( $loose ) ) . ' use a variable' );
} else {
	rule( ! $unused, 'every declared feature is asked about with cielo_license_allowed()', implode( ', ', $unused ) );
}
$closed = ! empty( $json['client']['closed_off'] );
rule( $closed === (bool) $stops, 'a plugin that can stop declares client.closed_off and asks cielo_license_stopped()', $closed ? 'closed_off is set, but cielo_license_stopped() is never asked' : 'cielo_license_stopped() is asked, but client.closed_off is empty' );

/* Sections 9 and 10: readme.txt. */
$readme = is_readable( $dir . '/readme.txt' ) ? (string) file_get_contents( $dir . '/readme.txt' ) : '';
if ( rule( '' !== $readme, 'readme.txt is there' ) ) {
	foreach ( array( 'Requires at least', 'Requires PHP', 'Tested up to' ) as $field ) {
		rule( (bool) preg_match( '/^' . $field . ':\s*\d/mi', $readme ), "readme.txt has $field" );
	}
	$section = preg_match( '/^==\s*External services\s*==\s*$(.*?)(?=^==[^=]|\z)/msi', $readme, $m ) ? $m[1] : '';
	$host    = isset( $servers[0] ) && is_string( $servers[0] ) ? (string) parse_url( $servers[0], PHP_URL_HOST ) : '';
	rule( '' !== $host && false !== strpos( $section, $host ), "readme.txt names the license server under External services", '' === $section ? 'no such section' : "$host is not in it" );
	rule( false !== stripos( $section, 'system report' ), 'readme.txt says a system report is sent' );
}

echo "\n{$counts['PASS']} passed, {$counts['WARN']} warnings, {$counts['FAIL']} failed\n";
exit( $counts['FAIL'] ? 1 : 0 );
