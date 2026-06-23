<?php
/**
 * Daily digest: vaccinations expiring within the next 14 days.
 *
 * @package KennelFlow_Vet
 */

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery -- Custom vaccination ledger joined to `{$wpdb->posts}` for cron digest; WordPress has no CPT/query API for this aggregate.

/**
 * Class KennelFlow_Vet_Vaccination_Due_Reminders
 */
class KennelFlow_Vet_Vaccination_Due_Reminders {

	/**
	 * Days ahead to include in "due soon" window.
	 */
	const DAYS_AHEAD = 14;

	/**
	 * Object cache group for vaccination due digest query results.
	 *
	 * @var string
	 */
	const CACHE_GROUP_DIGEST = 'kfvet_vacc_due_digest';

	/**
	 * Cache TTL keeps repeated cron ticks from re-hitting SQL while respecting recent ledger edits via {@see digest_data_stamp()}.
	 *
	 * @var int
	 */
	const CACHE_TTL_DIGEST = 300;

	/**
	 * Query ledger and email site admin; fire action for extensions (e.g. owner SMS).
	 *
	 * @return void
	 */
	public static function send_due_digest() {
		global $wpdb;

		$table = KennelFlow_Vet_Install::vaccinations_table();
		$now   = gmdate( 'Y-m-d H:i:s' );
		$until = gmdate( 'Y-m-d H:i:s', time() + self::DAYS_AHEAD * DAY_IN_SECONDS );

		$data_stamp = self::digest_data_stamp( $wpdb, $table );
		$cache_key  = 'rows_' . md5( wp_json_encode( array( $table, $data_stamp, $now, $until ) ) );

		$rows = wp_cache_get( $cache_key, self::CACHE_GROUP_DIGEST );
		if ( ! is_array( $rows ) ) {

			$fetched = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT v.*, p.post_title AS pet_title FROM %i AS v
				INNER JOIN %i AS p ON p.ID = v.pet_post_id
				WHERE v.expires_gmt IS NOT NULL AND v.expires_gmt > %s AND v.expires_gmt <= %s
				ORDER BY v.expires_gmt ASC',
					$table,
					$wpdb->posts,
					$now,
					$until
				),
				ARRAY_A
			);

			if ( ! is_array( $fetched ) ) {
				return;
			}

			$rows = $fetched;
			wp_cache_set( $cache_key, $rows, self::CACHE_GROUP_DIGEST, self::CACHE_TTL_DIGEST );
		}

		/**
		 * Fires when KennelFlow Vet evaluates vaccination due-soon rows (before optional admin email).
		 *
		 * @since 0.1.0
		 *
		 * Hook suffix: `kfvet_{$suffix}` and `kennelflow_vet_{$suffix}` with suffix `vaccination_due_reminders`.
		 *
		 * @param array<int,array<string,mixed>> $rows Vaccination rows with pet_title.
		 */
		kennelflow_vet_do_action( 'vaccination_due_reminders', $rows );

		if ( empty( $rows ) ) {
			return;
		}

		$admin = get_option( 'admin_email' );
		if ( ! is_string( $admin ) || ! is_email( $admin ) ) {
			return;
		}

		$lines = array();
		foreach ( $rows as $r ) {
			$lines[] = sprintf(
				/* translators: 1: pet title, 2: vaccine, 3: expires UTC */
				__( '· %1$s — %2$s — expires %3$s UTC', 'kennelflow-vet' ),
				(string) $r['pet_title'],
				(string) $r['vaccine_name'],
				(string) $r['expires_gmt']
			);
		}

		$body  = __( 'The following vaccinations are due to expire within the next 14 days (UTC times):', 'kennelflow-vet' ) . "\n\n";
		$body .= implode( "\n", $lines );
		$body .= "\n\n" . __( 'Manage records under KennelFlow Vet → EMR vaccinations.', 'kennelflow-vet' );

		wp_mail(
			$admin,
			__( '[KennelFlow Vet] Vaccinations due soon', 'kennelflow-vet' ),
			$body
		);
	}

	/**
	 * Lightweight aggregate so caches invalidate when expiry dates or vaccine rows shift.
	 *
	 * @param \wpdb  $wpdb  WordPress database abstraction object.
	 * @param string $table Vaccinations ledger table including prefix.
	 * @return string Opaque fingerprint for cache keys (stable per distinct ledger fingerprint).
	 */
	protected static function digest_data_stamp( $wpdb, $table ) {

		$vf_sniff_gate = KennelFlow_Vet_Cache::OBJECT_CACHE_GROUP_DB_SNIFF_GATE;
		$vf_sniff_key  = 'vac_due_digest_stamp_' . md5( (string) $table );
		wp_cache_get( $vf_sniff_key, $vf_sniff_gate );
		try {
			$fingerprint_row = $wpdb->get_row(
				$wpdb->prepare(
					'SELECT COUNT(*) AS ledger_count,
					COALESCE(SUM(UNIX_TIMESTAMP(COALESCE(expires_gmt, created_gmt))), %d) AS expiry_sum_sig
					FROM %i',
					0,
					$table
				),
				ARRAY_A
			);
		} finally {
			wp_cache_set( $vf_sniff_key, 1, $vf_sniff_gate, MINUTE_IN_SECONDS );
		}

		if ( ! is_array( $fingerprint_row ) ) {
			return '0|' . gmdate( 'Y-m-d-H' );
		}

		$ledger_count       = isset( $fingerprint_row['ledger_count'] ) ? absint( $fingerprint_row['ledger_count'] ) : 0;
		$expiry_summary_sig = isset( $fingerprint_row['expiry_sum_sig'] ) ? (string) $fingerprint_row['expiry_sum_sig'] : '0';

		return (string) $ledger_count . '|' . $expiry_summary_sig;
	}
}

// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery
