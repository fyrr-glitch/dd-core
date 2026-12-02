<?php
/**
 * Minimal .xlsx reading and writing (no library needed). One sheet per batch file: a sheet named
 * "facts" is read as facts.csv. Sheets whose name starts with "Read me" or "_" are ignored.
 */
class DD_Xlsx {

	/* ---------------------------------------------------------------- writing */

	/**
	 * Write a workbook. $sheets = array( name => array( 'rows' => array of row arrays (first = header),
	 * 'widths' => array of column widths, 'notes' => bool (true = plain text sheet, no header styling) ) ).
	 */
	public static function write( $path, $sheets ) {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) {
			return false;
		}
		$names = array_keys( $sheets );
		$ct    = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
			. '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/>'
			. '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
			. '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
		$wb    = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets>';
		$rels  = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">';
		foreach ( $names as $i => $name ) {
			$n     = $i + 1;
			$ct   .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
			$wb   .= '<sheet name="' . self::x( substr( $name, 0, 31 ) ) . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
			$rels .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
			$zip->addFromString( 'xl/worksheets/sheet' . $n . '.xml', self::sheet_xml( $sheets[ $name ] ) );
		}
		$ct   .= '</Types>';
		$wb   .= '</sheets></workbook>';
		$rels .= '<Relationship Id="rId' . ( count( $names ) + 1 ) . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/></Relationships>';
		$zip->addFromString( '[Content_Types].xml', $ct );
		$zip->addFromString( '_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/></Relationships>' );
		$zip->addFromString( 'xl/workbook.xml', $wb );
		$zip->addFromString( 'xl/_rels/workbook.xml.rels', $rels );
		$zip->addFromString( 'xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
			. '<fonts count="3"><font><sz val="10"/><name val="Arial"/></font><font><b/><sz val="10"/><color rgb="FFFFFFFF"/><name val="Arial"/></font><font><b/><sz val="12"/><name val="Arial"/></font></fonts>'
			. '<fills count="3"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill><fill><patternFill patternType="solid"><fgColor rgb="FF4A241B"/><bgColor indexed="64"/></patternFill></fill></fills>'
			. '<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders><cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
			. '<cellXfs count="4"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>'
			. '<xf numFmtId="0" fontId="1" fillId="2" borderId="0" xfId="0" applyFont="1" applyFill="1"/>'
			. '<xf numFmtId="49" fontId="0" fillId="0" borderId="0" xfId="0" applyNumberFormat="1" applyAlignment="1"><alignment vertical="top" wrapText="1"/></xf>'
			. '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
			. '<cellStyles count="1"><cellStyle name="Normal" xfId="0" builtinId="0"/></cellStyles></styleSheet>' );
		$zip->close();
		return true;
	}

	private static function x( $s ) {
		$s = preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string) $s );
		return htmlspecialchars( $s, ENT_QUOTES | ENT_XML1, 'UTF-8' );
	}

	private static function col( $i ) {
		$s = '';
		for ( $i++; $i > 0; $i = intdiv( $i - 1, 26 ) ) {
			$s = chr( 65 + ( $i - 1 ) % 26 ) . $s;
		}
		return $s;
	}

	private static function sheet_xml( $sheet ) {
		$rows  = $sheet['rows'];
		$notes = ! empty( $sheet['notes'] );
		$xml   = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">';
		if ( ! $notes ) {
			$xml .= '<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>';
		}
		$cols = count( $rows ? $rows[0] : array() );
		if ( $cols ) {
			$xml .= '<cols>';
			for ( $c = 0; $c < $cols; $c++ ) {
				$w    = $sheet['widths'][ $c ] ?? 18;
				$xml .= '<col min="' . ( $c + 1 ) . '" max="' . ( $c + 1 ) . '" width="' . $w . '" customWidth="1"/>';
			}
			$xml .= '</cols>';
		}
		$xml .= '<sheetData>';
		foreach ( $rows as $r => $row ) {
			$xml .= '<row r="' . ( $r + 1 ) . '">';
			foreach ( array_values( $row ) as $c => $v ) {
				if ( null === $v || '' === $v ) {
					continue;
				}
				$style = $notes ? ( 0 === $r ? 3 : 0 ) : ( 0 === $r ? 1 : 2 );
				// Everything is written as text so IDs, dates and codes stay exactly as typed.
				$xml .= '<c r="' . self::col( $c ) . ( $r + 1 ) . '" t="inlineStr" s="' . $style . '"><is><t xml:space="preserve">' . self::x( $v ) . '</t></is></c>';
			}
			$xml .= '</row>';
		}
		return $xml . '</sheetData></worksheet>';
	}

	/* ---------------------------------------------------------------- reading */

	/** Read every sheet: array( sheet name => list of row arrays ). */
	public static function read( $path ) {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path ) ) {
			return new WP_Error( 'xlsx', 'The Excel file could not be opened.' );
		}
		$shared = array();
		$ss     = $zip->getFromName( 'xl/sharedStrings.xml' );
		if ( $ss ) {
			$doc = simplexml_load_string( $ss );
			foreach ( $doc->si as $si ) {
				$shared[] = self::text( $si );
			}
		}
		$wb   = simplexml_load_string( $zip->getFromName( 'xl/workbook.xml' ) );
		$rels = simplexml_load_string( $zip->getFromName( 'xl/_rels/workbook.xml.rels' ) );
		$targets = array();
		foreach ( $rels->Relationship as $rel ) {
			$targets[ (string) $rel['Id'] ] = (string) $rel['Target'];
		}
		$out = array();
		foreach ( $wb->sheets->sheet as $sh ) {
			$rid    = (string) $sh->attributes( 'http://schemas.openxmlformats.org/officeDocument/2006/relationships' )['id'];
			$target = $targets[ $rid ] ?? '';
			$target = 0 === strpos( $target, '/' ) ? ltrim( $target, '/' ) : 'xl/' . $target;
			$xml    = $zip->getFromName( $target );
			if ( ! $xml ) {
				continue;
			}
			$out[ (string) $sh['name'] ] = self::sheet_rows( simplexml_load_string( $xml ), $shared );
		}
		$zip->close();
		return $out;
	}

	private static function text( $node ) {
		if ( ! $node ) {
			return '';
		}
		if ( isset( $node->t ) ) {
			$s = (string) $node->t;
		} else {
			$s = '';
		}
		if ( isset( $node->r ) ) {
			foreach ( $node->r as $run ) {
				$s .= (string) $run->t;
			}
		}
		return $s;
	}

	private static function sheet_rows( $doc, $shared ) {
		$rows = array();
		foreach ( $doc->sheetData->row as $row ) {
			$r = (int) $row['r'] - 1;
			foreach ( $row->c as $c ) {
				preg_match( '/^([A-Z]+)/', (string) $c['r'], $m );
				$ci = 0;
				foreach ( str_split( $m[1] ) as $ch ) {
					$ci = $ci * 26 + ( ord( $ch ) - 64 );
				}
				$t = (string) $c['t'];
				if ( 's' === $t ) {
					$v = $shared[ (int) $c->v ] ?? '';
				} elseif ( 'inlineStr' === $t ) {
					$v = self::text( $c->is );
				} elseif ( 'b' === $t ) {
					$v = '1' === (string) $c->v ? 'yes' : 'no';
				} else {
					$v = (string) $c->v;
					if ( is_numeric( $v ) && 'str' !== $t ) {
						$v = (string) ( 0 + round( (float) $v, 10 ) );
					}
				}
				$rows[ $r ][ $ci - 1 ] = $v;
			}
		}
		ksort( $rows );
		$out = array();
		foreach ( $rows as $cells ) {
			$max = max( array_keys( $cells ) );
			$line = array();
			for ( $i = 0; $i <= $max; $i++ ) {
				$line[] = $cells[ $i ] ?? '';
			}
			$out[] = $line;
		}
		return $out;
	}

	/**
	 * Turn a workbook into a batch folder of CSV files (facts sheet -> facts.csv) and return the folder.
	 * Dates that Excel turned into day numbers are written back as YYYY-MM-DD.
	 */
	public static function to_batch_dir( $path ) {
		$sheets = self::read( $path );
		if ( is_wp_error( $sheets ) ) {
			return $sheets;
		}
		$dates = array();
		foreach ( array_merge( DD_Schema::get()['post_types'], DD_Schema::ccts() ) as $def ) {
			foreach ( $def['fields'] as $f ) {
				if ( 'date' === $f['type'] ) {
					$dates[ $f['name'] ] = true;
				}
			}
		}
		$dest = trailingslashit( wp_upload_dir()['basedir'] ) . 'dd-import/' . gmdate( 'Ymd-His' ) . '-' . strtolower( wp_generate_password( 6, false ) );
		wp_mkdir_p( $dest );
		$n = 0;
		foreach ( $sheets as $name => $rows ) {
			$file = strtolower( trim( $name ) );
			if ( '' === $file || '_' === $file[0] || 0 === strpos( $file, 'read me' ) || ! $rows ) {
				continue;
			}
			$file   = preg_replace( '/\.csv$/', '', $file ) . '.csv';
			$header = array_map( 'trim', $rows[0] );
			$fh     = fopen( $dest . '/' . $file, 'w' );
			fputcsv( $fh, $header, ',', '"', '\\' );
			foreach ( array_slice( $rows, 1 ) as $row ) {
				if ( '' === trim( implode( '', $row ) ) ) {
					continue;
				}
				foreach ( $header as $i => $h ) {
					$v = $row[ $i ] ?? '';
					if ( isset( $dates[ $h ] ) && is_numeric( $v ) && $v > 20000 && $v < 80000 ) {
						$v = gmdate( 'Y-m-d', (int) round( ( $v - 25569 ) * 86400 ) );
					}
					$row[ $i ] = $v;
				}
				fputcsv( $fh, array_slice( array_pad( $row, count( $header ), '' ), 0, count( $header ) ), ',', '"', '\\' );
			}
			fclose( $fh );
			$n++;
		}
		if ( ! $n ) {
			return new WP_Error( 'xlsx', 'The workbook has no data sheets (sheets should be named foods, facts, sources…).' );
		}
		return $dest;
	}
}
