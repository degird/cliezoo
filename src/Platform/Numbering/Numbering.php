<?php
/**
 * Readable record numbers (INV-2026-0001).
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Numbering;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Atomic sequences with prefix, padding, next number, date tokens
 * ({YYYY}, {YY}, {MM}) and an optional yearly reset (cliezoo.md §4.4).
 *
 * phpcs:disable WordPress.DB.DirectDatabaseQuery
 * Table name from code; values are placeholders.
 */
final class Numbering {

	/**
	 * Default prefixes per series.
	 */
	public const DEFAULTS = array(
		'LEAD' => 'LEAD-',
		'CLI'  => 'CLI-',
		'CON'  => 'CON-',
		'DEAL' => 'DEAL-',
		'QUO'  => 'QUO-',
		'PRP'  => 'PRP-',
		'CTR'  => 'CTR-',
		'SOW'  => 'SOW-',
		'PRJ'  => 'PRJ-',
		'TSK'  => 'TSK-',
		'INV'  => 'INV-',
		'CN'   => 'CN-',
		'PAY'  => 'PAY-',
		'EXP'  => 'EXP-',
		'REQ'  => 'REQ-',
	);

	/**
	 * Series handed out when a record is issued rather than when it is
	 * made: series => the entity whose `number` it fills. Their entities
	 * name no series (a draft must not use up a number), so the entity
	 * registry alone does not know them, and neither the numbering screen
	 * nor the repair after a restore reached invoices or documents.
	 *
	 * @return array<string, string>
	 */
	public static function issued(): array {
		return array( 'INV' => 'invoices' ) + array_fill_keys( array_values( \Cliezoo\Platform\Documents\DocumentsModule::kinds() ), 'documents' );
	}

