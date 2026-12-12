<?php
/**
 * Reading a spreadsheet into records, once somebody has said what is what.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Data;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Data\Entity;
use Cliezoo\Core\Data\FieldLabels;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;
use Cliezoo\Platform\Permissions\Policy;
use Cliezoo\Platform\Taxonomies\Taxonomies;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML (decision record 0002).

/**
 * Mapping, previewing, importing, and undoing.
 *
 * The same work does the preview and the import, with one flag between them, so
 * a preview cannot promise something the import then does differently. That is
 * the whole point of a preview: somebody about to put a thousand rows into a
 * workspace needs to know what will happen, not what usually happens.
 *
 * Rows are validated by the record layer itself rather than by a copy of its
 * rules living here, so a row refused by the importer is refused for the same
 * reason it would be refused on a form — and says so in the same words.
 */
final class Importer {

	/**
	 * How many rows one import takes.
	 *
	 * Rows past it are named as skipped rather than dropped in silence:
	 * somebody who imported 1,400 clients and was told "1,000 created" never
	 * heard about the other 400.
	 */
	public const LIMIT = 1000;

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
	 * The columns a spreadsheet may fill in, for one kind of record.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $kind  Entity name.
	 * @return array<string, mixed>
	 * @throws ActionError When that kind cannot be imported.
	 */
	public function columns( Actor $actor, string $kind ): array {
		$entity = $this->must_be_importable( $actor, $kind );
		$about  = DataModule::importable()[ $kind ];

		if ( 'invoices' === $kind ) {
			return array(
				'columns' => InvoiceImport::columns(),
				'match'   => 'number',
				// A finalised invoice is never corrected by a spreadsheet.
				'updates' => false,
				'label'   => (string) $about['label'],
				'limit'   => self::LIMIT,
			);
		}

		$out = array();
		foreach ( $entity->fields as $name => $field ) {
			if ( $field->readonly || $field->hidden ) {
				continue;
			}
			// A column the import would quietly drop for this person (a rate
			// they may not see) is not offered at all (F-0367).
			if ( ! $actor->sees_field( $entity, (string) $name, $field ) ) {
				continue;
			}
			if ( in_array( $field->type, array( 'json', 'file' ), true ) ) {
				// A cell cannot hold a list of blocks or a file.
				continue;
			}

			$says = '';
			if ( 'ref' === $field->type ) {
				// A spreadsheet has the client's name in it, not our id for
				// them, so a reference is matched by what it is called.
				$says = __( 'Matched by name; a row naming something that is not here is left.', 'cliezoo' );
			}
			if ( 'enum' === $field->type ) {
				// An editable list keeps its values in the lists, not on the
				// field, and said "One of: " followed by nothing.
				$allowed = '' !== $field->list && $this->plugin->container()->has( Taxonomies::class )
					? array_column( $this->plugin->get( Taxonomies::class )->values( $field->list ), 'label' )
					: (array) $field->options;
				$says    = $allowed ? sprintf(
					/* translators: %s: a comma-separated list of allowed values. */
					__( 'One of: %s', 'cliezoo' ),
					implode( ', ', $allowed )
				) : '';
			}
			if ( 'money' === $field->type ) {
				$says = __( 'As written — 250.00 is two hundred and fifty.', 'cliezoo' );
			}
			if ( 'date' === $field->type ) {
				$says = __( 'As 2026-04-01.', 'cliezoo' );
			}

			$out[] = array(
				'id'       => (string) $name,
				'label'    => '' !== $field->label ? $field->label : FieldLabels::for_column( (string) $name ),
				'kind'     => (string) $field->type,
				'required' => (bool) $field->required,
				'about'    => $says,
			);
		}

		return array(
			'columns' => $out,
			'match'   => (string) $about['match'],
			// Whether "correct the ones already here" means anything.
			'updates' => '' !== (string) $about['match'],
			'label'   => (string) $about['label'],
			'limit'   => self::LIMIT,
		);
	}

