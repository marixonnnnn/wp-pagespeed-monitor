<?php
/**
 * Run with: php tests/run.php
 * No WordPress, database or network is used.
 */

error_reporting( E_ALL );
set_error_handler( function ( $no, $message, $file, $line ) { throw new ErrorException( $message, 0, $no, $file, $line ); } );

require __DIR__ . '/stubs.php';
foreach ( array( 'logic', 'store', 'runner', 'admin' ) as $name ) {
	require __DIR__ . "/../includes/class-wppsm-$name.php";
}

$passed = 0;
$failed = 0;
function check( $label, $ok ) {
	global $passed, $failed;
	if ( $ok ) {
		++$passed;
	} else {
		++$failed;
		echo "FAIL: $label\n";
	}
}

$fixture = file_get_contents( __DIR__ . '/fixtures/psi-response.json' );
$ok      = array( 'code' => 200, 'body' => $fixture );
$home    = 'https://example.com';
$page    = 'https://example.com/';

function setup( array $settings = array() ) {
	t_reset();
	update_option( 'wppsm_settings', $settings + array( 'urls' => array( 'https://example.com/' ), 'api_key' => 'SECRET-KEY-1234', 'threshold' => 10, 'email' => 'reports@example.com' ) );
	$store = new T_Store();
	return array( $store, new WPPSM_Runner( $store ) );
}

// Same-site rule.
foreach ( array( 'https://example.com/a', 'http://EXAMPLE.com/', 'https://example.com/a?b=%20' ) as $url ) {
	check( "accepts $url", WPPSM_Logic::is_same_site( $url, $home ) );
}
foreach ( array( 'https://other.example.org/', 'https://example.com.evil.test/', 'https://user@example.com/', 'ftp://example.com/', 'https://example.com:8080/', '/relative' ) as $url ) {
	check( "rejects $url", ! WPPSM_Logic::is_same_site( $url, $home ) );
}
check( 'subdirectory inside', WPPSM_Logic::is_same_site( 'https://example.com/blog/x', 'https://example.com/blog' ) );
check( 'subdirectory outside', ! WPPSM_Logic::is_same_site( 'https://example.com/blogger', 'https://example.com/blog' ) );
check( 'dot segments', ! WPPSM_Logic::is_same_site( 'https://example.com/blog/../x', 'https://example.com/blog' ) );
list( $good, $bad ) = WPPSM_Logic::parse_urls( "https://example.com/a#top\r\nhttps://example.com/a\n\nhttps://example.org/\n<b>", $home );
check( 'parse_urls dedupes and rejects', array( 'https://example.com/a' ) === $good && 2 === count( $bad ) );
list( $good, $bad ) = WPPSM_Logic::parse_urls( implode( "\n", array_map( function ( $i ) { return "https://example.com/$i"; }, range( 1, 25 ) ) ), $home );
check( 'url limit', 20 === count( $good ) && 5 === count( $bad ) );

// Parsing and comparisons.
$data = WPPSM_Logic::parse_response( $fixture );
check( 'score', 82 === $data['score'] );
check( 'metrics', 2400.0 === $data['lcp_ms'] && 0.05 === $data['cls'] );
check( 'bad json', null === WPPSM_Logic::parse_response( '<html>' ) );
check( 'retryable', WPPSM_Logic::is_retryable( 429 ) && WPPSM_Logic::is_retryable( 503 ) && ! WPPSM_Logic::is_retryable( 400 ) );
check( 'backoff', 60 === WPPSM_Logic::retry_delay( 1 ) && 120 === WPPSM_Logic::retry_delay( 2 ) );
check( 'drop at threshold', WPPSM_Logic::is_drop( 80, 90, 10 ) );
check( 'no drop below threshold', ! WPPSM_Logic::is_drop( 81, 90, 10 ) );
check( 'no drop without history or threshold', ! WPPSM_Logic::is_drop( 10, null, 10 ) && ! WPPSM_Logic::is_drop( 10, 90, 0 ) );
check( 'redact', false === strpos( WPPSM_Logic::redact( 'fail ?key=abc123&x=1 SECRET', 'SECRET' ), 'SECRET' ) );

// A full run: one test per tick, alert on a drop, summary at the end.
list( $store, $runner ) = setup();
$store->insert( array( 'url' => $page, 'strategy' => 'mobile', 'score' => 95, 'error' => '' ) );
$GLOBALS['t']['responses'] = array( $ok, $ok );
check( 'start', $runner->start() && 90 === $store->pruned && 2 === count( get_option( 'wppsm_queue' )['jobs'] ) );
$runner->tick();
check( 'one request per tick', 1 === count( $GLOBALS['t']['requests'] ) && isset( $GLOBALS['t']['events']['wppsm_tick'] ) );
check( 'alert sent', 1 === count( $GLOBALS['t']['mail'] ) && false !== strpos( $GLOBALS['t']['mail'][0]['body'], 'from 95 to 82' ) );
$runner->tick();
check( 'summary sent', 2 === count( $GLOBALS['t']['mail'] ) && false !== strpos( $GLOBALS['t']['mail'][1]['body'], '[desktop] score 82 (change n/a)' ) );
check( 'queue drained', ! get_option( 'wppsm_queue' )['jobs'] && ! isset( $GLOBALS['t']['events']['wppsm_tick'] ) );
check( 'timeout set', 90 === $GLOBALS['t']['requests'][0]['args']['timeout'] );
check( 'lock released', ! $store->locked );

