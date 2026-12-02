<?php
/**
 * Schema access. schema.json is generated from the same source as the JetEngine import file.
 */
class DD_Schema {
	private static $data = null;

	public static function get() {
		if ( null === self::$data ) {
			self::$data = json_decode( file_get_contents( DD_CORE_DIR . 'includes/schema.json' ), true );
		}
		return self::$data;
	}

	public static function ccts() {
		return self::get()['ccts'];
	}

	public static function cct( $slug ) {
		$c = self::ccts();
		return isset( $c[ $slug ] ) ? $c[ $slug ] : null;
	}

	public static function post_type( $slug ) {
		return self::get()['post_types'][ $slug ];
	}

	public static function nutrients() {
		return self::get()['nutrients'];
	}

	public static function life_stages() {
		return self::get()['life_stages'];
	}

	/** Map of field name => field definition. */
	public static function field_map( $fields ) {
		$out = array();
		foreach ( $fields as $f ) {
			$out[ $f['name'] ] = $f;
		}
		return $out;
	}

	/** CCT slug for a CSV file name, or null. */
	public static function cct_for_csv( $csv ) {
		foreach ( self::ccts() as $slug => $c ) {
			if ( $c['csv'] === $csv ) {
				return $slug;
			}
		}
		return null;
	}
}
