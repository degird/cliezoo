<?php
/**
 * One request to a provider.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Ai;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * What to ask, and how the answer must come back. Built by the task layer,
 * never by a screen: a task decides the instruction and the shape, the
 * person supplies only the content.
 */
final class Request {

	/**
	 * Task id this came from.
	 *
	 * @var string
	 */
	public string $task;

	/**
	 * Instruction to the model (the system prompt).
	 *
	 * @var string
	 */
	public string $instruction;

	/**
	 * What the person asked, plus whatever context the task added.
	 *
	 * @var string
	 */
	public string $input;

	/**
	 * JSON schema the answer must match, or null for free text.
	 *
	 * @var array<string, mixed>|null
	 */
	public ?array $schema;

	/**
	 * Model to use, or '' to let the router choose.
	 *
	 * @var string
	 */
	public string $model = '';

	/**
	 * Provider to use, or '' to let the router choose.
	 *
	 * @var string
	 */
	public string $provider = '';

	/**
	 * Upper bound on the answer, in tokens.
	 *
	 * @var int
	 */
	public int $max_tokens = 1024;

	/**
	 * 0 for "be consistent", 1 for "be varied".
	 *
	 * @var float
	 */
	public float $temperature = 0.2;

	/**
	 * Pictures for the model to read: each { mime, data } with the bytes in
	 * base64. They come from the workspace's own files, read by whoever
	 * asked (Blueprint §13.5): a provider is never sent an address to fetch.
	 * A provider that cannot read pictures is not asked at all.
	 *
	 * @var array<int, array{mime: string, data: string}>
	 */
	public array $images = array();

	/**
	 * A conversation, when there is one: each turn { role, content } with
	 * role user, assistant or tool. An assistant turn may carry the tools it
	 * asked for (calls: [{ id, name, input }]); a tool turn answers one of
	 * them (call_id, name). When set, it is sent in place of `input`. An
	 * add-on's providers read it; Cliezoo's own answer the input alone.
	 *
	 * @var array<int, array<string, mixed>>
	 */
	public array $messages = array();

	/**
	 * Tools the model may ask for: each { name, description, schema } with
	 * a JSON-schema of its input. The model only asks; running them, and
	 * whether to, is the caller's.
	 *
	 * @var array<int, array{name: string, description: string, schema: array<string, mixed>}>
	 */
	public array $tools = array();

	/**
	 * Constructor.
	 *
	 * @param string                    $task        Task id.
	 * @param string                    $instruction System prompt.
	 * @param string                    $input       User content.
	 * @param array<string, mixed>|null $schema      Expected answer shape.
	 */
	public function __construct( string $task, string $instruction, string $input, ?array $schema = null ) {
		$this->task        = $task;
		$this->instruction = $instruction;
		$this->input       = $input;
		$this->schema      = $schema;
	}

	/**
	 * Everything the provider is being sent, as one string. Used for token
	 * estimates and for the "what was sent" line in the log.
	 *
	 * @return string
	 */
	public function text(): string {
		return trim( $this->instruction . "\n\n" . $this->input );
	}
}
