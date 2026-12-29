<?php
/**
 * Minimal stand-ins for the WordPress functions the plugin calls.
 */

define( 'ABSPATH', __DIR__ . '/' );

$GLOBALS['t'] = array();

function t_reset() {
	$GLOBALS['t'] = array(
		'options'   => array(),
		'mail'      => array(),
		'events'    => array(),
		'requests'  => array(),
		'responses' => array(),
		'can'       => true,
		'nonce'     => true,
	);
}

class T_Die extends Exception {}
class WP_Error {
	private $message;
	public function __construct( $code, $message ) { $this->message = $message; }
	public function get_error_message() { return $this->message; }
}

function get_option( $k, $d = false ) { return $GLOBALS['t']['options'][ $k ] ?? $d; }
function update_option( $k, $v, $autoload = null ) { $GLOBALS['t']['options'][ $k ] = $v; return true; }
function delete_option( $k ) { unset( $GLOBALS['t']['options'][ $k ] ); }
function home_url() { return 'https://example.com'; }
function admin_url( $p = '' ) { return 'https://example.com/wp-admin/' . $p; }
function wp_rand( $a, $b ) { return $a; }
function wp_mail( $to, $subject, $body ) { $GLOBALS['t']['mail'][] = compact( 'to', 'subject', 'body' ); return true; }
function is_email( $e ) { return (bool) filter_var( $e, FILTER_VALIDATE_EMAIL ); }
function wp_schedule_single_event( $time, $hook ) { $GLOBALS['t']['events'][ $hook ] = $time - time(); }
function wp_clear_scheduled_hook( $hook ) { unset( $GLOBALS['t']['events'][ $hook ] ); }
function add_query_arg( array $args, $url ) {
	$pairs = array();
	foreach ( $args as $k => $v ) {
		$pairs[] = "$k=$v";
	}
	return $url . '?' . implode( '&', $pairs );
}
function wp_remote_get( $url, $args ) {
	$GLOBALS['t']['requests'][] = compact( 'url', 'args' );
	return array_shift( $GLOBALS['t']['responses'] );
}
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function wp_remote_retrieve_response_code( $r ) { return $r['code']; }
function wp_remote_retrieve_body( $r ) { return $r['body']; }

function current_user_can( $cap ) { return $GLOBALS['t']['can']; }
function check_admin_referer( $action ) { if ( ! $GLOBALS['t']['nonce'] ) { throw new T_Die( 'nonce' ); } }
function wp_die( $m ) { throw new T_Die( $m ); }
function wp_nonce_field( $a ) { echo '<input type="hidden" name="_wpnonce" value="test">'; }
function submit_button( $label = 'Save' ) { echo '<button>' . $label . '</button>'; }
function wp_unslash( $v ) { return $v; }
function wp_check_invalid_utf8( $v ) { return $v; }
function sanitize_text_field( $v ) { return trim( strip_tags( $v ) ); }
function sanitize_email( $v ) { return (string) filter_var( $v, FILTER_SANITIZE_EMAIL ); }
function sanitize_key( $v ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( $v ) ); }
function esc_url_raw( $v ) { return $v; }
function esc_url( $v ) { return htmlspecialchars( $v, ENT_QUOTES ); }
function esc_html( $v ) { return htmlspecialchars( (string) $v, ENT_QUOTES ); }
function esc_attr( $v ) { return esc_html( $v ); }
function esc_textarea( $v ) { return esc_html( $v ); }
// Stops the request where the real code would redirect and exit.
function wp_safe_redirect( $url ) { throw new T_Die( 'redirect ' . $url ); }

/** In-memory replacement for WPPSM_Store. */
class T_Store {
	public $rows   = array();
	public $locked = false;
	public $pruned = null;
	public function lock( $ttl ) { if ( $this->locked ) { return false; } $this->locked = true; return 'token'; }
	public function unlock( $token ) { $this->locked = false; }
	public function prune( $days ) { $this->pruned = $days; }
	public function insert( array $row ) { $this->rows[] = $row + array( 'score' => null, 'created_at' => '2026-01-01 00:00:00' ); }
	public function history( $url, $strategy, $limit = 10 ) {
		$found = array_filter( $this->rows, function ( $r ) use ( $url, $strategy ) { return $r['url'] === $url && $r['strategy'] === $strategy; } );
		return array_slice( array_reverse( array_values( $found ) ), 0, $limit );
	}
	public function previous_score( $url, $strategy ) {
		foreach ( $this->history( $url, $strategy, 100 ) as $row ) {
			if ( null !== $row['score'] ) {
				return $row['score'];
			}
		}
		return null;
	}
}
