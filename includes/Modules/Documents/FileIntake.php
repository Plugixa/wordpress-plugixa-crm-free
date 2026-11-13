<?php
/**
 * @package PlugixaCrm
 */

declare( strict_types = 1 );

namespace PlugixaCrm\Modules\Documents;

use PlugixaCrm\Core\Settings;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Taking an uploaded file, or refusing it — the security boundary, in one place.
 *
 * This is the part of the old DocumentService that was pure file plumbing: the allow-list, the size
 * bound, the "what does finfo say the bytes actually are" check, and the move to private storage. It was
 * extracted so a SECOND thing that stores files — the standalone Documents library — validates a file the
 * same way, against the same one allow-list, without a second copy that would eventually disagree.
 *
 * It knows nothing about rows or entities. It takes one entry from $_FILES and returns either a WP_Error
 * or the four facts a caller needs to write a record: the display name, the on-disk name, the sniffed
 * mime, and the size. Storing that tuple, and cleaning up the bytes if the row write then fails, is the
 * caller's job — this only owns the file.
 */
final class FileIntake {

	/**
	 * What may be uploaded, and what each thing is allowed to actually BE.
	 *
	 * An ALLOW-list. An exclude-list of dangerous extensions fails open by construction: you forget
	 * `.phtml`, or `.php5`, or whatever the next handler is called on somebody's server, and the
	 * hole is the one you did not think of. Here, a type nobody listed simply is not a file.
	 *
	 * The value is the set of mime types the BYTES are permitted to have. Both halves are checked,
	 * because either one alone is a hole: an extension check alone trusts the name, and a mime
	 * check alone would let `report.php` through if its contents happened to sniff as text/plain —
	 * which the contents of a PHP file very much do.
	 *
	 * NO SVG. It is an image to a user and a document full of executable script to a browser, and
	 * it would be served from the admin's own origin. We never serve inline, so it could not run
	 * today — but "safe because of something two classes away" is how a hole gets opened later by
	 * someone changing that other class for a good reason.
	 *
	 * @var array<string, string[]>
	 */
	private const ALLOWED = array(
		'pdf'  => array( 'application/pdf' ),
		'doc'  => array( 'application/msword' ),
		'docx' => array( 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip' ),
		'xls'  => array( 'application/vnd.ms-excel', 'application/msword' ),
		'xlsx' => array( 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/zip' ),
		'ppt'  => array( 'application/vnd.ms-powerpoint', 'application/msword' ),
		'pptx' => array( 'application/vnd.openxmlformats-officedocument.presentationml.presentation', 'application/zip' ),
		'csv'  => array( 'text/csv', 'text/plain' ),
		'txt'  => array( 'text/plain' ),
		'png'  => array( 'image/png' ),
		'jpg'  => array( 'image/jpeg' ),
		'jpeg' => array( 'image/jpeg' ),
		'gif'  => array( 'image/gif' ),
		'webp' => array( 'image/webp' ),
		'zip'  => array( 'application/zip' ),
	);

	/** Megabytes, unless the site says otherwise. */
	public const DEFAULT_MAX_MB = 10;

	/**
	 * Take an uploaded file, or refuse it.
	 *
	 * The whole gauntlet, in order: the upload arrived intact and is within size, its extension is on
	 * the allow-list AND its bytes are a mime that extension may have, and it moved into private
	 * storage. The return is the tuple a record needs — the caller writes the row and, if that fails,
	 * deletes the bytes this returned (they are otherwise unreachable garbage).
	 *
	 * @param array<string, mixed> $file One entry from $_FILES.
	 *
	 * @return array{original_name: string, disk_name: string, mime: string, size: int}|WP_Error
	 */
	public function store( array $file ): array|WP_Error {
		$invalid = $this->validate( $file );

		if ( $invalid instanceof WP_Error ) {
			return $invalid;
		}

		$mime = $this->mime_of( (string) $file['tmp_name'], (string) $file['name'] );

		if ( $mime instanceof WP_Error ) {
			return $mime;
		}

		$disk_name = Storage::put( $file, $this->extension_of( (string) $file['name'] ), $mime );

		if ( null === $disk_name ) {
			return new WP_Error(
				'plugixa_crm_storage_failed',
				__( 'The file could not be stored.', 'plugixa-crm' ),
				array( 'status' => 500 )
			);
		}

		return array(
			// sanitize_TEXT_field, not sanitize_FILE_name. This string is display only: it is
			// rendered in the panel and put in the Content-Disposition header, and it NEVER
			// touches the filesystem — the file on disk is 32 random hex characters. Running it
			// through the filesystem sanitiser would turn "Acme signed contract.pdf" into
			// "Acme-signed-contract.pdf" and hand the user back a name they did not choose, to
			// protect a filesystem that is never going to see it.
			//
			// It is still cleaned: tags stripped, control characters and line breaks removed —
			// the latter being what would otherwise let a crafted name inject a second header.
			// The download route additionally strips quotes before it goes in the header.
			'original_name' => mb_substr( sanitize_text_field( (string) $file['name'] ), 0, 255 ),
			'disk_name'     => $disk_name,
			'mime'          => $mime,
			'size'          => (int) $file['size'],
		);
	}

	/**
	 * Take bytes the CRM already holds — an email attachment — through the same gauntlet.
	 *
	 * THE CHECKS ARE NOT RELAXED BECAUSE THE SOURCE IS INTERNAL. They are needed MORE here: an upload
	 * came from somebody who logged in, and an email attachment came from a stranger who found the
	 * support address. Same size cap, same extension allow-list, same byte sniff, same rule that both
	 * halves must agree — so `invoice.pdf.exe` is refused by name and `evil.php` renamed to `evil.png`
	 * is refused by its contents.
	 *
	 * The bytes are written into private storage FIRST so the sniff reads the same file the caller
	 * will keep, and removed again if the sniff refuses. Sniffing a temp copy and storing the original
	 * would be two files that are only assumed to be identical.
	 *
	 * @param string $bytes The file's contents.
	 * @param string $name  The name the sender gave it.
	 *
	 * @return array{original_name: string, disk_name: string, mime: string, size: int}|WP_Error
	 */
	public function store_bytes( string $bytes, string $name ): array|WP_Error {
		$size = strlen( $bytes );

		if ( 0 === $size ) {
			return new WP_Error( 'plugixa_crm_empty_file', __( 'That file is empty.', 'plugixa-crm' ), array( 'status' => 422 ) );
		}

		if ( $size > $this->max_bytes() ) {
			return $this->too_big();
		}

		$disk_name = Storage::put_bytes( $bytes );

		if ( null === $disk_name ) {
			return new WP_Error(
				'plugixa_crm_storage_failed',
				__( 'The file could not be stored.', 'plugixa-crm' ),
				array( 'status' => 500 )
			);
		}

		$path = Storage::path( $disk_name );
		$mime = null === $path ? '' : $this->mime_of( $path, $name );

		if ( '' === $mime || $mime instanceof WP_Error ) {
			// Refused. The bytes are unreachable garbage without a row, so they go now.
			Storage::delete( $disk_name );

			return $mime instanceof WP_Error
				? $mime
				: new WP_Error( 'plugixa_crm_unreadable_file', __( 'That file could not be read.', 'plugixa-crm' ), array( 'status' => 422 ) );
		}

		return array(
			'original_name' => mb_substr( sanitize_text_field( $name ), 0, 255 ),
			'disk_name'     => $disk_name,
			'mime'          => $mime,
			'size'          => $size,
		);
	}

	/**
	 * Copy a file from WordPress's media library into private storage.
	 *
	 * A COPY, AND THE MEDIA ITEM STAYS WHERE IT IS. The media library serves its files at public URLs,
	 * which is exactly why CRM documents are not kept there; taking a private copy lets somebody reuse a
	 * file already on the site (a brochure, a price list) without making the CRM's copy public. Deleting
	 * the media item later does not touch the copy, and erasing a person in the CRM removes the copy.
	 *
	 * The same checks as an upload, run on the copied bytes by store_bytes(): size cap, extension
	 * allow-list and content sniff. On top of them, only somebody who may use the media library
	 * (`upload_files`) may take from it, and only an attachment they may read.
	 *
	 * @param int $attachment_id The media item's post id.
	 *
	 * @return array{original_name: string, disk_name: string, mime: string, size: int}|WP_Error
	 */
	public function store_media( int $attachment_id ): array|WP_Error {
		if ( ! current_user_can( 'upload_files' ) ) {
			return new WP_Error( 'plugixa_crm_forbidden', __( 'You do not have permission to use the media library.', 'plugixa-crm' ), array( 'status' => 403 ) );
		}

		$post = $attachment_id > 0 ? get_post( $attachment_id ) : null;

		if ( null === $post || 'attachment' !== $post->post_type ) {
			return new WP_Error( 'plugixa_crm_not_found', __( 'That media file does not exist.', 'plugixa-crm' ), array( 'status' => 404 ) );
		}

		if ( ! current_user_can( 'read_post', $attachment_id ) ) {
			return new WP_Error( 'plugixa_crm_forbidden', __( 'You do not have permission to use that media file.', 'plugixa-crm' ), array( 'status' => 403 ) );
		}

		$path = get_attached_file( $attachment_id );

		// A media library offloaded to cloud storage has no local file to copy.
		if ( ! is_string( $path ) || '' === $path || ! is_file( $path ) || ! is_readable( $path ) ) {
			return new WP_Error( 'plugixa_crm_media_missing', __( 'That media file is not on this server, so it cannot be copied.', 'plugixa-crm' ), array( 'status' => 422 ) );
		}

		// Measured before it is read, so a huge file is refused without being loaded into memory.
		$size = filesize( $path );

		if ( false === $size || $size > $this->max_bytes() ) {
			return $this->too_big();
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- a local attachment WordPress itself resolved; WP_Filesystem would need credentials on some hosts and buys nothing here.
		$bytes = file_get_contents( $path );

		if ( false === $bytes ) {
			return new WP_Error( 'plugixa_crm_unreadable_file', __( 'That file could not be read.', 'plugixa-crm' ), array( 'status' => 422 ) );
		}

		return $this->store_bytes( $bytes, wp_basename( $path ) );
	}

	/**
	 * The largest file this site accepts, in bytes.
	 *
	 * Bounded by PHP as well as by the setting. A site that advertises a 50MB limit while its
	 * php.ini refuses at 8MB is a site whose users see a broken upload and no explanation.
	 */
	public function max_bytes(): int {
		$setting = (int) Settings::get( 'max_upload_mb', self::DEFAULT_MAX_MB );
		$setting = max( 1, $setting ) * 1024 * 1024;

		$php = wp_max_upload_size();

		return $php > 0 ? (int) min( $setting, $php ) : $setting;
	}

	/**
	 * @return string[]
	 */
	public function allowed_extensions(): array {
		return array_keys( self::ALLOWED );
	}

	/**
	 * Is the upload itself sound?
	 *
	 * @param array<string, mixed> $file One entry from $_FILES.
	 *
	 * @return true|WP_Error
	 */
	private function validate( array $file ): true|WP_Error {
		$error = (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE );

		if ( UPLOAD_ERR_INI_SIZE === $error || UPLOAD_ERR_FORM_SIZE === $error ) {
			return $this->too_big();
		}

		if ( UPLOAD_ERR_OK !== $error ) {
			return new WP_Error(
				'plugixa_crm_upload_failed',
				__( 'That file did not arrive in one piece. Try again.', 'plugixa-crm' ),
				array( 'status' => 400 )
			);
		}

		$size = (int) ( $file['size'] ?? 0 );

		if ( $size <= 0 ) {
			return new WP_Error(
				'plugixa_crm_empty_file',
				__( 'That file is empty.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		if ( $size > $this->max_bytes() ) {
			return $this->too_big();
		}

		return true;
	}

	/**
	 * Decide what the file actually IS, and refuse it if that is not something we allow.
	 *
	 * THE CLIENT'S CONTENT-TYPE IS NOT CONSULTED. It is a string chosen by whoever made the
	 * request, and a request that wants to upload a web shell will happily say `image/png`. The
	 * only honest source is the bytes, so the bytes are what we read.
	 *
	 * Both halves must agree:
	 *  - the EXTENSION must be on the allow-list, so `evil.php` is rejected by name alone;
	 *  - the SNIFFED mime must be one this extension is allowed to have, so `evil.php` renamed to
	 *    `evil.png` is rejected by its contents, and a real PNG stays a real PNG.
	 *
	 * @param string $tmp_path The temp file.
	 * @param string $name     The name the client gave.
	 *
	 * @return string|WP_Error The mime to store.
	 */
	/**
	 * The extension the gate judges, and the one the uploader is handed: lower case, no dot.
	 *
	 * @param string $name The browser's file name.
	 */
	private function extension_of( string $name ): string {
		return strtolower( (string) pathinfo( sanitize_file_name( $name ), PATHINFO_EXTENSION ) );
	}

	private function mime_of( string $tmp_path, string $name ): string|WP_Error {
		$extension = $this->extension_of( $name );

		if ( ! isset( self::ALLOWED[ $extension ] ) ) {
			return new WP_Error(
				'plugixa_crm_disallowed_type',
				sprintf(
					/* translators: %s: the list of allowed file extensions. */
					__( 'That kind of file cannot be attached. Allowed: %s.', 'plugixa-crm' ),
					implode( ', ', $this->allowed_extensions() )
				),
				array( 'status' => 422 )
			);
		}

		$sniffed = $this->sniff( $tmp_path );

		if ( '' === $sniffed ) {
			return new WP_Error(
				'plugixa_crm_unreadable_file',
				__( 'That file could not be read.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		if ( ! in_array( $sniffed, self::ALLOWED[ $extension ], true ) ) {
			return new WP_Error(
				'plugixa_crm_type_mismatch',
				__( 'That file is not what its name says it is, so it has not been saved.', 'plugixa-crm' ),
				array( 'status' => 422 )
			);
		}

		// Store the SNIFFED type, not the claimed one. It is the only one that was ever checked.
		return $sniffed;
	}

	/**
	 * What the bytes say they are.
	 *
	 * @param string $path The file.
	 */
	private function sniff( string $path ): string {
		if ( ! is_readable( $path ) ) {
			return '';
		}

		if ( function_exists( 'finfo_open' ) ) {
			$finfo = finfo_open( FILEINFO_MIME_TYPE );

			if ( false !== $finfo ) {
				$mime = finfo_file( $finfo, $path );
				finfo_close( $finfo );

				if ( is_string( $mime ) && '' !== $mime ) {
					return strtolower( $mime );
				}
			}
		}

		// finfo is compiled in by default and present on every supported PHP, but if a host has
		// stripped it we fall back rather than accepting the file unchecked. mime_content_type()
		// reads the same magic database.
		if ( function_exists( 'mime_content_type' ) ) {
			$mime = mime_content_type( $path );

			if ( is_string( $mime ) && '' !== $mime ) {
				return strtolower( $mime );
			}
		}

		// We could not determine what this is. That is a refusal, not a pass.
		return '';
	}

	private function too_big(): WP_Error {
		return new WP_Error(
			'plugixa_crm_file_too_big',
			sprintf(
				/* translators: %s: the maximum file size, e.g. "10 MB". */
				__( 'That file is too big. The most this site accepts is %s.', 'plugixa-crm' ),
				size_format( $this->max_bytes() )
			),
			array( 'status' => 422 )
		);
	}
}
