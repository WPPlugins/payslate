<?php
/**
 * Stable installation and rotating device identity.
 *
 * The device rotates only when the stored-origin fingerprint changes (a real
 * migration or clone), at most once per 24 hours, or when the server proves a
 * credential is shared. Upgrades re-key the stored fingerprint without rotating.
 *
 * @package signls-sdk
 * @license GPL-3.0-or-later
 */

namespace Signls\Sdk\V1;

defined( 'ABSPATH' ) || exit;

final class Identity {

	public const ORIGIN_VERSION = SiteIdentity::ORIGIN_VERSION;

	private const ROTATION_INTERVAL = DAY_IN_SECONDS;

	/** @var StateStore */
	private $state;

	public function __construct( StateStore $state ) {
		$this->state = $state;
	}

	public function device_id(): string {
		$current_origin = $this->origin_fingerprint();
		if ( '' === $current_origin ) {
			return '';
		}
		$before         = $this->state->all();
		$stored_origin  = ( is_string( $before['origin_fingerprint'] ?? null ) ? $before['origin_fingerprint'] : '' );
		$stored_version = ( is_numeric( $before['origin_fingerprint_version'] ?? null ) ? (int) $before['origin_fingerprint_version'] : 0 );
		$device_id      = ( is_string( $before['device_id'] ?? null ) ? $before['device_id'] : '' );

		if ( ! self::valid_uuid( $device_id ) ) {
			return $this->replace_device( $before, $current_origin, '' );
		}

		if ( '' === $stored_origin || $stored_version < self::ORIGIN_VERSION ) {
			$after                               = $before;
			$after['origin_fingerprint']         = $current_origin;
			$after['origin_fingerprint_version'] = self::ORIGIN_VERSION;
			if ( '' !== $stored_origin ) {
				$legacy = $this->legacy_origin_fingerprint();
				if ( '' === $legacy ) {
					return '';
				}
				if ( ! hash_equals( $stored_origin, $legacy ) ) {
					$after['rekey_unverified_at'] = time();
				}
			}
			return $this->state->commit( $before, $after ) ? $device_id : '';
		}

		if ( ! hash_equals( $stored_origin, $current_origin ) ) {
			if ( time() - ( is_numeric( $before['last_device_rotation_at'] ?? null ) ? (int) $before['last_device_rotation_at'] : 0 ) >= self::ROTATION_INTERVAL ) {
				return $this->replace_device( $before, $current_origin, 'origin_changed' );
			}
			$after                               = $before;
			$after['rotation_suppressed_at']     = time();
			$after['rotation_suppressed_reason'] = 'origin_changed';
			if ( ! $this->state->commit( $before, $after ) ) {
				return '';
			}
			$this->notify( 'signls_sdk_v1_identity_rotation_suppressed', 'origin_changed', $stored_origin, $current_origin );
		}

		return $device_id;
	}

	public function rotation_allowed(): bool {
		return time() - (int) $this->state->scalar( 'last_device_rotation_at', 0 ) >= self::ROTATION_INTERVAL;
	}

	public function rekey_unverified(): bool {
		return (int) $this->state->scalar( 'rekey_unverified_at', 0 ) > 0;
	}

	public function rotate_device( string $reason = 'manual' ): string {
		$origin = $this->origin_fingerprint();
		return '' === $origin ? '' : $this->replace_device( $this->state->all(), $origin, Sanitizer::slug( $reason, 48, 'manual' ) );
	}

