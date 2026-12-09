<?php
/**
 * DailyDine page blocks for the Foods single template.
 *
 * Each block prints the section markup from dailydine-food-single-preview.html, filled from the
 * current food's data, and prints nothing when the food has no rows for it. Every block is also a
 * shortcode: [dd_block name="research"].
 *
 * Citations are numbered in page order: each block registers the sources it cites as it renders,
 * and the Sources block, placed last, lists them.
 */
class DD_Blocks {

	const BLOCKS = array(
		'page-menu'     => 'Side menu and phone bar',
		'hero-tags'     => 'Hero chips',
		'local-name'    => 'Local name',
		'quick-answers' => 'Quick answers',
		'overview'      => 'About (introduction)',
		'types'         => 'Types (Varieties)',
		'taste'         => 'Taste and character',
		'how-to-use'    => 'How to use',
		'quality'       => 'Buying and quality',
		'research'      => 'Health research',
		'take-care'     => 'Who it suits',
		'nutrition'     => 'Nutrition',
		'storage'       => 'Storage and freshness',
		'names'         => 'Also known as',
		'key-points'    => 'What to remember',
		'sources'       => 'Sources',
	);

	private static $cites = array();   // source_id => number, in page order
	private static $cache = array();

	public static function init() {
		add_action( 'init', array( __CLASS__, 'register' ) );
		add_action( 'wp_enqueue_scripts', array( __CLASS__, 'front_assets' ) );
		add_action( 'enqueue_block_assets', array( __CLASS__, 'editor_style' ) );
		add_shortcode( 'dd_block', array( __CLASS__, 'shortcode' ) );
		add_filter( 'block_categories_all', function ( $cats ) {
			array_unshift( $cats, array( 'slug' => 'dailydine', 'title' => 'DailyDine' ) );
			return $cats;
		} );
	}

	public static function register() {
		wp_register_script( 'dd-blocks-editor', plugins_url( 'assets/blocks-editor.js', DD_CORE_DIR . 'dd-core.php' ),
			array( 'wp-blocks', 'wp-element', 'wp-server-side-render', 'wp-block-editor', 'wp-components' ), DD_CORE_VERSION, true );
		wp_localize_script( 'dd-blocks-editor', 'ddBlocks', array( 'blocks' => self::BLOCKS ) );
		foreach ( self::BLOCKS as $slug => $title ) {
			register_block_type( 'dd/' . $slug, array(
				'api_version'     => 2,
				'title'           => $title,
				'category'        => 'dailydine',
				'editor_script'   => 'dd-blocks-editor',
				'attributes'      => array(
					'food'    => array( 'type' => 'string', 'default' => '' ),
					'heading' => array( 'type' => 'string', 'default' => '' ),
				),
				'render_callback' => function ( $atts ) use ( $slug ) {
					return DD_Blocks::render( $slug, $atts );
				},
			) );
		}
		// A frame for your own product listing: the heading, the anchor the menu links to, and your
		// JetEngine Listing Grid inside. On the page it hides when the food has no linked products.
		register_block_type( 'dd/buy-it-here', array(
			'api_version'     => 2,
			'title'           => 'Buy it here (frame for your listing)',
			'category'        => 'dailydine',
			'editor_script'   => 'dd-blocks-editor',
			'attributes'      => array(
				'food'    => array( 'type' => 'string', 'default' => '' ),
				'heading' => array( 'type' => 'string', 'default' => '' ),
				'note'    => array( 'type' => 'string', 'default' => 'Origin shown on every pack' ),
			),
			'render_callback' => array( __CLASS__, 'render_buy_frame' ),
		) );
	}

	public static function render_buy_frame( $atts, $content = '' ) {
		$fid = self::food( $atts );
		if ( ! $fid ) {
			return '';
		}
		$editing = ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || is_admin();
		if ( ! $editing && ! self::products( $fid ) ) {
			return '';
		}
		$note = trim( (string) ( $atts['note'] ?? '' ) );
		return '<section id="buy" class="ddfl-sec ddfl-sec--tint" aria-labelledby="buy-h">'
			. '<div class="ddfl-head ddfl-head--split">' . self::head( 'Buy it here', ucfirst( self::name_in_text( $fid ) ) . ' in our shop', 'buy', $atts ) . ( '' !== $note ? '<p class="ddfl-small">' . esc_html( $note ) . '</p>' : '' ) . '</div>'
			. '<div class="ddfl-buy-list">' . $content . '</div></section>';
	}

	public static function front_assets() {
		if ( ! is_singular( 'foods' ) ) {
			return;
		}
		wp_enqueue_style( 'dd-food-blocks', plugins_url( 'assets/dd-food-blocks.css', DD_CORE_DIR . 'dd-core.php' ), array(), DD_CORE_VERSION );
		wp_enqueue_script( 'dd-food', plugins_url( 'assets/dd-food.js', DD_CORE_DIR . 'dd-core.php' ), array(), DD_CORE_VERSION, true );
	}

	public static function editor_style() {
		if ( is_admin() ) {
			wp_enqueue_style( 'dd-food-blocks', plugins_url( 'assets/dd-food-blocks.css', DD_CORE_DIR . 'dd-core.php' ), array(), DD_CORE_VERSION );
		}
	}

	public static function shortcode( $atts ) {
		$atts = shortcode_atts( array( 'name' => '', 'food' => '', 'heading' => '' ), $atts );
		return isset( self::BLOCKS[ $atts['name'] ] ) || 'products' === $atts['name'] ? self::render( $atts['name'], $atts ) : '';
	}

	/* ------------------------------------------------------------------ data */

	/** The food being shown: the attribute, else the current post, else (in the editor) the first food. */
	public static function food( $atts ) {
		if ( ! empty( $atts['food'] ) && DD_Store::map_get( 'food', $atts['food'] ) ) {
			return $atts['food'];
		}
		global $wpdb;
		$post_id = get_the_ID();
		if ( $post_id && 'foods' === get_post_type( $post_id ) ) {
			$fid = $wpdb->get_var( $wpdb->prepare( "SELECT stable_id FROM {$wpdb->prefix}dd_ids WHERE record_type = 'food' AND object_id = %d", $post_id ) );
			if ( $fid ) {
				return $fid;
			}
		}
		if ( ( defined( 'REST_REQUEST' ) && REST_REQUEST ) || is_admin() ) {
			return $wpdb->get_var( "SELECT stable_id FROM {$wpdb->prefix}dd_ids WHERE record_type = 'food' ORDER BY stable_id LIMIT 1" );
		}
		return '';
	}

	private static function rows( $slug, $fid ) {
		$k = $slug . '|' . $fid;
		if ( ! isset( self::$cache[ $k ] ) ) {
			$rows = DD_Store::cct_exists( $slug ) ? DD_Store::cct_all( $slug, 'food_id', $fid ) : array();
			usort( $rows, function ( $a, $b ) {
				return (int) ( $a['sort_order'] ?? 0 ) - (int) ( $b['sort_order'] ?? 0 );
			} );
			self::$cache[ $k ] = $rows;
		}
		return self::$cache[ $k ];
	}

	private static function facts( $fid, $types ) {
		return array_values( array_filter( self::rows( 'dd_facts', $fid ), function ( $f ) use ( $types ) {
			return in_array( $f['fact_type'], (array) $types, true );
		} ) );
	}

	private static function post_id( $fid ) {
		return DD_Store::map_get( 'food', $fid );
	}

	private static function meta( $fid, $key ) {
		return (string) get_post_meta( self::post_id( $fid ), $key, true );
	}

	/** The food's name as used inside a sentence: "red kidney beans", but "Omena" stays capitalised. */
	private static function name_in_text( $fid ) {
		$t = get_the_title( self::post_id( $fid ) );
		$t = preg_replace( '/\s*\(.*\)$/', '', $t );
		$first = strtok( $t, ' ' );
		return ( strtoupper( $first ) === $first || in_array( $first, array( 'Omena', 'Sukuma' ), true ) ) ? $t : lcfirst( $t );
	}

	private static function chevron() {
		return '<svg class="ddfl-chev" viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m6 9 6 6 6-6"/></svg>';
	}

	/** Citations for a row's sources that its texts have not already cited inline (no "[6]. [6]"). */
	private static function rest( $source_ids, ...$texts ) {
		$inline = array();
		foreach ( $texts as $t ) {
			if ( preg_match_all( '/SRC-\d{6}/', (string) $t, $m ) ) {
				$inline = array_merge( $inline, $m[0] );
			}
		}
		return self::cite( implode( '|', array_diff( DD_CSV::multi( $source_ids ), $inline ) ) );
	}

	/** Number a source the first time the page cites it; returns the citation link. */
	private static function cite( $source_ids ) {
		$out = array();
		foreach ( DD_CSV::multi( $source_ids ) as $sid ) {
			if ( ! isset( self::$cites[ $sid ] ) ) {
				self::$cites[ $sid ] = count( self::$cites ) + 1;
			}
			$n     = self::$cites[ $sid ];
			$out[] = '<a class="ddfl-cite" href="#src-' . $n . '">[' . $n . ']</a>';
		}
		return $out ? ' ' . implode( '', $out ) : '';
	}

