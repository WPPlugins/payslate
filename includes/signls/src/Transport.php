<?php
/**
 * Acknowledged Signls delivery transport.
 *
 * @package signls-sdk
 * @license GPL-3.0-or-later
 */

namespace Signls\Sdk\V1;

defined( 'ABSPATH' ) || exit;

final class Transport {

	private const DEFAULT_ENDPOINT = 'https://signls.dev';

	private const SDK_VERSION = '1.1.18';

	/** A second sequence conflict this soon after a resync means two installs share one credential. */
	private const SHARED_CREDENTIAL_WINDOW = 1800;

	private const CLOCK_SKEW_SECONDS = 300;

	private const QUARANTINE_CLASSES = array(
		'invalid_json',
		'invalid_schema',
		'invalid_bounds',
		'contract_violation',
		'payload_too_large',
		'unknown_product',
	);

	/** @var StateStore */
	private $state;

	/** @var Identity */
	private $identity;

	/** @var SiteIdentity */
	private $site_identity;

	public function __construct( StateStore $state, Identity $identity, SiteIdentity $site_identity ) {
		$this->state         = $state;
		$this->identity      = $identity;
		$this->site_identity = $site_identity;
	}

	public static function version(): string {
		return self::SDK_VERSION;
	}

	/** @return array<string, mixed>|null */
	public function prepare( ProductAdapterInterface $adapter ) {
		if ( '' === $this->identity->device_id() ) {
			return self::storage_failure();
		}
		$revision = $this->payload_revision( $adapter );
		$pending  = $this->reconcile_pending_identity( $adapter, $revision );
		if ( '' === $pending || '' === (string) $this->state->scalar( 'pending_quarantine_class', '' ) ) {
			return null;
		}

		$probe_at = (int) $this->state->scalar( 'pending_quarantine_probe_at', 0 );
		if ( $probe_at <= time() ) {
			return null;
		}

		return array(
			'ok'          => false,
			'class'       => Sanitizer::slug( $this->state->get( 'pending_quarantine_class', '' ), 48, 'contract_violation' ),
			'status'      => (int) $this->state->scalar( 'pending_quarantine_status', 0 ),
			'permanent'   => true,
			'quarantined' => true,
		);
	}

	public function has_compatible_pending( ProductAdapterInterface $adapter ): bool {
		return '' !== $this->reconcile_pending_identity( $adapter, $this->payload_revision( $adapter ) );
	}

	/**
	 * @param array<string, mixed> $payload Collected snapshot.
	 * @return array<string, mixed>
	 */
	public function deliver( ProductAdapterInterface $adapter, array $payload ): array {
		if ( '' === $this->identity->device_id() ) {
			return self::storage_failure();
		}
		if ( 2 === (int) ( $adapter->contract()['snapshot_schema_version'] ?? 1 ) && '' === $this->site_identity->site_id() ) {
			return self::storage_failure();
		}
		$started = time();
		$this->state->set( 'last_attempt_started_at', $started );

		if ( '' === (string) $this->state->scalar( 'credential_id', '' ) ) {
			$enrollment = $this->enroll( $adapter, false );
			if ( ! $enrollment['ok'] ) {
				return $this->finish( $enrollment );
			}
		}

		$result = $this->snapshot( $adapter, $payload, false, false );
		if ( 'stale_timestamp' === $result['class'] && empty( $result['quarantined'] ) && is_int( $result['server_time'] ?? null ) ) {
			$server_time  = (int) $result['server_time'];
			$clear_future = $this->pending_observed_at_is_future( $server_time );
			if ( $this->state->apply_clock_correction( $server_time - time(), $clear_future ) ) {
				$result = $this->snapshot( $adapter, $payload, true, false );
			}
		}
		return $this->finish( $result );
	}

	public static function retry_delay( int $attempt ): int {
		$delays = array( 900, 3600, 14400, 43200, 86400 );
		return $delays[ min( max( 0, $attempt ), count( $delays ) - 1 ) ];
	}

