<?php
/**
 * Admin screen: DailyDine → Import. Upload a batch zip, see a trial run, then import.
 */
class DD_Admin {

	public static function init() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
	}

	public static function menu() {
		add_menu_page( 'DailyDine', 'DailyDine', 'manage_options', 'dd-import', array( __CLASS__, 'page' ), 'dashicons-carrot', 58 );
		add_submenu_page( 'dd-import', 'Import food data', 'Import', 'manage_options', 'dd-import', array( __CLASS__, 'page' ) );
	}

	private static function render_report( $report, $dry ) {
		$e = count( $report['errors'] );
		$w = count( $report['warnings'] );
		if ( $e ) {
			echo '<div class="notice notice-error"><p><strong>' . esc_html( sprintf( '%d error(s): nothing was imported.', $e ) ) . '</strong> Fix these rows and upload the batch again.</p></div>';
		} elseif ( $dry ) {
			echo '<div class="notice notice-info"><p><strong>Trial run passed.</strong> Nothing has been written yet. Check the changes below, then click Import now.</p></div>';
		} else {
			echo '<div class="notice notice-success"><p><strong>Import finished.</strong></p></div>';
		}
		if ( $e ) {
			self::table( array( 'File', 'Line', 'Error' ), array_map( function ( $r ) {
				return array( $r['file'], $r['line'], $r['message'] );
			}, $report['errors'] ) );
		}
		if ( ! empty( $report['counts'] ) ) {
			echo '<h2>' . ( $dry ? 'What will change' : 'What changed' ) . '</h2>';
			$rows = array();
			foreach ( $report['counts'] as $file => $c ) {
				$rows[] = array( $file, $c['created'], $c['updated'], $c['unchanged'], $c['deleted'] );
			}
			self::table( array( 'File', 'New', 'Updated', 'Unchanged', 'Deleted' ), $rows );
		}
		if ( ! empty( $report['foods'] ) ) {
			echo '<h2>Foods</h2>';
			self::table( array( 'Food', 'ID', 'Status', 'Ready to publish?' ), array_map( function ( $f ) {
				return array( $f['title'], $f['food_id'], $f['status'], $f['missing'] ? 'Not yet. Missing: ' . implode( ', ', $f['missing'] ) : 'Yes' );
			}, $report['foods'] ) );
		}
		if ( $w ) {
			echo '<h2>' . esc_html( sprintf( '%d warning(s)', $w ) ) . '</h2>';
			self::table( array( 'File', 'Line', 'Warning' ), array_map( function ( $r ) {
				return array( $r['file'], $r['line'], $r['message'] );
			}, $report['warnings'] ) );
		}
	}

	/** What the page blocks and editor need from the site, and whether each is in place. */
	private static function setup_check() {
		$rows = array();
		foreach ( array(
			'food-category'    => 'Hero category chip, breadcrumbs, publish rule',
			'food_dietary'     => 'Hero chips (Plant-based…)',
			'food_allergen'    => 'Hero allergen chip',
			'food_collection'  => 'Collections',
			'health_topic'     => 'Topic chips on research findings',
			'food_use'         => 'Automatic: from culinary uses',
			'food_take_care'   => 'Automatic: from life stages and safety facts',
			'food_good_source' => 'Automatic: from the nutrient index',
		) as $tax => $use ) {
			$t   = get_taxonomy( $tax );
			$ok  = $t && in_array( 'foods', (array) $t->object_type, true );
			$msg = $ok ? 'OK · ' . (int) wp_count_terms( array( 'taxonomy' => $tax, 'hide_empty' => false ) ) . ' terms'
				: ( $t ? 'Registered, but not attached to Foods (DailyDine attaches it for you)' : 'Not registered (DailyDine registers it for Foods)' );
			$rows[] = array( $tax, $use, $msg );
		}
		foreach ( array( 'dd_flavour_headline' => 'Taste headline' ) as $k => $label ) {
			$rows[] = array( $k, $label . ' (Foods meta field)', 'Works without setup; add it to the Foods meta box in JetEngine so it shows there too' );
		}
		echo '<h2 style="margin-top:32px">Setup check</h2>';
		self::table( array( 'Item', 'Used for', 'Status' ), $rows );
	}

	private static function table( $head, $rows ) {
		echo '<table class="widefat striped" style="max-width:1100px;margin:8px 0 20px"><thead><tr>';
		foreach ( $head as $h ) {
			echo '<th>' . esc_html( $h ) . '</th>';
		}
		echo '</tr></thead><tbody>';
		foreach ( $rows as $r ) {
			echo '<tr>';
			foreach ( $r as $c ) {
				echo '<td>' . esc_html( (string) $c ) . '</td>';
			}
			echo '</tr>';
		}
		echo '</tbody></table>';
	}

	public static function page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		echo '<div class="wrap"><h1>Import food data</h1>';

		if ( isset( $_POST['dd_action'] ) && check_admin_referer( 'dd_import' ) ) {
			$action = sanitize_key( $_POST['dd_action'] );
			if ( 'trial' === $action && ! empty( $_FILES['dd_batch']['tmp_name'] ) ) {
				$dir = trailingslashit( wp_upload_dir()['basedir'] ) . 'dd-import';
				wp_mkdir_p( $dir );
				$ext  = preg_match( '/\.(xlsx|docx)$/i', $_FILES['dd_batch']['name'], $em ) ? strtolower( $em[1] ) : 'zip';
				$name = 'batch-' . gmdate( 'Ymd-His' ) . '-' . strtolower( wp_generate_password( 6, false ) ) . '.' . $ext;
				if ( ! preg_match( '/\.(zip|xlsx|docx)$/i', $_FILES['dd_batch']['name'] ) ) {
					echo '<div class="notice notice-error"><p>Please upload a filled writer\'s template (.docx), a .zip of CSV files or an Excel (.xlsx) workbook.</p></div>';
				} elseif ( move_uploaded_file( $_FILES['dd_batch']['tmp_name'], "$dir/$name" ) ) {
					$imp    = new DD_Importer( true, 'admin' );
					$report = $imp->run( "$dir/$name" );
					self::render_report( $report, true );
					if ( ! $report['errors'] ) {
						$token = strtolower( wp_generate_password( 12, false ) ); // lower case: sanitize_key() lowercases on the way back.
						set_transient( 'dd_import_' . $token, $report['dir'], HOUR_IN_SECONDS );
						echo '<form method="post">';
						wp_nonce_field( 'dd_import' );
						echo '<input type="hidden" name="dd_action" value="import"><input type="hidden" name="dd_token" value="' . esc_attr( $token ) . '">';
						submit_button( 'Import now', 'primary' );
						echo '</form>';
					}
				}
			} elseif ( 'import' === $action ) {
				$dir = get_transient( 'dd_import_' . sanitize_key( $_POST['dd_token'] ?? '' ) );
				if ( ! $dir ) {
					echo '<div class="notice notice-error"><p>This trial run has expired. Upload the batch again.</p></div>';
				} else {
					delete_transient( 'dd_import_' . sanitize_key( $_POST['dd_token'] ) );
					$imp = new DD_Importer( false, 'admin' );
					$rep = $imp->run( $dir );
					self::render_report( $rep, false );
					if ( ! empty( $rep['docx']['food_id'] ) && ! $rep['errors'] ) {
						echo '<p><a class="button button-primary" href="' . esc_url( DD_Editor::url( $rep['docx']['food_id'] ) ) . '">Open ' . esc_html( $rep['docx']['name'] ) . ' in the food editor</a></p>';
					}
				}
			} elseif ( 'rebuild' === $action ) {
				DD_Index::rebuild( null );
				DD_Derive::run( array_keys( DD_Store::map_all( 'food' ) ) );
				echo '<div class="notice notice-success"><p>Nutrient index and automatic labels rebuilt.</p></div>';
			}
		}

		echo '<h2>Upload a batch</h2><p><b>A filled writer\'s template (.docx)</b> imports one whole food at once: every section, its sources (S1, S2… become library sources) and its forms. The food is matched by its name, so importing the document again updates the same food, and blank entries never clear what is already there. ';
		echo 'You can also upload a .zip of CSV files, one per table, or an Excel workbook with one sheet per table (foods, facts, sources…), such as the workbook the food editor downloads. ';
		echo 'Rows are matched by their IDs, so uploading a corrected batch updates the same records. Nothing is written until you confirm after the trial run. Images can be given by Media Library file name, e.g. <code>cinnamon-sticks.jpg</code>; upload the images first.</p>';
		echo '<form method="post" enctype="multipart/form-data">';
		wp_nonce_field( 'dd_import' );
		echo '<input type="hidden" name="dd_action" value="trial"><input type="file" name="dd_batch" accept=".docx,.zip,.xlsx" required> ';
		submit_button( 'Run trial', 'secondary', 'submit', false );
		echo '</form>';

		echo '<h2 style="margin-top:32px">Maintenance</h2><form method="post">';
		wp_nonce_field( 'dd_import' );
		echo '<input type="hidden" name="dd_action" value="rebuild">';
		submit_button( 'Rebuild nutrient index and labels', 'secondary', 'submit', false );
		echo '</form>';

		self::setup_check();

		global $wpdb;
		$foods = count( DD_Store::map_all( 'food' ) );
		$idx   = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->prefix}dd_nutrient_index" );
		echo '<p style="color:#666">Foods imported: ' . (int) $foods . ' · Index rows: ' . (int) $idx . ' · dd-core ' . esc_html( DD_CORE_VERSION ) . '</p>';
		echo '</div>';
	}
}
/**
 * "Library check" box on each food's edit screen: what is missing before it can go live, and how many
 * rows it has in each data table.
 */
