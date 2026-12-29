<?php
/**
 * Runs the queued tests, one per cron event.
 *
 * @package WPPSM
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPPSM_Runner {

	const DAILY_HOOK     = 'wppsm_daily';
	const TICK_HOOK      = 'wppsm_tick';
	const ENDPOINT       = 'https://www.googleapis.com/pagespeedonline/v5/runPagespeed';
	const TIMEOUT        = 90;
	const LOCK_TTL       = 300;
	const RETENTION_DAYS = 90;

	private $store;

	public function __construct( $store ) {
		$this->store = $store;
	}

	public static function settings() {
		$saved = get_option( 'wppsm_settings', array() );
		return array_merge(
			array(
				'urls'      => array(),
				'api_key'   => '',
				'threshold' => 10,
				'email'     => get_option( 'admin_email', '' ),
			),
			is_array( $saved ) ? $saved : array()
		);
	}

	/** The wp-config constant wins over the saved option. */
	public static function api_key() {
		if ( defined( 'WPPSM_API_KEY' ) && '' !== WPPSM_API_KEY ) {
			return (string) WPPSM_API_KEY;
		}
		return (string) self::settings()['api_key'];
	}

	/** Queues a new run. */
	public function start() {
		$token = $this->store->lock( self::LOCK_TTL );
		if ( false === $token ) {
			return false;
		}
		try {
			$this->store->prune( self::RETENTION_DAYS );
			// Saved URLs are checked again in case the site address has changed.
			list( $urls ) = WPPSM_Logic::parse_urls( implode( "\n", self::settings()['urls'] ), home_url() );
			if ( ! $urls ) {
				return false;
			}
			update_option(
				'wppsm_queue',
				array(
					'run_id'  => gmdate( 'YmdHis' ) . '-' . wp_rand( 1000, 9999 ),
					'jobs'    => WPPSM_Logic::build_jobs( $urls ),
					'results' => array(),
				),
				false
			);
			$this->schedule_tick( 5 );
			return true;
		} finally {
			$this->store->unlock( $token );
		}
	}

	/** Runs the first job in the queue. */
	public function tick() {
		$token = $this->store->lock( self::LOCK_TTL );
		if ( false === $token ) {
			$this->schedule_tick( 60 );
			return;
		}
		try {
			$this->run_next();
		} finally {
			$this->store->unlock( $token );
		}
	}

	private function run_next() {
		$queue = get_option( 'wppsm_queue' );
		if ( empty( $queue['jobs'] ) ) {
			return;
		}
		$job = $queue['jobs'][0];

		// Count the attempt and book a fallback event first, so a fatal error cannot stall or loop the run.
		$queue['jobs'][0]['attempts'] = ++$job['attempts'];
		update_option( 'wppsm_queue', $queue, false );
		$this->schedule_tick( self::LOCK_TTL + 60 );

		if ( $job['attempts'] > WPPSM_Logic::MAX_ATTEMPTS ) {
			$result = array(
				'code'  => -1,
				'data'  => null,
				'error' => 'Gave up: the request never finished.',
			);
		} else {
			$result = $this->request( $job['url'], $job['strategy'] );
		}

		if ( null === $result['data'] && WPPSM_Logic::is_retryable( $result['code'] ) && $job['attempts'] < WPPSM_Logic::MAX_ATTEMPTS ) {
			$this->schedule_tick( WPPSM_Logic::retry_delay( $job['attempts'] ) );
			return;
		}

		$queue['results'][] = $this->record( $queue['run_id'], $job, $result );
		array_shift( $queue['jobs'] );
		update_option( 'wppsm_queue', $queue, false );

		if ( $queue['jobs'] ) {
			$this->schedule_tick( 5 );
			return;
		}
		wp_clear_scheduled_hook( self::TICK_HOOK );
		$this->mail( 'PageSpeed daily summary', WPPSM_Logic::summary_body( $queue['results'] ) );
	}

	private function request( $url, $strategy ) {
		$key  = self::api_key();
		$args = array(
			'url'      => rawurlencode( $url ),
			'strategy' => $strategy,
			'category' => 'performance',
		);
		if ( '' !== $key ) {
			$args['key'] = rawurlencode( $key );
		}
		if ( function_exists( 'set_time_limit' ) ) {
			set_time_limit( self::TIMEOUT + 30 );
		}
		$response = wp_remote_get( add_query_arg( $args, self::ENDPOINT ), array( 'timeout' => self::TIMEOUT ) );
		$code     = 0;
		$data     = null;
		if ( is_wp_error( $response ) ) {
			$error = $response->get_error_message();
		} else {
			$code  = (int) wp_remote_retrieve_response_code( $response );
			$data  = 200 === $code ? WPPSM_Logic::parse_response( wp_remote_retrieve_body( $response ) ) : null;
			$error = 200 === $code ? 'No score in the response.' : 'HTTP ' . $code;
		}
		return array(
			'code'  => $code,
			'data'  => $data,
			'error' => null === $data ? substr( WPPSM_Logic::redact( $error, $key ), 0, 255 ) : '',
		);
	}

	/** Saves a finished job and sends the alert if the score dropped. */
	private function record( $run_id, array $job, array $result ) {
		$previous = $this->store->previous_score( $job['url'], $job['strategy'] );
		$row      = array(
			'run_id'   => $run_id,
			'url'      => $job['url'],
			'strategy' => $job['strategy'],
			'error'    => $result['error'],
		);
		if ( null !== $result['data'] ) {
			$row += $result['data'];
		}
		$this->store->insert( $row );

		$score = $result['data']['score'] ?? null;
		if ( WPPSM_Logic::is_drop( $score, $previous, (int) self::settings()['threshold'] ) ) {
			$this->mail(
				'PageSpeed alert: score dropped',
				sprintf( "%s [%s] fell from %d to %d.\n", $job['url'], $job['strategy'], $previous, $score )
			);
		}

		return array(
			'url'      => $job['url'],
			'strategy' => $job['strategy'],
			'score'    => $score,
			'change'   => WPPSM_Logic::change( $score, $previous ),
			'error'    => $result['error'],
		);
	}

	private function mail( $subject, $body ) {
		$to = self::settings()['email'];
		if ( is_email( $to ) ) {
			wp_mail( $to, $subject . ' (' . parse_url( home_url(), PHP_URL_HOST ) . ')', $body );
		}
	}

	private function schedule_tick( $delay ) {
		// Clear first: WordPress ignores a single event that duplicates one within 10 minutes.
		wp_clear_scheduled_hook( self::TICK_HOOK );
		wp_schedule_single_event( time() + $delay, self::TICK_HOOK );
	}
}
