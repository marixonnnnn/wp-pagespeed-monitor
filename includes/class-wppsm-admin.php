<?php
/**
 * Admin screens: results and settings.
 *
 * @package WPPSM
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPPSM_Admin {

	private $store;

	public function __construct( $store ) {
		$this->store = $store;
	}

	public function hooks() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_post_wppsm_save', array( $this, 'save' ) );
		add_action( 'admin_post_wppsm_run', array( $this, 'run_now' ) );
		add_action( 'admin_init', 'wppsm_schedule' );
	}

	public function menu() {
		add_menu_page( 'PageSpeed', 'PageSpeed', 'manage_options', 'wppsm', array( $this, 'results_page' ), 'dashicons-performance' );
		add_submenu_page( 'wppsm', 'PageSpeed settings', 'Settings', 'manage_options', 'wppsm-settings', array( $this, 'settings_page' ) );
	}

	private function guard( $action = '' ) {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( 'You are not allowed to do that.' );
		}
		if ( $action ) {
			check_admin_referer( $action );
		}
	}

	public function save() {
		$this->guard( 'wppsm_save' );
		$post     = wp_unslash( $_POST );
		$settings = WPPSM_Runner::settings();

		list( $urls, $rejected ) = WPPSM_Logic::parse_urls( wp_check_invalid_utf8( (string) ( $post['urls'] ?? '' ) ), home_url() );

		$settings['urls']      = array_map( 'esc_url_raw', $urls );
		$settings['threshold'] = max( 0, min( 100, (int) ( $post['threshold'] ?? 10 ) ) );
		$settings['email']     = sanitize_email( $post['email'] ?? '' );

		// A blank key field keeps the saved key.
		$key = sanitize_text_field( $post['api_key'] ?? '' );
		if ( ! empty( $post['remove_key'] ) ) {
			$settings['api_key'] = '';
		} elseif ( '' !== $key ) {
			$settings['api_key'] = $key;
		}

		update_option( 'wppsm_settings', $settings, false );
		$this->redirect( 'wppsm-settings', $rejected ? 'rejected' : 'saved' );
	}

	public function run_now() {
		$this->guard( 'wppsm_run' );
		$started = ( new WPPSM_Runner( $this->store ) )->start();
		$this->redirect( 'wppsm', $started ? 'queued' : 'not_queued' );
	}

	private function redirect( $page, $notice ) {
		wp_safe_redirect( admin_url( 'admin.php?page=' . $page . '&notice=' . $notice ) );
		exit;
	}

	private function notice() {
		$messages = array(
			'saved'      => 'Settings saved.',
			'rejected'   => 'Settings saved. Some URLs were left out: only pages on this site, up to 20.',
			'queued'     => 'Run queued.',
			'not_queued' => 'Nothing queued. Add a URL, or wait for the current test to finish.',
		);
		$code     = isset( $_GET['notice'] ) ? sanitize_key( wp_unslash( $_GET['notice'] ) ) : '';
		if ( isset( $messages[ $code ] ) ) {
			echo '<div class="notice notice-info"><p>' . esc_html( $messages[ $code ] ) . '</p></div>';
		}
	}

	public function results_page() {
		$this->guard();
		echo '<div class="wrap"><h1>PageSpeed results</h1>';
		$this->notice();
		echo '<table class="widefat striped"><thead><tr><th>Page</th><th>Device</th><th>Score</th><th>Change</th><th>LCP</th><th>Recent scores (newest first)</th><th>Last run (UTC)</th></tr></thead><tbody>';
		foreach ( WPPSM_Runner::settings()['urls'] as $url ) {
			foreach ( WPPSM_Logic::STRATEGIES as $strategy ) {
				$this->row( $url, $strategy, $this->store->history( $url, $strategy ) );
			}
		}
		echo '</tbody></table>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="wppsm_run">';
		wp_nonce_field( 'wppsm_run' );
		submit_button( 'Run now' );
		echo '</form></div>';
	}

	private function row( $url, $strategy, array $history ) {
		$latest = $history[0] ?? null;
		$scored = array_values( array_filter( array_column( $history, 'score' ), 'is_numeric' ) );
		$score  = $latest['score'] ?? null;
		$change = null === $score ? null : WPPSM_Logic::change( $score, $scored[1] ?? null );
		$lcp    = isset( $latest['lcp_ms'] ) ? number_format( $latest['lcp_ms'] / 1000, 1 ) . ' s' : 'n/a';
		$cells  = array(
			$url,
			$strategy,
			null === $score ? ( $latest['error'] ?? 'not run yet' ) : $score,
			WPPSM_Logic::format_change( $change ),
			$lcp,
			implode( ', ', $scored ),
			$latest['created_at'] ?? '',
		);
		echo '<tr>';
		foreach ( $cells as $cell ) {
			echo '<td>' . esc_html( $cell ) . '</td>';
		}
		echo '</tr>';
	}

	public function settings_page() {
		$this->guard();
		$settings = WPPSM_Runner::settings();
		echo '<div class="wrap"><h1>PageSpeed settings</h1>';
		$this->notice();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '"><input type="hidden" name="action" value="wppsm_save">';
		wp_nonce_field( 'wppsm_save' );
		echo '<table class="form-table">';
		echo '<tr><th><label for="urls">Page URLs</label></th><td><textarea id="urls" name="urls" rows="6" class="large-text">' . esc_textarea( implode( "\n", $settings['urls'] ) ) . '</textarea><p class="description">One per line, this site only.</p></td></tr>';
		echo '<tr><th><label for="api_key">API key</label></th><td>';
		if ( defined( 'WPPSM_API_KEY' ) && '' !== WPPSM_API_KEY ) {
			echo '<p>Set in wp-config.php.</p>';
		} else {
			echo '<input type="password" id="api_key" name="api_key" value="" autocomplete="new-password" class="regular-text">';
			if ( '' !== $settings['api_key'] ) {
				echo '<p class="description">Saved: ' . esc_html( WPPSM_Logic::mask_key( $settings['api_key'] ) ) . '. Leave blank to keep it.</p>';
				echo '<label><input type="checkbox" name="remove_key" value="1"> Remove saved key</label>';
			}
		}
		echo '</td></tr>';
		echo '<tr><th><label for="threshold">Alert on a drop of</label></th><td><input type="number" id="threshold" name="threshold" min="0" max="100" value="' . esc_attr( $settings['threshold'] ) . '"> points (0 turns alerts off)</td></tr>';
		echo '<tr><th><label for="email">Report email</label></th><td><input type="email" id="email" name="email" class="regular-text" value="' . esc_attr( $settings['email'] ) . '"></td></tr>';
		echo '</table>';
		submit_button();
		echo '</form></div>';
	}
}