	/**
	 * Sequences table.
	 *
	 * @return string
	 */
	private function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'cliezoo_sequences';
	}

	/**
	 * Series settings (creates the row with defaults on first use).
	 *
	 * @param string $series Series key.
	 * @return array{series: string, prefix: string, pattern: string, next_value: int, yearly_reset: bool, period: string}
	 */
	public function get( string $series ): array {
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT series, prefix, pattern, next_value, yearly_reset, period FROM %i WHERE series = %s', $this->table(), $series ), ARRAY_A );
		if ( ! $row ) {
			$now = gmdate( 'Y-m-d H:i:s' );
			$wpdb->query(
				$wpdb->prepare(
					"INSERT IGNORE INTO %i (series, prefix, pattern, next_value, yearly_reset, period, created_at, updated_at) VALUES (%s, %s, %s, 1, 0, '', %s, %s)",
					$this->table(),
					$series,
					self::DEFAULTS[ $series ] ?? $series . '-',
					'{PREFIX}{#####}',
					$now,
					$now
				)
			);
			$row = $wpdb->get_row( $wpdb->prepare( 'SELECT series, prefix, pattern, next_value, yearly_reset, period FROM %i WHERE series = %s', $this->table(), $series ), ARRAY_A );
		}
		return array(
			'series'       => (string) $row['series'],
			'prefix'       => (string) $row['prefix'],
			'pattern'      => (string) $row['pattern'],
			'next_value'   => (int) $row['next_value'],
			'yearly_reset' => (bool) $row['yearly_reset'],
			'period'       => (string) $row['period'],
		);
	}

	/**
	 * Saves series settings.
	 *
	 * @param string               $series Series.
	 * @param array<string, mixed> $values prefix, pattern, next_value, yearly_reset.
	 * @return array<string, mixed>
	 */
	public function configure( string $series, array $values ): array {
		global $wpdb;
		$this->get( $series );
		$data = array( 'updated_at' => gmdate( 'Y-m-d H:i:s' ) );
		if ( isset( $values['prefix'] ) ) {
			$data['prefix'] = mb_substr( sanitize_text_field( (string) $values['prefix'] ), 0, 40 );
		}
		if ( isset( $values['pattern'] ) ) {
			$data['pattern'] = mb_substr( sanitize_text_field( (string) $values['pattern'] ), 0, 80 );
		}
		if ( isset( $values['next_value'] ) ) {
			$data['next_value'] = max( 1, (int) $values['next_value'] );
		}
		if ( isset( $values['yearly_reset'] ) ) {
			$data['yearly_reset'] = $values['yearly_reset'] ? 1 : 0;
		}
		// A next number chosen now is this year's. Without the period the
		// first number after turning on the yearly reset would count as a
		// new year and start again from 1, ignoring what was just set.
		if ( isset( $values['next_value'] ) || ! empty( $values['yearly_reset'] ) ) {
			$data['period'] = wp_date( 'Y' );
		}
		$wpdb->update( $this->table(), $data, array( 'series' => $series ) );
		return $this->get( $series );
	}

	/**
	 * Whether a pattern says the year, so a count that starts again each
	 * year still gives numbers nobody has had.
	 *
	 * @param string $pattern The pattern.
	 * @return bool
	 */
	public static function has_year( string $pattern ): bool {
		return str_contains( $pattern, '{YYYY}' ) || str_contains( $pattern, '{YY}' );
	}

	/**
	 * Whether a pattern makes numbers: exactly one run of {#…} for the
	 * counter (1 to 12 digits), and no token this class does not fill in.
	 * An unknown token would be printed as it stands on every record.
	 *
	 * @param string $pattern Pattern, e.g. "{PREFIX}{YYYY}-{####}".
	 * @return bool
	 */
	public static function valid_pattern( string $pattern ): bool {
		if ( 1 !== preg_match_all( '/\{#{1,12}\}/', $pattern ) ) {
			return false;
		}
		$rest = (string) preg_replace( '/\{(#{1,12}|PREFIX|YYYY|YY|MM|DD)\}/', '', $pattern );
		return ! preg_match( '/[{}]/', $rest );
	}

	/**
	 * Allocates the next number atomically.
	 *
	 * @param string   $series Series key.
	 * @param int|null $now    Unix time (tests).
	 * @return string
	 */
	public function next( string $series, ?int $now = null ): string {
		global $wpdb;
		$config = $this->get( $series );
		$period = wp_date( 'Y', $now ?? time() );
		// Only a number with the year in it starts again: without one, the
		// first of the new year is a number already on a record.
		if ( $config['yearly_reset'] && $config['period'] !== $period && self::has_year( (string) $config['pattern'] ) ) {
			// Only the first request of the new year resets (guarded by the period value).
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET next_value = 1, period = %s WHERE series = %s AND period <> %s', $this->table(), $period, $series, $period ) );
		}
		if ( defined( 'DB_ENGINE' ) && 'sqlite' === DB_ENGINE ) {
			return $this->format( $config, $this->claim( $series ), $now );
		}
		$wpdb->query( $wpdb->prepare( 'UPDATE %i SET next_value = LAST_INSERT_ID(next_value + 1) WHERE series = %s', $this->table(), $series ) );
		$value = (int) $wpdb->get_var( 'SELECT LAST_INSERT_ID()' ) - 1;
		return $this->format( $config, $value, $now );
	}

	/**
	 * Takes the next value where the database has no LAST_INSERT_ID( value ),
	 * as SQLite has not (WordPress Playground runs on it). The counter only
	 * moves on from the value just read, so of two requests reading the same
	 * one, one gets it and the other reads again.
	 *
	 * @param string $series Series key.
	 * @return int
	 * @throws \RuntimeException When the counter cannot be moved on.
	 */
	private function claim( string $series ): int {
		global $wpdb;
		for ( $try = 0; $try < 100; $try++ ) {
			$value = (int) $this->get( $series )['next_value'];
			$moved = $wpdb->update(
				$this->table(),
				array( 'next_value' => $value + 1 ),
				array(
					'series'     => $series,
					'next_value' => $value,
				)
			);
			if ( 1 === $moved ) {
				return $value;
			}
			if ( false === $moved ) {
				break;
			}
		}
		throw new \RuntimeException( 'The next number could not be taken.' );
	}

	/**
	 * Formats a number (also used for the live preview).
	 *
	 * @param array<string, mixed> $config Series config.
	 * @param int                  $value  Counter value.
	 * @param int|null             $now    Unix time.
	 * @return string
	 */
	public function format( array $config, int $value, ?int $now = null ): string {
		$pattern = (string) $config['pattern'];
		$time    = $now ?? time();
		$out     = strtr(
			$pattern,
			array(
				'{PREFIX}' => (string) $config['prefix'],
				'{YYYY}'   => wp_date( 'Y', $time ),
				'{YY}'     => wp_date( 'y', $time ),
				'{MM}'     => wp_date( 'm', $time ),
				'{DD}'     => wp_date( 'd', $time ),
			)
		);
		return (string) preg_replace_callback(
			'/\{(#+)\}/',
			static fn( array $m ): string => str_pad( (string) $value, strlen( $m[1] ), '0', STR_PAD_LEFT ),
			$out
		);
	}

	/**
	 * Preview of the next number without allocating it.
	 *
	 * @param string   $series Series.
	 * @param int|null $now    Unix time (tests).
	 * @return string
	 */
	public function preview( string $series, ?int $now = null ): string {
		$config = $this->get( $series );
		// The number next() would hand out: in a new year, a series that
		// starts again starts at one, and the preview said otherwise.
		$value = (int) $config['next_value'];
		$year  = (string) wp_date( 'Y', $now ?? time() );
		if ( $config['yearly_reset'] && $year !== (string) $config['period'] && self::has_year( (string) $config['pattern'] ) ) {
			$value = 1;
		}
		return $this->format( $config, $value, $now );
	}

	/**
	 * Repairs every numbered record type (runs after install and upgrade).
	 *
	 * A site restored from an older database backup — or moved with a copy
	 * of the tables but not of the sequences — would hand out numbers that
	 * already exist. One MAX() per numbered table, only when migrations ran,
	 * is cheap enough to do every time rather than hope somebody remembers.
	 *
	 * @param \Cliezoo\Core\Data\EntityRegistry $entities Entities.
	 * Two record types may share a series; each table is checked, and the
	 * counter only ever moves forward, so it ends past the highest of both.
	 *
	 * @return int Tables checked.
	 */
	public function repair_all( \Cliezoo\Core\Data\EntityRegistry $entities ): int {
		global $wpdb;
		$checked = 0;
		foreach ( $entities->all() as $entity ) {
			if ( '' === $entity->series || ! $entity->has_column( 'number' ) ) {
				continue;
			}
			$table = $entity->table();
			if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
				continue;
			}
			$this->repair( $entity->series, $table );
			++$checked;
		}
		foreach ( self::issued() as $series => $name ) {
			if ( ! $entities->has( $name ) || ! $entities->get( $name )->has_column( 'number' ) ) {
				continue;
			}
			$table = $entities->get( $name )->table();
			if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) {
				continue;
			}
			$this->repair( $series, $table );
			++$checked;
		}
		return $checked;
	}

	/**
	 * After a restore from an old backup, moves counters past the highest used number (§31.4).
	 *
	 * @param string $series Series.
	 * @param string $table  Table holding `number`.
	 * @return void
	 */
	public function repair( string $series, string $table ): void {
		global $wpdb;
		$config = $this->get( $series );
		$prefix = $this->format( $config, 0 );
		$prefix = rtrim( $prefix, '0' );
		$like   = $wpdb->esc_like( $prefix ) . '%';
		$max    = $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(CAST(SUBSTRING(number, %d) AS UNSIGNED)) FROM %i WHERE number LIKE %s', strlen( $prefix ) + 1, $table, $like ) );
		if ( null !== $max && (int) $max >= $config['next_value'] ) {
			$wpdb->update( $this->table(), array( 'next_value' => (int) $max + 1 ), array( 'series' => $series ) );
		}
	}
}
