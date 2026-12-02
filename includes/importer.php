<?php
/**
 * Batch importer. Validates the whole batch first; if any row has an error, nothing is written.
 */
class DD_Importer {

	const ORDER = array( 'categories.csv', 'sources.csv', 'nutrients.csv', 'references.csv', 'foods.csv',
		'forms.csv', 'varieties.csv', 'profiles.csv', 'measures.csv', 'names.csv', 'facts.csv', 'effects.csv',
		'life_stages.csv', 'prep.csv', 'guides.csv', 'guide_sample_days.csv', 'products_links.csv' );

	private $batch  = array();
	private $report = array( 'errors' => array(), 'warnings' => array(), 'counts' => array(), 'foods' => array() );
	private $foods_touched = array();
	private $dry;
	private $via;

	public function __construct( $dry_run = false, $via = 'import' ) {
		$this->dry = $dry_run;
		$this->via = $via;
	}

	private function count( $file, $what ) {
		if ( ! isset( $this->report['counts'][ $file ] ) ) {
			$this->report['counts'][ $file ] = array( 'created' => 0, 'updated' => 0, 'unchanged' => 0, 'deleted' => 0 );
		}
		$this->report['counts'][ $file ][ $what ]++;
	}

	private function warn( $file, $msg, $line = '' ) {
		$this->report['warnings'][] = array( 'file' => $file, 'line' => $line, 'message' => $msg );
	}

	/** Run a batch from a folder or zip. Returns the report array. */
	public function run( $path ) {
		foreach ( array_keys( DD_Schema::ccts() ) as $slug ) {
			if ( ! DD_Store::cct_exists( $slug ) ) {
				$this->report['errors'][] = array( 'file' => '', 'line' => '', 'message' => "JetEngine content type $slug is missing. Import the DailyDine JetEngine file first." );
			}
		}
		if ( ! post_type_exists( 'foods' ) ) {
			$this->report['errors'][] = array( 'file' => '', 'line' => '', 'message' => 'The Foods post type is not registered.' );
		}
		if ( $this->report['errors'] ) {
			return $this->report;
		}

		// A filled writer's template (.docx): read it into a batch and run that.
		if ( preg_match( '/\.docx$/i', $path ) ) {
			$doc = DD_Docx::read( $path );
			if ( is_wp_error( $doc ) ) {
				$this->report['errors'][] = array( 'file' => '', 'line' => '', 'message' => $doc->get_error_message() );
				return $this->report;
			}
			$this->report['dir']  = $path; // "Import now" reads the same document again
			$this->report['docx'] = array( 'food_id' => $doc['food_id'], 'name' => $doc['name'], 'exists' => $doc['exists'] );
			foreach ( $doc['notes'] as $n ) {
				$this->warn( 'Word document', $n );
			}
			$report = $this->run_batch( $doc['batch'] );
			if ( ! $this->dry && ! $report['errors'] ) {
				$post_id = DD_Store::map_get( 'food', $doc['food_id'] );
				if ( $post_id ) {
					update_post_meta( $post_id, '_dd_writer_sources', $doc['smap'] ); // so S1, S2… keep working in the food editor
				}
			}
			return $report;
		}

		$dir = DD_CSV::find_batch_dir( $path );
		if ( is_wp_error( $dir ) ) {
			$this->report['errors'][] = array( 'file' => '', 'line' => '', 'message' => $dir->get_error_message() );
			return $this->report;
		}
		$this->report['dir'] = $dir;
		$batch = array();
		foreach ( glob( trailingslashit( $dir ) . '*.csv' ) as $p ) {
			$name = strtolower( basename( $p ) );
			if ( ! in_array( $name, self::ORDER, true ) ) {
				$this->warn( $name, 'Unknown file name; skipped.' );
				continue;
			}
			$batch[ $name ] = DD_CSV::read( $p );
		}
		return $this->run_batch( $batch );
	}

