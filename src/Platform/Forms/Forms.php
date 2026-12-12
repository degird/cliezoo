<?php
/**
 * What a form works out about itself.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Forms;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Members\Members;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;
use Cliezoo\Platform\Records\PublicLinks;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * The questions, the closing date, and the link somebody answers on.
 *
 * Two rules matter here. A question type this site cannot draw is never
 * stored, for the same reason a document refuses a block it cannot render:
 * the failure would land on whoever is trying to fill the form in. And a form
 * is closed by arithmetic — its date, or its limit — rather than by a job that
 * might not have run, because a form still taking bookings a week after it
 * closed is worse than one that closed early.
 */
final class Forms {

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
	 * Everything a form decides for itself on the way into the database.
	 *
	 * @param array<string, mixed>      $data     What is about to be written.
	 * @param array<string, mixed>      $input    What was asked for.
	 * @param array<string, mixed>|null $existing The row as it stands, or null.
	 * @return array<string, mixed>
	 * @throws ActionError When the questions or the settings make no sense.
	 */
	public function work_out( array $data, array $input, ?array $existing ): array {
		$row = array_merge( (array) $existing, $data );

		if ( array_key_exists( 'fields', $input ) ) {
			$data['fields'] = (string) wp_json_encode( self::clean_fields( $input['fields'] ) );
		}

		if ( null === $existing || array_key_exists( 'settings', $input ) ) {
			$data['settings'] = (string) wp_json_encode(
				$this->clean_settings(
					$input['settings'] ?? ( $existing['settings'] ?? array() ),
					(string) ( $row['kind'] ?? 'lead' )
				)
			);
		}

		// Name and email held at the top when the studio asks for them; off
		// unless asked, because a form that insists on an address is a form
		// some people walk away from, and which forms need one is theirs to say.
		$settings = self::settings_of( array( 'settings' => $data['settings'] ?? ( $existing['settings'] ?? null ) ) );
		if ( ! empty( $settings['contact_locked'] ) && ( null === $existing || array_key_exists( 'fields', $input ) || array_key_exists( 'settings', $input ) ) ) {
			$data['fields'] = (string) wp_json_encode( self::lock_contact( self::fields_of( array_merge( $row, $data ) ) ) );
			$row['fields']  = $data['fields'];
		} elseif ( null !== $existing && array_key_exists( 'settings', $input ) && ! array_key_exists( 'fields', $input ) ) {
			// Let go: the questions stay, no longer held.
			$data['fields'] = (string) wp_json_encode(
				array_map(
					static function ( array $one ): array {
						unset( $one['locked'] );
						return $one;
					},
					self::fields_of( $row )
				)
			);
		}

		if ( array_key_exists( 'slug', $input ) ) {
			$data['slug'] = PublicLinks::clean_slug( $this->plugin, 'forms', $input['slug'], $existing );
		}
		// A questionnaire is one client's, reached by their link alone.
		$slug = array_key_exists( 'slug', $data ) ? $data['slug'] : ( $row['slug'] ?? null );
		if ( 'questionnaire' === (string) ( $row['kind'] ?? '' ) && ! empty( $slug ) ) {
			throw ActionError::validation( __( 'A questionnaire is reached by its client’s own link, never by a short address.', 'cliezoo' ) );
		}

		// A contact is made on the form's own client, so the form needs one.
		if ( 'contact' === (string) ( self::settings_of( array( 'settings' => $data['settings'] ?? ( $existing['settings'] ?? null ) ) )['makes'] ?? '' ) && (int) ( $row['client_id'] ?? 0 ) <= 0 ) {
			throw ActionError::validation( __( 'Say which client this form adds contacts to.', 'cliezoo' ) );
		}

		// A form with no questions can be a draft but cannot be opened: a
		// blank page with a Send button underneath is not a form.
		if ( 'open' === (string) ( $row['status'] ?? '' ) ) {
			$fields = self::fields_of( $row );
			if ( ! self::asks_anything( $fields ) ) {
				throw ActionError::validation(
					__( 'Add a question before opening this. A page with nothing to answer is not a form.', 'cliezoo' )
				);
			}
			// A questionnaire is sent to somebody. Opening one with nobody in
			// mind makes a link that anybody could answer as that client.
			if ( 'questionnaire' === (string) ( $row['kind'] ?? '' ) && (int) ( $row['client_id'] ?? 0 ) <= 0 ) {
				throw ActionError::validation(
					__( 'Say which client this questionnaire is for before opening it.', 'cliezoo' )
				);
			}
		}

		// A member, like every owner field, not the WordPress user behind one:
		// an answer is told to and emailed to whoever this names.
		if ( null === $existing && empty( $row['owner_id'] ) ) {
			$data['owner_id'] = $this->plugin->get( Members::class )->actor_for( get_current_user_id() )->member_id;
		}

		return $data;
	}

