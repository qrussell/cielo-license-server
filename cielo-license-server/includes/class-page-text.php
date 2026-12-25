<?php
/**
 * Reads a product page's text (product-page.md or readme.txt) into plain parts, and
 * writes them out as HTML or as editor blocks.
 *
 * The text comes from a repository and ends up on a public page, so nothing in it is
 * trusted: every character is escaped first, and only the marks listed below become
 * HTML. HTML tags in the text show as text, shortcodes never run, links are http(s)
 * or mailto only, and pictures only come from the files the caller hands in.
 *
 * Understood: # headings, paragraphs, - or * or 1. lists (nested), **bold**, *italic*,
 * `code`, ``` blocks, > quotes, tables, [links](https://…), ![pictures](path).
 *
 * @package Cielo_License_Server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CLS_Page_Text {

	/** Valid UTF-8 with \n line ends, no byte order mark, no control characters. */
	public static function clean( $text ) {
		// Broken bytes become "\u{FFFD}"; everything else comes back as it was.
		$text = htmlspecialchars_decode( htmlspecialchars( (string) $text, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' ), ENT_NOQUOTES );
		$text = str_replace( array( "\xEF\xBB\xBF", "\r\n", "\r" ), array( '', "\n", "\n" ), $text );
		return (string) preg_replace( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $text );
	}

	/**
	 * A WordPress readme.txt as product-page.md text: its short description, Description,
	 * Screenshots (screenshot-1.png and on, in .wordpress-org/) and FAQ. The rest, such as
	 * the installation steps and the changelog, is left out.
	 *
	 * @param string   $text  readme.txt.
	 * @param string[] $shots Screenshot number => path in the repo.
	 */
	public static function from_readme( $text, array $shots = array() ) {
		$parts    = preg_split( '/^==[ \t]*([^=\n].*?)[ \t]*==[ \t]*$/m', self::clean( $text ), -1, PREG_SPLIT_DELIM_CAPTURE );
		$sections = array();
		for ( $i = 1; $i + 1 < count( $parts ); $i += 2 ) {
			$sections[ strtolower( trim( $parts[ $i ] ) ) ] = trim( $parts[ $i + 1 ] );
		}
		// The short description: the first paragraph after the header lines.
		$head = preg_split( '/\n[ \t]*\n/', trim( preg_replace( '/^===.*===[ \t]*$/m', '', $parts[0] ) ), 2 );
		$out  = "---\ntagline: " . trim( preg_replace( '/\s+/', ' ', isset( $head[1] ) ? $head[1] : '' ) ) . "\n---\n";
		$sub  = function ( $body, $mark ) {
			return preg_replace( '/^=[ \t]*([^=\n].*?)[ \t]*=[ \t]*$/m', $mark . ' $1', $body );
		};
		if ( isset( $sections['description'] ) ) {
			$out .= "\n" . $sub( $sections['description'], '##' ) . "\n";
		}
		$captions = array();
		if ( isset( $sections['screenshots'] ) && preg_match_all( '/^[ \t]*(\d+)\.[ \t]+(.+)$/m', $sections['screenshots'], $m, PREG_SET_ORDER ) ) {
			foreach ( $m as $line ) {
				$captions[ (int) $line[1] ] = str_replace( array( '[', ']', '`', '**' ), '', trim( $line[2] ) );
			}
		}
		if ( $shots ) {
			ksort( $shots );
			$out .= "\n## Screenshots\n";
			foreach ( $shots as $n => $path ) {
				$out .= "\n![" . ( isset( $captions[ $n ] ) ? $captions[ $n ] : '' ) . '](' . $path . ")\n";
			}
		}
		foreach ( array( 'frequently asked questions', 'faq' ) as $faq ) {
			if ( isset( $sections[ $faq ] ) ) {
				$out .= "\n## Frequently asked questions\n\n" . $sub( $sections[ $faq ], '###' ) . "\n";
				break;
			}
		}
		return $out;
	}

	/**
	 * The parts of a page.
	 *
	 * @param string $text product-page.md.
	 * @return array { fields: name => value, sections: [ { kind: text|features|shots|faq, title, blocks } ] }
	 */
	public static function parse( $text ) {
		$text   = self::clean( $text );
		$fields = array();
		if ( preg_match( '/\A\s*---[ \t]*\n(.*?)\n---[ \t]*(?:\n|\z)/s', $text, $m ) ) {
			$text = substr( $text, strlen( $m[0] ) );
			foreach ( explode( "\n", $m[1] ) as $line ) {
				if ( preg_match( '/^([A-Za-z_-]+):[ \t]*(.*)$/', $line, $f ) ) {
					$fields[ strtolower( $f[1] ) ] = trim( preg_replace( '/^(["\'])(.*)\1$/', '$2', trim( $f[2] ) ) );
				}
			}
		}
		$text     = (string) preg_replace( '/<!--.*?-->/s', '', $text );
		$sections = array();
		$section  = array(
			'kind'   => 'text',
			'title'  => '',
			'blocks' => array(),
		);
		foreach ( self::blocks( explode( "\n", $text ) ) as $block ) {
			if ( 'heading' === $block['type'] && 1 === $block['level'] ) {
				continue; // The page has its own title.
			}
			if ( 'heading' === $block['type'] && 2 === $block['level'] ) {
				$sections[] = $section;
				$section    = array(
					'kind'   => self::kind( $block['text'] ),
					'title'  => $block['text'],
					'blocks' => array(),
				);
				continue;
			}
			$section['blocks'][] = $block;
		}
		$sections[] = $section;
		return array(
			'fields'   => $fields,
			'sections' => array_values(
				array_filter(
					$sections,
					function ( $section ) {
						return (bool) $section['blocks'];
					}
				)
			),
		);
	}

	private static function kind( $title ) {
		$title = strtolower( trim( $title, " \t:.?!" ) );
		$kinds = array(
			'features'                   => 'features',
			'key features'               => 'features',
			'highlights'                 => 'features',
			'screenshots'                => 'shots',
			'faq'                        => 'faq',
			'questions'                  => 'faq',
			'frequently asked questions' => 'faq',
		);
		return isset( $kinds[ $title ] ) ? $kinds[ $title ] : 'text';
	}

	/** The paths of every picture the text uses, in order. */
	public static function pictures( array $page ) {
		$paths = array();
		foreach ( $page['sections'] as $section ) {
			foreach ( $section['blocks'] as $block ) {
				if ( 'picture' === $block['type'] ) {
					$paths[] = $block['path'];
				}
			}
		}
		return array_values( array_unique( $paths ) );
	}

	/* ---------- Reading ---------- */

	const ITEM = '/^([ \t]*)([-*+]|\d{1,3}[.)])[ \t]+(.*)$/';

	/** Lines of text as blocks: heading, para, list, quote, code, table, picture. */
	private static function blocks( array $lines ) {
		$out  = array();
		$para = array();
		$end  = function () use ( &$out, &$para ) {
			if ( $para ) {
				$out[] = array(
					'type' => 'para',
					'text' => implode( "\n", $para ),
				);
				$para  = array();
			}
		};
		$count = count( $lines );
		for ( $i = 0; $i < $count; $i++ ) {
			$line = rtrim( $lines[ $i ] );
			$bare = trim( $line );
			if ( '' === $bare ) {
				$end();
			} elseif ( 0 === strpos( $bare, '```' ) ) {
				$end();
				$code = array();
				while ( ++$i < $count && 0 !== strpos( trim( $lines[ $i ] ), '```' ) ) {
					$code[] = rtrim( $lines[ $i ] );
				}
				$out[] = array(
					'type' => 'code',
					'text' => implode( "\n", $code ),
				);
			} elseif ( preg_match( '/^(#{1,6})[ \t]+(.+?)[ \t#]*$/', $bare, $m ) ) {
				$end();
				$out[] = array(
					'type'  => 'heading',
					'level' => strlen( $m[1] ),
					'text'  => $m[2],
				);
			} elseif ( preg_match( '/^(?:!\[[^\]\n]*\]\([^)\n]+\)[ \t]*)+$/', $bare ) ) {
				$end();
				preg_match_all( '/!\[([^\]\n]*)\]\([ \t]*<?([^)\s>]+)>?[^)\n]*\)/', $bare, $m, PREG_SET_ORDER );
				foreach ( $m as $picture ) {
					$out[] = array(
						'type' => 'picture',
						'path' => $picture[2],
						'alt'  => trim( $picture[1] ),
					);
				}
			} elseif ( preg_match( '/^([-*_])[ \t]*(?:\1[ \t]*){2,}$/', $bare ) ) {
				$end(); // A line across the page: sections are apart as it is.
			} elseif ( preg_match( self::ITEM, $line ) ) {
				$end();
				$rows = array();
				for ( ; $i < $count; $i++ ) {
					$next = rtrim( $lines[ $i ] );
					if ( preg_match( self::ITEM, $next, $m ) ) {
						$rows[] = array( strlen( str_replace( "\t", '    ', $m[1] ) ), ctype_digit( $m[2][0] ), $m[3] );
					} elseif ( '' !== trim( $next ) && ( preg_match( '/^[ \t]/', $next ) || '' !== trim( $lines[ $i - 1 ] ) ) && ! preg_match( '/^[ \t]*(?:#{1,6}[ \t]|```|!\[)/', $next ) ) {
						$rows[ count( $rows ) - 1 ][2] .= "\n" . trim( $next );
					} elseif ( '' !== trim( $next ) || ! isset( $lines[ $i + 1 ] ) || ! preg_match( self::ITEM, $lines[ $i + 1 ] ) ) {
						break; // An empty line ends the list, unless another item follows.
					}
				}
				$i--;
				$at    = 0;
				$out[] = self::items( $rows, $at );
			} elseif ( '>' === $bare[0] ) {
				$end();
				$quote = array();
				for ( ; $i < $count && '' !== trim( $lines[ $i ] ) && '>' === trim( $lines[ $i ] )[0]; $i++ ) {
					$quote[] = trim( substr( trim( $lines[ $i ] ), 1 ) );
				}
				$i--;
				$out[] = array(
					'type' => 'quote',
					'text' => implode( "\n", $quote ),
				);
			} elseif ( '|' === $bare[0] && isset( $lines[ $i + 1 ] ) && preg_match( '/^\|?[ \t]*:?-+:?[ \t]*(\|[ \t]*:?-+:?[ \t]*)*\|?$/', trim( $lines[ $i + 1 ] ) ) ) {
				$end();
				$rows = array( self::cells( $bare ) );
				for ( $i += 2; $i < $count && 0 === strpos( trim( $lines[ $i ] ), '|' ); $i++ ) {
					$rows[] = array_slice( array_pad( self::cells( trim( $lines[ $i ] ) ), count( $rows[0] ), '' ), 0, count( $rows[0] ) );
				}
				$i--;
				$out[] = array(
					'type' => 'table',
					'rows' => $rows,
				);
			} else {
				$para[] = $bare;
			}
		}
		$end();
		return $out;
	}

	private static function cells( $line ) {
		return array_map( 'trim', explode( '|', trim( $line, "| \t" ) ) );
	}

	/** List rows [ indent, numbered, text ] as a list whose items can hold a list, three deep. */
	private static function items( array $rows, &$at, $depth = 1 ) {
		$indent = $rows[ $at ][0];
		$list   = array(
			'type'     => 'list',
			'numbered' => $rows[ $at ][1],
			'items'    => array(),
		);
		while ( isset( $rows[ $at ] ) ) {
			if ( $rows[ $at ][0] < $indent && $depth > 1 ) {
				break;
			}
			if ( $rows[ $at ][0] > $indent + 1 && $list['items'] && $depth < 3 ) {
				$list['items'][ count( $list['items'] ) - 1 ]['list'] = self::items( $rows, $at, $depth + 1 );
				continue;
			}
			$list['items'][] = array(
				'text' => $rows[ $at ][2],
				'list' => null,
			);
			$at++;
		}
		return $list;
	}

	/* ---------- Writing ---------- */

	/** Escapes text; "[" too, so no shortcode in it can ever run. */
	public static function esc( $text ) {
		return str_replace( array( '[', ']' ), array( '&#91;', '&#93;' ), esc_html( $text ) );
	}

	/** A web or mail address, or ''. */
	public static function link( $url ) {
		return preg_match( '#^(?:https?://|mailto:)[^\s"<>]+$#i', (string) $url ) ? esc_url( $url, array( 'http', 'https', 'mailto' ) ) : '';
	}

	/** One line or paragraph as HTML: bold, italic, code and links. */
	public static function inline( $text ) {
		$kept = array();
		$keep = function ( $html ) use ( &$kept ) {
			$kept[] = $html;
			return "\x01" . ( count( $kept ) - 1 ) . "\x02"; // Never in the text: clean() takes control characters out.
		};
		$text = (string) preg_replace_callback(
			'/`([^`\n]+)`/',
			function ( $m ) use ( $keep ) {
				return $keep( '<code>' . self::esc( $m[1] ) . '</code>' );
			},
			(string) $text
		);
		// A picture inside a sentence: its description.
		$text = (string) preg_replace( '/!\[([^\]\n]*)\]\([^)\n]*\)/', '$1', $text );
		$text = (string) preg_replace_callback(
			'/\[([^\[\]\n]+)\]\([ \t]*<?([^)\s>]+)>?[^)\n]*\)/',
			function ( $m ) use ( $keep ) {
				$url = self::link( $m[2] );
				// An address inside the repo means nothing here: only the words stay.
				return '' === $url ? $m[1] : $keep( '<a href="' . $url . '">' ) . $m[1] . $keep( '</a>' );
			},
			$text
		);
		$text = (string) preg_replace_callback(
			'#<?\b(https?://[^\s<>"\x01\x02]*[^\s<>"\x01\x02.,;:!?)\]\'*_])>?#i',
			function ( $m ) use ( $keep ) {
				$url = self::link( $m[1] );
				return '' === $url ? $m[0] : $keep( '<a href="' . $url . '">' . self::esc( $m[1] ) . '</a>' );
			},
			$text
		);
		$text = self::esc( $text );
		$text = (string) preg_replace( '/\*\*(?=\S)(.+?)(?<=\S)\*\*/s', '<strong>$1</strong>', $text );
		$text = (string) preg_replace( '/(?<![\w*])\*(?=[^\s*])([^*]+?)(?<=\S)\*(?![\w*])/s', '<em>$1</em>', $text );
		$text = (string) preg_replace_callback(
			'/\x01(\d+)\x02/',
			function ( $m ) use ( $kept ) {
				return $kept[ (int) $m[1] ];
			},
			$text
		);
		// Marks that cross each other ("**a [b** c](…)") would leave tags open.
		return str_replace( "\n", ' ', force_balance_tags( $text ) );
	}

	/** Text only: for alt texts and excerpts. */
	public static function plain( $text ) {
		return trim( html_entity_decode( wp_strip_all_tags( self::inline( self::clean( $text ) ) ), ENT_QUOTES, 'UTF-8' ) );
	}

	/**
	 * One block as HTML, or as an editor block with its comments.
	 *
	 * @param array    $block   From parse().
	 * @param callable $picture Path => { url, width, height, id? } or null.
	 * @param bool     $editor  For the block editor.
	 */
	public static function block( array $block, $picture, $editor = false ) {
		$wrap = function ( $name, $html, $attrs = array() ) use ( $editor ) {
			return $editor ? '<!-- wp:' . $name . ( $attrs ? ' ' . serialize_block_attributes( $attrs ) : '' ) . " -->\n" . $html . "\n<!-- /wp:" . $name . " -->\n\n" : $html . "\n";
		};
		switch ( $block['type'] ) {
			case 'heading':
				$level = min( 6, max( 3, $block['level'] ) );
				return $wrap( 'heading', '<h' . $level . ( $editor ? ' class="wp-block-heading"' : '' ) . '>' . self::inline( $block['text'] ) . '</h' . $level . '>', array( 'level' => $level ) );
			case 'para':
				return $wrap( 'paragraph', '<p>' . self::inline( $block['text'] ) . '</p>' );
			case 'quote':
				return $wrap( 'quote', '<blockquote' . ( $editor ? ' class="wp-block-quote"' : '' ) . '>' . trim( $wrap( 'paragraph', '<p>' . self::inline( $block['text'] ) . '</p>' ) ) . '</blockquote>' );
			case 'code':
				return $wrap( 'code', '<pre' . ( $editor ? ' class="wp-block-code"' : '' ) . '><code>' . self::esc( $block['text'] ) . '</code></pre>' );
			case 'table':
				$html = '<table' . ( $editor ? ' class="has-fixed-layout"' : '' ) . '><thead><tr>';
				foreach ( $block['rows'][0] as $cell ) {
					$html .= '<th>' . self::inline( $cell ) . '</th>';
				}
				$html .= '</tr></thead><tbody>';
				foreach ( array_slice( $block['rows'], 1 ) as $row ) {
					$html .= '<tr><td>' . implode( '</td><td>', array_map( array( __CLASS__, 'inline' ), $row ) ) . '</td></tr>';
				}
				return $wrap( 'table', '<figure class="' . ( $editor ? 'wp-block-table' : 'cls-table' ) . '">' . $html . '</tbody></table></figure>' );
			case 'list':
				return self::list_html( $block, $wrap, $editor );
			case 'picture':
				$file = $picture( $block['path'] );
				if ( ! $file ) {
					return '';
				}
				$alt  = esc_attr( str_replace( array( '[', ']' ), array( '(', ')' ), self::plain( $block['alt'] ) ) );
				$id   = $editor && ! empty( $file['id'] ) ? (int) $file['id'] : 0;
				$size = $editor ? '' : ' width="' . (int) $file['width'] . '" height="' . (int) $file['height'] . '" loading="lazy"';
				$img  = '<img src="' . esc_url( $file['url'] ) . '" alt="' . $alt . '"' . ( $id ? ' class="wp-image-' . $id . '"' : '' ) . $size . ( $editor ? '/>' : '>' );
				if ( ! $editor ) {
					$img = '<a href="' . esc_url( $file['url'] ) . '">' . $img . '</a>';
				}
				$caption = '' !== $block['alt'] ? '<figcaption' . ( $editor ? ' class="wp-element-caption"' : '' ) . '>' . self::inline( $block['alt'] ) . '</figcaption>' : '';
				return $wrap( 'image', '<figure' . ( $editor ? ' class="wp-block-image size-full"' : '' ) . '>' . $img . $caption . '</figure>', $id ? array( 'id' => $id, 'sizeSlug' => 'full', 'linkDestination' => 'none' ) : array() );
		}
		return '';
	}

	private static function list_html( array $list, $wrap, $editor ) {
		$tag  = $list['numbered'] ? 'ol' : 'ul';
		$html = '<' . $tag . ( $editor ? ' class="wp-block-list"' : '' ) . '>';
		foreach ( $list['items'] as $item ) {
			$html .= rtrim( $wrap( 'list-item', '<li>' . self::inline( $item['text'] ) . ( $item['list'] ? rtrim( self::list_html( $item['list'], $wrap, $editor ) ) : '' ) . '</li>' ) );
		}
		return $wrap( 'list', $html . '</' . $tag . '>', $list['numbered'] ? array( 'ordered' => true ) : array() );
	}

	/** Several blocks one after the other. */
	public static function html( array $blocks, $picture, $editor = false ) {
		$out = '';
		foreach ( $blocks as $block ) {
			$out .= self::block( $block, $picture, $editor );
		}
		return $out;
	}
}