	/**
	 * Run rows already in memory (file name => list of rows), as the food editor does. Same checks,
	 * same rules and the same change log as a file import.
	 */
	public function run_batch( $batch ) {
		if ( $this->report['errors'] ) {
			return $this->report;
		}
		$this->batch = $batch;
		$this->check_columns();
		$this->assign_ids();

		$v = new DD_Validator( $this->batch );
		$v->lenient_food = ( 'editor' === $this->via );
		$v->run();
		$this->report['errors']   = array_merge( $this->report['errors'], $v->errors );
		$this->report['warnings'] = array_merge( $this->report['warnings'], $v->warnings );
		if ( $this->report['errors'] ) {
			return $this->report;
		}

		foreach ( self::ORDER as $file ) {
			if ( empty( $this->batch[ $file ] ) ) {
				continue;
			}
			switch ( $file ) {
				case 'categories.csv':
					$this->import_categories();
					break;
				case 'foods.csv':
					$this->import_posts( 'foods', 'food' );
					break;
				case 'guides.csv':
					$this->import_posts( 'guides', 'guide' );
					break;
				case 'guide_sample_days.csv':
					$this->import_sample_days();
					break;
				case 'products_links.csv':
					$this->import_product_links();
					break;
				default:
					$this->import_cct( DD_Schema::cct_for_csv( $file ) );
			}
		}

		if ( ! $this->dry ) {
			$this->import_made_from();
			$foods = array_keys( $this->foods_touched );
			DD_Index::rebuild( $foods );
			DD_Derive::run( $foods );
			$this->report['foods'] = $this->apply_publish_rule( $foods );
		}
		return $this->report;
	}

	/** Warn about unknown columns; error when a required column is missing from a file. */
	private function check_columns() {
		$expected = array();
		$fd       = DD_Schema::post_type( 'foods' );
		$expected['foods.csv'] = array_merge( array( 'post_title', 'post_excerpt', 'post_content', 'post_status', 'category', 'collections', 'allergens', 'dietary', 'made_from', 'seo_title', 'seo_description', 'focus_keyword', 'featured_image' ), wp_list_pluck( $fd['fields'], 'name' ) );
		$gd = DD_Schema::post_type( 'guides' );
		$expected['guides.csv'] = array_merge( array( 'post_title', 'post_excerpt', 'post_content', 'post_status', 'seo_title', 'seo_description', 'focus_keyword' ), wp_list_pluck( $gd['fields'], 'name' ) );
		foreach ( DD_Schema::ccts() as $c ) {
			$expected[ $c['csv'] ] = array_merge( wp_list_pluck( $c['fields'], 'name' ), array( 'delete' ) );
		}
		$expected['categories.csv']        = array( 'slug', 'name', 'parent', 'description', 'compare_columns', 'compare_form', 'compare_basis', 'sort_order' );
		$expected['guide_sample_days.csv'] = array( 'guide_id', 'list', 'food_id', 'measure_id', 'count' );
		$expected['products_links.csv']    = array( 'product_sku', 'food_id' );

		foreach ( $this->batch as $file => $rows ) {
			if ( ! $rows ) {
				continue;
			}
			$cols = array_diff( array_keys( $rows[0] ), array( '_line' ) );
			foreach ( array_diff( $cols, $expected[ $file ] ) as $extra ) {
				$this->warn( $file, "Unknown column '$extra' ignored." );
			}
			$required = array();
			if ( isset( DD_Schema::ccts()[ DD_Schema::cct_for_csv( $file ) ] ) ) {
				foreach ( DD_Schema::cct( DD_Schema::cct_for_csv( $file ) )['fields'] as $f ) {
					if ( $f['req'] ) {
						$required[] = $f['name'];
					}
				}
			}
			foreach ( array_diff( $required, $cols ) as $missing ) {
				$this->report['errors'][] = array( 'file' => $file, 'line' => 1, 'message' => "Required column '$missing' is missing." );
			}
		}
	}

	/** Give rows with a blank ID the next free stable ID. */
	private function assign_ids() {
		$targets = array( 'foods.csv' => array( 'dd_food_id', 'FOOD', array_keys( DD_Store::map_all( 'food' ) ) ),
			'guides.csv' => array( 'dd_guide_id', 'GUIDE', array_keys( DD_Store::map_all( 'guide' ) ) ) );
		foreach ( DD_Schema::ccts() as $slug => $c ) {
			if ( $c['prefix'] ) {
				$targets[ $c['csv'] ] = array( $c['id_col'], $c['prefix'], DD_Store::cct_exists( $slug ) ? DD_Store::cct_ids( $slug, $c['id_col'] ) : array() );
			}
		}
		foreach ( $targets as $file => $t ) {
			list( $col, $prefix, $used ) = $t;
			if ( empty( $this->batch[ $file ] ) ) {
				continue;
			}
			foreach ( $this->batch[ $file ] as $r ) {
				if ( ! empty( $r[ $col ] ) ) {
					$used[] = $r[ $col ];
				}
			}
			foreach ( $this->batch[ $file ] as $i => $r ) {
				if ( empty( $r[ $col ] ) ) {
					$id = DD_Store::next_id( $prefix, $used );
					$used[] = $id;
					$this->batch[ $file ][ $i ][ $col ] = $id;
					$this->warn( $file, "New row given ID $id.", $r['_line'] );
				}
			}
		}
	}

