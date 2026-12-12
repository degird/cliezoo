<?php
/**
 * What somebody with no account sees at /cz/f/{token} and /cz/q/{token}.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Forms;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Core\Rest\RouteRegistry;
use Cliezoo\Platform\Records\PublicLinks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * The form as somebody fills it in.
 *
 * No session, because a form that asks for an account first is a form nobody
 * fills in. The link's token is the credential, and that is only safe because
 * the link layer resolves it: rate limited by address, locked after a wrong
 * passcode, every open logged, and nothing here ever takes a record's id from
 * whoever is asking.
 *
 * What comes back is the questions and nothing else. Not the form's settings,
 * not who it notifies, not what it makes — a page that has to be public should
 * carry only what it draws.
 */
final class FormPage {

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
	 * The two routes the public bundle calls.
	 *
	 * @param RouteRegistry $routes Routes.
	 * @return void
	 */
	public function routes( RouteRegistry $routes ): void {
		$json = function ( callable $work ): callable {
			return function ( \WP_REST_Request $request ) use ( $work ) {
				try {
					return new \WP_REST_Response( array( 'data' => $work( $request ) ), 200 );
				} catch ( ActionError $error ) {
					return $error->to_wp_error();
				}
			};
		};

		$routes->add(
			'/public/forms',
			array(
				'methods'             => 'POST',
				// The link token is the credential; resolve() rate-limits by
				// address and locks a link after a wrong passcode.
				'permission_callback' => '__return_true',
				'callback'            => $json(
					fn( \WP_REST_Request $request ): array => $this->open(
						$this->asked( $request ),
						(string) $request->get_param( 'passcode' ),
						// Answers saved to finish later are given back only
						// through the link itself, never through the form's
						// uid, which is not a secret.
						'' === (string) $request->get_param( 'record' ) && '' === (string) $request->get_param( 'slug' ),
						self::extras( $request )
					)
				),
			)
		);

		$routes->add(
			'/public/forms/answer',
			array(
				'methods'             => 'POST',
				'permission_callback' => '__return_true', // Public page: the link's token is the credential, checked (and rate-limited) in the callback.
				'callback'            => $json(
					fn( \WP_REST_Request $request ): array => $this->answer(
						$this->asked( $request ),
						(string) $request->get_param( 'passcode' ),
						(array) ( $request->get_param( 'answers' ) ?? array() ),
						array(
							'website' => (string) $request->get_param( 'website' ),
							'started' => (string) $request->get_param( 'started' ),
							'extras'  => self::extras( $request ),
						)
					)
				),
			)
		);

		$routes->add(
			'/public/forms/upload',
			array(
				'methods'             => 'POST',
				// The same credential as answering. The bytes are held apart
				// until an answer takes them up (FormUploads).
				'permission_callback' => '__return_true',
				'callback'            => $json(
					fn( \WP_REST_Request $request ): array => $this->upload(
						$this->asked( $request ),
						(string) $request->get_param( 'passcode' ),
						(string) $request->get_param( 'question' ),
						(string) $request->get_param( 'started' ),
						(array) ( $request->get_file_params()['file'] ?? array() )
					)
				),
			)
		);

		$routes->add(
			'/public/forms/progress',
			array(
				'methods'             => 'POST',
				// The same credential as answering: the questionnaire's link.
				'permission_callback' => '__return_true',
				'callback'            => $json(
					fn( \WP_REST_Request $request ): array => $this->save_progress(
						// The link itself, never the form's uid.
						(string) $request->get_param( 'token' ),
						(string) $request->get_param( 'passcode' ),
						(array) ( $request->get_param( 'answers' ) ?? array() )
					)
				),
			)
		);
	}

	/**
	 * Where a questionnaire's unfinished answers are kept.
	 *
	 * One per questionnaire rather than a row with the answers: it is asked of
	 * one client, whose link it is, and a half-written answer is not an
	 * answer — kept as one it would be counted, listed and acted on.
	 *
	 * @param array<string, mixed> $row The form.
	 * @return string
	 */
	public static function draft_key( array $row ): string {
		return 'cliezoo_form_draft_' . (int) $row['id'];
	}