	/**
	 * The questions, checked.
	 *
	 * @param mixed $fields What was sent.
	 * @return array<int, array<string, mixed>>
	 * @throws ActionError When a question is not one this site can ask.
	 */
	public static function clean_fields( $fields ): array {
		if ( null === $fields || '' === $fields ) {
			return array();
		}
		if ( is_string( $fields ) ) {
			$fields = json_decode( $fields, true );
		}
		if ( ! is_array( $fields ) ) {
			throw ActionError::validation( __( 'A form is a list of questions.', 'cliezoo' ) );
		}

		$types = FormsModule::types();
		$seen  = array();
		$out   = array();
		foreach ( $fields as $at => $field ) {
			if ( ! is_array( $field ) ) {
				throw ActionError::validation( __( 'Every question has a type and a label.', 'cliezoo' ) );
			}
			$type = (string) ( $field['type'] ?? '' );
			FormsModule::must_be_a_type( $type );

			// Its own name in the answers. Given rather than guessed from the
			// label, so rewording a question does not orphan every answer
			// already given to it.
			$id = (string) ( $field['id'] ?? '' );
			$id = preg_replace( '/[^a-z0-9_]/', '', strtolower( $id ) ) ?? '';
			if ( '' === $id ) {
				$id = 'q' . ( (int) $at + 1 );
			}
			while ( in_array( $id, $seen, true ) ) {
				$id .= '_';
			}
			$seen[] = $id;

			$one = array(
				'id'    => $id,
				'type'  => $type,
				'label' => mb_substr( wp_strip_all_tags( (string) ( $field['label'] ?? '' ) ), 0, 300 ),
			);

			foreach ( array( 'placeholder', 'help', 'default' ) as $word ) {
				if ( '' !== (string) ( $field[ $word ] ?? '' ) ) {
					$one[ $word ] = mb_substr( wp_strip_all_tags( (string) $field[ $word ] ), 0, 300 );
				}
			}

			if ( ! empty( $field['required'] ) ) {
				$one['required'] = true;
			}

			// A list to pick from has to have something in it, or the question
			// cannot be answered at all.
			if ( ! empty( $types[ $type ]['options'] ) ) {
				$options = array_values(
					array_filter(
						array_map(
							static fn( $option ): string => mb_substr( wp_strip_all_tags( (string) $option ), 0, 200 ),
							(array) ( $field['options'] ?? array() )
						),
						static fn( string $option ): bool => '' !== trim( $option )
					)
				);
				if ( ! $options ) {
					throw ActionError::validation(
						sprintf(
							/* translators: %s: a question's label. */
							__( 'Give "%s" something to choose from.', 'cliezoo' ),
							$one['label']
						)
					);
				}
				$one['options'] = $options;
			}

			foreach ( array( 'min', 'max' ) as $edge ) {
				if ( ! isset( $field[ $edge ] ) || '' === (string) $field[ $edge ] ) {
					continue;
				}
				// A date's edges are dates: as numbers, "2026-03-01" was kept
				// as 2026 and let through anything after the year 2026.0.
				if ( 'date' === $type ) {
					$day = (string) $field[ $edge ];
					if ( FormAnswers::is_date( $day ) ) {
						$one[ $edge ] = $day;
					}
					continue;
				}
				$one[ $edge ] = (float) $field[ $edge ];
			}

			if ( 'file' === $type ) {
				// Only types a stranger may send at all. Anything else was
				// kept and then left out, so "mp4" or "image/*" allowed
				// nothing and a required file question could never be
				// answered (D-0202).
				$asked   = array_filter(
					array_map(
						static fn( string $part ): string => strtolower( ltrim( trim( $part ), '.' ) ),
						(array) preg_split( '/[\s,]+/', (string) ( $field['accept'] ?? '' ) )
					)
				);
				$unknown = array_diff( $asked, FormUploads::TYPES );
				if ( $unknown ) {
					throw ActionError::validation(
						sprintf(
							/* translators: 1: the types refused, 2: the types a form can take. */
							__( 'A form cannot take %1$s. It takes: %2$s.', 'cliezoo' ),
							implode( ', ', $unknown ),
							implode( ', ', FormUploads::TYPES )
						)
					);
				}
				$one['accept']   = mb_substr( (string) ( $field['accept'] ?? '' ), 0, 200 );
				$one['max_size'] = min( (int) ( $field['max_size'] ?? 0 ), 25 * MB_IN_BYTES );
			}

			// Which field on the record the answer belongs in. Named here so
			// the submit handler never has to guess from a label.
			if ( '' !== (string) ( $field['maps_to'] ?? '' ) ) {
				$one['maps_to'] = preg_replace( '/[^a-z0-9_.]/', '', strtolower( (string) $field['maps_to'] ) );
			}

			/**
			 * Filters one question as it is kept: an add-on keeps what its own
			 * question types and rules need (Cliezoo Pro's conditions, scores,
			 * grid rows), cleaned from what was sent. Its name, type and label
			 * stay Free's.
			 *
			 * @param array $one   The question, cleaned.
			 * @param array $field The question as sent.
			 */
			$one = array(
				'id'    => $one['id'],
				'type'  => $one['type'],
				'label' => $one['label'],
			) + (array) apply_filters( 'cliezoo_form_field_clean', $one, $field );

			$out[] = $one;
		}

		return $out;
	}