	private static function icon( $name, $cls = '' ) {
		$p = array(
			'answers'   => 'M12 21a9 9 0 1 0-9-9c0 1.6.4 3.1 1.2 4.4L3 21l4.6-1.2A9 9 0 0 0 12 21ZM9.5 9.5a2.5 2.5 0 1 1 3.5 2.3c-.6.3-1 .9-1 1.6M12 16.5v.5',
			'types'     => 'M7 21c0-6 3-10 10-14-1 7-5 11-10 14ZM7 21c-1-3-1-6 1-9',
			'taste'     => 'M4 12c3-6 13-6 16 0M7 16c2-3 8-3 10 0M10 20h4',
			'smile'     => 'M8 14s1.5 2 4 2 4-2 4-2M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18ZM9 9h.01M15 9h.01',
			'palette'   => 'M12 3a9 9 0 1 0 0 18c1 0 2-1 2-2s-1-2 0-3 4 0 5-2a9 9 0 0 0-7-11ZM7.5 11h.01M10 7h.01M15 7.5h.01',
			'search'    => 'M11 4a7 7 0 1 0 0 14 7 7 0 0 0 0-14ZM20 20l-3.5-3.5',
			'use'       => 'M4 11h16M5 11l1.5 8h11L19 11M9 11V6a3 3 0 0 1 6 0v5',
			'quality'   => 'M11 4a7 7 0 1 0 0 14 7 7 0 0 0 0-14ZM20 20l-4-4',
			'buy'       => 'M6 8h12l-1 12H7L6 8ZM9 8V6a3 3 0 0 1 6 0v2',
			'research'  => 'M9 3h6M10 3v6l-5 9a2 2 0 0 0 1.8 3h10.4a2 2 0 0 0 1.8-3l-5-9V3',
			'care'      => 'M12 3 5 6v6c0 4 3 7.5 7 9 4-1.5 7-5 7-9V6l-7-3Z',
			'nutrition' => 'M5 20V10M10 20V4M15 20v-7M20 20v-11',
			'storage'   => 'M7 4h10M8 4v3l-2 3v10h12V10l-2-3V4',
			'names'     => 'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18ZM3 12h18M12 3c3 3.5 3 14.5 0 18M12 3c-3 3.5-3 14.5 0 18',
			'sources'   => 'M5 4h10a4 4 0 0 1 4 4v12H9a4 4 0 0 1-4-4V4ZM9 8h6M9 12h6',
			'lines'     => 'M4 6h16M4 12h16M4 18h10',
			'image'     => 'M3 6a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2v12a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2ZM9 10a1.5 1.5 0 1 0 0-.01M21 16l-5-5L5 20',
			'warn'      => 'M12 9v4M12 17v.5M10.3 3.9 2.4 18a2 2 0 0 0 1.7 3h15.8a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z',
			'check'     => 'M20 6 9 17l-5-5',
			'clock'     => 'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18ZM12 7v5l3 2',
		);
		$c = $cls ? ' class="' . esc_attr( $cls ) . '"' : '';
		return '<svg' . $c . ' aria-hidden="true" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="' . $p[ $name ] . '"></path></svg>';
	}

	private static function image( $id, $class, $placeholder ) {
		if ( $id && ctype_digit( (string) $id ) && wp_attachment_is_image( (int) $id ) ) {
			return wp_get_attachment_image( (int) $id, 'medium_large', false, array( 'class' => $class, 'loading' => 'lazy' ) );
		}
		return '<div class="ddfl-ph">' . self::icon( 'image' ) . '<span>' . esc_html( $placeholder ) . '</span></div>';
	}

	private static function head( $eyebrow, $heading, $id, $atts, $extra = '' ) {
		$h = '' !== ( $atts['heading'] ?? '' ) ? $atts['heading'] : $heading;
		return '<div class="ddfl-head"><p class="ddfl-eyebrow">' . esc_html( $eyebrow ) . '</p><h2 id="' . $id . '-h" class="ddfl-h2">' . esc_html( $h ) . '</h2>' . $extra . '</div>';
	}

	private static function stage_label( $key ) {
		$map = array(
			'infant_6_12m' => 'Babies 6-12 months', 'child_1_4' => 'Children 1-4', 'child_5_12' => 'Children 5-12', 'teen' => 'Teens',
			'adult' => 'Adults', 'pregnancy' => 'Pregnancy', 'breastfeeding' => 'Breastfeeding', 'older_60plus' => 'Over 60',
		);
		$k = str_replace( '-', '_', $key );
		return $map[ $k ] ?? ucfirst( str_replace( array( '-', '_' ), ' ', $key ) );
	}

	private static function ev_label( $key ) {
		$map = array( 'established_advice' => 'Established health advice', 'human_trials' => 'Human trials', 'observational' => 'Observational studies',
			'early_or_lab' => 'Early or lab studies', 'traditional_use' => 'Traditional use', 'regulatory' => 'Regulatory advice' );
		return $map[ $key ] ?? '';
	}

	private static function country( $code ) {
		$map = array( 'US' => 'United States', 'KE' => 'Kenya', 'EU' => 'European Union', 'GB' => 'United Kingdom', 'DE' => 'Germany',
			'LK' => 'Sri Lanka', 'IN' => 'India', 'CA' => 'Canada', 'TZ' => 'Tanzania', 'UG' => 'Uganda' );
		return $map[ strtoupper( $code ) ] ?? strtoupper( $code );
	}

	private static function lang( $code ) {
		$map = array( 'en' => 'English', 'sw' => 'Swahili', 'hi' => 'Hindi', 'fr' => 'French', 'luo' => 'Luo', 'lg' => 'Luganda',
			'ki' => 'Kikuyu', 'ar' => 'Arabic', 'so' => 'Somali', 'am' => 'Amharic' );
		return $map[ strtolower( $code ) ] ?? strtoupper( $code );
	}

	private static function fmt( $v ) {
		$v = (float) $v;
		if ( $v >= 100 ) {
			return (string) round( $v );
		}
		if ( $v >= 10 ) {
			return rtrim( rtrim( number_format( $v, 1, '.', '' ), '0' ), '.' );
		}
		if ( $v >= 1 ) {
			return rtrim( rtrim( number_format( $v, 2, '.', '' ), '0' ), '.' );
		}
		return rtrim( rtrim( number_format( $v, 3, '.', '' ), '0' ), '.' ) ?: '0';
	}

	private static function duration( $p ) {
		if ( '' === (string) $p['time_min'] ) {
			if ( '' === (string) $p['time_max'] ) {
				return '';
			}
			$n = self::fmt( $p['time_max'] ); // "Up to 10 months"
			$u = $p['time_unit'];
			return 'Up to ' . $n . ' ' . ( '1' === $n ? rtrim( $u, 's' ) : $u );
		}
		$unit = $p['time_unit'];
		$a    = self::fmt( $p['time_min'] );
		$b    = '' !== (string) $p['time_max'] ? self::fmt( $p['time_max'] ) : '';
		$short = array( 'years' => 'yrs', 'months' => 'months', 'weeks' => 'weeks', 'days' => 'days', 'hours' => 'hrs', 'minutes' => 'min' );
		$u = $short[ $unit ] ?? $unit;
		if ( '1' === $a && ! $b ) {
			$u = rtrim( $u, 's' );
		}
		return $b ? "$a-$b $u" : "$a $u";
	}

	/* ------------------------------------------------------------------ availability (for the menu) */

	public static function has( $slug, $fid ) {
		switch ( $slug ) {
			case 'quick-answers':
				return count( self::answers( $fid ) ) > 0;
			case 'overview':
				return '' !== trim( (string) get_post_field( 'post_content', self::post_id( $fid ) ) ) || (bool) self::facts( $fid, array( 'description', 'other' ) ) || '' !== self::meta( $fid, 'dd_origin' );
			case 'types':
				return (bool) self::rows( 'dd_varieties', $fid );
			case 'taste':
				return '' !== self::meta( $fid, 'dd_taste' ) || '' !== self::meta( $fid, 'dd_aroma' );
			case 'how-to-use':
				return (bool) self::facts( $fid, 'culinary_use' ) || '' !== self::meta( $fid, 'dd_raw_or_cooked' );
			case 'quality':
				return (bool) self::facts( $fid, array( 'quality', 'adulteration', 'contamination' ) ) || '' !== self::meta( $fid, 'dd_season' );
			case 'products':
				return (bool) self::products( $fid );
			case 'research':
				return (bool) self::facts( $fid, array( 'research', 'traditional_use' ) );
			case 'take-care':
				return (bool) self::rows( 'dd_life_stages', $fid ) || (bool) self::facts( $fid, 'safety' );
			case 'nutrition':
				return (bool) self::rows( 'dd_profiles', $fid );
			case 'storage':
				return (bool) array_filter( self::rows( 'dd_prep', $fid ), function ( $p ) {
					return in_array( $p['type'], array( 'storage', 'spoilage', 'ripeness' ), true );
				} );
			case 'names':
				return count( self::rows( 'dd_names', $fid ) ) > 1;
			case 'sources':
				return true;
		}
		return false;
	}

	/* ------------------------------------------------------------------ render */

	public static function render( $slug, $atts ) {
		$fid = self::food( $atts );
		if ( ! $fid ) {
			return '';
		}
		$m = 'b_' . str_replace( '-', '_', $slug );
		return method_exists( __CLASS__, $m ) ? self::$m( $fid, $atts ) : '';
	}

	private static function b_local_name( $fid, $atts ) {
		$best = '';
		foreach ( self::rows( 'dd_names', $fid ) as $n ) {
			if ( 'sw' === $n['language'] && 'true' === $n['is_preferred'] ) {
				$best = $n['name'];
				break;
			}
		}
		return $best ? '<span class="ddfl-local">' . esc_html( $best ) . '</span>' : '';
	}

