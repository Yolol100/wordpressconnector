<?php
/**
 * Provides Runner behavior for connector request processing.
 *
 * @package WordPressConnector
 */

declare( strict_types = 1 );

namespace Webactueel\WordPressConnector\Runtime;

use RuntimeException;
use Throwable;
use Webactueel\WordPressConnector\Security\Policy;
use Webactueel\WordPressConnector\Security\ReleaseApproval;
use Webactueel\WordPressConnector\Support\Fingerprint;
use Webactueel\WordPressConnector\Support\Input;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Keep isolated REST/MCP/CLI and contract harness entrypoints consistent.
require_once __DIR__ . '/class-diagnostics.php';

require_once __DIR__ . '/trait-runnermethods.php';

/**
 * Provides Runner behavior for connector request processing.
 */
final class Runner {

	/** Existing actions with adapter-provided, independently checked recovery. */
	private const NATIVE_RESTORE_CANDIDATES = array( 'term.assign', 'menu.location_set', 'menu.update', 'theme_mod.update', 'theme_mod.remove', 'comment.update', 'filesystem.create_text', 'filesystem.write_text', 'filesystem.delete_text', 'role.create', 'role.update', 'role.delete', 'cron.schedule', 'cron.delete' );

	/** Exact stored-source state adapters with explicit readback mode. */
	private const NATIVE_EXACT_STATE_ACTIONS = array( 'filesystem.create_text', 'filesystem.write_text', 'filesystem.delete_text', 'role.create', 'role.update', 'role.delete', 'cron.schedule', 'cron.delete' );
	use RunnerMethods {
		read_batch_compat as public readBatch;
		mutation_status as mutationStatus;
	}

	/**
	 * Registry maintained by the connector.
	 *
	 * @var Registry
	 */
	private Registry $registry;
	/**
	 * Snapshots maintained by the connector.
	 *
	 * @var SnapshotStore
	 */
	private SnapshotStore $snapshots;
	/**
	 * Processed maintained by the connector.
	 *
	 * @var ProcessedStore
	 */
	private ProcessedStore $processed;

	/**
	 * Initialize the Runner component dependencies.
	 *
	 * @param Registry       $registry Action registry.
	 * @param SnapshotStore  $snapshots Input for the operation.
	 * @param ProcessedStore $processed Input for the operation.
	 */
	public function __construct( Registry $registry, SnapshotStore $snapshots, ProcessedStore $processed ) {
		$this->registry  = $registry;
		$this->snapshots = $snapshots;
		$this->processed = $processed;
		$this->registry->register( 'connector.actions', array( $this, 'actions' ), array( 'description' => 'List registered actions and security metadata.' ) );
		$this->registry->register(
			'connector.batch',
			array( $this, 'batch' ),
			array(
				'mutation'    => true,
				'description' => 'Execute up to 25 connector operations with compensation on failure.',
			)
		);
		$this->registry->register( 'connector.read_batch', array( $this, 'readBatch' ), array( 'description' => 'Read up to 25 supported actions with one permission-checked request and no mutations.' ) );
		$this->registry->register(
			'connector.rollback',
			array( $this, 'rollback' ),
			array(
				'mutation'    => true,
				'privileged'  => true,
				'description' => 'Execute a stored rollback snapshot by request_id.',
			)
		);
		$this->registry->register(
			'connector.cleanup',
			array( $this, 'cleanup' ),
			array(
				'mutation'    => true,
				'privileged'  => true,
				'description' => 'Delete expired idempotency and rollback state.',
			)
		);
		$this->registry->register(
			'connector.mutation_status',
			array( $this, 'mutationStatus' ),
			array(
				'privileged'  => true,
				'capability'  => 'manage_options',
				'description' => 'Read a sanitized request outcome and lock status for private administrator reconciliation.',
			)
		);
	}

	/**
	 * Process the run operation in the Runner component.
	 *
	 * @param Request $request Input for the operation.
	 * @param array   $context Authorized execution context.
	 *
	 * @return array Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	public function run( Request $request, array $context = array() ): array {
		$lock_token           = '';
		$management_audit_key = '';
		$reserved = false;
		$provider_returned = false;
		try {
			$management_audit_key = $this->begin_management_audit( $request, $context );
			$descriptor           = $this->registry->descriptor( $request->action() );
			if ( Policy::publicRepositoryContext() ) {
				$descriptor = $this->public_descriptor( $request->action(), $request->payload(), $descriptor, $request->dryRun(), $request->expectedFingerprint() );
			}
			Policy::assertActionAllowed( $descriptor, $request->dryRun(), $request->confirm() );
			$request_fingerprint = Fingerprint::make(
				array(
					'action'               => $request->action(),
					'payload'              => $request->payload(),
					'expected_fingerprint' => $request->expectedFingerprint(),
					'expected_state_token' => $request->expectedStateToken(),
				)
			);
			if ( ! empty( $descriptor['mutation'] ) && ! $request->dryRun() ) {
				$lock_token = $this->processed->acquireMutationLock( $request->id() );
				if ( '' === $lock_token ) {
					throw new RuntimeException( 'Another connector mutation is already in progress. Retry this request.' );
				}
				$existing = $this->processed->get( $request->id() );
				if ( $existing ) {
					if ( ! isset( $existing['fingerprint'] ) || ! hash_equals( (string) $existing['fingerprint'], $request_fingerprint ) ) {
						throw new RuntimeException( 'request_id was already used for a different mutation.' );
					}
					if ( in_array( $existing['state'] ?? null, array( 'pending', 'uncertain' ), true ) ) {
						throw new RuntimeException( 'Mutation request is pending or its outcome is unknown. Do not retry automatically.' );
					}
					if ( isset( $existing['state'] ) && 'completed' !== $existing['state'] ) {
						throw new RuntimeException( 'Mutation request has invalid stored state. Do not retry automatically.' );
					}
					if ( array_key_exists( 'ok', $existing ) && false === $existing['ok'] ) {
						$result = Result::failure(
							$request,
							isset( $existing['terminal_error'] ) && is_string( $existing['terminal_error'] )
								? $existing['terminal_error']
								: 'Completed mutation ended with a terminal execution failure.',
							array(
								'request_fingerprint'  => $request_fingerprint,
								'idempotent_replay'    => true,
								'original_result_hash' => $existing['result_hash'] ?? null,
								'terminal_mutation'    => true,
								'diagnostic'           => Diagnostics::classify( (string) ( $existing['terminal_error'] ?? '' ), true ),
							)
						);
						$this->finish_management_audit( $management_audit_key, 'failed', $result, 'unknown' );
						return $result;
					}
					$result = Result::success(
						$request,
						array(
							'idempotent_replay'    => true,
							'original_result_hash' => $existing['result_hash'] ?? null,
						),
						array( 'request_fingerprint' => $request_fingerprint )
					);
					$this->finish_management_audit( $management_audit_key, 'replayed', $result, 'unknown' );
					return $result;
				}
				// Bind this attempt to the specific owner approval observed under
				// the mutation lock. A replacement approval cannot be consumed by an
				// older in-flight request.
				if ( ! empty( $context['require_owner_approval'] ) ) {
					$fingerprint = $request->expectedFingerprint();
					$approval_id = null === $fingerprint ? null : ReleaseApproval::idForFingerprint( $fingerprint );
					if ( 'connector.update.apply' !== $request->action()
						|| empty( $context['require_release_provenance'] )
						|| null !== $request->expectedStateToken()
						|| null === $approval_id ) {
						throw new RuntimeException( 'Owner approval for this verified Connector release is missing, expired or already used.' );
					}
					// The full, network-dependent dry-run provenance check is safe
					// BEFORE reserving the request ID. A timeout here must not leave
					// an unretryable pending mutation with no provider write.
					$preview = $this->registry->execute(
						$request->action(),
						$request->payload(),
						array_merge(
							$context,
							array(
								'dry_run' => true,
								'confirm' => false,
							)
						)
					);
					if ( ! is_string( $preview['_current_fingerprint'] ?? null )
						|| ! hash_equals( $fingerprint, $preview['_current_fingerprint'] ) ) {
						throw new RuntimeException( 'Verified Connector release changed before the request could be reserved.' );
					}
					$context['owner_approval_id']             = $approval_id;
					$context['expected_prewrite_fingerprint'] = $fingerprint;
				}
				// Durable reservation precedes every provider write. If PHP
				// terminates or the result cannot be stored, future retries
				// must reconcile the original request instead of repeating it.
				$this->processed->begin( $request->id(), $request_fingerprint, $request->action() );
				$reserved = true;
			}
			$context['dry_run']    = $request->dryRun();
			$context['confirm']    = $request->confirm();
			$context['request_id'] = $request->id();
			$context['registry']   = $this->registry;
			// Owner-scoped releases were fully previewed above, before begin().
			// The adapter rechecks the release fingerprint before touching files.
			if ( ! empty( $context['require_owner_approval'] ) ) {
				$data = $this->registry->execute( $request->action(), $request->payload(), $context );
			} else {
				$data = $this->execute_with_state_guards( $request->action(), $request->payload(), $context, $request->expectedFingerprint(), $request->expectedStateToken() );
			}
			$provider_returned = true;
			if ( isset( $data['fingerprint'] ) && is_string( $data['fingerprint'] ) && preg_match( '/^[a-f0-9]{64}\z/', $data['fingerprint'] ) ) {
				$data['state_token'] = Fingerprint::siteTokenFromFingerprint( $data['fingerprint'] );
			}
			if ( isset( $data['_current_fingerprint'] ) && is_string( $data['_current_fingerprint'] ) && preg_match( '/^[a-f0-9]{64}\z/', $data['_current_fingerprint'] ) ) {
				$data['current_state_token'] = Fingerprint::siteTokenFromFingerprint( $data['_current_fingerprint'] );
			}
			$rollback         = isset( $data['_rollback'] ) && is_array( $data['_rollback'] ) ? $data['_rollback'] : null;
			$terminal_error   = isset( $data['_terminal_error'] ) && is_string( $data['_terminal_error'] )
				? trim( $data['_terminal_error'] )
				: '';
			$terminal_context = array();
			foreach ( array( 'name', 'execution_may_have_started', 'provider_error_code' ) as $key ) {
				if ( array_key_exists( $key, $data ) ) {
					$terminal_context[ $key ] = $data[ $key ];
				}
			}
			unset( $data['_rollback'], $data['_current_fingerprint'], $data['_terminal_error'] );
			if ( $rollback && ! $request->dryRun() && ! empty( $descriptor['mutation'] ) ) {
				$this->snapshots->put(
					$request->id(),
					$rollback,
					array_merge(
						array(
							'source_action'          => $request->action(),
							'public_repository_mode' => Policy::publicRepositoryContext(),
						),
						! empty( $context['management_execution'] ) && 'connector.batch' === $request->action()
							? array( 'management_actions' => array_column( $request->payload()['operations'], 'action' ) )
							: array()
					)
				);
				$data['rollback_request_id'] = $request->id();
			}
			if ( '' !== $terminal_error ) {
				$result = Result::failure(
					$request,
					$terminal_error,
					array(
						'request_fingerprint' => $request_fingerprint,
						'terminal_mutation'   => true,
						'terminal_context'    => $terminal_context,
						'diagnostic'          => Diagnostics::classify( $terminal_error, true ),
					)
				);
				if ( ! $request->dryRun() && ! empty( $descriptor['mutation'] ) ) {
					$this->processed->put(
						$request->id(),
						$request_fingerprint,
						$request->action(),
						Fingerprint::make( $result ),
						false,
						$terminal_error
					);
				}
				$this->finish_management_audit( $management_audit_key, 'failed', $result, 'unknown' );
				return $result;
			}

			$result = Result::success( $request, $data, array( 'request_fingerprint' => $request_fingerprint ) );
			if ( ! $request->dryRun() && ! empty( $descriptor['mutation'] ) ) {
				$this->processed->put( $request->id(), $request_fingerprint, $request->action(), Fingerprint::make( $result ), true );
			}
			$this->finish_management_audit(
				$management_audit_key,
				$request->dryRun() ? 'preview' : 'completed',
				$result,
				isset( $data['rollback_request_id'] ) ? 'snapshot_saved' : ( 'connector.rollback' === $request->action() ? 'restored_or_reported' : 'none' )
			);
			return $result;
		} catch ( Throwable $error ) {
			$message = $this->safe_execution_error( $error );
			$result = Result::failure(
				$request,
				$message,
				array(
					'exception'  => $error instanceof \TypeError ? 'invalid_request' : get_class( $error ),
					'diagnostic' => Diagnostics::classify( $message, isset( $descriptor ) && ! empty( $descriptor['mutation'] ) && ! $request->dryRun() ),
					'execution_may_have_started' => $reserved,
				)
			);
			if ( $reserved && ! $provider_returned ) {
				$result['meta']['reservation_finalized'] = true;
				try {
					// The PHP call has returned by throwing, but the provider may
					// already have written. Finalize only as an uncertain barrier.
					$this->processed->mark_uncertain( $request->id(), $request_fingerprint, $request->action(), Fingerprint::make( $result ), $message );
				} catch ( Throwable $persistence_error ) {
					// Retain the original pending reservation if storage failed.
					$result['meta']['reservation_finalized'] = false;
				}
			}
			$this->finish_management_audit( $management_audit_key, 'unknown', $result, 'unknown' );
			return $result;
		} finally {
			if ( '' !== $lock_token ) {
				$this->processed->releaseMutationLock( $lock_token );
			}
		}
	}

	/**
	 * Return a bounded, machine-classifiable input error without PHP internals.
	 * @param Throwable $error Original provider failure.
	 * @return string Safe error message.
	 */
	private function safe_execution_error( Throwable $error ): string {
		return $error instanceof \TypeError
			? 'Invalid input: action field has an unsupported value type.'
			: ( $error instanceof \Error ? 'Connector provider encountered an internal runtime error.' : $error->getMessage() );
	}

	/**
	 * Reserve a management event before any routed action can run.
	 * Payloads and credentials are deliberately excluded from the record.
	 *
	 * @param Request $request Validated request.
	 * @param array   $context Authorized execution context.
	 * @return string Unique option name, or an empty string for non-management work.
	 * @throws RuntimeException When a management event cannot be reserved.
	 */
	private function begin_management_audit( Request $request, array $context ): string {
		if ( empty( $context['management_execution'] ) ) {
			return '';
		}
		$attempt = bin2hex( random_bytes( 16 ) );
		$key     = 'wpconnector_event_' . hash( 'sha256', $request->id() . ':' . $request->action() . ':' . $attempt );
		$event   = array(
			'time'     => time(),
			'site'     => function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : 1,
			'user'     => function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0,
			'actor'    => function_exists( 'get_current_user_id' ) ? get_current_user_id() : 0,
			'action'   => $request->action(),
			'request'  => hash( 'sha256', $request->id() ),
			'attempt'  => hash( 'sha256', $attempt ),
			'before'   => $request->expectedFingerprint(),
			'after'    => null,
			'result'   => 'unknown',
			'recovery' => 'none',
		);
		if ( 'connector.batch' === $request->action() ) {
			$event['actions'] = array_values(
				array_filter(
					array_map(
						static fn( $operation ): string => is_array( $operation ) && is_string( $operation['action'] ?? null ) ? $operation['action'] : '',
						(array) ( $request->payload()['operations'] ?? array() )
					),
					static fn( string $action ): bool => '' !== $action
				)
			);
		}
		if ( ! add_option( $key, $event, '', false ) ) {
			throw new RuntimeException( 'Management audit event could not be reserved; no action was started.' );
		}
		return $key;
	}

	/**
	 * Complete the reserved management event without persisting action payloads.
	 *
	 * @param string $key Audit option name.
	 * @param string $status Bounded outcome label.
	 * @param array  $result Sanitized Connector result envelope.
	 * @param string $recovery Bounded recovery status.
	 * @throws RuntimeException When the reserved event cannot be persisted and verified.
	 */
	private function finish_management_audit( string $key, string $status, array $result, string $recovery ): void {
		if ( '' === $key ) {
			return;
		}
		wp_cache_delete( $key, 'options' );
		$event = get_option( $key, false );
		if ( ! is_array( $event ) ) {
			throw new RuntimeException( 'Management audit reservation is missing; execution outcome cannot be certified.' );
		}
		$after             = Fingerprint::make( $result );
		$event['result']   = $status;
		$event['after']    = $after;
		$event['recovery'] = $recovery;
		update_option( $key, $event, false );
		wp_cache_delete( $key, 'options' );
		$stored = get_option( $key, false );
		if ( ! is_array( $stored ) || ( $stored['result'] ?? null ) !== $status ||
			( $stored['after'] ?? null ) !== $after || ( $stored['recovery'] ?? null ) !== $recovery ) {
			throw new RuntimeException( 'Management audit completion could not be read back; execution outcome remains uncertified.' );
		}
	}

	/**
	 * Process the actions operation in the Runner component.
	 *
	 * @param array $payload Requested action payload.
	 * @param array $context Authorized execution context.
	 *
	 * @return array Operation result.
	 */
	public function actions( array $payload, array $context ): array {
		// This read is independent of request input; retain the common registry callback signature.
		unset( $payload, $context );

		return array( 'actions' => $this->registry->catalog() );
	}

	/**
	 * Single-roundtrip fast path for independent reads. Preflight every leaf
	 * before executing any to prevent a later unsafe action from partly running.
	 * Mutations, sensitive exports and nested actions are never eligible.
	 *
	 * @param array $payload Validated action payload.
	 * @param array $context Authorized execution context.
	 *
	 * @throws \RuntimeException When the requested operation cannot be completed safely.
	 */
	public function read_batch( array $payload, array $context ): array {
		$operations = isset( $payload['operations'] ) && is_array( $payload['operations'] ) ? $payload['operations'] : array();
		if ( ! $operations || count( $operations ) > 25 || array_keys( $payload ) !== array( 'operations' ) ) {
			throw new RuntimeException( 'connector.read_batch requires 1-25 operations.' );
		}

		$allowed = array();
		foreach ( array_values( $operations ) as $index => $operation ) {
			if ( ! is_array( $operation ) || ! isset( $operation['action'] ) || ! is_string( $operation['action'] )
			|| ! isset( $operation['payload'] ) || ! is_array( $operation['payload'] )
			|| array_diff( array_keys( $operation ), array( 'action', 'payload' ) ) ) {
				throw new RuntimeException( 'Read batch operation at index ' . (int) $index . ' is invalid.' );
			}
			$action = $operation['action'];
			if ( in_array( $action, array( 'connector.read_batch', 'connector.batch', 'connector.rollback', 'connector.cleanup' ), true )
			|| 'wordpress.ability.execute' === $action ) { // phpcs:ignore WordPress.WP.CapitalPDangit.MisspelledInText -- Protected public action identifier.
				throw new RuntimeException( 'Nested and delegated actions are not allowed in connector.read_batch.' );
			}
			$descriptor = $this->registry->descriptor( $action );
			if ( ! empty( $descriptor['mutation'] ) || ! empty( $descriptor['sensitive'] ) || ! empty( $descriptor['system_update'] ) ) {
				throw new RuntimeException( 'Mutating, sensitive and system-update actions are not allowed in connector.read_batch.' );
			}
			if ( Policy::publicRepositoryContext() ) {
				$descriptor = $this->public_descriptor( $action, $operation['payload'], $descriptor, true, null );
			}
			Policy::assertActionAllowed( $descriptor, true, false );
			$allowed[] = array(
				'action'  => $action,
				'payload' => $operation['payload'],
			);
		}

		$results = array();
		foreach ( $allowed as $operation ) {
			$result = $this->registry->execute(
				$operation['action'],
				$operation['payload'],
				array_merge(
					$context,
					array(
						'dry_run' => true,
						'confirm' => false,
					)
				)
			);
			unset( $result['_rollback'], $result['_current_fingerprint'] );
			$results[] = array(
				'action' => $operation['action'],
				'result' => $result,
			);
		}
		return array( 'operations' => $results );
	}