	/** True when a Foods or Guides row would change the post's title, texts or fields. */
	private function post_changes( $post_id, $r, $fields ) {
		$p = get_post( $post_id );
		if ( (string) $p->post_title !== (string) ( $r['post_title'] ?? '' ) || (string) $p->post_excerpt !== (string) ( $r['post_excerpt'] ?? '' ) ) {
			return true;
		}
		if ( '' !== trim( $r['post_content'] ?? '' ) && trim( $p->post_content ) !== trim( $r['post_content'] ) ) {
			return true;
		}
		foreach ( $this->stored_values( $r, $fields ) as $k => $v ) {
			if ( str_replace( "\r", '', (string) get_post_meta( $post_id, $k, true ) ) !== str_replace( "\r", '', (string) $v ) ) {
				return true;
			}
		}
		return false;
	}

	/** Warn in a trial when a record was last changed in the food editor: importing replaces those edits. */
	private function warn_if_edited( $file, $table, $id, $line ) {
		global $wpdb;
		$last = $wpdb->get_row( $wpdb->prepare(
			"SELECT via, changed FROM {$wpdb->prefix}dd_changelog WHERE record_table = %s AND record_id = %s ORDER BY id DESC LIMIT 1",
			$table, $id
		), ARRAY_A );
		if ( $last && 'editor' === $last['via'] ) {
			$this->warn( $file, "$id was edited in the food editor on " . mysql2date( 'j M Y', $last['changed'] ) . '; importing this file replaces those edits with the values in the file.', $line );
		}
	}

	private static function switch_value( $v ) {
		return in_array( strtolower( $v ), array( 'yes', 'true', '1' ), true ) ? 'true' : 'false';
	}

	/** Turn a CSV row into the values stored for a set of fields. */
	private function stored_values( $row, $fields ) {
		$out = array();
		foreach ( $fields as $f ) {
			$n = $f['name'];
			if ( ! array_key_exists( $n, $row ) || 'repeater' === $f['type'] ) {
				continue;
			}
			$v = $row[ $n ];
			if ( 'switcher' === $f['type'] && '' !== $v ) {
				$v = self::switch_value( $v );
			} elseif ( 'media' === $f['type'] && '' !== $v && ! ctype_digit( $v ) ) {
				$v = (string) DD_Store::media_id( $v );
				if ( '0' === $v ) {
					continue;
				}
			} elseif ( 'number' === $f['type'] && '' !== $v ) {
				$v = (string) ( 0 + $v );
			} elseif ( 'dd_key_points' === $n ) {
				$v = implode( "\n", DD_CSV::multi( $v ) );
			}
			$out[ $n ] = $v;
		}
		return $out;
	}

	/* ---------------------------------------------------------------- CCT rows */

	private function import_cct( $slug ) {
		$c    = DD_Schema::cct( $slug );
		$file = $c['csv'];
		foreach ( $this->batch[ $file ] as $r ) {
			$id = $r[ $c['id_col'] ];
			if ( ! empty( $r['food_id'] ) ) {
				$this->foods_touched[ $r['food_id'] ] = true;
			}
			if ( isset( $r['delete'] ) && 'yes' === strtolower( $r['delete'] ) ) {
				if ( ! $this->dry ) {
					$old = DD_Store::cct_get( $slug, $c['id_col'], $id );
					if ( $old && ! empty( $old['food_id'] ) ) {
						$this->foods_touched[ $old['food_id'] ] = true;
					}
					DD_Store::cct_delete( $slug, $c['id_col'], $id, $this->via );
				}
				$this->count( $file, 'deleted' );
				continue;
			}
			$data = array_map( function ( $v ) {
				return '' === $v ? null : $v; // NULL, not '', so strict MySQL accepts blanks in number columns.
			}, $this->stored_values( $r, $c['fields'] ) );
			if ( $this->dry ) {
				$old = DD_Store::cct_get( $slug, $c['id_col'], $id );
				$what = 'created';
				if ( $old ) {
					$what = 'unchanged';
					foreach ( $data as $k => $v ) {
						if ( (string) ( $old[ $k ] ?? '' ) !== (string) $v ) {
							$what = 'updated';
							break;
						}
					}
					if ( 'updated' === $what && 'editor' !== $this->via ) {
						$this->warn_if_edited( $file, $slug, $id, $r['_line'] );
					}
				}
				$this->count( $file, $what );
				continue;
			}
			$this->count( $file, DD_Store::cct_upsert( $slug, $c['id_col'], $data, $this->via ) );
		}
	}

