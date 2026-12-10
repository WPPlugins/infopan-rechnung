<?php
/**
 * Small PDF writer (A4, Helvetica, WinAnsi encoding, JPEG images). No external library, no remote resources.
 *
 * @package Infopan_Rechnung
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * PDF writer.
 */
class Infopan_Rechnung_PDF {

	/** @var array Finished pages (list of content operators). */
	private $pages = array();

	/** @var array Current page. */
	private $current = array();

	/** @var array Images by key. */
	private $images = array();

	/** @var int Image counter. */
	private $image_counter = 0;

	/** @var string Document title (PDF metadata). */
	private $title = '';

	/**
	 * Set the document title.
	 *
	 * @param string $title Title.
	 */
	public function set_title( $title ) {
		$this->title = (string) $title;
	}

	/**
	 * Start a new page.
	 */
	public function add_page() {
		if ( ! empty( $this->current ) ) {
			$this->pages[] = $this->current;
		}
		$this->current = array();
	}

	/**
	 * Text at x/y (points, origin bottom left).
	 *
	 * @param float  $x    X.
	 * @param float  $y    Y.
	 * @param string $text Text (UTF-8).
	 * @param float  $size Font size.
	 * @param bool   $bold Bold.
	 */
	public function text( $x, $y, $text, $size = 10, $bold = false ) {
		$this->current[] = sprintf( 'BT /%s %.2F Tf %.2F %.2F Td (%s) Tj ET', $bold ? 'F2' : 'F1', $size, $x, $y, $this->escape( $this->clean( $text ) ) );
	}

	/**
	 * Right-aligned text; $x is the right edge.
	 *
	 * @param float  $x    Right edge.
	 * @param float  $y    Y.
	 * @param string $text Text.
	 * @param float  $size Size.
	 * @param bool   $bold Bold.
	 */
	public function text_right( $x, $y, $text, $size = 10, $bold = false ) {
		$this->text( $x - $this->text_width( $text, $size, $bold ), $y, $text, $size, $bold );
	}

	/**
	 * Text width in points (Helvetica metrics).
	 *
	 * @param string $text Text.
	 * @param float  $size Size.
	 * @param bool   $bold Bold.
	 * @return float
	 */
	public function text_width( $text, $size = 10, $bold = false ) {
		static $w = null;
		if ( null === $w ) {
			$w = array_combine( range( 32, 126 ), array( 278, 278, 355, 556, 556, 889, 667, 191, 333, 333, 389, 584, 278, 333, 278, 278, 556, 556, 556, 556, 556, 556, 556, 556, 556, 556, 278, 278, 584, 584, 584, 556, 1015, 667, 667, 722, 722, 667, 611, 778, 722, 278, 500, 667, 556, 833, 722, 778, 667, 778, 722, 667, 611, 722, 667, 944, 667, 667, 611, 278, 278, 278, 469, 556, 333, 556, 556, 500, 556, 556, 278, 556, 556, 222, 222, 500, 222, 833, 556, 556, 556, 556, 333, 500, 278, 556, 500, 722, 500, 500, 500, 334, 260, 334, 584 ) );
		}
		$s     = $this->clean( $text );
		$total = 0;
		$len   = strlen( $s );
		for ( $i = 0; $i < $len; $i++ ) {
			$o = ord( $s[ $i ] );
			if ( isset( $w[ $o ] ) ) {
				$total += $w[ $o ];
			} elseif ( 0xDF === $o ) {
				$total += 611;
			} elseif ( $o >= 0xC0 && $o <= 0xDE ) {
				$total += 700;
			} else {
				$total += 556;
			}
		}
		return $total * $size / 1000 * ( $bold ? 1.06 : 1 );
	}

	/**
	 * Line.
	 *
	 * @param float $x1 X1.
	 * @param float $y1 Y1.
	 * @param float $x2 X2.
	 * @param float $y2 Y2.
	 */
	public function line( $x1, $y1, $x2, $y2 ) {
		$this->current[] = sprintf( '%.2F %.2F m %.2F %.2F l S', $x1, $y1, $x2, $y2 );
	}

	/**
	 * Stroke color.
	 *
	 * @param string $hex Hex color.
	 */
	public function set_stroke_color( $hex ) {
		list( $r, $g, $b ) = $this->hex_to_rgb( $hex );
		$this->current[]   = sprintf( '%.3F %.3F %.3F RG', $r / 255, $g / 255, $b / 255 );
	}

	/**
	 * Fill (and text) color.
	 *
	 * @param string $hex Hex color.
	 */
	public function set_fill_color( $hex ) {
		list( $r, $g, $b ) = $this->hex_to_rgb( $hex );
		$this->current[]   = sprintf( '%.3F %.3F %.3F rg', $r / 255, $g / 255, $b / 255 );
	}

