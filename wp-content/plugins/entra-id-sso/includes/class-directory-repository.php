<?php
/**
 * Data access for the synced Entra directory.
 *
 * Every query goes through $wpdb->prepare(). Table names are interpolated
 * because MySQL will not accept a placeholder in that position -- they are
 * built from $wpdb->prefix and a literal suffix, never from input.
 *
 * @package EntraSSO
 */

namespace EntraSSO;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Directory_Repository {

	/**
	 * Columns a caller is allowed to sort by, mapped to their SQL form.
	 * An allow-list is the only safe way to build ORDER BY, since it cannot be
	 * parameterised.
	 */
	const SORTABLE = array(
		'display_name' => 'display_name',
		'department'   => 'department',
		'job_title'    => 'job_title',
		'mail'         => 'mail',
		'synced_at'    => 'synced_at',
	);

	/**
	 * Insert or update one directory record, keyed on the Entra object ID.
	 *
	 * @param array $record       Normalised record from Graph_Client.
	 * @param int   $sync_run_id  Sync log row this write belongs to.
	 * @return string 'created', 'updated', or '' on failure.
	 */
	public function upsert( array $record, $sync_run_id = 0 ) {
		global $wpdb;

		$table     = Schema::directory_table();
		$object_id = isset( $record['object_id'] ) ? (string) $record['object_id'] : '';

		if ( '' === $object_id ) {
			return '';
		}

		$now = current_time( 'mysql', true );

		$data = array(
			'object_id'           => $object_id,
			'user_principal_name' => $this->str( $record, 'user_principal_name', 255 ),
			'display_name'        => $this->str( $record, 'display_name', 255 ),
			'given_name'          => $this->str( $record, 'given_name', 100 ),
			'surname'             => $this->str( $record, 'surname', 100 ),
			'mail'                => $this->str( $record, 'mail', 255 ),
			'job_title'           => $this->str( $record, 'job_title', 255 ),
			'department'          => $this->str( $record, 'department', 255 ),
			'office_location'     => $this->str( $record, 'office_location', 255 ),
			'mobile_phone'        => $this->str( $record, 'mobile_phone', 64 ),
			'business_phones'     => isset( $record['business_phones'] ) ? wp_json_encode( (array) $record['business_phones'] ) : '[]',
			'manager_object_id'   => $this->str( $record, 'manager_object_id', 36 ),
			'account_enabled'     => empty( $record['account_enabled'] ) ? 0 : 1,
			'raw_payload'         => isset( $record['raw'] ) ? wp_json_encode( $record['raw'] ) : null,
			'last_sync_run_id'    => $sync_run_id ? (int) $sync_run_id : null,
			'synced_at'           => $now,
			'updated_at'          => $now,
		);

		$formats = array( '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%d', '%s', '%s' );

		$existing_id = $this->id_for_object( $object_id );

		if ( $existing_id ) {
			$updated = $wpdb->update( $table, $data, array( 'id' => $existing_id ), $formats, array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			return false === $updated ? '' : 'updated';
		}

		$data['created_at'] = $now;
		$formats[]          = '%s';

		$inserted = $wpdb->insert( $table, $data, $formats ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		return $inserted ? 'created' : '';
	}

	/**
	 * @param string $object_id
	 * @return int
	 */
	public function id_for_object( $object_id ) {
		global $wpdb;

		$table = Schema::directory_table();

		return (int) $wpdb->get_var( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT id FROM {$table} WHERE object_id = %s LIMIT 1", $object_id ) // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		);
	}

	/**
	 * @param string $object_id
	 * @return array|null
	 */
	public function get_by_object_id( $object_id ) {
		global $wpdb;

		$table = Schema::directory_table();

		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( "SELECT * FROM {$table} WHERE object_id = %s LIMIT 1", $object_id ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
			ARRAY_A
		);

		return $row ? $this->hydrate( $row ) : null;
	}

	/**
	 * Query the directory.
	 *
	 * @param array $args {
	 *     @type string $search      Matches name, mail, job title or department.
	 *     @type string $department  Exact department match.
	 *     @type bool   $enabled_only
	 *     @type string $orderby     Key of self::SORTABLE.
	 *     @type string $order       ASC or DESC.
	 *     @type int    $per_page
	 *     @type int    $page        1-based.
	 * }
	 * @return array
	 */
	public function query( array $args = array() ) {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'search'       => '',
				'department'   => '',
				'enabled_only' => true,
				'orderby'      => 'display_name',
				'order'        => 'ASC',
				'per_page'     => 25,
				'page'         => 1,
			)
		);

		$table              = Schema::directory_table();
		list( $where, $params ) = $this->build_where( $args );

		// ORDER BY and LIMIT cannot be parameterised as identifiers, so the
		// column comes from an allow-list and the direction is reduced to one
		// of two literals.
		$orderby = isset( self::SORTABLE[ $args['orderby'] ] ) ? self::SORTABLE[ $args['orderby'] ] : 'display_name';
		$order   = 'DESC' === strtoupper( $args['order'] ) ? 'DESC' : 'ASC';

		$per_page = max( 1, min( 200, (int) $args['per_page'] ) );
		$offset   = max( 0, ( max( 1, (int) $args['page'] ) - 1 ) * $per_page );

		$sql      = "SELECT * FROM {$table} {$where} ORDER BY {$orderby} {$order} LIMIT %d OFFSET %d";
		$params[] = $per_page;
		$params[] = $offset;

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery

		return array_map( array( $this, 'hydrate' ), (array) $rows );
	}

	/**
	 * Row count for the same filters as query().
	 *
	 * @param array $args
	 * @return int
	 */
	public function count( array $args = array() ) {
		global $wpdb;

		$args = wp_parse_args(
			$args,
			array(
				'search'       => '',
				'department'   => '',
				'enabled_only' => true,
			)
		);

		$table                  = Schema::directory_table();
		list( $where, $params ) = $this->build_where( $args );

		$sql = "SELECT COUNT(*) FROM {$table} {$where}";

		if ( empty( $params ) ) {
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
			return (int) $wpdb->get_var( $sql );
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->get_var( $wpdb->prepare( $sql, $params ) );
	}

	/**
	 * Shared WHERE builder so query() and count() can never drift apart.
	 *
	 * @param array $args
	 * @return array [ string $where_sql, array $params ]
	 */
	private function build_where( array $args ) {
		$clauses = array();
		$params  = array();

		if ( ! empty( $args['enabled_only'] ) ) {
			$clauses[] = 'account_enabled = %d';
			$params[]  = 1;
		}

		if ( ! empty( $args['department'] ) ) {
			$clauses[] = 'department = %s';
			$params[]  = (string) $args['department'];
		}

		if ( ! empty( $args['search'] ) ) {
			global $wpdb;
			$like = '%' . $wpdb->esc_like( (string) $args['search'] ) . '%';

			$clauses[] = '( display_name LIKE %s OR mail LIKE %s OR job_title LIKE %s OR department LIKE %s OR user_principal_name LIKE %s )';
			array_push( $params, $like, $like, $like, $like, $like );
		}

		$where = $clauses ? 'WHERE ' . implode( ' AND ', $clauses ) : '';

		return array( $where, $params );
	}

	/**
	 * Distinct departments, for the filter dropdown.
	 *
	 * @return string[]
	 */
	public function departments() {
		global $wpdb;

		$table = Schema::directory_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$rows = $wpdb->get_col( "SELECT DISTINCT department FROM {$table} WHERE department <> '' ORDER BY department ASC" );

		return array_values( array_filter( (array) $rows ) );
	}

	/**
	 * Remove records that were not seen in the given sync run.
	 *
	 * Only ever called after a fully successful fetch, so an API outage cannot
	 * empty the directory.
	 *
	 * @param int $sync_run_id
	 * @return int Rows removed.
	 */
	public function remove_not_in_run( $sync_run_id ) {
		global $wpdb;

		$sync_run_id = (int) $sync_run_id;
		if ( $sync_run_id <= 0 ) {
			return 0;
		}

		$table = Schema::directory_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		$deleted = $wpdb->query(
			$wpdb->prepare(
				"DELETE FROM {$table} WHERE last_sync_run_id IS NULL OR last_sync_run_id <> %d", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				$sync_run_id
			)
		);

		return (int) $deleted;
	}

	/**
	 * Link a directory row to a WordPress user, so the admin can see which
	 * synced people have actually signed in.
	 *
	 * @param string $object_id
	 * @param int    $wp_user_id
	 * @return bool
	 */
	public function link_wp_user( $object_id, $wp_user_id ) {
		global $wpdb;

		$table = Schema::directory_table();

		$updated = $wpdb->update( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$table,
			array( 'wp_user_id' => (int) $wp_user_id ),
			array( 'object_id' => (string) $object_id ),
			array( '%d' ),
			array( '%s' )
		);

		return (bool) $updated;
	}

	/**
	 * @return int
	 */
	public function total() {
		return $this->count( array( 'enabled_only' => false ) );
	}

	/**
	 * @return string|null MySQL datetime in UTC.
	 */
	public function last_synced_at() {
		global $wpdb;

		$table = Schema::directory_table();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery
		return $wpdb->get_var( "SELECT MAX(synced_at) FROM {$table}" );
	}

	/**
	 * Turn a raw row into typed PHP values.
	 *
	 * @param array $row
	 * @return array
	 */
	private function hydrate( array $row ) {
		$row['id']              = (int) $row['id'];
		$row['account_enabled'] = (bool) $row['account_enabled'];
		$row['wp_user_id']      = $row['wp_user_id'] ? (int) $row['wp_user_id'] : 0;
		$row['business_phones'] = $row['business_phones'] ? (array) json_decode( $row['business_phones'], true ) : array();

		unset( $row['raw_payload'] );

		return $row;
	}

	/**
	 * Trim a string field to its column width.
	 *
	 * @param array  $record
	 * @param string $key
	 * @param int    $length
	 * @return string
	 */
	private function str( array $record, $key, $length ) {
		$value = isset( $record[ $key ] ) ? (string) $record[ $key ] : '';
		return mb_substr( $value, 0, $length );
	}
}
