<?php
/**
 * Batch validation. Errors stop the whole batch; warnings are reported and the batch imports.
 */
class DD_Validator {

	public $errors   = array();
	public $warnings = array();

	/** The food editor saves drafts in progress: empty required Foods fields are left to the publish rule. */
	public $lenient_food = false;

	/** @var array Batch rows keyed by CSV file name. */
	private $batch;
	/** @var array Known stable IDs per record type, from the database and the batch. */
	private $known = array();
	/** @var array form_id => food_id */
	private $form_food = array();
	/** @var array source_id => tier */
	private $tiers = array();

	public function __construct( $batch ) {
		$this->batch = $batch;
	}

	private function err( $file, $row, $msg ) {
		$this->errors[] = array( 'file' => $file, 'line' => isset( $row['_line'] ) ? $row['_line'] : '', 'message' => $msg );
	}

	private function warn( $file, $row, $msg ) {
		$this->warnings[] = array( 'file' => $file, 'line' => isset( $row['_line'] ) ? $row['_line'] : '', 'message' => $msg );
	}

	private function rows( $file ) {
		return isset( $this->batch[ $file ] ) ? $this->batch[ $file ] : array();
	}

	/** Build the lookup sets from the database plus the batch. */
	private function index_known() {
		$foods = array_keys( DD_Store::map_all( 'food' ) );
		foreach ( $this->rows( 'foods.csv' ) as $r ) {
			$foods[] = $r['dd_food_id'];
		}
		$this->known['food'] = array_flip( $foods );

		foreach ( DD_Schema::ccts() as $slug => $c ) {
			$ids = DD_Store::cct_exists( $slug ) ? DD_Store::cct_ids( $slug, $c['id_col'] ) : array();
			foreach ( $this->rows( $c['csv'] ) as $r ) {
				$ids[] = $r[ $c['id_col'] ];
			}
			$this->known[ $slug ] = array_flip( $ids );
		}

		if ( DD_Store::cct_exists( 'dd_forms' ) ) {
			foreach ( DD_Store::cct_all( 'dd_forms' ) as $f ) {
				$this->form_food[ $f['form_id'] ] = $f['food_id'];
			}
		}
		foreach ( $this->rows( 'forms.csv' ) as $r ) {
			$this->form_food[ $r['form_id'] ] = $r['food_id'];
		}

		if ( DD_Store::cct_exists( 'dd_sources' ) ) {
			foreach ( DD_Store::cct_all( 'dd_sources' ) as $s ) {
				$this->tiers[ $s['source_id'] ] = $s['tier'];
			}
		}
		foreach ( $this->rows( 'sources.csv' ) as $r ) {
			$this->tiers[ $r['source_id'] ] = $r['tier'];
		}
	}

	/** Check one row's cells against field definitions. */
	/** Warn about [[…]] links whose target is not on the site yet (they show as plain text until it is). */
	private function check_links( $file, $row ) {
		foreach ( array( 'post_content', 'post_excerpt', 'summary', 'body', 'limitations', 'note', 'notes', 'instructions' ) as $col ) {
			if ( empty( $row[ $col ] ) || false === strpos( $row[ $col ], '[[' ) ) {
				continue;
			}
			preg_match_all( '/\[\[([^\]|]+?)(?:\|[^\]]*)?\]\]/', $row[ $col ], $m );
			foreach ( $m[1] as $t ) {
				if ( ! DD_Blocks::link_target( $t ) ) {
					$this->warn( $file, $row, "Link [[$t]] in $col has no published page yet, so it shows as plain text until that page is published." );
				}
			}
		}
	}