	/**
	 * The answers saved to finish later, when they were saved for the client
	 * the questionnaire is for now. One reassigned to somebody else does not
	 * hand them the first client's half-written answers.
	 *
	 * @param array<string, mixed> $row The form.
	 * @return array<string, mixed>|null
	 */
	public static function draft_for( array $row ): ?array {
		$draft = get_option( self::draft_key( $row ), null );
		if ( ! is_array( $draft ) || (int) ( $draft['client_id'] ?? 0 ) !== (int) ( $row['client_id'] ?? 0 ) ) {
			return null;
		}
		return array(
			'answers'  => (array) ( $draft['answers'] ?? array() ),
			'saved_at' => (string) ( $draft['saved_at'] ?? '' ),
		);
	}

	/**
	 * How far a client has got with a questionnaire sent to them.
	 *
	 * Not started, in progress (answers saved to finish later), submitted,
	 * or reviewed once somebody at the studio has read it — and, while it is
	 * in progress, how many questions are left, which is what the client
	 * wants to know before they sit down to it. Nothing for a form that is
	 * not a questionnaire for one client.
	 *
	 * @param array<string, mixed> $row The form.
	 * @return array{state: string, total: int, left: int, saved_at: string}|null
	 */
	public function progress( array $row ): ?array {
		if ( 'questionnaire' !== (string) ( $row['kind'] ?? '' ) || (int) ( $row['client_id'] ?? 0 ) <= 0 ) {
			return null;
		}
		$types = FormsModule::types();
		$asks  = array_values(
			array_filter(
				Forms::fields_of( $row ),
				static fn( array $one ): bool => false !== ( $types[ (string) ( $one['type'] ?? '' ) ]['asks'] ?? true )
			)
		);
		$total = count( $asks );

		$latest = $this->plugin->service( 'form_answers' )->repository()->where(
			array(
				'form_id'   => (int) $row['id'],
				'client_id' => (int) $row['client_id'],
			),
			'-id',
			1
		);
		$answer = $latest ? $latest[0] : null;
		if ( is_array( $answer ) ) {
			return array(
				'state'    => 'reviewed' === (string) ( $answer['state'] ?? '' ) || ! empty( $answer['reviewed_at'] ) ? 'reviewed' : 'submitted',
				'total'    => $total,
				'left'     => 0,
				'saved_at' => '',
			);
		}

		$draft = self::draft_for( $row );
		if ( null === $draft ) {
			return array(
				'state'    => 'not_started',
				'total'    => $total,
				'left'     => $total,
				'saved_at' => '',
			);
		}
		$given = $draft['answers'];
		$done  = count(
			array_filter(
				$asks,
				static function ( array $one ) use ( $given ): bool {
					$value = $given[ (string) ( $one['id'] ?? '' ) ] ?? null;
					return is_array( $value ) ? (bool) array_filter( $value, static fn( $v ): bool => '' !== trim( (string) $v ) ) : '' !== trim( (string) $value );
				}
			)
		);
		return array(
			'state'    => 'in_progress',
			'total'    => $total,
			'left'     => max( 0, $total - $done ),
			'saved_at' => (string) $draft['saved_at'],
		);
	}

