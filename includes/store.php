<?php
/**
 * Reading and writing records.
 *
 * CCT rows are written straight to JetEngine's tables (wp_jet_cct_{slug}) with the same system
 * columns JetEngine uses, so they show in the JetEngine admin and in listings. Posts use the
 * normal WordPress API, so JetEngine's custom meta storage receives the meta as usual.
 * Stable IDs (FOOD-000001) are mapped to WordPress post IDs in wp_dd_ids, so lookups never
 * depend on how meta is stored.
 */
class DD_Store {

	public static function cct_table( $slug ) {
		global $wpdb;
		return $wpdb->prefix . 'jet_cct_' . $slug;
	}

	public static function install_tables() {
		global $wpdb;
		$c = $wpdb->get_charset_collate();
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		dbDelta( "CREATE TABLE {$wpdb->prefix}dd_ids (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			record_type varchar(20) NOT NULL,
			stable_id varchar(40) NOT NULL,
			object_id bigint(20) unsigned NOT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY record (record_type,stable_id)
		) $c;" );
		dbDelta( "CREATE TABLE {$wpdb->prefix}dd_nutrient_index (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			food_id varchar(40) NOT NULL,
			post_id bigint(20) unsigned NOT NULL DEFAULT 0,
			category varchar(200) NOT NULL DEFAULT '',
			form_id varchar(40) NOT NULL DEFAULT '',
			form_type varchar(40) NOT NULL DEFAULT '',
			is_main tinyint(1) NOT NULL DEFAULT 0,
			profile_id varchar(40) NOT NULL,
			nutrient_key varchar(40) NOT NULL,
			unit varchar(20) NOT NULL DEFAULT '',
			per_100 double DEFAULT NULL,
			serving_g double DEFAULT NULL,
			serving_desc varchar(200) NOT NULL DEFAULT '',
			per_serving double DEFAULT NULL,
			pct_nrv_100 double DEFAULT NULL,
			pct_nrv_serving double DEFAULT NULL,
			good_source tinyint(1) NOT NULL DEFAULT 0,
			data_status varchar(40) NOT NULL DEFAULT '',
			updated datetime NOT NULL,
			PRIMARY KEY  (id),
			KEY nutrient (nutrient_key,per_serving),
			KEY food (food_id)
		) $c;" );
		dbDelta( "CREATE TABLE {$wpdb->prefix}dd_changelog (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			changed datetime NOT NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			via varchar(20) NOT NULL DEFAULT '',
			record_table varchar(60) NOT NULL,
			record_id varchar(40) NOT NULL,
			action varchar(10) NOT NULL,
			before_json longtext,
			after_json longtext,
			PRIMARY KEY  (id),
			KEY record (record_table,record_id)
		) $c;" );
		update_option( 'dd_core_db_version', DD_CORE_DB_VERSION );
	}