	/* ---------------------------------------------------------------- Foods and Guides */

	private function import_posts( $post_type, $map_type ) {
		$pt   = DD_Schema::post_type( $post_type );
		$file = $pt['csv'];
		foreach ( $this->batch[ $file ] as $r ) {
			$sid     = $r[ $pt['id_col'] ];
			$post_id = DD_Store::map_get( $map_type, $sid );
			if ( 'food' === $map_type ) {
				$this->foods_touched[ $sid ] = true;
			}
			if ( $this->dry ) {
				$what = $post_id ? ( $this->post_changes( $post_id, $r, $pt['fields'] ) ? 'updated' : 'unchanged' ) : 'created';
				$this->count( $file, $what );
				if ( 'updated' === $what ) {
					$this->warn_if_edited( $file, $post_type, $sid, $r['_line'] );
				}
				continue;
			}
			$post = array(
				'post_type'    => $post_type,
				'post_title'   => $r['post_title'],
				'post_excerpt' => $r['post_excerpt'] ?? '',
			);
			// The introduction is usually written on the site, so a blank cell in a file leaves it alone.
			if ( 'editor' === $this->via || '' !== trim( $r['post_content'] ?? '' ) ) {
				$post['post_content'] = $r['post_content'] ?? '';
			}
			$wanted = ( 'publish' === ( $r['post_status'] ?? '' ) ) ? 'publish' : 'draft';
			if ( $post_id ) {
				$post['ID'] = $post_id;
				$before      = get_post( $post_id, ARRAY_A );
				wp_update_post( wp_slash( $post ) );
				$this->count( $file, 'updated' );
			} else {
				$post['post_status'] = 'draft';
				$post_id             = wp_insert_post( wp_slash( $post ), true );
				if ( is_wp_error( $post_id ) ) {
					$this->report['errors'][] = array( 'file' => $file, 'line' => $r['_line'], 'message' => $post_id->get_error_message() );
					continue;
				}
				DD_Store::map_set( $map_type, $sid, $post_id );
				$before = null;
				$this->count( $file, 'created' );
			}
			update_post_meta( $post_id, '_dd_wanted_status', $wanted );
			$meta = $this->stored_values( $r, $pt['fields'] );
			foreach ( $meta as $k => $v ) {
				update_post_meta( $post_id, $k, wp_slash( $v ) );
			}
			$this->set_seo( $post_id, $r );
			if ( '' !== ( $r['featured_image'] ?? '' ) ) {
				$img = DD_Store::media_id( $r['featured_image'] );
				if ( $img ) {
					set_post_thumbnail( $post_id, $img );
				} else {
					$this->warn( $file, "Featured image '{$r['featured_image']}' is not in the Media Library.", $r['_line'] );
				}
			}
			DD_Store::log( $post_type, $sid, $before ? 'update' : 'create', $before ? array( 'post_title' => $before['post_title'] ) : null, array_merge( $post, $meta ), $this->via );

			if ( 'foods' === $post_type ) {
				$this->set_terms( $post_id, $r['category'] ?? '', 'food-category', false );
				$this->set_terms( $post_id, $r['collections'] ?? '', 'food_collection', true );
				$this->set_terms( $post_id, $r['dietary'] ?? '', 'food_dietary', true );
				$allergens = $r['allergens'] ?? '';
				update_post_meta( $post_id, '_dd_allergens_checked', '' === $allergens ? '' : 'yes' );
				$this->set_terms( $post_id, 'none' === strtolower( $allergens ) ? '' : $allergens, 'food_allergen', true );
			} else {
				wp_update_post( array( 'ID' => $post_id, 'post_status' => $wanted ) );
			}
		}
	}

