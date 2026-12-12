<?php
/**
 * Settings → AI → Providers: what is connected and how it is doing.
 *
 * @package Cliezoo
 */

declare( strict_types=1 );

namespace Cliezoo\Platform\Ai;

use Cliezoo\Core\Actions\ActionError;
use Cliezoo\Core\Plugin;
use Cliezoo\Platform\Permissions\Actor;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are returned as JSON by the REST layer and never printed as HTML.

/**
 * The Providers page (Blueprint §13.7) over the adapters Free ships:
 * Revoye, with its own key, and WordPress AI (Connectors), which needs none.
 * Each of Free's adapters is one provider here. An add-on's kinds of
 * provider (ProviderKind) can be added more than once: each one added is a
 * StoredProvider, an adapter that keeps its own settings, and is listed and
 * edited here like the rest.
 *
 * Settings stay in the `ai` settings, so nothing that already reads them
 * changes. A provider is "needs attention" when its key was refused or can
 * no longer be read; that is kept in its own option, because it is a
 * state, not a setting anybody chose.
 */
final class Providers {

	/**
	 * Where "needs attention" is kept.
	 */
	public const ATTENTION = 'cliezoo_ai_attention';

	/**
	 * Plugin.
	 *
	 * @var Plugin
	 */
	private Plugin $plugin;

	/**
	 * Constructor.
	 *
	 * @param Plugin $plugin Plugin.
	 */
	public function __construct( Plugin $plugin ) {
		$this->plugin = $plugin;
	}

	/**
	 * The adapters.
	 *
	 * @return AdapterRegistry
	 */
	private function registry(): AdapterRegistry {
		return $this->plugin->get( AdapterRegistry::class );
	}

	/**
	 * Keyless providers an administrator took off the list.
	 *
	 * @return array<int, string>
	 */
	private function removed(): array {
		return array_values( array_map( 'strval', (array) $this->plugin->settings()->get( 'ai', 'removed', array() ) ) );
	}

	/**
	 * The adapters that can answer now, less any taken off the list. The
	 * router and the "is AI ready" answer both read this.
	 *
	 * @return array<string, Adapter>
	 */
	public function usable(): array {
		return $this->without_removed( $this->registry()->available() );
	}

	/**
	 * What the signed-in person may choose to answer them, and their
	 * choice ('' is the workspace's default).
	 *
	 * @return array{provider: string, providers: array<int, array{id: string, label: string}>}
	 */
	public function mine(): array {
		$out = array();
		foreach ( $this->usable() as $id => $adapter ) {
			$out[] = array(
				'id'    => (string) $id,
				'label' => $adapter->label(),
			);
		}
		$mine = Router::mine();
		return array(
			'provider'  => isset( $this->usable()[ $mine ] ) ? $mine : '',
			'providers' => $out,
		);
	}

	/**
	 * Keeps a person's choice of provider ('' goes back to the default).
	 *
	 * @param Actor  $actor    Who.
	 * @param string $provider Provider id, or ''.
	 * @return array<string, mixed>
	 * @throws ActionError When it is not one they may choose.
	 */
	public function choose( Actor $actor, string $provider ): array {
		if ( '' === $provider ) {
			delete_user_meta( $actor->user_id, Router::MINE );
		} elseif ( isset( $this->usable()[ $provider ] ) ) {
			update_user_meta( $actor->user_id, Router::MINE, $provider );
		} else {
			throw ActionError::validation( __( 'Choose one of the AI providers there are.', 'cliezoo' ) );
		}
		return $this->mine();
	}

	/**
	 * Some adapters, less any taken off the list.
	 *
	 * @param array<string, Adapter> $adapters Adapters by id.
	 * @return array<string, Adapter>
	 */
	public function without_removed( array $adapters ): array {
		$removed = $this->removed();
		return array_filter(
			$adapters,
			static fn( Adapter $adapter ): bool => ! in_array( $adapter->id(), $removed, true )
		);
	}