	/**
	 * Process the batch operation in the Runner component.
	 *
	 * @param array $payload Requested action payload.
	 * @param array $context Authorized execution context.
	 *
	 * @return array Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	public function batch( array $payload, array $context ): array {
		$operations = isset( $payload['operations'] ) && is_array( $payload['operations'] ) ? $payload['operations'] : array();
		if ( ! $operations || count( $operations ) > 25 || array_keys( $payload ) !== array( 'operations' ) ) {
			throw new RuntimeException( 'connector.batch requires 1-25 operations.' );
		}

		// Validate every leaf's shape and access policy before executing the first mutation.
		// State fingerprints remain checked at execution time for sequential dependencies.
		$prepared = array();
		foreach ( array_values( $operations ) as $index => $operation ) {
			if ( ! is_array( $operation ) || ! isset( $operation['action'] ) || ! is_string( $operation['action'] )
			|| ! array_key_exists( 'payload', $operation ) || ! is_array( $operation['payload'] )
			|| array_diff( array_keys( $operation ), array( 'action', 'payload', 'expected_fingerprint', 'expected_state_token' ) ) ) {
				throw new RuntimeException( 'Batch operation at index ' . (int) $index . ' is invalid.' );
			}
			$action = $operation['action'];
			if ( in_array( $action, array( 'connector.batch', 'connector.read_batch', 'connector.rollback', 'connector.cleanup' ), true ) ) {
				throw new RuntimeException( 'Nested batch, rollback or cleanup operations are not allowed.' );
			}
			if ( in_array( $action, array( 'wordpress.ability.execute', 'wordpress.ability.execute_approved' ), true ) ) {
				throw new RuntimeException( 'Delegated Ability mutations are not allowed inside connector.batch because they do not provide connector rollback guarantees.' );
			}
			$expected             = $operation['expected_fingerprint'] ?? null;
			$expected_state_token = $operation['expected_state_token'] ?? null;
			foreach ( array(
				'expected_fingerprint' => $expected,
				'expected_state_token' => $expected_state_token,
			) as $guard => $value ) {
				if ( null !== $value && ( ! is_string( $value ) || ! preg_match( '/^[a-f0-9]{64}\\z/', $value ) ) ) {
					throw new RuntimeException( 'Invalid ' . esc_html( $guard ) . ' at batch index ' . (int) $index . '.' );
				}
			}
			if ( Policy::publicRepositoryContext() && empty( $context['dry_run'] ) && null === $expected ) {
				throw new RuntimeException( 'Confirmed public batch operation requires expected_fingerprint at index ' . (int) $index . '.' );
			}
			$descriptor = $this->registry->descriptor( $action );
			if ( ! empty( $context['management_execution'] ) && empty( $context['dry_run'] ) &&
				! empty( $descriptor['mutation'] ) && null === $expected ) {
				throw new RuntimeException( 'Central management writes require the exact fingerprint returned by their approved preview.' );
			}
			if ( Policy::publicRepositoryContext() ) {
				$descriptor = $this->public_descriptor( $action, $operation['payload'], $descriptor, ! empty( $context['dry_run'] ), $expected );
			}
			Policy::assertActionAllowed( $descriptor, ! empty( $context['dry_run'] ), ! empty( $context['confirm'] ) );
			$prepared[] = array(
				'action'               => $action,
				'payload'              => $operation['payload'],
				'expected_fingerprint' => $expected,
				'expected_state_token' => $expected_state_token,
			);
		}

		$results   = array();
		$rollbacks = array();
		try {
			foreach ( $prepared as $position => $operation ) {
				$audit_created     = false;
				$execution_started = false;
				$action            = $operation['action'];
				// Recheck authorization at execution time: a preceding operation
				// may change the current user's capabilities or target visibility.
				$descriptor = $this->registry->descriptor( $action );
				if ( Policy::publicRepositoryContext() ) {
					$descriptor = $this->public_descriptor( $action, $operation['payload'], $descriptor, ! empty( $context['dry_run'] ), $operation['expected_fingerprint'] );
				}
				Policy::assertActionAllowed( $descriptor, ! empty( $context['dry_run'] ), ! empty( $context['confirm'] ) );
				$audit_key       = '';
				$protected_write = false;
				if ( ! empty( $context['management_execution'] ) ) {
					$audit_key = 'wpconnector_event_' . hash( 'sha256', $context['request_id'] . ':' . $position );
					$event     = array(
						'time'     => time(),
						'site'     => get_current_blog_id(),
						'user'     => get_current_user_id(),
						'actor'    => get_current_user_id(),
						'action'   => $action,
						'before'   => $operation['expected_fingerprint'],
						'after'    => null,
						'result'   => 'unknown',
						'recovery' => 'none',
					);
					if ( ! add_option( $audit_key, $event, '', false ) ) {
						throw new RuntimeException( 'Duplicate or unavailable management audit record.' );
					}
					$event_index   = get_option( 'wpconnector_event_index', array() );
					$event_index   = is_array( $event_index ) ? $event_index : array();
					$event_index[] = $audit_key;
					update_option( 'wpconnector_event_index', array_slice( array_values( array_unique( $event_index ) ), -100 ), false );
					$audit_created   = true;
					$protected_write = ! empty( $descriptor['mutation'] ) && empty( $context['dry_run'] ) &&
						preg_match( '/^(core|theme|theme_mod|plugin|file|filesystem|role|user|multisite|custom_css|term(?=\.assign|\.delete)|menu(?=\.location_set|\.update|\.delete|\.item_upsert|\.item_delete)|widget(?=\.update|\.instance)|post(?=\.revisions_prune)|comment(?=\.update)|acf(?=\.update|\.schema\.(create_field_group|delete_field_group))|yoast\.features|yoast\.templates|yoast\.site_representation|yoast(?=\.update)|gtranslate\.settings|optimizer\.settings|woocommerce\.settings|settings(?=\.update)|shop(?=\.order_update|\.coupon)|woocommerce(?=\.product\.(update|create|delete))|elementor(?=\.patch_element|\.replace_document|\.form_upsert)|gutenberg(?=\.patch|\.replace)|site_editor(?=\.template\.update|\.global_styles\.update)|media(?=\.update|\.assign|\.import|\.rename|\.regenerate)|connector|code_snippet|code_snippets|snippet|[w]ordpress|option|network_option|system|optimizer|maintenance|cache|rewrite|cron)\./', $action );
					if ( $protected_write ) {
						if ( ! in_array( $action, array( 'custom_css.update', 'custom_css.patch', 'site.identity.update', 'yoast.snippet.update', 'yoast.site_representation.update', 'gtranslate.settings.update', 'optimizer.settings.update', 'woocommerce.settings.update', 'plugin.settings.update', 'yoast.features.update', 'yoast.templates.update', 'yoast.update', 'acf.update', 'acf.schema.create_field_group', 'acf.schema.delete_field_group', 'elementor.patch_element', 'elementor.replace_document', 'elementor.form_upsert', 'woocommerce.product.update', 'woocommerce.product.create', 'woocommerce.product.delete', 'media.update', 'media.assign', 'media.import', 'media.rename', 'media.regenerate', 'gutenberg.patch', 'gutenberg.replace', 'site_editor.template.update', 'site_editor.global_styles.update', 'term.assign', 'menu.location_set', 'menu.update', 'theme_mod.update', 'theme_mod.remove', 'comment.update', 'filesystem.create_text', 'filesystem.write_text', 'filesystem.delete_text', 'role.create', 'role.update', 'role.delete', 'cron.schedule', 'cron.delete', 'menu.delete', 'menu.item_upsert', 'menu.item_delete', 'widget.update', 'widget.instance', 'settings.update', 'shop.order_update', 'shop.coupon', 'term.delete', 'post.revisions_prune', 'core.update' ), true ) || 1 !== count( $prepared ) ) {
							throw new RuntimeException( 'No verified pre-write recovery adapter for this operation.' );
						}
						$probe                                    = $this->registry->execute( $action, $operation['payload'], array_merge( $context, array( 'dry_run' => true ) ) );
						$native_restore_candidate                 = in_array( $action, self::NATIVE_RESTORE_CANDIDATES, true );
						$native_restore_hash                      = $native_restore_candidate && is_array( $probe['_rollback']['payload'] ?? null )
							? $this->native_restore_fingerprint( $action, $probe['_rollback']['payload'] ) : null;
						$native_restore_invalid                   = $native_restore_candidate && (
							( $probe['_rollback']['action'] ?? null ) !== ( Policy::management_restore_action( $action ) ?? $action ) ||
							null === $native_restore_hash || ! is_string( $probe['_current_fingerprint'] ?? null ) ||
							! hash_equals( $probe['_current_fingerprint'], $native_restore_hash ) ||
							null === $this->native_restore_fingerprint( $action, $probe['_rollback']['payload'], false )
						);
						$core_update_probe_invalid                 = 'core.update' === $action && ( ! is_string( $probe['_current_fingerprint'] ?? null ) || false !== ( $probe['rollback_supported'] ?? null ) );
						$settings_update_probe_invalid             = 'settings.update' === $action && (
							! is_array( $probe['before'] ?? null ) || ! is_array( $probe['after'] ?? null ) ||
							! is_string( $probe['_current_fingerprint'] ?? null ) ||
							! is_array( $probe['_rollback'] ?? null ) || 'settings.restore' !== ( $probe['_rollback']['action'] ?? null ) ||
							! is_array( $probe['_rollback']['payload']['fields'] ?? null ) || $probe['_rollback']['payload']['fields'] !== $probe['before'] ||
							! is_string( $probe['_rollback']['payload']['expected_after_fingerprint'] ?? null )
						);
						$shop_order_probe_invalid                = 'shop.order_update' === $action && (
							! is_array( $probe['before'] ?? null ) || ! is_array( $probe['after'] ?? null ) ||
							! is_int( $probe['before']['id'] ?? null ) || ( $probe['before']['id'] ?? null ) !== ( $operation['payload']['id'] ?? null ) ||
							! is_string( $probe['before']['status'] ?? null ) || ! is_string( $probe['after']['status'] ?? null ) ||
							! is_string( $probe['_current_fingerprint'] ?? null ) ||
							! hash_equals( Fingerprint::make( $probe['before'] ), $probe['_current_fingerprint'] )
						);
						$shop_coupon_probe_invalid               = 'shop.coupon' === $action && (
							'update' !== ( $operation['payload']['operation'] ?? null ) ||
							! is_array( $probe['before'] ?? null ) || ! is_array( $probe['after'] ?? null ) ||
							( $probe['before']['id'] ?? null ) !== ( $operation['payload']['id'] ?? null ) ||
							! is_string( $probe['_current_fingerprint'] ?? null ) ||
							! hash_equals( Fingerprint::make( $probe['before'] ), $probe['_current_fingerprint'] )
						);
						$contract_restore_probe_invalid            = in_array( $action, array( 'menu.delete', 'menu.item_upsert', 'menu.item_delete', 'widget.update', 'widget.instance', 'term.delete', 'post.revisions_prune' ), true )
							&& ( ! is_array( $probe['_rollback'] ?? null )
								|| ! is_string( $probe['_rollback']['action'] ?? null )
								|| ! is_array( $probe['_rollback']['payload'] ?? null )
								|| Policy::management_restore_action( $action, $operation['payload'] ) !== $probe['_rollback']['action'] );
						$plugin_settings_probe_invalid            = 'plugin.settings.update' === $action && (
							! is_string( $probe['plugin'] ?? null ) || ! in_array( $probe['plugin'], array( 'wp_rocket', 'imagify', 'really_simple_security', 'joinchat' ), true ) ||
							! is_array( $probe['_rollback'] ?? null ) || 'plugin.settings.update' !== ( $probe['_rollback']['action'] ?? null ) ||
							! is_array( $probe['_rollback']['payload']['fields'] ?? null ) ||
							! is_string( $probe['_rollback']['payload']['expected_after_fingerprint'] ?? null ) ||
							! is_string( $probe['_rollback']['payload']['expected_restored_fingerprint'] ?? null )
						);
						$yoast_features_probe_invalid             = 'yoast.features.update' === $action && (
							! is_array( $probe['before'] ?? null ) || ! is_array( $probe['after'] ?? null ) ||
							! is_string( $probe['_current_fingerprint'] ?? null ) ||
							! is_array( $probe['_rollback'] ?? null ) || 'yoast.features.restore' !== ( $probe['_rollback']['action'] ?? null ) ||
							! is_array( $probe['_rollback']['payload']['fields'] ?? null ) ||
							! is_string( $probe['_rollback']['payload']['expected_after_fingerprint'] ?? null ) ||
							! is_string( $probe['_rollback']['payload']['expected_restored_fingerprint'] ?? null )
						);
						$yoast_templates_probe_invalid            = 'yoast.templates.update' === $action && (
							! is_array( $probe['before'] ?? null ) || ! is_array( $probe['after'] ?? null ) ||
							! is_string( $probe['_current_fingerprint'] ?? null ) ||
							! is_array( $probe['_rollback'] ?? null ) || 'yoast.templates.restore' !== ( $probe['_rollback']['action'] ?? null ) ||
							! is_array( $probe['_rollback']['payload']['fields'] ?? null ) ||
							! is_string( $probe['_rollback']['payload']['expected_after_fingerprint'] ?? null ) ||
							! is_string( $probe['_rollback']['payload']['expected_restored_fingerprint'] ?? null )
						);
						$acf_schema_create_probe_invalid          = 'acf.schema.create_field_group' === $action && (
							! is_array( $probe['requested_schema']['group'] ?? null ) || ! is_array( $probe['requested_schema']['fields'] ?? null ) ||
							! is_string( $probe['group_key'] ?? null ) || ! is_string( $probe['_current_fingerprint'] ?? null ) ||
							! is_array( $probe['_rollback'] ?? null ) || 'acf.schema.delete_field_group' !== ( $probe['_rollback']['action'] ?? null ) ||
							! is_array( $probe['_rollback']['payload']['expected_schema'] ?? null ) ||
							! is_string( $probe['_rollback']['payload']['expected_after_fingerprint'] ?? null ) ||
							! is_string( $probe['_rollback']['payload']['expected_restored_fingerprint'] ?? null )
						);
						$acf_schema_delete_probe_invalid          = 'acf.schema.delete_field_group' === $action && (
							! is_string( $probe['group_key'] ?? null ) || ! is_array( $probe['before'] ?? null ) ||
							! is_string( $probe['_current_fingerprint'] ?? null ) ||
							! is_array( $probe['_rollback'] ?? null ) || 'acf.schema.create_field_group' !== ( $probe['_rollback']['action'] ?? null ) ||
							! is_array( $probe['_rollback']['payload']['group'] ?? null ) ||
							! is_array( $probe['_rollback']['payload']['fields'] ?? null ) ||
							! is_string( $probe['_rollback']['payload']['expected_after_fingerprint'] ?? null ) ||
							! is_string( $probe['_rollback']['payload']['expected_restored_fingerprint'] ?? null )
						);
						$elementor_probe_invalid                  = in_array( $action, array( 'elementor.patch_element', 'elementor.replace_document', 'elementor.form_upsert' ), true ) && (
							! is_int( $probe['post_id'] ?? null ) || ! is_string( $probe['_current_fingerprint'] ?? null ) ||
							! is_array( $probe['_rollback'] ?? null ) || 'elementor.replace_document' !== ( $probe['_rollback']['action'] ?? null ) ||
							! is_array( $probe['_rollback']['payload'] ?? null ) ||
							( $probe['_rollback']['payload']['id'] ?? null ) !== $probe['post_id'] ||
							! is_array( $probe['_rollback']['payload']['data'] ?? null ) ||
							! is_array( $probe['_rollback']['payload']['page_settings'] ?? null ) ||
							( 'elementor.form_upsert' !== $action && (
								! is_string( $probe['_rollback']['payload']['edit_mode'] ?? null ) ||
								! is_string( $probe['_rollback']['payload']['template_type'] ?? null ) ||
								! is_array( $probe['_rollback']['payload']['conditions'] ?? null )
							) ) ||
							( 'elementor.replace_document' === $action && ! is_array( $probe['before'] ?? null ) )
						);
						$woocommerce_product_probe_invalid        = 'woocommerce.product.update' === $action && (
							! is_array( $probe['before'] ?? null ) || ! is_array( $probe['after'] ?? null ) ||
							! is_string( $probe['_current_fingerprint'] ?? null ) ||
							! is_array( $probe['_rollback'] ?? null ) || 'woocommerce.product.update' !== ( $probe['_rollback']['action'] ?? null ) ||
							! is_array( $probe['_rollback']['payload'] ?? null ) ||
							( $probe['_rollback']['payload']['id'] ?? null ) !== ( $probe['before']['id'] ?? null ) ||
							( $probe['_rollback']['payload'] ?? null ) !== $probe['before'] ||
							! is_string( $probe['before']['type'] ?? null ) ||
							! is_bool( $probe['before']['manage_stock'] ?? null ) ||
							( ! is_int( $probe['before']['stock_quantity'] ?? null ) && ! is_float( $probe['before']['stock_quantity'] ?? null ) && null !== ( $probe['before']['stock_quantity'] ?? null ) ) || ( is_float( $probe['before']['stock_quantity'] ?? null ) && ! is_finite( $probe['before']['stock_quantity'] ) ) ||
							! is_string( $probe['before']['stock_status'] ?? null ) ||
							! is_string( $probe['before']['backorders'] ?? null )
						);
						$woocommerce_product_create_probe_invalid = 'woocommerce.product.create' === $action && (
							! is_array( $probe['would_create'] ?? null ) ||
							! is_string( $probe['_current_fingerprint'] ?? null ) ||
							! is_string( $probe['would_create']['type'] ?? null ) ||
							isset( $probe['_rollback'] )
						);
						$woocommerce_product_delete_probe_invalid = 'woocommerce.product.delete' === $action && (
							! is_array( $probe['before'] ?? null ) ||
							! is_string( $probe['_current_fingerprint'] ?? null ) ||
							! is_array( $probe['_rollback'] ?? null ) || 'woocommerce.product.create' !== ( $probe['_rollback']['action'] ?? null ) ||
							! is_array( $probe['_rollback']['payload'] ?? null ) ||
							! is_int( $probe['_rollback']['payload']['restored_from_id'] ?? null ) ||
							! is_string( $probe['_rollback']['payload']['expected_after_fingerprint'] ?? null ) ||
							! is_string( $probe['_rollback']['payload']['expected_restored_fingerprint'] ?? null )
						);
						$media_update_probe_invalid               = 'media.update' === $action && (
							! is_array( $probe['before'] ?? null ) || ! is_array( $probe['after'] ?? null ) ||
							! is_int( $probe['before']['id'] ?? null ) || ! is_string( $probe['_current_fingerprint'] ?? null ) ||
							! is_string( $probe['before']['title'] ?? null ) || ! is_string( $probe['before']['alt'] ?? null ) ||
							! is_string( $probe['before']['caption'] ?? null ) || ! is_string( $probe['before']['description'] ?? null ) ||
							! is_int( $probe['before']['parent'] ?? null ) ||
							( $probe['after']['id'] ?? null ) !== $probe['before']['id'] ||
							! is_string( $probe['after']['title'] ?? null ) || ! is_string( $probe['after']['alt'] ?? null ) ||
							! is_string( $probe['after']['caption'] ?? null ) || ! is_string( $probe['after']['description'] ?? null ) ||
							! is_int( $probe['after']['parent'] ?? null )
						);
						$media_import_probe_invalid               = 'media.import' === $action && (
							! is_array( $probe['would_import'] ?? null ) ||
							! is_string( $probe['_current_fingerprint'] ?? null ) ||
							! is_array( $probe['_rollback'] ?? null ) || 'post.trash' !== ( $probe['_rollback']['action'] ?? null ) ||
							! is_array( $probe['_rollback']['payload'] ?? null ) ||
							0 !== ( $probe['_rollback']['payload']['id'] ?? null )
						);
						$media_rename_probe_invalid               = 'media.rename' === $action && (
							! is_string( $probe['_current_fingerprint'] ?? null ) ||
							! is_array( $probe['_rollback'] ?? null ) || 'media.rename' !== ( $probe['_rollback']['action'] ?? null ) ||
							! is_array( $probe['_rollback']['payload'] ?? null ) ||
							( $probe['_rollback']['payload']['id'] ?? null ) !== ( $operation['payload']['id'] ?? null ) ||
							! is_string( $probe['_rollback']['payload']['filename'] ?? null ) ||
							! is_string( $probe['_rollback']['payload']['expected_restored_fingerprint'] ?? null ) ||
							! hash_equals( $probe['_current_fingerprint'], $probe['_rollback']['payload']['expected_restored_fingerprint'] ) ||
							! is_array( $probe['_rollback']['payload']['metadata'] ?? null ) ||
							! is_string( $probe['_rollback']['payload']['metadata']['file'] ?? null ) ||
							basename( (string) $probe['_rollback']['payload']['metadata']['file'] ) !== $probe['_rollback']['payload']['filename'] ||
							( ! is_array( $probe['would_rename'] ?? null ) && true !== ( $probe['unchanged'] ?? false ) )
						);
						$media_regenerate_probe_invalid           = 'media.regenerate' === $action && (
							! is_array( $probe['before'] ?? null ) ||
							! is_string( $probe['_current_fingerprint'] ?? null ) ||
							! hash_equals( $probe['_current_fingerprint'], Fingerprint::make( $probe['before'] ) ) ||
							! is_array( $probe['_rollback'] ?? null ) || 'media.regenerate' !== ( $probe['_rollback']['action'] ?? null ) ||
							! is_array( $probe['_rollback']['payload'] ?? null ) ||
							( $probe['_rollback']['payload']['id'] ?? null ) !== ( $operation['payload']['id'] ?? null ) ||
							( $probe['_rollback']['payload']['metadata'] ?? null ) !== $probe['before'] ||
							! is_string( $probe['_rollback']['payload']['expected_restored_fingerprint'] ?? null )
						);
						$media_assign_probe_invalid               = 'media.assign' === $action && (
							! is_string( $operation['payload']['target_type'] ?? null ) ||
							! in_array( $operation['payload']['target_type'], array( 'featured_image', 'product_gallery', 'custom_logo', 'site_icon' ), true ) ||
							! array_key_exists( 'before', $probe ) || ! array_key_exists( 'after', $probe ) ||
							! is_string( $probe['_current_fingerprint'] ?? null ) ||
							( 'product_gallery' === ( $operation['payload']['target_type'] ?? null )
								? ( ! is_array( $probe['before'] ) || ! is_array( $probe['after'] ) || ( ! is_int( $operation['payload']['target_id'] ?? null ) && ! is_string( $operation['payload']['target_id'] ?? null ) ) )
								: ( ! is_int( $probe['before'] ) || ! is_int( $probe['after'] ) ||
									( in_array( $operation['payload']['target_type'], array( 'featured_image', 'product_gallery' ), true ) && ( ! is_int( $operation['payload']['target_id'] ?? null ) && ! is_string( $operation['payload']['target_id'] ?? null ) ) ) ) )
						);
						$gutenberg_probe_invalid                  = in_array( $action, array( 'gutenberg.patch', 'gutenberg.replace' ), true ) && (
							! is_int( $probe['post_id'] ?? null ) || ! is_array( $probe['before_blocks'] ?? null ) ||
							! is_array( $probe['after_blocks'] ?? null ) || ! is_string( $probe['_current_fingerprint'] ?? null ) ||
							! is_array( $probe['_rollback'] ?? null ) || 'gutenberg.replace' !== ( $probe['_rollback']['action'] ?? null ) ||
							! is_array( $probe['_rollback']['payload'] ?? null ) ||
							( $probe['_rollback']['payload']['id'] ?? null ) !== $probe['post_id'] ||
							! is_string( $probe['_rollback']['payload']['content'] ?? null ) ||
							! is_string( $probe['_rollback']['payload']['expected_after_fingerprint'] ?? null ) ||
							! is_string( $probe['_rollback']['payload']['expected_restored_fingerprint'] ?? null ) ||
							! hash_equals( $probe['_current_fingerprint'], $probe['_rollback']['payload']['expected_restored_fingerprint'] )
						);
						$site_editor_template_probe_invalid       = 'site_editor.template.update' === $action && (
							! in_array( $probe['kind'] ?? null, array( 'template', 'template_part' ), true ) ||
							! is_string( $probe['id'] ?? null ) || ! is_string( $probe['theme'] ?? null ) ||
							! is_array( $probe['before'] ?? null ) || ! is_string( $probe['before']['content_sha256'] ?? null ) ||
							! is_string( $probe['_current_fingerprint'] ?? null ) ||
							! is_array( $probe['_rollback'] ?? null ) || 'site_editor.template.restore' !== ( $probe['_rollback']['action'] ?? null ) ||
							! is_array( $probe['_rollback']['payload'] ?? null ) ||
							( $probe['_rollback']['payload']['kind'] ?? null ) !== $probe['kind'] ||
							( $probe['_rollback']['payload']['id'] ?? null ) !== $probe['id'] ||
							! is_string( $probe['_rollback']['payload']['content'] ?? null ) ||
							! is_string( $probe['_rollback']['payload']['expected_after_content_sha256'] ?? null ) ||
							! is_string( $probe['_rollback']['payload']['expected_restored_content_sha256'] ?? null ) ||
							! hash_equals( $probe['before']['content_sha256'], $probe['_rollback']['payload']['expected_restored_content_sha256'] ) ||
							! is_string( $probe['_rollback']['payload']['expected_restored_fingerprint'] ?? null ) ||
							! hash_equals( $probe['_current_fingerprint'], $probe['_rollback']['payload']['expected_restored_fingerprint'] )
						);
						$site_editor_global_styles_probe_invalid  = 'site_editor.global_styles.update' === $action && (
							! is_string( $probe['theme'] ?? null ) || ! is_int( $probe['id'] ?? null ) ||
							! is_array( $probe['before'] ?? null ) || ! is_array( $probe['before']['settings'] ?? null ) || ! is_array( $probe['before']['styles'] ?? null ) ||
							! is_string( $probe['before']['fingerprint'] ?? null ) ||
							! hash_equals( $probe['before']['fingerprint'], Fingerprint::make( array( $probe['before']['settings'], $probe['before']['styles'] ) ) ) ||
							! is_string( $probe['_current_fingerprint'] ?? null ) ||
							! hash_equals( $probe['_current_fingerprint'], $probe['before']['fingerprint'] ) ||
							! is_array( $probe['_rollback'] ?? null ) || 'site_editor.global_styles.restore' !== ( $probe['_rollback']['action'] ?? null ) ||
							! is_array( $probe['_rollback']['payload'] ?? null ) ||
							( $probe['_rollback']['payload']['settings'] ?? null ) !== $probe['before']['settings'] ||
							( $probe['_rollback']['payload']['styles'] ?? null ) !== $probe['before']['styles'] ||
							! is_string( $probe['_rollback']['payload']['expected_after_fingerprint'] ?? null ) ||
							! is_string( $probe['_rollback']['payload']['expected_restored_fingerprint'] ?? null ) ||
							! hash_equals( $probe['_current_fingerprint'], $probe['_rollback']['payload']['expected_restored_fingerprint'] )
						);
						$acf_probe_invalid                        = 'acf.update' === $action && (
							( ! is_int( $probe['target'] ?? null ) && ( ! is_string( $probe['target'] ?? null ) || '' === trim( $probe['target'] ) ) ) ||
							! is_array( $probe['before'] ?? null ) || ! is_array( $probe['after'] ?? null ) ||
							! is_string( $probe['_current_fingerprint'] ?? null ) ||
							! is_array( $probe['_rollback'] ?? null ) || 'acf.update' !== ( $probe['_rollback']['action'] ?? null ) ||
							( $probe['_rollback']['payload']['target'] ?? null ) !== $probe['target'] ||
							! is_array( $probe['_rollback']['payload']['fields'] ?? null ) ||
							! is_string( $probe['_rollback']['payload']['expected_after_fingerprint'] ?? null ) ||
							! is_string( $probe['_rollback']['payload']['expected_restored_fingerprint'] ?? null )
						);
						$yoast_post_probe_invalid                 = 'yoast.update' === $action && (
							! is_int( $probe['post_id'] ?? null ) || ! is_array( $probe['before'] ?? null ) || ! is_array( $probe['after'] ?? null ) ||
							! is_string( $probe['_current_fingerprint'] ?? null ) ||
							! is_array( $probe['_rollback'] ?? null ) || 'yoast.update' !== ( $probe['_rollback']['action'] ?? null ) ||
							( $probe['_rollback']['payload']['id'] ?? null ) !== $probe['post_id'] ||
							! is_array( $probe['_rollback']['payload']['fields'] ?? null ) ||
							! is_string( $probe['_rollback']['payload']['expected_after_fingerprint'] ?? null ) ||
							! is_string( $probe['_rollback']['payload']['expected_restored_fingerprint'] ?? null )
						);
						if ( $native_restore_invalid || $core_update_probe_invalid || $settings_update_probe_invalid || $shop_order_probe_invalid || $shop_coupon_probe_invalid || $contract_restore_probe_invalid || $plugin_settings_probe_invalid || $yoast_features_probe_invalid || $yoast_templates_probe_invalid || $yoast_post_probe_invalid || $acf_probe_invalid || $acf_schema_create_probe_invalid || $acf_schema_delete_probe_invalid || $elementor_probe_invalid || $woocommerce_product_probe_invalid || $woocommerce_product_create_probe_invalid || $woocommerce_product_delete_probe_invalid || $media_update_probe_invalid || $media_assign_probe_invalid || $media_import_probe_invalid || $media_rename_probe_invalid || $media_regenerate_probe_invalid || $gutenberg_probe_invalid || $site_editor_template_probe_invalid || $site_editor_global_styles_probe_invalid || ( ! $native_restore_candidate && ! in_array( $action, array( 'woocommerce.settings.update', 'elementor.patch_element', 'elementor.form_upsert', 'woocommerce.product.update', 'woocommerce.product.create', 'media.update', 'media.assign', 'media.import', 'media.rename', 'media.regenerate', 'gutenberg.patch', 'gutenberg.replace', 'post.revisions_prune', 'core.update' ), true ) && ! is_array( $probe['before'] ?? null ) ) ||
							( 'woocommerce.settings.update' === $action
								? ( ! is_array( $probe['_rollback'] ?? null ) ||
									'woocommerce.settings.restore' !== ( $probe['_rollback']['action'] ?? null ) ||
									! is_array( $probe['_rollback']['payload'] ?? null ) ||
									! is_string( $probe['_rollback']['payload']['expected_after_fingerprint'] ?? null ) ||
									! is_string( $probe['group'] ?? null ) || ! is_string( $probe['id'] ?? null ) )
								: ( 'optimizer.settings.update' === $action
								? ( 'ewww' !== ( $operation['payload']['provider'] ?? null ) || ! is_array( $probe['_rollback'] ?? null ) ||
									'optimizer.settings.restore' !== ( $probe['_rollback']['action'] ?? null ) ||
									! is_array( $probe['_rollback']['payload'] ?? null ) || ! is_string( $probe['_rollback']['payload']['expected_after_fingerprint'] ?? null ) )
								: ( 'gtranslate.settings.update' === $action
								? ( ! is_array( $probe['fields'] ?? null ) || ! is_array( $probe['_rollback'] ?? null ) ||
									'gtranslate.settings.restore' !== ( $probe['_rollback']['action'] ?? null ) ||
									! is_array( $probe['_rollback']['payload']['previous_fields'] ?? null ) )
								: ( 'yoast.site_representation.update' === $action
								? ( array_keys( $probe['before'] ) !== array( 'company_or_person', 'company_name', 'company_logo', 'company_logo_id', 'company_logo_meta', 'org_description' ) ||
									! is_array( $probe['after'] ?? null ) || array_keys( $probe['after'] ) !== array_keys( $probe['before'] ) ||
									! is_string( $probe['_current_fingerprint'] ?? null ) )
								: ( 'site.identity.update' === $action
								? ! $this->valid_management_identity_snapshot( $probe['before'] )
								: ( 'yoast.snippet.update' === $action
									? ( ! is_array( $probe['before']['fields'] ?? null ) || ! is_int( $probe['before']['post_id'] ?? null ) ||
										! is_array( $probe['_rollback'] ?? null ) || 'yoast.snippet.restore' !== ( $probe['_rollback']['action'] ?? null ) )
									: ( 0 === strpos( $action, 'acf.schema.' ) ? false : ( 'acf.update' === $action ? false : ( 'yoast.update' === $action ? false : ( 'yoast.templates.update' === $action ? false : ( 'plugin.settings.update' === $action ? false : ( ! $native_restore_candidate && ! in_array( $action, array( 'elementor.patch_element', 'elementor.replace_document', 'elementor.form_upsert', 'woocommerce.product.update', 'woocommerce.product.create', 'woocommerce.product.delete', 'media.update', 'media.assign', 'media.import', 'media.rename', 'media.regenerate', 'gutenberg.patch', 'gutenberg.replace', 'site_editor.template.update', 'site_editor.global_styles.update', 'core.update', 'settings.update', 'shop.order_update', 'shop.coupon' ), true ) &&
										( ! isset( $probe['before']['css'], $probe['before']['stylesheet'] ) ||
										! is_string( $probe['before']['css'] ) || ! is_string( $probe['before']['stylesheet'] ) ) ) ) ) ) ) ) ) ) ) ) ) ) ||
							! hash_equals( $operation['expected_fingerprint'], (string) ( $probe['_current_fingerprint'] ?? '' ) ) || ! $this->management_health() ) {
							throw new RuntimeException( 'Management preflight failed.' );
						}
						if ( 'core.update' === $action ) {
							$restore_action = null;
							$restore_payload = array();
						} elseif ( in_array( $action, array( 'gutenberg.patch', 'gutenberg.replace' ), true ) ) {
							$restore_action  = $probe['_rollback']['action'];
							$restore_payload = $probe['_rollback']['payload'];
						} elseif ( in_array( $action, array( 'site_editor.template.update', 'site_editor.global_styles.update' ), true ) || $native_restore_candidate ) {
							$restore_action  = $probe['_rollback']['action'];
							$restore_payload = $probe['_rollback']['payload'];
						} elseif ( in_array( $action, array( 'menu.delete', 'menu.item_upsert', 'menu.item_delete', 'widget.update', 'widget.instance', 'term.delete', 'post.revisions_prune' ), true ) ) {
							$restore_action  = $probe['_rollback']['action'];
							$restore_payload = $probe['_rollback']['payload'];
						} elseif ( 'media.update' === $action ) {
							$restore_action  = 'media.update';
							$restore_payload = array(
								'id'          => $probe['before']['id'],
								'title'       => $probe['before']['title'],
								'alt'         => $probe['before']['alt'],
								'caption'     => $probe['before']['caption'],
								'description' => $probe['before']['description'],
								'parent'      => $probe['before']['parent'],
								'expected_restored_fingerprint' => Fingerprint::make( $probe['before'] ),
							);
						} elseif ( 'media.assign' === $action ) {
							$restore_action  = 'media.assign';
							$target_type     = $operation['payload']['target_type'];
							$restore_payload = array(
								'id'          => 'product_gallery' === $target_type ? 0 : $probe['before'],
								'target_type' => $target_type,
								'expected_restored_fingerprint' => Fingerprint::make( 'featured_image' === $target_type ? array( 'attachment_id' => $probe['before'] ) : ( in_array( $target_type, array( 'custom_logo', 'site_icon' ), true ) ? array( 'value' => $probe['before'] ) : $probe['before'] ) ),
							);
							if ( in_array( $target_type, array( 'featured_image', 'product_gallery' ), true ) ) {
								$restore_payload['target_id'] = (int) $operation['payload']['target_id'];
							}
							if ( 'product_gallery' === $target_type ) {
								$restore_payload['gallery_image_ids'] = $probe['before'];
							}
						} elseif ( 'woocommerce.product.create' === $action ) {
							// The created identity does not exist before the write:
							// bind the future delete to the exact previewed create
							// with a placeholder ID. The operative record is the
							// real result's _rollback with the saved product ID.
							$restore_action  = 'woocommerce.product.delete';
							$restore_payload = array(
								'id'           => 0,
								'would_create' => $probe['would_create'],
								'expected_after_fingerprint' => Fingerprint::make( $probe['would_create'] ),
								'expected_restored_fingerprint' => $probe['_current_fingerprint'],
							);
						} elseif ( 'woocommerce.product.delete' === $action ) {
							$restore_action  = $probe['_rollback']['action'];
							$restore_payload = $probe['_rollback']['payload'];
						} elseif ( in_array( $action, array( 'media.import', 'media.rename', 'media.regenerate' ), true ) ) {
							// Media import binds its future trash to a
							// placeholder ID in the preview; the operative
							// record is the real result's _rollback with the
							// imported attachment ID. Rename and regenerate
							// bind their exact before-state restore package.
							$restore_action  = $probe['_rollback']['action'];
							$restore_payload = $probe['_rollback']['payload'];
						} elseif ( 'settings.update' === $action ) {
							$restore_action  = $probe['_rollback']['action'];
							$restore_payload = $probe['_rollback']['payload'];
						} elseif ( 'shop.order_update' === $action ) {
							$restore_action  = 'shop.order_update';
							$restore_payload = array( 'id' => $probe['before']['id'], 'status' => $probe['before']['status'], 'expected_fingerprint' => Fingerprint::make( $probe['after'] ) );
						} elseif ( 'shop.coupon' === $action ) {
							$restore_action  = 'shop.coupon';
							$restore_fields = $probe['before'];
							unset( $restore_fields['id'] );
							$restore_payload = array( 'operation' => 'update', 'id' => $probe['before']['id'], 'fields' => $restore_fields, 'expected_fingerprint' => Fingerprint::make( $probe['after'] ) );
						} elseif ( 'woocommerce.product.update' === $action ) {
							$restore_action  = $probe['_rollback']['action'];
							$restore_payload = $probe['_rollback']['payload'];
						} elseif ( in_array( $action, array( 'elementor.patch_element', 'elementor.replace_document', 'elementor.form_upsert' ), true ) ) {
							$restore_action  = $probe['_rollback']['action'];
							$restore_payload = $probe['_rollback']['payload'];
						} elseif ( 'acf.schema.create_field_group' === $action || 'acf.schema.delete_field_group' === $action ) {
							$restore_action  = $probe['_rollback']['action'];
							$restore_payload = $probe['_rollback']['payload'];
						} elseif ( 'acf.update' === $action ) {
							$restore_action  = $probe['_rollback']['action'];
							$restore_payload = $probe['_rollback']['payload'];
						} elseif ( 'yoast.update' === $action ) {
							$restore_action  = $probe['_rollback']['action'];
							$restore_payload = $probe['_rollback']['payload'];
						} elseif ( 'yoast.templates.update' === $action ) {
							$restore_action  = $probe['_rollback']['action'];
							$restore_payload = $probe['_rollback']['payload'];
						} elseif ( 'yoast.features.update' === $action ) {
							$restore_action  = $probe['_rollback']['action'];
							$restore_payload = $probe['_rollback']['payload'];
						} elseif ( 'woocommerce.settings.update' === $action ) {
							$restore_action  = $probe['_rollback']['action'];
							$restore_payload = $probe['_rollback']['payload'];
						} elseif ( 'optimizer.settings.update' === $action ) {
							$restore_action  = $probe['_rollback']['action'];
							$restore_payload = $probe['_rollback']['payload'];
						} elseif ( 'gtranslate.settings.update' === $action ) {
							$restore_action  = $probe['_rollback']['action'];
							$restore_payload = $probe['_rollback']['payload'];
						} elseif ( 'yoast.site_representation.update' === $action ) {
							$restore_action  = 'yoast.site_representation.restore';
							$restore_payload = array(
								'fields' => $probe['before'],
								'expected_after_fingerprint' => Fingerprint::make( $probe['after'] ),
							);
						} elseif ( 'site.identity.update' === $action ) {
							$restore_action                                = 'site.identity.restore';
							$restore_payload                               = array();
							$restore_payload['fields']                     = $probe['before'];
							$restore_payload['expected_after_fingerprint'] = Fingerprint::make( $probe['after'] );
						} elseif ( 'yoast.snippet.update' === $action || 'plugin.settings.update' === $action ) {
							$restore_action  = $probe['_rollback']['action'];
							$restore_payload = $probe['_rollback']['payload'];
						} else {
							$restore_action  = 'custom_css.update';
							$restore_payload = array(
								'css'        => $probe['before']['css'],
								'stylesheet' => $probe['before']['stylesheet'],
							);
						}
						if ( null !== $restore_action ) {
						$this->snapshots->put(
							'pre-' . $context['request_id'],
							array(
								'action'  => $restore_action,
								'payload' => $restore_payload,
							),
							array(
								'source_action' => $action,
								'preflight'     => true,
							)
							);
						}
					}
				}
				$execution_started = true;

				$result              = $this->execute_with_state_guards(
					$action,
					$operation['payload'],
					$context,
					$operation['expected_fingerprint'],
					$operation['expected_state_token']
				);
				$recovery_supported  = isset( $result['_rollback'] ) && is_array( $result['_rollback'] );
				$current_fingerprint = isset( $result['_current_fingerprint'] ) && is_string( $result['_current_fingerprint'] ) &&
					preg_match( '/^[a-f0-9]{64}\\z/', $result['_current_fingerprint'] )
					? $result['_current_fingerprint'] : null;
				$readback_verified   = true === ( $result['readback_verified'] ?? false );
				if ( $protected_write && ( 'menu.update' === $action || in_array( $action, self::NATIVE_EXACT_STATE_ACTIONS, true ) ) ) {
					$recorded_restore = array(
						'action'  => $restore_action,
						'payload' => $restore_payload,
					);
					// Compensate only with the durable original, not a provider-supplied replacement.
					array_unshift( $rollbacks, $recorded_restore );
					$recovery_supported = $recovery_supported && hash_equals( Fingerprint::make( $recorded_restore ), Fingerprint::make( $result['_rollback'] ) );
					$after_hash         = $this->native_restore_fingerprint( $action, $restore_payload, false );
					$observed           = $this->registry->execute(
						$action,
						$operation['payload'],
						array_merge(
							$context,
							array(
								'dry_run'                  => true,
								'confirm'                  => false,
								'management_native_readback' => true,
							)
						)
					);
					$readback_verified  = $readback_verified && null !== $after_hash && is_string( $observed['_current_fingerprint'] ?? null ) &&
						hash_equals( $after_hash, $observed['_current_fingerprint'] );
				} elseif ( $recovery_supported ) {
					array_unshift( $rollbacks, $result['_rollback'] );
				}
				if ( '' !== $audit_key ) {
					$event['before'] = $event['before'] ?? $current_fingerprint;
					$event['after']  = array_key_exists( 'after', $result ) ? Fingerprint::make( $result['after'] ) : null;
					if ( $protected_write && ( ! $recovery_supported || ! $readback_verified || ! $this->management_health() ) ) {
						$event['recovery'] = 'pending';
						throw new RuntimeException( 'Post-write health check failed.' );
					}
					$event['result'] = empty( $context['dry_run'] ) ? 'completed' : 'preview';
					if ( ! update_option( $audit_key, $event, false ) ) {
						throw new RuntimeException( 'Audit write failed.' );
					}
					$this->verify_batch_audit( $audit_key, $event );
				}
				unset( $result['_rollback'], $result['_current_fingerprint'] );
				if ( ! empty( $context['management_execution'] ) ) {
					$results[] = array(
						'action'               => $action,
						'mutation'             => ! empty( $descriptor['mutation'] ),
						'expected_fingerprint' => $current_fingerprint,
						'recovery_supported'   => $recovery_supported,
						'readback_verified'    => $readback_verified,
						'result'               => $result,
					);
				} else {
					$results[] = array(
						'action' => $action,
						'result' => $result,
					);
				}
			}
		} catch ( Throwable $error ) {
			$compensation = array();
			if ( empty( $context['dry_run'] ) ) {
				foreach ( $rollbacks as $rollback ) {
					try {
						$restored = $this->registry->execute(
							(string) $rollback['action'],
							(array) $rollback['payload'],
							array_merge(
								$context,
								array(
									'rollback_mode' => true,
									'dry_run'       => false,
								)
							)
						);
						if ( ! empty( $context['management_execution'] ) && in_array( $rollback['action'], self::NATIVE_RESTORE_CANDIDATES, true ) &&
							( true !== ( $restored['restored'] ?? false ) || ! $this->verify_management_restore_readback( $rollback, $context ) ) ) {
							throw new RuntimeException( 'WordPress native management recovery readback failed.' );
						}
						$compensation[] = array(
							'ok'     => true,
							'action' => $rollback['action'],
							'result' => $restored,
						);
					} catch ( Throwable $rollback_error ) {
						$compensation[] = array(
							'ok'     => false,
							'action' => $rollback['action'] ?? null,
							'error'  => $this->safe_execution_error( $rollback_error ),
						);
					}
				}
			}
			if ( ! empty( $audit_key ) && ! empty( $audit_created ) ) {
				$event['result'] = $execution_started ? 'unknown' : 'blocked_before_execution';
				if ( in_array( $action, self::NATIVE_RESTORE_CANDIDATES, true ) && $execution_started ) {
					$event['recovery'] = 1 === count( $compensation ) && true === ( $compensation[0]['ok'] ?? null ) &&
						( $compensation[0]['action'] ?? null ) === ( Policy::management_restore_action( $action ) ?? $action ) && $this->management_health() ? 'restored' : 'unknown';
					if ( 'menu.update' === $action && ! $compensation && isset( $restore_action, $restore_payload ) &&
						'WordPress menu rename failed; original term state independently verified.' === $error->getMessage() ) {
						$event['recovery'] = $this->verify_management_restore_readback(
							array(
								'action'  => $restore_action,
								'payload' => $restore_payload,
							),
							$context
						) && $this->management_health() ? 'restored' : 'unknown';
					}
				}
				if ( 'plugin.settings.update' === $action ) {
					$event['recovery'] = 'unknown';
					if ( isset( $restore_action, $restore_payload ) &&
					'Plugin settings update failed; the original settings were restored and independently verified.' === $error->getMessage() ) {
						$event['recovery'] = $this->verify_management_restore_readback(
							array(
								'action'  => $restore_action,
								'payload' => $restore_payload,
							),
							$context
						) && $this->management_health() ? 'restored' : 'unknown';
					}
				}
				if ( 'yoast.features.update' === $action ) {
					$event['recovery'] = 'unknown';
					if ( isset( $restore_action, $restore_payload ) &&
						'Yoast feature update failed; original options restored and independently verified.' === $error->getMessage() ) {
						$event['recovery'] = $this->verify_management_restore_readback(
							array(
								'action'  => $restore_action,
								'payload' => $restore_payload,
							),
							$context
						) && $this->management_health() ? 'restored' : 'unknown';
					}
				}
				if ( 'yoast.templates.update' === $action ) {
					$event['recovery'] = 'unknown';
					if ( isset( $restore_action, $restore_payload ) &&
						'Yoast template update failed; original options restored and independently verified.' === $error->getMessage() ) {
						$event['recovery'] = $this->verify_management_restore_readback(
							array(
								'action'  => $restore_action,
								'payload' => $restore_payload,
							),
							$context
						) && $this->management_health() ? 'restored' : 'unknown';
					}
				}
				if ( 'acf.schema.create_field_group' === $action ) {
					$event['recovery'] = 'unknown';
					if ( isset( $restore_action, $restore_payload ) &&
						'ACF field-group create failed; original absence restored and independently verified.' === $error->getMessage() ) {
						$event['recovery'] = $this->verify_management_restore_readback(
							array(
								'action'  => $restore_action,
								'payload' => $restore_payload,
							),
							$context
						) && $this->management_health() ? 'restored' : 'unknown';
					}
				}
				if ( 'acf.schema.delete_field_group' === $action ) {
					$event['recovery'] = 'unknown';
					if ( isset( $restore_action, $restore_payload ) &&
						'ACF field-group delete failed; original schema restored and independently verified.' === $error->getMessage() ) {
						$event['recovery'] = $this->verify_management_restore_readback(
							array(
								'action'  => $restore_action,
								'payload' => $restore_payload,
							),
							$context
						) && $this->management_health() ? 'restored' : 'unknown';
					}
				}
				if ( 'acf.update' === $action ) {
					$event['recovery'] = 'unknown';
					if ( isset( $restore_action, $restore_payload ) &&
						'ACF update failed; original fields restored and independently verified.' === $error->getMessage() ) {
						$event['recovery'] = $this->verify_management_restore_readback(
							array(
								'action'  => $restore_action,
								'payload' => $restore_payload,
							),
							$context
						) && $this->management_health() ? 'restored' : 'unknown';
					}
				}
				if ( in_array( $action, array( 'gutenberg.patch', 'gutenberg.replace' ), true ) ) {
					$event['recovery'] = 'unknown';
					if ( isset( $restore_action, $restore_payload ) &&
						'Gutenberg update failed; original block content was restored and independently verified.' === $error->getMessage() ) {
						$event['recovery'] = $this->verify_management_restore_readback(
							array(
								'action'  => $restore_action,
								'payload' => $restore_payload,
							),
							$context
						) && $this->management_health() ? 'restored' : 'unknown';
					}
				}
				if ( 'site_editor.template.update' === $action ) {
					$event['recovery'] = 'unknown';
					if ( isset( $restore_action, $restore_payload ) &&
						'Site Editor template update failed; original content was restored and independently verified.' === $error->getMessage() ) {
						$event['recovery'] = $this->verify_management_restore_readback(
							array(
								'action'  => $restore_action,
								'payload' => $restore_payload,
							),
							$context
						) && $this->management_health() ? 'restored' : 'unknown';
					}
				}
				if ( 'site_editor.global_styles.update' === $action ) {
					$event['recovery'] = 'unknown';
					if ( isset( $restore_action, $restore_payload ) &&
						'Global styles update failed; original settings and styles were restored and independently verified.' === $error->getMessage() ) {
						$event['recovery'] = $this->verify_management_restore_readback(
							array(
								'action'  => $restore_action,
								'payload' => $restore_payload,
							),
							$context
						) && $this->management_health() ? 'restored' : 'unknown';
					}
				}
				if ( 'media.update' === $action || 'media.assign' === $action ) {
					$event['recovery'] = 'unknown';
					if ( isset( $restore_action, $restore_payload ) && in_array(
						$error->getMessage(),
						array(
							'Media update failed; original attachment metadata was restored and independently verified.',
							'Media assignment failed; original assignment was restored and independently verified.',
						),
						true
					) ) {
						$event['recovery'] = $this->verify_management_restore_readback(
							array(
								'action'  => $restore_action,
								'payload' => $restore_payload,
							),
							$context
						) && $this->management_health() ? 'restored' : 'unknown';
					}
				}
				if ( 'media.rename' === $action ) {
					$event['recovery'] = 'unknown';
					if ( isset( $restore_action, $restore_payload ) &&
						'Media rename failed; original file name restored and independently verified.' === $error->getMessage() ) {
						$event['recovery'] = $this->verify_management_restore_readback(
							array(
								'action'  => $restore_action,
								'payload' => $restore_payload,
							),
							$context
						) && $this->management_health() ? 'restored' : 'unknown';
					}
				}
				if ( 'media.regenerate' === $action ) {
					$event['recovery'] = 'unknown';
					if ( isset( $restore_action, $restore_payload ) &&
						'Media regenerate failed; original attachment metadata was restored and independently verified.' === $error->getMessage() ) {
						$event['recovery'] = $this->verify_management_restore_readback(
							array(
								'action'  => $restore_action,
								'payload' => $restore_payload,
							),
							$context
						) && $this->management_health() ? 'restored' : 'unknown';
					}
				}
				if ( 'woocommerce.product.update' === $action ) {
					$event['recovery'] = 'unknown';
					if ( isset( $restore_action, $restore_payload ) &&
						'WooCommerce product update failed; original product state was restored and independently verified.' === $error->getMessage() ) {
						$event['recovery'] = $this->verify_management_restore_readback(
							array(
								'action'  => $restore_action,
								'payload' => $restore_payload,
							),
							$context
						) && $this->management_health() ? 'restored' : 'unknown';
					}
				}
				if ( 'woocommerce.product.create' === $action ) {
					$event['recovery'] = 'unknown';
					if ( isset( $restore_action, $restore_payload ) &&
						'WooCommerce product create failed; original absence restored and independently verified.' === $error->getMessage() ) {
						$event['recovery'] = $this->verify_management_restore_readback(
							array(
								'action'  => $restore_action,
								'payload' => $restore_payload,
							),
							$context
						) && $this->management_health() ? 'restored' : 'unknown';
					}
				}
				if ( 'woocommerce.product.delete' === $action ) {
					$event['recovery'] = 'unknown';
					if ( isset( $restore_action, $restore_payload ) &&
						'WooCommerce product delete failed; original product state was restored and independently verified.' === $error->getMessage() ) {
						$event['recovery'] = $this->verify_management_restore_readback(
							array(
								'action'  => $restore_action,
								'payload' => $restore_payload,
							),
							$context
						) && $this->management_health() ? 'restored' : 'unknown';
					}
				}
				if ( in_array( $action, array( 'elementor.patch_element', 'elementor.replace_document', 'elementor.form_upsert' ), true ) ) {
					$event['recovery'] = isset( $restore_action, $restore_payload ) &&
						$this->verify_management_restore_readback(
							array(
								'action'  => $restore_action,
								'payload' => $restore_payload,
							),
							$context
						) && $this->management_health() ? 'restored' : 'unknown';
				}
				if ( 'yoast.update' === $action ) {
					$event['recovery'] = 'unknown';
					if ( isset( $restore_action, $restore_payload ) &&
						'Yoast post update failed; original metadata restored and independently verified.' === $error->getMessage() ) {
						$event['recovery'] = $this->verify_management_restore_readback(
							array(
								'action'  => $restore_action,
								'payload' => $restore_payload,
							),
							$context
						) && $this->management_health() ? 'restored' : 'unknown';
					}
				}
				if ( 'pending' === $event['recovery'] ) {
					// A rollback handler's self-reported success is not independent proof.
					$event['recovery'] = 1 === count( $compensation ) && ! empty( $compensation[0]['ok'] ) &&
						$this->verify_management_restore_readback( $rollbacks[0] ?? array(), $context ) &&
						$this->management_health() ? 'restored' : 'unknown';
				}
				// WordPress returns false from update_option() when the stored
				// value is unchanged; a failure event that did not change is a
				// valid outcome, not a persistence failure. The independent
				// read-back comparison below is the only persistence proof.
				update_option( $audit_key, $event, false );
				$this->verify_batch_audit( $audit_key, $event );
			}
			$failure = $this->batch_failure( count( $results ), $error, $compensation );
			throw $failure;
		}
		$output = array( 'operations' => $results );
		if ( $rollbacks ) {
			$output['_rollback'] = array(
				'action'  => 'connector.batch',
				'payload' => array(
					'operations' => array_map(
						static function ( array $rollback ): array {
							return array(
								'action'  => $rollback['action'],
								'payload' => $rollback['payload'],
							);
						},
						$rollbacks
					),
				),
			);
		}
		return $output;
	}

	/**
	 * Validate the complete, bounded WordPress site identity before-image.
	 *
	 * @param array $snapshot Candidate identity fields.
	 * @return bool Whether every expected field is present as text.
	 */
	private function valid_management_identity_snapshot( array $snapshot ): bool {
		$keys = array( 'blogname', 'blogdescription', 'timezone_string', 'WPLANG' );
		return count( $snapshot ) === count( $keys ) &&
			! array_diff( array_keys( $snapshot ), $keys ) &&
			! array_diff( $keys, array_keys( $snapshot ) ) &&
			count( array_filter( $snapshot, 'is_string' ) ) === count( $keys );
	}

