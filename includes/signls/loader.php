<?php
/**
 * Collision-safe loader for vendored Signls SDK copies.
 *
 * @package signls-sdk
 * @license GPL-3.0-or-later
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'Signls_Sdk_Loader', false ) ) {
	final class Signls_Sdk_Loader {

		/** @var array<string, array{version:string, bootstrap:string}> */
		private static $candidates = array();

		/** @var array<string, array<string, mixed>> */
		private static $descriptors = array();

		/** @var bool */
		private static $booted = false;

		/** @var bool */
		private static $hooked = false;

		/**
		 * @param mixed $version SDK version.
		 * @param mixed $bootstrap SDK entry point.
		 * @param mixed $minimum_php Minimum PHP version.
		 * @return void
		 */
		public static function add_candidate( $version, $bootstrap, $minimum_php = '7.4.0' ) {
			if ( ! is_string( $version ) || ! is_string( $bootstrap ) || ! is_string( $minimum_php ) ) {
				return;
			}

			if ( ! is_file( $bootstrap ) || version_compare( PHP_VERSION, $minimum_php, '<' ) ) {
				return;
			}

			self::$candidates[ $version . '|' . $bootstrap ] = array(
				'version'   => $version,
				'bootstrap' => $bootstrap,
			);
		}

		/**
		 * @param array<string, mixed> $descriptor Product registration.
		 * @return bool
		 */
		public static function register( array $descriptor ) {
			$product = is_scalar( $descriptor['product_slug'] ?? null ) ? (string) $descriptor['product_slug'] : '';
			if ( ! preg_match( '/^[a-z0-9][a-z0-9-]{1,63}$/', $product ) ) {
				return false;
			}

			self::$descriptors[ $product ] = $descriptor;
			if ( self::$booted ) {
				return self::boot_descriptor( $descriptor );
			}
			self::schedule_boot();
			return true;
		}

		/** @return void */
		public static function boot() {
			if ( self::$booted ) {
				return;
			}

			self::$booted = true;
			$candidate    = self::best_candidate();
			if ( null === $candidate ) {
				return;
			}

			if ( ! self::require_file( $candidate['bootstrap'] ) ) {
				return;
			}
			if ( ! class_exists( 'Signls\\Sdk\\V1\\Runtime' ) ) {
				return;
			}

			foreach ( self::$descriptors as $descriptor ) {
				self::boot_descriptor( $descriptor );
			}
		}

		/** @return string|null */
		public static function selected_version() {
			$candidate = self::best_candidate();
			return null === $candidate ? null : $candidate['version'];
		}

		/** @return void */
		private static function schedule_boot() {
			if ( self::$booted ) {
				return;
			}

			if ( function_exists( 'did_action' ) && did_action( 'plugins_loaded' ) ) {
				self::boot();
				return;
			}

			if ( ! self::$hooked && function_exists( 'add_action' ) ) {
				self::$hooked = true;
				add_action( 'plugins_loaded', array( __CLASS__, 'boot' ), PHP_INT_MAX );
			}
		}

		/** @return array{version:string, bootstrap:string}|null */
		private static function best_candidate() {
			if ( empty( self::$candidates ) ) {
				return null;
			}

			$candidates = array_values( self::$candidates );
			usort(
				$candidates,
				static function ( $left, $right ) {
					return version_compare( $right['version'], $left['version'] );
				}
			);

			return $candidates[0];
		}

		/**
		 * @param array<string, mixed> $descriptor Product registration.
		 * @return bool
		 */
		private static function boot_descriptor( array $descriptor ) {
			try {
				$adapter_file = is_scalar( $descriptor['adapter_file'] ?? null ) ? (string) $descriptor['adapter_file'] : '';
				if ( '' !== $adapter_file && ! self::require_file( $adapter_file ) ) {
					return false;
				}
				return \Signls\Sdk\V1\Runtime::boot( $descriptor );
			} catch ( \Throwable $error ) {
				// A product's observations must never break the host plugin.
				return false;
			}
		}

		/**
		 * @param mixed $path Local PHP file.
		 * @return bool
		 */
		private static function require_file( $path ) {
			if ( ! is_string( $path ) || ! is_file( $path ) ) {
				return false;
			}
			set_error_handler( // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_set_error_handler -- Contain a transient missing-file warning during plugin replacement.
				static function ( $severity, $message ) use ( $path ) {
					return E_WARNING === $severity && false !== strpos( $message, $path );
				}
			);
			try {
				require_once $path;
				return true;
			} catch ( \Throwable $error ) {
				return false;
			} finally {
				restore_error_handler();
			}
		}
	}
}

require_once __DIR__ . '/bridge-1-1-5.php';
require_once __DIR__ . '/bridge-1-1-6.php';
require_once __DIR__ . '/bridge-1-1-7.php';

Signls_Sdk_Loader::add_candidate( '1.1.18', __DIR__ . '/sdk.php', '7.4.0' );