	/**
	 * Whether a provider is on the list: it has something saved, or it is
	 * keyless and ready (and nobody removed it).
	 *
	 * @param Adapter $adapter Adapter.
	 * @return bool
	 */
	public function listed( Adapter $adapter ): bool {
		if ( $adapter instanceof StoredProvider ) {
			// It exists because somebody added it.
			return true;
		}
		if ( in_array( $adapter->id(), $this->removed(), true ) ) {
			return false;
		}
		if ( ! $adapter instanceof ProviderSetup ) {
			return $adapter->available();
		}
		if ( $adapter->keyless() ) {
			return $adapter->available();
		}
		$settings = $this->plugin->settings();
		$labels   = (array) $settings->get( 'ai', 'labels', array() );
		foreach ( $adapter->fields() as $setting ) {
			if ( '' !== (string) $settings->get( 'ai', $setting, '' ) ) {
				return true;
			}
		}
		return '' !== (string) ( $labels[ $adapter->id() ] ?? '' );
	}

	/**
	 * Every provider type this install could add, Revoye first (D10), for
	 * the Add provider select and the empty state.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function types(): array {
		$out = array();
		foreach ( $this->ordered() as $adapter ) {
			if ( $adapter instanceof StoredProvider ) {
				// A provider somebody added, not a kind of one.
				continue;
			}
			$setup = $adapter instanceof ProviderSetup ? $adapter : null;
			$out[] = array(
				'id'           => $adapter->id(),
				'label'        => $adapter->label(),
				'note'         => $setup ? $setup->note() : '',
				'keyless'      => $setup ? $setup->keyless() : true,
				'editable'     => null !== $setup,
				'fields'       => $setup ? array_keys( $setup->fields() ) : array(),
				'lists_models' => $adapter instanceof ListsModels,
				'models'       => $adapter->models(),
				// A keyless one can only be added once the site has it set up.
				'ready'        => $setup && ! $setup->keyless() ? true : $adapter->available(),
				'listed'       => $this->listed( $adapter ),
				'many'         => false,
			);
		}
		foreach ( $this->registry()->kinds() as $kind ) {
			$out[] = array(
				'id'           => $kind->id(),
				'label'        => $kind->label(),
				'note'         => $kind->note(),
				'keyless'      => $kind->keyless(),
				'editable'     => true,
				'fields'       => $kind->fields(),
				'lists_models' => $kind->lists_models(),
				'models'       => $kind->models(),
				'ready'        => true,
				// Never "on the list": another one can always be added.
				'listed'       => false,
				'many'         => true,
			);
		}
		return $out;
	}

	/**
	 * The adapters, Revoye first and the rest in the order they came.
	 *
	 * @return array<int, Adapter>
	 */
	private function ordered(): array {
		$all = array_values( $this->registry()->all() );
		usort(
			$all,
			static fn( Adapter $a, Adapter $b ): int => (int) ( 'revoye' !== $a->id() ) - (int) ( 'revoye' !== $b->id() )
		);
		return $all;
	}