	/**
	 * What an import would do, without doing any of it.
	 *
	 * @param Actor                            $actor Who is importing.
	 * @param string                           $kind  Entity name.
	 * @param array<int, array<string, mixed>> $rows  Rows of column => value.
	 * @param array<string, mixed>             $in    mapping, match, update.
	 * @return array<string, mixed>
	 * @throws ActionError When a preview cannot be shown without writing.
	 */
	public function preview( Actor $actor, string $kind, array $rows, array $in ): array {
		$said = $this->work( $actor, $kind, $rows, $in, false );
		unset( $said['changes'] );
		return $said;
	}

	/**
	 * Imports, and keeps what it would take to undo it.
	 *
	 * @param Actor                            $actor Who is importing.
	 * @param string                           $kind  Entity name.
	 * @param array<int, array<string, mixed>> $rows  Rows of column => value.
	 * @param array<string, mixed>             $in    mapping, match, update, source.
	 * @return array<string, mixed>
	 */
	public function run( Actor $actor, string $kind, array $rows, array $in ): array {
		$said = $this->work( $actor, $kind, $rows, $in, true );

		$batch = $this->plugin->service( 'imports' )->repository()->insert(
			array(
				'entity'    => $kind,
				'source'    => mb_substr( (string) ( $in['source'] ?? '' ), 0, 60 ),
				'mapping'   => (string) wp_json_encode( (array) ( $in['mapping'] ?? array() ) ),
				'made'      => (int) $said['made'],
				'changed'   => (int) $said['changed'],
				'untouched' => count( (array) $said['rows'] ) - (int) $said['made'] - (int) $said['changed'],
				'changes'   => (string) wp_json_encode( (array) $said['changes'] ),
				'status'    => 'done',
			),
			$actor->member_id ? $actor->member_id : null
		);

		unset( $said['changes'] );
		$said['import'] = (string) ( $batch['uid'] ?? '' );

		// Said in the inbox too, so what an import did can be found again —
		// and undone from its record — after the dialog has gone.
		if ( $actor->member_id ) {
			do_action(
				'cliezoo_notify',
				'import.finished',
				array( (int) $actor->member_id ),
				array(
					'title'  => sprintf(
						/* translators: 1: how many were added, 2: how many were changed. */
						__( 'Import finished: %1$d added, %2$d changed', 'cliezoo' ),
						(int) $said['made'],
						(int) $said['changed']
					),
					'entity' => $this->plugin->entities()->get( 'imports' ),
					'row'    => (array) $batch,
				)
			);
		}

		do_action(
			'cliezoo_audit',
			'import_run',
			array(
				'object_type' => 'imports',
				'object_id'   => (int) $batch['id'],
				'entity'      => $kind,
				'made'        => (int) $said['made'],
				'changed'     => (int) $said['changed'],
			)
		);

		return $said;
	}

	/**
	 * One chunk of a background import, written.
	 *
	 * The same work as an import in one go, so a row refused in the
	 * background is refused for the same reason; its rows are numbered from
	 * where the chunk sits in the whole file.
	 *
	 * @param Actor                            $actor  Who is importing.
	 * @param string                           $kind   Entity name.
	 * @param array<int, array<string, mixed>> $rows   At most LIMIT rows.
	 * @param array<string, mixed>             $in     mapping, match, update.
	 * @param int                              $offset How many rows came before.
	 * @return array{made: int, changed: int, rows: list<array<string, mixed>>, changes: list<array<string, mixed>>}
	 */
	public function chunk( Actor $actor, string $kind, array $rows, array $in, int $offset ): array {
		$said = $this->work( $actor, $kind, array_slice( array_values( $rows ), 0, self::LIMIT ), $in, true );
		return array(
			'made'    => (int) $said['made'],
			'changed' => (int) $said['changed'],
			'rows'    => array_map(
				static function ( $one ) use ( $offset ): array {
					$one        = (array) $one;
					$one['row'] = (int) ( $one['row'] ?? 0 ) + $offset;
					return $one;
				},
				array_values( (array) $said['rows'] )
			),
			'changes' => array_values( (array) ( $said['changes'] ?? array() ) ),
		);
	}

