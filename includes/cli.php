<?php
/**
 * WP-CLI: wp dd import <folder|zip> [--dry-run] · wp dd index · wp dd status <FOOD-ID>
 */
class DD_CLI {

	/**
	 * Import a batch folder or zip.
	 *
	 * ## OPTIONS
	 * <path>
	 * : Folder or .zip holding the batch CSV files.
	 * [--dry-run]
	 * : Validate and report without writing.
	 */
	public function import( $args, $assoc ) {
		$dry    = isset( $assoc['dry-run'] );
		$imp    = new DD_Importer( $dry, 'cli' );
		$report = $imp->run( $args[0] );
		foreach ( $report['errors'] as $e ) {
			WP_CLI::warning( "ERROR {$e['file']}:{$e['line']} {$e['message']}" );
		}
		foreach ( $report['warnings'] as $w ) {
			WP_CLI::log( "warning {$w['file']}:{$w['line']} {$w['message']}" );
		}
		foreach ( $report['counts'] as $file => $c ) {
			WP_CLI::log( sprintf( '%-22s new %3d  updated %3d  unchanged %3d  deleted %3d', $file, $c['created'], $c['updated'], $c['unchanged'], $c['deleted'] ) );
		}
		foreach ( $report['foods'] as $f ) {
			WP_CLI::log( sprintf( '%s %-24s %-8s %s', $f['food_id'], $f['title'], $f['status'], $f['missing'] ? 'missing: ' . implode( ', ', $f['missing'] ) : '' ) );
		}
		if ( $report['errors'] ) {
			WP_CLI::error( count( $report['errors'] ) . ' error(s); nothing was imported.' );
		}
		WP_CLI::success( $dry ? 'Trial run passed; nothing written.' : 'Import finished.' );
	}

	/** Rebuild the nutrient index and automatic labels for every food. */
	public function index() {
		DD_Index::rebuild( null );
		DD_Derive::run( array_keys( DD_Store::map_all( 'food' ) ) );
		WP_CLI::success( 'Index and labels rebuilt.' );
	}

	/**
	 * Show a nutrient ranking per serving.
	 *
	 * ## OPTIONS
	 * <nutrient>
	 * : Nutrient column, e.g. calcium_mg
	 * [--category=<slug>]
	 */
	public function top( $args, $assoc ) {
		$rows = DD_Index::top( $args[0], 20, $assoc['category'] ?? '' );
		WP_CLI\Utils\format_items( 'table', array_map( function ( $r ) {
			return array( 'food' => get_the_title( $r['post_id'] ), 'serving' => $r['serving_desc'], 'per_serving' => round( $r['per_serving'], 2 ),
				'per_100' => $r['per_100'], 'pct_nrv_serving' => null === $r['pct_nrv_serving'] ? '' : round( $r['pct_nrv_serving'] ) . '%', 'good' => $r['good_source'] );
		}, $rows ), array( 'food', 'serving', 'per_serving', 'per_100', 'pct_nrv_serving', 'good' ) );
	}
}
WP_CLI::add_command( 'dd', 'DD_CLI' );