	/**
	 * The providers on the list, with what the page shows for each.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public function all(): array {
		$settings = $this->plugin->settings();
		$default  = (string) $settings->get( 'ai', 'provider', '' );
		$labels   = (array) $settings->get( 'ai', 'labels', array() );
		$prices   = (array) $settings->get( 'ai', 'prices', array() );
		$usage    = $this->month();
		$out      = array();
		foreach ( $this->ordered() as $adapter ) {
			if ( ! $this->listed( $adapter ) ) {
				continue;
			}
			$id     = $adapter->id();
			$setup  = $adapter instanceof ProviderSetup ? $adapter : null;
			$fields = $setup ? $setup->fields() : array();
			$model  = isset( $fields['model'] ) ? (string) $settings->get( 'ai', $fields['model'], '' ) : '';
			$row    = array(
				'id'           => $id,
				'kind'         => $id,
				'type'         => $adapter->label(),
				'label'        => '' !== (string) ( $labels[ $id ] ?? '' ) ? (string) $labels[ $id ] : $adapter->label(),
				'model'        => $model,
				// Where a key is kept, say whether one is saved; never what.
				'key_set'      => isset( $fields['key'] ) && '' !== (string) $settings->get( 'ai', $fields['key'], '' ),
				'base'         => isset( $fields['base'] ) ? (string) $settings->get( 'ai', $fields['base'], '' ) : '',
				'extra'        => (object) array(),
				'default'      => $id === $default,
				'available'    => $adapter->available(),
				'keyless'      => $setup ? $setup->keyless() : true,
				'editable'     => null !== $setup,
				'lists_models' => $adapter instanceof ListsModels,
				'attention'    => $this->attention( $adapter ),
				// What the workspace says this provider charges, per
				// million tokens in US dollars. Nothing is billed here.
				'price_in'     => (float) ( ( (array) ( $prices[ $id ] ?? array() ) )['in'] ?? 0 ),
				'price_out'    => (float) ( ( (array) ( $prices[ $id ] ?? array() ) )['out'] ?? 0 ),
				'usage'        => $usage[ $id ] ?? array(
					'requests'  => 0,
					'tokens'    => 0,
					'cost'      => 0,
					'estimated' => false,
				),
			);
			if ( $adapter instanceof StoredProvider ) {
				$kind = $this->registry()->kind( $adapter->kind() );
				$view = $adapter->view();
				$row  = array_merge(
					$row,
					array(
						'kind'     => $adapter->kind(),
						'type'     => $kind ? $kind->label() : $adapter->kind(),
						'label'    => $view['label'],
						'model'    => $view['model'],
						'key_set'  => $view['key_set'],
						'base'     => $view['base'],
						'extra'    => (object) $view['extra'],
						'keyless'  => $kind && $kind->keyless(),
						'editable' => true,
					)
				);
			}
			$out[] = $row;
		}
		return $out;
	}

	/**
	 * Why a provider needs attention, or null when it does not.
	 *
	 * @param Adapter $adapter Adapter.
	 * @return array{reason: string, message: string}|null
	 */
	public function attention( Adapter $adapter ): ?array {
		$reason = $adapter instanceof ProviderSetup || $adapter instanceof StoredProvider ? $adapter->problem() : '';
		if ( '' === $reason && $adapter instanceof ProviderSetup && ! $adapter->keyless() && ! $adapter->available() && $this->listed( $adapter ) ) {
			$reason = 'key_missing';
		}
		if ( '' === $reason && $adapter instanceof StoredProvider && ! $adapter->available() ) {
			$kind   = $this->registry()->kind( $adapter->kind() );
			$reason = $kind && $kind->keyless() ? 'address' : 'key_missing';
		}
		if ( '' === $reason ) {
			$stored = (array) get_option( self::ATTENTION, array() );
			$reason = (string) ( $stored[ $adapter->id() ]['reason'] ?? '' );
		}
		if ( '' === $reason ) {
			return null;
		}
		$messages = array(
			'auth'           => __( 'Key rejected by the provider. Edit the provider and enter a new key.', 'cliezoo' ),
			'key_unreadable' => __( 'The saved key can no longer be read, usually because the site moved and its security keys changed. Enter the key again; adding CLIEZOO_ENCRYPTION_KEY to wp-config.php stops this happening after the next move.', 'cliezoo' ),
			'key_missing'    => __( 'The API key was cleared. Add it again.', 'cliezoo' ),
			'model'          => __( 'The chosen model is no longer offered. Load the models again and choose another.', 'cliezoo' ),
			'address'        => __( 'The saved address can no longer be used. Edit the provider and enter it again.', 'cliezoo' ),
		);
		return array(
			'reason'  => $reason,
			'message' => $messages[ $reason ] ?? __( 'This provider needs attention.', 'cliezoo' ),
		);
	}

	/**
	 * Marks a provider as needing attention, after a failure that will not
	 * go away by trying again.
	 *
	 * @param string $id     Provider id.
	 * @param string $reason auth or model.
	 * @return void
	 */
	public function flag( string $id, string $reason ): void {
		$stored        = (array) get_option( self::ATTENTION, array() );
		$stored[ $id ] = array(
			'reason' => $reason,
			'at'     => time(),
		);
		update_option( self::ATTENTION, $stored, false );
	}

	/**
	 * Clears it, after the key was changed or a call worked.
	 *
	 * @param string $id Provider id.
	 * @return void
	 */
	public function clear( string $id ): void {
		$stored = (array) get_option( self::ATTENTION, array() );
		if ( isset( $stored[ $id ] ) ) {
			unset( $stored[ $id ] );
			update_option( self::ATTENTION, $stored, false );
		}
	}