	/**
	 * Search title, description and keywords, written where SEOPress reads them (and Rank Math too, if
	 * that is active), so they can still be edited in the SEO box. Blank cells leave existing values alone.
	 * The site name is added to the title as plain text, so it works whatever the title variables are.
	 */
	private function set_seo( $post_id, $r ) {
		$title = trim( $r['seo_title'] ?? '' );
		$desc  = trim( $r['seo_description'] ?? '' );
		$kw    = trim( $r['focus_keyword'] ?? '' );
		if ( '' !== $title ) {
			$site = get_bloginfo( 'name' );
			if ( $site && false === stripos( $title, $site ) ) {
				$title .= ' – ' . $site;
			}
			update_post_meta( $post_id, '_seopress_titles_title', $title );
		}
		if ( '' !== $desc ) {
			update_post_meta( $post_id, '_seopress_titles_desc', $desc );
		}
		if ( '' !== $kw ) {
			update_post_meta( $post_id, '_seopress_analysis_target_kw', $kw );
		}
		if ( class_exists( 'RankMath' ) ) {
			if ( '' !== $title ) {
				update_post_meta( $post_id, 'rank_math_title', $title );
			}
			if ( '' !== $desc ) {
				update_post_meta( $post_id, 'rank_math_description', $desc );
			}
			if ( '' !== $kw ) {
				update_post_meta( $post_id, 'rank_math_focus_keyword', $kw );
			}
		}
	}

	private function set_terms( $post_id, $cell, $taxonomy, $create ) {
		if ( ! taxonomy_exists( $taxonomy ) ) {
			if ( '' !== $cell ) {
				$this->warn( '', "Taxonomy $taxonomy is not registered; '$cell' was not set." );
			}
			return;
		}
		$ids = array();
		foreach ( DD_CSV::multi( $cell ) as $slug ) {
			$t = term_exists( $slug, $taxonomy );
			if ( ! $t && $create ) {
				$t = wp_insert_term( ucwords( str_replace( '-', ' ', $slug ) ), $taxonomy, array( 'slug' => $slug ) );
			}
			if ( $t && ! is_wp_error( $t ) ) {
				$ids[] = (int) $t['term_id'];
			}
		}
		wp_set_object_terms( $post_id, $ids, $taxonomy, false );
	}

	private function import_sample_days() {
		$by = array();
		foreach ( $this->batch['guide_sample_days.csv'] as $r ) {
			$key = 'plant' === $r['list'] ? 'dd_sample_day_plant' : 'dd_sample_day';
			$by[ $r['guide_id'] ][ $key ][] = array( 'food_id' => $r['food_id'], 'measure_id' => $r['measure_id'], 'count' => $r['count'] );
		}
		foreach ( $by as $gid => $lists ) {
			$post_id = DD_Store::map_get( 'guide', $gid );
			foreach ( $lists as $key => $items ) {
				$this->count( 'guide_sample_days.csv', 'updated' );
				if ( $this->dry || ! $post_id ) {
					continue;
				}
				$repeater = array();
				foreach ( $items as $i => $it ) {
					$repeater[ 'item-' . $i ] = $it;
				}
				update_post_meta( $post_id, $key, $repeater );
			}
		}
	}

	/* ---------------------------------------------------------------- categories */

	private function import_categories() {
		$rows = $this->batch['categories.csv'];
		usort( $rows, function ( $a, $b ) {
			return strcmp( (string) ( '' !== $a['parent'] ), (string) ( '' !== $b['parent'] ) );
		} );
		foreach ( $rows as $r ) {
			$existing = term_exists( $r['slug'], 'food-category' );
			if ( $this->dry ) {
				$this->count( 'categories.csv', $existing ? 'updated' : 'created' );
				continue;
			}
			$parent = 0;
			if ( '' !== $r['parent'] ) {
				$p      = term_exists( $r['parent'], 'food-category' );
				$parent = $p ? (int) $p['term_id'] : 0;
			}
			$args = array( 'slug' => $r['slug'], 'parent' => $parent, 'description' => $r['description'] ?? '' );
			if ( $existing ) {
				wp_update_term( (int) $existing['term_id'], 'food-category', array_merge( $args, array( 'name' => $r['name'] ) ) );
				$term_id = (int) $existing['term_id'];
				$this->count( 'categories.csv', 'updated' );
			} else {
				$t = wp_insert_term( $r['name'], 'food-category', $args );
				if ( is_wp_error( $t ) ) {
					$this->report['errors'][] = array( 'file' => 'categories.csv', 'line' => $r['_line'], 'message' => $t->get_error_message() );
					continue;
				}
				$term_id = (int) $t['term_id'];
				$this->count( 'categories.csv', 'created' );
			}
			foreach ( array( 'compare_columns', 'compare_form', 'compare_basis', 'sort_order' ) as $k ) {
				update_term_meta( $term_id, 'dd_' . $k, $r[ $k ] ?? '' );
			}
		}
	}