	private function check_fields( $file, $row, $fields, $is_delete ) {
		if ( ! $is_delete || 'foods.csv' === $file ) {
			$this->check_links( $file, $row );
		}
		foreach ( $fields as $f ) {
			$n = $f['name'];
			if ( ! array_key_exists( $n, $row ) ) {
				continue;
			}
			$v = $row[ $n ];
			if ( '' === $v ) {
				if ( $f['req'] && ! $is_delete && 'source_ids' !== $n ) { // missing sources are reported by check_sources()
					$this->err( $file, $row, "Required column '$n' is empty." );
				}
				continue;
			}
			switch ( $f['type'] ) {
				case 'select':
					if ( ! in_array( $v, $f['opts'], true ) ) {
						$this->err( $file, $row, "'$v' is not an allowed value for $n. Allowed: " . implode( ', ', $f['opts'] ) . '.' );
					}
					break;
				case 'number':
					if ( ! is_numeric( $v ) ) {
						$this->err( $file, $row, "$n must be a number, not '$v'." );
					}
					break;
				case 'date':
					if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $v ) ) {
						$this->err( $file, $row, "$n must be a date as YYYY-MM-DD, not '$v'." );
					}
					break;
				case 'switcher':
					if ( ! in_array( strtolower( $v ), array( 'yes', 'no', 'true', 'false', '1', '0' ), true ) ) {
						$this->err( $file, $row, "$n must be yes or no." );
					}
					break;
				case 'media':
					if ( ! DD_Store::media_id( $v ) ) {
						$this->warn( $file, $row, "$n: '$v' is not in the Media Library, so no image was set. Upload it first, then import again." );
					}
					break;
			}
		}
	}

	private function check_sources( $file, $row, $col, $required ) {
		$ids = DD_CSV::multi( isset( $row[ $col ] ) ? $row[ $col ] : '' );
		if ( ! $ids ) {
			if ( $required ) {
				$this->err( $file, $row, "Every row needs at least one source in $col." );
			}
			return $ids;
		}
		foreach ( $ids as $sid ) {
			if ( ! isset( $this->known['dd_sources'][ $sid ] ) ) {
				$this->err( $file, $row, "Source $sid is not in sources.csv or the site." );
			}
		}
		return $ids;
	}

	public function run() {
		$this->index_known();

		// Duplicate IDs inside a file.
		$files = array( 'foods.csv' => 'dd_food_id', 'guides.csv' => 'dd_guide_id' );
		foreach ( DD_Schema::ccts() as $c ) {
			$files[ $c['csv'] ] = $c['id_col'];
		}
		foreach ( $files as $file => $col ) {
			$seen = array();
			foreach ( $this->rows( $file ) as $r ) {
				$id = isset( $r[ $col ] ) ? $r[ $col ] : '';
				if ( '' !== $id && isset( $seen[ $id ] ) ) {
					$this->err( $file, $r, "ID $id appears more than once in this file." );
				}
				$seen[ $id ] = true;
			}
		}

		// Foods.
		$pt = DD_Schema::post_type( 'foods' );
		foreach ( $this->rows( 'foods.csv' ) as $r ) {
			$this->check_fields( 'foods.csv', $r, $pt['fields'], $this->lenient_food );
			if ( '' === ( isset( $r['post_title'] ) ? $r['post_title'] : '' ) ) {
				$this->err( 'foods.csv', $r, 'post_title (the English name) is required.' );
			}
			if ( '' === ( isset( $r['category'] ) ? $r['category'] : '' ) ) {
				$this->err( 'foods.csv', $r, 'category is required.' );
			} elseif ( ! term_exists( $r['category'], 'food-category' ) && ! $this->category_in_batch( $r['category'] ) ) {
				$this->err( 'foods.csv', $r, "Category '{$r['category']}' does not exist in food-category or categories.csv." );
			}
			foreach ( DD_CSV::multi( isset( $r['made_from'] ) ? $r['made_from'] : '' ) as $m ) {
				if ( ! isset( $this->known['food'][ $m ] ) ) {
					$this->err( 'foods.csv', $r, "made_from refers to unknown food $m." );
				}
			}
			if ( ! empty( $r['dd_primary_form'] ) && ! isset( $this->form_food[ $r['dd_primary_form'] ] ) ) {
				$this->err( 'foods.csv', $r, "dd_primary_form {$r['dd_primary_form']} is not a known form." );
			}
			$len = function_exists( 'mb_strlen' ) ? mb_strlen( $r['post_excerpt'] ?? '' ) : strlen( $r['post_excerpt'] ?? '' );
			$t = $r['seo_title'] ?? '';
			if ( '' !== $t && strlen( $t ) > 52 ) {
				$this->warn( 'foods.csv', $r, 'seo_title is over 52 characters; with " – DailyDine" added, search results may cut it off.' );
			}
			$d = $r['seo_description'] ?? '';
			if ( '' !== $d && ( strlen( $d ) > 160 || strlen( $d ) < 70 ) ) {
				$this->warn( 'foods.csv', $r, 'seo_description should be 70-160 characters (it is ' . strlen( $d ) . ').' );
			}
			if ( $len > 400 ) {
				$this->warn( 'foods.csv', $r, 'Short definition is over 400 characters.' );
			}
		}

		// Guides.
		$gpt = DD_Schema::post_type( 'guides' );
		foreach ( $this->rows( 'guides.csv' ) as $r ) {
			$this->check_fields( 'guides.csv', $r, $gpt['fields'], false );
			if ( '' === ( $r['post_title'] ?? '' ) ) {
				$this->err( 'guides.csv', $r, 'post_title is required.' );
			}
		}
		$guide_ids = array_flip( array_keys( DD_Store::map_all( 'guide' ) ) );
		foreach ( $this->rows( 'guides.csv' ) as $r ) {
			$guide_ids[ $r['dd_guide_id'] ] = true;
		}
		foreach ( $this->rows( 'guide_sample_days.csv' ) as $r ) {
			if ( ! isset( $guide_ids[ $r['guide_id'] ?? '' ] ) ) {
				$this->err( 'guide_sample_days.csv', $r, 'Unknown guide_id ' . ( $r['guide_id'] ?? '' ) . '.' );
			}
			if ( ! isset( $this->known['food'][ $r['food_id'] ?? '' ] ) ) {
				$this->err( 'guide_sample_days.csv', $r, 'Unknown food_id ' . ( $r['food_id'] ?? '' ) . '.' );
			}
			if ( ! isset( $this->known['dd_measures'][ $r['measure_id'] ?? '' ] ) ) {
				$this->err( 'guide_sample_days.csv', $r, 'Unknown measure_id ' . ( $r['measure_id'] ?? '' ) . '.' );
			}
			if ( ! in_array( $r['list'] ?? '', array( 'main', 'plant' ), true ) ) {
				$this->err( 'guide_sample_days.csv', $r, "list must be 'main' or 'plant'." );
			}
		}

		// CCT rows.
		foreach ( DD_Schema::ccts() as $slug => $c ) {
			$file = $c['csv'];
			$fmap = DD_Schema::field_map( $c['fields'] );
			foreach ( $this->rows( $file ) as $r ) {
				$is_delete = isset( $r['delete'] ) && 'yes' === strtolower( $r['delete'] );
				$fields    = $c['fields'];
				// Culinary uses may be editorial: a source is welcome but not required.
				if ( 'dd_facts' === $slug && in_array( $r['fact_type'] ?? '', array( 'culinary_use', 'faq' ), true ) ) {
					foreach ( $fields as $i => $fd ) {
						if ( 'source_ids' === $fd['name'] ) {
							$fields[ $i ]['req'] = false;
						}
					}
					$fmap['source_ids']['req'] = false;
				} elseif ( isset( $fmap['source_ids'] ) ) {
					$fmap['source_ids']['req'] = DD_Schema::field_map( $c['fields'] )['source_ids']['req'];
				}
				$this->check_fields( $file, $r, $fields, $is_delete );
				if ( $is_delete ) {
					continue;
				}
				if ( isset( $fmap['food_id'] ) && '' !== ( $r['food_id'] ?? '' ) && ! isset( $this->known['food'][ $r['food_id'] ] ) ) {
					$this->err( $file, $r, "Unknown food_id {$r['food_id']}." );
				}
				if ( isset( $fmap['form_id'] ) && '' !== ( $r['form_id'] ?? '' ) ) {
					if ( ! isset( $this->form_food[ $r['form_id'] ] ) ) {
						$this->err( $file, $r, "Unknown form_id {$r['form_id']}." );
					} elseif ( $this->form_food[ $r['form_id'] ] !== ( $r['food_id'] ?? '' ) ) {
						$this->err( $file, $r, "Form {$r['form_id']} belongs to {$this->form_food[$r['form_id']]}, not {$r['food_id']}." );
					}
				}
				if ( isset( $fmap['source_ids'] ) && 'dd_sources' !== $slug ) {
					$ids = $this->check_sources( $file, $r, 'source_ids', $fmap['source_ids']['req'] );
					if ( $ids && 'dd_facts' === $slug ) {
						$best  = 3;
						$known = 0;
						foreach ( $ids as $sid ) {
							if ( isset( $this->tiers[ $sid ] ) && '' !== $this->tiers[ $sid ] ) {
								$best = min( $best, (int) $this->tiers[ $sid ] );
								$known++;
							}
						}
						if ( $known && 3 === $best ) {
							$this->err( $file, $r, 'This fact is backed only by tier-3 sources; add a tier-1 or tier-2 source.' );
						}
					}
				}
				if ( 'dd_facts' === $slug ) {
					if ( in_array( $r['fact_type'] ?? '', array( 'research', 'safety' ), true ) && '' === ( $r['evidence_type'] ?? '' ) ) {
						$this->err( $file, $r, 'Research and safety facts need an evidence_type.' );
					}
					if ( 'research' === ( $r['fact_type'] ?? '' ) && '' === ( $r['topics'] ?? '' ) ) {
						$this->warn( $file, $r, 'Research fact has no topics, so it will not appear in any guide.' );
					}
					if ( 'faq' === ( $r['fact_type'] ?? '' ) && '' === ( $r['summary'] ?? '' ) ) {
						$this->err( $file, $r, 'A quick answer needs its answer in summary.' );
					}
					if ( 'faq' === ( $r['fact_type'] ?? '' ) && '' === ( $r['source_ids'] ?? '' ) ) {
						$this->warn( $file, $r, 'Quick answer has no source; add one if the answer states a health or safety fact.' );
					}
					if ( 'culinary_use' === ( $r['fact_type'] ?? '' ) && '' === ( $r['use_tags'] ?? '' ) ) {
						$this->warn( $file, $r, 'Culinary-use fact has no use_tags.' );
					}
					if ( 'faq' !== ( $r['fact_type'] ?? '' ) && strlen( $r['headline'] ?? '' ) > 120 ) {
						$this->warn( $file, $r, 'Headline is over 120 characters.' );
					}
					if ( 'country' === ( $r['scope'] ?? '' ) && '' === ( $r['country'] ?? '' ) ) {
						$this->err( $file, $r, 'Scope is country but no country code is given.' );
					}
				}
				if ( 'dd_profiles' === $slug && '' !== ( $r['gi_source_ids'] ?? '' ) ) {
					$this->check_sources( $file, $r, 'gi_source_ids', false );
				}
				if ( 'dd_profiles' === $slug && '' !== ( $r['gi'] ?? '' ) && '' === ( $r['gi_source_ids'] ?? '' ) ) {
					$this->err( $file, $r, 'A glycaemic index value needs gi_source_ids.' );
				}
				if ( 'dd_sources' === $slug && ! preg_match( '#^https?://#', $r['url'] ?? '' ) ) {
					$this->err( $file, $r, 'Source URL must start with http:// or https://.' );
				}
			}
		}

		// One main form per food, one serving per form (warnings).
		$main = array();
		foreach ( $this->rows( 'forms.csv' ) as $r ) {
			if ( in_array( strtolower( $r['is_main'] ?? '' ), array( 'yes', 'true', '1' ), true ) ) {
				$main[ $r['food_id'] ] = ( $main[ $r['food_id'] ] ?? 0 ) + 1;
			}
		}
		foreach ( $main as $food => $n ) {
			if ( $n > 1 ) {
				$this->warn( 'forms.csv', array(), "$food has $n forms marked as main; the first is used." );
			}
		}

		// Categories.
		foreach ( $this->rows( 'categories.csv' ) as $r ) {
			if ( '' === ( $r['slug'] ?? '' ) || '' === ( $r['name'] ?? '' ) ) {
				$this->err( 'categories.csv', $r, 'slug and name are required.' );
			}
			if ( '' !== ( $r['parent'] ?? '' ) && ! term_exists( $r['parent'], 'food-category' ) && ! $this->category_in_batch( $r['parent'] ) ) {
				$this->err( 'categories.csv', $r, "Parent '{$r['parent']}' is not a known category." );
			}
		}

		return empty( $this->errors );
	}

	private function category_in_batch( $slug ) {
		foreach ( $this->rows( 'categories.csv' ) as $r ) {
			if ( ( $r['slug'] ?? '' ) === $slug ) {
				return true;
			}
		}
		return false;
	}
}