	private static function b_page_menu( $fid, $atts ) {
		$name  = self::name_in_text( $fid );
		$sects = array(
			array( 'quick-answers', 'answers', 'Quick answers', count( self::answers( $fid ) ) . ' common questions', 'answers' ),
			array( 'overview', 'about', 'About', 'What it is', 'names' ),
			array( 'types', 'types', 'Types (Varieties)', count( self::rows( 'dd_varieties', $fid ) ) . ' kinds', 'types' ),
			array( 'taste', 'taste', 'Taste', 'Taste, aroma, texture', 'taste' ),
			array( 'how-to-use', 'use', 'How to use', 'Uses and cooking', 'use' ),
			array( 'quality', 'quality', 'Buying &amp; quality', 'What to look for', 'quality' ),
			array( 'products', 'buy', 'Buy it here', count( self::products( $fid ) ) . ' products', 'buy' ),
			array( 'research', 'research', 'Health research', count( self::facts( $fid, array( 'research', 'traditional_use' ) ) ) . ' ' . ( 1 === count( self::facts( $fid, array( 'research', 'traditional_use' ) ) ) ? 'finding' : 'findings' ), 'research' ),
			array( 'take-care', 'care', 'Who it suits', 'Life stages and cautions', 'care' ),
			array( 'nutrition', 'nutrition', 'Nutrition', 'Per serving', 'nutrition' ),
			array( 'storage', 'storage', 'Storage', 'Keeping it fresh', 'storage' ),
			array( 'names', 'names', 'Also known as', count( self::rows( 'dd_names', $fid ) ) . ' names', 'names' ),
			array( 'sources', 'sources', 'Sources', 'References', 'sources' ),
		);
		$items = array();
		foreach ( $sects as $s ) {
			if ( self::has( $s[0], $fid ) ) {
				$items[] = $s;
			}
		}
		if ( ! $items ) {
			return '';
		}
		$has_buy = self::has( 'products', $fid );
		$desk    = '';
		$mob     = '';
		foreach ( $items as $i => $s ) {
			$cls   = 0 === $i ? ' class="is-active"' : '';
			$desk .= '<a href="#' . $s[1] . '"' . $cls . '><span class="ddfl-menu-ico">' . self::icon( $s[4] ) . '</span><span class="ddfl-menu-txt"><b>' . $s[2] . '</b><small>' . esc_html( $s[3] ) . '</small></span></a>';
			$mob  .= '<a href="#' . $s[1] . '"' . $cls . '>' . self::icon( $s[4] ) . $s[2] . '</a>';
		}
		$buy  = $has_buy ? '<a class="ddfl-menu-buy" href="#buy">Buy ' . esc_html( $name ) . '</a>' : '';
		$mbuy = $has_buy ? '<a class="ddfl-mbar-buy" href="#buy">Buy ' . esc_html( $name ) . '</a>' : '<a class="ddfl-mbar-buy" href="#answers">Quick answers</a>';
		return '<nav class="ddfl-menu" aria-label="On this page"><p class="ddfl-menu-title">On this page</p>' . $desk . $buy . '</nav>'
			. '<div class="ddfl-mbar"><div class="ddfl-mbar-row"><details class="ddfl-mbar-menu"><summary aria-label="Sections on this page">' . self::icon( 'lines' ) . '</summary>'
			. '<nav class="ddfl-mbar-list" aria-label="On this page">' . $mob . '</nav></details>' . $mbuy . '</div></div>';
	}

	/**
	 * The Quick answers: the food's own questions (Food Facts of type "Quick answer") in their order,
	 * or, while it has none, answers built from the other data. Each: [question, answer, source_ids, more].
	 */
	private static function answers( $fid ) {
		$k = 'qa|' . $fid;
		if ( isset( self::$cache[ $k ] ) ) {
			return self::$cache[ $k ];
		}
		$own = array();
		foreach ( self::facts( $fid, 'faq' ) as $f ) {
			$own[] = array( $f['headline'], (string) $f['summary'], (string) $f['source_ids'], (string) $f['body'] );
		}
		return self::$cache[ $k ] = $own ? $own : self::auto_answers( $fid );
	}

	/** Answers built from the food's data, in a fixed order (used until the food has its own). */
	public static function auto_answers( $fid ) {
		$k = 'auto|' . $fid;
		if ( isset( self::$cache[ $k ] ) ) {
			return self::$cache[ $k ];
		}
		$name = self::name_in_text( $fid );
		$pl   = (bool) preg_match( '/[^su]s$/', $name );
		$is   = $pl ? 'Are' : 'Is';
		$does = $pl ? 'do' : 'does';
		$out  = array();
		$roc  = self::meta( $fid, 'dd_raw_or_cooked' );
		$map  = array( 'best_raw' => 'Best raw.', 'best_cooked' => 'Best cooked.', 'either' => 'Either.', 'must_cook' => 'It must be cooked.' );
		if ( isset( $map[ $roc ] ) ) {
			$a = trim( $map[ $roc ] . ' ' . self::meta( $fid, 'dd_raw_cooked_note' ) . ' ' . self::meta( $fid, 'dd_heat_note' ) );
			$out[] = array( $is . ' ' . $name . ' better raw or cooked?', $a, '' );
		}
		$safety = self::facts( $fid, 'safety' );
		if ( $safety ) {
			$out[] = array( 'Is there anything to watch out for with ' . $name . '?', $safety[0]['headline'] . '. ' . $safety[0]['summary'], $safety[0]['source_ids'] );
		}
		$stages = array();
		foreach ( self::rows( 'dd_life_stages', $fid ) as $g ) {
			$stages[ $g['life_stage'] ] = $g;
		}
		foreach ( array( 'infant_6_12m' => 'babies', 'child_1_4' => 'young children', 'pregnancy' => 'pregnancy' ) as $st => $who ) {
			if ( isset( $stages[ $st ] ) ) {
				$g    = $stages[ $st ];
				$lead = array( 'avoid' => 'No.', 'with_care' => 'With care.', 'fine' => 'Yes.' )[ $g['status'] ] ?? '';
				$q    = 'pregnancy' === $who ? $is . ' ' . $name . ' safe in pregnancy?' : $is . ' ' . $name . ' safe for ' . $who . '?';
				$out[] = array( $q, trim( $lead . ' ' . $g['headline'] . '. ' . $g['note'] ), $g['source_ids'] );
			}
		}
		foreach ( self::rows( 'dd_prep', $fid ) as $p ) {
			if ( 'storage' === $p['type'] ) {
				$d     = self::duration( $p );
				$out[] = array( 'How long ' . $does . ' ' . $name . ' keep?', $p['headline'] . '.' . ( $d ? ' It keeps ' . $d . '.' : '' ) . ( $p['instructions'] ? ' ' . $p['instructions'] : '' ), $p['source_ids'] );
				break;
			}
		}
		$research = self::facts( $fid, 'research' );
		if ( $research ) {
			$r     = $research[0];
			$out[] = array( 'What does the research say about ' . $name . '?', $r['headline'] . '. ' . ( $r['limitations'] ? $r['limitations'] : $r['summary'] ), $r['source_ids'] );
		}
		$out = array_slice( $out, 0, 6 );
		foreach ( $out as &$o ) {
			$o[1] = preg_replace( '/\.\.+/', '.', preg_replace( '/\s+/', ' ', $o[1] ) );
			$o[3] = '';
		}
		unset( $o );
		return self::$cache[ $k ] = $out;
	}