	/**
	 * Select only the action-specific native restore hash saved with the preflight.
	 *
	 * @param string $action Confirmed managed action.
	 * @param array  $payload Recorded native restore fields.
	 * @param bool   $restored Select the original rather than the projected after-state.
	 * @return string|null The verified hash shape, if present.
	 */
	private function native_restore_fingerprint( string $action, array $payload, bool $restored = true ): ?string {
		$fields = array(
			'menu.location_set'      => '_location_restore',
			'menu.update'            => '_menu_restore',
			'theme_mod.update'       => '_theme_mod_restore',
			'theme_mod.remove'       => '_theme_mod_restore',
			'comment.update'         => '_comment_restore',
			'filesystem.create_text' => '_file_restore',
			'filesystem.write_text'  => '_file_restore',
			'filesystem.delete_text' => '_file_restore',
			'role.create'            => '_role_restore',
			'role.update'            => '_role_restore',
			'role.delete'            => '_role_restore',
			'cron.schedule'          => '_cron_restore',
			'cron.delete'            => '_cron_restore',
		);
		if ( 'term.assign' === $action ) {
			$hash = $payload[ $restored ? '_expected_restored_assignment_fingerprint' : '_expected_assignment_fingerprint' ] ?? null;
		} else {
			$hash = $payload[ $fields[ $action ] ?? '' ][ $restored ? 'expected_restored_fingerprint' : 'expected_current_fingerprint' ] ?? null;
		}
		return is_string( $hash ) && 1 === preg_match( '/^[a-f0-9]{64}\\z/', $hash ) ? $hash : null;
	}

