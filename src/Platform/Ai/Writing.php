<?php
/**
 * The writing helpers Free offers in every editor and composer.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Ai;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Everyday writing, single-shot and started by a person (matrix §12):
 * write from a line, rewrite, shorten, expand, fix the grammar, change the
 * tone, translate; summarise a thread, a doc or a record; draft a reply;
 * write a task's description, or suggest its checklist.
 *
 * Every one of them only drafts. The answer comes back to the screen that
 * asked, which shows it beside what was there and lets the person keep it,
 * change it or throw it away (approval level "draft", fixed in Free).
 * Nothing here changes a record, sends a message or runs by itself; that,
 * and the workflow-level AI — tasks from notes, message tone, brand voice —
 * is Cliezoo Pro's.
 */
final class Writing {

	/**
	 * The tones a text can be put into.
	 */
	public const TONES = array( 'formal', 'friendly', 'persuasive', 'confident', 'plain' );

	/**
	 * How the tones read in an instruction.
	 *
	 * @param string $tone One of TONES.
	 * @return string
	 */
	public static function tone( string $tone ): string {
		$words = array(
			'formal'     => 'formal, polite and professional',
			'friendly'   => 'warm and friendly, still professional',
			'persuasive' => 'persuasive: clear benefits, confident, never pushy',
			'confident'  => 'confident and direct',
			'plain'      => 'plain and simple: short sentences, everyday words',
		);
		return $words[ $tone ] ?? $words['friendly'];
	}

