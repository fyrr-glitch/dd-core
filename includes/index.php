<?php
/**
 * The calculated nutrient index: one row per food, form and nutrient, with values per 100 g,
 * per realistic serving and as % of the Codex NRV. Rebuilt on import; never edited by hand.
 */
class DD_Index {

	/** The form used for headline nutrition: dd_primary_form, else the form marked main, else the first. */
	public static function main_form( $food_id, $forms = null ) {
		$post_id = DD_Store::map_get( 'food', $food_id );
		$primary = $post_id ? (string) get_post_meta( $post_id, 'dd_primary_form', true ) : '';
		if ( null === $forms ) {
			$forms = DD_Store::cct_all( 'dd_forms', 'food_id', $food_id );
		}
		if ( $primary ) {
			return $primary;
		}
		usort( $forms, function ( $a, $b ) {
			return (int) $a['sort_order'] - (int) $b['sort_order'];
		} );
		foreach ( $forms as $f ) {
			if ( 'true' === $f['is_main'] ) {
				return $f['form_id'];
			}
		}
		return $forms ? $forms[0]['form_id'] : '';
	}

	/** Rebuild for a list of food IDs, or every food when $foods is null. */
	public static function rebuild( $foods = null ) {
		global $wpdb;
		$t = $wpdb->prefix . 'dd_nutrient_index';
		if ( null === $foods ) {
			$foods = array_keys( DD_Store::map_all( 'food' ) );
			$wpdb->query( "DELETE FROM `$t`" );
		}
		$nrv = array();
		foreach ( DD_Store::cct_all( 'dd_nutrients' ) as $n ) {
			if ( '' !== (string) $n['codex_nrv'] && (float) $n['codex_nrv'] > 0 ) {
				$nrv[ $n['nutrient_key'] ] = (float) $n['codex_nrv'];
			}
		}
		$units = array();
		foreach ( DD_Schema::nutrients() as $n ) {
			$units[ $n['col'] ] = $n['unit'];
		}
		$now = current_time( 'mysql' );

		foreach ( $foods as $food_id ) {
			$wpdb->delete( $t, array( 'food_id' => $food_id ) );
			$post_id = DD_Store::map_get( 'food', $food_id );
			if ( ! $post_id ) {
				continue;
			}
			$cats  = wp_get_object_terms( $post_id, 'food-category', array( 'fields' => 'slugs' ) );
			$forms = DD_Store::cct_all( 'dd_forms', 'food_id', $food_id );
			$ftype = array();
			foreach ( $forms as $f ) {
				$ftype[ $f['form_id'] ] = $f['form_type'];
			}
			$main     = self::main_form( $food_id, $forms );
			$measures = DD_Store::cct_all( 'dd_measures', 'food_id', $food_id );
			foreach ( DD_Store::cct_all( 'dd_profiles', 'food_id', $food_id ) as $p ) {
				$serving = null;
				foreach ( $measures as $m ) {
					if ( 'true' === $m['is_serving'] && $m['form_id'] === $p['form_id'] ) {
						$serving = $m;
					}
				}
				if ( ! $serving ) {
					foreach ( $measures as $m ) {
						if ( 'true' === $m['is_serving'] && '' === (string) $m['form_id'] ) {
							$serving = $m;
						}
					}
				}
				$sg     = $serving ? (float) $serving['quantity'] : null;
				$sdesc  = $serving ? trim( $serving['measure_name'] . ' (' . ( 0 + $serving['quantity'] ) . ' ' . $serving['unit'] . ')' ) : '';
				$liquid = 'per_100ml' === $p['basis'];
				foreach ( $units as $col => $unit ) {
					if ( ! isset( $p[ $col ] ) || '' === (string) $p[ $col ] ) {
						continue;
					}
					$v    = (float) $p[ $col ];
					$ps   = null !== $sg ? $v * $sg / 100 : null;
					$p100 = isset( $nrv[ $col ] ) ? $v / $nrv[ $col ] * 100 : null;
					$pser = ( isset( $nrv[ $col ] ) && null !== $ps ) ? $ps / $nrv[ $col ] * 100 : null;
					// With a realistic serving known, judge by the serving: per 100 g, dried spices
					// would count as rich in everything though nobody eats 100 g of them.
					$good = null !== $pser ? $pser >= 15 : ( null !== $p100 && $p100 >= ( $liquid ? 7.5 : 15 ) );
					$wpdb->insert( $t, array(
						'food_id'         => $food_id,
						'post_id'         => $post_id,
						'category'        => implode( '|', $cats ),
						'form_id'         => $p['form_id'],
						'form_type'       => $ftype[ $p['form_id'] ] ?? '',
						'is_main'         => $p['form_id'] === $main ? 1 : 0,
						'profile_id'      => $p['profile_id'],
						'nutrient_key'    => $col,
						'unit'            => $unit,
						'per_100'         => $v,
						'serving_g'       => $sg,
						'serving_desc'    => $sdesc,
						'per_serving'     => $ps,
						'pct_nrv_100'     => $p100,
						'pct_nrv_serving' => $pser,
						'good_source'     => $good ? 1 : 0,
						'data_status'     => $p['data_status'],
						'updated'         => $now,
					) );
				}
			}
		}
	}

	/** Foods ranked by a nutrient per serving (main forms only). */
	public static function top( $nutrient_key, $limit = 20, $category = '' ) {
		global $wpdb;
		$t   = $wpdb->prefix . 'dd_nutrient_index';
		$sql = $wpdb->prepare( "SELECT * FROM `$t` WHERE nutrient_key = %s AND is_main = 1 AND per_serving IS NOT NULL", $nutrient_key );
		if ( $category ) {
			$sql .= $wpdb->prepare( ' AND category LIKE %s', '%' . $wpdb->esc_like( $category ) . '%' );
		}
		$sql .= $wpdb->prepare( ' ORDER BY per_serving DESC LIMIT %d', $limit );
		return $wpdb->get_results( $sql, ARRAY_A );
	}
}