	/**
	 * Puts an import back: what it made goes in the bin, what it changed goes
	 * back to what it said before.
	 *
	 * @param Actor  $actor Who is undoing it.
	 * @param string $uid   The import.
	 * @return array<string, mixed>
	 * @throws ActionError When it has already been undone.
	 */
	public function undo( Actor $actor, string $uid ): array {
		$service = $this->plugin->service( 'imports' );
		$batch   = (array) $service->load( $actor, $uid, Policy::UPDATE );

		if ( 'undone' === (string) $batch['status'] ) {
			throw ActionError::validation( __( 'This import has already been put back.', 'cliezoo' ) );
		}
		if ( in_array( (string) $batch['status'], array( 'staging', 'running' ), true ) ) {
			throw ActionError::validation( __( 'This import is still going. Put it back once it has finished.', 'cliezoo' ) );
		}

		$kind    = (string) $batch['entity'];
		$records = $this->plugin->service( $kind );
		$changes = $batch['changes'] ?? null;
		if ( is_string( $changes ) ) {
			$changes = json_decode( $changes, true );
		}
		$changes = is_array( $changes ) ? $changes : array();

		$binned   = 0;
		$restored = 0;
		$stuck    = array();

		foreach ( $changes as $one ) {
			$one = (array) $one;
			$at  = (string) ( $one['uid'] ?? '' );
			if ( '' === $at ) {
				continue;
			}
			try {
				if ( 'made' === (string) ( $one['what'] ?? '' ) && 'invoices' === $kind ) {
					// A finalised invoice is never binned, imported or not:
					// voided, keeping its number.
					( new InvoiceImport( $this->plugin ) )->undo( $actor, $at );
					++$binned;
				} elseif ( 'made' === (string) ( $one['what'] ?? '' ) ) {
					// The bin rather than gone: an undo that destroys a record
					// somebody has since worked on is worse than the import
					// was.
					$records->trash( $actor, $at );
					++$binned;
				} else {
					$records->update( $actor, $at, (array) ( $one['was'] ?? array() ) );
					++$restored;
				}
			} catch ( \Throwable $trouble ) {
				// Named rather than swallowed: "put back all but three, and
				// here they are" is an answer somebody can act on.
				$stuck[] = array(
					'uid'    => $at,
					'reason' => $trouble->getMessage(),
				);
			}
		}

		$service->repository()->update(
			(int) $batch['id'],
			array(
				'status'    => 'undone',
				'undone_at' => gmdate( 'Y-m-d H:i:s' ),
			)
		);

		do_action(
			'cliezoo_audit',
			'import_undone',
			array(
				'object_type' => 'imports',
				'object_id'   => (int) $batch['id'],
				'binned'      => $binned,
				'restored'    => $restored,
			)
		);

		return array(
			'binned'   => $binned,
			'restored' => $restored,
			'stuck'    => $stuck,
		);
	}