	/**
	 * Independently inspect the restored state rather than trusting the write receipt.
	 * Approved CSS, WooCommerce, plugin settings, optimizer, GTranslate and Yoast
	 * recovery paths are independently inspected against their saved state.
	 *
	 * @param array $rollback Recorded compensating operation.
	 * @param array $context  Authorized execution context.
	 * @return bool Whether an independent registry read matches the saved baseline.
	 */
	private function verify_management_restore_readback( array $rollback, array $context ): bool {
		if ( ! is_array( $rollback['payload'] ?? null ) ) {
			return false;
		}
		try {
			$expected     = $rollback['payload'];
			$read_context = array_merge(
				$context,
				array(
					'dry_run' => true,
					'confirm' => false,
				)
			);
			$action       = $rollback['action'] ?? null;
			if ( in_array( $action, self::NATIVE_RESTORE_CANDIDATES, true ) ) {
				$keys  = array(
					'term.assign'            => array( 'object_id', 'taxonomy', 'terms', 'append' ),
					'menu.location_set'      => array( 'location', 'menu_id' ),
					'menu.update'            => array( 'id', 'name' ),
					'theme_mod.update'       => array( 'name' ),
					'comment.update'         => array( 'id', 'content' ),
					'filesystem.create_text' => array( 'path' ),
					'filesystem.write_text'  => array( 'path' ),
					'filesystem.delete_text' => array( 'path' ),
					'role.create'            => array( 'role' ),
					'role.update'            => array( 'role' ),
					'role.delete'            => array( 'role' ),
					'cron.schedule'          => array( 'hook', 'args', 'timestamp' ),
					'cron.delete'            => array( 'hook', 'args', 'timestamp' ),
				);
				$probe = array_intersect_key( $expected, array_fill_keys( $keys[ $action ], true ) );
				if ( 'theme_mod.update' === $action ) {
					$probe['value'] = 0;
				}
				$hash     = $this->native_restore_fingerprint( $action, $expected );
				$observed = $this->registry->execute( $action, $probe, array_merge( $read_context, array( 'management_native_readback' => true ) ) );
				return null !== $hash && is_string( $observed['_current_fingerprint'] ?? null ) &&
					hash_equals( $hash, $observed['_current_fingerprint'] );
			}
			if ( 'elementor.replace_document' === ( $rollback['action'] ?? null ) &&
				is_int( $expected['id'] ?? null ) && is_array( $expected['data'] ?? null ) &&
				is_array( $expected['page_settings'] ?? null ) &&
				( ! array_key_exists( 'edit_mode', $expected ) || is_string( $expected['edit_mode'] ) ) &&
				( ! array_key_exists( 'template_type', $expected ) || is_string( $expected['template_type'] ) ) &&
				( ! array_key_exists( 'conditions', $expected ) || is_array( $expected['conditions'] ) ) ) {
				$observed = $this->registry->execute( 'elementor.inspect', array( 'id' => $expected['id'] ), $read_context );
				$document = $observed['document'] ?? null;
				if ( ! is_array( $document ) || ( $document['post_id'] ?? null ) !== $expected['id'] ||
					! is_string( $observed['fingerprint'] ?? null ) || ! preg_match( '/^[a-f0-9]{64}\\z/', $observed['fingerprint'] ) ) {
					return false;
				}
				foreach ( array( 'data', 'page_settings', 'edit_mode', 'template_type', 'conditions' ) as $field ) {
					if ( ! array_key_exists( $field, $expected ) ) {
						continue;
					}
					if ( ! array_key_exists( $field, $document ) ||
						! hash_equals( Fingerprint::make( $expected[ $field ] ), Fingerprint::make( $document[ $field ] ) ) ) {
						return false;
					}
				}
				return true;
			}
			if ( 'gutenberg.replace' === ( $rollback['action'] ?? null ) &&
				is_int( $expected['id'] ?? null ) && is_string( $expected['content'] ?? null ) &&
				is_string( $expected['expected_restored_fingerprint'] ?? null ) ) {
				$observed = $this->registry->execute( 'gutenberg.inspect', array( 'id' => $expected['id'] ), $read_context );
				return ( $observed['post_id'] ?? null ) === $expected['id'] &&
					is_string( $observed['fingerprint'] ?? null ) &&
					hash_equals( $expected['expected_restored_fingerprint'], $observed['fingerprint'] );
			}
			if ( 'site_editor.template.restore' === ( $rollback['action'] ?? null ) &&
				is_string( $expected['kind'] ?? null ) && is_string( $expected['id'] ?? null ) &&
				is_string( $expected['content'] ?? null ) && is_string( $expected['expected_restored_content_sha256'] ?? null ) ) {
				$observed = $this->registry->execute(
					'site_editor.template.inspect',
					array(
						'kind' => $expected['kind'],
						'id'   => $expected['id'],
					),
					$read_context
				);
				return ( $observed['id'] ?? null ) === $expected['id'] &&
					( $observed['theme'] ?? null ) === get_stylesheet() &&
					is_string( $observed['content'] ?? null ) &&
					hash_equals( $expected['expected_restored_content_sha256'], hash( 'sha256', $observed['content'] ) ) &&
					hash_equals( $expected['expected_restored_content_sha256'], hash( 'sha256', $expected['content'] ) );
			}
			if ( 'site_editor.global_styles.restore' === ( $rollback['action'] ?? null ) &&
				is_string( $expected['expected_restored_fingerprint'] ?? null ) ) {
				// The restore record fingerprints the user post package, not
				// the merged theme view the inspect action returns; probe the
				// restore handler in dry-run mode for the comparable state.
				$observed = $this->registry->execute(
					'site_editor.global_styles.restore',
					$expected,
					array_merge( $read_context, array( 'rollback_mode' => true ) )
				);
				return is_string( $observed['_current_fingerprint'] ?? null ) &&
					hash_equals( $expected['expected_restored_fingerprint'], $observed['_current_fingerprint'] );
			}
			if ( in_array( $rollback['action'] ?? null, array( 'media.update', 'media.rename', 'media.regenerate' ), true ) &&
				is_int( $expected['id'] ?? null ) && is_string( $expected['expected_restored_fingerprint'] ?? null ) ) {
				$observed = $this->registry->execute( 'media.get', array( 'id' => $expected['id'] ), $read_context );
				$media    = $observed['media'] ?? null;
				return is_array( $media ) && ( $media['id'] ?? null ) === $expected['id'] &&
					is_string( $observed['fingerprint'] ?? null ) &&
					hash_equals( $expected['expected_restored_fingerprint'], $observed['fingerprint'] );
			}
			if ( 'post.trash' === ( $rollback['action'] ?? null ) &&
				is_int( $expected['id'] ?? null ) && 0 < $expected['id'] ) {
				$observed = $this->registry->execute( 'post.get', array( 'id' => $expected['id'] ), $read_context );
				$post     = $observed['post'] ?? null;
				return is_array( $post ) && ( $post['id'] ?? null ) === $expected['id'] &&
					'trash' === ( $post['status'] ?? null ) &&
					is_string( $observed['fingerprint'] ?? null ) &&
					1 === preg_match( '/^[a-f0-9]{64}\\\\z/', $observed['fingerprint'] );
			}
			if ( 'media.assign' === ( $rollback['action'] ?? null ) && is_string( $expected['target_type'] ?? null ) ) {
				$target_type = $expected['target_type'];
				if ( 'featured_image' === $target_type && is_int( $expected['target_id'] ?? null ) && is_int( $expected['id'] ?? null ) ) {
					$observed = $this->registry->execute( 'post.get', array( 'id' => $expected['target_id'] ), $read_context );
					$post     = $observed['post'] ?? null;
					return is_array( $post ) && ( $post['featured_media'] ?? null ) === $expected['id'] &&
						is_string( $expected['expected_restored_fingerprint'] ?? null ) &&
						hash_equals( $expected['expected_restored_fingerprint'], Fingerprint::make( array( 'attachment_id' => (int) $post['featured_media'] ) ) ) &&
						is_string( $observed['fingerprint'] ?? null ) && preg_match( '/^[a-f0-9]{64}\\z/', $observed['fingerprint'] );
				}
				if ( 'product_gallery' === $target_type && is_int( $expected['target_id'] ?? null ) && is_array( $expected['gallery_image_ids'] ?? null ) ) {
					$observed = $this->registry->execute( 'woocommerce.product.get', array( 'id' => $expected['target_id'] ), $read_context );
					$product  = $observed['product'] ?? null;
					return is_array( $product ) && ( $product['id'] ?? null ) === $expected['target_id'] &&
						array_map( 'intval', $product['gallery_image_ids'] ?? array() ) === $expected['gallery_image_ids'] &&
						is_string( $expected['expected_restored_fingerprint'] ?? null ) &&
						hash_equals( $expected['expected_restored_fingerprint'], Fingerprint::make( $product['gallery_image_ids'] ?? array() ) ) &&
						is_string( $observed['fingerprint'] ?? null ) && preg_match( '/^[a-f0-9]{64}\\z/', $observed['fingerprint'] );
				}
				if ( 'custom_logo' === $target_type && is_int( $expected['id'] ?? null ) ) {
					$observed = $this->registry->execute( 'theme_mod.get', array( 'name' => 'custom_logo' ), $read_context );
					return (int) ( $observed['value'] ?? 0 ) === $expected['id'] &&
						is_string( $expected['expected_restored_fingerprint'] ?? null ) &&
						hash_equals( $expected['expected_restored_fingerprint'], Fingerprint::make( array( 'value' => (int) ( $observed['value'] ?? 0 ) ) ) );
				}
				if ( 'site_icon' === $target_type && is_int( $expected['id'] ?? null ) ) {
					$observed = $this->registry->execute( 'option.get', array( 'name' => 'site_icon' ), $read_context );
					return (int) ( $observed['value'] ?? 0 ) === $expected['id'] &&
						is_string( $expected['expected_restored_fingerprint'] ?? null ) &&
						hash_equals( $expected['expected_restored_fingerprint'], Fingerprint::make( array( 'value' => (int) ( $observed['value'] ?? 0 ) ) ) );
				}
			}
			if ( 'woocommerce.product.update' === ( $rollback['action'] ?? null ) &&
				is_int( $expected['id'] ?? null ) && is_string( $expected['type'] ?? null ) &&
				is_bool( $expected['manage_stock'] ?? null ) &&
				( ! array_key_exists( 'stock_quantity', $expected ) || is_int( $expected['stock_quantity'] ) || ( is_float( $expected['stock_quantity'] ) && is_finite( $expected['stock_quantity'] ) ) || null === $expected['stock_quantity'] ) &&
				is_string( $expected['stock_status'] ?? null ) && is_string( $expected['backorders'] ?? null ) ) {
				$observed = $this->registry->execute( 'woocommerce.product.get', array( 'id' => $expected['id'] ), $read_context );
				$product  = $observed['product'] ?? null;
				return is_array( $product ) && ( $product['id'] ?? null ) === $expected['id'] &&
					is_string( $observed['fingerprint'] ?? null ) &&
					hash_equals( Fingerprint::make( $expected ), $observed['fingerprint'] ) &&
					hash_equals( Fingerprint::make( $expected ), Fingerprint::make( $product ) );
			}
			if ( 'woocommerce.product.delete' === ( $rollback['action'] ?? null ) &&
				is_string( $expected['expected_restored_fingerprint'] ?? null ) ) {
				if ( 0 === ( $expected['id'] ?? null ) && is_array( $expected['would_create'] ?? null ) ) {
					$candidates = $this->management_product_candidates( $expected['would_create'], $read_context );
					if ( null === $candidates ) {
						return false;
					}
					$target = $expected['would_create'];
					unset( $target['id'] );
					$target_fingerprint = Fingerprint::make( $target );
					foreach ( $candidates as $candidate ) {
						unset( $candidate['id'] );
						if ( hash_equals( $target_fingerprint, Fingerprint::make( $candidate ) ) ) {
							return false;
						}
					}
					return true;
				}
				if ( is_int( $expected['id'] ?? null ) && 0 < $expected['id'] ) {
					try {
						$this->registry->execute( 'woocommerce.product.get', array( 'id' => $expected['id'] ), $read_context );
						return false;
					} catch ( \Throwable $missing ) {
						return hash_equals(
							$expected['expected_restored_fingerprint'],
							Fingerprint::make(
								array(
									'id'      => $expected['id'],
									'current' => null,
								)
							)
						);
					}
				}
				return false;
			}
			if ( 'woocommerce.product.create' === ( $rollback['action'] ?? null ) &&
				is_int( $expected['restored_from_id'] ?? null ) &&
				is_string( $expected['expected_restored_fingerprint'] ?? null ) ) {
				$candidates = $this->management_product_candidates( $expected, $read_context );
				if ( null === $candidates ) {
					return false;
				}
				$matches = 0;
				foreach ( $candidates as $candidate ) {
					if ( ( $candidate['id'] ?? null ) === $expected['restored_from_id'] ) {
						continue;
					}
					$snapshot = $candidate;
					unset( $snapshot['id'] );
					if ( hash_equals( $expected['expected_restored_fingerprint'], Fingerprint::make( $snapshot ) ) ) {
						++$matches;
					}
				}
				return 1 === $matches;
			}
			if ( 'woocommerce.settings.restore' === ( $rollback['action'] ?? null ) &&
				is_string( $expected['group'] ?? null ) && is_string( $expected['id'] ?? null ) &&
				array_key_exists( 'value', $expected ) ) {
				$observed = $this->registry->execute(
					'woocommerce.settings.value.inspect',
					array(
						'group' => $expected['group'],
						'id'    => $expected['id'],
					),
					$read_context
				);
				return ( $observed['group'] ?? null ) === $expected['group'] &&
					( $observed['id'] ?? null ) === $expected['id'] &&
					( $observed['value'] ?? null ) === $expected['value'] &&
					is_string( $observed['fingerprint'] ?? null ) &&
					preg_match( '/^[a-f0-9]{64}\\z/', $observed['fingerprint'] );
			}
			if ( 'acf.schema.delete_field_group' === ( $rollback['action'] ?? null ) &&
				is_string( $expected['group_key'] ?? null ) && is_array( $expected['expected_schema'] ?? null ) &&
				is_string( $expected['expected_restored_fingerprint'] ?? null ) ) {
				$observed = $this->registry->execute(
					'acf.schema.create_field_group',
					array(
						'group'  => $expected['expected_schema']['group'] ?? array(),
						'fields' => $expected['expected_schema']['fields'] ?? array(),
					),
					$read_context
				);
				return true === ( $observed['would_create'] ?? false ) && is_string( $observed['_current_fingerprint'] ?? null ) &&
					hash_equals( $expected['expected_restored_fingerprint'], $observed['_current_fingerprint'] );
			}
			if ( 'acf.schema.create_field_group' === ( $rollback['action'] ?? null ) &&
				is_array( $expected['group'] ?? null ) && is_array( $expected['fields'] ?? null ) &&
				is_string( $expected['expected_restored_fingerprint'] ?? null ) ) {
				$observed = $this->registry->execute(
					'acf.schema.delete_field_group',
					array(
						'group_key'       => $expected['group']['key'] ?? '',
						'expected_schema' => array(
							'group'  => $expected['group'],
							'fields' => $expected['fields'],
						),
					),
					$read_context
				);
				return is_array( $observed['before'] ?? null ) && is_string( $observed['_current_fingerprint'] ?? null ) &&
					hash_equals( $expected['expected_restored_fingerprint'], $observed['_current_fingerprint'] );
			}
			if ( 'acf.update' === ( $rollback['action'] ?? null ) &&
				( is_int( $expected['target'] ?? null ) || ( is_string( $expected['target'] ?? null ) && '' !== trim( $expected['target'] ) ) ) &&
				is_array( $expected['fields'] ?? null ) && is_string( $expected['expected_restored_fingerprint'] ?? null ) ) {
				$observed = $this->registry->execute(
					'acf.get',
					array(
						'target' => $expected['target'],
						'fields' => array_keys( $expected['fields'] ),
					),
					$read_context
				);
				$fields   = $observed['fields'] ?? null;
				if ( ! is_array( $fields ) || ! is_string( $observed['fingerprint'] ?? null ) ||
					! hash_equals( $expected['expected_restored_fingerprint'], $observed['fingerprint'] ) ) {
					return false;
				}
				foreach ( $expected['fields'] as $key => $value ) {
					if ( ! array_key_exists( $key, $fields ) || $fields[ $key ] !== $value ) {
						return false;
					}
				}
				return true;
			}
			if ( 'yoast.update' === ( $rollback['action'] ?? null ) &&
				is_int( $expected['id'] ?? null ) && is_array( $expected['fields'] ?? null ) &&
				is_string( $expected['expected_restored_fingerprint'] ?? null ) ) {
				$observed = $this->registry->execute( 'yoast.inspect', array( 'id' => $expected['id'] ), $read_context );
				$fields   = $observed['fields'] ?? null;
				if ( ! is_array( $fields ) || ! is_string( $observed['fingerprint'] ?? null ) ||
					! hash_equals( $expected['expected_restored_fingerprint'], $observed['fingerprint'] ) ) {
					return false;
				}
				foreach ( $expected['fields'] as $key => $value ) {
					if ( ! array_key_exists( $key, $fields ) || $fields[ $key ] !== $value ) {
						return false;
					}
				}
				return true;
			}
			if ( 'yoast.templates.restore' === ( $rollback['action'] ?? null ) &&
				is_array( $expected['fields'] ?? null ) && is_string( $expected['expected_restored_fingerprint'] ?? null ) ) {
				$observed = $this->registry->execute( 'yoast.templates.inspect', array(), $read_context );
				$fields   = $observed['fields'] ?? null;
				if ( ! is_array( $fields ) || ! is_string( $observed['fingerprint'] ?? null ) ||
					! hash_equals( $expected['expected_restored_fingerprint'], $observed['fingerprint'] ) ) {
					return false;
				}
				foreach ( $expected['fields'] as $key => $value ) {
					if ( ! array_key_exists( $key, $fields ) || $fields[ $key ] !== $value ) {
						return false;
					}
				}
				return true;
			}
			if ( 'yoast.features.restore' === ( $rollback['action'] ?? null ) &&
				is_array( $expected['fields'] ?? null ) && is_string( $expected['expected_restored_fingerprint'] ?? null ) ) {
				$observed = $this->registry->execute( 'yoast.features.inspect', array(), $read_context );
				$fields   = $observed['fields'] ?? null;
				if ( ! is_array( $fields ) || ! is_string( $observed['fingerprint'] ?? null ) ||
					! hash_equals( $expected['expected_restored_fingerprint'], $observed['fingerprint'] ) ) {
					return false;
				}
				foreach ( $expected['fields'] as $key => $value ) {
					if ( ! array_key_exists( $key, $fields ) || $fields[ $key ] !== $value ) {
						return false;
					}
				}
				return true;
			}
			if ( 'plugin.settings.update' === ( $rollback['action'] ?? null ) &&
				is_string( $expected['plugin'] ?? null ) && in_array( $expected['plugin'], array( 'wp_rocket', 'imagify', 'really_simple_security', 'joinchat' ), true ) &&
				is_array( $expected['fields'] ?? null ) && is_string( $expected['expected_restored_fingerprint'] ?? null ) ) {
				$observed = $this->registry->execute( 'plugin.settings.inspect', array( 'plugin' => $expected['plugin'] ), $read_context );
				$settings = $observed['settings'] ?? null;
				if ( ! is_array( $settings ) || ! is_string( $observed['fingerprint'] ?? null ) ||
					! hash_equals( $expected['expected_restored_fingerprint'], $observed['fingerprint'] ) ) {
					return false;
				}
				foreach ( $expected['fields'] as $key => $value ) {
					if ( ! array_key_exists( $key, $settings ) || Policy::redact( array( $key => $value ) )[ $key ] !== $settings[ $key ] ) {
						return false;
					}
				}
				return true;
			}
			if ( 'optimizer.settings.restore' === ( $rollback['action'] ?? null ) && 'ewww' === ( $expected['provider'] ?? null ) &&
				is_string( $expected['field'] ?? null ) && is_bool( $expected['exists'] ?? null ) ) {
				$observed = $this->registry->execute( 'optimizer.settings.inspect', array( 'provider' => 'ewww' ), $read_context );
				$fields   = $observed['fields'] ?? null;
				if ( ! is_array( $fields ) || ! is_string( $observed['fingerprint'] ?? null ) ||
					! hash_equals( $expected['expected_after_fingerprint'], $observed['fingerprint'] ) ) {
					return false;
				}
				if ( $expected['exists'] && ( ! array_key_exists( $expected['field'], $fields ) || $fields[ $expected['field'] ] !== $expected['value'] ) ) {
					return false;
				}
				return true;
			}
			if ( 'gtranslate.settings.restore' === ( $rollback['action'] ?? null ) &&
				is_array( $expected['previous_fields'] ?? null ) && is_string( $expected['expected_after_fingerprint'] ?? null ) ) {
				$observed = $this->registry->execute( 'gtranslate.settings.inspect', array(), $read_context );
				$fields   = $observed['fields'] ?? null;
				if ( ! is_array( $fields ) ) {
					return false;
				}
				foreach ( $expected['previous_fields'] as $key => $entry ) {
					if ( ! is_array( $entry ) || ! is_bool( $entry['exists'] ?? null ) ||
						( $entry['exists'] && ( ! array_key_exists( 'value', $entry ) || ( $fields[ $key ] ?? null ) !== $entry['value'] ) ) ||
						( ! $entry['exists'] && array_key_exists( $key, $fields ) && null !== $fields[ $key ] ) ) {
						return false;
					}
				}
				return is_string( $observed['fingerprint'] ?? null ) && preg_match( '/^[a-f0-9]{64}\\z/', $observed['fingerprint'] );
			}
			if ( 'yoast.site_representation.restore' === ( $rollback['action'] ?? null ) &&
				is_array( $expected['fields'] ?? null ) && is_string( $expected['expected_after_fingerprint'] ?? null ) ) {
				$observed = $this->registry->execute( 'yoast.site_representation.inspect', array(), $read_context );
				$fields   = $observed['fields'] ?? null;
				if ( ! is_array( $fields ) || $fields !== $expected['fields'] ||
					! is_string( $observed['fingerprint'] ?? null ) ||
					! hash_equals( Fingerprint::make( $fields ), $observed['fingerprint'] ) ) {
					return false;
				}
				return true;
			}
			if ( 'custom_css.update' === ( $rollback['action'] ?? null ) &&
				is_string( $expected['stylesheet'] ?? null ) && is_string( $expected['css'] ?? null ) ) {
				$observed = $this->registry->execute( 'custom_css.inspect', array( 'stylesheet' => $expected['stylesheet'] ), $read_context );
				$snapshot = $observed['custom_css'] ?? null;
				return is_array( $snapshot ) && ( $snapshot['stylesheet'] ?? null ) === $expected['stylesheet'] &&
					( $snapshot['css'] ?? null ) === $expected['css'] && is_string( $observed['fingerprint'] ?? null ) &&
					hash_equals( Fingerprint::make( $snapshot ), $observed['fingerprint'] );
			}
			if ( 'yoast.snippet.restore' === ( $rollback['action'] ?? null ) && is_int( $expected['id'] ?? null ) &&
				is_array( $expected['fields'] ?? null ) && is_string( $expected['expected_after_fingerprint'] ?? null ) ) {
				$observed = $this->registry->execute( 'yoast.snippet.inspect', array( 'id' => $expected['id'] ), $read_context );
				$fields   = $observed['fields'] ?? null;
				if ( ! is_array( $fields ) || ( $observed['post_id'] ?? null ) !== $expected['id'] ||
					! is_string( $observed['fingerprint'] ?? null ) ||
					! hash_equals(
						Fingerprint::make(
							array(
								'post_id' => $expected['id'],
								'fields'  => $fields,
							)
						),
						$observed['fingerprint']
					) ) {
					return false;
				}
				foreach ( $expected['fields'] as $key => $value ) {
					if ( ! array_key_exists( $key, $fields ) || $fields[ $key ] !== $value ) {
						return false;
					}
				}
				return true;
			}
			return false;
		} catch ( Throwable $error ) {
			return false;
		}
	}