	/**
	 * Rectangle.
	 *
	 * @param float  $x     X.
	 * @param float  $y     Y.
	 * @param float  $w     Width.
	 * @param float  $h     Height.
	 * @param string $style S (stroke), f (fill) or B (both).
	 */
	public function rect( $x, $y, $w, $h, $style = 'S' ) {
		$style           = in_array( $style, array( 'S', 'f', 'B' ), true ) ? $style : 'S';
		$this->current[] = sprintf( '%.2F %.2F %.2F %.2F re %s', $x, $y, $w, $h, $style );
	}

	/**
	 * Back to black.
	 */
	public function reset_color() {
		$this->current[] = '0 0 0 RG 0 0 0 rg';
	}

	/**
	 * Place an image (converted to RGB JPEG).
	 *
	 * @param string $file Local file.
	 * @param float  $x    X.
	 * @param float  $y    Y.
	 * @param float  $w    Width.
	 * @param float  $h    Height (0 = keep ratio).
	 * @return bool
	 */
	public function image( $file, $x, $y, $w, $h = 0 ) {
		$info = $this->prepare_image( $file );
		if ( ! $info ) {
			return false;
		}
		if ( $h <= 0 ) {
			$h = $w * ( $info['height'] / max( 1, $info['width'] ) );
		}
		$this->current[] = sprintf( 'q %.2F 0 0 %.2F %.2F %.2F cm /%s Do Q', $w, $h, $x, $y, $info['name'] );
		return true;
	}

	/**
	 * Load and convert an image.
	 *
	 * @param string $file File.
	 * @return array|false
	 */
	private function prepare_image( $file ) {
		$file = (string) $file;
		if ( '' === $file || ! is_readable( $file ) ) {
			return false;
		}
		$key = md5( $file . '|' . filesize( $file ) . '|' . filemtime( $file ) );
		if ( isset( $this->images[ $key ] ) ) {
			return $this->images[ $key ];
		}
		$raw = Infopan_Rechnung_Storage::fs()->get_contents( $file );
		if ( ! is_string( $raw ) || '' === $raw ) {
			return false;
		}
		$size   = wp_getimagesize( $file );
		$width  = $size ? (int) $size[0] : 0;
		$height = $size ? (int) $size[1] : 0;
		$mime   = $size && isset( $size['mime'] ) ? strtolower( $size['mime'] ) : '';
		if ( $width <= 0 || $height <= 0 ) {
			return false;
		}
		$data = $this->to_rgb_jpeg( $raw );
		if ( false === $data ) {
			if ( 'image/jpeg' !== $mime ) {
				return false;
			}
			$data = $raw;
		}
		++$this->image_counter;
		$info                 = array(
			'name'   => 'Im' . $this->image_counter,
			'width'  => $width,
			'height' => $height,
			'data'   => $data,
		);
		$this->images[ $key ] = $info;
		return $info;
	}

	/**
	 * Convert to an RGB JPEG on white (transparent PNG logos stay readable).
	 *
	 * @param string $raw Image bytes.
	 * @return string|false
	 */
	private function to_rgb_jpeg( $raw ) {
		if ( ! function_exists( 'imagecreatefromstring' ) ) {
			return false;
		}
		$src = imagecreatefromstring( $raw );
		if ( ! $src ) {
			return false;
		}
		$w      = imagesx( $src );
		$h      = imagesy( $src );
		$canvas = imagecreatetruecolor( $w, $h );
		imagefilledrectangle( $canvas, 0, 0, $w, $h, imagecolorallocate( $canvas, 255, 255, 255 ) );
		imagealphablending( $canvas, true );
		imagecopy( $canvas, $src, 0, 0, 0, 0, $w, $h );
		ob_start();
		imagejpeg( $canvas, null, 92 );
		$blob = ob_get_clean();
		imagedestroy( $src );
		imagedestroy( $canvas );
		return ( is_string( $blob ) && '' !== $blob ) ? $blob : false;
	}