	private static function b_quick_answers( $fid, $atts ) {
		$qa = self::answers( $fid );
		if ( ! $qa ) {
			return '';
		}
		$rows = '';
		$ld   = array();
		foreach ( $qa as $q ) {
			$rows .= '<details><summary>' . esc_html( $q[0] ) . '</summary><p>' . self::inline( $q[1] ) . self::cite( $q[2] ) . '</p>' . ( '' !== trim( $q[3] ) ? self::rich( $q[3] ) : '' ) . '</details>';
			$ld[]  = array( '@type' => 'Question', 'name' => $q[0], 'acceptedAnswer' => array( '@type' => 'Answer', 'text' => trim( self::plain( $q[1] ) . ' ' . self::plain( $q[3] ) ) ) );
		}
		$schema = is_singular( 'foods' ) ? '<script type="application/ld+json">' . wp_json_encode( array( '@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $ld ), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . '</script>' : '';
		return '<section id="answers" class="ddfl-sec ddfl-sec--raised" aria-labelledby="answers-h">'
			. self::head( 'Quick answers', 'What people ask about ' . self::name_in_text( $fid ), 'answers', $atts )
			. '<div class="ddfl-qa">' . $rows . '</div>' . $schema . '</section>';
	}

	private static function b_types( $fid, $atts ) {
		$vars = self::rows( 'dd_varieties', $fid );
		if ( ! $vars ) {
			return '';
		}
		$cards = '';
		foreach ( $vars as $v ) {
			$dl = '';
			foreach ( array( 'taste' => 'Taste', 'aroma' => 'Aroma', 'texture' => 'Texture', 'look' => 'Look' ) as $k => $l ) {
				if ( '' !== (string) $v[ $k ] ) {
					$dl .= '<div><dt>' . $l . '</dt><dd>' . esc_html( $v[ $k ] ) . '</dd></div>';
				}
			}
			$care  = preg_match( '/coumarin|toxin|high in|avoid|limit/i', $v['notes'] ) && ! preg_match( '/only low|low levels/i', $v['notes'] );
			$note  = '' !== (string) $v['notes'] ? '<p class="ddfl-note ddfl-note--' . ( $care ? 'care' : 'good' ) . '">' . self::inline( $v['notes'] ) . self::rest( $v['source_ids'], $v['notes'] ) . '</p>' : '';
			$cards .= '<article class="ddfl-type"><div class="ddfl-type-top">' . self::image( $v['image'], 'ddfl-type-img', $v['name'] )
				. '<div><h3>' . esc_html( preg_replace( '/\s*\(.*\)$/', '', $v['name'] ) ) . '</h3>'
				. ( $v['scientific_name'] ? '<p class="ddfl-type-sci">' . esc_html( $v['scientific_name'] ) . '</p>' : '' ) . '</div></div>'
				. ( $dl ? '<dl class="ddfl-rows">' . $dl . '</dl>' : '' ) . $note . '</article>';
		}
		return '<section id="types" class="ddfl-sec ddfl-sec--tint" aria-labelledby="types-h">'
			. self::head( 'Types (varieties)', 'Types of ' . self::name_in_text( $fid ), 'types', $atts )
			. '<div class="ddfl-types">' . $cards . '</div></section>';
	}

	private static function b_how_to_use( $fid, $atts ) {
		$uses = self::facts( $fid, 'culinary_use' );
		$roc  = self::meta( $fid, 'dd_raw_or_cooked' );
		$cook = array_values( array_filter( self::rows( 'dd_prep', $fid ), function ( $p ) {
			return in_array( $p['type'], array( 'preparation', 'cooking', 'handling' ), true );
		} ) );
		$effects = self::rows( 'dd_effects', $fid );
		if ( ! $uses && ! $roc && ! $cook && ! $effects ) {
			return '';
		}
		$labels = array( 'best_raw' => 'Best raw', 'best_cooked' => 'Best cooked', 'either' => 'Raw or cooked', 'must_cook' => 'Must be cooked' );
		$heat   = array( 'low' => 'heat changes little', 'medium' => 'heat changes some nutrients', 'high' => 'heat lowers some nutrients' );
		$badge  = isset( $labels[ $roc ] ) ? '<p class="ddfl-roc"><i>' . self::icon( 'check' ) . '</i><span><b>' . $labels[ $roc ] . '</b>'
			. ( isset( $heat[ self::meta( $fid, 'dd_heat_sensitivity' ) ] ) ? ' · ' . $heat[ self::meta( $fid, 'dd_heat_sensitivity' ) ] : '' ) . '</span></p>' : '';
		$tag_names = array( 'porridge' => 'Porridge', 'tea' => 'Tea', 'baking' => 'Baking', 'savoury' => 'Savoury', 'drinks' => 'Drinks', 'snacks' => 'Snacks' );
		$cards = '';
		foreach ( $uses as $u ) {
			$tags  = DD_CSV::multi( $u['use_tags'] );
			$tag   = $tags ? ( $tag_names[ $tags[0] ] ?? ucfirst( $tags[0] ) ) : '';
			$cards .= '<article class="ddfl-use">' . self::image( $u['image'], 'ddfl-use-img', $u['headline'] )
				. ( $tag ? '<span class="ddfl-tag">' . esc_html( $tag ) . '</span>' : '' )
				. '<h3>' . esc_html( $u['headline'] ) . '</h3>'
				. ( $u['summary'] || $u['source_ids'] ? self::flow( $u['summary'], '', self::rest( $u['source_ids'], $u['summary'] ) ) : '' ) . '</article>';
		}
		$steps = '';
		foreach ( $cook as $p ) {
			$d      = self::duration( $p );
			$t      = '' !== (string) $p['temp_c'] ? self::fmt( $p['temp_c'] ) . ' °C' : '';
			$fig    = preg_match( '/\d/', $p['headline'] ) ? '' : trim( $d . ( $d && $t ? ' · ' : '' ) . $t );
			$steps .= '<div class="ddfl-tip"><span class="ddfl-ico">' . self::icon( 'clock' ) . '</span><div class="ddfl-tip-body">' . self::flow( $p['instructions'], '<b>' . esc_html( $p['headline'] ) . ( $fig ? ' (' . esc_html( $fig ) . ')' : '' ) . '.</b> ', self::rest( $p['source_ids'], $p['instructions'] ) ) . '</div></div>';
		}
		$eff_lbl = array( 'decreases' => 'lowers', 'increases' => 'raises', 'more_available' => 'releases more', 'harmful_raw' => 'is harmful raw', 'no_clear_change' => 'barely changes' );
		$effs    = '';
		foreach ( $effects as $e ) {
			$effs .= '<p class="ddfl-effect"><b>' . esc_html( ucfirst( str_replace( '_', ' ', $e['process'] ) ) ) . ':</b> ' . esc_html( $e['headline'] ) . ( $e['size'] ? ' (' . self::inline( $e['size'] ) . ')' : '' ) . '.'
				. ( $e['note'] ? ' ' . self::inline( $e['note'] ) : '' ) . self::rest( $e['source_ids'], $e['note'], $e['size'] ) . '</p>';
		}
		$heat_note = self::meta( $fid, 'dd_heat_note' );
		return '<section id="use" class="ddfl-sec ddfl-sec--tint" aria-labelledby="use-h">'
			. '<div class="ddfl-head ddfl-head--split">' . self::head( 'How to use', 'How to use ' . self::name_in_text( $fid ), 'use', $atts ) . $badge . '</div>'
			. ( $heat_note ? '<p class="ddfl-intro">' . self::inline( $heat_note ) . '</p>' : '' )
			. ( $cards ? '<div class="ddfl-uses">' . $cards . '</div>' : '' )
			. ( $steps ? '<h3 class="ddfl-subhead">' . self::icon( 'clock' ) . 'Preparing and cooking</h3><div class="ddfl-steps">' . $steps . '</div>' : '' )
			. ( $effs ? '<h3 class="ddfl-subhead">' . self::icon( 'lines' ) . 'What processing changes</h3><div class="ddfl-effects">' . $effs . '</div>' : '' )
			. '</section>';
	}

	private static function b_quality( $fid, $atts ) {
		$facts = self::facts( $fid, array( 'quality', 'adulteration', 'contamination' ) );
		if ( ! $facts && '' === self::meta( $fid, 'dd_season' ) ) {
			return '';
		}
		$kick  = array( 'quality' => array( 'Quality', '' ), 'adulteration' => array( 'Adulteration', '' ), 'contamination' => array( 'Contamination', ' ddfl-kicker--red' ) );
		$cards = '';
		foreach ( $facts as $f ) {
			$scope  = 'country' === $f['scope'] && $f['country'] ? '<span class="ddfl-scope">' . esc_html( self::country( $f['country'] ) ) . '</span>' : ( 'regional' === $f['scope'] && $f['country'] ? '<span class="ddfl-scope">' . esc_html( self::country( $f['country'] ) ) . '</span>' : '' );
			$k      = $kick[ $f['fact_type'] ];
			$text   = trim( $f['summary'] . ' ' . $f['limitations'] );
			$cards .= '<article class="ddfl-fact"><p class="ddfl-kicker' . $k[1] . '">' . $k[0] . ' ' . $scope . '</p>'
				. '<h3>' . esc_html( $f['headline'] ) . self::cite( $f['source_ids'] ) . '</h3>'
				. ( $text ? '<p>' . self::inline( $text ) . '</p>' : '' )
				. ( '' !== trim( (string) $f['body'] ) ? '<div class="ddfl-body">' . self::rich( $f['body'] ) . '</div>' : '' ) . '</article>';
		}
		$season = self::meta( $fid, 'dd_season' );
		return '<section id="quality" class="ddfl-sec ddfl-sec--raised" aria-labelledby="quality-h">'
			. self::head( 'Buying and quality', "Know what you're buying", 'quality', $atts )
			. ( '' !== $season ? '<div class="ddfl-tip"><span class="ddfl-ico">' . self::icon( 'clock' ) . '</span><p><b>In season:</b> ' . esc_html( $season ) . '</p></div>' : '' )
			. $cards . '</section>';
	}

	/** WooCommerce products linked through the "Food products" relation. */
	private static function products( $fid ) {
		$k = 'prod|' . $fid;
		if ( isset( self::$cache[ $k ] ) ) {
			return self::$cache[ $k ];
		}
		global $wpdb;
		$ids = array();
		$rel = DD_Importer::relation_id( 'Food products' );
		if ( $rel && function_exists( 'wc_get_product' ) ) {
			foreach ( array( $wpdb->prefix . 'jet_rel_' . $rel, $wpdb->prefix . 'jet_rel_default' ) as $t ) {
				if ( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $t ) ) ) {
					$ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare(
						"SELECT child_object_id FROM `$t` WHERE rel_id = %s AND parent_object_id = %d", $rel, self::post_id( $fid ) ) ) );
					if ( $ids ) {
						break;
					}
				}
			}
		}
		$ids = array_values( array_filter( $ids, function ( $id ) {
			return 'publish' === get_post_status( $id );
		} ) );
		return self::$cache[ $k ] = array_slice( $ids, 0, 8 );
	}

	/** Not a block any more: "Buy it here" is a JetEngine listing of the Food products relation. Kept for the shortcode. */
	private static function b_products( $fid, $atts ) {
		$ids = self::products( $fid );
		if ( ! $ids ) {
			return '';
		}
		$cards = '';
		foreach ( $ids as $id ) {
			$p = wc_get_product( $id );
			if ( ! $p ) {
				continue;
			}
			$brand = '';
			foreach ( array( 'product_brand', 'pa_brand', 'brand' ) as $tax ) {
				if ( taxonomy_exists( $tax ) ) {
					$t = wp_get_post_terms( $id, $tax, array( 'fields' => 'names' ) );
					if ( $t && ! is_wp_error( $t ) ) {
						$brand = $t[0];
						break;
					}
				}
			}
			$img    = $p->get_image_id() ? wp_get_attachment_image( $p->get_image_id(), 'woocommerce_thumbnail', false, array( 'loading' => 'lazy' ) ) : '<div class="ddfl-ph">' . self::icon( 'image' ) . '<span>Pack photo</span></div>';
			$add    = $p->is_purchasable() && $p->is_in_stock() ? '<a class="ddfl-add" href="' . esc_url( $p->is_type( 'simple' ) ? $p->add_to_cart_url() : $p->get_permalink() ) . '">' . ( $p->is_type( 'simple' ) ? 'Add' : 'Choose' ) . '</a>' : '<a class="ddfl-add" href="' . esc_url( $p->get_permalink() ) . '">View</a>';
			$cards .= '<article class="ddfl-prod"><a class="ddfl-prod-media" href="' . esc_url( $p->get_permalink() ) . '">' . $img . '</a>'
				. ( $brand ? '<p class="ddfl-prod-brand">' . esc_html( $brand ) . '</p>' : '' )
				. '<h3><a href="' . esc_url( $p->get_permalink() ) . '">' . esc_html( $p->get_name() ) . '</a></h3>'
				. '<div class="ddfl-prod-foot"><span class="ddfl-price">' . wp_kses_post( $p->get_price_html() ) . '</span>' . $add . '</div></article>';
		}
		return '<section id="buy" class="ddfl-sec ddfl-sec--tint" aria-labelledby="buy-h">'
			. '<div class="ddfl-head ddfl-head--split">' . self::head( 'Buy it here', ucfirst( self::name_in_text( $fid ) ) . ' in our shop', 'buy', $atts ) . '<p class="ddfl-small">Origin shown on every pack</p></div>'
			. '<div class="ddfl-prods">' . $cards . '</div></section>';
	}

	private static function b_research( $fid, $atts ) {
		$facts = self::facts( $fid, array( 'research', 'traditional_use' ) );
		if ( ! $facts ) {
			return '';
		}
		$cards = '';
		foreach ( $facts as $f ) {
			$topics = '';
			foreach ( DD_CSV::multi( $f['topics'] ) as $t ) {
				$term    = get_term_by( 'slug', $t, 'health_topic' );
				$topics .= '<span class="ddfl-topic">' . esc_html( $term ? $term->name : ucfirst( str_replace( '-', ' ', $t ) ) ) . '</span>';
			}
			$evk    = '' !== (string) $f['evidence_type'] ? $f['evidence_type'] : ( 'traditional_use' === $f['fact_type'] ? 'traditional_use' : '' );
			$weak   = in_array( $evk, array( 'early_or_lab', 'traditional_use' ), true ) ? ' ddfl-ev--weak' : '';
			$ev     = self::ev_label( $evk );
			$cards .= '<article class="ddfl-finding"><div class="ddfl-chips">' . ( $ev ? '<span class="ddfl-ev' . $weak . '">' . esc_html( $ev ) . '</span>' : '' ) . $topics . '</div>'
				. '<h3>' . esc_html( $f['headline'] ) . self::cite( $f['source_ids'] ) . '</h3>'
				. ( $f['summary'] ? '<p class="ddfl-finding-lead">' . self::inline( $f['summary'] ) . '</p>' : '' )
				. self::finding_body( (string) $f['body'], $f['summary'] ? 1 : 2 )
				. ( $f['limitations'] ? '<div class="ddfl-limits">' . self::icon( 'warn' ) . '<p><b>Limits:</b> ' . self::inline( $f['limitations'] ) . '</p></div>' : '' )
				. '</article>';
		}
		return '<section id="research" class="ddfl-sec ddfl-sec--sage" aria-labelledby="research-h">'
			. self::head( 'Health research', 'Behind the Benefits', 'research', $atts, '<p class="ddfl-intro">How strong the research is, and where it falls short.</p>' )
			. $cards . '<p class="ddfl-evkey">Evidence types, strongest first: established health advice · human trials · observational studies · early or lab studies · traditional use.</p></section>';
	}

	/** A finding's explanation: the opening shown, the rest behind "Read more" (the summary counts as the first paragraph). */
	private static function finding_body( $body, $show ) {
		if ( '' === trim( $body ) ) {
			return '';
		}
		list( $lead, $more ) = self::split_paras( self::rich( $body ), $show );
		return '<div class="ddfl-body">' . $lead . '</div>' . self::read_more( '' !== $more ? '<div class="ddfl-body">' . $more . '</div>' : '' );
	}

	private static function b_take_care( $fid, $atts ) {
		$guid   = self::rows( 'dd_life_stages', $fid );
		$safety = self::facts( $fid, 'safety' );
		if ( ! $guid && ! $safety ) {
			return '';
		}
		$by = array();
		foreach ( $guid as $g ) {
			$by[ $g['life_stage'] ] = $g;
		}
		$status = array( 'with_care' => array( 'care', 'With care' ), 'avoid' => array( 'avoid', 'Avoid' ), 'fine' => array( 'fine', 'Fine' ) );
		$li     = '';
		foreach ( array_keys( DD_Schema::life_stages() ) as $st ) {
			$s   = isset( $by[ $st ] ) ? $status[ $by[ $st ]['status'] ] : null;
			$li .= '<li' . ( $s ? ' class="is-' . $s[0] . '"' : '' ) . '><span class="ddfl-dot"></span><b>' . esc_html( self::stage_label( $st ) ) . '</b><small>' . ( $s ? $s[1] : 'No specific advice' ) . '</small></li>';
		}
		$cards = '';
		foreach ( $guid as $g ) {
			$s      = $status[ $g['status'] ];
			$cards .= '<article class="ddfl-fact' . ( 'fine' !== $g['status'] ? ' ddfl-fact--lead' : '' ) . '"><div class="ddfl-chips"><span class="ddfl-aud">' . esc_html( self::stage_label( $g['life_stage'] ) ) . '</span><span class="ddfl-evlbl">' . $s[1] . '</span></div>'
				. '<h3>' . esc_html( $g['headline'] ) . ( $g['note'] ? '' : self::cite( $g['source_ids'] ) ) . '</h3>' . ( $g['note'] ? self::flow( $g['note'], '', self::rest( $g['source_ids'], $g['note'] ) ) : '' ) . '</article>';
		}
		foreach ( $safety as $f ) {
			$aud = '';
			foreach ( DD_CSV::multi( $f['applies_to'] ) as $a ) {
				$aud .= '<span class="ddfl-aud">' . esc_html( self::stage_label( $a ) ) . '</span>';
			}
			$ev     = self::ev_label( $f['evidence_type'] );
			$cards .= '<article class="ddfl-fact"><div class="ddfl-chips">' . $aud . ( $ev ? '<span class="ddfl-evlbl">' . esc_html( $ev ) . '</span>' : '' ) . '</div>'
				. '<h3>' . esc_html( $f['headline'] ) . self::cite( $f['source_ids'] ) . '</h3>'
				. ( $f['summary'] ? self::flow( $f['summary'] ) : '' )
				. ( '' !== trim( (string) $f['body'] ) ? '<div class="ddfl-body">' . self::rich( $f['body'] ) . '</div>' : '' )
				. ( $f['limitations'] ? '<p class="ddfl-small">' . self::inline( $f['limitations'] ) . '</p>' : '' ) . '</article>';
		}
		return '<section id="care" class="ddfl-sec ddfl-sec--care" aria-labelledby="care-h">'
			. self::head( 'Who it suits', 'Who ' . self::name_in_text( $fid ) . ' suits', 'care', $atts )
			. '<ul class="ddfl-stages" aria-label="Advice by life stage">' . $li . '</ul>'
			. '<p class="ddfl-small">"No specific advice" means we found none for that group; it is not a promise the food suits them.</p>'
			. ( $cards ? '<div class="ddfl-cards">' . $cards . '</div>' : '' ) . '</section>';
	}

	private static function b_nutrition( $fid, $atts ) {
		$profiles = self::rows( 'dd_profiles', $fid );
		if ( ! $profiles ) {
			return '';
		}
		global $wpdb;
		$main  = DD_Index::main_form( $fid );
		$forms = array();
		foreach ( self::rows( 'dd_forms', $fid ) as $f ) {
			$forms[ $f['form_id'] ] = $f['form_name'];
		}
		usort( $profiles, function ( $a, $b ) use ( $main ) {
			return ( $b['form_id'] === $main ) - ( $a['form_id'] === $main );
		} );
		$order = array( 'energy_kcal', 'protein_g', 'fat_g', 'sat_fat_g', 'carbs_g', 'sugars_g', 'fibre_g', 'sodium_mg', 'potassium_mg', 'calcium_mg', 'iron_mg',
			'magnesium_mg', 'zinc_mg', 'vit_a_ug_rae', 'vit_c_mg', 'vit_k_ug' );
		$labels = array();
		foreach ( DD_Schema::nutrients() as $n ) {
			$labels[ $n['col'] ] = array( $n['label'], $n['unit'] );
		}
		$out   = '';
		$intro = '';
		$highs = '';
		foreach ( $profiles as $i => $p ) {
			$idx = array();
			foreach ( $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}dd_nutrient_index WHERE profile_id = %s", $p['profile_id'] ), ARRAY_A ) as $r ) {
				$idx[ $r['nutrient_key'] ] = $r;
			}
			if ( ! $idx ) {
				continue;
			}
			$any     = reset( $idx );
			$sg      = $any['serving_g'];
			$sdesc   = $any['serving_desc'];
			$fname   = $forms[ $p['form_id'] ] ?? '';
			$head_s  = $sg ? 'Per ' . esc_html( $sdesc ) : 'Per serving';
			$row     = function ( $k ) use ( $idx, $labels ) {
				$r   = $idx[ $k ];
				$u   = $labels[ $k ][1];
				$pct = null === $r['pct_nrv_serving'] ? '' : ( (float) $r['pct_nrv_serving'] >= 0.5 ? round( $r['pct_nrv_serving'] ) . '%' : ( (float) $r['pct_nrv_serving'] > 0 ? '<1%' : '0%' ) );
				$cells = '<td>' . self::fmt( $r['per_100'] ) . ' ' . esc_html( $u ) . '</td>';
				if ( null !== $r['serving_g'] ) {
					$cells .= '<td>' . ( null === $r['per_serving'] ? '' : self::fmt( $r['per_serving'] ) . ' ' . esc_html( $u ) ) . '</td><td>' . $pct . '</td>';
				}
				return '<tr><th scope="row">' . esc_html( $labels[ $k ][0] ) . '</th>' . $cells . '</tr>';
			};
			$first = '';
			$rest  = '';
			foreach ( $order as $k ) {
				if ( isset( $idx[ $k ] ) ) {
					$first .= $row( $k );
				}
			}
			foreach ( array_keys( $labels ) as $k ) {
				if ( isset( $idx[ $k ] ) && ! in_array( $k, $order, true ) ) {
					$rest .= $row( $k );
				}
			}
			$thead = '<thead><tr><th scope="col">' . esc_html( $fname ) . '</th><th scope="col">Per 100 ' . ( 'per_100ml' === $p['basis'] ? 'ml' : 'g' ) . '</th>'
				. ( $sg ? '<th scope="col">' . $head_s . '</th><th scope="col">% of reference</th>' : '' ) . '</tr></thead>';
			$nrest = 0;
			foreach ( array_keys( $labels ) as $k ) {
				if ( isset( $idx[ $k ] ) && ! in_array( $k, $order, true ) ) {
					$nrest++;
				}
			}
			$table = '<div class="ddfl-tablewrap"><table class="ddfl-table">' . $thead . '<tbody>' . $first . '</tbody></table></div>'
				. ( $rest ? '<details class="ddfl-more"><summary>Show ' . $nrest . ' more ' . ( 1 === $nrest ? 'nutrient' : 'nutrients' ) . self::chevron() . '</summary><div class="ddfl-tablewrap"><table class="ddfl-table">' . $thead . '<tbody>' . $rest . '</tbody></table></div></details>' : '' );
			$srcs  = self::cite( $p['source_ids'] );
			if ( 0 === $i ) {
				// highlights: energy, protein, fibre and the nutrient with the highest % of reference per serving
				$hi = '';
				foreach ( array( 'energy_kcal' => 'Energy', 'protein_g' => 'Protein', 'fibre_g' => 'Dietary fibre' ) as $k => $l ) {
					if ( isset( $idx[ $k ] ) && null !== $idx[ $k ]['per_serving'] ) {
						$hi .= '<div class="ddfl-high"><b>' . self::fmt( $idx[ $k ]['per_serving'] ) . ' ' . esc_html( $labels[ $k ][1] ) . '</b><span>' . $l . '</span></div>';
					}
				}
				$top = null;
				foreach ( $idx as $k => $r ) {
					if ( null !== $r['pct_nrv_serving'] && 'protein_g' !== $k && ( ! $top || $r['pct_nrv_serving'] > $top['pct_nrv_serving'] ) ) {
						$top = $r;
					}
				}
				if ( $top && $top['pct_nrv_serving'] >= 5 ) {
					$hi .= '<div class="ddfl-high ddfl-high--top"><b>' . round( $top['pct_nrv_serving'] ) . '%</b><span>' . esc_html( $labels[ $top['nutrient_key'] ][0] ) . ', of reference</span></div>';
				}
				$highs = $hi ? '<div class="ddfl-highs">' . $hi . '</div>' : '';
				$intro = $sg ? '<p class="ddfl-intro">Values for ' . esc_html( strtolower( $fname ) ) . ', per 100 ' . ( 'per_100ml' === $p['basis'] ? 'ml' : 'g' ) . ' and per ' . esc_html( $sdesc ) . '.</p>' : '';
				$out  .= $highs . $table . '<p class="ddfl-small">Values: ' . esc_html( $p['dataset_code'] ) . $srcs . '. % of reference: Codex nutrient reference values for labelling, per serving.</p>';
			} else {
				$out .= '<details class="ddfl-more"><summary>' . esc_html( $fname ) . self::chevron() . '</summary>' . $table . '<p class="ddfl-small">Values: ' . esc_html( $p['dataset_code'] ) . $srcs . '.</p></details>';
			}
		}
		if ( '' === $out ) {
			return '';
		}
		$notes = '';
		foreach ( self::facts( $fid, 'nutrition' ) as $f ) {
			$notes .= '<div class="ddfl-tip"><span class="ddfl-ico">' . self::icon( 'check' ) . '</span><div class="ddfl-tip-body">' . self::flow( $f['summary'], '<b>' . esc_html( $f['headline'] ) . '.</b> ', self::rest( $f['source_ids'], $f['summary'] ) ) . '</div></div>';
		}
		return '<section id="nutrition" class="ddfl-sec ddfl-sec--raised" aria-labelledby="nutrition-h">'
			. self::head( 'Nutrition', "What's in " . self::name_in_text( $fid ), 'nutrition', $atts, $intro ) . $out . $notes . '</section>';
	}

	private static function b_storage( $fid, $atts ) {
		$rows = array_values( array_filter( self::rows( 'dd_prep', $fid ), function ( $p ) {
			return in_array( $p['type'], array( 'storage', 'spoilage', 'ripeness' ), true );
		} ) );
		if ( ! $rows ) {
			return '';
		}
		$keeps = '';
		$tips  = '';
		foreach ( $rows as $p ) {
			$d = self::duration( $p );
			if ( 'storage' === $p['type'] && $d ) {
				$keeps .= '<div class="ddfl-keep"><b>' . esc_html( $d ) . '</b><p class="ddfl-keep-h">' . esc_html( $p['headline'] ) . '</p>'
					. ( $p['instructions'] ? '<div class="ddfl-keep-how">' . self::flow( $p['instructions'], '', self::rest( $p['source_ids'], $p['instructions'] ) ) . '</div>' : '<p class="ddfl-keep-how">' . self::cite( $p['source_ids'] ) . '</p>' )
					. '</div>';
			} else {
				$lead  = array( 'spoilage' => 'Has it gone off?', 'ripeness' => 'Ripeness:', 'storage' => 'Storing:' )[ $p['type'] ];
				$tips .= '<div class="ddfl-tip"><span class="ddfl-ico">' . self::icon( 'spoilage' === $p['type'] ? 'taste' : 'storage' ) . '</span><div class="ddfl-tip-body">' . self::flow( $p['instructions'], '<b>' . $lead . '</b> ' . esc_html( $p['headline'] ) . '. ', self::rest( $p['source_ids'], $p['instructions'] ) ) . '</div></div>';
			}
		}
		return '<section id="storage" class="ddfl-sec ddfl-sec--tint" aria-labelledby="storage-h">'
			. self::head( 'Storage and freshness', 'Keeping ' . self::name_in_text( $fid ) . ' fresh', 'storage', $atts )
			. ( $keeps ? '<div class="ddfl-keeps">' . $keeps . '</div>' : '' ) . $tips . '</section>';
	}

	private static function b_names( $fid, $atts ) {
		$names = self::rows( 'dd_names', $fid );
		if ( count( $names ) < 2 ) {
			return '';
		}
		usort( $names, function ( $a, $b ) {
			return ( 'sw' === $b['language'] ) - ( 'sw' === $a['language'] );
		} );
		$li = '';
		foreach ( $names as $n ) {
			$where = self::lang( $n['language'] ) . ( $n['country'] ? ' · ' . self::country( $n['country'] ) : '' );
			$li   .= '<li><b>' . esc_html( $n['name'] ) . '</b><span>' . esc_html( $where ) . '</span></li>';
		}
		return '<section id="names" class="ddfl-sec ddfl-sec--raised" aria-labelledby="names-h">'
			. self::head( 'Also known as', 'Other names for ' . self::name_in_text( $fid ), 'names', $atts )
			. '<ul class="ddfl-names">' . $li . '</ul></section>';
	}

	private static function b_key_points( $fid, $atts ) {
		$pts = array_filter( array_map( 'trim', explode( "\n", self::meta( $fid, 'dd_key_points' ) ) ) );
		if ( ! $pts ) {
			return '';
		}
		$li = '';
		foreach ( $pts as $p ) {
			$li .= '<li>' . esc_html( $p ) . '</li>';
		}
		$n = count( $pts );
		$w = array( 1 => 'One thing', 2 => 'Two things', 3 => 'Three things', 4 => 'Four things', 5 => 'Five things' )[ $n ] ?? $n . ' things';
		return '<section id="remember" class="ddfl-sec ddfl-sec--dark" aria-labelledby="remember-h">'
			. self::head( 'What to remember', $w . ' to take away', 'remember', $atts ) . '<ol class="ddfl-points">' . $li . '</ol></section>';
	}

	/* ------------------------------------------------------------------ text formatting */

	/** Escape a line and apply **bold**, *italic* and [SRC-000012] citations. */
	private static function inline( $s ) {
		return self::md( esc_html( (string) $s ) );
	}

	/** Markdown-style marks in introduction HTML saved by the WordPress editor: only text between tags is touched. */
	private static function md_html( $html ) {
		$parts = preg_split( '/(<[^>]+>)/', (string) $html, -1, PREG_SPLIT_DELIM_CAPTURE );
		foreach ( $parts as $i => $part ) {
			if ( '' !== $part && '<' !== $part[0] ) {
				$parts[ $i ] = self::md( $part );
			}
		}
		return implode( '', $parts );
	}

	/** Split HTML after its Nth paragraph: array( lead, rest ). Rest is '' when there is nothing after it. */
	private static function split_paras( $html, $n ) {
		$html = trim( (string) $html );
		$pos  = 0;
		for ( $i = 0; $i < $n; $i++ ) {
			$at = stripos( $html, '</p>', $pos );
			if ( false === $at ) {
				return array( $html, '' );
			}
			$pos = $at + 4;
		}
		$rest = trim( substr( $html, $pos ) );
		return '' === trim( wp_strip_all_tags( $rest ) ) && false === stripos( $rest, '<img' ) ? array( $html, '' ) : array( substr( $html, 0, $pos ), $rest );
	}

	/** A "Read more" toggle around content that is in the page (and seen by search engines) but folded away. */
	private static function read_more( $html ) {
		return '' === $html ? '' : '<details class="ddfl-readmore"><summary><span class="ddfl-rm-more">Read more</span><span class="ddfl-rm-less">Show less</span>' . self::chevron() . '</summary><div class="ddfl-readmore-body">' . $html . '</div></details>';
	}

	/** **bold**, *italic*, [[links]], [text](url) and [SRC-…] citations on text that is already HTML-escaped. */
	private static function md( $s ) {
		$s = preg_replace( '/\*\*(.+?)\*\*/s', '<b>$1</b>', $s );
		$s = preg_replace( '/(?<![*\w])\*(?![\s*])([^*\n]+?)(?<!\s)\*(?![*\w])/', '<em>$1</em>', $s ); // *Adansonia digitata*
		// [[Hummus]], [[product:Chai masala 100 g|buy it here]], [[category:Spice blends]], [[Hummus#nutrition]]
		$s = preg_replace_callback( '/\[\[([^\]|]+?)(?:\|([^\]]+))?\]\]/', function ( $m ) {
			$target = self::link_target( html_entity_decode( $m[1], ENT_QUOTES ) );
			$text   = isset( $m[2] ) && '' !== trim( $m[2] ) ? trim( $m[2] ) : preg_replace( '/^(food|product|recipe|guide|category|page):\s*|#.*$/i', '', trim( $m[1] ) );
			if ( preg_match( '/^(FOOD|GUIDE)-\d{6}$/', $text, $idm ) ) {
				$pid  = DD_Store::map_get( strtolower( $idm[1] ), $text );
				$text = $pid ? esc_html( get_the_title( $pid ) ) : $text;
			}
			return $target ? '<a class="ddfl-link" href="' . esc_url( $target ) . '">' . $text . '</a>' : $text;
		}, $s );
		// [link text](https://… or /path) for any other page.
		$s = preg_replace_callback( '/\[([^\]]+)\]\(((?:https?:\/\/|\/)[^\s)]+)\)/', function ( $m ) {
			$url  = html_entity_decode( $m[2], ENT_QUOTES );
			$ext  = 0 === strpos( $url, 'http' ) && false === strpos( $url, wp_parse_url( home_url(), PHP_URL_HOST ) );
			return '<a class="ddfl-link" href="' . esc_url( 0 === strpos( $url, '/' ) ? home_url( $url ) : $url ) . '"' . ( $ext ? ' target="_blank" rel="noopener"' : '' ) . '>' . $m[1] . '</a>';
		}, $s );
		return preg_replace_callback( '/\s*\[((?:SRC-\d{6})(?:\s*[|,]\s*SRC-\d{6})*)\]/', function ( $m ) {
			return self::cite( str_replace( ',', '|', $m[1] ) );
		}, $s );
	}

	/**
	 * The URL for a [[…]] link, or '' when the target does not exist or is not published yet (the text then
	 * shows without a link, and becomes a link by itself once the target is published).
	 * Accepts a name or slug, a stable ID (FOOD-000012), an optional type prefix and an optional #section.
	 */
	public static function link_target( $raw ) {
		$raw  = trim( $raw );
		$hash = '';
		if ( false !== strpos( $raw, '#' ) ) {
			list( $raw, $hash ) = array_map( 'trim', explode( '#', $raw, 2 ) );
			$hash = '#' . sanitize_title( $hash );
		}
		$type = 'food';
		if ( preg_match( '/^(food|product|recipe|guide|category|page):\s*(.+)$/i', $raw, $m ) ) {
			$type = strtolower( $m[1] );
			$raw  = trim( $m[2] );
		}
		$k = 'link|' . $type . '|' . strtolower( $raw );
		if ( ! isset( self::$cache[ $k ] ) ) {
			$url = '';
			if ( 'category' === $type ) {
				foreach ( array( 'food-category', 'product_cat' ) as $tax ) {
					if ( ! taxonomy_exists( $tax ) || ! is_taxonomy_viewable( $tax ) ) {
						continue; // skip category archives that are not public, so no dead links
					}
					$t = get_term_by( 'slug', sanitize_title( $raw ), $tax ) ?: get_term_by( 'name', $raw, $tax );
					if ( $t ) {
						$l   = get_term_link( $t );
						$url = is_wp_error( $l ) ? '' : $l;
						break;
					}
				}
			} else {
				$pt  = array( 'food' => 'foods', 'product' => 'product', 'recipe' => 'recipes', 'guide' => 'guides', 'page' => 'page' )[ $type ];
				$pid = 0;
				if ( preg_match( '/^[A-Z]+-\d{6}$/', $raw ) ) {
					$map = array( 'FOOD' => 'food', 'GUIDE' => 'guide' );
					$pre = strtok( $raw, '-' );
					$pid = isset( $map[ $pre ] ) ? DD_Store::map_get( $map[ $pre ], $raw ) : 0;
				}
				if ( ! $pid && post_type_exists( $pt ) ) {
					$p = get_page_by_path( sanitize_title( $raw ), OBJECT, $pt );
					if ( ! $p ) {
						$q = get_posts( array( 'post_type' => $pt, 'title' => $raw, 'post_status' => 'any', 'numberposts' => 1, 'fields' => 'ids' ) );
						$p = $q ? get_post( $q[0] ) : null;
					}
					$pid = $p ? $p->ID : 0;
				}
				if ( $pid && 'publish' === get_post_status( $pid ) ) {
					$url = get_permalink( $pid );
				}
			}
			self::$cache[ $k ] = $url;
		}
		return self::$cache[ $k ] ? self::$cache[ $k ] . $hash : '';
	}

	/**
	 * A field that may hold "- " lists, blank-line paragraphs or "## " subheadings. A single line stays one
	 * paragraph. $lead (safe HTML) opens the first paragraph; $tail (safe HTML, e.g. citations) closes the last block.
	 */
	private static function flow( $s, $lead = '', $tail = '' ) {
		$s = str_replace( "\r", '', trim( (string) $s ) );
		if ( ! preg_match( '/(?:^|\n)\s*(?:[-•*]\s|#{2,3}\s)|\n\s*\n/u', $s ) ) {
			return '<p>' . $lead . self::inline( $s ) . $tail . '</p>';
		}
		$html = self::rich( $s );
		if ( '' !== $lead ) {
			$html = 0 === strpos( $html, '<p>' ) ? '<p>' . $lead . substr( $html, 3 ) : '<p>' . $lead . '</p>' . $html;
		}
		if ( '' !== $tail ) {
			if ( '</p>' === substr( $html, -4 ) ) {
				$html = substr( $html, 0, -4 ) . $tail . '</p>';
			} elseif ( '</li></ul>' === substr( $html, -10 ) ) {
				$html = substr( $html, 0, -10 ) . $tail . '</li></ul>';
			} else {
				$html .= '<p>' . $tail . '</p>';
			}
		}
		return $html;
	}

	/** Paragraphs (blank line), "- " lists, "## " subheadings, **bold** and [SRC-…] citations, as safe HTML. */
	private static function rich( $s ) {
		$s   = str_replace( "\r", '', trim( (string) $s ) );
		$out = '';
		foreach ( preg_split( '/\n\s*\n/', $s ) as $block ) {
			$para = array();
			$list = array();
			$flush = function () use ( &$para, &$list, &$out ) {
				if ( $para ) {
					$out .= '<p>' . implode( '<br>', array_map( array( __CLASS__, 'inline' ), $para ) ) . '</p>';
					$para = array();
				}
				if ( $list ) {
					$out .= '<ul>' . implode( '', array_map( function ( $l ) {
						return '<li>' . self::inline( $l ) . '</li>';
					}, $list ) ) . '</ul>';
					$list = array();
				}
			};
			foreach ( array_filter( array_map( 'trim', explode( "\n", $block ) ), 'strlen' ) as $line ) {
				if ( preg_match( '/^#{2,3}\s+(.+)$/', $line, $h ) ) {
					$flush();
					$out .= '<h4>' . self::inline( $h[1] ) . '</h4>';
				} elseif ( preg_match( '/^[-•*]\s+(.+)$/u', $line, $li ) ) {
					if ( $para ) {
						$l = $list;
						$list = array();
						$flush();
						$list = $l;
					}
					$list[] = $li[1];
				} else {
					if ( $list ) {
						$p = $para;
						$para = array();
						$flush();
						$para = $p;
					}
					$para[] = $line;
				}
			}
			$flush();
		}
		return $out;
	}

	/** Plain text for structured data. */
	private static function plain( $s ) {
		$s = preg_replace( '/\s*\[SRC-\d{6}(?:\s*[|,]\s*SRC-\d{6})*\]/', '', (string) $s );
		$s = preg_replace_callback( '/\[\[([^\]|]+?)(?:\|([^\]]+))?\]\]/', function ( $m ) {
			return isset( $m[2] ) ? $m[2] : preg_replace( '/^(food|product|recipe|guide|category|page):\s*|#.*$/i', '', $m[1] );
		}, $s );
		$s = preg_replace( '/\[([^\]]+)\]\([^)]+\)/', '$1', $s );
		$s = preg_replace( '/(?<![*\w])\*(?![\s*])([^*\n]+?)(?<!\s)\*(?![*\w])/', '$1', str_replace( '**', '', $s ) );
		return trim( preg_replace( '/\s+/', ' ', str_replace( "\n- ", ' ', $s ) ) );
	}

	/* ------------------------------------------------------------------ hero chips, taste, about */

	private static function b_hero_tags( $fid, $atts ) {
		$pid  = self::post_id( $fid );
		$out  = '';
		$cats = taxonomy_exists( 'food-category' ) ? wp_get_object_terms( $pid, 'food-category' ) : array();
		if ( $cats && ! is_wp_error( $cats ) ) {
			usort( $cats, function ( $a, $b ) {
				return count( get_ancestors( $b->term_id, 'food-category' ) ) - count( get_ancestors( $a->term_id, 'food-category' ) );
			} );
			// Plain text: the food category archives are not public.
			$out .= '<span class="ddfl-cat">' . esc_html( $cats[0]->name ) . '</span>';
		}
		if ( taxonomy_exists( 'food_dietary' ) ) {
			foreach ( wp_get_object_terms( $pid, 'food_dietary' ) as $t ) {
				$out .= '<span class="ddfl-tag">' . esc_html( $t->name ) . '</span>';
			}
		}
		$all = taxonomy_exists( 'food_allergen' ) ? wp_get_object_terms( $pid, 'food_allergen', array( 'fields' => 'names' ) ) : array();
		if ( $all && ! is_wp_error( $all ) ) {
			$out .= '<span class="ddfl-tag ddfl-tag--care">Contains ' . esc_html( strtolower( implode( ', ', $all ) ) ) . '</span>';
		} elseif ( 'yes' === get_post_meta( $pid, '_dd_allergens_checked', true ) ) {
			$out .= '<span class="ddfl-tag">No major allergens</span>';
		}
		return $out ? '<div class="ddfl-chips">' . $out . '</div>' : '';
	}

	private static function b_taste( $fid, $atts ) {
		$tiles = array( 'dd_taste' => array( 'Taste', 'smile' ), 'dd_aroma' => array( 'Aroma', 'taste' ), 'dd_texture' => array( 'Texture', 'lines' ), 'dd_look' => array( 'Colour and look', 'palette' ) );
		$html  = '';
		foreach ( $tiles as $k => $t ) {
			$v = self::meta( $fid, $k );
			if ( '' !== $v ) {
				$html .= '<div class="ddfl-sense"><span class="ddfl-ico">' . self::icon( $t[1] ) . '</span><p class="ddfl-sense-k">' . $t[0] . '</p><p>' . self::inline( $v ) . '</p></div>';
			}
		}
		$choose = self::meta( $fid, 'dd_how_to_choose' );
		if ( '' === $html && '' === $choose ) {
			return '';
		}
		$head = self::meta( $fid, 'dd_flavour_headline' );
		if ( '' === $head ) {
			$aroma = preg_split( '/[;.]/', preg_replace( '/\s*\[(SRC-\d{6}(?:,\s*)?)+\]/', '', self::meta( $fid, 'dd_aroma' ) ) )[0];
			$head  = '' !== trim( $aroma ) && strlen( $aroma ) < 40 ? ucfirst( trim( preg_replace( '/,\s*([^,]+)$/', ' and $1', $aroma ) ) ) : 'What ' . self::name_in_text( $fid ) . ' is like';
		}
		return '<section id="taste" class="ddfl-sec ddfl-sec--raised" aria-labelledby="taste-h">'
			. self::head( 'Taste and character', $head, 'taste', $atts )
			. ( $html ? '<div class="ddfl-senses">' . $html . '</div>' : '' )
			. ( '' !== $choose ? '<div class="ddfl-choose">' . self::icon( 'search' ) . '<p><b>How to choose:</b> ' . self::inline( $choose ) . '</p></div>' : '' )
			. '</section>';
	}

	private static function b_overview( $fid, $atts ) {
		$pid     = self::post_id( $fid );
		$content = trim( (string) get_post_field( 'post_content', $pid ) );
		$facts   = self::facts( $fid, array( 'description', 'other' ) );
		$origin  = self::meta( $fid, 'dd_origin' );
		if ( '' === $content && ! $facts && '' === $origin ) {
			return '';
		}
		if ( '' !== $content ) {
			$content = has_blocks( $content ) || preg_match( '/<(p|h[2-4]|ul|ol)[\s>]/i', $content ) ? self::md_html( do_blocks( wpautop( $content ) ) ) : self::rich( $content );
		}
		$cards = '';
		foreach ( $facts as $f ) {
			$cards .= '<article class="ddfl-fact"><h3>' . esc_html( $f['headline'] ) . self::cite( $f['source_ids'] ) . '</h3>'
				. ( $f['summary'] ? '<p>' . self::inline( $f['summary'] ) . '</p>' : '' )
				. ( '' !== trim( (string) $f['body'] ) ? '<div class="ddfl-body">' . self::rich( $f['body'] ) . '</div>' : '' ) . '</article>';
		}
		list( $lead, $more ) = self::split_paras( $content, 2 );
		$hidden = ( '' !== $more ? '<div class="ddfl-body ddfl-body--lead">' . wp_kses_post( $more ) . '</div>' : '' )
			. ( '' !== $origin ? '<p class="ddfl-small"><b>Origin:</b> ' . self::inline( $origin ) . '</p>' : '' )
			. ( $cards ? '<div class="ddfl-cards">' . $cards . '</div>' : '' );
		return '<section id="about" class="ddfl-sec ddfl-sec--raised" aria-labelledby="about-h">'
			. self::head( 'About', 'About ' . self::name_in_text( $fid ), 'about', $atts )
			. ( '' !== $lead ? '<div class="ddfl-body ddfl-body--lead">' . wp_kses_post( $lead ) . '</div>' . self::read_more( $hidden ) : $hidden )
			. '</section>';
	}

	private static function b_sources( $fid, $atts ) {
		if ( ! self::$cites ) {
			return '';
		}
		$tier = array( '1' => 'Primary or official', '2' => 'Reputable secondary', '3' => 'Lead only' );
		$li   = '';
		foreach ( self::$cites as $sid => $n ) {
			$s = DD_Store::cct_get( 'dd_sources', 'source_id', $sid );
			if ( ! $s ) {
				continue;
			}
			$li .= '<li id="src-' . $n . '"><a href="' . esc_url( $s['url'] ) . '" rel="noopener" target="_blank">' . esc_html( $s['title'] ) . '</a>, ' . esc_html( $s['publisher'] )
				. ( $s['year'] ? ' (' . esc_html( $s['year'] ) . ')' : '' ) . ' <span>· ' . esc_html( $tier[ (string) $s['tier'] ] ?? '' ) . '</span></li>';
		}
		$checked = self::meta( $fid, 'dd_reviewed_on' );
		$by      = self::meta( $fid, 'dd_reviewed_by' ) ?: 'the DailyDine editorial team';
		$date    = $checked ? date_i18n( 'j F Y', strtotime( $checked ) ) : '';
		return '<section id="sources" class="ddfl-sec ddfl-sec--plain" aria-labelledby="sources-h"><p class="ddfl-eyebrow">Sources</p>'
			. '<h2 id="sources-h" class="ddfl-h2">' . esc_html( $atts['heading'] ?? '' ?: 'Where this comes from' ) . '</h2>'
			. '<ol class="ddfl-sources">' . $li . '</ol>'
			. '<p class="ddfl-small">Checked by ' . esc_html( $by ) . ( $date ? ' on ' . esc_html( $date ) : '' ) . '. Food information, not medical advice.</p></section>';
	}
}
DD_Blocks::init();
