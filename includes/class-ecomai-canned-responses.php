<?php
/**
 * Canned Responses Management
 *
 * @package ECOMAI
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class ECOMAI_Canned_Responses {

	/**
	 * Normalize legacy quote escapes without stripping legitimate backslashes.
	 *
	 * @param mixed $value Value to normalize.
	 * @return mixed
	 */
	private static function normalize_escaped_quotes( $value ) {
		if ( is_array( $value ) ) {
			return array_map(
				function( $item ) {
					return self::normalize_escaped_quotes( $item );
				},
				$value
			);
		}

		if ( is_object( $value ) ) {
			foreach ( array( 'title', 'content', 'category' ) as $field ) {
				if ( isset( $value->{$field} ) ) {
					$value->{$field} = self::normalize_escaped_quotes( $value->{$field} );
				}
			}
			return $value;
		}

		if ( ! is_string( $value ) ) {
			return $value;
		}

		$clean = preg_replace( '/\\\\+([\'"])/', '$1', $value );
		return null === $clean ? $value : $clean;
	}

	/**
	 * Get all canned responses
	 *
	 * @param bool $active_only Get only active responses
	 * @return array
	 */
	public static function get_all( $active_only = true ) {
		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'ecomai_canned_responses' );

		// Two fixed statements; only the table name is interpolated.
		if ( $active_only ) {
			$rows = $wpdb->get_results( "SELECT * FROM {$table} WHERE active = 1 ORDER BY sort_order ASC, id ASC" );
		} else {
			$rows = $wpdb->get_results( "SELECT * FROM {$table} ORDER BY sort_order ASC, id ASC" );
		}

		return self::normalize_escaped_quotes( $rows );
	}

	/**
	 * Get all categories
	 *
	 * @return array
	 */
	public static function get_categories() {
		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'ecomai_canned_responses' );

		$results = $wpdb->get_results(
			"SELECT DISTINCT category FROM {$table} WHERE active = 1 AND category IS NOT NULL ORDER BY category ASC"
		);

		return array_map(
			function( $category ) {
				return self::normalize_escaped_quotes( $category );
			},
			wp_list_pluck( $results, 'category' )
		);
	}

	/**
	 * Get single response
	 *
	 * @param int $id
	 * @return object|null
	 */
	public static function get( $id ) {
		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'ecomai_canned_responses' );

		return self::normalize_escaped_quotes( $wpdb->get_row( $wpdb->prepare(
			"SELECT * FROM {$table} WHERE id = %d",
			$id
		) ) );
	}

	/**
	 * Create new canned response
	 *
	 * @param array $data
	 * @return int|false
	 */
	public static function create( $data ) {
		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'ecomai_canned_responses' );

		$insert_data = array(
			'title'      => self::normalize_escaped_quotes( $data['title'] ?? '' ),
			'content'    => self::normalize_escaped_quotes( $data['content'] ?? '' ),
			'category'   => self::normalize_escaped_quotes( $data['category'] ?? '' ),
			'sort_order' => $data['sort_order'] ?? 0,
			'created_by' => get_current_user_id(),
			'active'     => isset( $data['active'] ) ? (int) $data['active'] : 1,
		);

		$inserted = $wpdb->insert( $table, $insert_data );

		if ( $inserted ) {
			ecomai_log( '[ECOMAI] Created canned response: ' . $insert_data['title'] );
			return $wpdb->insert_id;
		}

		ecomai_log( '[ECOMAI] Failed to create canned response: ' . $wpdb->last_error );
		return false;
	}

	/**
	 * Update canned response
	 *
	 * @param int   $id
	 * @param array $data
	 * @return bool
	 */
	public static function update( $id, $data ) {
		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'ecomai_canned_responses' );

		$update_data = array();
		if ( isset( $data['title'] ) ) {
			$update_data['title'] = self::normalize_escaped_quotes( $data['title'] );
		}
		if ( isset( $data['content'] ) ) {
			$update_data['content'] = self::normalize_escaped_quotes( $data['content'] );
		}
		if ( isset( $data['category'] ) ) {
			$update_data['category'] = self::normalize_escaped_quotes( $data['category'] );
		}
		if ( isset( $data['sort_order'] ) ) {
			$update_data['sort_order'] = $data['sort_order'];
		}
		if ( isset( $data['active'] ) ) {
			$update_data['active'] = (int) $data['active'];
		}

		$updated = $wpdb->update(
			$table,
			$update_data,
			array( 'id' => $id ),
			array_fill( 0, count( $update_data ), '%s' ),
			array( '%d' )
		);

		if ( $updated !== false ) {
			ecomai_log( '[ECOMAI] Updated canned response ID: ' . $id );
			return true;
		}

		ecomai_log( '[ECOMAI] Failed to update canned response: ' . $wpdb->last_error );
		return false;
	}

	/**
	 * Delete canned response
	 *
	 * @param int $id
	 * @return bool
	 */
	public static function delete( $id ) {
		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'ecomai_canned_responses' );

		$deleted = $wpdb->delete( $table, array( 'id' => $id ), array( '%d' ) );

		if ( $deleted ) {
			ecomai_log( '[ECOMAI] Deleted canned response ID: ' . $id );
			return true;
		}

		ecomai_log( '[ECOMAI] Failed to delete canned response: ' . $wpdb->last_error );
		return false;
	}

	/**
	 * Increment usage count
	 *
	 * @param int $id
	 * @return bool
	 */
	public static function increment_usage( $id ) {
		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'ecomai_canned_responses' );

		$result = $wpdb->query( $wpdb->prepare(
			"UPDATE {$table} SET usage_count = usage_count + 1 WHERE id = %d",
			$id
		) );

		return $result !== false;
	}

	/**
	 * Reorder responses
	 *
	 * @param array $order Array of [ id => sort_order ]
	 * @return bool
	 */
	public static function reorder( $order ) {
		global $wpdb;
		$table = esc_sql( $wpdb->prefix . 'ecomai_canned_responses' );

		foreach ( $order as $id => $sort_order ) {
			$wpdb->update(
				$table,
				array( 'sort_order' => $sort_order ),
				array( 'id' => $id ),
				array( '%d' ),
				array( '%d' )
			);
		}

		return true;
	}
}