	/**
	 * The one piece of work behind both the preview and the import.
	 *
	 * @param Actor                            $actor Who is importing.
	 * @param string                           $kind  Entity name.
	 * @param array<int, array<string, mixed>> $rows  Rows of column => value.
	 * @param array<string, mixed>             $in    mapping, match, update.
	 * @param bool                             $write Whether to write anything.
	 * @return array<string, mixed>
	 * @throws ActionError When the mapping makes no sense.
	 */
	private function work( Actor $actor, string $kind, array $rows, array $in, bool $write ): array {
		$entity = $this->must_be_importable( $actor, $kind );
		if ( 'invoices' === $kind ) {
			return $this->work_invoices( $actor, $rows, (array) ( $in['mapping'] ?? array() ), $write );
		}
		$records = $this->plugin->service( $kind );
		$mapping = $this->clean_mapping( $entity, (array) ( $in['mapping'] ?? array() ) );
		if ( ! $mapping ) {
			throw ActionError::validation( __( 'Say which column is which before importing.', 'cliezoo' ) );
		}

		// Nothing to match on is a kind where every row is a new one: a
		// sheet of hours or of costs has no column that says "this one is
		// already here", and guessing one would leave real rows out.
		$match  = (string) ( $in['match'] ?? DataModule::importable()[ $kind ]['match'] );
		$update = ! empty( $in['update'] ) && '' !== $match;
		if ( '' !== $match && ! $entity->has_column( $match ) ) {
			throw ActionError::validation( __( 'That column is not one this kind of record has.', 'cliezoo' ) );
		}

		$rows    = array_values( $rows );
		$said    = array();
		$made    = 0;
		$changed = 0;
		$changes = array();
		// What earlier rows of this file made, by what they match on: a
		// preview writes nothing, so it remembers them for itself, as the
		// import finds them written.
		$earlier = array();

		foreach ( array_slice( $rows, self::LIMIT ) as $over => $ignored ) {
			unset( $ignored );
			$said[] = array(
				'row'    => self::LIMIT + $over + 1,
				'what'   => 'left',
				'reason' => sprintf(
					/* translators: %d: how many rows one import takes. */
					__( 'One import takes %d rows. Split the file and import the rest.', 'cliezoo' ),
					self::LIMIT
				),
			);
		}

		foreach ( array_slice( $rows, 0, self::LIMIT ) as $index => $row ) {
			$number = $index + 1;
			$row    = is_array( $row ) ? $row : array();

			// A sheet has words and numbers in its cells, nothing else.
			if ( array_filter( $row, static fn( $value ): bool => ! is_scalar( $value ) && null !== $value ) ) {
				$said[] = array(
					'row'    => $number,
					'what'   => 'left',
					'reason' => __( 'This row has something in it that is not text or a number.', 'cliezoo' ),
				);
				continue;
			}

			$values  = array();
			$money   = array();
			$trouble = '';
			foreach ( $mapping as $column => $field ) {
				$cell = trim( (string) ( $row[ $column ] ?? '' ) );
				if ( '' === $cell ) {
					continue;
				}
				$spec = $entity->fields[ $field ] ?? null;
				if ( $spec && 'ref' === $spec->type ) {
					$found = $this->named( $actor, (string) $spec->ref, $cell );
					if ( '' === $found ) {
						$trouble = sprintf(
							/* translators: 1: a column's name, 2: what the cell said. */
							__( '%1$s: there is nothing here called "%2$s".', 'cliezoo' ),
							FieldLabels::for_column( $field ),
							$cell
						);
						break;
					}
					// The record's own key for it: rtrim( 'board_id', '_id' ) is
					// 'boar', and the board was dropped without a word.
					$values[ $entity->input_key( $field ) ] = $found;
					continue;
				}
				if ( $spec && 'money' === $spec->type ) {
					$money[ $field ] = $cell;
					continue;
				}
				// An editable list is written in a sheet the way people read
				// it, "Enterprise" for enterprise: matched on its words or its
				// value, whatever the case, it is the value we keep.
				if ( $spec && '' !== $spec->list ) {
					$cell = $this->list_value( $spec->list, $cell );
				}
				$values[ $field ] = $cell;
			}
			// Money as a person writes it, in the row's currency or the
			// workspace's. Cast to a whole number, "1,500.00" was one cent
			// and 49.99 was 49 cents (E-0159).
			if ( '' === $trouble && $money ) {
				$currency = strtoupper( (string) ( $values['currency'] ?? $this->plugin->settings()->get( 'workspace', 'currency', 'USD' ) ) );
				foreach ( $money as $field => $cell ) {
					$minor = InvoiceImport::amount( $cell, $currency );
					if ( null === $minor ) {
						$trouble = sprintf(
							/* translators: 1: a column's name, 2: what the cell said. */
							__( '%1$s: "%2$s" is not an amount.', 'cliezoo' ),
							FieldLabels::for_column( $field ),
							$cell
						);
						break;
					}
					$values[ $field ] = $minor;
				}
			}

			if ( '' !== $trouble ) {
				$said[] = array(
					'row'    => $number,
					'what'   => 'left',
					'reason' => $trouble,
				);
				continue;
			}

			if ( ! $values ) {
				$said[] = array(
					'row'    => $number,
					'what'   => 'left',
					'reason' => __( 'Every cell in this row is empty.', 'cliezoo' ),
				);
				continue;
			}

			$key      = '' === $match ? '' : (string) ( $values[ $match ] ?? '' );
			$existing = '' === $key
				? null
				: $records->repository()->first( array( $match => $key ) );
			$existing = is_array( $existing ) && empty( $existing['deleted_at'] ) ? $existing : null;
			$same     = mb_strtolower( $key );
			$before   = ! $write && ! $existing && '' !== $key ? ( $earlier[ $same ] ?? null ) : null;
			if ( $before ) {
				$existing = array( 'uid' => '' );
			}

			if ( $existing && ! $update ) {
				$said[] = array(
					'row'    => $number,
					'what'   => 'left',
					'reason' => sprintf(
						/* translators: %s: what the row was matched on, e.g. an email address. */
						__( 'There is already one of these with "%s".', 'cliezoo' ),
						$key
					),
					// Named only to somebody who may open it: the uid of a record
					// the importer cannot see was handed over (E-0161).
					'uid'    => '' !== (string) $existing['uid'] && $this->plugin->policy()->can( $actor, 'view', $records->entity(), $existing ) ? (string) $existing['uid'] : '',
				);
				continue;
			}

			try {
				if ( $existing ) {
					if ( $write ) {
						// What it said before, for exactly the fields about to
						// change: an undo that restores the whole record would
						// undo somebody else's work as well.
						$was = array();
						foreach ( array_keys( $values ) as $field ) {
							$was += $this->was( $entity, $existing, (string) $field );
						}
						$records->update( $actor, (string) $existing['uid'], $values );
						$changes[] = array(
							'what' => 'changed',
							'uid'  => (string) $existing['uid'],
							'was'  => $was,
						);
					} elseif ( $before ) {
						// Made by an earlier row, then changed by this one.
						$records->would_accept( $actor, array_merge( $before, $values ) );
					} else {
						// Promised as a change only if the change would be made.
						$records->would_accept_change( $actor, (string) $existing['uid'], $values );
					}
					++$changed;
					$said[] = array(
						'row'  => $number,
						'what' => 'changed',
						'uid'  => (string) $existing['uid'],
					);
					continue;
				}

				$uid = '';
				if ( $write ) {
					// A lead says how it came in; one from a spreadsheet came in
					// by import, whatever a column says it was before.
					if ( 'leads' === $kind ) {
						$values['origin'] = 'import';
					}
					$new       = (array) $records->create( $actor, $values );
					$uid       = (string) ( $new['uid'] ?? '' );
					$changes[] = array(
						'what' => 'made',
						'uid'  => $uid,
					);
				} else {
					// Not writing is not the same as not checking: a preview that
					// skipped these promised rows the import would refuse.
					$records->would_accept( $actor, $values );
					if ( '' !== $key ) {
						$earlier[ $same ] = $values;
					}
				}
				++$made;
				$said[] = array(
					'row'  => $number,
					'what' => 'made',
					'uid'  => $uid,
				);
			} catch ( ActionError $error ) {
				$said[] = array(
					'row'    => $number,
					'what'   => 'left',
					'reason' => $error->getMessage(),
				);
			} catch ( \Throwable $error ) {
				$said[] = array(
					'row'    => $number,
					'what'   => 'left',
					'reason' => $error->getMessage(),
				);
			}
		}

		return array(
			'made'    => $made,
			'changed' => $changed,
			'rows'    => $said,
			'changes' => $changes,
		);
	}

