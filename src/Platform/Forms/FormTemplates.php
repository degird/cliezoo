<?php
/**
 * Forms to start from: a few that come with the plugin, and the team's own.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Forms;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Every other kind of thing here could be started from a template — a
 * document, a doc, a task, a list, an email, a saved reply — and a form could
 * not, so the tenth onboarding questionnaire was typed out like the first.
 *
 * A template keeps the questions, the words around them and what the form
 * does with its answers. It never keeps whose it was: the client, the contact
 * and the project belong to the form made from it.
 */
final class FormTemplates {

	/**
	 * The type templates of a form are kept under.
	 */
	public const TYPE = 'form';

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
	 * The ones that come with the plugin.
	 *
	 * @return array<string, array<string, mixed>>
	 */
	public static function builtin(): array {
		/**
		 * The forms a new form can start from, by key (Cliezoo Pro adds a
		 * support form for its requests).
		 *
		 * @param array $templates name, description, kind, intro, fields.
		 */
		return (array) apply_filters(
			'cliezoo_form_builtin_templates',
			array(
				'enquiry' => array(
					'name'        => __( 'Enquiry form', 'cliezoo' ),
					'description' => __( 'For your website: who they are and what they need. Each answer becomes a lead.', 'cliezoo' ),
					'kind'        => 'lead',
					'intro'       => __( 'Tell us a little about what you need and we will get back to you.', 'cliezoo' ),
					'fields'      => array(
						array(
							'id'       => 'name',
							'type'     => 'name',
							'label'    => __( 'Your name', 'cliezoo' ),
							'required' => true,
						),
						array(
							'id'       => 'email',
							'type'     => 'email',
							'label'    => __( 'Your email', 'cliezoo' ),
							'required' => true,
						),
						array(
							'id'    => 'company',
							'type'  => 'short_text',
							'label' => __( 'Company', 'cliezoo' ),
						),
						array(
							'id'       => 'need',
							'type'     => 'long_text',
							'label'    => __( 'What can we help with?', 'cliezoo' ),
							'required' => true,
						),
						array(
							'id'      => 'budget',
							'type'    => 'dropdown',
							'label'   => __( 'Rough budget', 'cliezoo' ),
							'options' => array(
								__( 'Not sure yet', 'cliezoo' ),
								__( 'Under 5,000', 'cliezoo' ),
								__( '5,000 to 20,000', 'cliezoo' ),
								__( 'Over 20,000', 'cliezoo' ),
							),
						),
					),
				),
			)
		);
	}

	/**
	 * Every template a new form can start from: the built-in ones, then the
	 * team's own.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function templates(): array {
		$out = array();
		foreach ( self::builtin() as $key => $one ) {
			$out[] = array(
				'id'          => 'builtin:' . $key,
				'name'        => (string) $one['name'],
				'description' => (string) $one['description'],
				'kind'        => (string) $one['kind'],
				'category'    => '',
				'builtin'     => true,
			);
		}
		foreach ( $this->plugin->service( 'templates' )->repository()->where( array( 'type' => self::TYPE ), 'name', 200 ) as $row ) {
			if ( ! empty( $row['deleted_at'] ) ) {
				continue;
			}
			$saved = json_decode( (string) $row['content'], true );
			$out[] = array(
				'id'          => (string) $row['uid'],
				'name'        => (string) $row['name'],
				'description' => (string) ( $row['description'] ?? '' ),
				'kind'        => is_array( $saved ) ? (string) ( $saved['kind'] ?? '' ) : '',
				'category'    => (string) ( $row['category'] ?? '' ),
				'builtin'     => false,
			);
		}
		return $out;
	}

	/**
	 * A new form, as a draft, from a template.
	 *
	 * @param Actor                $actor Who is making it.
	 * @param string               $id    The template: "builtin:key" or a uid.
	 * @param array<string, mixed> $in    name?, client?, contact?, project?.
	 * @return array<string, mixed> The form.
	 * @throws ActionError When the template is not there.
	 */
	public function start( Actor $actor, string $id, array $in ): array {
		if ( str_starts_with( $id, 'builtin:' ) ) {
			$template = self::builtin()[ substr( $id, 8 ) ] ?? null;
			if ( ! $template ) {
				throw ActionError::not_found();
			}
		} else {
			$row = $this->plugin->service( 'templates' )->repository()->find_by_uid( $id );
			if ( ! $row || self::TYPE !== $row['type'] || ! empty( $row['deleted_at'] ) ) {
				throw ActionError::not_found();
			}
			$template         = (array) json_decode( (string) $row['content'], true );
			$template['name'] = (string) $row['name'];
		}
		if ( ! isset( FormsModule::kinds()[ (string) ( $template['kind'] ?? '' ) ] ) ) {
			throw ActionError::not_found();
		}

		$name = trim( wp_strip_all_tags( (string) ( $in['name'] ?? '' ) ) );
		return $this->plugin->service( 'forms' )->create(
			$actor,
			array_filter(
				array(
					'name'     => '' !== $name ? $name : (string) $template['name'],
					'kind'     => (string) $template['kind'],
					'intro'    => (string) ( $template['intro'] ?? '' ),
					'fields'   => (array) ( $template['fields'] ?? array() ),
					'settings' => (array) ( $template['settings'] ?? array() ),
					'client'   => $in['client'] ?? null,
					'contact'  => $in['contact'] ?? null,
					'project'  => $in['project'] ?? null,
				),
				static fn( $value ): bool => null !== $value && '' !== $value && array() !== $value
			)
		);
	}

	/**
	 * Keeps a form as a template the team can start from.
	 *
	 * @param Actor  $actor    Who is keeping it.
	 * @param string $uid      The form.
	 * @param string $name     What to call the template.
	 * @param string $category Where it is filed.
	 * @return array{id: string, name: string}
	 */
	public function save( Actor $actor, string $uid, string $name, string $category = '' ): array {
		// Read through the policy: a template is seen by the whole team, so
		// keeping one must not copy a form out of somebody's reach.
		$form     = $this->plugin->service( 'forms' )->load( $actor, $uid );
		$form     = (array) $this->plugin->service( 'forms' )->repository()->find( (int) $form['id'] );
		$name     = trim( wp_strip_all_tags( $name ) );
		$settings = json_decode( (string) ( $form['settings'] ?? '' ), true );
		$made     = $this->plugin->service( 'templates' )->repository()->insert(
			array(
				'type'     => self::TYPE,
				'name'     => mb_substr( '' !== $name ? $name : (string) $form['name'], 0, 190 ),
				'category' => mb_substr( trim( wp_strip_all_tags( $category ) ), 0, 80 ),
				'content'  => (string) wp_json_encode(
					array(
						'kind'     => (string) $form['kind'],
						'intro'    => (string) ( $form['intro'] ?? '' ),
						'fields'   => Forms::fields_of( $form ),
						'settings' => is_array( $settings ) ? $settings : array(),
					)
				),
			),
			$actor->member_id ? $actor->member_id : null
		);
		return array(
			'id'   => (string) $made['uid'],
			'name' => (string) $made['name'],
		);
	}
}