	/**
	 * Verify the exact persisted batch audit outcome before acknowledging it.
	 *
	 * @param string $key   Reserved audit option name.
	 * @param array  $event Expected payload-free audit record.
	 * @throws RuntimeException When persistence or readback cannot be verified.
	 */
	private function verify_batch_audit( string $key, array $event ): void {
		wp_cache_delete( $key, 'options' );
		$stored = get_option( $key, false );
		if ( ! is_array( $stored ) || $stored !== $event ) {
			throw new RuntimeException( 'Management batch audit readback failed; outcome remains uncertified.' );
		}
	}

	/**
	 * Construct a batch diagnostic with a separately encoded JSON suffix.
	 *
	 * @param int       $completed    Number of completed operations.
	 * @param Throwable $cause        Original failure.
	 * @param array     $compensation Compensation outcomes.
	 * @return RuntimeException Diagnostic retaining the original cause.
	 */
	private function batch_failure( int $completed, Throwable $cause, array $compensation ): RuntimeException {
		$message = 'Batch failed at operation ' . $completed . ': ' . esc_html( $this->safe_execution_error( $cause ) );
		if ( $compensation ) {
			// Redact structured keys before serialization. Escape markup within
			// JSON string values without encoding the JSON syntax as HTML.
			try {
				$encoded = wp_json_encode( Policy::redact( $compensation ), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT );
			} catch ( Throwable $encoding_error ) {
				// An encoding failure must not replace the original provider error.
				$encoded = false;
			}
			$message .= ' Compensation attempted: ' . ( false === $encoded ? '[unavailable]' : $encoded );
		}
		return new RuntimeException( $message, 0, $cause );
	}