	/**
	 * Invoices made elsewhere, one row each (see InvoiceImport).
	 *
	 * Never "changed": an invoice already finalised does not change, so a
	 * number that is already here is left, whatever the import was told.
	 *
	 * @param Actor                            $actor   Who is importing.
	 * @param array<int, array<string, mixed>> $rows    Rows of column => value.
	 * @param array<string, mixed>             $mapping Their column => our column.
	 * @param bool                             $write   Whether to write anything.
	 * @return array<string, mixed>
	 * @throws ActionError When the mapping makes no sense.
	 */
	private function work_invoices( Actor $actor, array $rows, array $mapping, bool $write ): array {
		$ours    = InvoiceImport::ids();
		$mapping = array_filter(
			array_map( 'strval', $mapping ),
			static fn( string $field ): bool => in_array( $field, $ours, true )
		);
		if ( ! $mapping ) {
			throw ActionError::validation( __( 'Say which column is which before importing.', 'cliezoo' ) );
		}

		$one     = new InvoiceImport( $this->plugin );
		$numbers = array();
		$rows    = array_values( $rows );
		$said    = array();
		$made    = 0;
		$changes = array();

		foreach ( array_slice( $rows, self::LIMIT ) as $over => $ignored ) {
			unset( $ignored );
			$said[] = array(
				'row'    => self::LIMIT + $over + 1,
				'what'   => 'left',
				'reason' => sprintf(
					/* translators: %d: how many rows one import takes. */
					__( 'One import takes %d rows. Split the file and import the rest.', 'cliezoo' ),
					self::LIMIT
				),
			);
		}

		foreach ( array_slice( $rows, 0, self::LIMIT ) as $index => $row ) {
			$number = $index + 1;
			$row    = is_array( $row ) ? $row : array();
			if ( array_filter( $row, static fn( $value ): bool => ! is_scalar( $value ) && null !== $value ) ) {
				$said[] = array(
					'row'    => $number,
					'what'   => 'left',
					'reason' => __( 'This row has something in it that is not text or a number.', 'cliezoo' ),
				);
				continue;
			}
			$values = array();
			foreach ( $mapping as $column => $field ) {
				$values[ $field ] = trim( (string) ( $row[ $column ] ?? '' ) );
			}
			if ( ! array_filter( $values, static fn( string $cell ): bool => '' !== $cell ) ) {
				$said[] = array(
					'row'    => $number,
					'what'   => 'left',
					'reason' => __( 'Every cell in this row is empty.', 'cliezoo' ),
				);
				continue;
			}
			// Twice in one file is found in the preview too, not only by the
			// second write failing.
			$key = strtolower( (string) ( $values['number'] ?? '' ) );
			if ( '' !== $key && isset( $numbers[ $key ] ) ) {
				$said[] = array(
					'row'    => $number,
					'what'   => 'left',
					'reason' => sprintf(
						/* translators: %d: an earlier row's number. */
						__( 'Row %d already has this invoice number.', 'cliezoo' ),
						$numbers[ $key ]
					),
				);
				continue;
			}
			try {
				$uid = (string) $one->row( $actor, $values, $write )['uid'];
				if ( '' !== $key ) {
					$numbers[ $key ] = $number;
				}
				if ( $write ) {
					$changes[] = array(
						'what' => 'made',
						'uid'  => $uid,
					);
				}
				++$made;
				$said[] = array(
					'row'  => $number,
					'what' => 'made',
					'uid'  => $uid,
				);
			} catch ( \Throwable $error ) {
				$said[] = array(
					'row'    => $number,
					'what'   => 'left',
					'reason' => $error->getMessage(),
				);
			}
		}

		return array(
			'made'    => $made,
			'changed' => 0,
			'rows'    => $said,
			'changes' => $changes,
		);
	}