	/**
	 * Keeps what has been answered so far, to finish later.
	 *
	 * @param string               $token    The link's token.
	 * @param string               $passcode Its passcode, where it has one.
	 * @param array<string, mixed> $given    What has been answered.
	 * @return array{saved_at: string}
	 * @throws ActionError When there is nothing to keep it for.
	 */
	public function save_progress( string $token, string $passcode, array $given ): array {
		$row = $this->by_token( $token, $passcode );
		if ( ! $row ) {
			throw ActionError::validation( __( 'That link needs its passcode.', 'cliezoo' ) );
		}
		if ( 'questionnaire' !== (string) $row['kind'] ) {
			throw ActionError::validation( __( 'Only a questionnaire can be finished later.', 'cliezoo' ) );
		}
		if ( 'open' !== (string) $row['status'] || Forms::has_closed( $row ) ) {
			throw ActionError::validation(
				__( 'This form has closed and is not taking answers. Get in touch and somebody will help.', 'cliezoo' )
			);
		}

		// Only answers to questions it asks, as words: nothing checked yet,
		// because an unfinished answer is allowed to be unfinished.
		$ids  = array_column( Forms::fields_of( $row ), 'id' );
		$kept = array();
		foreach ( $given as $id => $value ) {
			if ( ! in_array( (string) $id, $ids, true ) ) {
				continue;
			}
			if ( is_array( $value ) ) {
				$kept[ (string) $id ] = array_map(
					static fn( $one ): string => mb_substr( sanitize_textarea_field( (string) $one ), 0, 5000 ),
					array_slice( array_filter( $value, 'is_scalar' ), 0, 50, true )
				);
			} elseif ( is_scalar( $value ) ) {
				$kept[ (string) $id ] = is_bool( $value ) ? $value : mb_substr( sanitize_textarea_field( (string) $value ), 0, 5000 );
			}
		}

		$at = gmdate( 'c' );
		update_option(
			self::draft_key( $row ),
			array(
				'answers'   => $kept,
				'saved_at'  => $at,
				'client_id' => (int) ( $row['client_id'] ?? 0 ),
			),
			false
		);
		return array( 'saved_at' => $at );
	}

	/**
	 * Which link is being read: the one in the address, or the one the form
	 * itself is published under.
	 *
	 * A form embedded in a WordPress page carries the form's uid, because a
	 * token printed into a page is a credential in every cache of that page
	 * and revoking the link would not take it back. The uid buys nothing on
	 * its own: it is only answered for a form somebody on the team has
	 * published, and what is found here goes straight to the link layer, which
	 * rate-limits, expires, revokes, counts and logs exactly as before.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return string The token, or '' — which the link layer refuses.
	 */
	private function asked( \WP_REST_Request $request ): string {
		$slug = (string) $request->get_param( 'slug' );
		if ( '' !== $slug ) {
			// Only a form for anybody, never a questionnaire.
			return $this->plugin->get( PublicLinks::class )->token_for_slug( 'forms', $slug, 'form' );
		}
		$record = (string) $request->get_param( 'record' );
		if ( '' === $record ) {
			return (string) $request->get_param( 'token' );
		}
		$links = $this->plugin->get( PublicLinks::class );
		$token = $links->published_token( 'forms', $record, 'form' );
		// A questionnaire is asked of one named client and is published under
		// its own purpose, so one can never be read as the other.
		return '' !== $token ? $token : $links->published_token( 'forms', $record, 'answers' );
	}