	/**
	 * Build the PDF bytes.
	 *
	 * @return string
	 */
	public function render() {
		if ( ! empty( $this->current ) || empty( $this->pages ) ) {
			$this->pages[] = $this->current;
			$this->current = array();
		}
		$objects = array();
		$add     = function ( $body ) use ( &$objects ) {
			$objects[] = $body;
			return count( $objects );
		};

		$catalog_id = $add( null );
		$pages_id   = $add( null );
		$info_id    = $add( '<< /Producer (Infopan Rechnung) /Title (' . $this->escape( $this->clean( $this->title ) ) . ') /CreationDate (D:' . gmdate( 'YmdHis' ) . "+00'00') >>" );
		$f1         = $add( '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>' );
		$f2         = $add( '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>' );

		$xobjects = '';
		if ( $this->images ) {
			$parts = array();
			foreach ( $this->images as $img ) {
				$id      = $add( '<< /Type /XObject /Subtype /Image /Width ' . $img['width'] . ' /Height ' . $img['height'] . ' /ColorSpace /DeviceRGB /BitsPerComponent 8 /Filter /DCTDecode /Length ' . strlen( $img['data'] ) . " >>\nstream\n" . $img['data'] . "\nendstream" );
				$parts[] = '/' . $img['name'] . ' ' . $id . ' 0 R';
			}
			$xobjects = '/XObject << ' . implode( ' ', $parts ) . ' >> ';
		}

		$kids = array();
		foreach ( $this->pages as $page ) {
			$content = implode( "\n", $page );
			if ( function_exists( 'gzcompress' ) ) {
				$z          = gzcompress( $content, 9 );
				$content_id = $add( '<< /Length ' . strlen( $z ) . " /Filter /FlateDecode >>\nstream\n" . $z . "\nendstream" );
			} else {
				$content_id = $add( '<< /Length ' . strlen( $content ) . " >>\nstream\n" . $content . "\nendstream" );
			}
			$kids[] = $add( "<< /Type /Page /Parent $pages_id 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 $f1 0 R /F2 $f2 0 R >> {$xobjects}>> /Contents $content_id 0 R >>" ) . ' 0 R';
		}
		$objects[ $pages_id - 1 ]   = '<< /Type /Pages /Kids [' . implode( ' ', $kids ) . '] /Count ' . count( $kids ) . ' >>';
		$objects[ $catalog_id - 1 ] = "<< /Type /Catalog /Pages $pages_id 0 R >>";

		$out     = "%PDF-1.4\n";
		$offsets = array();
		foreach ( $objects as $i => $obj ) {
			$offsets[ $i + 1 ] = strlen( $out );
			$out              .= ( $i + 1 ) . " 0 obj\n" . $obj . "\nendobj\n";
		}
		$xref  = strlen( $out );
		$count = count( $objects ) + 1;
		$out  .= "xref\n0 $count\n0000000000 65535 f \n";
		for ( $i = 1; $i < $count; $i++ ) {
			$out .= sprintf( "%010d 00000 n \n", $offsets[ $i ] );
		}
		$id   = md5( uniqid( 'infopan-rechnung', true ) );
		$out .= "trailer\n<< /Size $count /Root $catalog_id 0 R /Info $info_id 0 R /ID [<$id> <$id>] >>\nstartxref\n$xref\n%%EOF\n";
		return $out;
	}

	/**
	 * Escape a PDF string.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private function escape( $text ) {
		return str_replace( array( '\\', '(', ')' ), array( '\\\\', '\\(', '\\)' ), $text );
	}

	/**
	 * Hex to RGB.
	 *
	 * @param string $hex Color.
	 * @return int[]
	 */
	private function hex_to_rgb( $hex ) {
		$hex = ltrim( (string) $hex, '#' );
		if ( 3 === strlen( $hex ) ) {
			$hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
		}
		if ( 6 !== strlen( $hex ) || ! ctype_xdigit( $hex ) ) {
			return array( 37, 99, 235 );
		}
		return array( hexdec( substr( $hex, 0, 2 ) ), hexdec( substr( $hex, 2, 2 ) ), hexdec( substr( $hex, 4, 2 ) ) );
	}

	/**
	 * UTF-8 to Windows-1252 (WinAnsiEncoding); characters outside it are mapped to the closest letter.
	 *
	 * @param string $text Text.
	 * @return string
	 */
	private function clean( $text ) {
		$text = html_entity_decode( wp_strip_all_tags( (string) $text ), ENT_QUOTES, 'UTF-8' );
		$text = str_replace( array( "\r", "\n", "\t" ), ' ', $text );
		$map  = array(
			'ş' => 's', 'Ş' => 'S', 'ğ' => 'g', 'Ğ' => 'G', 'ı' => 'i', 'İ' => 'I', 'ł' => 'l', 'Ł' => 'L', 'ą' => 'a', 'Ą' => 'A',
			'ę' => 'e', 'Ę' => 'E', 'ć' => 'c', 'Ć' => 'C', 'ń' => 'n', 'Ń' => 'N', 'ś' => 's', 'Ś' => 'S', 'ź' => 'z', 'Ź' => 'Z',
			'ż' => 'z', 'Ż' => 'Z', 'ő' => 'ö', 'Ő' => 'Ö', 'ű' => 'ü', 'Ű' => 'Ü', 'č' => 'c', 'Č' => 'C', 'ř' => 'r', 'Ř' => 'R',
			'ě' => 'e', 'Ě' => 'E', 'ů' => 'u', 'Ů' => 'U', 'ț' => 't', 'ș' => 's', 'Ț' => 'T', 'Ș' => 'S', 'ă' => 'a', 'Ă' => 'A',
			"\u{2011}" => '-', "\u{00A0}" => ' ', "\u{202F}" => ' ', "\u{2009}" => ' ',
		);
		$text = strtr( $text, $map );
		if ( function_exists( 'mb_convert_encoding' ) ) {
			$prev = mb_substitute_character();
			mb_substitute_character( 0x3F );
			$out = mb_convert_encoding( $text, 'Windows-1252', 'UTF-8' );
			mb_substitute_character( $prev );
			if ( is_string( $out ) ) {
				return preg_replace( '/[\x00-\x1F\x7F]/', '', $out );
			}
		}
		return preg_replace( '/[^\x20-\x7E]/', '', $text );
	}
}