	/**
	 * The questions with a required name and email first, marked as held.
	 *
	 * The first of each already asked is the one kept, so its answers stay
	 * where they were; a missing one is added.
	 *
	 * @param array<int, array<string, mixed>> $fields The questions, checked.
	 * @return array<int, array<string, mixed>>
	 */
	public static function lock_contact( array $fields ): array {
		$held = array();
		foreach ( array(
			'name'  => __( 'Your name', 'cliezoo' ),
			'email' => __( 'Your email', 'cliezoo' ),
		) as $type => $label ) {
			$found = null;
			foreach ( $fields as $at => $field ) {
				if ( (string) ( $field['type'] ?? '' ) === $type ) {
					$found = $field;
					unset( $fields[ $at ] );
					break;
				}
			}
			$taken = array_map( static fn( array $one ): string => (string) ( $one['id'] ?? '' ), array_merge( $held, $fields ) );
			$id    = $type;
			while ( null === $found && in_array( $id, $taken, true ) ) {
				$id .= '_';
			}
			$held[] = array_merge(
				$found ?? array(
					'id'    => $id,
					'type'  => $type,
					'label' => $label,
				),
				array(
					'required' => true,
					'locked'   => true,
				)
			);
		}
		$rest = array_map(
			static function ( array $one ): array {
				unset( $one['locked'] );
				return $one;
			},
			array_values( $fields )
		);
		return array_merge( $held, $rest );
	}

