<?php
/**
 * One report: what it is called, what it answers, and how.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Reports;

use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * A report is a question with a shape.
 *
 * Every one of them answers in the same shape — columns and rows, with
 * totals where they make sense — so the screen that draws one draws all of
 * them, the CSV that exports one exports all of them, and an add-on that
 * writes a new report gets both for free.
 *
 * Whether a report shows money is a property of the report rather than of
 * the screen, because somebody without finance permission should not be
 * offered "revenue per client" at all rather than being offered it and
 * shown an empty table.
 */
final class Report {

	/**
	 * The key it is asked for by.
	 *
	 * @var string
	 */
	public string $key;

	/**
	 * Which shelf of the library it sits on.
	 *
	 * @var string
	 */
	public string $group;

	/**
	 * What it is called.
	 *
	 * @var string
	 */
	public string $label;

	/**
	 * What question it answers, in one line.
	 *
	 * @var string
	 */
	public string $about;

	/**
	 * Its columns: key, label, and a type the screen draws by.
	 *
	 * @var array<int, array<string, string>>
	 */
	public array $columns;

	/**
	 * Which module has to be on for it to make sense.
	 *
	 * @var string
	 */
	public string $module;

	/**
	 * Whether reading it needs finance permission.
	 *
	 * @var bool
	 */
	public bool $money;

	/**
	 * The ways it can be grouped: value => what to call it.
	 *
	 * Declared rather than guessed at, because only the report knows which
	 * groupings its query can actually do. Empty means the question has one
	 * shape and a selector offering others would be a selector that lies.
	 *
	 * @var array<string, string>
	 */
	public array $groups;

	/**
	 * Where a row leads: the entity its rows are about, and the column to
	 * filter that entity by. Empty when a row is a total rather than a
	 * thing — "tax collected this quarter" is not a list of records.
	 *
	 * @var array<string, string>
	 */
	public array $drill;

	/**
	 * Whether it reads the date range at all. One that does not (what is
	 * owed now, say) has nothing to compare with an earlier stretch.
	 *
	 * @var bool
	 */
	public bool $ranged;

	/**
	 * What it runs.
	 *
	 * @var callable(Actor, array<string, mixed>): array<string, mixed>
	 */
	public $run;

	/**
	 * Builds one.
	 *
	 * @param array<string, mixed> $about key, group, label, about, columns, module, money, run.
	 */
	public function __construct( array $about ) {
		$this->key     = (string) ( $about['key'] ?? '' );
		$this->group   = (string) ( $about['group'] ?? '' );
		$this->label   = (string) ( $about['label'] ?? $this->key );
		$this->about   = (string) ( $about['about'] ?? '' );
		$this->columns = (array) ( $about['columns'] ?? array() );
		$this->module  = (string) ( $about['module'] ?? '' );
		$this->money   = ! empty( $about['money'] );
		$this->groups  = (array) ( $about['groups'] ?? array() );
		$this->drill   = (array) ( $about['drill'] ?? array() );
		$this->ranged  = ! array_key_exists( 'ranged', $about ) || ! empty( $about['ranged'] );
		$this->run     = $about['run'];
	}

	/**
	 * What the library lists, without running anything.
	 *
	 * @return array<string, mixed>
	 */
	public function describe(): array {
		return array(
			'key'     => $this->key,
			'group'   => $this->group,
			'label'   => $this->label,
			'about'   => $this->about,
			'columns' => $this->columns,
			'money'   => $this->money,
			'groups'  => $this->groups,
			'ranged'  => $this->ranged,
			'drill'   => $this->drill,
		);
	}
}
