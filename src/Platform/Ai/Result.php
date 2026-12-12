<?php
/**
 * What came back.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Ai;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The answer, plus what it cost. Usage is what the provider reported when
 * it reports anything, and an estimate otherwise — marked as such, because
 * a guess presented as a measurement is worse than no number at all.
 */
final class Result {

	/**
	 * The text of the answer.
	 *
	 * @var string
	 */
	public string $text;

	/**
	 * The answer parsed against the task's schema, when there was one.
	 *
	 * @var array<string, mixed>|null
	 */
	public ?array $data;

	/**
	 * Provider id that answered.
	 *
	 * @var string
	 */
	public string $provider;

	/**
	 * Model that answered.
	 *
	 * @var string
	 */
	public string $model;

	/**
	 * Tokens in, tokens out.
	 *
	 * @var array{input: int, output: int}
	 */
	public array $usage;

	/**
	 * Whether the usage numbers are estimated rather than reported.
	 *
	 * @var bool
	 */
	public bool $estimated;

	/**
	 * How long the provider took, in milliseconds.
	 *
	 * @var int
	 */
	public int $ms = 0;

	/**
	 * Whether the provider said it stopped because it ran out of room.
	 *
	 * @var bool
	 */
	public bool $truncated = false;

	/**
	 * What the run cost, in millionths of a US dollar, when the provider
	 * itself reported it (OpenRouter does). A reported cost always wins
	 * over a worked-out one; null when it did not say.
	 *
	 * @var int|null
	 */
	public ?int $cost = null;

	/**
	 * The pages the answer drew on, when the provider names them.
	 *
	 * @var array<int, array{url: string, title: string}>
	 */
	public array $sources = array();

	/**
	 * The provider whose failure this answer covers, when a fallback chain
	 * took over; '' when the first provider answered.
	 *
	 * @var string
	 */
	public string $fell_back_from = '';

	/**
	 * The tools the model asked for, when it was given some: each
	 * { id, name, input }. Asked for, never run: that is the caller's.
	 *
	 * @var array<int, array{id: string, name: string, input: array<string, mixed>}>
	 */
	public array $calls = array();

	/**
	 * Constructor.
	 *
	 * @param string                         $text      Answer text.
	 * @param string                         $provider  Provider id.
	 * @param string                         $model     Model id.
	 * @param array{input: int, output: int} $usage Token usage.
	 * @param bool                           $estimated Whether usage is estimated.
	 * @param array<string, mixed>|null      $data      Parsed answer.
	 */
	public function __construct( string $text, string $provider, string $model, array $usage, bool $estimated = false, ?array $data = null ) {
		$this->text      = $text;
		$this->provider  = $provider;
		$this->model     = $model;
		$this->usage     = $usage + array(
			'input'  => 0,
			'output' => 0,
		);
		$this->estimated = $estimated;
		$this->data      = $data;
	}

	/**
	 * Total tokens.
	 *
	 * @return int
	 */
	public function tokens(): int {
		return (int) $this->usage['input'] + (int) $this->usage['output'];
	}
}