	/** @param array<string, mixed> $before Expected device state. */
	private function replace_device( array $before, string $origin, string $reason ): string {
		$after                               = array_diff_key( $before, array_flip( self::credential_keys() ) );
		$after['device_id']                  = self::uuid4();
		$after['origin_fingerprint']         = $origin;
		$after['origin_fingerprint_version'] = self::ORIGIN_VERSION;
		if ( '' !== $reason ) {
			$after['last_device_rotation_at']     = time();
			$after['last_device_rotation_reason'] = $reason;
			$after['device_rotation_count']       = ( is_numeric( $before['device_rotation_count'] ?? null ) ? (int) $before['device_rotation_count'] : 0 ) + 1;
		}
		$winner = null;
		if ( ! $this->state->commit( $before, $after, $winner ) ) {
			if ( is_array( $winner )
				&& ( $winner['consent_status'] ?? null ) === ( $before['consent_status'] ?? null )
				&& ( $winner['origin_fingerprint'] ?? null ) === $origin
				&& ( $winner['origin_fingerprint_version'] ?? null ) === self::ORIGIN_VERSION
				&& is_string( $winner['device_id'] ?? null )
				&& ( $before['device_id'] ?? null ) !== $winner['device_id']
				&& self::valid_uuid( $winner['device_id'] ) ) {
				return $winner['device_id'];
			}
			return '';
		}
		if ( '' !== $reason ) {
			$this->notify( 'signls_sdk_v1_identity_rotated', $reason, ( is_string( $before['origin_fingerprint'] ?? null ) ? $before['origin_fingerprint'] : '' ), $origin );
		}
		return $after['device_id'];
	}

	/** @return list<string> */
	private static function credential_keys(): array {
		return array_merge(
			array(
				'credential_id',
				'credential_secret',
				'credential_key_id',
				'last_acknowledged_sequence',
				'last_acknowledged_at',
				'last_success_at',
				'last_attempt_started_at',
				'last_attempt_finished_at',
				'last_http_status',
				'retry_attempt',
				'clock_offset',
				'rekey_unverified_at',
				'sequence_resync_at',
				'rotation_suppressed_at',
				'rotation_suppressed_reason',
			),
			StateStore::pending_keys()
		);
	}

	public function clear_credential(): void {
		$this->state->delete_keys( self::credential_keys() );
	}

	public function forget_device(): void {
		$this->state->delete_keys( array_merge( self::credential_keys(), array( 'device_id', 'origin_fingerprint', 'origin_fingerprint_version' ) ) );
	}

	/**
	 * Version-2 fingerprint: site origin (stored home option) plus the table prefix.
	 */
	public function origin_fingerprint(): string {
		return $this->fingerprint( ( new SiteIdentity() )->origin_fingerprint() );
	}

	/**
	 * Version-1 fingerprint as SDK 1.1.11 and 1.1.12 stored it; used only during the upgrade re-key.
	 */
	public function legacy_origin_fingerprint(): string {
		return $this->fingerprint( ( new SiteIdentity() )->legacy_origin_fingerprint() );
	}

	private function fingerprint( string $site_origin ): string {
		if ( '' === $site_origin || ! function_exists( 'wp_salt' ) ) {
			return '';
		}
		$salt = (string) wp_salt( 'auth' );
		if ( '' === $salt ) {
			return '';
		}
		global $wpdb;
		$prefix = isset( $wpdb->prefix ) ? (string) $wpdb->prefix : 'wp_';
		return hash_hmac( 'sha256', $site_origin . '|' . $prefix, $salt );
	}

	/**
	 * Notify observers of an identity transition.
	 *
	 * @param non-empty-string $hook Fixed identity event hook.
	 */
	private function notify( string $hook, string $reason, string $old_fingerprint, string $new_fingerprint ): void {
		if ( function_exists( 'do_action' ) ) {
			if ( 'signls_sdk_v1_identity_rotated' === $hook ) {
				do_action( 'signls_sdk_v1_identity_rotated', $this->state->product(), $reason, substr( $old_fingerprint, 0, 12 ), substr( $new_fingerprint, 0, 12 ) );
			} else {
				do_action( 'signls_sdk_v1_identity_rotation_suppressed', $this->state->product(), $reason, substr( $old_fingerprint, 0, 12 ), substr( $new_fingerprint, 0, 12 ) );
			}
		}
	}

	private static function uuid4(): string {
		$bytes    = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
		$hex      = bin2hex( $bytes );
		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20 );
	}

	private static function valid_uuid( string $value ): bool {
		return 1 === preg_match( '/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/', $value );
	}
}
