<?php
/**
 * Import a filled DailyDine writer's template (.docx) straight into the food library.
 *
 * The document is read table by table: each section (A. Overview … M. Sources) and sub-heading
 * says what a table holds, and each row's label says which field. The result is the same batch an
 * import builds from CSV files, so the trial run, checks and change log are the usual ones.
 *
 * Re-importing the same document updates the same records: rows are matched to what the food
 * already has (a fact by its type and heading, a type by its name, a source by its web address…).
 * Blank entries in the document never clear what is already on the site.
 */
class DD_Docx {

	private $notes   = array();
	private $fid     = '';
	private $exists  = false;
	private $smap    = array();
	private $forms   = array(); // lower-case form name => form ID
	private $have    = array(); // existing rows per CCT slug
	private $batch   = array();
	private $line    = 0;
	private $new_ids = array();

	/** Read a document. Returns array( batch, notes, food_id, smap ) or WP_Error. */
	public static function read( $path ) {
		$me     = new self();
		$blocks = $me->blocks( $path );
		if ( is_wp_error( $blocks ) ) {
			return $blocks;
		}
		return $me->build( $blocks );
	}

	/* ================================================================== reading the document */

	private function blocks( $path ) {
		$zip = new ZipArchive();
		if ( true !== $zip->open( $path ) ) {
			return new WP_Error( 'docx', 'The Word file could not be opened.' );
		}
		$xml = $zip->getFromName( 'word/document.xml' );
		$zip->close();
		if ( ! $xml ) {
			return new WP_Error( 'docx', 'This does not look like a Word (.docx) document.' );
		}
		$dom = new DOMDocument();
		$dom->loadXML( $xml, LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE );
		$xp = new DOMXPath( $dom );
		$xp->registerNamespace( 'w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main' );
		$xp->registerNamespace( 'w14', 'http://schemas.microsoft.com/office/word/2010/wordml' );
		$body = $xp->query( '/w:document/w:body' )->item( 0 );

		$out   = array();
		$sec   = '';
		$h3    = '';
		$label = '';
		foreach ( $this->body_children( $body ) as $node ) {
			if ( 'p' === $node->localName ) {
				$style = $xp->evaluate( 'string(w:pPr/w:pStyle/@w:val)', $node );
				$text  = trim( $this->para_text( $xp, $node ) );
				if ( '' === $text ) {
					continue;
				}
				if ( preg_match( '/^(Heading ?[12]|Title)$/i', $style ) || preg_match( '/^[A-M]\.\s+\S/', $text ) && preg_match( '/^Heading/i', $style ) ) {
					$sec   = preg_match( '/^([A-M])\.\s/', $text, $m ) ? $m[1] : ( preg_match( '/^Part 2/i', $text ) ? '' : $sec );
					$h3    = '';
					$label = '';
					if ( preg_match( '/^Part 1/i', $text ) ) {
						$sec = 'guide';
					}
				} elseif ( preg_match( '/^Heading ?3$/i', $style ) ) {
					$h3    = $text;
					$label = '';
				} else {
					$label = $text;
				}
				continue;
			}
			if ( 'tbl' === $node->localName && preg_match( '/^[A-M]$/', $sec ) ) {
				$rows = array();
				foreach ( $xp->query( 'w:tr', $node ) as $tr ) {
					$cells = array();
					foreach ( $xp->query( 'w:tc', $tr ) as $tc ) {
						$paras = array();
						foreach ( $xp->query( './/w:p', $tc ) as $p ) {
							$t = rtrim( $this->para_text( $xp, $p ) );
							if ( $xp->query( 'w:pPr/w:numPr', $p )->length && '' !== trim( $t ) && ! preg_match( '/^\s*[-•*]\s/u', $t ) ) {
								$t = '- ' . ltrim( $t ); // Word turned "- " into a bulleted list: keep it a list
							}
							$paras[] = $t;
						}
						$cells[] = $paras;
					}
					$rows[] = $cells;
				}
				if ( max( array_map( 'count', $rows ?: array( array() ) ) ) < 2 ) {
					continue; // a one-column box (an editor's note, "Why this works"): never data
				}
				$out[] = array( 'sec' => $sec, 'h3' => $h3, 'label' => $label, 'rows' => $rows );
				$label = '';
			}
		}
		return $out;
	}

	/** Paragraphs and tables in order, looking inside content controls and section wrappers. */
	private function body_children( $node ) {
		$out = array();
		foreach ( $node->childNodes as $c ) {
			if ( XML_ELEMENT_NODE !== $c->nodeType ) {
				continue;
			}
			if ( in_array( $c->localName, array( 'p', 'tbl' ), true ) ) {
				$out[] = $c;
			} elseif ( in_array( $c->localName, array( 'sdt', 'sdtContent', 'customXml' ), true ) ) {
				$out = array_merge( $out, $this->body_children( $c ) );
			}
		}
		return $out;
	}