	/**
	 * The settings, checked.
	 *
	 * @param mixed  $settings What was sent.
	 * @param string $kind     What the form is for.
	 * @return array<string, mixed>
	 * @throws ActionError When the settings ask for something impossible.
	 */
	private function clean_settings( $settings, string $kind ): array {
		if ( is_string( $settings ) ) {
			$settings = json_decode( $settings, true );
		}
		if ( ! is_array( $settings ) ) {
			$settings = array();
		}

		$makes = (string) ( $settings['makes'] ?? '' );
		if ( '' === $makes ) {
			// What each kind of form does unless it says otherwise.
			/**
			 * What a kind of form makes unless it says otherwise (Cliezoo Pro's
			 * request forms make requests).
			 *
			 * @param array $makes What each kind makes, by kind.
			 */
			$makes = (array) apply_filters( 'cliezoo_form_kind_makes', array( 'lead' => 'lead' ) );
			$makes = (string) ( $makes[ $kind ] ?? 'nothing' );
		}
		if ( ! array_key_exists( $makes, FormsModule::makes() ) ) {
			throw ActionError::validation( __( 'A form can make a lead, a task, or nothing at all.', 'cliezoo' ) );
		}

		$out = array(
			'makes'  => $makes,
			'thanks' => self::thanks_html( (string) ( $settings['thanks'] ?? '' ) ),
			// Where to send somebody afterwards. Only a plain http(s) address,
			// so a form cannot be turned into a redirect to anywhere at all.
			'go_to'  => '',
			'notify' => '',
			// Whether to acknowledge an answer by email.
			'reply'  => ! empty( $settings['reply'] ),
		);

		$out['contact_locked'] = ! empty( $settings['contact_locked'] );

		// A task goes on a board the form names, and into one of its lists
		// when it names one: a form that drops tasks wherever it finds room
		// is worse than one that does not make them.
		$out['board'] = '';
		$out['list']  = '';
		if ( 'task' === $makes ) {
			$board = $this->plugin->service( 'boards' )->repository()->find_by_uid( (string) ( $settings['board'] ?? '' ) );
			if ( ! is_array( $board ) || ! empty( $board['deleted_at'] ) ) {
				throw ActionError::validation( __( 'Choose the board its tasks go on.', 'cliezoo' ) );
			}
			$out['board'] = (string) $board['uid'];
			$list         = (string) ( $settings['list'] ?? '' );
			if ( '' !== $list ) {
				$found = $this->plugin->service( 'board_lists' )->repository()->find_by_uid( $list );
				if ( ! is_array( $found ) || (int) $found['board_id'] !== (int) $board['id'] ) {
					throw ActionError::validation( __( 'That list is not on the chosen board.', 'cliezoo' ) );
				}
				$out['list'] = $list;
			}
		}

		// The page's own look, where it differs from the workspace's: an
		// accent the buttons can carry white writing on, and a logo.
		$out['accent'] = '';
		$accent        = trim( (string) ( $settings['accent'] ?? '' ) );
		if ( '' !== $accent ) {
			if ( 1 !== preg_match( '/^#[0-9a-fA-F]{6}$/', $accent ) ) {
				throw ActionError::validation( __( 'That colour is not one a page can use. Give it as #rrggbb.', 'cliezoo' ) );
			}
			if ( self::contrast_with_white( $accent ) < 4.5 ) {
				throw ActionError::validation( __( 'White writing on that colour would be hard to read. Pick a darker one.', 'cliezoo' ) );
			}
			$out['accent'] = strtolower( $accent );
		}
		$out['logo'] = '';
		$logo        = trim( (string) ( $settings['logo'] ?? '' ) );
		if ( '' !== $logo ) {
			$clean = esc_url_raw( $logo, array( 'http', 'https' ) );
			if ( '' === $clean || strlen( $clean ) > 500 ) {
				throw ActionError::validation( __( 'That logo is not a picture address this site will show.', 'cliezoo' ) );
			}
			$out['logo'] = $clean;
		}
		// How the page's heading is drawn: on a band of the accent, or plain
		// on the page. Plain unless asked, so a form saved before keeps its look.
		$out['header'] = 'banner' === (string) ( $settings['header'] ?? '' ) ? 'banner' : 'plain';

		$go_to = trim( (string) ( $settings['go_to'] ?? '' ) );
		if ( '' !== $go_to ) {
			$clean = wp_http_validate_url( $go_to );
			if ( ! $clean ) {
				throw ActionError::validation( __( 'That address to send people to is not one this site will use.', 'cliezoo' ) );
			}
			$out['go_to'] = (string) $clean;
		}

		$notify = trim( (string) ( $settings['notify'] ?? '' ) );
		if ( '' !== $notify ) {
			if ( ! is_email( $notify ) ) {
				throw ActionError::validation( __( 'That address for notices is not an email address.', 'cliezoo' ) );
			}
			$out['notify'] = sanitize_email( $notify );
		}

		// Whose what it makes is, when the studio says so. Unset, a new lead
		// lands unassigned — the honest state for something nobody has
		// picked up — and that stays the default.
		$assign        = trim( (string) ( $settings['assign'] ?? '' ) );
		$out['assign'] = '';
		if ( '' !== $assign ) {
			$member = $this->plugin->service( 'members' )->repository()->find_by_uid( $assign );
			if ( ! $member || 'active' !== (string) $member['status'] || 'staff' !== (string) ( $member['kind'] ?? 'staff' ) ) {
				throw ActionError::validation( __( 'That person is not somebody on the team who can pick these up.', 'cliezoo' ) );
			}
			$out['assign'] = (string) $member['uid'];
		}

		return $out;
	}

