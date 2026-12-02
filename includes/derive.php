<?php
/**
 * Labels set automatically on each food from its rows, so JetSmartFilters can filter foods:
 *   food_use          from culinary-use facts (use_tags)
 *   food_take_care    from life-stage rows marked avoid / with care, and safety facts' applies_to
 *   health_topic      from research facts' topics
 *   food_good_source  from the nutrient index (Codex claim rule, main form)
 */
class DD_Derive {

	private static function labels() {
		$l = DD_Schema::life_stages();
		$names = array();
		foreach ( DD_Store::cct_all( 'dd_nutrients' ) as $n ) {
			$names[ $n['nutrient_key'] ] = $n['name'];
		}
		return array( $l, $names );
	}

	private static function set( $post_id, $taxonomy, $slugs, $names ) {
		if ( ! taxonomy_exists( $taxonomy ) ) {
			return;
		}
		$ids = array();
		foreach ( array_unique( $slugs ) as $slug ) {
			$slug = sanitize_title( str_replace( '_', '-', $slug ) );
			if ( '' === $slug ) {
				continue;
			}
			$t = term_exists( $slug, $taxonomy );
			if ( ! $t ) {
				$name = isset( $names[ $slug ] ) ? $names[ $slug ] : ucfirst( str_replace( '-', ' ', $slug ) );
				$t    = wp_insert_term( $name, $taxonomy, array( 'slug' => $slug ) );
			}
			if ( $t && ! is_wp_error( $t ) ) {
				$ids[] = (int) $t['term_id'];
			}
		}
		wp_set_object_terms( $post_id, $ids, $taxonomy, false );
	}

	public static function run( $foods ) {
		global $wpdb;
		list( $stages, $nutrient_names ) = self::labels();
		$stage_names = array();
		foreach ( $stages as $k => $v ) {
			$stage_names[ sanitize_title( str_replace( '_', '-', $k ) ) ] = $v;
		}
		$good_names = array();
		foreach ( $nutrient_names as $k => $v ) {
			$good_names[ sanitize_title( str_replace( '_', '-', preg_replace( '/_(mg|g|ug|ug_rae|ug_dfe|kcal)$/', '', $k ) ) ) ] = $v;
		}
		foreach ( $foods as $food_id ) {
			$post_id = DD_Store::map_get( 'food', $food_id );
			if ( ! $post_id ) {
				continue;
			}
			$uses = $care = $topics = array();
			foreach ( DD_Store::cct_all( 'dd_facts', 'food_id', $food_id ) as $f ) {
				if ( 'culinary_use' === $f['fact_type'] ) {
					$uses = array_merge( $uses, DD_CSV::multi( $f['use_tags'] ) );
				}
				if ( 'research' === $f['fact_type'] ) {
					$topics = array_merge( $topics, DD_CSV::multi( $f['topics'] ) );
				}
				if ( in_array( $f['fact_type'], array( 'safety', 'contamination' ), true ) ) {
					$care = array_merge( $care, DD_CSV::multi( $f['applies_to'] ) );
				}
			}
			foreach ( DD_Store::cct_all( 'dd_life_stages', 'food_id', $food_id ) as $g ) {
				if ( in_array( $g['status'], array( 'avoid', 'with_care' ), true ) ) {
					$care[] = $g['life_stage'];
				}
			}
			$good = $wpdb->get_col( $wpdb->prepare(
				"SELECT nutrient_key FROM {$wpdb->prefix}dd_nutrient_index WHERE food_id = %s AND is_main = 1 AND good_source = 1",
				$food_id
			) );
			$good = array_map( function ( $k ) {
				return preg_replace( '/_(mg|g|ug|ug_rae|ug_dfe|kcal)$/', '', $k );
			}, $good );
			$good = array_diff( $good, array( 'energy', 'fat', 'sat_fat', 'trans_fat', 'sugars', 'sodium', 'cholesterol', 'carbs', 'water', 'caffeine' ) );

			self::set( $post_id, 'food_use', $uses, array() );
			self::set( $post_id, 'food_take_care', $care, $stage_names );
			self::set( $post_id, 'health_topic', $topics, array() );
			self::set( $post_id, 'food_good_source', $good, $good_names );
		}
	}
}
