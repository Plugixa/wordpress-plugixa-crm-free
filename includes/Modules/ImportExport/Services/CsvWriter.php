<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\ImportExport\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Writing a CSV somebody will open in Excel.
 *
 * THE ESCAPING BELOW IS A SECURITY CONTROL, NOT A FORMATTING CHOICE. Read it before simplifying it.
 *
 * Excel, LibreOffice and Google Sheets all treat a cell beginning with `=`, `+`, `-` or `@` as a
 * FORMULA rather than text. That turns a CRM export into a delivery mechanism: an attacker who can
 * get a string into any field a salesperson can type into — a contact's name, a lead's job title, a
 * web-to-lead form (Phase 7) — writes something like
 *
 *     =cmd|'/c powershell -w hidden ...'!A1
 *
 * and it does nothing at all in the CRM. It runs when a colleague exports the list and opens it. The
 * vulnerable software is the spreadsheet, the vulnerable person is a coworker, and the delivery is
 * this file. It is called CSV injection, and it is the one thing an export feature has to get right.
 *
 * A LEADING APOSTROPHE IS THE FIX, and it is applied to the whole cell rather than by trying to
 * recognise dangerous content. Attempting to detect "is this a formula" is a blocklist, and every
 * blocklist eventually meets the input its author did not think of. Prefixing anything that starts
 * with a trigger character is a decision made on the first byte, which cannot be smuggled past.
 *
 * The cost is visible and accepted: a phone number stored as `+44 20 7946 0958` exports as
 * `'+44 20 7946 0958` and shows an apostrophe in the cell. That is a cosmetic annoyance in a
 * spreadsheet. The alternative is arbitrary code execution on a colleague's laptop.
 */
final class CsvWriter {

	/**
	 * Characters that make a spreadsheet treat a cell as a formula.
	 *
	 * The tab and carriage return are here because both can precede a trigger character and are
	 * stripped by the parser before evaluation — `\t=cmd` is `=cmd` by the time it matters.
	 */
	private const TRIGGERS = array( '=', '+', '-', '@', "\t", "\r" );

	/**
	 * Build a CSV document.
	 *
	 * @param string[]              $header    Column headings.
	 * @param array<int, string[]>  $rows      Data rows, already in column order.
	 * @param string                $delimiter Field separator.
	 *
	 * @return string The file's contents, ready to send.
	 */
	public function write( array $header, array $rows, string $delimiter = ',' ): string {
		// php://temp keeps it in memory up to a threshold and spills to disk beyond it, so a large
		// export does not have to fit in the memory limit while still being fast for a small one.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- an in-memory stream, not a file.
		$handle = fopen( 'php://temp', 'r+' );

		if ( false === $handle ) {
			return '';
		}

		// THE BOM IS REQUIRED, not decorative. Without it Excel on Windows reads a UTF-8 file as the
		// system codepage, and every accented name in the export arrives mangled — which users
		// reasonably report as the CRM having corrupted their data.
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- an in-memory php://temp stream, not the filesystem. WP_Filesystem has no equivalent and none is wanted.
		fwrite( $handle, "\xEF\xBB\xBF" );

		fputcsv( $handle, array_map( array( $this, 'neutralise' ), $header ), $delimiter, '"', '' );

		foreach ( $rows as $row ) {
			fputcsv( $handle, array_map( array( $this, 'neutralise' ), $row ), $delimiter, '"', '' );
		}

		rewind( $handle );

		$contents = (string) stream_get_contents( $handle );

		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions

		return $contents;
	}

	/**
	 * Make one cell inert.
	 *
	 * @param mixed $value The cell.
	 */
	private function neutralise( mixed $value ): string {
		if ( is_bool( $value ) ) {
			return $value ? '1' : '0';
		}

		$text = (string) ( is_scalar( $value ) || null === $value ? $value : '' );

		if ( '' === $text ) {
			return '';
		}

		return in_array( $text[0], self::TRIGGERS, true ) ? "'" . $text : $text;
	}
}