	/**
	 * WCAG contrast between a colour and white.
	 *
	 * @param string $hex A #rrggbb colour.
	 * @return float
	 */
	public static function contrast_with_white( string $hex ): float {
		$light = 0.0;
		foreach ( array( 0.2126, 0.7152, 0.0722 ) as $at => $weight ) {
			$channel = hexdec( substr( $hex, 1 + $at * 2, 2 ) ) / 255;
			$light  += $weight * ( $channel <= 0.03928 ? $channel / 12.92 : ( ( $channel + 0.055 ) / 1.055 ) ** 2.4 );
		}
		return 1.05 / ( $light + 0.05 );
	}

	/**
	 * The words after sending, as the safe HTML they are kept and shown as.
	 *
	 * @param string $given What was written, as the editor's HTML.
	 * @return string
	 */
	public static function thanks_html( string $given ): string {
		// Formatting a studio writes with — bold, a list, a link to what
		// happens next — and nothing that runs. Balanced after the cut, so a
		// long one cut short does not leave a tag open on the page.
		$allowed = array(
			'p'          => array(),
			'br'         => array(),
			'strong'     => array(),
			'em'         => array(),
			'ul'         => array(),
			'ol'         => array( 'start' => true ),
			'li'         => array(),
			'blockquote' => array(),
			'h3'         => array(),
			'h4'         => array(),
			'h5'         => array(),
			'a'          => array(
				'href'   => true,
				'target' => true,
				'rel'    => true,
			),
		);
		$clean   = wp_kses( (string) preg_replace( '#<(script|style)[^>]*>.*?</\1>#is', '', $given ), $allowed, array( 'http', 'https', 'mailto' ) );
		return force_balance_tags( mb_substr( $clean, 0, 3000 ) );
	}

	/**
	 * A form's questions, however they are stored.
	 *
	 * @param array<string, mixed> $row The form.
	 * @return array<int, array<string, mixed>>
	 */
	public static function fields_of( array $row ): array {
		$fields = $row['fields'] ?? null;
		if ( is_string( $fields ) ) {
			$fields = json_decode( $fields, true );
		}
		return is_array( $fields ) ? array_values( array_filter( $fields, 'is_array' ) ) : array();
	}

	/**
	 * The lead source for somebody who found the studio through its own
	 * site — a form or a booking page on it — while "Website" is still one
	 * of the list's words; nothing once a studio has renamed or removed it.
	 *
	 * @return string
	 */
	public static function website_source(): string {
		/** This filter is documented in TaxonomiesModule::register(). */
		return apply_filters( 'cliezoo_list_value_valid', true, 'lead_source', 'website' ) ? 'website' : '';
	}