	/** @return array<string, mixed> */
	private function enroll( ProductAdapterInterface $adapter, bool $clock_retry ): array {
		$body = array(
			'schema_version' => 1,
			'sdk_version'    => self::SDK_VERSION,
			'product'        => $adapter->product_slug(),
			'install_id'     => $adapter->install_id(),
			'device_id'      => $this->identity->device_id(),
			'timestamp'      => time() + (int) $this->state->scalar( 'clock_offset', 0 ),
		);
		if ( '' === $body['device_id'] ) {
			return self::storage_failure();
		}
		$encoded = wp_json_encode( $body );
		if ( ! is_string( $encoded ) ) {
			return array(
				'ok'        => false,
				'class'     => 'invalid_payload',
				'status'    => 0,
				'permanent' => true,
			);
		}
		$response = $this->post( '/signals/v2/enroll', $encoded, array() );
		if ( 'stale_timestamp' === $response['class'] && ! $clock_retry && is_numeric( $response['data']['server_time'] ?? null ) ) {
			$this->state->set( 'clock_offset', (int) $response['data']['server_time'] - time() );
			return $this->enroll( $adapter, true );
		}
		if ( ! $response['ok'] ) {
			return $response;
		}

		$data = $response['data'] ?? array();
		if ( ! isset( $data['credential_id'], $data['credential_secret'], $data['key_id'], $data['server_time'] ) || ! is_string( $data['credential_id'] ) || ! is_string( $data['credential_secret'] ) || ! is_string( $data['key_id'] ) || ! is_numeric( $data['server_time'] ) ) {
			return array(
				'ok'        => false,
				'class'     => 'invalid_response',
				'status'    => $response['status'],
				'permanent' => true,
			);
		}

		$saved = $this->state->set_many(
			array(
				'credential_id'     => substr( $data['credential_id'], 0, 64 ),
				'credential_secret' => substr( $data['credential_secret'], 0, 128 ),
				'credential_key_id' => substr( $data['key_id'], 0, 48 ),
				'clock_offset'      => (int) $data['server_time'] - time(),
			)
		);
		if ( ! $saved ) {
			return self::storage_failure();
		}
		return array(
			'ok'        => true,
			'class'     => 'enrolled',
			'status'    => $response['status'],
			'permanent' => false,
		);
	}