add_action( 'add_meta_boxes_foods', function ( $post ) {
	add_meta_box( 'dd-library-check', 'Library check', function ( $post ) {
		global $wpdb;
		$fid = $wpdb->get_var( $wpdb->prepare( "SELECT stable_id FROM {$wpdb->prefix}dd_ids WHERE record_type = 'food' AND object_id = %d", $post->ID ) );
		if ( ! $fid ) {
			echo '<p>This food was not created by the importer, so it has no food ID yet.</p>';
			return;
		}
		$miss = DD_Importer::missing_for_publish( $fid );
		echo '<p><strong>' . esc_html( $fid ) . '</strong></p>';
		echo $miss ? '<p style="color:#b32d2e">Missing before it can go live:</p><ul style="list-style:disc;margin-left:18px">' . implode( '', array_map( function ( $m ) {
			return '<li>' . esc_html( $m ) . '</li>';
		}, $miss ) ) . '</ul>' : '<p style="color:#007017">Everything required is in place.</p>';
		echo '<table class="widefat striped" style="margin-top:8px"><tbody>';
		foreach ( DD_Schema::ccts() as $slug => $c ) {
			$fields = wp_list_pluck( $c['fields'], 'name' );
			if ( ! in_array( 'food_id', $fields, true ) || ! DD_Store::cct_exists( $slug ) ) {
				continue;
			}
			$n = count( DD_Store::cct_all( $slug, 'food_id', $fid ) );
			echo '<tr><td>' . esc_html( $c['name'] ) . '</td><td style="text-align:right"><a href="' . esc_url( admin_url( 'admin.php?page=jet-cct-' . $slug ) ) . '">' . (int) $n . '</a></td></tr>';
		}
		echo '</tbody></table>';
	}, 'foods', 'side', 'high' );
} );