	/**
	 * A form's settings, however they are stored.
	 *
	 * @param array<string, mixed> $row The form.
	 * @return array<string, mixed>
	 */
	public static function settings_of( array $row ): array {
		$settings = $row['settings'] ?? null;
		if ( is_string( $settings ) ) {
			$settings = json_decode( $settings, true );
		}
		return is_array( $settings ) ? $settings : array();
	}

	/**
	 * Whether any of the fields actually asks something.
	 *
	 * @param array<int, array<string, mixed>> $fields The questions.
	 * @return bool
	 */
	public static function asks_anything( array $fields ): bool {
		$types = FormsModule::types();
		foreach ( $fields as $field ) {
			$type = (string) ( $field['type'] ?? '' );
			if ( isset( $types[ $type ] ) && false !== ( $types[ $type ]['asks'] ?? true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Whether a form has stopped taking answers.
	 *
	 * @param array<string, mixed> $row The form.
	 * @return bool
	 */
	public static function has_closed( array $row ): bool {
		if ( 'open' !== (string) ( $row['status'] ?? '' ) ) {
			return 'closed' === (string) ( $row['status'] ?? '' );
		}
		$closes = (string) ( $row['closes_on'] ?? '' );
		if ( '' !== $closes && $closes < gmdate( 'Y-m-d' ) ) {
			return true;
		}
		$most = (int) ( $row['max_answers'] ?? 0 );
		return $most > 0 && (int) ( $row['answers_count'] ?? 0 ) >= $most;
	}

	/**
	 * Opens or closes a form, and hands back its link.
	 *
	 * @param Actor  $actor Who is doing it.
	 * @param string $uid   The form.
	 * @param bool   $open  Open it, or close it.
	 * @return array<string, mixed>
	 */
	public function set_open( Actor $actor, string $uid, bool $open ): array {
		$service = $this->plugin->service( 'forms' );
		$row     = (array) $service->load( $actor, $uid, Policy::UPDATE );

		// Closed, not back to draft. Draft means it was never published and
		// closed means it was and is not now, and the difference is what the
		// public page reads: it says plainly that the form has closed instead
		// of showing the questions and then refusing the answers, which is
		// somebody typing out an enquiry for nothing. A form that was never
		// opened has nothing to close and stays a draft.
		$was     = (string) ( $row['status'] ?? 'draft' );
		$becomes = $open ? 'open' : ( 'draft' === $was ? 'draft' : 'closed' );
		$service->update( $actor, $uid, array( 'status' => $becomes ) );
		$fresh = (array) $service->repository()->find( (int) $row['id'] );

		return array(
			'form' => $service->present( $actor, $fresh ),
			'url'  => $open ? $this->link( $actor, $fresh ) : '',
		);
	}

	/**
	 * The address somebody answers this form on.
	 *
	 * One link kept rather than a new one each time, so an address a client
	 * bookmarked or a studio printed on a card keeps working.
	 *
	 * @param Actor                $actor Who is asking for it.
	 * @param array<string, mixed> $row   The form.
	 * @return string
	 */
	public function link( Actor $actor, array $row ): string {
		$purpose = 'questionnaire' === (string) $row['kind'] ? 'answers' : 'form';
		$links   = $this->plugin->get( PublicLinks::class );
		$found   = $links->for_record( $actor, 'forms', (string) $row['uid'] );
		foreach ( (array) ( $found['links'] ?? $found ) as $one ) {
			if ( is_array( $one ) && ! empty( $one['url'] ) && ( $one['purpose'] ?? '' ) === $purpose ) {
				return PublicLinks::shortened( (string) $one['url'], $row );
			}
		}
		$made = $links->create(
			$actor,
			array(
				'object_type' => 'forms',
				'uid'         => (string) $row['uid'],
				'purpose'     => $purpose,
			)
		);
		return PublicLinks::shortened( (string) ( $made['url'] ?? '' ), $row );
	}
}