	/**
	 * @param array<string, mixed> $payload Collected snapshot.
	 * @return array<string, mixed>
	 */
	private function snapshot( ProductAdapterInterface $adapter, array $payload, bool $clock_retry, bool $sequence_retry ): array {
		$contract       = $adapter->contract();
		$schema_version = isset( $contract['snapshot_schema_version'] ) ? (int) $contract['snapshot_schema_version'] : 1;
		$schema_version = 2 === $schema_version ? 2 : 1;
		$profile        = 2 === $schema_version && isset( $contract['observation_profile'] ) ? Sanitizer::slug( $contract['observation_profile'], 48 ) : '';
		$revision       = $this->payload_revision( $adapter );
		$pending        = $this->reconcile_pending_identity( $adapter, $revision );
		$timestamp      = time() + (int) $this->state->scalar( 'clock_offset', 0 );
		if ( '' === $pending ) {
			$sequence = max( 1, (int) $this->state->scalar( 'last_acknowledged_sequence', 0 ) + 1 );
			$body     = array(
				'schema_version' => $schema_version,
				'sdk_version'    => self::SDK_VERSION,
				'product'        => $adapter->product_slug(),
				'device_id'      => $this->identity->device_id(),
				'install_id'     => $adapter->install_id(),
			);
			if ( 2 === $schema_version ) {
				$body['site_id']             = $this->site_identity->site_id();
				$body['observation_profile'] = $profile;
			}
			if ( '' === $body['device_id'] || '' === ( $body['site_id'] ?? null ) ) {
				return self::storage_failure();
			}
			$body['sequence']    = $sequence;
			$body['observed_at'] = $timestamp;
			$body['payload']     = $payload;
			$pending             = (string) wp_json_encode( $body );
			$saved               = $this->state->set_many(
				array(
					'pending_sequence'         => $sequence,
					'pending_body'             => $pending,
					'pending_body_hash'        => hash( 'sha256', $pending ),
					'pending_sdk_version'      => self::SDK_VERSION,
					'pending_product_version'  => $adapter->product_version(),
					'pending_payload_revision' => $revision,
				)
			);
			if ( ! $saved ) {
				return self::storage_failure();
			}
		}

		$was_quarantined = '' !== (string) $this->state->scalar( 'pending_quarantine_class', '' );
		if ( $was_quarantined ) {
			$this->state->set( 'pending_quarantine_probe_at', time() + DAY_IN_SECONDS + random_int( 0, 3600 ) );
		}

		$secret = self::base64url_decode( (string) $this->state->scalar( 'credential_secret', '' ) );
		if ( false === $secret || 32 !== strlen( $secret ) ) {
			return array(
				'ok'        => false,
				'class'     => 'invalid_credential',
				'status'    => 0,
				'permanent' => false,
			);
		}
		$signature = self::base64url( hash_hmac( 'sha256', $timestamp . "\n" . hash( 'sha256', $pending ), $secret, true ) );
		$response  = $this->post(
			'/signals/v2/snapshot',
			$pending,
			array(
				'X-Signls-Credential' => (string) $this->state->scalar( 'credential_id', '' ),
				'X-Signls-Timestamp'  => (string) $timestamp,
				'X-Signls-Signature'  => 'v1=' . $signature,
			)
		);

		if ( $response['ok'] ) {
			$data     = $response['data'] ?? array();
			$sequence = (int) $this->state->scalar( 'pending_sequence', 0 );
			if ( empty( $data['accepted'] ) || ! is_numeric( $data['sequence'] ?? null ) || (int) $data['sequence'] !== $sequence ) {
				$result = array(
					'ok'        => false,
					'class'     => 'invalid_response',
					'status'    => $response['status'],
					'permanent' => true,
				);
				if ( $was_quarantined ) {
					$result['quarantined'] = true;
				}
				return $result;
			}
			if ( ! $this->state->acknowledge( $sequence, is_numeric( $data['received_at'] ?? null ) ? (int) $data['received_at'] : time() ) ) {
				return self::storage_failure();
			}
			return array(
				'ok'        => true,
				'class'     => ! empty( $data['duplicate'] ) ? 'duplicate' : 'accepted',
				'status'    => $response['status'],
				'permanent' => false,
			);
		}

		if ( 'stale_timestamp' === $response['class'] && ! $clock_retry && isset( $response['data']['server_time'] ) && is_int( $response['data']['server_time'] ) && $response['data']['server_time'] > 0 ) {
			$response['server_time'] = (int) $response['data']['server_time'];
		}
		if ( 'sequence_conflict' === $response['class'] ) {
			$response['permanent'] = false;
			$now                   = time();
			// A conflict while the post-upgrade re-key is unverified: this install may be a clone made
			// before the upgrade that kept production's credential. Separate it now.
			if ( $this->identity->rekey_unverified() && ! $sequence_retry ) {
				if ( $this->identity->rotation_allowed() ) {
					if ( '' === $this->identity->rotate_device( 'clone_suspected_after_rekey' ) ) {
						return self::storage_failure();
					}
					$response['rotated'] = true;
					return $response;
				}
				$this->state->delete_keys( array( 'rekey_unverified_at' ) );
			}
			// A second conflict shortly after a resync: two installs are sending on one credential.
			$last_resync = (int) $this->state->scalar( 'sequence_resync_at', 0 );
			if ( ! $sequence_retry && $last_resync > 0 && $now - $last_resync <= self::SHARED_CREDENTIAL_WINDOW && $this->identity->rotation_allowed() ) {
				if ( '' === $this->identity->rotate_device( 'credential_shared' ) ) {
					return self::storage_failure();
				}
				$response['rotated'] = true;
				return $response;
			}
			$expected = isset( $response['data']['expected_sequence'] ) && is_int( $response['data']['expected_sequence'] ) ? $response['data']['expected_sequence'] : 0;
			if ( ! $sequence_retry && $expected > 0 ) {
				$old_body = json_decode( $pending );
				if ( ! is_object( $old_body ) || ! isset( $old_body->payload ) || ! is_object( $old_body->payload ) || array() === get_object_vars( $old_body->payload ) ) {
					return $this->quarantine(
						array(
							'ok'        => false,
							'class'     => 'invalid_payload',
							'status'    => 0,
							'permanent' => true,
						)
					);
				}
				if ( $this->state->reconcile_sequence( $expected ) ) {
					$this->state->set( 'sequence_resync_at', $now );
					return $this->snapshot( $adapter, get_object_vars( $old_body->payload ), $clock_retry, true );
				}
			}
		}
		if ( ! empty( $response['permanent'] ) && in_array( $response['class'], self::QUARANTINE_CLASSES, true ) ) {
			return $this->quarantine( $response );
		}
		if ( $was_quarantined ) {
			$response['quarantined'] = true;
		}
		return $response;
	}