	/**
	 * Process the rollback operation in the Runner component.
	 *
	 * @param array $payload Requested action payload.
	 * @param array $context Authorized execution context.
	 *
	 * @return array Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	public function rollback( array $payload, array $context ): array {
		$request_id = isset( $payload['request_id'] ) ? (string) $payload['request_id'] : '';
		if ( ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{7,99}\z/', $request_id ) ) {
			throw new RuntimeException( 'rollback requires a valid payload.request_id.' );
		}
		$record = $this->snapshots->getRecord( $request_id );
		if ( ! $record || empty( $record['rollback'] ) || ! is_array( $record['rollback'] ) ) {
			throw new RuntimeException( 'Rollback snapshot was not found.' );
		}
		$rollback = $record['rollback'];
		if ( ! empty( $context['management_rollback'] ) ) {
			// Restore only the recorded action named in the signed job.
			$source_action   = $context['management_rollback_action'] ?? 'site.identity.update';
			$restore_action  = is_string( $source_action ) ? ( Policy::MANAGEMENT_RESTORE_ACTIONS[ $source_action ] ?? null ) : null;
			$operations      = $rollback['payload']['operations'] ?? null;
			$recorded_action = $operations[0]['action'] ?? null;
			if ( ! preg_match( '/^management-exec-[a-f0-9]{32}\z/', $request_id ) ||
				null === $restore_action || array( $source_action ) !== ( $record['management_actions'] ?? null ) ||
				'connector.batch' !== ( $record['source_action'] ?? null ) ||
				'connector.batch' !== ( $rollback['action'] ?? null ) ||
				! is_array( $operations ) || 1 !== count( $operations ) ||
				$restore_action !== $recorded_action ||
				! is_array( $operations[0]['payload'] ?? null ) ||
				! empty( $context['dry_run'] ) || empty( $context['confirm'] ) ||
				( $record['created_at'] ?? 0 ) < time() - DAY_IN_SECONDS ) {
				throw new RuntimeException( 'Central recovery requires a recent verified snapshot for the exact approved action.' );
			}
			Policy::assertActionAllowed( $this->registry->descriptor( $source_action ), false, true );
			Policy::assertActionAllowed( $this->registry->descriptor( $restore_action ), false, true );
			$restored = $this->registry->execute( $restore_action, $operations[0]['payload'], array_merge( $context, array( 'rollback_mode' => true ) ) );
			if ( true !== ( $restored['restored'] ?? false ) ||
				( in_array( $restore_action, self::NATIVE_EXACT_STATE_ACTIONS, true ) &&
					! $this->verify_management_restore_readback( $operations[0], $context ) ) ) {
				throw new RuntimeException( 'Central recovery did not verify native readback.' );
			}
			return array(
				'stored_request_id' => $request_id,
				'stored_with'       => 'connector.batch',
				'result'            => array( 'restored' => true ),
			);
		}
		if ( empty( $rollback['action'] ) || ! isset( $rollback['payload'] ) || ! is_array( $rollback['payload'] ) ) {
			throw new RuntimeException( 'Rollback snapshot was not found.' );
		}
		if ( Policy::publicRepositoryContext() ) {
			$this->assert_public_rollback_record( $record );
			$fingerprint = $this->public_rollback_fingerprint( $rollback, $context );
			if ( ! preg_match( '/^[a-f0-9]{64}\z/', $fingerprint ) ) {
				throw new RuntimeException( 'Public rollback target cannot enforce stale-state protection.' );
			}
			if ( ! empty( $context['dry_run'] ) ) {
				return array(
					'would_execute_action' => (string) $rollback['action'],
					'source_action'        => (string) ( $record['source_action'] ?? '' ),
					'_current_fingerprint' => $fingerprint,
				);
			}
		} elseif ( ! empty( $context['dry_run'] ) ) {
			return array( 'would_execute' => $rollback );
		}
		if ( in_array( $rollback['action'], array( 'connector.rollback', 'connector.cleanup' ), true ) ) {
			throw new RuntimeException( 'Recursive rollback is not allowed.' );
		}
		$descriptor = $this->registry->descriptor( (string) $rollback['action'] );
		if ( ! Policy::publicRepositoryContext() ) {
			Policy::assertActionAllowed( $descriptor, false, true );
		}
		$result = $this->registry->execute(
			(string) $rollback['action'],
			$rollback['payload'],
			array_merge(
				$context,
				array(
					'rollback_mode'        => true,
					'expected_fingerprint' => null,
				)
			)
		);
		unset( $result['_rollback'], $result['_current_fingerprint'] );
		return array(
			'restored_request_id' => $request_id,
			'restored_with'       => $rollback['action'],
			'result'              => $result,
		);
	}

	/**
	 * Process the cleanup operation in the Runner component.
	 *
	 * @param array $payload Requested action payload.
	 * @param array $context Authorized execution context.
	 *
	 * @return array Operation result.
	 */
	public function cleanup( array $payload, array $context ): array {
		$days = isset( $payload['older_than_days'] ) ? max( 1, min( 365, (int) $payload['older_than_days'] ) ) : 30;
		if ( ! empty( $context['dry_run'] ) ) {
			return array( 'would_delete_state_older_than_days' => $days );
		}
		$seconds             = $days * DAY_IN_SECONDS;
		$oidc_replay_deleted = class_exists( \Webactueel\WordPressConnector\Security\GitHubOidc::class )
			? \Webactueel\WordPressConnector\Security\GitHubOidc::cleanupReplayClaims( $seconds )
			: 0;
		return array(
			'snapshots_deleted'          => $this->snapshots->cleanup( $seconds ),
			'processed_deleted'          => $this->processed->cleanup( $seconds ),
			'pending_quarantined'        => $this->processed->quarantine_stale_pending( 600, (string) ( $context['request_id'] ?? '' ) ),
			'oidc_replay_claims_deleted' => $oidc_replay_deleted,
		);
	}