	/* ---------------------------------------------------------------- relations */

	/** Find a JetEngine relation ID by its name. */
	public static function relation_id( $name ) {
		global $wpdb;
		$t = $wpdb->prefix . 'jet_post_types';
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) ) {
			return 0;
		}
		foreach ( $wpdb->get_results( "SELECT id, labels, args FROM `$t` WHERE status = 'relation'", ARRAY_A ) as $r ) {
			$labels = maybe_unserialize( $r['labels'] );
			$args   = maybe_unserialize( $r['args'] );
			$n      = is_array( $labels ) && ! empty( $labels['name'] ) ? $labels['name'] : ( is_array( $args ) ? ( $args['name'] ?? '' ) : '' );
			if ( 0 === strcasecmp( trim( $n ), $name ) ) {
				return (int) $r['id'];
			}
		}
		return 0;
	}

	/** Link two objects through a JetEngine relation; falls back to the relation's table. */
	public static function relate( $rel_id, $parent_id, $child_id ) {
		if ( function_exists( 'jet_engine' ) && isset( jet_engine()->relations ) ) {
			$rel = jet_engine()->relations->get_active_relations( $rel_id );
			if ( $rel && method_exists( $rel, 'update' ) ) {
				$rel->update( $parent_id, $child_id );
				return true;
			}
		}
		global $wpdb;
		$table = $wpdb->prefix . 'jet_rel_' . $rel_id;
		if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
			$table = $wpdb->prefix . 'jet_rel_default';
			if ( ! $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) ) {
				return false;
			}
		}
		$exists = $wpdb->get_var( $wpdb->prepare(
			"SELECT _ID FROM `$table` WHERE rel_id = %s AND parent_object_id = %d AND child_object_id = %d",
			$rel_id, $parent_id, $child_id
		) );
		if ( ! $exists ) {
			$wpdb->insert( $table, array( 'created' => current_time( 'mysql' ), 'rel_id' => $rel_id, 'parent_rel' => 0,
				'parent_object_id' => $parent_id, 'child_object_id' => $child_id ) );
		}
		return true;
	}

	private function import_made_from() {
		if ( empty( $this->batch['foods.csv'] ) ) {
			return;
		}
		$rel = self::relation_id( 'Food made from' );
		foreach ( $this->batch['foods.csv'] as $r ) {
			$parents = DD_CSV::multi( $r['made_from'] ?? '' );
			$child   = DD_Store::map_get( 'food', $r['dd_food_id'] );
			update_post_meta( $child, '_dd_made_from', implode( '|', $parents ) );
			foreach ( $parents as $p ) {
				$pid = DD_Store::map_get( 'food', $p );
				if ( ! $rel || ! self::relate( $rel, $pid, $child ) ) {
					$this->warn( 'foods.csv', "Relation 'Food made from' not found; $p to {$r['dd_food_id']} kept in post meta only.", $r['_line'] );
				}
			}
		}
	}

	private function import_product_links() {
		$rel = self::relation_id( 'Food products' );
		foreach ( $this->batch['products_links.csv'] as $r ) {
			$pid = function_exists( 'wc_get_product_id_by_sku' ) ? wc_get_product_id_by_sku( $r['product_sku'] ) : 0;
			$fid = DD_Store::map_get( 'food', $r['food_id'] );
			if ( ! $pid ) {
				$this->warn( 'products_links.csv', "No product with SKU {$r['product_sku']}; skipped.", $r['_line'] );
				continue;
			}
			if ( ! $fid && ! $this->dry ) {
				$this->warn( 'products_links.csv', "Unknown food {$r['food_id']}; skipped.", $r['_line'] );
				continue;
			}
			if ( ! $this->dry && ( ! $rel || ! self::relate( $rel, $fid, $pid ) ) ) {
				$this->warn( 'products_links.csv', "Relation 'Food products' not found; link not saved.", $r['_line'] );
				continue;
			}
			$this->count( 'products_links.csv', 'updated' );
		}
	}

	/* ---------------------------------------------------------------- publish rule */

	/** Required data for a food to go live. Returns a list of what is missing. */
	public static function missing_for_publish( $food_id ) {
		$post_id = DD_Store::map_get( 'food', $food_id );
		$miss    = array();
		$post    = get_post( $post_id );
		if ( ! $post ) {
			return array( 'food post' );
		}
		if ( '' === trim( $post->post_excerpt ) ) {
			$miss[] = 'short definition';
		}
		foreach ( array( 'dd_food_kind' => 'food kind', 'dd_raw_or_cooked' => 'raw/cooked verdict', 'dd_key_points' => 'key points', 'dd_reviewed_on' => 'checked date' ) as $k => $label ) {
			if ( '' === (string) get_post_meta( $post_id, $k, true ) ) {
				$miss[] = $label;
			}
		}
		if ( ! wp_get_object_terms( $post_id, 'food-category', array( 'fields' => 'ids' ) ) ) {
			$miss[] = 'category';
		}
		if ( 'yes' !== get_post_meta( $post_id, '_dd_allergens_checked', true ) ) {
			$miss[] = 'allergens (or none)';
		}
		$forms = DD_Store::cct_all( 'dd_forms', 'food_id', $food_id );
		if ( ! $forms ) {
			$miss[] = 'a form';
		}
		$main = DD_Index::main_form( $food_id, $forms );
		$prof = null;
		foreach ( DD_Store::cct_all( 'dd_profiles', 'food_id', $food_id ) as $p ) {
			if ( $p['form_id'] === $main ) {
				$prof = $p;
			}
		}
		if ( ! $prof ) {
			$miss[] = 'nutrient profile for the main form';
		} else {
			foreach ( array( 'energy_kcal', 'protein_g', 'fat_g', 'carbs_g', 'fibre_g' ) as $n ) {
				if ( '' === (string) $prof[ $n ] ) {
					$miss[] = "$n in the main profile";
				}
			}
		}
		$serving = false;
		foreach ( DD_Store::cct_all( 'dd_measures', 'food_id', $food_id ) as $m ) {
			if ( 'true' === $m['is_serving'] && ( $m['form_id'] === $main || '' === $m['form_id'] ) ) {
				$serving = true;
			}
		}
		if ( ! $serving ) {
			$miss[] = 'a realistic serving for the main form';
		}
		$storage = false;
		foreach ( DD_Store::cct_all( 'dd_prep', 'food_id', $food_id ) as $p ) {
			if ( 'storage' === $p['type'] ) {
				$storage = true;
			}
		}
		if ( ! $storage ) {
			$miss[] = 'a storage row';
		}
		$use = false;
		foreach ( DD_Store::cct_all( 'dd_facts', 'food_id', $food_id ) as $f ) {
			if ( 'culinary_use' === $f['fact_type'] ) {
				$use = true;
			}
		}
		if ( ! $use ) {
			$miss[] = 'a culinary-use fact';
		}
		return $miss;
	}

	/**
	 * Status rule. Imports never unpublish: a food you have published stays published. New foods arrive as
	 * drafts unless the CSV says publish and nothing required is missing. An existing draft is published
	 * only when the CSV says publish and it is complete.
	 */
	private function apply_publish_rule( $foods ) {
		$out = array();
		foreach ( $foods as $fid ) {
			$post_id = DD_Store::map_get( 'food', $fid );
			if ( ! $post_id ) {
				continue;
			}
			$miss    = self::missing_for_publish( $fid );
			$wanted  = get_post_meta( $post_id, '_dd_wanted_status', true );
			$current = get_post_status( $post_id );
			if ( 'publish' === $wanted && ! $miss && 'publish' !== $current ) {
				wp_update_post( array( 'ID' => $post_id, 'post_status' => 'publish' ) );
				$current = 'publish';
			}
			if ( 'publish' === $current && $miss ) {
				$this->warn( 'foods.csv', "$fid is published but now missing: " . implode( ', ', $miss ) . '.' );
			} elseif ( 'publish' === $wanted && $miss ) {
				$this->warn( 'foods.csv', "$fid kept as draft; missing: " . implode( ', ', $miss ) . '.' );
			}
			$out[] = array( 'food_id' => $fid, 'title' => get_the_title( $post_id ), 'status' => $current, 'missing' => $miss );
		}
		return $out;
	}
}