	/**
	 * Notes what a failure says about the provider itself.
	 *
	 * @param ProviderError $error The failure.
	 * @return void
	 */
	public function learn( ProviderError $error ): void {
		if ( '' === $error->provider ) {
			return;
		}
		if ( ProviderError::AUTH === $error->kind ) {
			$this->flag( $error->provider, 'auth' );
		} elseif ( ProviderError::NO_MODEL === $error->kind ) {
			$this->flag( $error->provider, 'model' );
		}
	}

	/**
	 * One adapter that can be set up here, or a not-found.
	 *
	 * @param string $id Provider id.
	 * @return Adapter
	 * @throws ActionError When there is no such provider.
	 */
	public function adapter( string $id ): Adapter {
		$adapter = $this->registry()->get( $id );
		if ( ! $adapter ) {
			throw ActionError::not_found();
		}
		return $adapter;
	}

	/**
	 * Adds or edits a provider: its label, model, address and key. A key
	 * left empty keeps the saved one; the key is encrypted on the way in by
	 * the `ai` settings filter and never comes back out.
	 *
	 * @param string               $id Provider id.
	 * @param array<string, mixed> $in label, model, base, key, default.
	 * @return array<string, mixed> The provider as the list shows it.
	 * @throws ActionError When it cannot be set up here or a value is wrong.
	 */
	public function save( string $id, array $in ): array {
		$kind = $this->registry()->kind( $id );
		if ( null !== $kind ) {
			// Adding one of a kind: the kind makes it, and from now on it
			// is a provider like any other, this request included.
			$made = $kind->create( $in );
			$this->registry()->add( $made );
			$this->write( $this->priced( $made->id(), $in ) );
			return $this->one( $made->id() );
		}
		$adapter = $this->adapter( $id );
		if ( $adapter instanceof StoredProvider ) {
			$adapter->save( $in );
			$this->write( $this->priced( $id, $in ) );
			$this->clear( $id );
			return $this->one( $id );
		}
		if ( ! $adapter instanceof ProviderSetup ) {
			throw ActionError::validation( __( 'This provider is set up somewhere else.', 'cliezoo' ) );
		}
		if ( $adapter->keyless() && ! $adapter->available() ) {
			throw ActionError::validation( __( 'Set up an AI provider in WordPress at Settings → Connectors first.', 'cliezoo' ) );
		}
		$settings = $this->plugin->settings();
		$fields   = $adapter->fields();
		$values   = array();
		$labels   = (array) $settings->get( 'ai', 'labels', array() );
		$label    = trim( sanitize_text_field( (string) ( $in['label'] ?? '' ) ) );
		if ( '' !== $label && $label !== $adapter->label() ) {
			$labels[ $id ] = mb_substr( $label, 0, 80 );
		} else {
			unset( $labels[ $id ] );
		}
		$values['labels'] = (object) $labels;
		$values           = array_merge( $values, $this->priced( $id, $in ) );
		if ( isset( $fields['model'] ) && array_key_exists( 'model', $in ) ) {
			$values[ $fields['model'] ] = trim( (string) $in['model'] );
		}
		if ( isset( $fields['base'] ) && array_key_exists( 'base', $in ) ) {
			$values[ $fields['base'] ] = trim( (string) $in['base'] );
		}
		$key = trim( (string) ( $in['key'] ?? '' ) );
		if ( isset( $fields['key'] ) ) {
			if ( '' !== $key ) {
				$values[ $fields['key'] ] = $key;
			} elseif ( '' === (string) $settings->get( 'ai', $fields['key'], '' ) ) {
				throw ActionError::validation( __( 'Enter the API key.', 'cliezoo' ), array( 'key' => __( 'Enter the API key.', 'cliezoo' ) ) );
			}
		}
		$values['removed'] = array_values( array_diff( $this->removed(), array( $id ) ) );
		$this->write( $values );
		if ( '' !== $key || isset( $in['model'] ) ) {
			// A new key, or a new model, is a fresh start.
			$this->clear( $id );
		}
		return $this->one( $id );
	}