	/**
	 * The mapping, keeping only columns this kind of record actually has.
	 *
	 * @param Entity               $entity  The entity.
	 * @param array<string, mixed> $mapping Their column => our field.
	 * @return array<string, string>
	 */
	private function clean_mapping( Entity $entity, array $mapping ): array {
		$out = array();
		foreach ( $mapping as $theirs => $ours ) {
			$ours = (string) $ours;
			if ( '' === $ours || ! $entity->has_column( $ours ) ) {
				continue;
			}
			$field = $entity->fields[ $ours ] ?? null;
			if ( ! $field || $field->readonly || $field->hidden ) {
				continue;
			}
			$out[ (string) $theirs ] = $ours;
		}
		return $out;
	}

	/**
	 * What a field said before an import changed it, keyed and shaped as it
	 * is given back, so an undo can put it back.
	 *
	 * @param Entity               $entity   The kind of record.
	 * @param array<string, mixed> $existing The stored row.
	 * @param string               $key      The field's input key.
	 * @return array<string, mixed>
	 */
	private function was( Entity $entity, array $existing, string $key ): array {
		$column = $entity->column_for_key( $key );
		if ( null === $column || ! array_key_exists( $column, $existing ) ) {
			return array();
		}
		$spec = $entity->fields[ $column ];
		if ( 'ref' !== $spec->type ) {
			return array( $key => $existing[ $column ] );
		}
		// A reference is put back the way it is given: by its uid.
		$id = (int) $existing[ $column ];
		if ( $id <= 0 || ! $this->plugin->entities()->has( (string) $spec->ref ) ) {
			return array( $key => null );
		}
		$row = $this->plugin->service( (string) $spec->ref )->repository()->find( $id );
		return array( $key => is_array( $row ) ? (string) $row['uid'] : null );
	}