	/**
	 * Process the public descriptor operation in the Runner component.
	 *
	 * @param string      $action Input for the operation.
	 * @param array       $payload Requested action payload.
	 * @param array       $descriptor Input for the operation.
	 * @param bool        $dry_run Input for the operation.
	 * @param string|null $expected_fingerprint Input for the operation.
	 *
	 * @return array Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	private function public_descriptor( string $action, array $payload, array $descriptor, bool $dry_run, ?string $expected_fingerprint ): array {
		if ( 'elementor.header_links.inspect' === $action ) {
			return $this->public_header_links_inspect_descriptor( $payload, $descriptor, $dry_run );
		}
		if ( 'elementor.header_links.replace' === $action ) {
			return $this->public_header_links_replace_descriptor( $payload, $descriptor, $dry_run, $expected_fingerprint );
		}
		if ( 'yoast.snippet.inspect' === $action || 'yoast.snippet.update' === $action ) {
			$inspect = 'yoast.snippet.inspect' === $action;
			if ( $inspect ) {
				if ( array_keys( $payload ) !== array( 'id' ) || ! is_int( $payload['id'] ) || $payload['id'] < 1 || ! $dry_run ) {
					throw new RuntimeException( 'Public snippet inspection requires only an id and dry-run.' );
				}
			} else {
				if ( array_diff( array_keys( $payload ), array( 'id', 'fields' ) ) ||
					! is_int( $payload['id'] ?? null ) || $payload['id'] < 1 ) {
					throw new RuntimeException( 'Public snippet edit accepts only id and fields.' );
				}
				\Webactueel\WordPressConnector\Adapters\YoastSnippetAdapter::validateFields( $payload['fields'] ?? null );
				if ( ! $dry_run && ( null === $expected_fingerprint || ! preg_match( '/^[a-f0-9]{64}\z/', $expected_fingerprint ) ) ) {
					throw new RuntimeException( 'Confirmed snippet edit requires expected_fingerprint from dry-run.' );
				}
			}
			return $descriptor;
		}
		if ( 'yoast.templates.inspect' === $action || 'yoast.templates.update' === $action ) {
			if ( 'yoast.templates.inspect' === $action ) {
				if ( $payload ) {
					throw new RuntimeException( 'Public Yoast templates inspection requires an empty payload.' );
				}
			} else {
				if ( array_diff( array_keys( $payload ), array( 'fields' ) ) ) {
					throw new RuntimeException( 'Public Yoast template update accepts only fields.' );
				}
				$fields            = $payload['fields'] ?? null;
				$allowed_variables = array(
					'category_title'         => '%%term_title%%',
					'product_category_title' => '%%term_title%%',
					'product_title'          => '%%title%%',
					'product_description'    => '%%excerpt%%',
				);
				if ( ! is_array( $fields ) || ! $fields || count( $fields ) > count( $allowed_variables ) ) {
					throw new RuntimeException( 'Public Yoast templates require one to four allowlisted fields.' );
				}
				foreach ( $fields as $key => $value ) {
					$required_variable = is_string( $key ) && array_key_exists( $key, $allowed_variables )
						? $allowed_variables[ $key ] : null;
					if ( null === $required_variable || ! is_string( $value )
					|| strlen( $value ) > 150 || strlen( $value ) < 10
					|| false === strpos( $value, $required_variable )
					|| preg_match( '/[\\x00-\\x1f\\x7f<>]/', $value ) ) {
						throw new RuntimeException( 'Public Yoast template field or value is not allowed.' );
					}
				}
				if ( ! $dry_run && ( null === $expected_fingerprint || ! preg_match( '/^[a-f0-9]{64}\\z/', $expected_fingerprint ) ) ) {
					throw new RuntimeException( 'Confirmed public Yoast templates require a dry-run fingerprint.' );
				}
			}
			$descriptor['privileged']             = false;
			$descriptor['public_repository_safe'] = false;
			return $descriptor;
		}
		if ( in_array( $action, array( 'gtranslate.settings.update', 'yoast.site_representation.update' ), true ) ) {
			if ( ! $dry_run && ( null === $expected_fingerprint || ! preg_match( '/^[a-f0-9]{64}\z/', $expected_fingerprint ) ) ) {
				throw new RuntimeException( 'Confirmed public provider settings update requires expected_fingerprint from dry-run.' );
			}
			return $descriptor;
		}

		if ( 'site.identity.update' === $action ) {
			if ( ! $dry_run && ( null === $expected_fingerprint || ! preg_match( '/^[a-f0-9]{64}\z/', $expected_fingerprint ) ) ) {
				throw new RuntimeException( 'Confirmed site identity update requires expected_fingerprint from the preceding dry-run.' );
			}
			return $descriptor;
		}

		if ( 'post.literal_replace' === $action ) {
			if ( ! $dry_run && ( null === $expected_fingerprint || ! preg_match( '/^[a-f0-9]{64}\z/', $expected_fingerprint ) ) ) {
				throw new RuntimeException( 'Confirmed literal replacement requires expected_fingerprint from the preceding dry-run.' );
			}
			return $descriptor;
		}

		if ( 'acf.update' === $action ) {
			$this->assert_public_acf_update_payload( $payload );
			$descriptor['privileged'] = false;
			return $descriptor;
		}
		if ( 'acf.portfolio_stats_update' === $action ) {
			$this->assert_public_portfolio_stats_payload( $payload );
			if ( ! $dry_run && ( null === $expected_fingerprint || ! preg_match( '/^[a-f0-9]{64}\z/', $expected_fingerprint ) ) ) {
				throw new RuntimeException( 'Confirmed public portfolio stats update requires expected_fingerprint from the preceding dry-run.' );
			}
			$descriptor['privileged']             = false;
			$descriptor['public_repository_safe'] = false;
			return $descriptor;
		}
		if ( 'portfolio.case_text_update' === $action ) {
			$this->assert_public_portfolio_case_text_payload( $payload );
			if ( ! $dry_run && ( null === $expected_fingerprint || ! preg_match( '/^[a-f0-9]{64}\z/', $expected_fingerprint ) ) ) {
				throw new RuntimeException( 'Confirmed public portfolio case text update requires expected_fingerprint from the preceding dry-run.' );
			}
			$descriptor['privileged']             = false;
			$descriptor['public_repository_safe'] = false;
			return $descriptor;
		}
		if ( 'custom_css.inspect' === $action ) {
			$this->assert_public_custom_css_payload( $payload, false );
			$descriptor['privileged'] = false;
			return $descriptor;
		}
		if ( 'custom_css.patch' === $action ) {
			$this->assert_public_custom_css_payload( $payload, true );
			if ( ! $dry_run && ( null === $expected_fingerprint || ! preg_match( '/^[a-f0-9]{64}\\z/', $expected_fingerprint ) ) ) {
				throw new RuntimeException( 'Confirmed public custom_css.patch requires expected_fingerprint from the preceding dry-run.' );
			}
			$descriptor['privileged']             = false;
			$descriptor['public_repository_safe'] = false;
			return $descriptor;
		}
		if ( 'maintenance.cache_flush' === $action ) {
			$this->assert_public_cache_flush_payload( $payload );
			if ( ! $dry_run && ( null === $expected_fingerprint || ! preg_match( '/^[a-f0-9]{64}\\z/', $expected_fingerprint ) ) ) {
				throw new RuntimeException( 'Confirmed public cache flush requires expected_fingerprint from the preceding dry-run.' );
			}
			$descriptor['privileged']             = false;
			$descriptor['public_repository_safe'] = false;
			return $descriptor;
		}
		if ( 'code_snippets.patch' === $action ) {
			$this->assert_public_code_snippets_patch_payload( $payload );
			if ( ! $dry_run && ( null === $expected_fingerprint || ! preg_match( '/^[a-f0-9]{64}\\z/', $expected_fingerprint ) ) ) {
				throw new RuntimeException( 'Confirmed public Code Snippets patch requires expected_fingerprint from the preceding dry-run.' );
			}
			$descriptor['privileged']             = false;
			$descriptor['public_repository_safe'] = false;
			return $descriptor;
		}
		if ( 'theme.install_package' === $action ) {
			$allowed = array( 'source_path', 'sha256', 'expected_stylesheet', 'overwrite' );
			if ( array_diff( array_keys( $payload ), $allowed ) || count( $payload ) !== 4
			|| ! isset( $payload['source_path'] ) || ! is_string( $payload['source_path'] )
			|| ! preg_match( '#^theme-packages/[A-Za-z0-9][A-Za-z0-9._-]{0,79}\.zip\z#', $payload['source_path'] )
			|| ! isset( $payload['sha256'] ) || ! is_string( $payload['sha256'] )
			|| ! preg_match( '/^[a-f0-9]{64}\z/', $payload['sha256'] )
			|| ! isset( $payload['expected_stylesheet'] ) || ! is_string( $payload['expected_stylesheet'] )
			|| ! preg_match( '/^[a-z0-9][a-z0-9._-]{0,79}\z/', $payload['expected_stylesheet'] )
			|| false !== $payload['overwrite'] ) {
				throw new RuntimeException( 'Public theme packages require a new theme, exact ZIP checksum and overwrite=false.' );
			}
			if ( ! $dry_run && ( null === $expected_fingerprint || ! preg_match( '/^[a-f0-9]{64}\z/', $expected_fingerprint ) ) ) {
				throw new RuntimeException( 'Confirmed public theme install requires preceding dry-run fingerprint.' );
			}
			$descriptor['public_repository_safe'] = true;
			return $descriptor;
		}
		if ( 'plugin.install_package' === $action ) {
			$this->assert_public_plugin_install_payload( $payload );
			if ( ! $dry_run && ( null === $expected_fingerprint || ! preg_match( '/^[a-f0-9]{64}\\z/', $expected_fingerprint ) ) ) {
				throw new RuntimeException( 'Confirmed public plugin package install requires expected_fingerprint from the preceding dry-run.' );
			}
			$descriptor['public_repository_safe'] = true;
			return $descriptor;
		}
		if ( 'connector.rollback' === $action ) {
			$request_id = isset( $payload['request_id'] ) ? (string) $payload['request_id'] : '';
			if ( ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{7,99}\z/', $request_id ) ) {
				throw new RuntimeException( 'rollback requires a valid payload.request_id.' );
			}
			$record = $this->snapshots->getRecord( $request_id );
			if ( ! $record ) {
				throw new RuntimeException( 'Rollback snapshot was not found.' );
			}
			$this->assert_public_rollback_record( $record );
			if ( ! $dry_run && ( null === $expected_fingerprint || ! preg_match( '/^[a-f0-9]{64}\z/', $expected_fingerprint ) ) ) {
				throw new RuntimeException( 'Confirmed public rollback requires expected_fingerprint from the preceding dry-run.' );
			}
			$descriptor['privileged'] = false;
			return $descriptor;
		}
		return $descriptor;
	}

	/**
	 * Process the public header links inspect descriptor operation in the Runner component.
	 *
	 * @param array $payload Requested action payload.
	 * @param array $descriptor Input for the operation.
	 * @param bool  $dry_run Input for the operation.
	 *
	 * @return array Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	private function public_header_links_inspect_descriptor( array $payload, array $descriptor, bool $dry_run ): array {
		if ( array_diff( array_keys( $payload ), array( 'post_id', 'checks' ) )
		|| ! is_int( $payload['post_id'] ?? null ) || $payload['post_id'] < 1 ) {
			throw new RuntimeException( 'Header diagnostics require only a positive post_id and checks.' );
		}
		$checks = $payload['checks'] ?? null;
		if ( ! is_array( $checks ) || ! $checks || count( $checks ) > 4 ) {
			throw new RuntimeException( 'Header diagnostics require 1-4 checks.' );
		}
		$host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		$seen = array();
		foreach ( $checks as $check ) {
			if ( ! is_array( $check ) || array_diff( array_keys( $check ), array( 'element_id', 'from' ) ) ) {
				throw new RuntimeException( 'Invalid header diagnostic check keys.' );
			}
			$id  = $check['element_id'] ?? null;
			$url = $check['from'] ?? null;
			if ( ! is_string( $id ) || ! preg_match( '/^[A-Za-z0-9_-]{5,64}\\z/', $id )
			|| isset( $seen[ $id ] ) || ! is_string( $url ) || strlen( $url ) > 500
			|| ! filter_var( $url, FILTER_VALIDATE_URL )
			|| wp_parse_url( $url, PHP_URL_SCHEME ) !== 'https'
			|| strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) !== $host ) {
				throw new RuntimeException( 'Invalid header diagnostic widget or site URL.' );
			}
			$seen[ $id ] = true;
		}
		if ( ! $dry_run ) {
			throw new RuntimeException( 'Header diagnostics are read-only.' );
		}
		$descriptor['privileged']             = false;
		$descriptor['public_repository_safe'] = false;
		return $descriptor;
	}

	/**
	 * Process the public header links replace descriptor operation in the Runner component.
	 *
	 * @param array       $payload Requested action payload.
	 * @param array       $descriptor Input for the operation.
	 * @param bool        $dry_run Input for the operation.
	 * @param string|null $expected_fingerprint Input for the operation.
	 *
	 * @return array Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	private function public_header_links_replace_descriptor( array $payload, array $descriptor, bool $dry_run, ?string $expected_fingerprint ): array {
		if ( array_diff( array_keys( $payload ), array( 'post_id', 'changes' ) )
		|| ! isset( $payload['post_id'] ) || ! is_int( $payload['post_id'] ) || $payload['post_id'] < 1 ) {
			throw new RuntimeException( 'Header link repair requires only post_id and changes.' );
		}
		$changes = $payload['changes'] ?? null;
		if ( ! is_array( $changes ) || ! $changes || count( $changes ) > 4 ) {
			throw new RuntimeException( 'Header link repair requires 1-4 replacements.' );
		}
		$home_host = strtolower( (string) wp_parse_url( home_url( '/' ), PHP_URL_HOST ) );
		$seen      = array();
		foreach ( $changes as $change ) {
			if ( ! is_array( $change ) || array_diff( array_keys( $change ), array( 'element_id', 'from', 'to' ) ) ) {
				throw new RuntimeException( 'Header link replacement keys are not allowed.' );
			}
			$element_id = $change['element_id'] ?? '';
			if ( ! is_string( $element_id ) || ! preg_match( '/^[a-zA-Z0-9_-]{5,64}\\z/', $element_id )
			|| isset( $seen[ $element_id ] ) ) {
				throw new RuntimeException( 'Header link widget ID must be unique and bounded.' );
			}
			$seen[ $element_id ] = true;
			foreach ( array( 'from', 'to' ) as $field ) {
				$url = $change[ $field ] ?? null;
				if ( ! is_string( $url ) || strlen( $url ) > 500 || ! filter_var( $url, FILTER_VALIDATE_URL )
				|| wp_parse_url( $url, PHP_URL_SCHEME ) !== 'https'
				|| strtolower( (string) wp_parse_url( $url, PHP_URL_HOST ) ) !== $home_host
				|| ( 'to' === $field && ( null !== wp_parse_url( $url, PHP_URL_QUERY ) || null !== wp_parse_url( $url, PHP_URL_FRAGMENT ) ) ) ) {
					throw new RuntimeException( 'Header link URLs must be exact HTTPS same-site URLs.' );
				}
			}
			if ( $change['from'] === $change['to'] ) {
				throw new RuntimeException( 'Header link source and destination must differ.' );
			}
		}
		if ( ! $dry_run && ( null === $expected_fingerprint || ! preg_match( '/^[a-f0-9]{64}\\z/', $expected_fingerprint ) ) ) {
			throw new RuntimeException( 'Confirmed public header repair requires expected_fingerprint.' );
		}
		$descriptor['privileged']             = false;
		$descriptor['public_repository_safe'] = false;
		return $descriptor;
	}

	/**
	 * Ensure public custom css payload for the Runner component.
	 *
	 * @param array $payload Requested action payload.
	 * @param bool  $patch Input for the operation.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	private function assert_public_custom_css_payload( array $payload, bool $patch ): void {
		$allowed = $patch
			? array( 'stylesheet', 'patch_id', 'operation', 'css' )
			: array( 'stylesheet' );
		foreach ( array_keys( $payload ) as $key ) {
			if ( ! in_array( (string) $key, $allowed, true ) ) {
				throw new RuntimeException( 'Public Additional CSS request contains unsupported payload key.' );
			}
		}

		$stylesheet = isset( $payload['stylesheet'] ) ? sanitize_text_field( (string) $payload['stylesheet'] ) : (string) get_stylesheet();
		if ( '' === $stylesheet || ! hash_equals( (string) get_stylesheet(), $stylesheet ) ) {
			throw new RuntimeException( 'Public Additional CSS actions may target only the active theme stylesheet.' );
		}

		if ( ! $patch ) {
			return;
		}

		$patch_id = isset( $payload['patch_id'] ) && is_string( $payload['patch_id'] ) ? $payload['patch_id'] : '';
		if ( ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{2,63}\\z/', $patch_id ) ) {
			throw new RuntimeException( 'Public custom_css.patch requires a safe 3-64 character patch_id.' );
		}

		$operation = isset( $payload['operation'] ) && is_string( $payload['operation'] ) ? strtolower( $payload['operation'] ) : '';
		if ( ! in_array( $operation, array( 'upsert', 'remove' ), true ) ) {
			throw new RuntimeException( 'Public custom_css.patch operation must be upsert or remove.' );
		}

		if ( 'remove' === $operation ) {
			if ( array_key_exists( 'css', $payload ) ) {
				throw new RuntimeException( 'Public custom_css.patch remove must not include css.' );
			}
			return;
		}

		$css = isset( $payload['css'] ) && is_string( $payload['css'] ) ? $payload['css'] : '';
		if ( '' === trim( $css ) || strlen( $css ) > 65536 ) {
			throw new RuntimeException( 'Public custom_css.patch css must be non-empty and at most 64 KiB.' );
		}
		if ( preg_match( '/[\\x00-\\x08\\x0B\\x0E-\\x1F\\x7F]/', $css ) ) {
			throw new RuntimeException( 'Public custom_css.patch css contains unsupported control characters.' );
		}
		if ( false !== stripos( $css, '</style' ) || false !== stripos( $css, 'wpconnector:' ) ) {
			throw new RuntimeException( 'Public custom_css.patch css contains a forbidden style boundary or connector marker.' );
		}
	}

	/**
	 * Ensure public custom css rollback payload for the Runner component.
	 *
	 * @param array $payload Requested action payload.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	private function assert_public_custom_css_rollback_payload( array $payload ): void {
		foreach ( array_keys( $payload ) as $key ) {
			if ( ! in_array( (string) $key, array( 'stylesheet', 'css' ), true ) ) {
				throw new RuntimeException( 'Public Additional CSS rollback contains unsupported payload key.' );
			}
		}
		$stylesheet = isset( $payload['stylesheet'] ) ? sanitize_text_field( (string) $payload['stylesheet'] ) : '';
		if ( '' === $stylesheet || ! hash_equals( (string) get_stylesheet(), $stylesheet ) ) {
			throw new RuntimeException( 'Public Additional CSS rollback may target only the active theme stylesheet.' );
		}
		if ( ! array_key_exists( 'css', $payload ) || ! is_string( $payload['css'] ) || strlen( $payload['css'] ) > 524288 ) {
			throw new RuntimeException( 'Public Additional CSS rollback css is invalid.' );
		}
		if ( false !== stripos( $payload['css'], '</style' ) ) {
			throw new RuntimeException( 'Public Additional CSS rollback contains a forbidden style boundary.' );
		}
	}

	/**
	 * Ensure public plugin install payload for the Runner component.
	 *
	 * @param array $payload Requested action payload.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	private function assert_public_plugin_install_payload( array $payload ): void {
		$allowed = array( 'source_path', 'sha256', 'expected_plugin', 'overwrite', 'activate', 'network_wide' );
		foreach ( array_keys( $payload ) as $key ) {
			if ( ! in_array( (string) $key, $allowed, true ) ) {
				throw new RuntimeException( 'Public plugin package install contains unsupported payload key.' );
			}
		}

		$source_path = isset( $payload['source_path'] ) && is_string( $payload['source_path'] )
			? str_replace( '\\', '/', $payload['source_path'] )
			: '';
		if ( ! preg_match( '#^plugin-packages/[A-Za-z0-9][A-Za-z0-9._-]{0,79}\\.zip\\z#', $source_path ) ) {
			throw new RuntimeException( 'Public plugin package install requires source_path plugin-packages/<safe-name>.zip.' );
		}

		$sha256 = isset( $payload['sha256'] ) && is_string( $payload['sha256'] )
			? strtolower( $payload['sha256'] )
			: '';
		if ( ! preg_match( '/^[a-f0-9]{64}\\z/', $sha256 ) ) {
			throw new RuntimeException( 'Public plugin package install requires an exact lowercase SHA-256 checksum.' );
		}

		$expected_plugin = isset( $payload['expected_plugin'] ) && is_string( $payload['expected_plugin'] )
			? str_replace( '\\', '/', $payload['expected_plugin'] )
			: '';
		if ( ! preg_match( '/^[A-Za-z0-9._-]+\\/[A-Za-z0-9._-]+\\.php\\z/', $expected_plugin ) ) {
			throw new RuntimeException( 'Public plugin package install requires an exact expected_plugin file.' );
		}

		if ( ! array_key_exists( 'overwrite', $payload ) || ! is_bool( $payload['overwrite'] ) ) {
			throw new RuntimeException( 'Public plugin package install requires an explicit boolean overwrite value.' );
		}
		if ( true === $payload['overwrite']
		&& ! hash_equals( 'webactueel-mailbox-bridge/webactueel-mailbox-bridge.php', $expected_plugin ) ) {
			throw new RuntimeException( 'Public plugin package overwrite is restricted to the Webactueel Mailbox Bridge.' );
		}
		if ( ! array_key_exists( 'network_wide', $payload ) || false !== $payload['network_wide'] ) {
			throw new RuntimeException( 'Public plugin package install requires network_wide=false.' );
		}
		if ( ! array_key_exists( 'activate', $payload ) || ! is_bool( $payload['activate'] ) ) {
			throw new RuntimeException( 'Public plugin package install requires an explicit boolean activate value.' );
		}
	}

	/**
	 * Ensure public cache flush payload for the Runner component.
	 *
	 * @param array $payload Requested action payload.
	 *
	 * @return string Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	private function assert_public_cache_flush_payload( array $payload ): string {
		foreach ( array_keys( $payload ) as $key ) {
			if ( ! in_array( (string) $key, array( 'layer', 'regenerate' ), true ) ) {
				throw new RuntimeException( 'Public cache flush contains unsupported payload key.' );
			}
		}

		$layer = isset( $payload['layer'] ) && is_string( $payload['layer'] )
			? sanitize_key( $payload['layer'] )
			: '';

		if ( ! in_array( $layer, array( 'elementor', 'wp_rocket', 'asset_cleanup' ), true ) ) {
			throw new RuntimeException( 'Public cache flush requires layer: elementor, wp_rocket or asset_cleanup.' );
		}

		$regenerate = array_key_exists( 'regenerate', $payload ) ? $payload['regenerate'] : false;
		if ( ! is_bool( $regenerate ) || ( $regenerate && 'elementor' !== $layer ) ) {
			throw new RuntimeException( 'Public cache regeneration must be boolean and Elementor-only.' );
		}

		$preview = $this->registry->execute(
			'maintenance.cache_flush',
			array(
				'layer'      => $layer,
				'regenerate' => $regenerate,
			),
			array(
				'dry_run'           => true,
				'confirm'           => true,
				'public_validation' => true,
			)
		);

		$fingerprint = isset( $preview['_current_fingerprint'] ) ? (string) $preview['_current_fingerprint'] : '';
		if ( empty( $preview['available'] ) || ! preg_match( '/^[a-f0-9]{64}\\z/', $fingerprint ) ) {
			throw new RuntimeException( 'Public cache flush validation did not produce an available guarded layer.' );
		}

		return $layer;
	}

	/**
	 * Ensure public code snippets patch payload for the Runner component.
	 *
	 * @param array $payload Requested action payload.
	 *
	 * @return int Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	private function assert_public_code_snippets_patch_payload( array $payload ): int {
		foreach ( array_keys( $payload ) as $key ) {
			if ( ! in_array( (string) $key, array( 'snippet_id', 'match_code_contains', 'replacements' ), true ) ) {
				throw new RuntimeException( 'Public Code Snippets patch contains unsupported payload key.' );
			}
		}

		$snippet_id = isset( $payload['snippet_id'] ) ? Input::non_negative_id( $payload['snippet_id'] ) : 0;
		if ( isset( $payload['match_code_contains'] ) && ! is_string( $payload['match_code_contains'] ) ) {
			throw new RuntimeException( 'Code Snippets marker must be a string.' );
		}
		$marker = $payload['match_code_contains'] ?? '';

		if ( ( $snippet_id > 0 && '' !== $marker ) || ( $snippet_id <= 0 && '' === $marker ) ) {
			throw new RuntimeException( 'Public Code Snippets patch requires exactly one of snippet_id or match_code_contains.' );
		}
		if ( $snippet_id <= 0 && ( strlen( $marker ) > 240 || preg_match( '/[\\x00-\\x1F\\x7F]/', $marker ) ) ) {
			throw new RuntimeException( 'Public Code Snippets marker must be a printable string up to 240 bytes.' );
		}

		$replacements = isset( $payload['replacements'] ) && is_array( $payload['replacements'] )
			? array_values( $payload['replacements'] )
			: array();
		if ( ! $replacements || count( $replacements ) > 4 ) {
			throw new RuntimeException( 'Public Code Snippets patch requires 1-4 exact replacements.' );
		}

		foreach ( $replacements as $index => $replacement ) {
			if ( ! is_array( $replacement ) ) {
				throw new RuntimeException( 'Public Code Snippets replacement ' . (int) $index . ' must be an object.' );
			}
			foreach ( array_keys( $replacement ) as $key ) {
				if ( ! in_array( (string) $key, array( 'find', 'replace' ), true ) ) {
					throw new RuntimeException( 'Public Code Snippets replacement contains unsupported key.' );
				}
			}
			if ( ! isset( $replacement['replace'] ) || ! is_string( $replacement['replace'] ) ) {
				throw new RuntimeException( 'Public Code Snippets replacement requires an explicit string replace value.' );
			}
			$find    = isset( $replacement['find'] ) && is_string( $replacement['find'] ) ? $replacement['find'] : '';
			$replace = $replacement['replace'];
			if ( '' === $find || strlen( $find ) > 131072 || strlen( $replace ) > 131072 ) {
				throw new RuntimeException( 'Public Code Snippets replacement exceeds the bounded size limit.' );
			}
			if ( false !== strpos( $find, "\0" ) || false !== strpos( $replace, "\0" ) ) {
				throw new RuntimeException( 'Public Code Snippets replacement may not contain NUL bytes.' );
			}
		}

		$preview     = $this->registry->execute(
			'code_snippets.patch',
			$payload,
			array(
				'dry_run'           => true,
				'confirm'           => true,
				'public_validation' => true,
			)
		);
		$target_id   = isset( $preview['snippet']['id'] ) ? (int) $preview['snippet']['id'] : 0;
		$fingerprint = isset( $preview['_current_fingerprint'] ) ? (string) $preview['_current_fingerprint'] : '';
		if ( $target_id <= 0 || ! preg_match( '/^[a-f0-9]{64}\\z/', $fingerprint ) ) {
			throw new RuntimeException( 'Public Code Snippets validation did not produce a guarded target fingerprint.' );
		}

		return $target_id;
	}

	/**
	 * Ensure public portfolio case text payload for the Runner component.
	 *
	 * @param array $payload Requested action payload.
	 *
	 * @return int Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	private function assert_public_portfolio_case_text_payload( array $payload ): int {
		$preview     = $this->registry->execute(
			'portfolio.case_text_update',
			$payload,
			array(
				'dry_run'           => true,
				'confirm'           => true,
				'public_validation' => true,
			)
		);
		$post_id     = isset( $preview['post_id'] ) ? (int) $preview['post_id'] : 0;
		$fingerprint = isset( $preview['_current_fingerprint'] ) ? (string) $preview['_current_fingerprint'] : '';
		if ( $post_id <= 0 || ! preg_match( '/^[a-f0-9]{64}\z/', $fingerprint ) ) {
			throw new RuntimeException( 'Portfolio case text public validation did not produce a guarded target fingerprint.' );
		}
		return $post_id;
	}

	/**
	 * Ensure public portfolio stats payload for the Runner component.
	 *
	 * @param array $payload Requested action payload.
	 *
	 * @return int Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	private function assert_public_portfolio_stats_payload( array $payload ): int {
		$preview     = $this->registry->execute(
			'acf.portfolio_stats_update',
			$payload,
			array(
				'dry_run'           => true,
				'confirm'           => true,
				'public_validation' => true,
			)
		);
		$post_id     = isset( $preview['post_id'] ) ? (int) $preview['post_id'] : 0;
		$fingerprint = isset( $preview['_current_fingerprint'] ) ? (string) $preview['_current_fingerprint'] : '';
		if ( $post_id <= 0 || ! preg_match( '/^[a-f0-9]{64}\z/', $fingerprint ) ) {
			throw new RuntimeException( 'Portfolio stats public validation did not produce a guarded target fingerprint.' );
		}
		return $post_id;
	}

	/**
	 * Ensure public acf update payload for the Runner component.
	 *
	 * @param array $payload Requested action payload.
	 *
	 * @return int Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	private function assert_public_acf_update_payload( array $payload ): int {
		foreach ( array_keys( $payload ) as $key ) {
			if ( ! in_array( (string) $key, array( 'post_id', 'target', 'fields' ), true ) ) {
				throw new RuntimeException( 'Public ACF update contains unsupported payload key.' );
			}
		}
		if ( isset( $payload['post_id'] ) && array_key_exists( 'target', $payload ) ) {
			throw new RuntimeException( 'Public ACF update must use either post_id or target, not both.' );
		}
		if ( isset( $payload['post_id'] ) ) {
			if ( ! is_int( $payload['post_id'] ) || $payload['post_id'] <= 0 ) {
				throw new RuntimeException( 'Public ACF update post_id must be a positive integer.' );
			}
			$post_id = $payload['post_id'];
		} elseif ( array_key_exists( 'target', $payload ) && is_int( $payload['target'] ) && $payload['target'] > 0 ) {
			$post_id = $payload['target'];
		} else {
			throw new RuntimeException( 'Public ACF update requires a positive integer post target.' );
		}
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			throw new RuntimeException( 'Public ACF update target post was not found.' );
		}
		Policy::assertPostReadable( $post );
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'edit_post', $post_id ) ) {
			throw new RuntimeException( 'Current user lacks permission to edit the public ACF target post.' );
		}
		foreach ( array( 'acf_get_field_groups', 'acf_get_field', 'get_field', 'update_field' ) as $function ) {
			if ( ! function_exists( $function ) ) {
				throw new RuntimeException( 'ACF public update API is unavailable: ' . esc_html( $function ) );
			}
		}
		$fields = isset( $payload['fields'] ) && is_array( $payload['fields'] ) ? $payload['fields'] : array();
		if ( ! $fields || count( $fields ) > 16 || array_keys( $fields ) === range( 0, count( $fields ) - 1 ) ) {
			throw new RuntimeException( 'Public ACF update requires a 1-16 field object.' );
		}
		$allowed_parents = array();
		foreach ( (array) acf_get_field_groups( array( 'post_id' => $post_id ) ) as $group ) {
			if ( ! is_array( $group ) ) {
				continue;
			}
			if ( ! empty( $group['key'] ) ) {
				$allowed_parents[ (string) $group['key'] ] = true;
			}
			if ( ! empty( $group['ID'] ) ) {
				$allowed_parents[ (string) $group['ID'] ] = true;
			}
		}
		if ( ! $allowed_parents ) {
			throw new RuntimeException( 'No ACF field group applies to the public target post.' );
		}
		foreach ( $fields as $field_key => $value ) {
			$field_key = (string) $field_key;
			if ( ! preg_match( '/^field_[A-Za-z0-9_-]{6,80}\z/', $field_key ) ) {
				throw new RuntimeException( 'Public ACF update requires field keys, not field names.' );
			}
			Policy::assertKeyAllowed( $field_key );
			if ( ! is_string( $value ) || strlen( $value ) > 1000 || preg_match( '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value ) ) {
				throw new RuntimeException( 'Public ACF values must be text strings up to 1000 bytes without control characters.' );
			}
			$field      = acf_get_field( $field_key );
			$field_type = is_array( $field ) ? (string) ( $field['type'] ?? '' ) : '';
			if ( ! is_array( $field ) || ! in_array( $field_type, array( 'text', 'textarea', 'wysiwyg' ), true ) ) {
				throw new RuntimeException( 'Public ACF field is missing or is not an allowed textual field: ' . esc_html( $field_key ) );
			}
			if ( in_array( $field_type, array( 'textarea', 'wysiwyg' ), true ) && ( false !== strpos( $value, '<' ) || false !== strpos( $value, '>' ) ) ) {
				throw new RuntimeException( 'Public multiline ACF values must be plain text without HTML markup: ' . esc_html( $field_key ) );
			}
			$name   = (string) ( $field['name'] ?? '' );
			$parent = (string) ( $field['parent'] ?? '' );
			if ( '' === $name || ! isset( $allowed_parents[ $parent ] ) ) {
				throw new RuntimeException( 'Public ACF field does not belong to a field group for the target post: ' . esc_html( $field_key ) );
			}
			Policy::assertKeyAllowed( $name );
		}
		return $post_id;
	}

	/**
	 * Ensure public rollback record for the Runner component.
	 *
	 * @param array $record Input for the operation.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	private function assert_public_rollback_record( array $record ): void {
		if ( empty( $record['public_repository_mode'] ) ) {
			throw new RuntimeException( 'Rollback snapshot was not created by the guarded public runtime.' );
		}
		$source_action   = (string) ( $record['source_action'] ?? '' );
		$rollback        = isset( $record['rollback'] ) && is_array( $record['rollback'] ) ? $record['rollback'] : array();
		$rollback_action = (string) ( $rollback['action'] ?? '' );
		$allowed         = array(
			'acf.update'                       => array( 'acf.update' ),
			'acf.portfolio_stats_update'       => array( 'acf.portfolio_stats_update', 'acf.update' ),
			'portfolio.case_text_update'       => array( 'portfolio.case_text_update' ),
			'post.update'                      => array( 'post.update' ),
			'post.literal_replace'             => array( 'post.update' ),
			'site.identity.update'             => array( 'site.identity.restore' ),
			'gtranslate.settings.update'       => array( 'gtranslate.settings.restore' ),
			'yoast.site_representation.update' => array( 'yoast.site_representation.restore' ),
			'yoast.snippet.update'             => array( 'yoast.snippet.restore' ),
			'elementor.patch_element'          => array( 'elementor.replace_document' ),
			'acf.schema.ensure_text_fields'    => array( 'acf.schema.remove_text_fields' ),
			'connector.batch'                  => array( 'connector.batch' ),
			'code_snippets.patch'              => array( 'code_snippets.restore_code' ),
			'custom_css.patch'                 => array( 'custom_css.update' ),
		);
		if ( ! isset( $allowed[ $source_action ] ) || ! in_array( $rollback_action, $allowed[ $source_action ], true ) ) {
			throw new RuntimeException( 'Rollback snapshot is not eligible for the guarded public rollback route.' );
		}
		if ( 'acf.portfolio_stats_update' === $source_action ) {
			$this->assert_public_portfolio_stats_payload( (array) ( $rollback['payload'] ?? array() ) );
		} elseif ( 'yoast.snippet.update' === $source_action ) {
			$rollback_payload = (array) ( $rollback['payload'] ?? array() );
			if ( array_diff( array_keys( $rollback_payload ), array( 'id', 'fields', 'expected_after_fingerprint' ) ) ) {
				throw new RuntimeException( 'Public snippet rollback has unsupported keys.' );
			}
			$this->assert_public_rollback_post_id( $rollback_payload );
			\Webactueel\WordPressConnector\Adapters\YoastSnippetAdapter::validateFields( $rollback_payload['fields'] ?? null, true );
			if ( ! is_string( $rollback_payload['expected_after_fingerprint'] ?? null ) ||
				! preg_match( '/^[a-f0-9]{64}\z/', $rollback_payload['expected_after_fingerprint'] ) ) {
				throw new RuntimeException( 'Public snippet rollback requires an after-fingerprint.' );
			}
		} elseif ( 'code_snippets.patch' === $source_action ) {
			$rollback_payload = (array) ( $rollback['payload'] ?? array() );
			$snippet_id       = isset( $rollback_payload['snippet_id'] ) ? (int) $rollback_payload['snippet_id'] : 0;
			$code             = isset( $rollback_payload['code'] ) && is_string( $rollback_payload['code'] ) ? $rollback_payload['code'] : null;
			$expected         = isset( $rollback_payload['expected_code_fingerprint'] ) ? (string) $rollback_payload['expected_code_fingerprint'] : '';
			if ( $snippet_id <= 0 || null === $code || strlen( $code ) > 1048576 || ! preg_match( '/^[a-f0-9]{64}\\z/', $expected ) ) {
				throw new RuntimeException( 'Public Code Snippets rollback snapshot is invalid.' );
			}
		} elseif ( 'custom_css.patch' === $source_action ) {
			$this->assert_public_custom_css_rollback_payload( (array) ( $rollback['payload'] ?? array() ) );
		} elseif ( 'portfolio.case_text_update' === $source_action ) {
			$this->assert_public_portfolio_case_text_payload( (array) ( $rollback['payload'] ?? array() ) );
		} elseif ( 'acf.update' === $rollback_action ) {
			$this->assert_public_acf_update_payload( (array) ( $rollback['payload'] ?? array() ) );
		} elseif ( 'post.update' === $rollback_action ) {
			$this->assert_public_rollback_post_payload( (array) ( $rollback['payload'] ?? array() ) );
		} elseif ( 'elementor.replace_document' === $rollback_action ) {
			$this->assert_public_rollback_post_id( (array) ( $rollback['payload'] ?? array() ) );
		} elseif ( 'acf.schema.remove_text_fields' === $rollback_action ) {
			$this->assert_public_rollback_post_id( (array) ( $rollback['payload'] ?? array() ), 'post_id' );
		} elseif ( 'connector.batch' === $rollback_action ) {
			$operations = isset( $rollback['payload']['operations'] ) && is_array( $rollback['payload']['operations'] ) ? array_values( $rollback['payload']['operations'] ) : array();
			if ( ! $operations || count( $operations ) > 25 ) {
				throw new RuntimeException( 'Public batch rollback snapshot is invalid.' );
			}
			foreach ( $operations as $operation ) {
				if ( ! is_array( $operation ) || empty( $operation['action'] ) || ! isset( $operation['payload'] ) || ! is_array( $operation['payload'] ) ) {
					throw new RuntimeException( 'Public batch rollback operation is invalid.' );
				}
				if ( 'acf.update' === $operation['action'] ) {
					$this->assert_public_acf_update_payload( $operation['payload'] );
				} elseif ( 'acf.portfolio_stats_update' === $operation['action'] ) {
					$this->assert_public_portfolio_stats_payload( $operation['payload'] );
				} elseif ( 'post.update' === $operation['action'] ) {
					$this->assert_public_rollback_post_payload( $operation['payload'] );
				} else {
					throw new RuntimeException( 'Public batch rollback contains a non-public restore action.' );
				}
			}
		}
	}

	/**
	 * Process the public rollback fingerprint operation in the Runner component.
	 *
	 * @param array $rollback Input for the operation.
	 * @param array $context Authorized execution context.
	 *
	 * @return string Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	private function public_rollback_fingerprint( array $rollback, array $context ): string {
		$action  = (string) $rollback['action'];
		$payload = (array) $rollback['payload'];
		if ( 'connector.batch' === $action ) {
			$fingerprints = array();
			foreach ( (array) ( $payload['operations'] ?? array() ) as $operation ) {
				$preview = $this->registry->execute(
					(string) $operation['action'],
					(array) $operation['payload'],
					array_merge(
						$context,
						array(
							'dry_run'       => true,
							'confirm'       => true,
							'rollback_mode' => true,
						)
					)
				);
				$current = isset( $preview['_current_fingerprint'] ) ? (string) $preview['_current_fingerprint'] : '';
				if ( ! preg_match( '/^[a-f0-9]{64}\z/', $current ) ) {
					throw new RuntimeException( 'Public batch rollback operation cannot enforce stale-state protection.' );
				}
				$fingerprints[] = $current;
			}
			return Fingerprint::make( $fingerprints );
		}
		$preview = $this->registry->execute(
			$action,
			$payload,
			array_merge(
				$context,
				array(
					'dry_run'       => true,
					'confirm'       => true,
					'rollback_mode' => true,
				)
			)
		);
		return isset( $preview['_current_fingerprint'] ) ? (string) $preview['_current_fingerprint'] : '';
	}

	/**
	 * Ensure public rollback post payload for the Runner component.
	 *
	 * @param array $payload Requested action payload.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	private function assert_public_rollback_post_payload( array $payload ): void {
		$allowed = array( 'id', 'title', 'content', 'excerpt', 'status', 'slug', 'type', 'author', 'parent', 'menu_order', 'comment_status', 'ping_status' );
		foreach ( array_keys( $payload ) as $key ) {
			if ( ! in_array( (string) $key, $allowed, true ) ) {
				throw new RuntimeException( 'Public post rollback contains unsupported field.' );
			}
		}
		$this->assert_public_rollback_post_id( $payload );
		if ( isset( $payload['status'] ) && 'publish' !== (string) $payload['status'] ) {
			throw new RuntimeException( 'Public post rollback may only restore publish status.' );
		}
	}

	/**
	 * Ensure public rollback post id for the Runner component.
	 *
	 * @param array  $payload Requested action payload.
	 * @param string $key Input for the operation.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	private function assert_public_rollback_post_id( array $payload, string $key = 'id' ): void {
		$post_id = isset( $payload[ $key ] ) ? (int) $payload[ $key ] : 0;
		if ( $post_id <= 0 ) {
			throw new RuntimeException( 'Public rollback requires a positive post id.' );
		}
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			throw new RuntimeException( 'Public rollback target post was not found.' );
		}
		Policy::assertPostReadable( $post );
		if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'edit_post', $post_id ) ) {
			throw new RuntimeException( 'Current user lacks permission to edit the public rollback target post.' );
		}
	}

	/**
	 * Process the execute with state guards operation in the Runner component.
	 *
	 * @param string      $action Input for the operation.
	 * @param array       $payload Requested action payload.
	 * @param array       $context Authorized execution context.
	 * @param string|null $expected_fingerprint Input for the operation.
	 * @param string|null $expected_state_token Input for the operation.
	 *
	 * @return array Operation result.
	 *
	 * @throws \RuntimeException If the operation cannot be completed safely.
	 */
	private function execute_with_state_guards( string $action, array $payload, array $context, ?string $expected_fingerprint, ?string $expected_state_token ): array {
		if ( ( null !== $expected_fingerprint || null !== $expected_state_token ) && empty( $context['dry_run'] ) ) {
			$preview = $this->registry->execute( $action, $payload, array_merge( $context, array( 'dry_run' => true ) ) );
			if ( ! isset( $preview['_current_fingerprint'] ) || ! is_string( $preview['_current_fingerprint'] ) ) {
				throw new RuntimeException( 'Action cannot enforce stale-state protection: ' . esc_html( $action ) );
			}
			$current = $preview['_current_fingerprint'];
			if ( null !== $expected_fingerprint && ! hash_equals( $expected_fingerprint, $current ) ) {
				throw new RuntimeException( 'Stale target: expected_fingerprint does not match current state.' );
			}
			if ( null !== $expected_state_token && ! hash_equals( $expected_state_token, Fingerprint::siteTokenFromFingerprint( $current ) ) ) {
				throw new RuntimeException( 'Stale target: expected_state_token does not match current site state.' );
			}
			$context['expected_prewrite_fingerprint'] = $current;
		}
		return $this->registry->execute( $action, $payload, $context );
	}