	/**
	 * The settings every save writes: what the provider charges, and
	 * whether it is the default.
	 *
	 * @param string               $id Provider id.
	 * @param array<string, mixed> $in price_in, price_out, default.
	 * @return array<string, mixed>
	 */
	private function priced( string $id, array $in ): array {
		$settings = $this->plugin->settings();
		// What this provider charges, per million tokens: the workspace
		// writes down what it has been told it pays, so the AI log can
		// say what a run cost. Nothing is billed here.
		$prices  = (array) $settings->get( 'ai', 'prices', array() );
		$per_in  = max( 0, (float) ( $in['price_in'] ?? 0 ) );
		$per_out = max( 0, (float) ( $in['price_out'] ?? 0 ) );
		if ( $per_in > 0 || $per_out > 0 ) {
			$prices[ $id ] = array(
				'in'  => $per_in,
				'out' => $per_out,
			);
		} else {
			unset( $prices[ $id ] );
		}
		$values = array( 'prices' => (object) $prices );
		if ( ! empty( $in['default'] ) || '' === (string) $settings->get( 'ai', 'provider', '' ) ) {
			// The first provider added is the default until somebody says
			// otherwise; nobody should have to set a default for one.
			$values['provider'] = $id;
		}
		return $values;
	}

	/**
	 * Writes `ai` settings through the settings layer, so validation, the
	 * key's encryption and the "settings changed" hook all apply.
	 *
	 * @param array<string, mixed> $values Values.
	 * @return void
	 * @throws ActionError When a value is not valid.
	 */
	private function write( array $values ): void {
		$base = (string) ( $values['revoye_base'] ?? '' );
		if ( '' !== $base ) {
			$parts = wp_parse_url( $base );
			if ( ! is_array( $parts ) || 'https' !== ( $parts['scheme'] ?? '' ) || '' === ( $parts['host'] ?? '' ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
				throw ActionError::validation(
					__( 'Some settings are not valid.', 'cliezoo' ),
					array( 'base' => __( 'Enter a full address beginning https://, or leave this empty for the default.', 'cliezoo' ) )
				);
			}
		}
		try {
			$this->plugin->settings()->update( 'ai', $values );
		} catch ( ActionError $error ) {
			// Field names on the page are the provider's, not the settings'.
			$fields = array();
			foreach ( $error->fields as $name => $message ) {
				$fields[ (string) preg_replace( '/^revoye_/', '', (string) $name ) ] = $message;
			}
			throw ActionError::validation( $error->getMessage(), $fields );
		}
	}

	/**
	 * One provider as the list shows it.
	 *
	 * @param string $id Provider id.
	 * @return array<string, mixed>
	 */
	public function one( string $id ): array {
		foreach ( $this->all() as $row ) {
			if ( $row['id'] === $id ) {
				return $row;
			}
		}
		return array( 'id' => $id );
	}

	/**
	 * Takes a provider off the list: its key, model, address and label are
	 * forgotten, and a keyless one is no longer used.
	 *
	 * @param string $id Provider id.
	 * @return array<string, string>
	 */
	public function remove( string $id ): array {
		$adapter = $this->adapter( $id );
		$values  = array();
		$prices  = (array) $this->plugin->settings()->get( 'ai', 'prices', array() );
		unset( $prices[ $id ] );
		$values['prices'] = (object) $prices;
		if ( $adapter instanceof StoredProvider ) {
			$adapter->forget();
			$this->registry()->remove( $id );
		}
		$labels = (array) $this->plugin->settings()->get( 'ai', 'labels', array() );
		unset( $labels[ $id ] );
		$values['labels'] = (object) $labels;
		if ( $adapter instanceof ProviderSetup ) {
			foreach ( $adapter->fields() as $setting ) {
				$values[ $setting ] = '';
			}
		}
		if ( ! $adapter instanceof StoredProvider && ( ! $adapter instanceof ProviderSetup || $adapter->keyless() ) ) {
			$values['removed'] = array_values( array_unique( array_merge( $this->removed(), array( $id ) ) ) );
		}
		if ( (string) $this->plugin->settings()->get( 'ai', 'provider', '' ) === $id ) {
			$values['provider'] = '';
		}
		$this->write( $values );
		$this->clear( $id );
		return array(
			'id'      => $id,
			'removed' => 'yes',
		);
	}

	/**
	 * Makes one the default: used when nothing else is chosen.
	 *
	 * @param string $id Provider id.
	 * @return array<string, mixed>
	 * @throws ActionError When it is not on the list.
	 */
	public function make_default( string $id ): array {
		if ( ! $this->listed( $this->adapter( $id ) ) ) {
			throw ActionError::not_found();
		}
		$this->write( array( 'provider' => $id ) );
		return $this->one( $id );
	}

	/**
	 * The adapter to test or list models with: the saved one, or a copy
	 * holding a key that was typed and not saved.
	 *
	 * A kind's id gives an unsaved one of that kind, made from what was
	 * typed on the Add provider form.
	 *
	 * @param string               $id    Provider or kind id.
	 * @param string               $key   Typed key, or ''.
	 * @param array<string, mixed> $typed For a kind: model, base.
	 * @return Adapter
	 */
	public function with_key( string $id, string $key, array $typed = array() ): Adapter {
		$kind = $this->registry()->kind( $id );
		if ( null !== $kind ) {
			return $kind->draft( array( 'key' => $key ) + $typed );
		}
		$adapter = $this->adapter( $id );
		if ( '' === $key ) {
			return $adapter;
		}
		return $adapter instanceof ProviderSetup || $adapter instanceof StoredProvider ? $adapter->with_key( $key ) : $adapter;
	}

	/**
	 * Whether an id is a kind's: a provider not added yet.
	 *
	 * @param string $id Id.
	 * @return bool
	 */
	public function is_kind( string $id ): bool {
		return null !== $this->registry()->kind( $id );
	}

	/**
	 * The models to choose from: the live list when the provider has one,
	 * otherwise its starting list.
	 *
	 * @param string               $id    Provider or kind id.
	 * @param string               $key   Typed key, or ''.
	 * @param array<string, mixed> $typed For a kind: base.
	 * @return array<string, mixed>
	 * @throws ActionError When the provider refuses.
	 */
	public function models( string $id, string $key = '', array $typed = array() ): array {
		$adapter = $this->with_key( $id, $key, $typed );
		// What a failure says is about a saved provider, never a kind.
		$key = $this->is_kind( $id ) ? 'typed' : $key;
		if ( ! $adapter instanceof ListsModels ) {
			return array(
				'models' => $adapter->models(),
				'live'   => false,
			);
		}
		try {
			$live = $adapter->list_models();
		} catch ( ProviderError $error ) {
			if ( '' === $key ) {
				$this->learn( $error );
			}
			throw new ActionError( 'cliezoo_ai_' . strtolower( $error->code() ), $error->friendly(), $error->status() );
		}
		if ( '' === $key ) {
			$this->clear( $id );
		}
		return array(
			'models' => $live ? $live : $adapter->models(),
			'live'   => (bool) $live,
		);
	}

	/**
	 * This month's use of each provider: requests and tokens, with whether
	 * any of the tokens were estimated. Money is Cliezoo Pro's.
	 *
	 * @return array<string, array{requests: int, tokens: int, estimated: bool}>
	 */
	private function month(): array {
		global $wpdb;
		$table = $this->plugin->entities()->get( 'ai_runs' )->table();
		// The studio's month, from its first midnight, as a UTC stamp to
		// compare with created_at: the UTC month began hours off (G-0395).
		$since = get_gmt_from_date( current_time( 'Y-m-01' ) . ' 00:00:00' );
		$rows  = (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery,PluginCheck.Security.DirectDB.UnescapedDBParameter -- A small aggregate over this month.
			$wpdb->prepare( "SELECT provider, COUNT(*) AS requests, SUM(input_tokens + output_tokens) AS tokens, SUM(cost) AS cost, MAX(estimated) AS estimated FROM {$table} WHERE created_at >= %s AND provider <> '' GROUP BY provider", $since ), // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Table from code.
			ARRAY_A
		);
		$out   = array();
		foreach ( $rows as $row ) {
			$out[ (string) $row['provider'] ] = array(
				'requests'  => (int) $row['requests'],
				'tokens'    => (int) $row['tokens'],
				'cost'      => (int) $row['cost'],
				'estimated' => (bool) $row['estimated'],
			);
		}
		return $out;
	}
}
