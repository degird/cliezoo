<?php
/**
 * Files sent with a public form.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Forms;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Core\RateLimiter;
use Cliezoo\Infrastructure\Storage\FileValidator;
use Cliezoo\Infrastructure\Storage\Uploads;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

/**
 * A page anybody may open that takes bytes writes files for anybody, so a
 * file sent with a form is held apart until the answer it belongs to is
 * sent: kept as "uploading" (never listed, never downloadable), tied to its
 * form, limited by address and across the site, checked as every upload is,
 * and taken up only by an answer that shows the signed receipt it was given.
 * Never taken up, the ordinary sweep of abandoned uploads removes it a day on.
 */
final class FormUploads {

	/**
	 * What a stranger may send: documents, pictures, spreadsheets, slides
	 * and plain text. Nothing that runs, no archives, and no SVG — sanitised
	 * or not, a picture that is a program is not one a stranger hands over.
	 */
	public const TYPES = array( 'pdf', 'jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'doc', 'docx', 'odt', 'rtf', 'xls', 'xlsx', 'ods', 'csv', 'ppt', 'pptx', 'odp', 'txt' );

	/** The size a question allows unless it says less. */
	public const DEFAULT_SIZE = 10 * MB_IN_BYTES;

	/** The most any question allows. */
	public const MOST_SIZE = 25 * MB_IN_BYTES;

	/** Files one address may send in an hour. */
	public const PER_ADDRESS = 20;

	/** Files the whole site takes from forms in an hour. */
	public const PER_SITE = 300;

	/** Bytes the whole site takes from forms in an hour. */
	public const BYTES_PER_HOUR = 1024 * MB_IN_BYTES;

	/**
	 * The plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Holds the plugin.
	 *
	 * @param Plugin $plugin The plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * Takes one file for one question.
	 *
	 * @param array<string, mixed> $form     The form, open.
	 * @param string               $question The question's id.
	 * @param array<string, mixed> $file     The upload: name, tmp_name, size, error.
	 * @param string               $address  Who is sending, for the limit.
	 * @return array{file: string, name: string, size: int, receipt: string}
	 * @throws ActionError When the file is not one this question takes.
	 */
	public function take( array $form, string $question, array $file, string $address ): array {
		if ( RateLimiter::hit( 'form_upload|' . $address, self::PER_ADDRESS, HOUR_IN_SECONDS )
			|| RateLimiter::hit( 'form_upload|site', self::PER_SITE, HOUR_IN_SECONDS ) ) {
			throw ActionError::rate_limited( __( 'Too many files have been sent just now. Try again in a while.', 'cliezoo' ), HOUR_IN_SECONDS );
		}

		$field = null;
		foreach ( Forms::fields_of( $form ) as $one ) {
			if ( (string) ( $one['id'] ?? '' ) === $question && 'file' === (string) ( $one['type'] ?? '' ) ) {
				$field = $one;
				break;
			}
		}
		if ( null === $field ) {
			throw ActionError::validation( __( 'This form does not ask for a file there.', 'cliezoo' ) );
		}

		$tmp  = (string) ( $file['tmp_name'] ?? '' );
		$name = (string) ( $file['name'] ?? '' );
		/**
		 * Whether a path is a file PHP received with this request. Only code
		 * can change the answer; it is here so tests can hand over a file.
		 *
		 * @param bool   $received Whether it is.
		 * @param string $tmp      The path.
		 */
		$received = (bool) apply_filters( 'cliezoo_upload_received', '' !== $tmp && is_uploaded_file( $tmp ), $tmp );
		if ( UPLOAD_ERR_OK !== (int) ( $file['error'] ?? UPLOAD_ERR_NO_FILE ) || ! $received || '' === $name ) {
			throw ActionError::validation( __( 'That file did not arrive. Please choose it again.', 'cliezoo' ) );
		}

		$size = (int) filesize( $tmp );
		$most = self::most_for( $field );
		if ( $size <= 0 || $size > $most ) {
			throw ActionError::validation(
				sprintf(
					/* translators: %s: a size such as 10 MB. */
					__( 'Files here can be up to %s.', 'cliezoo' ),
					size_format( $most )
				)
			);
		}

		$extension = strtolower( (string) pathinfo( $name, PATHINFO_EXTENSION ) );
		if ( ! in_array( $extension, self::types_for( $field ), true ) ) {
			throw ActionError::validation( __( 'This type of file is not taken here.', 'cliezoo' ) );
		}

		// However many files, anonymous visitors do not fill the disk: the
		// whole site takes so much from forms in an hour.
		$spent = get_transient( 'cliezoo_form_upload_bytes' );
		$spent = is_array( $spent ) && (int) ( $spent['until'] ?? 0 ) >= time() ? $spent : array(
			'bytes' => 0,
			'until' => time() + HOUR_IN_SECONDS,
		);
		if ( (int) $spent['bytes'] + $size > self::BYTES_PER_HOUR ) {
			throw ActionError::rate_limited( __( 'Too many files have been sent just now. Try again in a while.', 'cliezoo' ), max( 60, (int) $spent['until'] - time() ) );
		}
		$spent['bytes'] = (int) $spent['bytes'] + $size;
		set_transient( 'cliezoo_form_upload_bytes', $spent, max( 1, (int) $spent['until'] - time() ) );

		$uploads = $this->plugin->get( Uploads::class );
		$uploads->assert_room( $size );

		// Checked whole, in memory, before any copy of it is written: its
		// type, its content, no code, and a document opened and read.
		FileValidator::check_whole( (string) file_get_contents( $tmp ), $name ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- PHP's own upload, at most 25 MB.

		// Stored from a copy of our own, so nothing reads the upload PHP made
		// after this point.
		$copy = Uploads::temp_file( 'form' );
		try {
			if ( ! copy( $tmp, $copy ) ) {
				throw ActionError::validation( __( 'That file did not arrive. Please choose it again.', 'cliezoo' ) );
			}
			FileValidator::validate( $copy, $name );
			$row = $uploads->store_generated(
				$copy,
				$name,
				array(
					'purpose'     => 'form_answer',
					'status'      => 'uploading',
					'object_type' => 'forms',
					'object_id'   => (int) $form['id'],
					'client_id'   => ( (int) ( $form['client_id'] ?? 0 ) ) > 0 ? (int) $form['client_id'] : null,
					// Whoever owns the form can open what was sent with it.
					'created_by'  => ( (int) ( $form['owner_id'] ?? 0 ) ) > 0 ? (int) $form['owner_id'] : null,
				)
			);
		} finally {
			wp_delete_file( $copy );
		}

		return array(
			'file'    => (string) $row['uid'],
			'name'    => (string) $row['name'],
			'size'    => (int) $row['size'],
			'receipt' => (string) $row['uid'] . '.' . self::sign( (string) $row['uid'], (int) $form['id'] ),
		);
	}

	/**
	 * Swaps each file answer's receipt for its file, refusing any receipt
	 * this form did not give.
	 *
	 * @param array<string, mixed>             $form    The form.
	 * @param array<int, array<string, mixed>> $answers The checked answers.
	 * @return array<int, array<string, mixed>>
	 * @throws ActionError When a receipt is not one of this form's.
	 */
	public function settle( array $form, array $answers ): array {
		$repo = $this->plugin->service( 'files' )->repository();
		foreach ( $answers as $at => $one ) {
			if ( 'file' !== (string) ( $one['type'] ?? '' ) ) {
				continue;
			}
			$parts = explode( '.', (string) $one['answer'], 2 );
			$uid   = (string) $parts[0];
			$row   = '' !== $uid ? $repo->find_by_uid( $uid ) : null;
			if (
				2 !== count( $parts )
				|| ! hash_equals( self::sign( $uid, (int) $form['id'] ), (string) $parts[1] )
				|| ! is_array( $row )
				|| 'uploading' !== (string) $row['status']
				|| 'form_answer' !== (string) $row['purpose']
				|| 'forms' !== (string) $row['object_type']
				|| (int) $row['object_id'] !== (int) $form['id']
			) {
				throw ActionError::validation(
					sprintf(
						/* translators: %s: a question's label. */
						__( 'The file for "%s" needs choosing again.', 'cliezoo' ),
						(string) ( $one['question'] ?? '' )
					)
				);
			}
			$answers[ $at ]['answer'] = $uid;
			$answers[ $at ]['name']   = (string) $row['name'];
		}
		return $answers;
	}

	/**
	 * Gives the files their answer, and makes them files.
	 *
	 * @param array<int, array<string, mixed>> $answers The settled answers.
	 * @param int                              $answer  The answer's row id.
	 * @return void
	 */
	public function attach( array $answers, int $answer ): void {
		$repo = $this->plugin->service( 'files' )->repository();
		foreach ( $answers as $one ) {
			if ( 'file' !== (string) ( $one['type'] ?? '' ) ) {
				continue;
			}
			$row = $repo->find_by_uid( (string) $one['answer'] );
			if ( is_array( $row ) && 'uploading' === (string) $row['status'] && 'form_answer' === (string) $row['purpose'] ) {
				$repo->update(
					(int) $row['id'],
					array(
						'status'      => 'ready',
						'object_type' => 'form_answers',
						'object_id'   => $answer,
					)
				);
			}
		}
	}

	/**
	 * The extensions a question takes: what it says it accepts, within what
	 * a stranger may send at all.
	 *
	 * @param array<string, mixed> $field The question.
	 * @return array<int, string>
	 */
	public static function types_for( array $field ): array {
		$said = array_filter(
			array_map(
				static fn( string $one ): string => strtolower( ltrim( trim( $one ), '.' ) ),
				(array) preg_split( '/[\s,]+/', (string) ( $field['accept'] ?? '' ) )
			)
		);
		return $said ? array_values( array_intersect( self::TYPES, $said ) ) : self::TYPES;
	}

	/**
	 * The largest file a question takes.
	 *
	 * @param array<string, mixed> $field The question.
	 * @return int Bytes.
	 */
	public static function most_for( array $field ): int {
		$said = (int) ( $field['max_size'] ?? 0 );
		return $said > 0 ? min( $said, self::MOST_SIZE ) : self::DEFAULT_SIZE;
	}

	/**
	 * The receipt for one file on one form.
	 *
	 * @param string $uid  The file.
	 * @param int    $form The form's row id.
	 * @return string
	 */
	private static function sign( string $uid, int $form ): string {
		return hash_hmac( 'sha256', $uid . '|' . $form, wp_salt( 'cliezoo_form_file' ) );
	}
}