	/**
	 * The value an editable list keeps for what a cell said: its value or
	 * its words, whatever the case. Anything else is passed on as written,
	 * to be refused as a value not on the list.
	 *
	 * @param string $key  List key.
	 * @param string $cell What the cell said.
	 * @return string
	 */
	private function list_value( string $key, string $cell ): string {
		if ( ! $this->plugin->container()->has( Taxonomies::class ) ) {
			return $cell;
		}
		$wanted = mb_strtolower( $cell );
		foreach ( $this->plugin->get( Taxonomies::class )->values( $key ) as $option ) {
			if ( mb_strtolower( (string) $option['value'] ) === $wanted || mb_strtolower( (string) $option['label'] ) === $wanted ) {
				return (string) $option['value'];
			}
		}
		return $cell;
	}

	/**
	 * The uid of a record of one kind called something, or ''.
	 *
	 * @param Actor  $actor Who is importing.
	 * @param string $kind  Entity name.
	 * @param string $named What the cell said.
	 * @return string
	 */
	private function named( Actor $actor, string $kind, string $named ): string {
		if ( ! $this->plugin->entities()->has( $kind ) ) {
			return '';
		}
		$entity = $this->plugin->entities()->get( $kind );
		$title  = '' !== $entity->title_field ? $entity->title_field : 'name';
		$row    = $this->plugin->service( $kind )->repository()->first( array( $title => $named ) );
		// Only one the importer may open: a name matched to a record they
		// cannot see linked to it, and said that it was there (E-0161).
		return is_array( $row ) && empty( $row['deleted_at'] ) && $this->plugin->policy()->can( $actor, 'view', $entity, $row ) ? (string) $row['uid'] : '';
	}

	/**
	 * Refuses a kind of record that cannot be imported, or that this person
	 * may not create.
	 *
	 * @param Actor  $actor Who is asking.
	 * @param string $kind  Entity name.
	 * @return Entity
	 * @throws ActionError When it is not importable, or not theirs to create.
	 */
	private function must_be_importable( Actor $actor, string $kind ): Entity {
		if ( ! array_key_exists( $kind, DataModule::importable() ) ) {
			throw ActionError::validation(
				__( 'A spreadsheet cannot make that kind of record.', 'cliezoo' )
			);
		}
		if ( ! $this->plugin->entities()->has( $kind ) ) {
			throw ActionError::validation(
				__( 'That part of Cliezoo is switched off.', 'cliezoo' )
			);
		}
		$entity = $this->plugin->entities()->get( $kind );
		// The same gate as making one by hand: an importer is not a way past
		// the permission to create.
		if ( ! $this->plugin->policy()->can( $actor, Policy::CREATE, $entity ) ) {
			throw ActionError::forbidden();
		}
		return $entity;
	}
}
