<?php
/**
 * DailyDine → Food editor. One screen per food with a tab for every section of the food page.
 *
 * Every tab edits the same rows the importer writes (Foods post, Food Facts, Food Varieties…). Saving
 * sends the whole food to DD_Importer::run_batch(), so the checks, stable IDs, change log, nutrient
 * index and automatic labels work exactly as they do for a CSV import. If any row has an error,
 * nothing is saved and the rows with problems are marked.
 */
class DD_Editor {

	const CAP = 'edit_others_posts';

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ), 20 );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'wp_ajax_dd_editor_save', array( __CLASS__, 'ajax_save' ) );
		add_action( 'wp_ajax_dd_editor_source', array( __CLASS__, 'ajax_source' ) );
		add_action( 'admin_post_dd_food_xlsx', array( __CLASS__, 'download_xlsx' ) );
		add_action( 'admin_post_dd_new_food', array( __CLASS__, 'new_food' ) );
		add_filter( 'post_row_actions', array( __CLASS__, 'row_action' ), 10, 2 );
	}

	public static function menu() {
		add_submenu_page( 'dd-import', 'Food editor', 'Food editor', self::CAP, 'dd-food-editor', array( __CLASS__, 'page' ) );
	}

	public static function url( $fid, $tab = '' ) {
		return admin_url( 'admin.php?page=dd-food-editor&food=' . rawurlencode( $fid ) . ( $tab ? '#' . $tab : '' ) );
	}

	public static function row_action( $actions, $post ) {
		if ( 'foods' === $post->post_type && current_user_can( self::CAP ) ) {
			$fid = self::fid_for_post( $post->ID );
			$url = $fid ? self::url( $fid ) : admin_url( 'admin.php?page=dd-food-editor&post=' . $post->ID );
			$actions = array( 'dd_edit' => '<a href="' . esc_url( $url ) . '"><strong>Edit library content</strong></a>' ) + $actions;
		}
		return $actions;
	}

	private static function fid_for_post( $post_id ) {
		global $wpdb;
		return (string) $wpdb->get_var( $wpdb->prepare( "SELECT stable_id FROM {$wpdb->prefix}dd_ids WHERE record_type = 'food' AND object_id = %d", $post_id ) );
	}

	public static function assets( $hook ) {
		if ( false === strpos( (string) $hook, 'dd-food-editor' ) ) {
			return;
		}
		wp_enqueue_media();
		$base = plugins_url( 'assets/', DD_CORE_DIR . 'dd-core.php' );
		wp_enqueue_style( 'dd-editor', $base . 'editor.css', array(), DD_CORE_VERSION );
		wp_enqueue_script( 'dd-editor', $base . 'editor.js', array(), DD_CORE_VERSION, true );
	}

	/* ================================================================== section layout */

	/** Field definitions for a batch file: name => def (type, title, note, labels…). */
	private static function defs( $file ) {
		if ( 'foods.csv' === $file ) {
			return DD_Schema::field_map( DD_Schema::post_type( 'foods' )['fields'] );
		}
		return DD_Schema::field_map( DD_Schema::cct( DD_Schema::cct_for_csv( $file ) )['fields'] );
	}

	/**
	 * The lists on each tab. Each: file, the row filter (column => allowed values), the fields shown,
	 * label overrides, where it shows on the page, and how to write it.
	 */
	private static function lists() {
		return array(
			'background' => array( 'file' => 'facts.csv', 'filter' => array( 'fact_type' => array( 'description', 'other' ) ),
				'fields' => array( 'fact_type', 'headline', 'summary', 'body', 'source_ids' ),
				'title' => 'Background facts', 'add' => 'Add a background fact',
				'shows' => 'About section, under the introduction.',
				'help' => 'Origin, how it is made, history. One fact per card.' ),
			'faq' => array( 'file' => 'facts.csv', 'filter' => array( 'fact_type' => array( 'faq' ) ),
				'fields' => array( 'headline', 'summary', 'body', 'source_ids' ),
				'labels' => array( 'headline' => 'Question', 'summary' => 'Short answer', 'body' => 'More detail (optional)' ),
				'notes' => array( 'headline' => 'Write it the way people search: "Is cinnamon safe in pregnancy?"', 'summary' => 'Answer in the first words: Yes / No / It depends, then why. Two or three sentences.', 'body' => 'Shown under the short answer when the question is opened.' ),
				'title' => 'Questions and answers', 'add' => 'Add a question',
				'shows' => 'Quick answers section, near the top of the page, and in search results as FAQ.',
				'help' => 'Use the questions people actually ask (Google\'s "People also ask" is a good list). Order matters: the first questions show first.' ),
			'varieties' => array( 'file' => 'varieties.csv', 'filter' => array(),
				'fields' => array( 'name', 'scientific_name', 'image', 'taste', 'aroma', 'texture', 'look', 'notes', 'source_ids' ),
				'title' => 'Types (varieties)', 'add' => 'Add a type',
				'shows' => 'Types (Varieties) section: one card per type with its photo.',
				'help' => 'Notes about safety or composition (for example coumarin in cassia) show as a coloured note on the card.' ),
			'uses' => array( 'file' => 'facts.csv', 'filter' => array( 'fact_type' => array( 'culinary_use' ) ),
				'fields' => array( 'headline', 'summary', 'image', 'use_tags', 'form_id', 'source_ids' ),
				'labels' => array( 'headline' => 'Use', 'summary' => 'How to use it' ),
				'notes' => array( 'headline' => 'e.g. "Stir into uji or chai"' ),
				'title' => 'Ways to use it', 'add' => 'Add a use',
				'shows' => 'How to use section: one photo card per use. Uses also set the Food uses labels.',
				'help' => 'A source is welcome but not required for culinary uses.' ),
			'cooking' => array( 'file' => 'prep.csv', 'filter' => array( 'type' => array( 'preparation', 'cooking', 'handling' ) ),
				'fields' => array( 'type', 'headline', 'instructions', 'method', 'prep_condition', 'time_min', 'time_max', 'time_unit', 'temp_c', 'form_id', 'source_ids' ),
				'title' => 'Preparing and cooking', 'add' => 'Add a step or method',
				'shows' => 'How to use section, under the use cards, as timed tips.',
				'help' => 'Soaking, boiling times, pressure cooking. Times show as "25–40 minutes".' ),
			'effects' => array( 'file' => 'effects.csv', 'filter' => array(),
				'fields' => array( 'process', 'affects', 'direction', 'headline', 'size', 'note', 'form_id', 'source_ids' ),
				'title' => 'What processing changes', 'add' => 'Add an effect',
				'shows' => 'How to use section, last: "Boiling: lowers lectins to safe levels".',
				'help' => 'Only state a size of effect that a source gives.' ),
			'quality' => array( 'file' => 'facts.csv', 'filter' => array( 'fact_type' => array( 'quality', 'adulteration', 'contamination' ) ),
				'fields' => array( 'fact_type', 'headline', 'summary', 'body', 'limitations', 'scope', 'country', 'form_id', 'source_ids' ),
				'title' => 'Buying and quality', 'add' => 'Add a quality fact',
				'shows' => 'Buying and quality section. Contamination facts get a red label.',
				'help' => 'What to look for, common fakes, contamination risks. Use scope Country with a code (KE) for local issues.' ),
			'research' => array( 'file' => 'facts.csv', 'filter' => array( 'fact_type' => array( 'research', 'traditional_use' ) ),
				'fields' => array( 'fact_type', 'headline', 'evidence_type', 'summary', 'body', 'limitations', 'topics', 'form_id', 'source_ids' ),
				'labels' => array( 'headline' => 'Finding (the heading)', 'summary' => 'In short', 'body' => 'Full explanation' ),
				'notes' => array(
					'headline' => 'Say what was found, with honest strength: "May lower fasting blood sugar slightly". Under 120 characters.',
					'summary' => 'One or two sentences: who was studied, how much, what changed.',
					'body' => 'As long as it needs to be. Blank line = new paragraph. **bold**, lines starting with "- " become a list. Cite a source inside the text with its ID in brackets, e.g. [SRC-000012]; it becomes a numbered citation.',
					'limitations' => 'Who it does not apply to, dose, study size, what is still unknown. Shown in its own box.',
				),
				'title' => 'Research findings', 'add' => 'Add a finding', 'big' => true,
				'shows' => 'Health research section: one card per finding with its evidence type. Topics also set the Health topics labels and link the food to health guides.',
				'help' => 'Give each health claim its own finding, strongest evidence first. This is the section that answers "benefits of…" searches, so write it fully.' ),
			'stages' => array( 'file' => 'life_stages.csv', 'filter' => array(),
				'fields' => array( 'life_stage', 'status', 'headline', 'note', 'form_id', 'source_ids' ),
				'title' => 'Life stages', 'add' => 'Add life-stage advice',
				'shows' => 'Who it suits section: the coloured life-stage strip and a card per row. Avoid and With care also set the Take care labels.',
				'help' => 'Only add a life stage when a source gives advice for it; the page says "No specific advice" for the rest.' ),
			'safety' => array( 'file' => 'facts.csv', 'filter' => array( 'fact_type' => array( 'safety' ) ),
				'fields' => array( 'headline', 'evidence_type', 'summary', 'body', 'applies_to', 'limitations', 'form_id', 'source_ids' ),
				'title' => 'Safety and interactions', 'add' => 'Add a safety fact',
				'shows' => 'Who it suits section, after the life stages. The first one also answers "Is there anything to watch out for?" in Quick answers.',
				'help' => 'Upper limits, medicine interactions, allergies, conditions to be careful with.' ),
			'forms' => array( 'file' => 'forms.csv', 'filter' => array(),
				'fields' => array( 'form_name', 'form_type', 'is_main', 'description', 'processing_level', 'processing_note', 'smoke_point_c', 'cooked_yield', 'image' ),
				'title' => 'Forms', 'add' => 'Add a form',
				'shows' => 'Nutrition section: each form with a profile gets its own table. The main form is shown first and used for rankings and labels.',
				'help' => 'The ways the food is sold or eaten: whole, ground, flour, cooked, juice. Exactly one main form.' ),
			'measures' => array( 'file' => 'measures.csv', 'filter' => array(),
				'fields' => array( 'form_id', 'measure_name', 'quantity', 'unit', 'context', 'is_serving', 'note', 'source_ids' ),
				'title' => 'Servings and measures', 'add' => 'Add a measure',
				'shows' => 'Nutrition section: the "Per serving" column uses the measure marked Realistic serving.',
				'help' => 'A teaspoon is 2.6 g, a cup of cooked beans 177 g. Mark one realistic serving per form.' ),
			'profiles' => array( 'file' => 'profiles.csv', 'filter' => array(),
				'fields' => array( 'form_id', 'basis', 'data_status', 'dataset_code', 'note', 'source_ids', 'gi', 'gi_low', 'gi_high', 'gi_source_ids' ),
				'title' => 'Nutrient profiles', 'add' => 'Add a profile', 'nutrients' => true,
				'shows' => 'Nutrition section: the table, highlights and % of daily value. Also drives Good source of labels and rankings.',
				'help' => 'One profile per form, per 100 g. Leave a nutrient blank if the dataset does not report it (blank is not zero).' ),
			'nutrition_notes' => array( 'file' => 'facts.csv', 'filter' => array( 'fact_type' => array( 'nutrition' ) ),
				'fields' => array( 'headline', 'summary', 'form_id', 'source_ids' ),
				'title' => 'Nutrition notes', 'add' => 'Add a note',
				'shows' => 'Nutrition section, under the table.',
				'help' => 'Context the table cannot give: "A teaspoon gives too little calcium to matter".' ),
			'storage' => array( 'file' => 'prep.csv', 'filter' => array( 'type' => array( 'storage', 'spoilage', 'ripeness' ) ),
				'fields' => array( 'type', 'headline', 'instructions', 'method', 'prep_condition', 'time_min', 'time_max', 'time_unit', 'temp_c', 'form_id', 'source_ids' ),
				'title' => 'Storage, spoilage and ripeness', 'add' => 'Add a storage row',
				'shows' => 'Storage section: rows with a time show as big "2–4 years" tiles; the rest as tips. The first storage row also answers "How long does it keep?".',
				'help' => 'One row per place or condition: pantry unopened, fridge after opening, freezer.' ),
			'names' => array( 'file' => 'names.csv', 'filter' => array(),
				'fields' => array( 'name', 'language', 'country', 'region', 'name_type', 'is_preferred', 'note', 'source_ids' ),
				'title' => 'Names', 'add' => 'Add a name',
				'shows' => 'Also known as section. The preferred Swahili name also shows in the hero, under the title.',
				'help' => 'Language as a two-letter code (sw, en, luo is "luo"), country as KE, TZ, UG.' ),
			'sources' => array( 'file' => 'sources.csv', 'filter' => array(),
				'fields' => array( 'title', 'authors', 'publisher', 'url', 'doi', 'source_type', 'tier', 'year', 'accessed', 'jurisdiction', 'notes' ),
				'title' => 'Sources this food cites', 'add' => 'Add a source',
				'shows' => 'Sources section, numbered in the order the page cites them.',
				'help' => 'Sources are shared: a change here changes the source on every food that cites it. Tier 1 = official or primary research; tier 2 = reputable secondary; tier 3 = a lead only, never enough on its own.' ),
		);
	}

	/** Tabs: id => [label, food fields shown at the top, lists below]. */
	private static function tabs() {
		return array(
			'overview'  => array( 'Overview', array( 'post_title', 'post_excerpt', 'featured_image', 'category', 'dietary', 'allergens', 'collections', 'dd_scientific_name', 'dd_family', 'dd_food_kind', 'dd_origin', 'made_from', 'dd_key_points', 'post_content' ), array( 'background' ) ),
			'taste'     => array( 'Taste', array( 'dd_flavour_headline', 'dd_taste', 'dd_aroma', 'dd_texture', 'dd_look', 'dd_how_to_choose', 'dd_season' ), array() ),
			'answers'   => array( 'Quick answers', array(), array( 'faq' ) ),
			'types'     => array( 'Types', array(), array( 'varieties' ) ),
			'use'       => array( 'How to use', array( 'dd_raw_or_cooked', 'dd_raw_cooked_note', 'dd_heat_sensitivity', 'dd_heat_note' ), array( 'uses', 'cooking', 'effects' ) ),
			'quality'   => array( 'Buying &amp; quality', array(), array( 'quality' ) ),
			'research'  => array( 'Health research', array(), array( 'research' ) ),
			'care'      => array( 'Who it suits', array(), array( 'stages', 'safety' ) ),
			'nutrition' => array( 'Nutrition', array( 'dd_primary_form' ), array( 'forms', 'measures', 'profiles', 'nutrition_notes' ) ),
			'storage'   => array( 'Storage', array(), array( 'storage' ) ),
			'names'     => array( 'Names', array(), array( 'names' ) ),
			'sources'   => array( 'Sources', array(), array( 'sources' ) ),
			'search'    => array( 'Search &amp; checks', array( 'seo_title', 'seo_description', 'focus_keyword', 'dd_reviewed_by', 'dd_reviewed_on', 'dd_review_due', 'dd_wikidata_id' ), array() ),
		);
	}

	/** Food-level fields that are not post meta: their definitions and where they show. */
	private static function food_extra_defs() {
		return array(
			'post_title'     => array( 'type' => 'text', 'title' => 'Name', 'note' => 'The English name. Shows as the page heading.' ),
			'post_excerpt'   => array( 'type' => 'textarea', 'title' => 'Short definition', 'note' => 'What it is, in one or two sentences. Shows under the name in the hero, and in food cards and listings. Aim for 150–300 characters.', 'counter' => 300 ),
			'post_content'   => array( 'type' => 'textarea', 'title' => 'Introduction', 'note' => 'The opening article: what it is, where it grows, why people eat it, what this page covers. Shows in the About section. Blank line = new paragraph; same formatting as research text. You can also write it in the WordPress editor.', 'big' => true ),
			'featured_image' => array( 'type' => 'media', 'title' => 'Hero image', 'note' => 'The featured image. Shows in the hero with the leaf corners (4:3 works best).' ),
			'category'       => array( 'type' => 'category', 'title' => 'Category', 'note' => 'Shows as the first hero chip and in the breadcrumb. Required.' ),
			'dietary'        => array( 'type' => 'terms', 'tax' => 'food_dietary', 'title' => 'Dietary', 'note' => 'Hero chips, e.g. Plant-based, Gluten-free.' ),
			'allergens'      => array( 'type' => 'allergens', 'tax' => 'food_allergen', 'title' => 'Allergens', 'note' => 'Tick "No major allergens" when you have checked and there are none. Shows as a hero chip.' ),
			'collections'    => array( 'type' => 'terms', 'tax' => 'food_collection', 'title' => 'Collections', 'note' => 'Groupings across categories, e.g. Porridge flours.' ),
			'made_from'      => array( 'type' => 'picker', 'picker' => 'foods', 'title' => 'Made from', 'note' => 'For derived foods: yoghurt is made from milk.' ),
			'seo_title'      => array( 'type' => 'text', 'title' => 'Search title', 'note' => 'Up to about 52 characters; " – DailyDine" is added for you. Saved to SEOPress.', 'counter' => 52 ),
			'seo_description'=> array( 'type' => 'textarea', 'title' => 'Search description', 'note' => '70–160 characters. Saved to SEOPress.', 'counter' => 160 ),
			'focus_keyword'  => array( 'type' => 'text', 'title' => 'Focus keywords', 'note' => 'Comma-separated, e.g. cinnamon, mdalasini. Saved to SEOPress.' ),
		);
	}

	/** Where each Foods meta field shows on the page (the note under the field). */
	private static function shows_food() {
		return array(
			'dd_scientific_name'  => 'Hero, under the name, in italics.',
			'dd_family'           => 'Hero, after the scientific name.',
			'dd_food_kind'        => 'Not shown. Single food, or a ready-made composite food (hummus).',
			'dd_origin'           => 'About section.',
			'dd_key_points'       => 'What to remember section (dark band). One point per line, 3–5 points.',
			'dd_flavour_headline' => 'Heading of the Taste section. Blank = built from the aroma.',
			'dd_taste'            => 'Taste section, first tile.',
			'dd_aroma'            => 'Taste section, second tile.',
			'dd_texture'          => 'Taste section, third tile.',
			'dd_look'             => 'Taste section, fourth tile.',
			'dd_how_to_choose'    => 'Taste section, the "How to choose" line under the tiles.',
			'dd_season'           => 'Buying and quality section, as "In season". Blank if all year.',
			'dd_raw_or_cooked'    => 'How to use section: the badge next to the heading (Best raw, Must be cooked…), and the first Quick answer.',
			'dd_raw_cooked_note'  => 'Quick answers: added to the "raw or cooked?" answer.',
			'dd_heat_sensitivity' => 'How to use badge: "heat changes little / some / lowers some nutrients".',
			'dd_heat_note'        => 'How to use section, the line under the heading.',
			'dd_primary_form'     => 'Which form is the headline nutrition and rankings. Blank = the form marked Main.',
			'dd_reviewed_by'      => 'Sources section and the "Checked" line in the breadcrumb band.',
			'dd_reviewed_on'      => 'Same. Required before the food can go live.',
			'dd_review_due'       => 'Not shown; for your review schedule.',
			'dd_wikidata_id'      => 'Not shown; links the food to Wikidata for structured data.',
		);
	}

	/* ================================================================== data */

	private static function food_row( $fid ) {
		$post_id = DD_Store::map_get( 'food', $fid );
		$post    = get_post( $post_id );
		$row     = array(
			'dd_food_id'   => $fid,
			'post_title'   => $post->post_title,
			'post_excerpt' => $post->post_excerpt,
			'post_content' => $post->post_content,
			'post_status'  => $post->post_status,
		);
		foreach ( DD_Schema::post_type( 'foods' )['fields'] as $f ) {
			$row[ $f['name'] ] = (string) get_post_meta( $post_id, $f['name'], true );
		}
		$row['dd_food_id'] = $fid;
		$slugs = function ( $tax ) use ( $post_id ) {
			if ( ! taxonomy_exists( $tax ) ) {
				return '';
			}
			$t = wp_get_object_terms( $post_id, $tax, array( 'fields' => 'slugs' ) );
			return is_wp_error( $t ) ? '' : implode( '|', $t );
		};
		$cats = taxonomy_exists( 'food-category' ) ? wp_get_object_terms( $post_id, 'food-category' ) : array();
		$cat  = '';
		if ( $cats && ! is_wp_error( $cats ) ) {
			usort( $cats, function ( $a, $b ) {
				return count( get_ancestors( $b->term_id, 'food-category' ) ) - count( get_ancestors( $a->term_id, 'food-category' ) );
			} );
			$cat = $cats[0]->slug;
		}
		$row['category']    = $cat;
		$row['dietary']     = $slugs( 'food_dietary' );
		$row['collections'] = $slugs( 'food_collection' );
		$all                = $slugs( 'food_allergen' );
		$row['allergens']   = '' !== $all ? $all : ( 'yes' === get_post_meta( $post_id, '_dd_allergens_checked', true ) ? 'none' : '' );
		$row['made_from']   = (string) get_post_meta( $post_id, '_dd_made_from', true );
		$row['featured_image'] = (string) get_post_thumbnail_id( $post_id ) ?: '';
		$site               = get_bloginfo( 'name' );
		$row['seo_title']   = preg_replace( '/\s+[–-]\s+' . preg_quote( $site, '/' ) . '$/u', '', (string) get_post_meta( $post_id, '_seopress_titles_title', true ) );
		$row['seo_description'] = (string) get_post_meta( $post_id, '_seopress_titles_desc', true );
		$row['focus_keyword']   = (string) get_post_meta( $post_id, '_seopress_analysis_target_kw', true );
		return $row;
	}

	/** All rows for one food, per file, sorted. */
	private static function food_rows( $fid ) {
		$out = array();
		foreach ( DD_Schema::ccts() as $slug => $c ) {
			$names = wp_list_pluck( $c['fields'], 'name' );
			if ( ! in_array( 'food_id', $names, true ) || ! DD_Store::cct_exists( $slug ) ) {
				continue;
			}
			$rows = DD_Store::cct_all( $slug, 'food_id', $fid );
			usort( $rows, function ( $a, $b ) use ( $c ) {
				$d = (int) ( $a['sort_order'] ?? 0 ) - (int) ( $b['sort_order'] ?? 0 );
				return $d ? $d : strcmp( $a[ $c['id_col'] ], $b[ $c['id_col'] ] );
			} );
			$out[ $c['csv'] ] = $rows;
		}
		// Sources cited anywhere in this food.
		$ids = array();
		foreach ( $out as $rows ) {
			foreach ( $rows as $r ) {
				foreach ( array( 'source_ids', 'gi_source_ids' ) as $col ) {
					foreach ( DD_CSV::multi( $r[ $col ] ?? '' ) as $s ) {
						$ids[ $s ] = true;
					}
				}
				foreach ( array( 'body', 'summary' ) as $col ) {
					if ( preg_match_all( '/\[(SRC-\d{6})\]/', (string) ( $r[ $col ] ?? '' ), $m ) ) {
						foreach ( $m[1] as $s ) {
							$ids[ $s ] = true;
						}
					}
				}
			}
		}
		$src = array();
		foreach ( array_keys( $ids ) as $sid ) {
			$s = DD_Store::cct_get( 'dd_sources', 'source_id', $sid );
			if ( $s ) {
				$src[] = $s;
			}
		}
		usort( $src, function ( $a, $b ) {
			return strcmp( $a['source_id'], $b['source_id'] );
		} );
		$out['sources.csv'] = $src;
		return $out;
	}

	private static function matches( $row, $filter ) {
		foreach ( $filter as $col => $vals ) {
			if ( ! in_array( (string) ( $row[ $col ] ?? '' ), $vals, true ) ) {
				return false;
			}
		}
		return true;
	}

	/* ================================================================== rendering */

	private static function e( $s ) {
		return esc_html( (string) $s );
	}

	/** One labelled control. */
	private static function control( $name, $def, $value, $ctx ) {
		$type  = $def['type'];
		$title = $def['title'] ?? $name;
		$note  = $def['note'] ?? '';
		$req   = ! empty( $def['req'] ) && ! in_array( $name, array( 'source_ids', 'food_id' ), true );
		$id    = 'f' . wp_rand( 100000, 999999 );
		$attr  = ' data-f="' . esc_attr( $name ) . '" id="' . $id . '"';
		$wide  = in_array( $type, array( 'textarea' ), true ) || in_array( $name, array( 'source_ids', 'gi_source_ids', 'topics', 'applies_to', 'use_tags', 'made_from' ), true ) || ! empty( $def['big'] );
		$picker_for = array( 'source_ids' => 'sources', 'gi_source_ids' => 'sources', 'topics' => 'topics', 'applies_to' => 'applies', 'use_tags' => 'uses' );
		if ( isset( $picker_for[ $name ] ) ) {
			$type = 'picker';
			$def['picker'] = $picker_for[ $name ];
		}
		if ( 'form_id' === $name ) {
			$type = 'form';
		}
		$value = (string) $value;
		switch ( $type ) {
			case 'textarea':
				$rows = ! empty( $def['big'] ) ? 12 : ( in_array( $name, array( 'body', 'instructions', 'notes' ), true ) ? 6 : 3 );
				$in   = '<textarea' . $attr . ' rows="' . $rows . '"' . ( ! empty( $def['counter'] ) ? ' data-count="' . (int) $def['counter'] . '"' : '' ) . '>' . esc_textarea( $value ) . '</textarea>';
				if ( 'dd_key_points' === $name ) {
					$in = '<textarea' . $attr . ' rows="5" data-lines="1">' . esc_textarea( str_replace( "\r", '', $value ) ) . '</textarea>';
				}
				break;
			case 'select':
				$in = '<select' . $attr . '><option value="">—</option>';
				$allowed = $ctx['limit'][ $name ] ?? $def['opts'];
				foreach ( $allowed as $k ) {
					$in .= '<option value="' . esc_attr( $k ) . '"' . selected( $value, $k, false ) . '>' . self::e( $def['labels'][ $k ] ?? $k ) . '</option>';
				}
				$in .= '</select>';
				break;
			case 'switcher':
				$on = in_array( strtolower( $value ), array( 'true', 'yes', '1' ), true );
				$in = '<label class="dd-check"><input type="checkbox"' . $attr . ' data-switch="1"' . checked( $on, true, false ) . '> Yes</label>';
				break;
			case 'date':
				$in = '<input type="date"' . $attr . ' value="' . esc_attr( $value ) . '">';
				break;
			case 'number':
				$in = '<input type="text" inputmode="decimal"' . $attr . ' value="' . esc_attr( $value ) . '">';
				break;
			case 'media':
				$thumb = $value && ctype_digit( $value ) ? wp_get_attachment_image_url( (int) $value, 'thumbnail' ) : '';
				$in    = '<div class="dd-media"><input type="hidden"' . $attr . ' value="' . esc_attr( $value ) . '">'
					. '<span class="dd-media-thumb">' . ( $thumb ? '<img src="' . esc_url( $thumb ) . '" alt="">' : 'No image' ) . '</span>'
					. '<button type="button" class="button dd-media-pick">Choose image</button> <button type="button" class="button-link dd-media-clear">Remove</button></div>';
				break;
			case 'picker':
				$in = '<div class="dd-picker" data-picker="' . esc_attr( $def['picker'] ) . '"><input type="hidden"' . $attr . ' value="' . esc_attr( $value ) . '">'
					. '<span class="dd-chips"></span><input type="text" class="dd-picker-q" list="dd-list-' . esc_attr( $def['picker'] ) . '" placeholder="' . ( 'sources' === $def['picker'] ? 'Type a title, publisher or SRC ID' : 'Type to add' ) . '">'
					. ( 'sources' === $def['picker'] ? ' <button type="button" class="button-link dd-new-source">New source</button>' : '' ) . '</div>';
				break;
			case 'form':
				$in = '<select' . $attr . '><option value="">Whole food (all forms)</option>';
				foreach ( $ctx['forms'] as $fid => $fname ) {
					$in .= '<option value="' . esc_attr( $fid ) . '"' . selected( $value, $fid, false ) . '>' . self::e( $fname ) . '</option>';
				}
				$in .= '</select>';
				if ( 'dd_primary_form' === $name ) {
					$in = str_replace( 'Whole food (all forms)', 'The form marked Main', $in );
				}
				break;
			case 'category':
				$in = '<select' . $attr . '><option value="">Choose a category</option>' . self::category_options( $value ) . '</select>';
				break;
			case 'terms':
			case 'allergens':
				$have = DD_CSV::multi( $value );
				$in   = '<input type="hidden"' . $attr . ' value="' . esc_attr( $value ) . '"><div class="dd-terms" data-terms="1">';
				if ( 'allergens' === $type ) {
					$in .= '<label class="dd-check dd-check--none"><input type="checkbox" value="none"' . checked( in_array( 'none', $have, true ), true, false ) . '> No major allergens</label>';
				}
				$terms = taxonomy_exists( $def['tax'] ) ? get_terms( array( 'taxonomy' => $def['tax'], 'hide_empty' => false ) ) : array();
				foreach ( is_wp_error( $terms ) ? array() : $terms as $t ) {
					$in .= '<label class="dd-check"><input type="checkbox" value="' . esc_attr( $t->slug ) . '"' . checked( in_array( $t->slug, $have, true ), true, false ) . '> ' . self::e( $t->name ) . '</label>';
				}
				$in .= '<input type="text" class="dd-term-new" placeholder="New term, then Enter"></div>';
				break;
			default:
				$in = '<input type="text"' . $attr . ' value="' . esc_attr( $value ) . '"' . ( ! empty( $def['counter'] ) ? ' data-count="' . (int) $def['counter'] . '"' : '' ) . '>';
		}
		$shows = $ctx['shows'][ $name ] ?? '';
		return '<div class="dd-field' . ( $wide ? ' dd-field--wide' : '' ) . '"><label for="' . $id . '">' . self::e( $title ) . ( $req ? ' <span class="dd-req">required</span>' : '' ) . '</label>'
			. $in . ( $note || $shows ? '<p class="dd-note">' . self::e( $note ) . ( $shows ? ' <span class="dd-shows">Shows: ' . self::e( $shows ) . '</span>' : '' ) . '</p>' : '' ) . '</div>';
	}

	private static function category_options( $value, $parent = 0, $depth = 0 ) {
		if ( ! taxonomy_exists( 'food-category' ) ) {
			return '';
		}
		$out   = '';
		$terms = get_terms( array( 'taxonomy' => 'food-category', 'hide_empty' => false, 'parent' => $parent ) );
		foreach ( is_wp_error( $terms ) ? array() : $terms as $t ) {
			$out .= '<option value="' . esc_attr( $t->slug ) . '"' . selected( $value, $t->slug, false ) . '>' . str_repeat( '— ', $depth ) . self::e( $t->name ) . '</option>';
			$out .= self::category_options( $value, $t->term_id, $depth + 1 );
		}
		return $out;
	}

	/** One editable row card. $row = null renders the empty template for "Add". */
	private static function card( $key, $list, $row, $ctx ) {
		$file   = $list['file'];
		$defs   = self::defs( $file );
		$c      = 'sources.csv' === $file ? DD_Schema::cct( 'dd_sources' ) : DD_Schema::cct( DD_Schema::cct_for_csv( $file ) );
		$id_col = $c['id_col'];
		$is_new = null === $row;
		$row    = $row ?: array();
		$fixed  = array();
		foreach ( $list['filter'] as $col => $vals ) {
			if ( 1 === count( $vals ) ) {
				$fixed[ $col ] = $vals[0];
			}
		}
		$ctx['limit'] = array();
		foreach ( $list['filter'] as $col => $vals ) {
			if ( count( $vals ) > 1 ) {
				$ctx['limit'][ $col ] = $vals;
			}
		}
		$sum_col = isset( $defs['headline'] ) ? 'headline' : ( isset( $defs['name'] ) ? 'name' : ( isset( $defs['form_name'] ) ? 'form_name' : ( isset( $defs['measure_name'] ) ? 'measure_name' : ( isset( $defs['title'] ) ? 'title' : $id_col ) ) ) );
		if ( 'profiles.csv' === $file ) {
			$sum_col = 'form_id';
		}
		$summary = (string) ( $row[ $sum_col ] ?? '' );
		if ( 'profiles.csv' === $file ) {
			$summary = ( $ctx['forms'][ $summary ] ?? $summary ) . ' · ' . ( $defs['basis']['labels'][ $row['basis'] ?? '' ] ?? '' );
		}
		if ( 'measures.csv' === $file && $row ) {
			$summary .= ' · ' . ( $row['quantity'] ?? '' ) . ' ' . ( $row['unit'] ?? '' ) . ( 'true' === ( $row['is_serving'] ?? '' ) ? ' · realistic serving' : '' );
		}
		$tag = '';
		foreach ( array( 'fact_type', 'type', 'life_stage', 'evidence_type' ) as $tc ) {
			if ( isset( $row[ $tc ] ) && '' !== $row[ $tc ] && ! isset( $fixed[ $tc ] ) && isset( $defs[ $tc ] ) ) {
				$tag .= '<span class="dd-pill">' . self::e( $defs[ $tc ]['labels'][ $row[ $tc ] ] ?? $row[ $tc ] ) . '</span>';
			}
		}
		$hidden = '<input type="hidden" data-f="' . esc_attr( $id_col ) . '" value="' . esc_attr( $row[ $id_col ] ?? '' ) . '">';
		if ( isset( $defs['food_id'] ) ) {
			$hidden .= '<input type="hidden" data-f="food_id" value="' . esc_attr( $ctx['fid'] ) . '">';
		}
		foreach ( $fixed as $col => $v ) {
			if ( ! in_array( $col, $list['fields'], true ) ) {
				$hidden .= '<input type="hidden" data-f="' . esc_attr( $col ) . '" value="' . esc_attr( $v ) . '">';
			}
		}
		if ( isset( $defs['sort_order'] ) ) {
			$hidden .= '<input type="hidden" data-f="sort_order" data-sort="1" value="' . esc_attr( $row['sort_order'] ?? '' ) . '">';
		}
		if ( 'sources.csv' === $file && $is_new ) {
			$row['accessed'] = current_time( 'Y-m-d' );
		}
		$body = '';
		foreach ( $list['fields'] as $name ) {
			if ( ! isset( $defs[ $name ] ) ) {
				continue;
			}
			$d = $defs[ $name ];
			if ( isset( $list['labels'][ $name ] ) ) {
				$d['title'] = $list['labels'][ $name ];
			}
			if ( isset( $list['notes'][ $name ] ) ) {
				$d['note'] = $list['notes'][ $name ];
			}
			if ( 'body' === $name && ! empty( $list['big'] ) ) {
				$d['big'] = true;
			}
			$v = $row[ $name ] ?? ( $fixed[ $name ] ?? '' );
			$body .= self::control( $name, $d, $v, $ctx );
		}
		if ( ! empty( $list['nutrients'] ) ) {
			$body .= self::nutrient_grid( $row );
		}
		$label = '' !== trim( $summary ) && ' · ' !== $summary ? $summary : 'New ' . strtolower( rtrim( preg_replace( '/^Add an? /', '', $list['add'] ) ) );
		return '<details class="dd-row' . ( $is_new ? ' is-new' : '' ) . '" data-file="' . esc_attr( $file ) . '" data-key="' . esc_attr( $key ) . '"' . ( $is_new ? ' open' : '' ) . '>'
			. '<summary><span class="dd-row-title">' . self::e( $label ) . '</span>' . $tag . '<span class="dd-row-id">' . self::e( $row[ $id_col ] ?? 'new' ) . '</span>'
			. '<span class="dd-row-tools"><button type="button" class="button-link dd-up" title="Move up">↑</button><button type="button" class="button-link dd-down" title="Move down">↓</button>'
			. '<button type="button" class="button-link dd-del">Delete</button></span></summary>'
			. '<div class="dd-row-body">' . $hidden . '<div class="dd-grid">' . $body . '</div><p class="dd-row-err"></p></div>'
			. '<p class="dd-deleted-note">This row will be deleted when you save. <button type="button" class="button-link dd-undel">Keep it</button></p></details>';
	}

	private static function nutrient_grid( $row ) {
		$groups = array( 'energy' => 'Energy', 'macro' => 'Main nutrients', 'fat_detail' => 'Fats', 'mineral' => 'Minerals', 'vitamin' => 'Vitamins', 'other' => 'Other' );
		$by     = array();
		foreach ( DD_Schema::nutrients() as $n ) {
			$by[ $n['group'] ][] = $n;
		}
		$out = '<div class="dd-field dd-field--wide"><label>Per 100 g (or 100 ml)</label><div class="dd-nutgrid">';
		foreach ( $groups as $g => $label ) {
			if ( empty( $by[ $g ] ) ) {
				continue;
			}
			$out .= '<fieldset><legend>' . $label . '</legend>';
			foreach ( $by[ $g ] as $n ) {
				$out .= '<label class="dd-nut"><span>' . self::e( $n['label'] ) . '</span><input type="text" inputmode="decimal" data-f="' . esc_attr( $n['col'] ) . '" value="' . esc_attr( $row[ $n['col'] ] ?? '' ) . '"><i>' . self::e( $n['unit'] ) . '</i></label>';
			}
			$out .= '</fieldset>';
		}
		return $out . '</div><p class="dd-note">Blank means not measured; 0 means measured as zero.</p></div>';
	}

	private static function list_html( $lkey, $list, $rows, $ctx ) {
		$cards = '';
		foreach ( $rows as $i => $r ) {
			$cards .= self::card( $lkey . '-' . $i, $list, $r, $ctx );
		}
		$extra = '';
		if ( 'faq' === $lkey ) {
			$auto = DD_Blocks::auto_answers( $ctx['fid'] );
			if ( $auto ) {
				$extra = '<div class="dd-auto"><p><b>' . ( $rows ? 'Automatic answers (not shown, because you have written your own):' : 'The page now shows these ' . count( $auto ) . ' automatic answers, built from the other tabs.' ) . '</b> '
					. ( $rows ? '' : 'Add your own questions to replace them, or start from these and edit.' ) . '</p><ol>';
				foreach ( $auto as $a ) {
					$extra .= '<li><b>' . self::e( $a[0] ) . '</b> ' . self::e( $a[1] ) . '</li>';
				}
				$extra .= '</ol><button type="button" class="button dd-use-auto">Copy these into the list to edit</button></div>';
			}
		}
		return '<section class="dd-list" data-list="' . esc_attr( $lkey ) . '"><header><h3>' . self::e( $list['title'] ) . ' <span class="dd-count">' . count( $rows ) . '</span></h3>'
			. '<p class="dd-shows">Shows: ' . self::e( $list['shows'] ) . '</p><p class="dd-help">' . self::e( $list['help'] ) . '</p></header>'
			. $extra . '<div class="dd-rows">' . $cards . '</div>'
			. '<template>' . self::card( '__KEY__', $list, null, $ctx ) . '</template>'
			. '<p><button type="button" class="button dd-add">+ ' . self::e( $list['add'] ) . '</button></p></section>';
	}

	/* ================================================================== page */

	public static function page() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$fid = sanitize_text_field( wp_unslash( $_GET['food'] ?? '' ) );
		if ( ! $fid && ! empty( $_GET['post'] ) ) {
			$fid = self::ensure_id( (int) $_GET['post'] );
		}
		if ( ! $fid || ! DD_Store::map_get( 'food', $fid ) ) {
			self::index_page();
			return;
		}
		$post_id = DD_Store::map_get( 'food', $fid );
		$food    = self::food_row( $fid );
		$rows    = self::food_rows( $fid );
		$forms   = array();
		foreach ( $rows['forms.csv'] ?? array() as $f ) {
			$forms[ $f['form_id'] ] = $f['form_name'];
		}
		$ctx  = array( 'fid' => $fid, 'forms' => $forms, 'shows' => self::shows_food() );
		$miss = DD_Importer::missing_for_publish( $fid );

		$notice = get_transient( 'dd_ed_notice_' . get_current_user_id() );
		delete_transient( 'dd_ed_notice_' . get_current_user_id() );

		echo '<div class="wrap dd-ed" data-food="' . esc_attr( $fid ) . '">';
		echo '<div class="dd-top"><div><p class="dd-crumb"><a href="' . esc_url( admin_url( 'admin.php?page=dd-food-editor' ) ) . '">Food editor</a> / ' . self::e( $fid ) . '</p>';
		echo '<h1>' . self::e( $food['post_title'] ) . ' <span class="dd-status dd-status--' . esc_attr( $food['post_status'] ) . '">' . self::e( 'publish' === $food['post_status'] ? 'Published' : ucfirst( $food['post_status'] ) ) . '</span></h1></div>';
		echo '<div class="dd-top-links"><a class="button" target="_blank" href="' . esc_url( 'publish' === $food['post_status'] ? get_permalink( $post_id ) : get_preview_post_link( $post_id ) ) . '">View page</a> ';
		echo '<a class="button" href="' . esc_url( get_edit_post_link( $post_id ) ) . '">WordPress screen</a> ';
		echo '<a class="button" href="' . esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=dd_food_xlsx&food=' . rawurlencode( $fid ) ), 'dd_food_xlsx' ) ) . '">Download as Excel</a></div></div>';

		if ( $notice ) {
			echo '<div class="notice notice-success is-dismissible"><p><b>Saved.</b> ' . self::e( $notice['summary'] ) . '</p>';
			if ( $notice['warnings'] ) {
				echo '<ul class="dd-warn-list">';
				foreach ( $notice['warnings'] as $w ) {
					echo '<li>' . self::e( $w ) . '</li>';
				}
				echo '</ul>';
			}
			echo '</div>';
		}
		echo '<div class="dd-ready ' . ( $miss ? 'is-missing' : 'is-ok' ) . '">' . ( $miss ? '<b>Before it can go live, add:</b> ' . self::e( implode( ', ', $miss ) ) . '.' : '<b>Ready to publish.</b> Everything required is in place; publish it from the WordPress screen when you are happy with it.' ) . '</div>';

		// Tabs.
		$tabs  = self::tabs();
		$lists = self::lists();
		echo '<nav class="dd-tabs" role="tablist">';
		foreach ( $tabs as $tid => $t ) {
			$n = 0;
			foreach ( $t[2] as $lk ) {
				$n += count( self::rows_for( $lists[ $lk ], $rows ) );
			}
			echo '<a href="#' . esc_attr( $tid ) . '" data-tab="' . esc_attr( $tid ) . '">' . $t[0] . ( $t[2] ? ' <span class="dd-count">' . (int) $n . '</span>' : '' ) . '</a>';
		}
		echo '</nav>';

		$food_defs = array_merge( self::defs( 'foods.csv' ), self::food_extra_defs() );
		$food_defs['dd_primary_form']['type'] = 'form';
		echo '<div class="dd-food" data-file="foods.csv" data-key="food">';
		echo '<input type="hidden" data-f="dd_food_id" value="' . esc_attr( $fid ) . '"><input type="hidden" data-f="post_status" value="' . esc_attr( $food['post_status'] ) . '">';
		foreach ( $tabs as $tid => $t ) {
			echo '<div class="dd-panel" data-panel="' . esc_attr( $tid ) . '">';
			echo self::tab_intro( $tid );
			if ( 'sources' === $tid ) {
				echo self::writer_map_html( $post_id ); // phpcs:ignore
			}
			if ( $t[1] ) {
				echo '<section class="dd-list dd-list--food"><div class="dd-grid">';
				foreach ( $t[1] as $name ) {
					echo self::control( $name, $food_defs[ $name ], $food[ $name ] ?? '', $ctx ); // phpcs:ignore
				}
				echo '</div></section>';
			}
			foreach ( $t[2] as $lk ) {
				echo self::list_html( $lk, $lists[ $lk ], self::rows_for( $lists[ $lk ], $rows ), $ctx ); // phpcs:ignore
			}
			echo '</div>';
		}
		echo '</div>';

		echo '<div class="dd-bar"><div class="dd-bar-msg" aria-live="polite"></div><button type="button" class="button button-primary button-large dd-save">Save changes</button></div>';
		self::source_dialog();
		self::datalists( $fid, $rows );
		echo '</div>';
	}

	/** The writer's source numbers for one food: array( 'S1' => 'SRC-000040', … ). */
	public static function writer_map( $post_id ) {
		$m = get_post_meta( $post_id, '_dd_writer_sources', true );
		return is_array( $m ) ? $m : array();
	}

	private static function writer_map_row( $n, $sid ) {
		return '<div class="dd-smap-row"><input type="text" class="dd-smap-n" value="' . esc_attr( $n ) . '" placeholder="S1" aria-label="Writer\'s number">'
			. '<span class="dd-smap-eq">=</span><div class="dd-picker dd-picker--single" data-picker="sources"><input type="hidden" class="dd-smap-src" value="' . esc_attr( $sid ) . '">'
			. '<span class="dd-chips"></span><input type="text" class="dd-picker-q" list="dd-list-sources" placeholder="Pick from the library, or New source"> <button type="button" class="button-link dd-new-source">New source</button></div>'
			. '<button type="button" class="button-link dd-smap-del" aria-label="Remove">Remove</button></div>';
	}

	private static function writer_map_html( $post_id ) {
		$map  = self::writer_map( $post_id );
		uksort( $map, 'strnatcasecmp' );
		$rows = '';
		foreach ( $map as $n => $sid ) {
			$rows .= self::writer_map_row( $n, $sid );
		}
		return '<section class="dd-list dd-smap"><header><h3>Writer\'s source numbers <span class="dd-count">' . count( $map ) . '</span></h3>'
			. '<p class="dd-help"><b>Start here when entering a writer\'s document.</b> For each source in the writer\'s list (S1, S2…), add a row: type the number, then pick the source from the library or click <b>New source</b> to add it. After that you can type S9 in any Sources box and paste text containing [S9] straight from the document; on save they are turned into the library\'s sources and numbered citations.</p></header>'
			. '<div class="dd-smap-rows">' . $rows . '</div><template>' . self::writer_map_row( '', '' ) . '</template>'
			. '<p><button type="button" class="button dd-smap-add">+ Add a writer\'s number</button></p></section>';
	}

	/**
	 * Replace writer's numbers with library IDs: "S9" in source boxes, "[S9]" / "[S2, S5]" in texts.
	 * Returns the changed row and adds any number with no pairing to $missing.
	 */
	public static function apply_writer_map( $r, $map, &$missing ) {
		$up = array();
		foreach ( $map as $k => $v ) {
			$up[ strtoupper( $k ) ] = $v;
		}
		foreach ( array( 'source_ids', 'gi_source_ids' ) as $col ) {
			if ( ! isset( $r[ $col ] ) || '' === $r[ $col ] ) {
				continue;
			}
			$out = array();
			foreach ( preg_split( '/[|,;]+/', $r[ $col ] ) as $tok ) {
				$tok = strtoupper( trim( $tok ) );
				if ( '' === $tok ) {
					continue;
				}
				if ( preg_match( '/^S\d+$/', $tok ) ) {
					if ( isset( $up[ $tok ] ) ) {
						$out[] = $up[ $tok ];
					} else {
						$missing[] = $tok;
					}
				} else {
					$out[] = $tok;
				}
			}
			$r[ $col ] = implode( '|', array_unique( $out ) );
		}
		foreach ( array( 'post_content', 'post_excerpt', 'summary', 'body', 'limitations', 'note', 'notes', 'instructions', 'size', 'dd_origin', 'dd_raw_cooked_note', 'dd_heat_note', 'dd_taste', 'dd_aroma', 'dd_texture', 'dd_look', 'dd_how_to_choose', 'dd_season' ) as $col ) {
			if ( empty( $r[ $col ] ) || ! preg_match( '/\[\s*S\d+/i', $r[ $col ] ) ) {
				continue;
			}
			$r[ $col ] = preg_replace_callback( '/\[(\s*S\d+\s*(?:[,;|]\s*S\d+\s*)*)\]/i', function ( $m ) use ( $up, &$missing ) {
				$ids = array();
				foreach ( preg_split( '/[,;|]/', $m[1] ) as $tok ) {
					$tok = strtoupper( trim( $tok ) );
					if ( isset( $up[ $tok ] ) ) {
						$ids[] = $up[ $tok ];
					} else {
						$missing[] = $tok;
					}
				}
				return $ids ? '[' . implode( ', ', array_unique( $ids ) ) . ']' : $m[0];
			}, $r[ $col ] );
		}
		return $r;
	}

	private static function rows_for( $list, $rows ) {
		return array_values( array_filter( $rows[ $list['file'] ] ?? array(), function ( $r ) use ( $list ) {
			return self::matches( $r, $list['filter'] );
		} ) );
	}

	private static function tab_intro( $tid ) {
		$t = array(
			'overview'  => 'The hero (name, short definition, image, chips) and the About section.',
			'taste'     => 'The Taste and character section: four tiles and the "How to choose" line.',
			'answers'   => 'The Quick answers section. Write the questions people search for; until you add any, the page builds answers from the other tabs.',
			'types'     => 'The Types (Varieties) section. The section and its menu item hide when there are no types.',
			'use'       => 'The How to use section: the raw/cooked badge, use cards with photos, cooking tips and what processing changes.',
			'quality'   => 'The Buying and quality section. The season (Taste tab) shows here too.',
			'research'  => 'The Health research section. Each finding is a card with its evidence type, the full explanation, its limits and numbered sources. This is where the depth goes.',
			'care'      => 'The Who it suits section: babies, children, pregnancy, older adults, and safety facts.',
			'nutrition' => 'The Nutrition section. Values are per 100 g; the page works out the serving and % of daily value.',
			'storage'   => 'The Storage and freshness section.',
			'names'     => 'The Also known as section, and the Swahili name in the hero.',
			'sources'   => 'Enter the sources first. Pair each of the writer\'s numbers (S1, S2…) with a source below; then S-numbers work in every other tab.',
			'search'    => 'How the page appears in Google, and who checked it.',
		);
		return '<p class="dd-intro">' . self::e( $t[ $tid ] ?? '' ) . '</p>';
	}

	private static function source_dialog() {
		$defs = self::defs( 'sources.csv' );
		echo '<dialog class="dd-dialog" id="dd-source-dialog"><form method="dialog"><h2>New source</h2>';
		echo '<p class="dd-help">Copy each field from the writer\'s sources list. If the same web address is already in the library, that source is reused.</p><div class="dd-grid">';
		echo '<div class="dd-field"><label for="dd-src-ref">Writer\'s number</label><input type="text" id="dd-src-ref" data-f="writer_ref" placeholder="S9"><p class="dd-note">The number the writer used, so S9 works everywhere in this food.</p></div>';
		foreach ( array( 'title', 'publisher', 'url', 'doi', 'authors', 'year', 'source_type', 'tier', 'accessed', 'notes' ) as $n ) {
			echo self::control( $n, $defs[ $n ], 'tier' === $n ? '1' : ( 'accessed' === $n ? current_time( 'Y-m-d' ) : '' ), array( 'fid' => '', 'forms' => array(), 'shows' => array() ) ); // phpcs:ignore
		}
		echo '</div><p class="dd-row-err"></p><p><button type="button" class="button button-primary dd-source-create">Add source</button> <button type="button" class="button dd-source-cancel">Cancel</button></p></form></dialog>';
	}

	private static function datalists( $fid, $rows ) {
		$opt = function ( $v, $l ) {
			return array( 'v' => (string) $v, 'l' => (string) $l );
		};
		$sources = array();
		foreach ( DD_Store::cct_all( 'dd_sources' ) as $s ) {
			$sources[] = $opt( $s['source_id'], $s['title'] . ' · ' . $s['publisher'] . ( $s['year'] ? ' ' . $s['year'] : '' ) );
		}
		$topics = array();
		if ( taxonomy_exists( 'health_topic' ) ) {
			foreach ( get_terms( array( 'taxonomy' => 'health_topic', 'hide_empty' => false ) ) as $t ) {
				$topics[] = $opt( $t->slug, $t->name );
			}
		}
		$applies = array();
		foreach ( DD_Schema::life_stages() as $k => $l ) {
			$applies[] = $opt( $k, $l );
		}
		foreach ( array( 'liver-disease', 'kidney-disease', 'diabetes-medicines', 'blood-thinners', 'allergy' ) as $k ) {
			$applies[] = $opt( $k, ucfirst( str_replace( '-', ' ', $k ) ) );
		}
		$uses = array();
		foreach ( array( 'porridge', 'tea', 'baking', 'savoury', 'drinks', 'snacks', 'salads', 'stews', 'desserts', 'breakfast' ) as $k ) {
			$uses[] = $opt( $k, ucfirst( $k ) );
		}
		$foods = array();
		foreach ( DD_Store::map_all( 'food' ) as $sid => $m ) {
			if ( $sid !== $fid ) {
				$foods[] = $opt( $sid, get_the_title( $m->object_id ) );
			}
		}
		$data = array(
			'ajax'    => admin_url( 'admin-ajax.php' ),
			'nonce'   => wp_create_nonce( 'dd_editor' ),
			'food'    => $fid,
			'lists'   => array( 'sources' => $sources, 'topics' => $topics, 'applies' => $applies, 'uses' => $uses, 'foods' => $foods ),
			'auto'    => DD_Blocks::auto_answers( $fid ),
			'smap'    => (object) self::writer_map( DD_Store::map_get( 'food', $fid ) ),
		);
		echo '<script>window.ddEd = ' . wp_json_encode( $data ) . ';</script>';
		foreach ( $data['lists'] as $k => $items ) {
			echo '<datalist id="dd-list-' . esc_attr( $k ) . '">';
			foreach ( $items as $it ) {
				echo '<option value="' . esc_attr( $it['l'] . ' [' . $it['v'] . ']' ) . '"></option>';
			}
			echo '</datalist>';
		}
	}

	/** Food picker when no food is chosen. */
	private static function index_page() {
		echo '<div class="wrap dd-ed"><h1 class="wp-heading-inline">Food editor</h1>';
		echo '<p>Choose a food to edit everything on its page in one place. Saving checks the data the same way an import does.</p>';
		echo '<form class="dd-newfood" method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( 'dd_new_food' );
		echo '<input type="hidden" name="action" value="dd_new_food"><input type="text" name="title" placeholder="New food name, e.g. Jicama" required> <select name="category" required><option value="">Category</option>' . self::category_options( '' ) . '</select> ';
		submit_button( 'Add a food', 'secondary', 'submit', false );
		echo '</form>';
		echo '<table class="widefat striped dd-foodlist"><thead><tr><th>Food</th><th>ID</th><th>Status</th><th>Research</th><th>Ready to publish?</th><th></th></tr></thead><tbody>';
		$all = DD_Store::map_all( 'food' );
		uasort( $all, function ( $a, $b ) {
			return strcasecmp( get_the_title( $a->object_id ), get_the_title( $b->object_id ) );
		} );
		foreach ( $all as $sid => $m ) {
			if ( ! get_post( $m->object_id ) ) {
				continue;
			}
			$miss = DD_Importer::missing_for_publish( $sid );
			$res  = count( array_filter( DD_Store::cct_all( 'dd_facts', 'food_id', $sid ), function ( $f ) {
				return 'research' === $f['fact_type'];
			} ) );
			echo '<tr><td><a href="' . esc_url( self::url( $sid ) ) . '"><strong>' . self::e( get_the_title( $m->object_id ) ) . '</strong></a></td><td>' . self::e( $sid ) . '</td><td>' . self::e( get_post_status( $m->object_id ) ) . '</td><td>' . (int) $res . ' findings</td>'
				. '<td>' . ( $miss ? '<span class="dd-miss">Missing: ' . self::e( implode( ', ', $miss ) ) . '</span>' : '<span class="dd-ok">Yes</span>' ) . '</td>'
				. '<td><a class="button button-small" href="' . esc_url( self::url( $sid ) ) . '">Edit</a></td></tr>';
		}
		echo '</tbody></table></div>';
	}

	/* ================================================================== saving */

	/** Give a food post made outside the importer a stable ID. */
	private static function ensure_id( $post_id ) {
		if ( 'foods' !== get_post_type( $post_id ) ) {
			return '';
		}
		$fid = self::fid_for_post( $post_id );
		if ( ! $fid ) {
			$fid = DD_Store::next_id( 'FOOD', array_keys( DD_Store::map_all( 'food' ) ) );
			DD_Store::map_set( 'food', $fid, $post_id );
		}
		return $fid;
	}

	public static function new_food() {
		if ( ! current_user_can( self::CAP ) || ! check_admin_referer( 'dd_new_food' ) ) {
			wp_die( 'Not allowed.' );
		}
		$title = sanitize_text_field( wp_unslash( $_POST['title'] ?? '' ) );
		$cat   = sanitize_title( wp_unslash( $_POST['category'] ?? '' ) );
		$imp   = new DD_Importer( false, 'editor' );
		$rep   = $imp->run_batch( array( 'foods.csv' => array( array( '_line' => 'food', 'dd_food_id' => '', 'post_title' => $title, 'post_excerpt' => '', 'category' => $cat, 'post_status' => 'draft' ) ) ) );
		if ( $rep['errors'] ) {
			wp_die( esc_html( $rep['errors'][0]['message'] ) );
		}
		$fid = $rep['foods'][0]['food_id'] ?? '';
		wp_safe_redirect( $fid ? self::url( $fid ) : admin_url( 'admin.php?page=dd-food-editor' ) );
		exit;
	}

	public static function ajax_save() {
		check_ajax_referer( 'dd_editor', 'nonce' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'errors' => array( array( 'line' => '', 'message' => 'You are not allowed to edit foods.' ) ) ) );
		}
		$data = json_decode( wp_unslash( $_POST['payload'] ?? '' ), true );
		$fid  = sanitize_text_field( $data['food']['dd_food_id'] ?? '' );
		$post_id = DD_Store::map_get( 'food', $fid );
		if ( ! $fid || ! $post_id ) {
			wp_send_json_error( array( 'errors' => array( array( 'line' => '', 'message' => 'Unknown food.' ) ) ) );
		}
		// Writer's source numbers: check the pairing first, then use it on every row.
		$map    = array();
		$errors = array();
		foreach ( (array) ( $data['smap'] ?? array() ) as $n => $sid ) {
			$n   = strtoupper( trim( (string) $n ) );
			$sid = strtoupper( trim( (string) $sid ) );
			if ( '' === $n && '' === $sid ) {
				continue;
			}
			if ( ! preg_match( '/^S\d+$/', $n ) ) {
				$errors[] = array( 'file' => 'Sources tab', 'line' => '', 'message' => "Writer's number '$n' should look like S1, S2…" );
			} elseif ( ! $sid || ! DD_Store::cct_get( 'dd_sources', 'source_id', $sid ) ) {
				$errors[] = array( 'file' => 'Sources tab', 'line' => '', 'message' => "$n is not paired with a source yet. Pick one from the library or add it with New source." );
			} else {
				$map[ $n ] = $sid;
			}
		}
		if ( $errors ) {
			wp_send_json_error( array( 'errors' => $errors ) );
		}

		$food           = array_map( 'strval', $data['food'] );
		$food['_line']  = 'food';
		$miss           = array();
		$food           = self::apply_writer_map( $food, $map, $miss );
		if ( $miss ) {
			$errors[] = array( 'file' => 'foods.csv', 'line' => 'food', 'message' => 'Uses ' . implode( ', ', array_unique( $miss ) ) . ', not yet in the writer\'s source numbers (Sources tab).' );
		}
		$food['post_status'] = get_post_status( $post_id );
		$food['dd_key_points'] = implode( '|', array_filter( array_map( 'trim', explode( "\n", $food['dd_key_points'] ?? '' ) ) ) );
		$batch = array( 'foods.csv' => array( $food ) );
		foreach ( (array) ( $data['rows'] ?? array() ) as $file => $rows ) {
			if ( ! in_array( $file, DD_Importer::ORDER, true ) || in_array( $file, array( 'foods.csv', 'categories.csv', 'guides.csv', 'guide_sample_days.csv', 'products_links.csv', 'nutrients.csv', 'references.csv' ), true ) ) {
				continue;
			}
			foreach ( $rows as $r ) {
				$r = array_map( 'strval', $r );
				if ( 'sources.csv' !== $file ) {
					$r['food_id'] = $fid;
				}
				$miss = array();
				$r    = self::apply_writer_map( $r, $map, $miss );
				if ( $miss && 'yes' !== ( $r['delete'] ?? '' ) ) {
					$errors[] = array( 'file' => $file, 'line' => $r['_line'] ?? '', 'message' => 'Uses ' . implode( ', ', array_unique( $miss ) ) . ', not yet in the writer\'s source numbers. Add ' . ( count( array_unique( $miss ) ) > 1 ? 'them' : 'it' ) . ' on the Sources tab first.' );
				}
				// Sources cited inside the text ([SRC-000012]) count as the row's sources too.
				if ( array_key_exists( 'source_ids', $r ) && 'yes' !== ( $r['delete'] ?? '' ) ) {
					$ids = DD_CSV::multi( $r['source_ids'] );
					foreach ( array( 'summary', 'body', 'limitations', 'note', 'notes', 'instructions', 'size' ) as $col ) {
						if ( preg_match_all( '/SRC-\d{6}/', (string) ( $r[ $col ] ?? '' ), $m ) ) {
							$ids = array_merge( $ids, $m[0] );
						}
					}
					$r['source_ids'] = implode( '|', array_unique( $ids ) );
				}
				$batch[ $file ][] = $r;
			}
		}
		if ( $errors ) {
			wp_send_json_error( array( 'errors' => $errors ) );
		}
		$imp    = new DD_Importer( false, 'editor' );
		$report = $imp->run_batch( $batch );
		if ( ! $report['errors'] ) {
			update_post_meta( $post_id, '_dd_writer_sources', $map );
		}
		if ( $report['errors'] ) {
			wp_send_json_error( array( 'errors' => $report['errors'] ) );
		}
		if ( '' === ( $food['featured_image'] ?? '' ) ) {
			delete_post_thumbnail( $post_id );
		}
		$changed = 0;
		foreach ( $report['counts'] as $c ) {
			$changed += $c['created'] + $c['updated'] + $c['deleted'];
		}
		$warn = array();
		foreach ( $report['warnings'] as $w ) {
			if ( 0 !== strpos( $w['message'], 'New row given ID' ) ) {
				$warn[] = $w['message'];
			}
		}
		set_transient( 'dd_ed_notice_' . get_current_user_id(), array(
			'summary'  => $changed ? sprintf( '%d row(s) changed. The page, nutrient index and labels are up to date.', $changed ) : 'Nothing had changed.',
			'warnings' => array_values( array_unique( $warn ) ),
		), 120 );
		wp_send_json_success( array( 'changed' => $changed ) );
	}

	/** Create one source from the "New source" dialog. */
	public static function ajax_source() {
		check_ajax_referer( 'dd_editor', 'nonce' );
		if ( ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => 'Not allowed.' ) );
		}
		$in  = json_decode( wp_unslash( $_POST['source'] ?? '' ), true );
		$row = array( '_line' => 'new-source' );
		foreach ( array( 'title', 'publisher', 'url', 'year', 'source_type', 'tier', 'authors', 'doi', 'notes', 'accessed' ) as $k ) {
			$row[ $k ] = trim( (string) ( $in[ $k ] ?? '' ) );
		}
		// Same URL already in the library: reuse it.
		foreach ( DD_Store::cct_all( 'dd_sources' ) as $s ) {
			if ( '' !== $row['url'] && untrailingslashit( $s['url'] ) === untrailingslashit( $row['url'] ) ) {
				wp_send_json_success( array( 'id' => $s['source_id'], 'label' => $s['title'] . ' · ' . $s['publisher'], 'existing' => true ) );
			}
		}
		$row['source_id'] = DD_Store::next_id( 'SRC', DD_Store::cct_ids( 'dd_sources', 'source_id' ) );
		$row['accessed']  = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $row['accessed'] ) ? $row['accessed'] : current_time( 'Y-m-d' );
		$imp = new DD_Importer( false, 'editor' );
		$rep = $imp->run_batch( array( 'sources.csv' => array( $row ) ) );
		if ( $rep['errors'] ) {
			wp_send_json_error( array( 'message' => implode( ' ', wp_list_pluck( $rep['errors'], 'message' ) ) ) );
		}
		wp_send_json_success( array( 'id' => $row['source_id'], 'label' => $row['title'] . ' · ' . $row['publisher'] . ( $row['year'] ? ' ' . $row['year'] : '' ) ) );
	}

	/* ================================================================== Excel */

	/** The batch rows for one food, as the importer reads them (so the workbook imports back unchanged). */
	public static function export_rows( $fid ) {
		$food = self::food_row( $fid );
		$fd   = DD_Schema::post_type( 'foods' );
		$cols = array_merge( array( 'dd_food_id', 'post_title', 'post_excerpt', 'post_content', 'post_status', 'category', 'collections', 'allergens', 'dietary', 'made_from', 'featured_image', 'seo_title', 'seo_description', 'focus_keyword' ), array_diff( wp_list_pluck( $fd['fields'], 'name' ), array( 'dd_food_id' ) ) );
		$food['dd_key_points'] = implode( '|', array_filter( array_map( 'trim', explode( "\n", $food['dd_key_points'] ) ) ) );
		if ( $food['featured_image'] ) {
			$food['featured_image'] = basename( (string) get_attached_file( (int) $food['featured_image'] ) ) ?: $food['featured_image'];
		}
		$out  = array( 'foods.csv' => array( 'cols' => $cols, 'rows' => array( $food ) ) );
		$rows = self::food_rows( $fid );
		foreach ( DD_Importer::ORDER as $file ) {
			if ( ! isset( $rows[ $file ] ) ) {
				continue;
			}
			$slug  = DD_Schema::cct_for_csv( $file );
			$defs  = DD_Schema::cct( $slug )['fields'];
			$cols  = array_merge( wp_list_pluck( $defs, 'name' ), array( 'delete' ) );
			$clean = array();
			foreach ( $rows[ $file ] as $r ) {
				$o = array();
				foreach ( $defs as $d ) {
					$v = (string) ( $r[ $d['name'] ] ?? '' );
					if ( 'switcher' === $d['type'] && '' !== $v ) {
						$v = 'true' === $v ? 'yes' : 'no';
					}
					$o[ $d['name'] ] = $v;
				}
				$clean[] = $o;
			}
			$out[ $file ] = array( 'cols' => $cols, 'rows' => $clean );
		}
		return $out;
	}

	public static function download_xlsx() {
		if ( ! current_user_can( self::CAP ) || ! check_admin_referer( 'dd_food_xlsx' ) ) {
			wp_die( 'Not allowed.' );
		}
		$fid = sanitize_text_field( wp_unslash( $_GET['food'] ?? '' ) );
		if ( ! DD_Store::map_get( 'food', $fid ) ) {
			wp_die( 'Unknown food.' );
		}
		$path = wp_tempnam( 'dd-food.xlsx' );
		self::write_workbook( $fid, $path );
		$name = sanitize_file_name( $fid . '-' . get_the_title( DD_Store::map_get( 'food', $fid ) ) . '.xlsx' );
		nocache_headers();
		header( 'Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'Content-Length: ' . filesize( $path ) );
		readfile( $path ); // phpcs:ignore
		@unlink( $path ); // phpcs:ignore
		exit;
	}

	public static function write_workbook( $fid, $path ) {
		$data   = self::export_rows( $fid );
		$sheets = array();
		$guide  = array(
			array( 'How to use this workbook' ),
			array( 'This is everything on the ' . get_the_title( DD_Store::map_get( 'food', $fid ) ) . ' page (' . $fid . '), one sheet per table. Edit it, then upload it at DailyDine → Import; the trial run shows what will change before anything is saved.' ),
			array( 'Rows are matched by their ID column. Change a cell to update it. To add a row, leave the ID blank and fill food_id; the next ID is given at import. To delete a row, write yes in its delete column.' ),
			array( 'Several values in one cell are separated by | (source_ids: SRC-000001|SRC-000004; key points: one point|another point).' ),
			array( 'Images: write the Media Library file name (cinnamon-sticks.jpg) or its ID. Upload the images to the Media Library first.' ),
			array( 'Research text (body): blank line = new paragraph; **bold**; lines starting with "- " make a list; [SRC-000012] in the text becomes a numbered citation.' ),
			array( 'New sources go on the sources sheet with a blank source_id. Then refer to them from other sheets on the next import (or add them in the food editor, which gives the ID straight away).' ),
			array( '' ),
			array( 'Sheet', 'Column', 'What it is', 'Allowed values or format' ),
		);
		foreach ( $data as $file => $d ) {
			$defs = self::defs( $file );
			$extra = self::food_extra_defs();
			foreach ( $d['cols'] as $col ) {
				$def = $defs[ $col ] ?? ( $extra[ $col ] ?? array() );
				$allowed = '';
				if ( ! empty( $def['labels'] ) ) {
					$allowed = implode( ', ', array_map( function ( $k, $l ) {
						return "$k ($l)";
					}, array_keys( $def['labels'] ), $def['labels'] ) );
				} elseif ( ! empty( $def['type'] ) && in_array( $def['type'], array( 'number', 'date', 'switcher', 'media' ), true ) ) {
					$allowed = array( 'number' => 'number', 'date' => 'YYYY-MM-DD', 'switcher' => 'yes or no', 'media' => 'file name or ID' )[ $def['type'] ];
				} elseif ( 'delete' === $col ) {
					$allowed = 'yes to delete the row';
				}
				$guide[] = array( basename( $file, '.csv' ), $col, trim( ( $def['title'] ?? $col ) . ( ! empty( $def['req'] ) ? ' (required)' : '' ) . ( ! empty( $def['note'] ) ? ' – ' . $def['note'] : '' ) ), $allowed );
			}
		}
		$sheets['Read me'] = array( 'rows' => $guide, 'widths' => array( 16, 22, 70, 60 ), 'notes' => true );
		foreach ( $data as $file => $d ) {
			$rows = array( $d['cols'] );
			foreach ( $d['rows'] as $r ) {
				$line = array();
				foreach ( $d['cols'] as $c ) {
					$line[] = (string) ( $r[ $c ] ?? '' );
				}
				$rows[] = $line;
			}
			$widths = array_map( function ( $c ) {
				return in_array( $c, array( 'body', 'summary', 'post_excerpt', 'post_content', 'instructions', 'notes', 'note', 'limitations', 'dd_key_points', 'seo_description' ), true ) ? 60 : ( in_array( $c, array( 'headline', 'title', 'post_title', 'url', 'seo_title' ), true ) ? 40 : 16 );
			}, $d['cols'] );
			$sheets[ basename( $file, '.csv' ) ] = array( 'rows' => $rows, 'widths' => $widths );
		}
		return DD_Xlsx::write( $path, $sheets );
	}
}
DD_Editor::init();