	/** @return array<string, mixed> */
	private static function storage_failure(): array {
		return array(
			'ok'        => false,
			'class'     => 'storage_failure',
			'status'    => 0,
			'permanent' => false,
		);
	}

	/**
	 * @param array<string, string> $headers Request headers.
	 * @return array{ok:bool,class:string,status:int,data?:array<mixed>,permanent:bool}
	 */
	private function post( string $path, string $body, array $headers ): array {
		$endpoint = $this->endpoint();
		if ( '' === $endpoint ) {
			return array(
				'ok'        => false,
				'class'     => 'invalid_endpoint',
				'status'    => 0,
				'permanent' => true,
			);
		}

		$headers['Content-Type'] = 'application/json';
		$response                = wp_remote_post(
			$endpoint . $path,
			array(
				'body'        => $body,
				'headers'     => $headers,
				'timeout'     => 10,
				'redirection' => 0,
				'blocking'    => true,
			)
		);

		if ( is_wp_error( $response ) ) {
			$error_code = $response->get_error_code();
			$error_code = is_scalar( $error_code ) ? substr( (string) $error_code, 0, 191 ) : '';
			return array(
				'ok'        => false,
				'class'     => self::transport_class( $error_code ),
				'status'    => 0,
				'permanent' => false,
			);
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		$raw    = (string) wp_remote_retrieve_body( $response );
		$data   = json_decode( $raw, true );
		$data   = is_array( $data ) ? $data : array();
		if ( in_array( $status, array( 200, 201, 202 ), true ) ) {
			return array(
				'ok'        => true,
				'class'     => 'success',
				'status'    => $status,
				'data'      => $data,
				'permanent' => false,
			);
		}

		$code      = Sanitizer::slug( isset( $data['code'] ) ? $data['code'] : '', 48, 'http_' . $status );
		$transient = in_array( $status, array( 408, 425, 429 ), true ) || $status >= 500;
		return array(
			'ok'        => false,
			'class'     => $code,
			'status'    => $status,
			'data'      => $data,
			'permanent' => ! $transient,
		);
	}

	private function endpoint(): string {
		$endpoint = self::DEFAULT_ENDPOINT;
		if ( function_exists( 'apply_filters' ) ) {
			$endpoint = (string) apply_filters( 'signls_sdk_v1_endpoint', $endpoint, $this->state->product() );
		}
		$endpoint = untrailingslashit( $endpoint );
		$parts    = wp_parse_url( $endpoint );
		$host     = isset( $parts['host'] ) ? strtolower( $parts['host'] ) : '';
		$scheme   = isset( $parts['scheme'] ) ? strtolower( $parts['scheme'] ) : '';
		$local    = 'localhost' === $host || '.test' === substr( $host, -5 );
		return ( 'https' === $scheme || ( 'http' === $scheme && $local ) ) ? $endpoint : '';
	}

	/**
	 * @param array<string, mixed> $result Delivery result.
	 * @return array<string, mixed>
	 */
	private function finish( array $result ): array {
		$values = array(
			'last_attempt_finished_at' => time(),
			'last_http_status'         => is_int( $result['status'] ?? null ) ? $result['status'] : 0,
		);
		if ( $result['ok'] ) {
			$this->state->delete_keys( array( 'failure_class', 'next_retry_at' ) );
			$this->state->set_many( $values );
			return $result;
		}
		$values['failure_class'] = Sanitizer::slug( isset( $result['class'] ) ? $result['class'] : '', 48, 'unknown' );
		if ( ! empty( $result['quarantined'] ) ) {
			$values['retry_attempt'] = 0;
			$this->state->delete_keys( array( 'next_retry_at' ) );
			$this->state->set_many( $values );
			return $result;
		}
		$attempt                 = (int) $this->state->scalar( 'retry_attempt', 0 );
		$values['retry_attempt'] = $attempt + 1;
		if ( in_array( $values['failure_class'], array( 'invalid_credential', 'device_already_enrolled' ), true ) ) {
			if ( $this->identity->rotation_allowed() ) {
				if ( '' === $this->identity->rotate_device( $values['failure_class'] ) ) {
					return self::storage_failure();
				}
			}
			$result['permanent'] = false;
		}
		if ( ! empty( $result['rotated'] ) ) {
			// The device was just rotated; the next run enrolls afresh. Do not keep a stale retry schedule.
			$values['retry_attempt'] = 0;
		}
		if ( empty( $result['permanent'] ) ) {
			$values['next_retry_at'] = time() + self::retry_delay( $attempt ) + random_int( 0, 300 );
		}
		$this->state->set_many( $values );
		return $result;
	}

	private function payload_revision( ProductAdapterInterface $adapter ): int {
		$contract = $adapter->contract();
		$revision = isset( $contract['snapshot_payload_revision'] ) ? (int) $contract['snapshot_payload_revision'] : 1;
		return $revision > 0 ? $revision : 1;
	}

	private function pending_observed_at_is_future( int $server_time ): bool {
		$pending = json_decode( (string) $this->state->scalar( 'pending_body', '' ), true );
		return is_array( $pending )
			&& isset( $pending['observed_at'] )
			&& is_int( $pending['observed_at'] )
			&& $pending['observed_at'] > $server_time + self::CLOCK_SKEW_SECONDS;
	}

	private function reconcile_pending_identity( ProductAdapterInterface $adapter, int $revision ): string {
		$pending = (string) $this->state->scalar( 'pending_body', '' );
		if ( '' === $pending ) {
			return '';
		}
		if (
			self::SDK_VERSION !== (string) $this->state->scalar( 'pending_sdk_version', '' )
			|| $adapter->product_version() !== (string) $this->state->scalar( 'pending_product_version', '' )
			|| $revision !== (int) $this->state->scalar( 'pending_payload_revision', 1 )
		) {
			$this->state->clear_pending();
			return '';
		}
		return $pending;
	}

	/**
	 * @param array<string, mixed> $response Delivery result.
	 * @return array<string, mixed>
	 */
	private function quarantine( array $response ): array {
		$now      = time();
		$probe_at = (int) $this->state->scalar( 'pending_quarantine_probe_at', 0 );
		if ( $probe_at <= $now ) {
			$probe_at = $now + DAY_IN_SECONDS + random_int( 0, 3600 );
		}
		$quarantined_at = (int) $this->state->scalar( 'pending_quarantined_at', 0 );
		$this->state->set_many(
			array(
				'pending_quarantine_class'    => Sanitizer::slug( $response['class'], 48, 'contract_violation' ),
				'pending_quarantine_status'   => is_int( $response['status'] ?? null ) ? $response['status'] : 0,
				'pending_quarantined_at'      => $quarantined_at > 0 ? $quarantined_at : $now,
				'pending_quarantine_probe_at' => $probe_at,
				'retry_attempt'               => 0,
			)
		);
		$this->state->delete_keys( array( 'next_retry_at' ) );
		$response['permanent']   = true;
		$response['quarantined'] = true;
		return $response;
	}

	private static function transport_class( string $code ): string {
		$code = strtolower( $code );
		if ( false !== strpos( $code, 'resolve' ) || false !== strpos( $code, 'dns' ) ) {
			return 'transport_dns';
		}
		if ( false !== strpos( $code, 'ssl' ) || false !== strpos( $code, 'tls' ) ) {
			return 'transport_tls';
		}
		if ( false !== strpos( $code, 'timeout' ) ) {
			return 'transport_timeout';
		}
		return 'transport_connect';
	}

	private static function base64url( string $value ): string {
		return rtrim( strtr( base64_encode( $value ), '+/', '-_' ), '=' );
	}

	/** @return string|false */
	private static function base64url_decode( string $value ) {
		if ( '' === $value || 1 !== preg_match( '/^[A-Za-z0-9_-]+$/', $value ) ) {
			return false;
		}
		$padding = ( 4 - strlen( $value ) % 4 ) % 4;
		return base64_decode( strtr( $value, '-_', '+/' ) . str_repeat( '=', $padding ), true );
	}
}
