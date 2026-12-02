<?php
/**
 * Batch folder reading: one CSV per table, UTF-8, header row, comma-separated.
 */
class DD_CSV {

	/** Read one CSV into a list of rows (header => value). Empty cells become ''. */
	public static function read( $path ) {
		$rows = array();
		$fh   = fopen( $path, 'r' );
		if ( ! $fh ) {
			return $rows;
		}
		$header = fgetcsv( $fh, 0, ',', '"', '\\' );
		if ( ! $header ) {
			fclose( $fh );
			return $rows;
		}
		$header[0] = preg_replace( '/^\xEF\xBB\xBF/', '', $header[0] );
		$header    = array_map( 'trim', $header );
		$line      = 1;
		while ( ( $r = fgetcsv( $fh, 0, ',', '"', '\\' ) ) !== false ) {
			$line++;
			if ( 1 === count( $r ) && ( null === $r[0] || '' === trim( (string) $r[0] ) ) ) {
				continue;
			}
			$row = array( '_line' => $line );
			foreach ( $header as $i => $h ) {
				if ( '' === $h ) {
					continue;
				}
				$row[ $h ] = isset( $r[ $i ] ) ? trim( (string) $r[ $i ] ) : '';
			}
			$rows[] = $row;
		}
		fclose( $fh );
		return $rows;
	}

	/** Find the folder inside a path (or extracted zip) that holds the CSV files. */
	public static function find_batch_dir( $path ) {
		if ( is_file( $path ) && preg_match( '/\.xlsx$/i', $path ) ) {
			return DD_Xlsx::to_batch_dir( $path );
		}
		if ( is_file( $path ) && preg_match( '/\.zip$/i', $path ) ) {
			$dest = trailingslashit( wp_upload_dir()['basedir'] ) . 'dd-import/' . gmdate( 'Ymd-His' ) . '-' . wp_generate_password( 6, false );
			wp_mkdir_p( $dest );
			$zip = new ZipArchive();
			if ( true !== $zip->open( $path ) ) {
				return new WP_Error( 'zip', 'The zip file could not be opened.' );
			}
			for ( $i = 0; $i < $zip->numFiles; $i++ ) {
				$name = $zip->getNameIndex( $i );
				if ( preg_match( '/\.csv$/i', $name ) && false === strpos( $name, '..' ) && 0 !== strpos( basename( $name ), '._' ) ) {
					$target = $dest . '/' . $name;
					wp_mkdir_p( dirname( $target ) );
					file_put_contents( $target, $zip->getFromIndex( $i ) );
				}
			}
			$zip->close();
			$path = $dest;
		}
		if ( ! is_dir( $path ) ) {
			return new WP_Error( 'path', 'Batch folder not found: ' . $path );
		}
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $path, FilesystemIterator::SKIP_DOTS ) );
		$dirs = array();
		foreach ( $it as $file ) {
			if ( preg_match( '/\.csv$/i', $file->getFilename() ) ) {
				$dirs[ $file->getPath() ] = true;
			}
		}
		if ( ! $dirs ) {
			return new WP_Error( 'empty', 'No CSV files found in the batch.' );
		}
		if ( count( $dirs ) > 1 ) {
			return new WP_Error( 'dirs', 'CSV files were found in more than one folder; put one batch in one folder.' );
		}
		return array_key_first( $dirs );
	}

	/** Split a multi-value cell on |. */
	public static function multi( $v ) {
		if ( null === $v || '' === $v ) {
			return array();
		}
		return array_values( array_filter( array_map( 'trim', explode( '|', $v ) ), 'strlen' ) );
	}
}