	/** True when the JetEngine table for a CCT exists. */
	public static function cct_exists( $slug ) {
		global $wpdb;
		$t = self::cct_table( $slug );
		return (bool) $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) );
	}

	/** One CCT row by its stable ID column, or null. */
	public static function cct_get( $slug, $id_col, $id ) {
		global $wpdb;
		$t = self::cct_table( $slug );
		return $wpdb->get_row( $wpdb->prepare( "SELECT * FROM `$t` WHERE `$id_col` = %s LIMIT 1", $id ), ARRAY_A );
	}

	/** All rows of a CCT, optionally filtered by one column. */
	public static function cct_all( $slug, $where_col = null, $where_val = null ) {
		global $wpdb;
		$t = self::cct_table( $slug );
		if ( $where_col ) {
			return $wpdb->get_results( $wpdb->prepare( "SELECT * FROM `$t` WHERE `$where_col` = %s", $where_val ), ARRAY_A );
		}
		return $wpdb->get_results( "SELECT * FROM `$t`", ARRAY_A );
	}

	/** Stable IDs present in a CCT. */
	public static function cct_ids( $slug, $id_col ) {
		global $wpdb;
		$t = self::cct_table( $slug );
		return $wpdb->get_col( "SELECT `$id_col` FROM `$t`" );
	}

	/**
	 * Insert or update a CCT row matched by stable ID. Returns 'created', 'updated' or 'unchanged'.
	 * Only columns present in $data are written; others keep their value.
	 */
	public static function cct_upsert( $slug, $id_col, $data, $via = 'import' ) {
		global $wpdb;
		$t   = self::cct_table( $slug );
		$now = current_time( 'mysql' );
		$old = self::cct_get( $slug, $id_col, $data[ $id_col ] );
		if ( $old ) {
			$changes = array();
			foreach ( $data as $k => $v ) {
				$ov = isset( $old[ $k ] ) ? $old[ $k ] : null;
				if ( (string) $ov !== (string) $v ) {
					$changes[ $k ] = $v;
				}
			}
			if ( ! $changes ) {
				return 'unchanged';
			}
			$changes['cct_modified'] = $now;
			$wpdb->update( $t, $changes, array( '_ID' => $old['_ID'] ) );
			self::log( $slug, $data[ $id_col ], 'update', array_intersect_key( $old, $changes ), $changes, $via );
			return 'updated';
		}
		$row = array_merge( $data, array(
			'cct_status'    => 'publish',
			'cct_author_id' => get_current_user_id(),
			'cct_created'   => $now,
			'cct_modified'  => $now,
		) );
		$wpdb->insert( $t, $row );
		self::log( $slug, $data[ $id_col ], 'create', null, $data, $via );
		return 'created';
	}

	public static function cct_delete( $slug, $id_col, $id, $via = 'import' ) {
		global $wpdb;
		$old = self::cct_get( $slug, $id_col, $id );
		if ( ! $old ) {
			return false;
		}
		$wpdb->delete( self::cct_table( $slug ), array( '_ID' => $old['_ID'] ) );
		self::log( $slug, $id, 'delete', $old, null, $via );
		return true;
	}

	/* ---------------------------------------------------------------- stable ID map for posts */

	public static function map_get( $type, $stable_id ) {
		global $wpdb;
		$id = $wpdb->get_var( $wpdb->prepare(
			"SELECT object_id FROM {$wpdb->prefix}dd_ids WHERE record_type = %s AND stable_id = %s",
			$type, $stable_id
		) );
		if ( $id && get_post( $id ) ) {
			return (int) $id;
		}
		return 0;
	}

	public static function map_set( $type, $stable_id, $object_id ) {
		global $wpdb;
		$wpdb->query( $wpdb->prepare(
			"DELETE FROM {$wpdb->prefix}dd_ids WHERE record_type = %s AND stable_id = %s", $type, $stable_id
		) );
		$wpdb->insert( "{$wpdb->prefix}dd_ids", array(
			'record_type' => $type, 'stable_id' => $stable_id, 'object_id' => $object_id,
		) );
	}

	public static function map_all( $type ) {
		global $wpdb;
		return $wpdb->get_results( $wpdb->prepare(
			"SELECT stable_id, object_id FROM {$wpdb->prefix}dd_ids WHERE record_type = %s", $type
		), OBJECT_K );
	}

	/** Next free stable ID for a prefix, given IDs already used. */
	public static function next_id( $prefix, $used ) {
		$max = 0;
		foreach ( $used as $id ) {
			if ( preg_match( '/^' . preg_quote( $prefix, '/' ) . '-(\d+)$/', (string) $id, $m ) ) {
				$max = max( $max, (int) $m[1] );
			}
		}
		return sprintf( '%s-%06d', $prefix, $max + 1 );
	}

	/**
	 * A Media Library attachment from an ID, a URL or a file name (cinnamon-sticks.jpg), or 0.
	 * File names match the uploaded file, so upload images first, then import the rows that name them.
	 */
	public static function media_id( $v ) {
		global $wpdb;
		$v = trim( (string) $v );
		if ( '' === $v ) {
			return 0;
		}
		if ( ctype_digit( $v ) ) {
			return get_post( (int) $v ) ? (int) $v : 0;
		}
		if ( preg_match( '#^https?://#', $v ) ) {
			$id = attachment_url_to_postid( $v );
			if ( $id ) {
				return $id;
			}
			$v = basename( wp_parse_url( $v, PHP_URL_PATH ) );
		}
		$name = sanitize_file_name( basename( $v ) );
		$id   = $wpdb->get_var( $wpdb->prepare(
			"SELECT post_id FROM {$wpdb->postmeta} WHERE meta_key = '_wp_attached_file' AND ( meta_value = %s OR meta_value LIKE %s ) ORDER BY post_id DESC LIMIT 1",
			$name, '%/' . $wpdb->esc_like( $name )
		) );
		return $id ? (int) $id : 0;
	}

	/* ---------------------------------------------------------------- change log */

	public static function log( $table, $record_id, $action, $before, $after, $via ) {
		global $wpdb;
		$wpdb->insert( "{$wpdb->prefix}dd_changelog", array(
			'changed'      => current_time( 'mysql' ),
			'user_id'      => get_current_user_id(),
			'via'          => $via,
			'record_table' => $table,
			'record_id'    => (string) $record_id,
			'action'       => $action,
			'before_json'  => $before ? wp_json_encode( $before ) : null,
			'after_json'   => $after ? wp_json_encode( $after ) : null,
		) );
	}
}
