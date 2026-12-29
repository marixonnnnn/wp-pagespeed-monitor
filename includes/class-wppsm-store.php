<?php
/**
 * Database access: the results table and the run lock.
 *
 * @package WPPSM
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WPPSM_Store {

	const LOCK = 'wppsm_lock';

	private $db;
	private $table;

	public function __construct( $db ) {
		$this->db    = $db;
		$this->table = $db->prefix . 'wppsm_results';
	}

	public function install() {
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$charset = $this->db->get_charset_collate();
		dbDelta(
			"CREATE TABLE {$this->table} (
  id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  run_id varchar(40) NOT NULL,
  url_hash char(32) NOT NULL,
  url text NOT NULL,
  strategy varchar(10) NOT NULL,
  score tinyint unsigned DEFAULT NULL,
  fcp_ms float DEFAULT NULL,
  lcp_ms float DEFAULT NULL,
  tbt_ms float DEFAULT NULL,
  cls float DEFAULT NULL,
  error varchar(255) NOT NULL DEFAULT '',
  created_at datetime NOT NULL,
  PRIMARY KEY  (id),
  KEY page (url_hash,strategy,id),
  KEY run_id (run_id),
  KEY created_at (created_at)
) {$charset};"
		);
	}

	public function insert( array $row ) {
		$row['url_hash']   = md5( $row['url'] );
		$row['created_at'] = gmdate( 'Y-m-d H:i:s' );
		$this->db->insert( $this->table, $row );
	}

	/** Newest first. */
	public function history( $url, $strategy, $limit = 10 ) {
		return (array) $this->db->get_results(
			$this->db->prepare(
				"SELECT score, lcp_ms, error, created_at FROM {$this->table} WHERE url_hash = %s AND strategy = %s ORDER BY id DESC LIMIT %d",
				md5( $url ),
				$strategy,
				$limit
			),
			ARRAY_A
		);
	}

	public function previous_score( $url, $strategy ) {
		$score = $this->db->get_var(
			$this->db->prepare(
				"SELECT score FROM {$this->table} WHERE url_hash = %s AND strategy = %s AND score IS NOT NULL ORDER BY id DESC LIMIT 1",
				md5( $url ),
				$strategy
			)
		);
		return null === $score ? null : (int) $score;
	}

	public function prune( $days ) {
		$cutoff = gmdate( 'Y-m-d H:i:s', time() - (int) $days * 86400 );
		$this->db->query( $this->db->prepare( "DELETE FROM {$this->table} WHERE created_at < %s", $cutoff ) );
	}

	/**
	 * Takes the lock with INSERT IGNORE, so only one process can win.
	 * An expired lock is removed first. Returns a token, or false.
	 */
	public function lock( $ttl ) {
		$options = $this->db->options;
		$this->db->query(
			$this->db->prepare(
				"DELETE FROM {$options} WHERE option_name = %s AND CAST(SUBSTRING_INDEX(option_value, '|', 1) AS UNSIGNED) < %d",
				self::LOCK,
				time()
			)
		);
		$token = ( time() + $ttl ) . '|' . bin2hex( random_bytes( 8 ) );
		$added = $this->db->query(
			$this->db->prepare(
				"INSERT IGNORE INTO {$options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				self::LOCK,
				$token
			)
		);
		return 1 === $added ? $token : false;
	}

	/** Only the owner of the token can release. */
	public function unlock( $token ) {
		$this->db->query(
			$this->db->prepare(
				"DELETE FROM {$this->db->options} WHERE option_name = %s AND option_value = %s",
				self::LOCK,
				$token
			)
		);
	}
}
