<?php
/**
 * Bulk print job service: merges shipping label / packing slip PDFs
 * returned by the ACS 800 Program (CCP) into a single downloadable file.
 *
 * Ports the connector's BulkPrintJobs entity + PrintJobService, using
 * setasign/fpdi (via Composer) in place of Apache PDFBox and the local
 * uploads directory in place of S3.
 *
 * @package Weship_ACS_Sync
 */

defined( 'ABSPATH' ) || exit;

/**
 * Class Weship_ACS_Sync_Print_Job_Service
 */
class Weship_ACS_Sync_Print_Job_Service {

	const TABLE         = 'weship_acs_sync_print_jobs';
	const JOB_TYPES     = array( 'shipping_labels', 'packing_slips' );
	const UPLOAD_SUBDIR = 'weship-acs-sync';

	/**
	 * Create the print jobs table (called on plugin activation).
	 */
	public static function create_table() {
		global $wpdb;

		$table           = $wpdb->prefix . self::TABLE;
		$charset_collate = $wpdb->get_charset_collate();

		$sql = "CREATE TABLE {$table} (
			id BIGINT(20) UNSIGNED NOT NULL AUTO_INCREMENT,
			order_ids TEXT NULL,
			reference_ids TEXT NULL,
			file_url VARCHAR(500) NULL,
			error TEXT NULL,
			status VARCHAR(20) NOT NULL DEFAULT 'created',
			job_type VARCHAR(30) NOT NULL,
			created_at DATETIME NOT NULL,
			updated_at DATETIME NULL,
			PRIMARY KEY  (id),
			KEY status (status),
			KEY job_type (job_type)
		) {$charset_collate};";

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( $sql );
	}

	/**
	 * Create a bulk print job and process it immediately.
	 *
	 * @param array  $order_ids     WooCommerce order IDs.
	 * @param array  $reference_ids Order reference numbers (for display).
	 * @param array  $pdf_urls      Source PDF URLs to merge.
	 * @param string $job_type      shipping_labels|packing_slips.
	 * @return int|WP_Error Job ID on success.
	 */
	public function create_job( array $order_ids, array $reference_ids, array $pdf_urls, $job_type ) {
		global $wpdb;

		if ( ! in_array( $job_type, self::JOB_TYPES, true ) ) {
			return new WP_Error( 'weship_acs_sync_invalid_job_type', __( 'Invalid job type.', 'weship-acs-sync-for-woocommerce' ) );
		}

		if ( empty( $pdf_urls ) ) {
			return new WP_Error( 'weship_acs_sync_no_pdfs', __( 'No PDFs are available for the selected orders.', 'weship-acs-sync-for-woocommerce' ) );
		}

		$table = $wpdb->prefix . self::TABLE;

		$wpdb->insert(
			$table,
			array(
				'order_ids'     => implode( ',', array_map( 'absint', $order_ids ) ),
				'reference_ids' => implode( ',', array_map( 'sanitize_text_field', $reference_ids ) ),
				'status'        => 'created',
				'job_type'      => $job_type,
				'created_at'    => current_time( 'mysql' ),
			),
			array( '%s', '%s', '%s', '%s', '%s' )
		);

		$job_id = (int) $wpdb->insert_id;

		$this->process_job( $job_id, $pdf_urls );

		return $job_id;
	}

	/**
	 * Merge the given PDF URLs into a single file and record the result.
	 *
	 * @param int   $job_id   Print job ID.
	 * @param array $pdf_urls Source PDF URLs.
	 */
	private function process_job( $job_id, array $pdf_urls ) {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLE;

		$wpdb->update(
			$table,
			array(
				'status'     => 'in_progress',
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'id' => $job_id )
		);

		$vendor_autoload = WESHIP_ACS_SYNC_PATH . 'vendor/autoload.php';

		if ( ! file_exists( $vendor_autoload ) ) {
			$this->mark_failed( $job_id, __( 'PDF merge library is not installed. Run "composer install" in the plugin directory.', 'weship-acs-sync-for-woocommerce' ) );
			return;
		}

		require_once $vendor_autoload;

		if ( ! class_exists( '\setasign\Fpdi\Fpdi' ) ) {
			$this->mark_failed( $job_id, __( 'setasign/fpdi is missing from the vendor directory.', 'weship-acs-sync-for-woocommerce' ) );
			return;
		}

		$temp_files = array();

		try {
			$pdf = new \setasign\Fpdi\Fpdi();

			foreach ( $pdf_urls as $url ) {
				$temp_file    = $this->download_to_temp( $url );
				$temp_files[] = $temp_file;

				$page_count = $pdf->setSourceFile( $temp_file );

				for ( $page_no = 1; $page_no <= $page_count; $page_no++ ) {
					$template = $pdf->importPage( $page_no );
					$size     = $pdf->getTemplateSize( $template );
					$pdf->AddPage( $size['orientation'], array( $size['width'], $size['height'] ) );
					$pdf->useTemplate( $template );
				}
			}

			$upload_dir = wp_upload_dir();
			$target_dir = trailingslashit( $upload_dir['basedir'] ) . self::UPLOAD_SUBDIR;
			wp_mkdir_p( $target_dir );

			$filename  = 'print-job-' . $job_id . '-' . wp_generate_password( 8, false ) . '.pdf';
			$file_path = trailingslashit( $target_dir ) . $filename;

			$pdf->Output( $file_path, 'F' );

			$file_url = trailingslashit( $upload_dir['baseurl'] ) . self::UPLOAD_SUBDIR . '/' . $filename;

			$wpdb->update(
				$table,
				array(
					'status'     => 'completed',
					'file_url'   => $file_url,
					'updated_at' => current_time( 'mysql' ),
				),
				array( 'id' => $job_id )
			);
		} catch ( \Throwable $e ) {
			$this->mark_failed( $job_id, $e->getMessage() );
		} finally {
			foreach ( $temp_files as $temp_file ) {
				if ( file_exists( $temp_file ) ) {
					wp_delete_file( $temp_file );
				}
			}
		}
	}

	/**
	 * Mark a job as failed with an error message.
	 *
	 * @param int    $job_id  Job ID.
	 * @param string $message Error message.
	 */
	private function mark_failed( $job_id, $message ) {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLE;

		$wpdb->update(
			$table,
			array(
				'status'     => 'failed',
				'error'      => wp_strip_all_tags( (string) $message ),
				'updated_at' => current_time( 'mysql' ),
			),
			array( 'id' => $job_id )
		);
	}

	/**
	 * Download a URL to a temporary local file.
	 *
	 * @param string $url Source URL.
	 * @return string Local file path.
	 * @throws Exception If the download fails.
	 */
	private function download_to_temp( $url ) {
		$response = wp_remote_get( $url, array( 'timeout' => 120 ) );

		if ( is_wp_error( $response ) ) {
			throw new Exception( esc_html( sprintf( 'Failed to download %1$s: %2$s', $url, $response->get_error_message() ) ) );
		}

		if ( 200 !== (int) wp_remote_retrieve_response_code( $response ) ) {
			throw new Exception( esc_html( sprintf( 'Failed to download %1$s: HTTP %2$s', $url, wp_remote_retrieve_response_code( $response ) ) ) );
		}

		$tmp = wp_tempnam( 'weship-acs-sync-pdf' );
		global $wp_filesystem;
		if ( ! $wp_filesystem ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
			WP_Filesystem();
		}
		$wp_filesystem->put_contents( $tmp, wp_remote_retrieve_body( $response ), FS_CHMOD_FILE );

		return $tmp;
	}

	/**
	 * Get a page of print jobs.
	 *
	 * @param int    $page     Zero-based page number.
	 * @param int    $size     Page size.
	 * @param string $sort_by  id|created_at|updated_at.
	 * @param string $sort_dir asc|desc.
	 * @param string $job_type Optional job type filter.
	 * @param string $status   Optional status filter.
	 * @return array{items:array,total:int,total_pages:int}
	 */
	public function get_jobs( $page = 0, $size = 50, $sort_by = 'id', $sort_dir = 'desc', $job_type = '', $status = '' ) {
		global $wpdb;
		$table = $wpdb->prefix . self::TABLE;

		$allowed_sort = array( 'id', 'created_at', 'updated_at' );
		$sort_by      = in_array( $sort_by, $allowed_sort, true ) ? $sort_by : 'id';
		$sort_dir     = 'asc' === strtolower( $sort_dir ) ? 'ASC' : 'DESC';

		$where = array( '1=1' );
		$args  = array();

		if ( $job_type ) {
			$where[] = 'job_type = %s';
			$args[]  = $job_type;
		}
		if ( $status ) {
			$where[] = 'status = %s';
			$args[]  = $status;
		}

		$where_sql = implode( ' AND ', $where ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

		$count_sql = "SELECT COUNT(*) FROM {$table} WHERE {$where_sql}"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$total     = $args
			? (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $args ) ) // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
			: (int) $wpdb->get_var( $count_sql ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.PreparedSQL.NotPrepared

		$page   = max( 0, (int) $page );
		$size   = max( 1, (int) $size );
		$offset = $page * $size;

		$sql        = "SELECT * FROM {$table} WHERE {$where_sql} ORDER BY {$sort_by} {$sort_dir} LIMIT %d OFFSET %d"; // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$query_args = array_merge( $args, array( $size, $offset ) );

		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $query_args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared

		return array(
			'items'       => $rows,
			'total'       => $total,
			'total_pages' => (int) ceil( $total / $size ),
		);
	}
}
