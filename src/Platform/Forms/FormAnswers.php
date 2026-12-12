<?php
/**
 * Answers: checking them, keeping them, and what they turn into.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Forms;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Core\RateLimiter;
use Cliezoo\Infrastructure\Mail\Mailer;
use Cliezoo\Platform\Activity\ActivityLog;
use Cliezoo\Platform\Members\Members;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * What happens when somebody presses Send.
 *
 * The answers are kept whatever else happens. A form that loses an enquiry
 * because the lead it was trying to make hit a validation rule is worse than
 * useless — so the answers are written first, and making the record is a
 * second step that can fail visibly without losing what somebody typed.
 *
 * The question is kept beside the answer, as it was asked. Looking the label
 * up later means a question reworded next month silently changes what somebody
 * appears to have been asked.
 */
final class FormAnswers {

	/**
	 * A page left open longer than this is answered again from the start.
	 */
	private const TOO_OLD = DAY_IN_SECONDS;

	/**
	 * How long the same submission is recognised as the same one.
	 *
	 * Long enough to cover a double-click, a back button and a retry on a bad
	 * line; short enough that it is not a second store of what people answered.
	 */
	private const SAME_AGAIN = HOUR_IN_SECONDS;

	/**
	 * Acknowledgements one address is sent in an hour, whichever forms.
	 */
	private const ACKS_PER_HOUR = 3;

	/**
	 * The plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Holds the plugin it reads its services from.
	 *
	 * @param Plugin $plugin The plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * A form's answers as a spreadsheet, a column per question.
	 *
	 * The questions are the form's own, so the columns are too: who, their
	 * address, when, whether it has been read, what it made, and then one
	 * column for each question the form asks — matched by the question's id,
	 * so rewording a question does not split its answers into two columns.
	 * An answer somebody may not see is not in it.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $uid   The form.
	 * @return array{name: string, csv: string, rows: int}
	 */
	public function export( Actor $actor, string $uid ): array {
		$form  = $this->plugin->service( 'forms' )->load( $actor, $uid, Policy::VIEW );
		$types = FormsModule::types();
		$asks  = array_values(
			array_filter(
				Forms::fields_of( $form ),
				static fn( array $one ): bool => false !== ( $types[ (string) ( $one['type'] ?? '' ) ]['asks'] ?? true )
			)
		);

		$lines = array(
			\Cliezoo\Core\Csv::line(
				array_merge(
					array(
						__( 'Answered', 'cliezoo' ),
						__( 'Who', 'cliezoo' ),
						__( 'Their email', 'cliezoo' ),
						__( 'State', 'cliezoo' ),
						__( 'Made', 'cliezoo' ),
					),
					array_map( static fn( array $one ): string => (string) ( $one['label'] ?? $one['id'] ?? '' ), $asks )
				)
			),
		);

		$entity = $this->plugin->entities()->get( 'form_answers' );
		$rows   = $this->plugin->service( 'form_answers' )->repository()->where( array( 'form_id' => (int) $form['id'] ), 'id', 5000 );
		$count  = 0;
		foreach ( $rows as $row ) {
			if ( ! $this->plugin->policy()->can( $actor, Policy::VIEW, $entity, (array) $row ) ) {
				continue;
			}
			$given = $row['answers'] ?? array();
			$given = is_string( $given ) ? (array) json_decode( $given, true ) : (array) $given;
			$by    = array();
			foreach ( $given as $one ) {
				if ( is_array( $one ) && isset( $one['id'] ) ) {
					$value                     = $one['answer'] ?? '';
					$by[ (string) $one['id'] ] = is_array( $value ) ? implode( '; ', array_map( 'strval', $value ) ) : (string) $value;
				}
			}
			$lines[] = \Cliezoo\Core\Csv::line(
				array_merge(
					array(
						(string) ( $row['submitted_at'] ?? '' ),
						(string) ( $row['who'] ?? '' ),
						(string) ( $row['who_email'] ?? '' ),
						(string) ( $row['state'] ?? '' ),
						(string) ( $row['made_type'] ?? '' ),
					),
					array_map( static fn( array $one ): string => $by[ (string) ( $one['id'] ?? '' ) ] ?? '', $asks )
				)
			);
			++$count;
		}

		return array(
			'name' => sanitize_file_name( (string) $form['name'] ) . '-answers-' . gmdate( 'Y-m-d' ) . '.csv',
			'csv'  => implode( "\r\n", $lines ) . "\r\n",
			'rows' => $count,
		);
	}

	/**
	 * Everybody who agreed to something on a form, across the workspace.
	 *
	 * The register a data-protection question is answered from: who, at
	 * which address, agreed to what — in the words it was asked in then,
	 * which the answer keeps — on which form and when. Newest first, and
	 * only answers the reader may see.
	 *
	 * @param Actor $actor Who is asking.
	 * @param int   $limit How many answers to read back through.
	 * @return array{rows: list<array<string, string>>, name: string, csv: string}
	 */
	public function consents( Actor $actor, int $limit = 5000 ): array {
		$entity = $this->plugin->entities()->get( 'form_answers' );
		$forms  = array();
		$rows   = array();
		foreach ( $this->plugin->service( 'form_answers' )->repository()->where( array(), '-id', $limit ) as $row ) {
			if ( ! $this->plugin->policy()->can( $actor, Policy::VIEW, $entity, (array) $row ) ) {
				continue;
			}
			$given = $row['answers'] ?? array();
			$given = is_string( $given ) ? (array) json_decode( $given, true ) : (array) $given;
			foreach ( $given as $one ) {
				if ( ! is_array( $one ) || 'consent' !== (string) ( $one['type'] ?? '' ) || true !== ( $one['answer'] ?? null ) ) {
					continue;
				}
				$form_id = (int) ( $row['form_id'] ?? 0 );
				if ( ! array_key_exists( $form_id, $forms ) ) {
					$form              = $this->plugin->service( 'forms' )->repository()->find( $form_id );
					$forms[ $form_id ] = $form ? array( (string) $form['uid'], (string) $form['name'] ) : array( '', '' );
				}
				$rows[] = array(
					'uid'       => (string) $row['uid'],
					'agreed_at' => (string) ( $row['submitted_at'] ?? '' ),
					'who'       => (string) ( $row['who'] ?? '' ),
					'email'     => (string) ( $row['who_email'] ?? '' ),
					'agreed_to' => (string) ( $one['question'] ?? '' ),
					'form'      => $forms[ $form_id ][0],
					'form_name' => $forms[ $form_id ][1],
				);
			}
		}

		$lines = array(
			\Cliezoo\Core\Csv::line(
				array(
					__( 'Agreed', 'cliezoo' ),
					__( 'Who', 'cliezoo' ),
					__( 'Their email', 'cliezoo' ),
					__( 'What they agreed to', 'cliezoo' ),
					__( 'On the form', 'cliezoo' ),
				)
			),
		);
		foreach ( $rows as $one ) {
			$lines[] = \Cliezoo\Core\Csv::line( array( $one['agreed_at'], $one['who'], $one['email'], $one['agreed_to'], $one['form_name'] ) );
		}

		return array(
			'rows' => $rows,
			'name' => 'consents-' . gmdate( 'Y-m-d' ) . '.csv',
			'csv'  => implode( "\r\n", $lines ) . "\r\n",
		);
	}

