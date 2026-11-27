<?php
/**
 * Calendar (Gregorian / Jalali), currency, and bilingual numeral helpers.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Sparko_WH_Jalali {

	private const PERSIAN_DIGITS = array( '۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹' );
	private const ARABIC_DIGITS  = array( '٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩' );
	private const LATIN_DIGITS   = array( '0', '1', '2', '3', '4', '5', '6', '7', '8', '9' );

	/**
	 * Convert Persian/Arabic numerals in user input to ASCII digits for numeric parsing.
	 */
	public static function to_latin_digits( string $input ): string {
		$out = str_replace( self::PERSIAN_DIGITS, self::LATIN_DIGITS, $input );
		return str_replace( self::ARABIC_DIGITS, self::LATIN_DIGITS, $out );
	}

	/**
	 * Convert ASCII numerals to Persian digits when RTL/Jalali display is active.
	 */
	public static function to_persian_digits( string $input ): string {
		return str_replace( self::LATIN_DIGITS, self::PERSIAN_DIGITS, $input );
	}

	/**
	 * Format a numeric quantity cleanly.
	 */
	public static function format_qty( float $qty, bool $allow_decimal = false, bool $persian_digits = false ): string {
		$formatted = $allow_decimal
			? rtrim( rtrim( number_format( $qty, 2, '.', ',' ), '0' ), '.' )
			: number_format( round( $qty ), 0, '.', ',' );
		return $persian_digits ? self::to_persian_digits( $formatted ) : $formatted;
	}

	/**
	 * Format currency amount with configured currency label.
	 */
	public static function format_money( float $amount, string $currency = 'USD', bool $persian_digits = false ): string {
		$formatted = number_format( $amount, in_array( $currency, array( 'USD', 'EUR' ), true ) ? 2 : 0, '.', ',' );
		$num       = $persian_digits ? self::to_persian_digits( $formatted ) : $formatted;
		if ( 'USD' === $currency ) {
			return '$' . $num;
		}
		return $num . ' ' . $currency;
	}

	/**
	 * Format Gregorian YYYY-MM-DD (or DATETIME) in either Gregorian or Jalali calendar.
	 */
	public static function format_date( ?string $gregorian, string $calendar = 'gregorian', bool $persian_digits = false ): string {
		if ( empty( $gregorian ) ) {
			return '—';
		}

		$ts = strtotime( $gregorian );
		if ( false === $ts ) {
			return $gregorian;
		}

		if ( 'jalali' !== $calendar ) {
			return gmdate( 'Y-m-d', $ts );
		}

		$gy = (int) gmdate( 'Y', $ts );
		$gm = (int) gmdate( 'm', $ts );
		$gd = (int) gmdate( 'd', $ts );

		list( $jy, $jm, $jd ) = self::gregorian_to_jalali( $gy, $gm, $gd );
		$formatted            = sprintf( '%04d/%02d/%02d', $jy, $jm, $jd );
		return $persian_digits ? self::to_persian_digits( $formatted ) : $formatted;
	}

	/**
	 * Standard algorithmic Gregorian-to-Jalali calendar conversion.
	 *
	 * @return array{0:int, 1:int, 2:int}
	 */
	public static function gregorian_to_jalali( int $gy, int $gm, int $gd ): array {
		$g_d_m = array( 0, 31, 59, 90, 120, 151, 181, 212, 243, 273, 304, 334 );
		$gy2   = ( $gm > 2 ) ? ( $gy + 1 ) : $gy;
		$days  = 355666 + ( 365 * $gy )
			+ intdiv( $gy2 + 3, 4 )
			- intdiv( $gy2 + 99, 100 )
			+ intdiv( $gy2 + 399, 400 )
			+ $gd + $g_d_m[ $gm - 1 ];

		$jy   = -1595 + ( 33 * intdiv( $days, 12053 ) );
		$days %= 12053;
		$jy   += 4 * intdiv( $days, 1461 );
		$days %= 1461;

		if ( $days > 365 ) {
			$jy   += intdiv( $days - 1, 365 );
			$days = ( $days - 1 ) % 365;
		}

		if ( $days < 186 ) {
			$jm = 1 + intdiv( $days, 31 );
			$jd = 1 + ( $days % 31 );
		} else {
			$jm = 7 + intdiv( $days - 186, 30 );
			$jd = 1 + ( ( $days - 186 ) % 30 );
		}

		return array( $jy, $jm, $jd );
	}
}