	/**
	 * The questions, and whether they can still be answered.
	 *
	 * @param string                $token    The link's token.
	 * @param string                $passcode Its passcode, where it has one.
	 * @param bool                  $own_link Whether it was opened by its link, not by the form's uid.
	 * @param array<string, string> $extras What the page sent for add-ons.
	 * @return array<string, mixed>
	 */
	public function open( string $token, string $passcode = '', bool $own_link = true, array $extras = array() ): array {
		$row = $this->by_token( $token, $passcode );
		if ( ! $row ) {
			return array( 'needs_passcode' => true );
		}

		$closed = Forms::has_closed( $row );
		$draft  = $own_link && 'questionnaire' === (string) $row['kind'] && ! $closed
			? self::draft_for( $row )
			: null;

		/**
		 * Filters the form as its public page reads it: an add-on adds what its
		 * own questions and rules need (Cliezoo Pro's CAPTCHA, products, a
		 * draft resumed by its key).
		 *
		 * @param array $page   The page's data.
		 * @param array $row    The form.
		 * @param array $extras What the page sent for add-ons (`extras`).
		 */
		return (array) apply_filters(
			'cliezoo_form_page',
			array(
				// What was answered before, to pick up where they left off.
				'draft'   => $draft,
				'name'    => (string) $row['name'],
				'kind'    => (string) $row['kind'],
				'intro'   => (string) ( $row['intro'] ?? '' ),
				// The questions, without where the studio files each answer.
				'fields'  => $closed ? array() : array_map(
					static fn( $field ) => is_array( $field ) ? array_diff_key( $field, array( 'maps_to' => true ) ) : $field,
					Forms::fields_of( $row )
				),
				'closed'  => $closed,
				// Only when it is a date somebody can act on. "It closed" with no
				// date reads as a fault; with one it reads as a deadline missed.
				'closes'  => (string) ( $row['closes_on'] ?? '' ),
				// This form's own look; empty where it takes the workspace's.
				'brand'   => array(
					'accent' => (string) ( Forms::settings_of( $row )['accent'] ?? '' ),
					'logo'   => (string) ( Forms::settings_of( $row )['logo'] ?? '' ),
					'header' => 'banner' === ( Forms::settings_of( $row )['header'] ?? '' ) ? 'banner' : 'plain',
				),
				// Signed, and carrying only a timestamp: the page has to be able
				// to say how long it was open without keeping anything about who
				// has it open.
				'started' => $this->plugin->get( FormAnswers::class )->started_token(),
			),
			$row,
			$extras
		);
	}

	/**
	 * What the page sent for add-ons, as words: a CAPTCHA's answer, a key to
	 * resume a draft. Never more than a few short strings.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return array<string, string>
	 */
	private static function extras( \WP_REST_Request $request ): array {
		$out = array();
		foreach ( array_slice( (array) ( $request->get_param( 'extras' ) ?? array() ), 0, 10, true ) as $key => $value ) {
			if ( is_scalar( $value ) && preg_match( '/^[a-z_]{1,40}$/', (string) $key ) ) {
				$out[ (string) $key ] = mb_substr( (string) $value, 0, 4000 );
			}
		}
		return $out;
	}

	/**
	 * Takes the answers.
	 *
	 * @param string               $token    The link's token.
	 * @param string               $passcode Its passcode, where it has one.
	 * @param array<string, mixed> $given    What was answered.
	 * @param array<string, mixed> $about    The honeypot and the page's age.
	 * @return array<string, mixed>
	 * @throws ActionError When the link needs a passcode, or the form has closed.
	 */
	public function answer( string $token, string $passcode, array $given, array $about ): array {
		$row = $this->by_token( $token, $passcode );
		if ( ! $row ) {
			throw ActionError::validation( __( 'That link needs its passcode.', 'cliezoo' ) );
		}

		if ( 'open' !== (string) $row['status'] || Forms::has_closed( $row ) ) {
			throw ActionError::validation(
				__( 'This form has closed and is not taking answers. Get in touch and somebody will help.', 'cliezoo' )
			);
		}

		$answers = $this->plugin->get( FormAnswers::class );
		$answers->must_look_human(
			$about,
			(int) $this->plugin->settings()->get( 'forms', 'least_seconds', 1 )
		);

		/**
		 * Lets an add-on refuse an answer before it is read: a CAPTCHA not
		 * passed. Throw an ActionError to refuse.
		 *
		 * @param array $row    The form.
		 * @param array $extras What the page sent for add-ons.
		 * @param array $given  What was answered.
		 */
		do_action( 'cliezoo_form_answering', $row, (array) ( $about['extras'] ?? array() ), $given );

		$checked = $answers->checked( Forms::fields_of( $row ), $given );
		if ( ! $checked ) {
			throw ActionError::validation( __( 'Nothing was answered.', 'cliezoo' ) );
		}
		$checked = $this->plugin->get( FormUploads::class )->settle( $row, $checked );

		$kept = $answers->keep(
			$row,
			$checked,
			$this->evidence(),
			(string) ( $about['started'] ?? '' )
		);
		// Sent: what was being finished later has been finished.
		delete_option( self::draft_key( $row ) );
		return $kept;
	}