DD_Admin::init();

/** The page blocks need these taxonomies on Foods. Register or attach any that are missing. */
add_action( 'init', function () {
	if ( ! post_type_exists( 'foods' ) ) {
		return;
	}
	$want = array(
		'food-category'   => array( 'Food categories', 'Food category', true, 'food-category' ),
		'food_dietary'    => array( 'Dietary', 'Dietary', false, 'dietary' ),
		'food_allergen'   => array( 'Allergens', 'Allergen', false, 'allergen' ),
		'food_collection' => array( 'Collections', 'Collection', false, 'collection' ),
		'health_topic'    => array( 'Health topics', 'Health topic', false, 'health-topic' ),
	);
	foreach ( $want as $tax => $w ) {
		if ( taxonomy_exists( $tax ) ) {
			register_taxonomy_for_object_type( $tax, 'foods' );
			continue;
		}
		register_taxonomy( $tax, 'foods', array(
			'labels'            => array( 'name' => $w[0], 'singular_name' => $w[1] ),
			'hierarchical'      => $w[2],
			'public'            => true,
			'show_in_rest'      => true,
			'show_admin_column' => true,
			'rewrite'           => array( 'slug' => $w[3] ),
		) );
	}
}, 99 );

/** Health topics the research findings can be tagged with. Missing ones are added once; existing terms are kept. */
add_action( 'init', function () {
	if ( ! taxonomy_exists( 'health_topic' ) || 2 <= (int) get_option( 'dd_health_topics_seeded' ) ) {
		return;
	}
	{
		$topics = array(
			'blood-sugar'    => 'Blood sugar and diabetes',
			'heart-health'   => 'Heart and cholesterol',
			'blood-pressure' => 'Blood pressure',
			'gut-health'     => 'Gut health and digestion',
			'weight'         => 'Weight',
			'inflammation'   => 'Inflammation',
			'bone-health'    => 'Bone health',
			'anaemia-iron'   => 'Anaemia and iron',
			'immunity'       => 'Immunity',
			'brain-mood'     => 'Brain and mood',
			'pain'           => 'Pain',
			'womens-health'  => 'Women\'s health',
			'pregnancy'      => 'Pregnancy',
			'child-growth'   => 'Child growth',
			'skin'           => 'Skin',
			'cancer'         => 'Cancer',
			'liver-health'   => 'Liver health',
			'kidney-health'  => 'Kidney health',
			'sleep'          => 'Sleep',
			'eye-health'     => 'Eye health',
			'mens-health'    => 'Men’s health',
			'thyroid'        => 'Thyroid',
		);
		foreach ( $topics as $slug => $name ) {
			if ( ! term_exists( $slug, 'health_topic' ) ) {
				wp_insert_term( $name, 'health_topic', array( 'slug' => $slug ) );
			}
		}
	}
	update_option( 'dd_health_topics_seeded', 2 );
}, 120 );