	/**
	 * A token saying when the page was drawn.
	 *
	 * Signed with the site's own salt so it cannot be made up, and carrying
	 * nothing but a timestamp — no session, no address, nothing to leak.
	 *
	 * @return string
	 */
	public function started_token(): string {
		$at = time();
		return $at . '.' . hash_hmac( 'sha256', (string) $at, wp_salt( 'cliezoo_form' ) );
	}

	/**
	 * Refuses answers that no person could have given.
	 *
	 * Two checks, both built in and neither of them a puzzle for the person
	 * filling the form in: a field nobody can see that only a robot fills,
	 * and how long the page was open. A CAPTCHA asks a human to prove
	 * themselves for a machine's benefit; these ask nothing.
	 *
	 * @param array<string, mixed> $in      What was sent.
	 * @param int                  $least   Seconds a page must have been open.
	 * @return void
	 * @throws ActionError When it does not look like a person.
	 */
	public function must_look_human( array $in, int $least ): void {
		if ( '' !== trim( (string) ( $in['website'] ?? '' ) ) ) {
			// The honeypot. Never says which check failed: a bot told why is
			// a bot that comes back working.
			throw ActionError::validation( __( 'That could not be sent. Please try again.', 'cliezoo' ) );
		}

		$said = explode( '.', (string) ( $in['started'] ?? '' ), 2 );
		$at   = (int) ( $said[0] ?? 0 );
		$sign = (string) ( $said[1] ?? '' );
		if ( $at <= 0 || ! hash_equals( hash_hmac( 'sha256', (string) $at, wp_salt( 'cliezoo_form' ) ), $sign ) ) {
			throw ActionError::validation( __( 'Please reload the page and try again.', 'cliezoo' ) );
		}

		$open = time() - $at;
		if ( $open < max( 0, $least ) ) {
			throw ActionError::validation( __( 'That could not be sent. Please try again.', 'cliezoo' ) );
		}
		if ( $open > self::TOO_OLD ) {
			throw ActionError::validation(
				__( 'This page has been open a long time. Please reload it and send your answers again.', 'cliezoo' )
			);
		}
	}

	/**
	 * Checks the answers against the questions, and says what is missing.
	 *
	 * @param array<int, array<string, mixed>> $fields The questions.
	 * @param array<string, mixed>             $given  What was answered.
	 * @return array<int, array<string, mixed>>
	 * @throws ActionError When something required is missing or malformed.
	 */
	public function checked( array $fields, array $given ): array {
		$types = FormsModule::types();
		$out   = array();

		foreach ( $fields as $field ) {
			$type = (string) ( $field['type'] ?? '' );
			$id   = (string) ( $field['id'] ?? '' );
			/**
			 * Filters whether a question was asked at all, given the other
			 * answers (Cliezoo Pro's conditions). One not asked is neither
			 * required nor kept, whatever was sent for it.
			 *
			 * @param bool  $asked  Whether it was.
			 * @param array $field  The question.
			 * @param array $given  Everything answered.
			 * @param array $fields Every question.
			 */
			if ( ! apply_filters( 'cliezoo_form_question_asked', true, $field, $given, $fields ) ) {
				continue;
			}
			if ( '' === $id || false === ( $types[ $type ]['asks'] ?? true ) ) {
				// Headings and the like are not answered, and a hidden field
				// is carried through as it was set: by the page's address, or
				// else the value the studio gave it, which the page never sends.
				$kept = $given[ $id ] ?? ( $field['default'] ?? null );
				if ( 'hidden' === $type && null !== $kept && '' !== (string) $kept ) {
					$out[] = array(
						'id'       => $id,
						'question' => (string) ( $field['label'] ?? $id ),
						'type'     => $type,
						'answer'   => mb_substr( (string) $kept, 0, 500 ),
					);
				}
				continue;
			}

			$answer = $given[ $id ] ?? null;
			$empty  = null === $answer
				|| ( is_string( $answer ) && '' === trim( $answer ) )
				|| ( is_array( $answer ) && ! $answer )
				// An address with every part blank: passed as given, a
				// required address was "answered" with nothing in it.
				|| ( 'address' === $type && is_array( $answer ) && '' === trim( implode( '', array_map( 'strval', array_filter( $answer, 'is_scalar' ) ) ) ) );

			if ( $empty ) {
				if ( ! empty( $field['required'] ) ) {
					throw ActionError::validation(
						sprintf(
							/* translators: %s: a question's label. */
							__( '"%s" is needed before this can be sent.', 'cliezoo' ),
							(string) ( $field['label'] ?? $id )
						)
					);
				}
				continue;
			}

			$out[] = array(
				'id'       => $id,
				'question' => (string) ( $field['label'] ?? $id ),
				'type'     => $type,
				'answer'   => $this->one_answer( $field, $type, $answer ),
			);
		}

		return $out;
	}

	/**
	 * The lowest and highest score a rating takes: its smallest and largest
	 * answer, one to five unless it says otherwise, ten at most. The public
	 * page draws the same (ratingScale in form.tsx).
	 *
	 * @param array<string, mixed> $field The question.
	 * @return array{0: int, 1: int}
	 */
	public static function rating_scale( array $field ): array {
		$low  = isset( $field['min'] ) && is_numeric( $field['min'] ) ? max( 1, (int) floor( (float) $field['min'] ) ) : 1;
		$high = isset( $field['max'] ) && is_numeric( $field['max'] ) ? min( 10, (int) floor( (float) $field['max'] ) ) : 5;
		return array( $low, max( $low, $high ) );
	}