	private function para_text( $xp, $p ) {
		$s = '';
		foreach ( $xp->query( './/w:t|.//w:tab|.//w:br|.//w:sym', $p ) as $n ) {
			switch ( $n->localName ) {
				case 't':
					$s .= $n->textContent;
					break;
				case 'tab':
					$s .= ' ';
					break;
				case 'br':
					$s .= "\n";
					break;
				case 'sym':
					$char = strtoupper( $n->getAttributeNS( 'http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'char' ) );
					$s   .= in_array( $char, array( 'F0FE', 'F078', 'F0FD', 'F0FB' ), true ) ? '☒' : ( in_array( $char, array( 'F0A8', 'F06F' ), true ) ? '☐' : '' );
					break;
			}
		}
		return $s;
	}

	/* ================================================================== helpers */

	/** A field table as label => list of entry lines. */
	private function fields( $block ) {
		$f = array();
		foreach ( $block['rows'] as $cells ) {
			if ( count( $cells ) < 2 ) {
				continue;
			}
			$label = trim( preg_replace( '/\s*\((required|optional)\)\s*$/i', '', trim( $cells[0][0] ?? '' ) ) );
			$label = trim( preg_replace( '/\s*\*$/', '', $label ) );
			if ( '' === $label ) {
				continue;
			}
			$f[ strtolower( $label ) ] = $cells[ count( $cells ) - 1 ];
		}
		return $f;
	}

	private static function txt( $lines ) {
		if ( ! is_array( $lines ) ) {
			return trim( (string) $lines );
		}
		$t = trim( implode( "\n", array_map( 'rtrim', $lines ) ) );
		if ( preg_match( '/^[☐\s]*$/u', $t ) ) {
			return '';
		}
		return preg_replace( "/\n{3,}/", "\n\n", $t );
	}

	/** The ticked options of a tick list (☒ ☑ ✓ ✔ x [x]); untouched lists give nothing. */
	private static function ticked( $lines ) {
		$lines = array_values( array_filter( array_map( 'trim', (array) $lines ), 'strlen' ) );
		$out   = array();
		$boxes = false;
		foreach ( $lines as $l ) {
			if ( preg_match( '/^(?:☒|☑|✓|✔|✗|■|\[x\]|x(?=\s))\s*(.+)$/iu', $l, $m ) ) {
				$out[] = trim( $m[1] );
				$boxes = true;
			} elseif ( preg_match( '/^(?:☐|□|\[\s\])/u', $l ) ) {
				$boxes = true;
			}
		}
		if ( ! $boxes && $lines ) {
			$out = $lines; // the writer deleted the options they did not choose
		}
		return $out;
	}

	private static function norm( $s ) {
		$s = strtolower( html_entity_decode( (string) $s ) );
		$s = preg_replace( '/\(.*?\)/', '', $s );
		return trim( preg_replace( '/[^a-z0-9+]+/', ' ', $s ) );
	}

	/** Option code for a ticked label, using the field's own labels. */
	private function code( $file, $field, $label ) {
		if ( '' === trim( (string) $label ) ) {
			return '';
		}
		$defs = 'foods.csv' === $file ? DD_Schema::field_map( DD_Schema::post_type( 'foods' )['fields'] ) : DD_Schema::field_map( DD_Schema::cct( DD_Schema::cct_for_csv( $file ) )['fields'] );
		$opts = $defs[ $field ]['labels'] ?? array();
		$n    = self::norm( $label );
		foreach ( $opts as $k => $l ) {
			if ( self::norm( $l ) === $n || self::norm( $k ) === $n ) {
				return $k;
			}
		}
		foreach ( $opts as $k => $l ) {
			if ( '' !== $n && ( 0 === strpos( self::norm( $l ), $n ) || 0 === strpos( $n, self::norm( $l ) ) ) ) {
				return $k;
			}
		}
		$this->note( "\"$label\" is not one of the choices for $field; it was left out." );
		return '';
	}

	private function note( $m ) {
		$this->notes[] = $m;
	}

	private function form_id( $name ) {
		$name = trim( (string) $name );
		if ( '' === $name ) {
			return '';
		}
		$k = strtolower( $name );
		if ( isset( $this->forms[ $k ] ) ) {
			return $this->forms[ $k ];
		}
		$this->note( "\"Applies to form\" names a form called \"$name\", which is not in section I; that row applies to the whole food instead." );
		return '';
	}

	/** A Media Library ID when the entry names an uploaded file; descriptions are ignored. */
	private function image( $v ) {
		$v = trim( (string) $v );
		if ( '' === $v ) {
			return '';
		}
		if ( preg_match( '/([\w.-]+\.(jpe?g|png|webp|gif|avif))\b/i', $v, $m ) ) {
			$id = DD_Store::media_id( $m[1] );
			if ( $id ) {
				return (string) $id;
			}
			$this->note( "Image \"{$m[1]}\" is not in the Media Library yet. Upload it, then import again (or choose it in the food editor)." );
		}
		return '';
	}

	private function next( $prefix, $existing ) {
		$all = array_merge( $existing, $this->new_ids[ $prefix ] ?? array() );
		$id  = DD_Store::next_id( $prefix, $all );
		$this->new_ids[ $prefix ][] = $id;
		return $id;
	}

	/** Row for a CCT file: required columns always present, other blank entries left out. */
	private function row( $file, $data, $existing_id = '', $keep_blank = array() ) {
		$c        = DD_Schema::cct( DD_Schema::cct_for_csv( $file ) );
		$row      = array( '_line' => 'docx-' . ( ++$this->line ), $c['id_col'] => $existing_id );
		if ( isset( DD_Schema::field_map( $c['fields'] )['food_id'] ) ) {
			$row['food_id'] = $this->fid;
		}
		foreach ( $c['fields'] as $f ) {
			$v = isset( $data[ $f['name'] ] ) ? trim( (string) $data[ $f['name'] ] ) : '';
			if ( '' !== $v || ( $f['req'] && ! isset( $row[ $f['name'] ] ) ) || in_array( $f['name'], $keep_blank, true ) ) {
				$row[ $f['name'] ] = $v;
			}
		}
		$miss = array();
		$row  = DD_Editor::apply_writer_map( $row, $this->smap, $miss );
		foreach ( array_unique( $miss ) as $s ) {
			$this->note( "$s is used in " . basename( $file, '.csv' ) . " (\"" . mb_substr( $row['headline'] ?? $row['name'] ?? $row['measure_name'] ?? '', 0, 60 ) . "\") but is not in the sources list (section M)." );
		}
		// Sources cited inside the text count as the row's sources too.
		if ( array_key_exists( 'source_ids', $row ) ) {
			$ids = DD_CSV::multi( $row['source_ids'] );
			foreach ( array( 'summary', 'body', 'limitations', 'note', 'notes', 'instructions', 'size' ) as $col ) {
				if ( preg_match_all( '/SRC-\d{6}/', (string) ( $row[ $col ] ?? '' ), $m ) ) {
					$ids = array_merge( $ids, $m[0] );
				}
			}
			$row['source_ids'] = implode( '|', array_unique( array_filter( $ids, function ( $s ) {
				return (bool) preg_match( '/^SRC-\d{6}$/', $s );
			} ) ) );
		}
		$this->batch[ $file ][] = $row;
	}

	/** An existing row of this food matched on some columns (case-insensitive), or ''. */
	private function match( $slug, $cols ) {
		$c = DD_Schema::cct( $slug );
		foreach ( $this->have[ $slug ] ?? array() as $r ) {
			$ok = true;
			foreach ( $cols as $k => $v ) {
				if ( strtolower( trim( (string) ( $r[ $k ] ?? '' ) ) ) !== strtolower( trim( (string) $v ) ) ) {
					$ok = false;
					break;
				}
			}
			if ( $ok ) {
				return $r[ $c['id_col'] ];
			}
		}
		return '';
	}

	private static function time( $s, &$min, &$max, &$unit ) {
		$min = $max = $unit = '';
		$s   = strtolower( (string) $s );
		if ( preg_match( '/(minute|hour|day|week|month|year)s?/', $s, $u ) ) {
			$unit = $u[1] . 's';
		}
		if ( preg_match( '/(\d+(?:\.\d+)?)\s*(?:-|–|—|to)\s*(\d+(?:\.\d+)?)/', $s, $m ) ) {
			$min = $m[1];
			$max = $m[2];
		} elseif ( preg_match( '/(\d+(?:\.\d+)?)/', $s, $m ) ) {
			if ( preg_match( '/up to|within|max/', $s ) ) {
				$max = $m[1];
			} else {
				$min = $max = $m[1];
			}
		}
	}

	private static function yes( $lines ) {
		$t = strtolower( implode( ' ', self::ticked( $lines ) ) );
		return '' === $t ? '' : ( 0 === strpos( $t, 'y' ) ? 'yes' : 'no' );
	}

	/* ================================================================== building the batch */

	private function build( $blocks ) {
		$by = array();
		foreach ( $blocks as $b ) {
			$by[ $b['sec'] ][] = $b;
		}
		// The food: by name.
		$overview = null;
		foreach ( $by['A'] ?? array() as $b ) {
			if ( '' === $b['h3'] ) {
				$overview = $this->fields( $b );
				break;
			}
		}
		$name = self::txt( $overview['name'] ?? '' );
		if ( '' === $name ) {
			return new WP_Error( 'docx', 'No food name found. Is this a filled DailyDine writer\'s template? Section "A. Overview" needs the Name.' );
		}
		foreach ( DD_Store::map_all( 'food' ) as $sid => $m ) {
			if ( 0 === strcasecmp( get_the_title( $m->object_id ), $name ) && get_post( $m->object_id ) ) {
				$this->fid    = $sid;
				$this->exists = true;
				break;
			}
		}
		if ( ! $this->fid ) {
			$this->fid = $this->next( 'FOOD', array_keys( DD_Store::map_all( 'food' ) ) );
		}
		foreach ( DD_Schema::ccts() as $slug => $c ) {
			if ( isset( DD_Schema::field_map( $c['fields'] )['food_id'] ) && $this->exists ) {
				$this->have[ $slug ] = DD_Store::cct_all( $slug, 'food_id', $this->fid );
			}
		}
		$post_id    = $this->exists ? DD_Store::map_get( 'food', $this->fid ) : 0;
		$this->smap = $post_id ? DD_Editor::writer_map( $post_id ) : array();

		// Order matters: sources and forms first, because other rows refer to them.
		foreach ( $by['M'] ?? array() as $b ) {
			$this->sources( $b );
		}
		foreach ( $by['I'] ?? array() as $b ) {
			if ( 'forms' === strtolower( $b['h3'] ) ) {
				$this->form( $this->fields( $b ) );
			}
		}
		$this->food( $by, $overview );
		$sort = array();
		foreach ( $blocks as $b ) {
			$h3 = strtolower( $b['h3'] );
			switch ( $b['sec'] ) {
				case 'A':
					if ( 'background facts' === $h3 ) {
						$this->fact( $this->fields( $b ), 'background', $sort );
					}
					break;
				case 'C':
					$this->fact( $this->fields( $b ), 'faq', $sort );
					break;
				case 'D':
					$this->variety( $this->fields( $b ) );
					break;
				case 'E':
					if ( 'ways to use it' === $h3 ) {
						$this->fact( $this->fields( $b ), 'uses', $sort );
					} elseif ( 'preparing and cooking' === $h3 ) {
						$this->prep( $this->fields( $b ), 'cooking' );
					} elseif ( 'what processing changes' === $h3 ) {
						$this->effect( $this->fields( $b ) );
					}
					break;
				case 'F':
					$this->fact( $this->fields( $b ), 'quality', $sort );
					break;
				case 'G':
					$this->fact( $this->fields( $b ), 'research', $sort );
					break;
				case 'H':
					if ( 'safety and interactions' === $h3 ) {
						$this->fact( $this->fields( $b ), 'safety', $sort );
					} elseif ( '' === $h3 ) {
						$this->stages( $b );
					}
					break;
				case 'I':
					if ( 'servings and measures' === $h3 ) {
						$this->measure( $this->fields( $b ) );
					} elseif ( 0 === strpos( $h3, 'nutrient values' ) ) {
						$this->profiles( $b );
					} elseif ( 'nutrition notes' === $h3 ) {
						$this->fact( $this->fields( $b ), 'nutrition', $sort );
					}
					break;
				case 'J':
					$this->prep( $this->fields( $b ), 'storage' );
					break;
				case 'K':
					$this->names( $b );
					break;
			}
		}
		return array( 'batch' => $this->batch, 'notes' => array_values( array_unique( $this->notes ) ), 'food_id' => $this->fid, 'smap' => $this->smap, 'name' => $name, 'exists' => $this->exists );
	}

	private function sources( $b ) {
		$library = DD_Store::cct_all( 'dd_sources' );
		$by_url  = array();
		foreach ( $library as $s ) {
			if ( $s['url'] ) {
				$by_url[ strtolower( untrailingslashit( $s['url'] ) ) ] = $s['source_id'];
			}
		}
		$ids = wp_list_pluck( $library, 'source_id' );
		foreach ( $b['rows'] as $cells ) {
			if ( count( $cells ) < 9 ) {
				continue;
			}
			$c   = array_map( array( __CLASS__, 'txt' ), $cells );
			$num = strtoupper( preg_replace( '/\s+/', '', $c[0] ) );
			if ( ! preg_match( '/^S\d+$/', $num ) || '' === $c[1] ) {
				continue;
			}
			$url = '';
			$doi = '';
			foreach ( preg_split( '/\n+/', $c[4] ) as $l ) {
				$l = trim( $l );
				if ( preg_match( '/^https?:\/\/\S+/i', $l, $m ) && ! $url ) {
					$url = $m[0];
				} elseif ( preg_match( '/^(?:doi[:\s]*)?(10\.\S+)/i', $l, $m ) ) {
					$doi = $m[1];
				}
			}
			if ( ! $url && $doi ) {
				$url = 'https://doi.org/' . $doi;
			}
			$key = strtolower( untrailingslashit( $url ) );
			if ( $url && isset( $by_url[ $key ] ) ) {
				$this->smap[ $num ] = $by_url[ $key ]; // already in the library: reuse it, leave it as it is
				continue;
			}
			$id                 = $this->next( 'SRC', $ids );
			$this->smap[ $num ] = $id;
			if ( $url ) {
				$by_url[ $key ] = $id;
			}
			$type     = $this->code( 'sources.csv', 'source_type', $c[5] );
			$accessed = preg_match( '/^\d{4}-\d{2}-\d{2}$/', $c[8] ) ? $c[8] : current_time( 'Y-m-d' );
			$this->batch['sources.csv'][] = array(
				'_line' => 'docx-' . ( ++$this->line ), 'source_id' => $id, 'title' => $c[1], 'authors' => $c[2], 'publisher' => $c[3],
				'url' => $url, 'doi' => $doi, 'source_type' => $type, 'tier' => substr( preg_replace( '/\D/', '', $c[6] ), 0, 1 ),
				'year' => preg_replace( '/\D/', '', $c[7] ), 'accessed' => $accessed,
			);
		}
	}

	private function form( $f ) {
		$name = self::txt( $f['form name'] ?? '' );
		if ( '' === $name ) {
			return;
		}
		$id = $this->match( 'dd_forms', array( 'form_name' => $name ) );
		if ( ! $id ) {
			$id = $this->next( 'FORM', DD_Store::cct_ids( 'dd_forms', 'form_id' ) );
		}
		$this->forms[ strtolower( $name ) ] = $id;
		$this->row( 'forms.csv', array(
			'form_name'        => $name,
			'form_type'        => $this->code( 'forms.csv', 'form_type', self::ticked( $f['form type'] ?? array() )[0] ?? '' ),
			'is_main'          => self::yes( $f['main form'] ?? array() ),
			'description'      => self::txt( $f['description'] ?? '' ),
			'processing_level' => $this->code( 'forms.csv', 'processing_level', self::ticked( $f['processing level'] ?? array() )[0] ?? '' ),
			'image'            => $this->image( self::txt( $f['photo'] ?? '' ) ),
		), $id );
	}

	private function food( $by, $o ) {
		$f = $o;
		foreach ( $by['A'] ?? array() as $b ) {
			if ( 'introduction' === strtolower( $b['h3'] ) ) {
				$f = array_merge( $f, $this->fields( $b ) );
			}
		}
		foreach ( array( 'B', 'E', 'L' ) as $s ) {
			foreach ( $by[ $s ] ?? array() as $b ) {
				if ( '' === $b['h3'] ) {
					$f = array_merge( $f, $this->fields( $b ) );
				}
			}
		}
		$cat = self::txt( $f['category'] ?? '' );
		$cat_slug = '';
		if ( '' !== $cat && taxonomy_exists( 'food-category' ) ) {
			$t        = get_term_by( 'name', html_entity_decode( $cat ), 'food-category' ) ?: get_term_by( 'slug', sanitize_title( $cat ), 'food-category' );
			$cat_slug = $t ? $t->slug : '';
			if ( ! $t ) {
				$this->note( "Category \"$cat\" was not found; choose it in the food editor." );
			}
		}
		$all = array();
		foreach ( self::ticked( $f['allergens'] ?? array() ) as $a ) {
			$all[] = false !== stripos( $a, 'no major' ) ? 'none' : sanitize_title( str_replace( '/', ' ', $a ) );
		}
		$diet = array();
		foreach ( self::ticked( $f['dietary'] ?? array() ) as $d ) {
			if ( ! preg_match( '/^other:?\s*_*$/i', $d ) ) {
				$diet[] = sanitize_title( preg_replace( '/^other:\s*/i', '', $d ) );
			}
		}
		$made = array();
		foreach ( preg_split( '/[,\n]+/', self::txt( $f['made from'] ?? '' ) ) as $mf ) {
			$mf = trim( $mf );
			if ( '' === $mf ) {
				continue;
			}
			$hit = '';
			foreach ( DD_Store::map_all( 'food' ) as $sid => $m ) {
				if ( 0 === strcasecmp( get_the_title( $m->object_id ), $mf ) ) {
					$hit = $sid;
				}
			}
			if ( $hit ) {
				$made[] = $hit;
			} else {
				$this->note( "\"Made from\": no food called \"$mf\" yet." );
			}
		}
		$kp = array_filter( array_map( function ( $l ) {
			return trim( preg_replace( '/^[-•*]\s*/u', '', $l ) );
		}, (array) ( $f['key points'] ?? array() ) ), 'strlen' );
		$data = array(
			'post_title'          => self::txt( $f['name'] ?? '' ),
			'post_excerpt'        => self::txt( $f['short definition'] ?? '' ),
			'post_content'        => self::txt( $f['introduction'] ?? '' ),
			'category'            => $cat_slug,
			'dietary'             => implode( '|', $diet ),
			'allergens'           => implode( '|', $all ),
			'made_from'           => implode( '|', $made ),
			'featured_image'      => ( $img = $this->image( self::txt( $f['hero photo'] ?? '' ) ) ) ? $img : '',
			'dd_scientific_name'  => self::txt( $f['scientific name'] ?? '' ),
			'dd_family'           => self::txt( $f['family'] ?? '' ),
			'dd_food_kind'        => $this->code( 'foods.csv', 'dd_food_kind', self::ticked( $f['food kind'] ?? array() )[0] ?? '' ),
			'dd_origin'           => self::txt( $f['origin'] ?? '' ),
			'dd_key_points'       => implode( '|', $kp ),
			'dd_flavour_headline' => self::txt( $f['taste headline'] ?? '' ),
			'dd_taste'            => self::txt( $f['taste'] ?? '' ),
			'dd_aroma'            => self::txt( $f['aroma'] ?? '' ),
			'dd_texture'          => self::txt( $f['texture'] ?? '' ),
			'dd_look'             => self::txt( $f['colour and look'] ?? '' ),
			'dd_how_to_choose'    => self::txt( $f['how to choose'] ?? '' ),
			'dd_season'           => self::txt( $f['season'] ?? '' ),
			'dd_raw_or_cooked'    => $this->code( 'foods.csv', 'dd_raw_or_cooked', self::ticked( $f['raw or cooked'] ?? array() )[0] ?? '' ),
			'dd_raw_cooked_note'  => self::txt( $f['raw or cooked note'] ?? '' ),
			'dd_heat_sensitivity' => $this->code( 'foods.csv', 'dd_heat_sensitivity', self::ticked( $f['heat sensitivity'] ?? array() )[0] ?? '' ),
			'dd_heat_note'        => self::txt( $f['heat note'] ?? '' ),
			'seo_title'           => self::txt( $f['search title'] ?? '' ),
			'seo_description'     => self::txt( $f['search description'] ?? '' ),
			'focus_keyword'       => self::txt( $f['focus keywords'] ?? '' ),
		);
		$row = array( '_line' => 'food', 'dd_food_id' => $this->fid, 'post_status' => $this->exists ? get_post_status( DD_Store::map_get( 'food', $this->fid ) ) : 'draft' );
		foreach ( $data as $k => $v ) {
			if ( '' !== $v ) {
				$row[ $k ] = $v;
			}
		}
		$row['post_title'] = $data['post_title'];
		if ( ! isset( $row['post_excerpt'] ) ) {
			$row['post_excerpt'] = $this->exists ? get_post_field( 'post_excerpt', DD_Store::map_get( 'food', $this->fid ) ) : '';
		}
		$miss = array();
		$row  = DD_Editor::apply_writer_map( $row, $this->smap, $miss );
		foreach ( array_unique( $miss ) as $s ) {
			$this->note( "$s is used in the overview but is not in the sources list (section M)." );
		}
		$this->batch['foods.csv'] = array( $row );
	}

	private function topics( $labels ) {
		$map = array( 'blood sugar' => 'blood-sugar', 'diabetes' => 'blood-sugar', 'heart' => 'heart-health', 'cholesterol' => 'heart-health', 'blood pressure' => 'blood-pressure',
			'gut' => 'gut-health', 'digestion' => 'gut-health', 'weight' => 'weight', 'inflammation' => 'inflammation', 'bone' => 'bone-health', 'anaemia' => 'anaemia-iron',
			'iron' => 'anaemia-iron', 'immunity' => 'immunity', 'brain' => 'brain-mood', 'mood' => 'brain-mood', 'pain' => 'pain', 'women' => 'womens-health',
			'pregnancy' => 'pregnancy', 'child' => 'child-growth', 'skin' => 'skin', 'cancer' => 'cancer', 'liver' => 'liver-health', 'kidney' => 'kidney-health', 'sleep' => 'sleep', 'eye' => 'eye-health', "men's" => 'mens-health', 'men’s' => 'mens-health', 'thyroid' => 'thyroid' );
		$out = array();
		foreach ( $labels as $l ) {
			$l = preg_replace( '/^other:\s*/i', '', $l );
			if ( '' === trim( $l, " _" ) ) {
				continue;
			}
			$hit = '';
			foreach ( $map as $k => $slug ) {
				if ( false !== stripos( $l, $k ) ) {
					$hit = $slug;
					break;
				}
			}
			$out[] = $hit ? $hit : sanitize_title( $l );
		}
		return implode( '|', array_unique( $out ) );
	}

	private function applies( $labels ) {
		$out    = array();
		$stages = array_flip( array_map( 'strtolower', DD_Schema::life_stages() ) );
		foreach ( $labels as $l ) {
			$ll = strtolower( trim( $l ) );
			if ( isset( $stages[ $ll ] ) ) {
				$out[] = $stages[ $ll ];
			} elseif ( false !== strpos( $ll, 'blood thin' ) ) {
				$out[] = 'blood-thinners';
			} elseif ( false !== strpos( $ll, 'diabetes' ) ) {
				$out[] = 'diabetes-medicines';
			} elseif ( false !== strpos( $ll, 'liver' ) ) {
				$out[] = 'liver-disease';
			} elseif ( false !== strpos( $ll, 'kidney' ) ) {
				$out[] = 'kidney-disease';
			} elseif ( false !== strpos( $ll, 'allerg' ) ) {
				$out[] = 'allergy';
			} elseif ( '' !== trim( preg_replace( '/^other:\s*/i', '', $ll ), ' _' ) ) {
				$out[] = sanitize_title( preg_replace( '/^other:\s*/i', '', $ll ) );
			}
		}
		return implode( '|', array_unique( $out ) );
	}

	private function fact( $f, $kind, &$sort ) {
		$head = self::txt( $f['question'] ?? $f['finding (heading)'] ?? $f['fact'] ?? $f['use'] ?? $f['note'] ?? '' );
		if ( '' === $head ) {
			return;
		}
		$type = array(
			'faq' => 'faq', 'uses' => 'culinary_use', 'safety' => 'safety', 'nutrition' => 'nutrition',
		)[ $kind ] ?? '';
		if ( ! $type ) {
			$t = strtolower( implode( ' ', self::ticked( $f['type'] ?? array() ) ) );
			if ( 'background' === $kind ) {
				$type = false !== strpos( $t, 'other' ) ? 'other' : 'description';
			} elseif ( 'research' === $kind ) {
				$type = false !== strpos( $t, 'traditional' ) ? 'traditional_use' : 'research';
			} else {
				$type = false !== strpos( $t, 'adulter' ) ? 'adulteration' : ( false !== strpos( $t, 'contamin' ) ? 'contamination' : 'quality' );
			}
		}
		$sort[ $kind ] = ( $sort[ $kind ] ?? 0 ) + 10;
		$scope   = '';
		$country = '';
		$where   = self::txt( $f['where it applies'] ?? '' );
		if ( preg_match( '/\b([A-Z]{2})\b/', $where, $m ) ) {
			$scope   = 'country';
			$country = $m[1];
		} elseif ( '' !== $where ) {
			$scope = $this->code( 'facts.csv', 'scope', $where );
		}
		$data = array(
			'fact_type'     => $type,
			'headline'      => $head,
			'summary'       => self::txt( $f['short answer'] ?? $f['in short'] ?? $f['how to use it'] ?? '' ),
			'body'          => self::txt( $f['full explanation'] ?? $f['more detail'] ?? '' ),
			'limitations'   => self::txt( $f['limits'] ?? '' ),
			'evidence_type' => $this->code( 'facts.csv', 'evidence_type', self::ticked( $f['evidence type'] ?? array() )[0] ?? ( 'traditional_use' === $type ? 'Traditional use' : '' ) ),
			'topics'        => $this->topics( self::ticked( $f['health topics'] ?? array() ) ),
			'applies_to'    => $this->applies( self::ticked( $f['who should take care'] ?? array() ) ),
			'use_tags'      => implode( '|', array_map( function ( $t ) {
				return sanitize_title( preg_replace( '/^other:\s*/i', '', $t ) );
			}, array_filter( self::ticked( $f['use tags'] ?? array() ), function ( $t ) {
				return '' !== trim( preg_replace( '/^other:\s*/i', '', $t ), ' _' );
			} ) ) ),
			'image'         => $this->image( self::txt( $f['photo'] ?? '' ) ),
			'scope'         => $scope,
			'country'       => $country,
			'form_id'       => $this->form_id( self::txt( $f['applies to form'] ?? '' ) ),
			'source_ids'    => self::txt( $f['sources'] ?? '' ),
			'sort_order'    => (string) $sort[ $kind ],
		);
		$this->row( 'facts.csv', $data, $this->match( 'dd_facts', array( 'fact_type' => $type, 'headline' => $head ) ) );
	}

	private function variety( $f ) {
		$name = self::txt( $f['name'] ?? '' );
		if ( '' === $name ) {
			return;
		}
		$this->row( 'varieties.csv', array(
			'name' => $name, 'scientific_name' => self::txt( $f['scientific name'] ?? '' ), 'image' => $this->image( self::txt( $f['photo'] ?? '' ) ),
			'taste' => self::txt( $f['taste'] ?? '' ), 'aroma' => self::txt( $f['aroma'] ?? '' ), 'texture' => self::txt( $f['texture'] ?? '' ),
			'look' => self::txt( $f['look'] ?? '' ), 'notes' => self::txt( $f['notes'] ?? '' ), 'source_ids' => self::txt( $f['sources'] ?? '' ),
		), $this->match( 'dd_varieties', array( 'name' => $name ) ) );
	}

	private function prep( $f, $kind ) {
		$head = self::txt( $f['step'] ?? $f['heading'] ?? '' );
		if ( '' === $head ) {
			return;
		}
		$t    = strtolower( implode( ' ', self::ticked( $f['type'] ?? array() ) ) );
		$type = 'storage' === $kind
			? ( false !== strpos( $t, 'spoil' ) ? 'spoilage' : ( false !== strpos( $t, 'ripe' ) ? 'ripeness' : 'storage' ) )
			: ( false !== strpos( $t, 'cook' ) ? 'cooking' : ( false !== strpos( $t, 'handl' ) ? 'handling' : 'preparation' ) );
		self::time( self::txt( $f['time'] ?? $f['keeps for'] ?? '' ), $min, $max, $unit );
		$this->row( 'prep.csv', array(
			'type' => $type, 'headline' => $head, 'instructions' => self::txt( $f['instructions'] ?? '' ),
			'prep_condition' => $this->code( 'prep.csv', 'prep_condition', self::ticked( $f['where'] ?? array() )[0] ?? '' ),
			'time_min' => $min, 'time_max' => $max, 'time_unit' => $unit,
			'temp_c' => preg_replace( '/[^\d.\-]/', '', self::txt( $f['temperature (°c)'] ?? $f['temperature'] ?? '' ) ),
			'form_id' => $this->form_id( self::txt( $f['applies to form'] ?? '' ) ), 'source_ids' => self::txt( $f['sources'] ?? '' ),
		), $this->match( 'dd_prep', array( 'type' => $type, 'headline' => $head ) ) );
	}

	private function effect( $f ) {
		$head = self::txt( $f['effect'] ?? '' );
		if ( '' === $head ) {
			return;
		}
		$this->row( 'effects.csv', array(
			'process' => $this->code( 'effects.csv', 'process', self::ticked( $f['process'] ?? array() )[0] ?? '' ),
			'affects' => self::txt( $f['affects'] ?? '' ),
			'direction' => $this->code( 'effects.csv', 'direction', self::ticked( $f['direction'] ?? array() )[0] ?? '' ),
			'headline' => $head, 'size' => self::txt( $f['size of effect'] ?? '' ), 'note' => self::txt( $f['note'] ?? '' ),
			'form_id' => $this->form_id( self::txt( $f['applies to form'] ?? '' ) ), 'source_ids' => self::txt( $f['sources'] ?? '' ),
		), $this->match( 'dd_effects', array( 'headline' => $head ) ) );
	}

	private function measure( $f ) {
		$name = self::txt( $f['measure'] ?? '' );
		if ( '' === $name ) {
			return;
		}
		$w    = self::txt( $f['weight'] ?? '' );
		$form = $this->form_id( self::txt( $f['applies to form'] ?? '' ) );
		$this->row( 'measures.csv', array(
			'form_id' => $form, 'measure_name' => $name,
			'quantity' => preg_match( '/(\d+(?:[.,]\d+)?)/', $w, $m ) ? str_replace( ',', '.', $m[1] ) : '',
			'unit' => preg_match( '/\bml\b/i', $w ) ? 'ml' : 'g',
			'is_serving' => self::yes( $f['realistic serving'] ?? array() ), 'note' => self::txt( $f['note'] ?? '' ),
			'source_ids' => self::txt( $f['sources'] ?? '' ),
		), $this->match( 'dd_measures', array( 'form_id' => $form, 'measure_name' => $name ) ) );
	}

	private function profiles( $b ) {
		$by_label = array();
		foreach ( DD_Schema::nutrients() as $n ) {
			$by_label[ self::norm( $n['label'] ) ] = $n['col'];
		}
		$cols = array( array(), array() );
		foreach ( $b['rows'] as $i => $cells ) {
			$c = array_map( array( __CLASS__, 'txt' ), $cells );
			if ( count( $c ) < 3 ) {
				continue; // group heading rows
			}
			$label = self::norm( $c[0] );
			$vals  = array_slice( $c, -2 );
			if ( 0 === $i && 'nutrient' === $label ) {
				continue;
			}
			foreach ( array( 0, 1 ) as $k ) {
				$v = trim( $vals[ $k ] );
				if ( '' === $v || preg_match( '/^form [12]$/i', $v ) ) {
					continue;
				}
				if ( 'form' === $label ) {
					$cols[ $k ]['form'] = $v;
				} elseif ( 'data status' === $label ) {
					$cols[ $k ]['data_status'] = $this->code( 'profiles.csv', 'data_status', $v );
				} elseif ( 0 === strpos( $label, 'dataset' ) ) {
					$cols[ $k ]['dataset_code'] = $v;
				} elseif ( 'sources' === $label ) {
					$cols[ $k ]['source_ids'] = $v;
				} elseif ( 0 === strpos( $label, 'glycaemic' ) || 0 === strpos( $label, 'gi' ) ) {
					$cols[ $k ]['gi'] = preg_replace( '/[^\d.]/', '', $v );
				} elseif ( isset( $by_label[ $label ] ) ) {
					$num = str_replace( ',', '', $v );
					if ( is_numeric( $num ) ) {
						$cols[ $k ][ $by_label[ $label ] ] = $num;
					} else {
						$this->note( "Nutrient value \"$v\" for {$c[0]} is not a number; left out." );
					}
				}
			}
		}
		foreach ( $cols as $p ) {
			if ( empty( $p['form'] ) ) {
				continue;
			}
			$form = $this->form_id( $p['form'] );
			if ( ! $form ) {
				continue;
			}
			unset( $p['form'] );
			if ( ! array_diff( array_keys( $p ), array( 'data_status' ) ) ) {
				continue; // a column with only its form name filled in: no profile for that form yet
			}
			$p = array_merge( array( 'form_id' => $form, 'basis' => 'per_100g', 'data_status' => 'published_dataset' ), $p );
			// A profile is one dataset. When the document names its dataset, nutrients left blank
			// are cleared, so values from an earlier dataset never mix with the new one.
			$keep = empty( $p['dataset_code'] ) ? array() : array_column( DD_Schema::nutrients(), 'col' );
			$this->row( 'profiles.csv', $p, $this->match( 'dd_profiles', array( 'form_id' => $form ) ), $keep );
		}
	}

	private function stages( $b ) {
		$stages = array();
		foreach ( DD_Schema::life_stages() as $k => $l ) {
			$stages[ self::norm( $l ) ] = $k;
		}
		foreach ( $b['rows'] as $cells ) {
			if ( count( $cells ) < 4 ) {
				continue;
			}
			$stage = $stages[ self::norm( self::txt( $cells[0] ) ) ] ?? '';
			if ( ! $stage ) {
				continue;
			}
			$advice = array_map( 'rtrim', (array) $cells[2] );
			while ( $advice && '' === trim( $advice[0] ) ) {
				array_shift( $advice );
			}
			if ( ! $advice ) {
				continue;
			}
			$status = self::ticked( $cells[1] )[0] ?? '';
			$this->row( 'life_stages.csv', array(
				'life_stage' => $stage, 'status' => $this->code( 'life_stages.csv', 'status', $status ?: 'Fine' ),
				'headline' => trim( array_shift( $advice ) ), 'note' => self::txt( $advice ), // the note keeps its lines, so "- " lists show as lists 'source_ids' => self::txt( $cells[3] ),
			), $this->match( 'dd_life_stages', array( 'life_stage' => $stage ) ) );
		}
	}

	private function names( $b ) {
		foreach ( $b['rows'] as $i => $cells ) {
			if ( count( $cells ) < 6 ) {
				continue;
			}
			$c = array_map( array( __CLASS__, 'txt' ), $cells );
			if ( '' === $c[0] || 0 === stripos( $c[0], 'name (' ) || 'name' === strtolower( $c[0] ) ) {
				continue;
			}
			$note = array();
			$src  = array();
			foreach ( preg_split( '/\n+/', $c[5] ) as $l ) {
				if ( preg_match( '/^\s*(S\d+|SRC-\d{6})(\s*[,;|]\s*(S\d+|SRC-\d{6}))*\s*$/i', $l ) ) {
					$src[] = $l;
				} elseif ( '' !== trim( $l ) ) {
					$note[] = trim( $l );
				}
			}
			$lang = strtolower( trim( $c[1] ) );
			$this->row( 'names.csv', array(
				'name' => $c[0], 'language' => $lang, 'country' => preg_match( '/\b([A-Za-z]{2})\b/', $c[2], $cc ) ? strtoupper( $cc[1] ) : '',
				'name_type' => $this->code( 'names.csv', 'name_type', $c[3] ?: 'Common' ),
				'is_preferred' => 0 === stripos( $c[4], 'y' ) ? 'yes' : ( '' !== $c[4] ? 'no' : '' ),
				'note' => implode( ' ', $note ), 'source_ids' => implode( ',', $src ),
			), $this->match( 'dd_names', array( 'name' => $c[0], 'language' => $lang ) ) );
		}
	}
}