	/**
	 * Find catalog candidates for a product anchor by exact SKU or by name.
	 *
	 * @param array $anchor       Product snapshot or restore payload with a sku or name.
	 * @param array $read_context Authorized read context.
	 * @return array<int, array>|null Candidate snapshots, or null when the anchor has neither SKU nor name.
	 */
	private function management_product_candidates( array $anchor, array $read_context ): ?array {
		$sku  = isset( $anchor['sku'] ) && is_string( $anchor['sku'] ) ? trim( $anchor['sku'] ) : '';
		$name = isset( $anchor['name'] ) && is_string( $anchor['name'] ) ? trim( $anchor['name'] ) : '';
		if ( '' !== $sku ) {
			$params = array(
				'sku'      => $sku,
				'per_page' => 100,
			);
		} elseif ( '' !== $name ) {
			$params = array(
				'search'   => $name,
				'per_page' => 100,
			);
		} else {
			return null;
		}
		$observed = $this->registry->execute( 'woocommerce.product.list', $params, $read_context );
		$items    = $observed['products'] ?? null;
		if ( ! is_array( $items ) ) {
			return null;
		}
		if ( '' !== $sku ) {
			$exact = array();
			foreach ( $items as $item ) {
				if ( is_array( $item ) && ( $item['sku'] ?? null ) === $sku ) {
					$exact[] = $item;
				}
			}
			return $exact;
		}
		return $items;
	}

	/** Check that the public site still returns a nonempty HTTP 200 response. */
	private function management_health(): bool {
		$response = wp_safe_remote_get(
			home_url( '/' ),
			array(
				'timeout'             => 5,
				'redirection'         => 0,
				'limit_response_size' => 8192,
				'headers'             => array( 'Cache-Control' => 'no-cache' ),
			)
		);
		return ! is_wp_error( $response ) && 200 === wp_remote_retrieve_response_code( $response ) &&
			'' !== trim( wp_remote_retrieve_body( $response ) );
	}
}