	/**
	 * Whether a Y-m-d string is a day on the calendar.
	 *
	 * @param string $day The string.
	 * @return bool
	 */
	public static function is_date( string $day ): bool {
		return 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $day, $part )
			&& checkdate( (int) $part[2], (int) $part[3], (int) $part[1] );
	}

	/**
	 * One answer, in the shape its question calls for.
	 *
	 * @param array<string, mixed> $field  The question.
	 * @param string               $type   Its type.
	 * @param mixed                $answer What was given.
	 * @return mixed
	 * @throws ActionError When the answer is not one the question allows.
	 */
	private function one_answer( array $field, string $type, $answer ) {
		$label = (string) ( $field['label'] ?? $field['id'] ?? '' );

		$refuse = function ( string $why ) use ( $label ): void {
			throw ActionError::validation(
				sprintf(
					/* translators: 1: a question's label, 2: what is wrong with the answer. */
					__( '"%1$s": %2$s', 'cliezoo' ),
					$label,
					$why
				)
			);
		};

		if ( 'email' === $type ) {
			$said = sanitize_email( (string) $answer );
			if ( '' === $said || ! is_email( $said ) ) {
				$refuse( __( 'that is not an email address.', 'cliezoo' ) );
			}
			return $said;
		}

		// The phone custom field's rule: what a number is written with, and
		// at least one digit. "call me maybe" was kept as a phone (F-0292).
		if ( 'phone' === $type ) {
			$said = trim( mb_substr( (string) preg_replace( '/[^0-9+()\-. x]/', '', (string) $answer ), 0, 40 ) );
			if ( 1 !== preg_match( '/\d/', $said ) ) {
				$refuse( __( 'that is not a phone number.', 'cliezoo' ) );
			}
			return $said;
		}

		if ( 'url' === $type ) {
			$said  = esc_url_raw( trim( (string) $answer ) );
			$parts = '' === $said ? false : wp_parse_url( $said );
			if (
				! is_array( $parts )
				|| ! in_array( (string) ( $parts['scheme'] ?? '' ), array( 'http', 'https' ), true )
				|| '' === (string) ( $parts['host'] ?? '' )
			) {
				$refuse( __( 'that is not a web address.', 'cliezoo' ) );
			}
			return $said;
		}

		if ( in_array( $type, array( 'number', 'currency', 'rating' ), true ) ) {
			if ( ! is_numeric( $answer ) ) {
				$refuse( __( 'that is not a number.', 'cliezoo' ) );
			}
			$said = (float) $answer;
			// A rating runs over the scale the question was given (one to
			// five unless told otherwise, ten at most), the scale the page
			// draws. Capped at five, a rating out of ten never got past five
			// and one out of three drew stars it then refused (D-0202).
			if ( 'rating' === $type ) {
				list( $low, $high ) = self::rating_scale( $field );
				if ( $said < $low || $said > $high || floor( $said ) !== $said ) {
					$refuse(
						sprintf(
							/* translators: 1: the lowest rating, 2: the highest. */
							__( 'a rating is %1$d to %2$d.', 'cliezoo' ),
							$low,
							$high
						)
					);
				}
				return $said;
			}
			if ( isset( $field['min'] ) && $said < (float) $field['min'] ) {
				$refuse(
					sprintf(
						/* translators: %s: the smallest number allowed. */
						__( 'the smallest allowed is %s.', 'cliezoo' ),
						(string) $field['min']
					)
				);
			}
			if ( isset( $field['max'] ) && $said > (float) $field['max'] ) {
				$refuse(
					sprintf(
						/* translators: %s: the largest number allowed. */
						__( 'the largest allowed is %s.', 'cliezoo' ),
						(string) $field['max']
					)
				);
			}
			return $said;
		}

		if ( in_array( $type, array( 'dropdown', 'choice' ), true ) ) {
			$options = (array) ( $field['options'] ?? array() );
			if ( ! in_array( (string) $answer, array_map( 'strval', $options ), true ) ) {
				$refuse( __( 'that is not one of the choices.', 'cliezoo' ) );
			}
			return (string) $answer;
		}

		if ( 'checkboxes' === $type ) {
			$options = array_map( 'strval', (array) ( $field['options'] ?? array() ) );
			$said    = array_values( array_unique( array_map( 'strval', (array) $answer ) ) );
			foreach ( $said as $one ) {
				if ( ! in_array( $one, $options, true ) ) {
					$refuse( __( 'that is not one of the choices.', 'cliezoo' ) );
				}
			}
			return $said;
		}

		if ( 'consent' === $type ) {
			if ( ! $answer ) {
				$refuse( __( 'this has to be agreed to.', 'cliezoo' ) );
			}
			return true;
		}

		if ( in_array( $type, array( 'date', 'time', 'datetime' ), true ) ) {
			$pattern = array(
				'date'     => '/^\d{4}-\d{2}-\d{2}$/',
				'time'     => '/^\d{2}:\d{2}$/',
				'datetime' => '/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/',
			)[ $type ];
			$said    = (string) $answer;
			// The shape, then the calendar: 2026-13-45 and 99:99 have the
			// shape of a date and a time and are neither.
			$day  = 'time' === $type ? '' : substr( $said, 0, 10 );
			$hour = 'date' === $type ? '00:00' : substr( $said, 'time' === $type ? 0 : 11, 5 );
			if ( ! preg_match( $pattern, $said )
				|| ( '' !== $day && ! self::is_date( $day ) )
				|| ! preg_match( '/^([01]\d|2[0-3]):[0-5]\d$/', $hour ) ) {
				$refuse( __( 'that is not a date this site understands.', 'cliezoo' ) );
			}
			if ( 'date' === $type && isset( $field['min'] ) && is_string( $field['min'] ) && $said < $field['min'] ) {
				$refuse(
					sprintf(
						/* translators: %s: the earliest date allowed. */
						__( 'the earliest allowed is %s.', 'cliezoo' ),
						$field['min']
					)
				);
			}
			if ( 'date' === $type && isset( $field['max'] ) && is_string( $field['max'] ) && $said > $field['max'] ) {
				$refuse(
					sprintf(
						/* translators: %s: the latest date allowed. */
						__( 'the latest allowed is %s.', 'cliezoo' ),
						$field['max']
					)
				);
			}
			return $said;
		}

		if ( 'address' === $type ) {
			$said = array();
			foreach ( array( 'line1', 'line2', 'city', 'region', 'postcode', 'country' ) as $part ) {
				$said[ $part ] = mb_substr(
					wp_strip_all_tags( (string) ( ( is_array( $answer ) ? $answer : array() )[ $part ] ?? '' ) ),
					0,
					190
				);
			}
			// "x" is no address (every part blank is no answer at all, above).
			if ( ! is_array( $answer ) ) {
				$refuse( __( 'that is not an address.', 'cliezoo' ) );
			}
			return $said;
		}

		if ( 'file' === $type ) {
			// The receipt the upload gave (the file's uid and its signature),
			// swapped for the file once FormUploads::settle has checked it.
			// Bytes never come on this route.
			$said = trim( (string) $answer );
			return 1 === preg_match( '/^[0-9A-Z]{26}\.[0-9a-f]{64}$/', $said ) ? $said : '';
		}

		/**
		 * Filters the answer to a question of an add-on's own type: the
		 * answer kept, or null to treat it as words. Throw an ActionError to
		 * refuse it.
		 *
		 * @param mixed $kept   Null, or the answer to keep.
		 * @param array $field  The question.
		 * @param mixed $answer What was given.
		 */
		$own = apply_filters( 'cliezoo_form_answer', null, $field, $answer );
		if ( null !== $own ) {
			return $own;
		}

		// Everything else is words. Tags are stripped rather than escaped,
		// because an answer is text and never markup.
		$most = 'long_text' === $type ? 5000 : 500;
		return mb_substr( wp_strip_all_tags( (string) $answer ), 0, $most );
	}

	/**
	 * Keeps an answer, then makes whatever it was meant to make.
	 *
	 * @param array<string, mixed>             $form     The form.
	 * @param array<int, array<string, mixed>> $answers  The checked answers.
	 * @param array<string, mixed>             $evidence Where it came from.
	 * @param string                           $started  The page's own signed age,
	 *                                                   which is what tells one
	 *                                                   submission sent twice from
	 *                                                   two real answers apart.
	 * @return array<string, mixed>
	 */
	public function keep( array $form, array $answers, array $evidence, string $started = '' ): array {
		// The same answers, from the same page, twice: a double-click, or the
		// back button, or a phone on a bad line retrying. It is one answer,
		// and a second row would also count twice against a response limit.
		// So the first one's reply is given again rather than kept again.
		$once = $this->once_key( $form, $answers, $started );
		if ( '' === $once ) {
			return $this->keep_once( $form, $answers, $evidence, '' );
		}
		// One copy at a time: the key was only written once all the work was
		// done, so two copies arriving together both found it missing and
		// both were kept (G-0317). The second waits, then finds the reply.
		global $wpdb;
		$lock = 'cliezoo_' . md5( $once );
		$wpdb->get_var( $wpdb->prepare( 'SELECT GET_LOCK(%s, 10)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A named lock, not data.
		try {
			return $this->keep_once( $form, $answers, $evidence, $once );
		} finally {
			$wpdb->get_var( $wpdb->prepare( 'SELECT RELEASE_LOCK(%s)', $lock ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- A named lock, not data.
		}
	}

	/**
	 * Keeps an answer that is not already being kept.
	 *
	 * @param array<string, mixed>             $form     The form.
	 * @param array<int, array<string, mixed>> $answers  The checked answers.
	 * @param array<string, mixed>             $evidence Where it came from.
	 * @param string                           $once     The same-submission key, or ''.
	 * @return array<string, mixed>
	 */
	private function keep_once( array $form, array $answers, array $evidence, string $once ): array {
		if ( '' !== $once ) {
			$before = get_transient( $once );
			if ( is_array( $before ) ) {
				return $before;
			}
		}

		// Past the check above, so one submission sent twice counts once.
		$this->within_limits( $form, (string) ( $evidence['ip'] ?? '' ) );

		$by = $this->who( $answers );

		$repo = $this->plugin->service( 'form_answers' )->repository();
		/**
		 * Filters the answer row before it is kept: whose it is (a survey sent
		 * to one contact), what it scored. Its form and answers stay Free's.
		 *
		 * @param array $data    The row.
		 * @param array $form    The form.
		 * @param array $answers Question by question.
		 */
		$row = $repo->insert(
			array(
				'form_id' => (int) $form['id'],
				'answers' => (string) wp_json_encode( $answers ),
				'state'   => 'submitted',
			) + (array) apply_filters(
				'cliezoo_form_answer_row',
				array(
					'form_id'      => (int) $form['id'],
					'answers'      => (string) wp_json_encode( $answers ),
					'state'        => 'submitted',
					'who'          => $by['name'],
					'who_email'    => $by['email'],
					'client_id'    => ( (int) ( $form['client_id'] ?? 0 ) ) > 0 ? (int) $form['client_id'] : null,
					'contact_id'   => ( (int) ( $form['contact_id'] ?? 0 ) ) > 0 ? (int) $form['contact_id'] : null,
					'submitted_at' => gmdate( 'Y-m-d H:i:s' ),
					'evidence'     => (string) wp_json_encode( $evidence ),
				),
				$form,
				$answers
			)
		);

		// What was sent with it becomes the answer's: files, out of holding.
		$this->plugin->get( FormUploads::class )->attach( $answers, (int) $row['id'] );

		// The count lives on the form so a limit can be checked without
		// counting rows on every page view.
		$this->plugin->service( 'forms' )->repository()->update(
			(int) $form['id'],
			array( 'answers_count' => (int) ( $form['answers_count'] ?? 0 ) + 1 )
		);

		$made = null;
		$why  = '';
		try {
			$made = $this->make_something( $form, $answers, $by );
		} catch ( \Throwable $trouble ) {
			// The answers are already kept, which is the point: a studio can
			// read them and make the record by hand.
			$why = $trouble->getMessage();
		}

		if ( is_array( $made ) && ! empty( $made['type'] ) ) {
			$repo->update(
				(int) $row['id'],
				array(
					'made_type' => (string) $made['type'],
					'made_id'   => (int) $made['id'],
					'made_uid'  => (string) ( $made['uid'] ?? '' ),
				)
			);
		}

		try {
			$this->onto_the_client( $form, $answers );
		} catch ( \Throwable $trouble ) {
			// The answers are kept either way; the studio is told what did
			// not go onto the client, and can copy it across by hand.
			$why = '' !== $why ? $why . ' ' . $trouble->getMessage() : $trouble->getMessage();
		}

		$this->tell_them( $form, $by );
		$this->tell_us( $form, $by, $why );
		$this->on_their_timeline( $form, $by );

		// And the notification, which is a different thing from the email: the
		// email goes to one address the form names, the notification reaches
		// whoever is watching the form on whichever channels they chose. The
		// catalogue has offered "form.submitted" as a switch since M0 and
		// nothing has ever fired it.
		$notices = \Cliezoo\Platform\Notifications\SalesNotices::class;
		if ( $this->plugin->container()->has( $notices ) ) {
			$this->plugin->get( $notices )->form_answered( $form );
		}

		/**
		 * An answer was kept, with what it turned into.
		 *
		 * @param array $form    The form.
		 * @param array $answer  The answer row (made_type, made_uid).
		 * @param array $answers Question by question: id, type, question, answer.
		 */
		do_action( 'cliezoo_form_answered', $form, (array) $repo->find( (int) $row['id'] ), $answers );

		/**
		 * Filters what the person answering is told and where they go next
		 * (Cliezoo Pro sends an order to be paid).
		 *
		 * @param array $said    kept, thanks, go_to.
		 * @param array $form    The form.
		 * @param array $answer  The answer row.
		 * @param array $answers Question by question.
		 */
		$said = (array) apply_filters(
			'cliezoo_form_kept',
			array(
				'kept'   => true,
				'thanks' => Forms::thanks_html( (string) ( Forms::settings_of( $form )['thanks'] ?? '' ) ),
				'go_to'  => (string) ( Forms::settings_of( $form )['go_to'] ?? '' ),
			),
			$form,
			(array) $repo->find( (int) $row['id'] ),
			$answers
		);
		if ( '' !== $once ) {
			set_transient( $once, $said, self::SAME_AGAIN );
		}
		return $said;
	}

	/**
	 * Refuses an answer over the hour's limits: one visitor to one form, and
	 * the whole site. Each is a Settings → Forms number; 0 turns it off.
	 *
	 * @param array<string, mixed> $form    The form.
	 * @param string               $address Who is sending.
	 * @return void
	 * @throws ActionError When either limit is reached.
	 */
	private function within_limits( array $form, string $address ): void {
		$settings = $this->plugin->settings();
		$visitor  = max( 0, (int) $settings->get( 'forms', 'per_visitor_hour', 10 ) );
		$site     = max( 0, (int) $settings->get( 'forms', 'per_site_hour', 200 ) );
		if ( ( $visitor > 0 && RateLimiter::hit( 'form_answer|' . (int) $form['id'] . '|' . $address, $visitor, HOUR_IN_SECONDS ) )
			|| ( $site > 0 && RateLimiter::hit( 'form_answer|site', $site, HOUR_IN_SECONDS ) ) ) {
			throw ActionError::rate_limited( __( 'Too many answers have been sent just now. Try again in a while.', 'cliezoo' ), HOUR_IN_SECONDS );
		}
	}

	/**
	 * The key that recognises the same submission arriving twice.
	 *
	 * The form, the page's own signed age, and the answers themselves. Two
	 * clicks on one page send all three identically; somebody answering the
	 * same form again a week later has reloaded the page, so the age token is
	 * different and their second answer is kept as a second answer — which it
	 * is. A form page that somehow sent no age token gets no key and no
	 * protection, rather than every visitor sharing one.
	 *
	 * @param array<string, mixed>             $form    The form.
	 * @param array<int, array<string, mixed>> $answers The checked answers.
	 * @param string                           $started The signed page age.
	 * @return string
	 */
	private function once_key( array $form, array $answers, string $started ): string {
		if ( '' === $started ) {
			return '';
		}
		return 'cliezoo_form_once_' . hash(
			'sha256',
			(int) $form['id'] . '|' . $started . '|' . (string) wp_json_encode( $answers )
		);
	}

	/**
	 * Who answered, read off the answers themselves.
	 *
	 * @param array<int, array<string, mixed>> $answers The answers.
	 * @return array{name: string, email: string, phone: string}
	 */
	private function who( array $answers ): array {
		$by = array(
			'name'  => '',
			'email' => '',
			'phone' => '',
		);
		foreach ( $answers as $one ) {
			$type = (string) ( $one['type'] ?? '' );
			$said = $one['answer'] ?? '';
			if ( ! is_string( $said ) || '' === $said ) {
				continue;
			}
			if ( 'name' === $type && '' === $by['name'] ) {
				$by['name'] = $said;
			}
			if ( 'email' === $type && '' === $by['email'] ) {
				$by['email'] = $said;
			}
			if ( 'phone' === $type && '' === $by['phone'] ) {
				$by['phone'] = $said;
			}
		}
		return $by;
	}

	/**
	 * A client (with whoever answered as its contact), a contact on the
	 * form's client, or a task on the board the form names — made as the
	 * form's owner, so the owner's own permissions decide whether it can be.
	 * Somebody already known by their email is not made twice.
	 *
	 * @param string                                            $makes   client, contact or task.
	 * @param array<string, mixed>                              $form    The form.
	 * @param array<int, array<string, mixed>>                  $answers The answers.
	 * @param array{name: string, email: string, phone: string} $by      Who answered.
	 * @param array<string, mixed>                              $mapped  Answers mapped to fields.
	 * @param string                                            $said    The answers as words.
	 * @param int|null                                          $owner   Who it is given to (a member id), if anybody.
	 * @return array{type: string, id: int, uid: string}|null
	 */
	private function make_for_owner( string $makes, array $form, array $answers, array $by, array $mapped, string $said, ?int $owner = null ): ?array {
		$actor = $this->plugin->actor();
		$found = static fn( array $row, string $type ): array => array(
			'type' => $type,
			'id'   => (int) $row['id'],
			'uid'  => (string) $row['uid'],
		);
		// The person the form gives what it makes to: read for leads only,
		// so a task or a client from a form went to nobody (D-0214).
		$given = null !== $owner ? (string) ( $this->plugin->service( 'members' )->repository()->find( $owner )['uid'] ?? '' ) : '';

		if ( 'task' === $makes ) {
			$settings = Forms::settings_of( $form );
			$made     = $this->plugin->service( 'tasks' )->create(
				$actor,
				array_filter(
					array(
						'board'       => (string) ( $settings['board'] ?? '' ),
						'list'        => (string) ( $settings['list'] ?? '' ),
						'title'       => $this->first_line( $answers, (string) $form['name'] ),
						'description' => $said,
						'owner'       => $given,
					)
				)
			);
			if ( '' !== $given ) {
				$this->plugin->get( \Cliezoo\Platform\Boards\Tasks::class )->set_people( $actor, (string) $made['uid'], array( $given ), 'assignee' );
			}
			// What a question maps onto lands on the task too (D-0214).
			$this->custom_onto( 'tasks', (string) $made['uid'], $mapped );
			$row = $this->plugin->service( 'tasks' )->repository()->find_by_uid( (string) $made['uid'] );
			return is_array( $row ) ? $found( $row, 'tasks' ) : null;
		}

		$email    = sanitize_email( $by['email'] );
		$contacts = $this->plugin->service( 'contacts' )->repository();
		$known    = '' !== $email ? $contacts->first( array( 'email' => $email ) ) : null;

		if ( 'contact' === $makes ) {
			$client = (int) ( $form['client_id'] ?? 0 );
			if ( is_array( $known ) && (int) ( $known['client_id'] ?? 0 ) === $client ) {
				// Known already: what they said this time fills what was
				// missing, rather than being dropped (D-0214, B-0132).
				$this->fill_known( 'contacts', $known, $by, $mapped );
				return $found( $known, 'contacts' );
			}
			$made = $this->plugin->service( 'contacts' )->create(
				$actor,
				array_filter(
					array(
						'name'   => '' !== $by['name'] ? $by['name'] : $email,
						'email'  => $email,
						'phone'  => $by['phone'],
						'client' => (string) ( $this->plugin->service( 'clients' )->repository()->find( $client )['uid'] ?? '' ),
					)
				)
			);
			$this->custom_onto( 'contacts', (string) $made['uid'], $mapped );
			$row = $contacts->find_by_uid( (string) $made['uid'] );
			return is_array( $row ) ? $found( $row, 'contacts' ) : null;
		}

		// A client: the one they already belong to, or a new one with them as
		// its first contact.
		if ( is_array( $known ) && (int) ( $known['client_id'] ?? 0 ) > 0 ) {
			$client = $this->plugin->service( 'clients' )->repository()->find( (int) $known['client_id'] );
			if ( is_array( $client ) ) {
				$this->fill_known( 'contacts', $known, $by, array() );
				$this->fill_known( 'clients', $client, $by, $mapped );
				return $found( $client, 'clients' );
			}
		}
		$name = (string) ( $mapped['business_name'] ?? ( $mapped['company'] ?? '' ) );
		$made = $this->plugin->service( 'clients' )->create(
			$actor,
			array_filter(
				array(
					'name'        => '' !== trim( $name ) ? $name : ( '' !== $by['name'] ? $by['name'] : __( 'Someone from a form', 'cliezoo' ) ),
					'email'       => $email,
					'phone'       => $by['phone'],
					'website'     => esc_url_raw( (string) ( $mapped['website'] ?? '' ) ),
					'description' => (string) $form['name'] . "\n\n" . $said,
					'owner'       => $given,
				)
			)
		);
		if ( '' !== $email || '' !== $by['name'] ) {
			$this->plugin->service( 'contacts' )->create(
				$actor,
				array_filter(
					array(
						'name'   => '' !== $by['name'] ? $by['name'] : $email,
						'email'  => $email,
						'phone'  => $by['phone'],
						'client' => (string) $made['uid'],
					)
				)
			);
		}
		$this->custom_onto( 'clients', (string) $made['uid'], $mapped );
		$row = $this->plugin->service( 'clients' )->repository()->find_by_uid( (string) $made['uid'] );
		return is_array( $row ) ? $found( $row, 'clients' ) : null;
	}

	/**
	 * Makes whatever the form said it would make.
	 *
	 * @param array<string, mixed>                              $form    The form.
	 * @param array<int, array<string, mixed>>                  $answers The answers.
	 * @param array{name: string, email: string, phone: string} $by Who answered.
	 * @return array{type: string, id: int, uid: string}|null
	 */
	private function make_something( array $form, array $answers, array $by ): ?array {
		/**
		 * What this form's answers become.
		 *
		 * @param string $makes   lead, request or nothing.
		 * @param array  $form    The form.
		 * @param array  $answers The checked answers.
		 */
		$makes = (string) apply_filters(
			'cliezoo_form_makes',
			(string) ( Forms::settings_of( $form )['makes'] ?? 'nothing' ),
			$form,
			$answers
		);
		if ( 'nothing' === $makes ) {
			return null;
		}

		// Whatever a question said it maps to, plus what the answers say about
		// who sent them. Read from the form's own questions: an answer keeps
		// what was asked and what was said, and where it goes is the form's
		// to decide, not the answer's.
		$goes_to = array();
		foreach ( Forms::fields_of( $form ) as $field ) {
			if ( '' !== (string) ( $field['maps_to'] ?? '' ) ) {
				$goes_to[ (string) ( $field['id'] ?? '' ) ] = (string) $field['maps_to'];
			}
		}
		$mapped = array();
		foreach ( $answers as $one ) {
			$to = $goes_to[ (string) ( $one['id'] ?? '' ) ] ?? '';
			if ( '' !== $to && is_scalar( $one['answer'] ?? null ) ) {
				$mapped[ $to ] = $one['answer'];
			}
		}

		$said = $this->as_words( $answers );
		// Whoever the form says picks these up, if it says anybody.
		$assign = (string) ( Forms::settings_of( $form )['assign'] ?? '' );
		$owner  = null;
		if ( '' !== $assign ) {
			$member = $this->plugin->service( 'members' )->repository()->find_by_uid( $assign );
			$owner  = $member && 'active' === (string) $member['status'] ? (int) $member['id'] : null;
		}
		// Left empty, it goes to whoever owns the form, as the builder says:
		// a lead was kept with nobody on it (D-0214).
		if ( null === $owner && (int) ( $form['owner_id'] ?? 0 ) > 0 ) {
			$member = $this->plugin->service( 'members' )->repository()->find( (int) $form['owner_id'] );
			$owner  = $member && 'active' === (string) $member['status'] ? (int) $member['id'] : null;
		}

		if ( 'lead' === $makes ) {
			// Somebody who wrote in before is the lead they already are: the
			// later answer is added to it, not a second lead (B-0132).
			$email = sanitize_email( $by['email'] );
			$known = '' !== $email ? $this->plugin->service( 'leads' )->repository()->first(
				array(
					'email'        => $email,
					'deleted_at'   => null,
					'converted_at' => null,
				)
			) : null;
			if ( is_array( $known ) ) {
				$this->plugin->service( 'leads' )->repository()->update(
					(int) $known['id'],
					array(
						'notes' => trim( (string) ( $known['notes'] ?? '' ) . "\n\n" . (string) $form['name'] . ' (' . current_time( 'Y-m-d' ) . ")\n\n" . $said ),
					)
				);
				$this->fill_known(
					'leads',
					$known,
					$by,
					$mapped + array(
						'business_name' => (string) ( $mapped['business_name'] ?? ( $mapped['company'] ?? '' ) ),
					)
				);
				return array(
					'type' => 'leads',
					'id'   => (int) $known['id'],
					'uid'  => (string) $known['uid'],
				);
			}
			$lead = array(
				'name'          => '' !== $by['name'] ? $by['name'] : __( 'Someone from a form', 'cliezoo' ),
				'email'         => $by['email'],
				'phone'         => $by['phone'],
				'business_name' => (string) ( $mapped['business_name'] ?? ( $mapped['company'] ?? '' ) ),
				'website'       => esc_url_raw( (string) ( $mapped['website'] ?? '' ) ),
				// Where they found the studio, in the list's own words —
				// their website — and how the lead came in, which is the
				// form. Which form it was is in the notes: a source list
				// that grows an entry per form stops being a source list.
				'source'        => Forms::website_source(),
				'origin'        => 'form',
				'notes'         => (string) $form['name'] . "\n\n" . $said,
				'owner_id'      => $owner,
			);
			// Made straight to the table, but with what every lead is given on
			// the way in: a number, the workspace's first status, its currency
			// and a score. Without them a lead from a form had no number, sat in
			// no column of the pipeline and in no status a list filters by.
			$leads = $this->plugin->entities()->get( 'leads' );
			/** This filter is documented in EntityService::create_row(). */
			$lead          = (array) apply_filters( 'cliezoo_leads_before_create', $lead, Actor::system(), $lead );
			$lead['score'] = $this->plugin->get( \Cliezoo\Platform\Leads\Leads::class )->score( $lead );
			if ( '' !== $leads->series && empty( $lead['number'] ) ) {
				$lead['number'] = cliezoo()->numbering()->next( $leads->series );
			}
			$made = $this->plugin->service( 'leads' )->repository()->insert( $lead );
			$this->custom_onto( 'leads', (string) ( $made['uid'] ?? '' ), $mapped );
			// Made straight to the table, so it is said here what a lead made
			// on its page says by itself (D-0314).
			do_action( 'cliezoo_record_created', $this->plugin->entities()->get( 'leads' ), (array) $made, Actor::system() );
			return array(
				'type' => 'leads',
				'id'   => (int) $made['id'],
				'uid'  => (string) ( $made['uid'] ?? '' ),
			);
		}

		if ( in_array( $makes, array( 'client', 'contact', 'task' ), true ) ) {
			// Cliezoo acts as the form's owner throughout, so every check along
			// the way asks about the same person, and back afterwards. Only
			// Cliezoo's own actor changes: the WordPress user of this request
			// (a visitor, signed in as nobody) is never switched.
			$member = (int) ( $form['owner_id'] ?? 0 ) > 0 ? $this->plugin->service( 'members' )->repository()->find( (int) $form['owner_id'] ) : null;
			if ( ! is_array( $member ) || 'active' !== (string) $member['status'] ) {
				return null;
			}
			$this->plugin->act_as( $this->plugin->get( Members::class )->actor_for( (int) $member['user_id'] ) );
			try {
				return $this->make_for_owner( $makes, $form, $answers, $by, $mapped, $said, $owner );
			} finally {
				$this->plugin->act_as( null );
			}
		}

		/**
		 * Makes a kind of record a module added to what forms can make.
		 *
		 * @param array|null $made    {type, id, uid}, or null for none.
		 * @param string     $makes   The kind.
		 * @param array      $form    The form.
		 * @param array      $answers The checked answers.
		 * @param array      $context who (name, email, phone), mapped, words, owner.
		 */
		$made = apply_filters(
			'cliezoo_form_make',
			null,
			$makes,
			$form,
			$answers,
			array(
				'who'    => $by,
				'mapped' => $mapped,
				'words'  => $said,
				'title'  => $this->first_line( $answers, (string) $form['name'] ),
				'owner'  => $owner,
			)
		);
		return is_array( $made ) && ! empty( $made['type'] ) ? $made : null;
	}

	/**
	 * The answers as something a person can read in a note.
	 *
	 * @param array<int, array<string, mixed>> $answers The answers.
	 * @return string
	 */
	public function as_words( array $answers ): string {
		$lines = array();
		foreach ( $answers as $one ) {
			$said = $one['answer'] ?? '';
			if ( is_array( $said ) ) {
				$said = implode( ', ', array_map( 'strval', array_filter( $said, 'is_scalar' ) ) );
			}
			if ( is_bool( $said ) ) {
				$said = $said ? __( 'yes', 'cliezoo' ) : __( 'no', 'cliezoo' );
			}
			if ( '' === (string) $said ) {
				continue;
			}
			$lines[] = (string) ( $one['question'] ?? '' ) . ': ' . (string) $said;
		}
		return implode( "\n", $lines );
	}

	/**
	 * Something to call the record this answer makes.
	 *
	 * @param array<int, array<string, mixed>> $answers The answers.
	 * @param string                           $fallback The form's name.
	 * @return string
	 */
	private function first_line( array $answers, string $fallback ): string {
		foreach ( $answers as $one ) {
			if ( in_array( (string) ( $one['type'] ?? '' ), array( 'short_text', 'long_text' ), true ) ) {
				$said = trim( (string) ( $one['answer'] ?? '' ) );
				if ( '' !== $said ) {
					return mb_substr( $said, 0, 120 );
				}
			}
		}
		return $fallback;
	}

	/**
	 * Acknowledges an answer, where there is an address to acknowledge it to.
	 *
	 * Somebody who filled a form in and heard nothing assumes it did not work
	 * and fills it in again — which is how one enquiry becomes three.
	 *
	 * @param array<string, mixed>                              $form The form.
	 * @param array{name: string, email: string, phone: string} $by Who answered.
	 * @return void
	 */
	private function tell_them( array $form, array $by ): void {
		if ( '' === $by['email'] || empty( Forms::settings_of( $form )['reply'] ) ) {
			return;
		}
		// A few an hour to one address: a form must not become a way to mail
		// somebody who never asked for it. The answer is kept either way.
		if ( RateLimiter::hit( 'form_received|' . strtolower( $by['email'] ), self::ACKS_PER_HOUR, HOUR_IN_SECONDS ) ) {
			return;
		}
		$this->plugin->get( Mailer::class )->queue(
			'form_received',
			$by['email'],
			array(
				'form'   => array( 'name' => (string) $form['name'] ),
				'person' => array( 'name' => $by['name'] ),
			)
		);
	}

	/**
	 * The client fields a questionnaire's answers may fill in: what a client
	 * can reasonably say about themselves. Never their email (what invoices
	 * are addressed to), who owns them, their rates or their status — those
	 * are the studio's to set.
	 */
	private const CLIENT_SAYS = array( 'legal_name', 'website', 'tax_number', 'phone', 'head_count', 'industry', 'timezone', 'language', 'description' );

	/**
	 * Writes a questionnaire's mapped answers onto the client it was asked of.
	 *
	 * A questionnaire is answered for one known client, so a question the
	 * studio mapped to "website" or "tax number" fills that in on the client
	 * — onboarding answers belong on the record, not only in a list of
	 * answers somebody has to copy from.
	 *
	 * @param array<string, mixed>             $form    The form.
	 * @param array<int, array<string, mixed>> $answers The checked answers.
	 * @return void
	 */
	private function onto_the_client( array $form, array $answers ): void {
		$client = (int) ( $form['client_id'] ?? 0 );
		if ( 'questionnaire' !== (string) ( $form['kind'] ?? '' ) || $client <= 0 ) {
			return;
		}
		$goes_to = array();
		foreach ( Forms::fields_of( $form ) as $field ) {
			$to = preg_replace( '/^client\./', '', (string) ( $field['maps_to'] ?? '' ) );
			if ( in_array( $to, self::CLIENT_SAYS, true ) || str_starts_with( $to, 'custom.' ) ) {
				$goes_to[ (string) ( $field['id'] ?? '' ) ] = $to;
			}
		}
		$values = array();
		foreach ( $answers as $one ) {
			$to = $goes_to[ (string) ( $one['id'] ?? '' ) ] ?? '';
			if ( '' !== $to && is_scalar( $one['answer'] ?? null ) && '' !== (string) $one['answer'] ) {
				$values[ $to ] = $one['answer'];
			}
		}
		if ( ! $values ) {
			return;
		}
		$row = $this->plugin->service( 'clients' )->repository()->find( $client );
		if ( ! is_array( $row ) || ! empty( $row['deleted_at'] ) ) {
			return;
		}
		// Written for the form's owner, so only what they could change on the
		// client themselves: a questionnaire is not a way round not being
		// allowed to edit a client. The answers are kept either way.
		$owner  = (int) ( $form['owner_id'] ?? 0 );
		$member = $owner > 0 ? $this->plugin->service( 'members' )->repository()->find( $owner ) : null;
		if ( ! is_array( $member ) || 'active' !== (string) ( $member['status'] ?? '' ) || (int) ( $member['user_id'] ?? 0 ) <= 0 ) {
			return;
		}
		$as = $this->plugin->get( Members::class )->actor_for( (int) $member['user_id'] );
		if ( ! $this->plugin->policy()->can( $as, Policy::UPDATE, $this->plugin->entities()->get( 'clients' ), (array) $row ) ) {
			return;
		}
		$custom = array_filter( $values, static fn( string $key ): bool => str_starts_with( $key, 'custom.' ), ARRAY_FILTER_USE_KEY );
		$values = array_diff_key( $values, $custom );
		// Through the service, so each value is checked as if typed on the
		// client's own page, and the change is on the client's history.
		if ( $values ) {
			$this->plugin->service( 'clients' )->update( Actor::system(), (string) $row['uid'], $values );
		}
		$this->custom_onto( 'clients', (string) $row['uid'], $custom );
	}

	/**
	 * What somebody already known said this time, filling what their record
	 * was missing and never writing over what it had (D-0214, B-0132).
	 *
	 * @param string                                            $entity Entity name.
	 * @param array<string, mixed>                              $row    The record they are.
	 * @param array{name: string, email: string, phone: string} $by     Who answered.
	 * @param array<string, mixed>                              $mapped Where each answer goes => the answer.
	 * @return void
	 */
	private function fill_known( string $entity, array $row, array $by, array $mapped ): void {
		$fill = array();
		foreach ( array(
			'name'          => (string) ( $by['name'] ?? '' ),
			'phone'         => (string) ( $by['phone'] ?? '' ),
			'website'       => esc_url_raw( (string) ( $mapped['website'] ?? '' ) ),
			'business_name' => (string) ( $mapped['business_name'] ?? '' ),
		) as $key => $said ) {
			if ( '' !== trim( $said ) && array_key_exists( $key, $row ) && '' === trim( (string) $row[ $key ] ) ) {
				$fill[ $key ] = $said;
			}
		}
		if ( $fill ) {
			$this->plugin->service( $entity )->repository()->update( (int) $row['id'], $fill );
		}
		// The studio's own fields too: only those still empty. Anyone can
		// type a known address into a public form, so an answer never
		// replaces what the record already says.
		$this->custom_onto( $entity, (string) $row['uid'], $mapped, (int) $row['id'] );
	}

	/**
	 * Fills the studio's own fields from answers mapped to "custom.<key>".
	 *
	 * Checked as if typed on the record's page. A value the field will not
	 * take is left off the record — the answer itself is kept whatever
	 * happens, and a form is never refused for a field its sender cannot see.
	 *
	 * @param string               $entity Entity name.
	 * @param string               $uid    The record.
	 * @param array<string, mixed> $mapped Where each answer goes => the answer.
	 * @param int                  $known  An existing record's id: only its empty fields are filled.
	 * @return void
	 */
	private function custom_onto( string $entity, string $uid, array $mapped, int $known = 0 ): void {
		$custom = array();
		foreach ( $mapped as $to => $answer ) {
			if ( str_starts_with( (string) $to, 'custom.' ) && is_scalar( $answer ) && '' !== (string) $answer ) {
				$custom[ substr( (string) $to, 7 ) ] = $answer;
			}
		}
		if ( ! $custom || '' === $uid ) {
			return;
		}
		if ( $known > 0 && $this->plugin->entities()->has( $entity ) ) {
			$had = (array) ( $this->plugin->get( \Cliezoo\Platform\CustomFields\CustomFields::class )->values_for( $this->plugin->entities()->get( $entity ), array( $known ) )[ $known ] ?? array() );
			foreach ( array_keys( $custom ) as $key ) {
				$value = $had[ $key ] ?? null;
				if ( null !== $value && '' !== $value && array() !== $value ) {
					unset( $custom[ $key ] );
				}
			}
		}
		foreach ( $custom as $key => $answer ) {
			try {
				$this->plugin->service( $entity )->update( Actor::system(), $uid, array( 'custom' => array( $key => $answer ) ) );
			} catch ( ActionError $error ) {
				unset( $error );
			}
		}
	}

	/**
	 * Puts an answer on the timeline of the client it was asked of.
	 *
	 * A questionnaire sent to a client is part of that client's story, and
	 * the timeline is where the team reads the story. Recorded against the
	 * client rather than the answer, so it sits with everything else about
	 * them; the answer itself is read on the form.
	 *
	 * @param array<string, mixed>                              $form The form.
	 * @param array{name: string, email: string, phone: string} $by   Who answered.
	 * @return void
	 */
	private function on_their_timeline( array $form, array $by ): void {
		$client = (int) ( $form['client_id'] ?? 0 );
		if ( $client <= 0 ) {
			return;
		}
		$row = $this->plugin->service( 'clients' )->repository()->find( $client );
		if ( ! $row ) {
			return;
		}
		$this->plugin->get( ActivityLog::class )->record(
			$this->plugin->entities()->get( 'clients' ),
			(array) $row,
			'answered',
			Actor::system(),
			array( 'form' => (string) ( $form['uid'] ?? '' ) ),
			false,
			sprintf(
				/* translators: 1: who answered, 2: the form's name. */
				__( '%1$s answered %2$s', 'cliezoo' ),
				'' !== $by['name'] ? $by['name'] : __( 'Someone', 'cliezoo' ),
				(string) ( $form['name'] ?? '' )
			)
		);
	}

	/**
	 * Tells the studio somebody answered.
	 *
	 * @param array<string, mixed>                              $form The form.
	 * @param array{name: string, email: string, phone: string} $by Who answered.
	 * @param string                                            $why  Why no record was made, where that failed.
	 * @return void
	 */
	private function tell_us( array $form, array $by, string $why ): void {
		$to = (string) ( Forms::settings_of( $form )['notify'] ?? '' );
		if ( '' === $to ) {
			// The owner is a member; their address is their account's.
			$to = $this->plugin->get( Members::class )->email_of( (int) ( $form['owner_id'] ?? 0 ) );
		}
		if ( '' === $to ) {
			return;
		}
		$this->plugin->get( Mailer::class )->queue(
			'form_answered',
			$to,
			array(
				'form'   => array( 'name' => (string) $form['name'] ),
				'person' => array(
					'name'  => $by['name'],
					'email' => $by['email'],
				),
				'note'   => $why,
			)
		);
	}

	/**
	 * Marks an answer as read.
	 *
	 * @param Actor  $actor Who read it.
	 * @param string $uid   The answer.
	 * @return array<string, mixed>
	 */
	public function reviewed( Actor $actor, string $uid ): array {
		$service = $this->plugin->service( 'form_answers' );
		$row     = (array) $service->load( $actor, $uid, Policy::UPDATE );

		$service->repository()->update(
			(int) $row['id'],
			array(
				'state'       => 'reviewed',
				'reviewed_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);

		return $service->present(
			$actor,
			(array) $service->repository()->find( (int) $row['id'] )
		);
	}
}