	/**
	 * Registers the helpers.
	 *
	 * Instructions are written for the model, in English, whatever the
	 * site's language: they tell it to answer in the language of the text,
	 * which is what a person writing in another language needs.
	 *
	 * @param TaskRegistry $tasks Registry.
	 * @return void
	 */
	public static function register( TaskRegistry $tasks ): void {
		$only = ' Keep any Markdown formatting, links, names, numbers and dates exactly as they are. Return only the text, with no preface, no quotation marks and no notes about what you changed.';

		$tasks->add(
			'write',
			array(
				'label'       => __( 'Write', 'cliezoo' ),
				'description' => __( 'Writes what you ask for, from a line about it.', 'cliezoo' ),
				'instruction' => 'Write what the person asks for in the request below. If there is text already, write so it fits with it and do not repeat it. Plain, friendly business writing. Do not invent facts, prices, dates or promises; leave a clear [placeholder] where one is needed. Write in the language of the request.' . $only,
				'options'     => array( 'prompt' ),
				'requires'    => array( 'prompt' ),
				'max_tokens'  => 900,
				'temperature' => 0.5,
			)
		);
		$tasks->add(
			'rewrite',
			array(
				'label'       => __( 'Rewrite', 'cliezoo' ),
				'description' => __( 'The same message, more clearly put.', 'cliezoo' ),
				'instruction' => 'Rewrite the text below so it is clearer and easier to read. Keep its meaning, its facts and its language.' . $only,
				'max_tokens'  => 1000,
				'temperature' => 0.4,
			)
		);
		$tasks->add(
			'shorten',
			array(
				'label'       => __( 'Shorten', 'cliezoo' ),
				'description' => __( 'Says the same in fewer words.', 'cliezoo' ),
				'instruction' => 'Make the text below noticeably shorter — about half as long where that is possible — keeping everything that matters. Keep its language.' . $only,
				'max_tokens'  => 700,
				'temperature' => 0.3,
			)
		);
		$tasks->add(
			'expand',
			array(
				'label'       => __( 'Expand', 'cliezoo' ),
				'description' => __( 'Adds detail and explanation.', 'cliezoo' ),
				'instruction' => 'Expand the text below with more detail and explanation, so it reads as complete. Do not invent facts, prices, dates or promises; leave a clear [placeholder] where one is needed. Keep its language.' . $only,
				'max_tokens'  => 1400,
				'temperature' => 0.5,
			)
		);
		$tasks->add(
			'fix_grammar',
			array(
				'label'       => __( 'Fix spelling and grammar', 'cliezoo' ),
				'description' => __( 'Corrects mistakes and changes nothing else.', 'cliezoo' ),
				'instruction' => 'Correct the spelling, grammar and punctuation of the text below. Change nothing else: not the wording, the tone or the language.' . $only,
				'max_tokens'  => 1000,
				'temperature' => 0.0,
			)
		);
		$tasks->add(
			'change_tone',
			array(
				'label'       => __( 'Change the tone', 'cliezoo' ),
				'description' => __( 'The same message in another voice.', 'cliezoo' ),
				'instruction' => 'Rewrite the text below so its tone is {tone}. Keep its meaning, its facts and its language.' . $only,
				'options'     => array( 'tone' ),
				'requires'    => array( 'tone' ),
				'max_tokens'  => 1000,
				'temperature' => 0.4,
			)
		);
		$tasks->add(
			'translate',
			array(
				'label'       => __( 'Translate', 'cliezoo' ),
				'description' => __( 'Puts the text into another language.', 'cliezoo' ),
				'instruction' => 'Translate the text below into {language}. Keep its meaning and tone, and leave names, product names, numbers and links as they are.' . $only,
				'options'     => array( 'language' ),
				'requires'    => array( 'language' ),
				'max_tokens'  => 1400,
				'temperature' => 0.1,
			)
		);
		$tasks->add(
			'summarise',
			array(
				'label'       => __( 'Summarise', 'cliezoo' ),
				'description' => __( 'A few sentences saying what this is about.', 'cliezoo' ),
				'instruction' => 'Summarise what follows for a busy colleague: what it is about, what was decided, and what is still open or waiting on someone. Be specific and short — a few sentences or a short list. Use the language of the text. Do not invent anything that is not there. Return only the summary.',
				'max_tokens'  => 500,
				'context'     => 8000,
			)
		);
		$tasks->add(
			'draft_reply',
			array(
				'label'       => __( 'Draft a reply', 'cliezoo' ),
				'description' => __( 'A reply to the latest message, for you to check.', 'cliezoo' ),
				'instruction' => 'Draft a reply to the latest message in the conversation below, written by the person asking, who works at the business. Answer what was asked, briefly and helpfully, in the language of the conversation. Never promise dates, prices, discounts or anything that has not already been agreed; leave a clear [placeholder] instead. If the person says what the reply should say, follow that. Return only the reply.',
				'options'     => array( 'prompt' ),
				'max_tokens'  => 700,
				'temperature' => 0.4,
				'context'     => 6000,
				// It may be sent to a client: no internal notes go into it.
				'public'      => true,
			)
		);
		$tasks->add(
			'task_description',
			array(
				'label'       => __( 'Write the description', 'cliezoo' ),
				'description' => __( 'What needs doing, and what done looks like.', 'cliezoo' ),
				'instruction' => 'Write a clear description for the task below: what needs doing, why if that is known, and what "done" looks like. A few short paragraphs, or a short list with a "- " before each item. Use the language of the task. Do not invent facts, people, dates or prices. Return only the description.',
				'options'     => array( 'prompt' ),
				'module'      => 'boards',
				'max_tokens'  => 700,
				'temperature' => 0.4,
			)
		);
		// The steps of a task, one per line, for the person to add as a
		// checklist or not (E-0298). Only a draft, like the rest.
		$tasks->add(
			'task_checklist',
			array(
				'label'       => __( 'Suggest a checklist', 'cliezoo' ),
				'description' => __( 'The steps that get this task done, one per line.', 'cliezoo' ),
				'instruction' => 'List the steps that get the task below done, in the order they are done: between three and twelve short items, each on its own line starting with "- ". Each item is something a person can tick off. Use the language of the task. Do not invent facts, people, dates or prices. Return only the list.',
				'options'     => array( 'prompt' ),
				'module'      => 'boards',
				'max_tokens'  => 500,
				'temperature' => 0.3,
			)
		);
	}
}