// Lock held by another process.
list( $store, $runner ) = setup();
$runner->start();
$store->locked = true;
$runner->tick();
check( 'locked tick sends nothing', ! $GLOBALS['t']['requests'] && 60 === $GLOBALS['t']['events']['wppsm_tick'] );
check( 'locked start refused', ! $runner->start() );

// Retry, then give up.
list( $store, $runner ) = setup();
$busy                      = array( 'code' => 429, 'body' => '' );
$GLOBALS['t']['responses'] = array( $busy, array( 'code' => 500, 'body' => '' ), $busy );
$runner->start();
$runner->tick();
check( 'first retry delay', 60 === $GLOBALS['t']['events']['wppsm_tick'] && ! $store->rows );
$runner->tick();
check( 'second retry delay', 120 === $GLOBALS['t']['events']['wppsm_tick'] );
$runner->tick();
check( 'gives up after three', 1 === count( $store->rows ) && 'HTTP 429' === $store->rows[0]['error'] );

// A 400 is not retried, and the key never reaches storage or email.
list( $store, $runner ) = setup();
$GLOBALS['t']['responses'] = array( array( 'code' => 400, 'body' => '' ), new WP_Error( 'x', 'timeout for ?key=SECRET-KEY-1234' ), new WP_Error( 'x', 'timeout SECRET-KEY-1234' ), new WP_Error( 'x', 'timeout SECRET-KEY-1234' ) );
$runner->start();
for ( $i = 0; $i < 4; $i++ ) {
	$runner->tick();
}
check( '400 saved at once', 'HTTP 400' === $store->rows[0]['error'] );
check( 'key redacted', 2 === count( $store->rows ) && false === strpos( serialize( array( $store->rows, $GLOBALS['t']['mail'] ) ), 'SECRET-KEY' ) );

// A request that keeps dying is dropped.
list( $store, $runner ) = setup();
$runner->start();
$queue                        = get_option( 'wppsm_queue' );
$queue['jobs'][0]['attempts'] = 3;
update_option( 'wppsm_queue', $queue );
$runner->tick();
check( 'dead job dropped', ! $GLOBALS['t']['requests'] && 1 === count( $store->rows ) );

list( $store, $runner ) = setup( array( 'urls' => array( 'https://example.org/' ) ) );
check( 'off-site saved url is not run', ! $runner->start() );

// Admin screens.
list( $store )  = setup( array( 'urls' => array( 'https://example.com/?a=1&b=2' ) ) );
$admin          = new WPPSM_Admin( $store );
function capture( callable $fn ) {
	ob_start();
	try {
		$fn();
	} catch ( T_Die $e ) {
		ob_end_clean();
		return $e->getMessage();
	}
	return ob_get_clean();
}
$html = capture( array( $admin, 'settings_page' ) );
check( 'key masked', false === strpos( $html, 'SECRET-KEY' ) && false !== strpos( $html, '****1234' ) );
check( 'urls escaped', false !== strpos( $html, 'a=1&amp;b=2' ) );
$store->insert( array( 'url' => 'https://example.com/?a=1&b=2', 'strategy' => 'mobile', 'score' => 70, 'error' => '' ) );
$store->insert( array( 'url' => 'https://example.com/?a=1&b=2', 'strategy' => 'mobile', 'score' => 75, 'error' => '' ) );
$html = capture( array( $admin, 'results_page' ) );
check( 'change and history shown', false !== strpos( $html, '<td>+5</td>' ) && false !== strpos( $html, '75, 70' ) );

$_POST = array( 'urls' => "https://example.com/%C3%A9\nhttps://example.org/", 'threshold' => '500', 'email' => 'new@example.com', 'api_key' => '' );
check( 'save redirects with warning', false !== strpos( capture( array( $admin, 'save' ) ), 'notice=rejected' ) );
$saved = get_option( 'wppsm_settings' );
check( 'save cleans input', array( 'https://example.com/%C3%A9' ) === $saved['urls'] && 100 === $saved['threshold'] );
check( 'blank key kept', 'SECRET-KEY-1234' === $saved['api_key'] );
$_POST['remove_key'] = '1';
capture( array( $admin, 'save' ) );
check( 'key removed', '' === get_option( 'wppsm_settings' )['api_key'] );
$GLOBALS['t']['nonce'] = false;
check( 'bad nonce blocked', 'nonce' === capture( array( $admin, 'save' ) ) );
$GLOBALS['t']['can'] = false;
foreach ( array( 'save', 'run_now', 'results_page', 'settings_page' ) as $method ) {
	check( "capability checked in $method", 'You are not allowed to do that.' === capture( array( $admin, $method ) ) );
}

// The constant wins over the option. Defined last because it cannot be undone.
setup();
define( 'WPPSM_API_KEY', 'CONSTANT-KEY' );
check( 'constant preferred', 'CONSTANT-KEY' === WPPSM_Runner::api_key() );

echo "$passed passed, $failed failed\n";
exit( $failed ? 1 : 0 );