	/**
	 * Takes a file for one question, before the answers are sent.
	 *
	 * @param string               $token    The link's token.
	 * @param string               $passcode Its passcode, where it has one.
	 * @param string               $question The question's id.
	 * @param string               $started  The page's own signed age.
	 * @param array<string, mixed> $file     The upload.
	 * @return array<string, mixed>
	 * @throws ActionError When the link needs a passcode, the form has closed, or the file is refused.
	 */
	public function upload( string $token, string $passcode, string $question, string $started, array $file ): array {
		$row = $this->by_token( $token, $passcode );
		if ( ! $row ) {
			throw ActionError::validation( __( 'That link needs its passcode.', 'cliezoo' ) );
		}
		if ( 'open' !== (string) $row['status'] || Forms::has_closed( $row ) ) {
			throw ActionError::validation( __( 'This form has closed and is not taking answers. Get in touch and somebody will help.', 'cliezoo' ) );
		}
		// Only from a page somebody has open: the same signed age the
		// answers carry, with no wait, since a file is chosen early.
		$this->plugin->get( FormAnswers::class )->must_look_human( array( 'started' => $started ), 0 );
		return $this->plugin->get( FormUploads::class )->take( $row, $question, $file, (string) ( $this->evidence()['ip'] ?? '' ) );
	}

	/**
	 * What can be said afterwards about where an answer came from.
	 *
	 * Kept because a form is the one door in this plugin anybody may walk
	 * through, so "was this real" has to be answerable. Kept hidden, because
	 * it is evidence rather than a column.
	 *
	 * @return array<string, mixed>
	 */
	private function evidence(): array {
		// The same address every other limit uses, so a trusted proxy's own
		// address is not mistaken for every visitor's.
		$ip = \Cliezoo\Core\Request::ip();
		$ua = isset( $_SERVER['HTTP_USER_AGENT'] )
			? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_USER_AGENT'] ) )
			: '';
		return array(
			'at'    => gmdate( 'c' ),
			'ip'    => $ip,
			'agent' => mb_substr( $ua, 0, 300 ),
		);
	}

	/**
	 * The form a public request means — by its link, its short address or
	 * its uid, with its passcode — for an add-on's own public routes, under
	 * the same rate limits and passcode lockouts. Null when it needs the
	 * passcode.
	 *
	 * @param \WP_REST_Request $request The request.
	 * @return array<string, mixed>|null
	 * @throws ActionError When the link is not a form's, or points at nothing.
	 */
	public function form_for( \WP_REST_Request $request ): ?array {
		return $this->by_token( $this->asked( $request ), (string) $request->get_param( 'passcode' ) );
	}

	/**
	 * The form a token points at, or null when the link wants a passcode.
	 *
	 * @param string $token    The token.
	 * @param string $passcode The passcode.
	 * @return array<string, mixed>|null
	 * @throws ActionError When the link is not a form's, or points at nothing.
	 */
	private function by_token( string $token, string $passcode ): ?array {
		$links = $this->plugin->get( PublicLinks::class );
		// The same engine answers a questionnaire, published under its own
		// purpose so one cannot be read as the other — and asked for in one
		// lookup, because a link of the wrong purpose is refused outright
		// rather than handed back empty for a second try.
		$said = $links->resolve( $token, $passcode, array( 'form', 'answers' ) );
		if ( ! empty( $said['needs_passcode'] ) ) {
			return null;
		}
		if ( 'forms' !== (string) ( $said['object_type'] ?? '' ) ) {
			throw ActionError::not_found();
		}
		$row = $this->plugin->service( 'forms' )->repository()->find( (int) $said['object_id'] );
		if ( ! is_array( $row ) || ! empty( $row['deleted_at'] ) ) {
			throw ActionError::not_found();
		}
		return (array) $row;
	}
}
