<?php
/**
 * Pure logic. Nothing in this file calls WordPress.
 *
 * @package WPPSM
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPPSM_Logic {

	const STRATEGIES   = array( 'mobile', 'desktop' );
	const MAX_URLS     = 20;
	const MAX_ATTEMPTS = 3;

	/** True when $url is an http(s) address on the same host, port and base path as $home. */
	public static function is_same_site( $url, $home ) {
		$u = parse_url( $url );
		$h = parse_url( $home );
		if ( ! isset( $u['scheme'], $u['host'], $h['host'] ) || isset( $u['user'] ) || isset( $u['pass'] ) ) {
			return false;
		}
		if ( ! in_array( strtolower( $u['scheme'] ), array( 'http', 'https' ), true ) ) {
			return false;
		}
		if ( strtolower( $u['host'] ) !== strtolower( $h['host'] ) ) {
			return false;
		}
		if ( ( $u['port'] ?? null ) !== ( $h['port'] ?? null ) ) {
			return false;
		}
		$base = rtrim( $h['path'] ?? '', '/' ) . '/';
		$path = rtrim( $u['path'] ?? '', '/' ) . '/';
		if ( '/' !== $base && preg_match( '#(^|/)(\.|%2e){1,2}(/|$)#i', $path ) ) {
			return false;
		}
		return 0 === strpos( $path, $base );
	}

	/**
	 * Splits a textarea into accepted and rejected URLs.
	 *
	 * @return array{0: string[], 1: string[]}
	 */
	public static function parse_urls( $text, $home ) {
		$good = array();
		$bad  = array();
		foreach ( preg_split( '/\R/', (string) $text ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			$url = preg_replace( '/#.*$/', '', $line );
			if ( preg_match( '/[\s<>"\']/', $url ) || ! self::is_same_site( $url, $home ) ) {
				$bad[] = $line;
			} elseif ( ! in_array( $url, $good, true ) ) {
				if ( count( $good ) < self::MAX_URLS ) {
					$good[] = $url;
				} else {
					$bad[] = $line;
				}
			}
		}
		return array( $good, $bad );
	}

	/** One job per URL and strategy. */
	public static function build_jobs( array $urls ) {
		$jobs = array();
		foreach ( $urls as $url ) {
			foreach ( self::STRATEGIES as $strategy ) {
				$jobs[] = array(
					'url'      => $url,
					'strategy' => $strategy,
					'attempts' => 0,
				);
			}
		}
		return $jobs;
	}

	/** Reads the score and main lab metrics from a v5 response. Returns null when there is no score. */
	public static function parse_response( $body ) {
		$data  = json_decode( (string) $body, true );
		$score = $data['lighthouseResult']['categories']['performance']['score'] ?? null;
		if ( ! is_numeric( $score ) ) {
			return null;
		}
		$audits = $data['lighthouseResult']['audits'] ?? array();
		$value  = function ( $key ) use ( $audits ) {
			$v = $audits[ $key ]['numericValue'] ?? null;
			return is_numeric( $v ) ? (float) $v : null;
		};
		return array(
			'score'  => (int) round( max( 0, min( 1, (float) $score ) ) * 100 ),
			'fcp_ms' => $value( 'first-contentful-paint' ),
			'lcp_ms' => $value( 'largest-contentful-paint' ),
			'tbt_ms' => $value( 'total-blocking-time' ),
			'cls'    => $value( 'cumulative-layout-shift' ),
		);
	}

	/** Code 0 means the request itself failed, for example a timeout. */
	public static function is_retryable( $code ) {
		return 0 === $code || 429 === $code || ( $code >= 500 && $code <= 599 );
	}

	/** Seconds to wait after the given failed attempt: 60, 120, 240. */
	public static function retry_delay( $attempt ) {
		return 60 * ( 2 ** max( 0, $attempt - 1 ) );
	}

	public static function change( $current, $previous ) {
		return ( null === $current || null === $previous ) ? null : (int) $current - (int) $previous;
	}

	public static function is_drop( $current, $previous, $threshold ) {
		$change = self::change( $current, $previous );
		return null !== $change && $threshold > 0 && -$change >= $threshold;
	}

	public static function format_change( $change ) {
		if ( null === $change ) {
			return 'n/a';
		}
		return $change > 0 ? '+' . $change : (string) $change;
	}

	public static function summary_body( array $rows ) {
		$lines = array();
		foreach ( $rows as $row ) {
			$result  = null === $row['score']
				? 'failed: ' . $row['error']
				: sprintf( 'score %d (change %s)', $row['score'], self::format_change( $row['change'] ) );
			$lines[] = sprintf( '%s [%s] %s', $row['url'], $row['strategy'], $result );
		}
		return implode( "\n", $lines ) . "\n";
	}

	/** Removes the API key from any text before it is stored or shown. */
	public static function redact( $text, $key ) {
		$text = preg_replace( '/([?&]key=)[^&\s]+/i', '$1[hidden]', (string) $text );
		if ( '' !== (string) $key ) {
			$text = str_replace( array( $key, rawurlencode( $key ) ), '[hidden]', $text );
		}
		return $text;
	}

	public static function mask_key( $key ) {
		if ( '' === (string) $key ) {
			return '';
		}
		return strlen( $key ) > 8 ? '****' . substr( $key, -4 ) : '****';
	}
}
