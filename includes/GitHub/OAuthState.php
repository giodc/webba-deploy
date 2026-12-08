<?php
/**
 * Long-lived signed OAuth / manifest state tokens.
 *
 * @package WebbaDeploy
 */

declare(strict_types=1);

namespace WebbaDeploy\GitHub;

/**
 * HMAC state that survives object-cache flushes and outlives a single WP nonce tick.
 *
 * Format (base64url): user_id|unix_ts|action|hmac_sha256
 */
class OAuthState {

	/**
	 * How long a setup/install round-trip may take (GitHub App UI can be slow).
	 */
	private const TTL = 6 * HOUR_IN_SECONDS;

	/**
	 * Create a signed state for the given action and current (or given) user.
	 *
	 * @param string   $action  Action name (must match on verify).
	 * @param int|null $user_id User ID; defaults to current user.
	 */
	public static function create( string $action, ?int $user_id = null ): string {
		$user_id = $user_id ?? get_current_user_id();
		$ts      = time();
		$payload = $user_id . '|' . $ts . '|' . $action;
		$sig     = hash_hmac( 'sha256', $payload, self::key() );

		return self::encode( $payload . '|' . $sig );
	}

	/**
	 * Verify a state token.
	 *
	 * Accepts current HMAC tokens and, for one-release compatibility, WordPress
	 * nonces created before this helper existed.
	 *
	 * @param string   $state   State from the query string.
	 * @param string   $action  Expected action name.
	 * @param int|null $user_id Expected user; defaults to current user.
	 * @return true|\WP_Error
	 */
	public static function verify( string $state, string $action, ?int $user_id = null ) {
		if ( '' === $state ) {
			return new \WP_Error(
				'webba_deploy_state_missing',
				__( 'Setup state was missing when returning from GitHub. Click Set up with GitHub again (or Reset GitHub authentication first if this keeps failing).', 'webba-deploy' )
			);
		}

		$user_id = $user_id ?? get_current_user_id();
		$decoded = self::decode( $state );

		if ( null !== $decoded && self::is_hmac_payload( $decoded ) ) {
			return self::verify_hmac_payload( $decoded, $action, $user_id );
		}

		// Legacy: WordPress nonce from earlier 1.0.4 builds / 1.0.3.
		if ( false !== wp_verify_nonce( $state, $action ) ) {
			return true;
		}

		return new \WP_Error(
			'webba_deploy_state_invalid',
			__( 'Invalid or expired setup state. Use Reset GitHub authentication, then try Set up with GitHub again.', 'webba-deploy' )
		);
	}

	/**
	 * Whether a decoded string looks like our HMAC payload.
	 *
	 * @param string $payload Decoded candidate.
	 */
	private static function is_hmac_payload( string $payload ): bool {
		$parts = explode( '|', $payload );

		if ( 4 !== count( $parts ) ) {
			return false;
		}

		return ctype_digit( $parts[0] ) && ctype_digit( $parts[1] ) && '' !== $parts[2] && '' !== $parts[3];
	}

	/**
	 * Validate a decoded HMAC payload.
	 *
	 * @param string $payload Decoded payload string.
	 * @param string $action  Expected action.
	 * @param int    $user_id Expected user ID.
	 * @return true|\WP_Error
	 */
	private static function verify_hmac_payload( string $payload, string $action, int $user_id ) {
		$parts = explode( '|', $payload );

		if ( 4 !== count( $parts ) ) {
			return new \WP_Error(
				'webba_deploy_state_invalid',
				__( 'Invalid or expired setup state. Use Reset GitHub authentication, then try Set up with GitHub again.', 'webba-deploy' )
			);
		}

		list( $uid_raw, $ts_raw, $token_action, $sig ) = $parts;

		$uid = (int) $uid_raw;
		$ts  = (int) $ts_raw;

		$expected_sig = hash_hmac( 'sha256', $uid . '|' . $ts . '|' . $token_action, self::key() );

		if ( ! hash_equals( $expected_sig, $sig ) ) {
			return new \WP_Error(
				'webba_deploy_state_invalid',
				__( 'Invalid or expired setup state. Use Reset GitHub authentication, then try Set up with GitHub again.', 'webba-deploy' )
			);
		}

		if ( $token_action !== $action ) {
			return new \WP_Error(
				'webba_deploy_state_invalid',
				__( 'Invalid or expired setup state. Use Reset GitHub authentication, then try Set up with GitHub again.', 'webba-deploy' )
			);
		}

		if ( $uid !== $user_id || $user_id <= 0 ) {
			return new \WP_Error(
				'webba_deploy_state_user',
				__( 'Setup was started by a different admin user. Finish setup while logged in as the same user, or use Reset GitHub authentication and start again.', 'webba-deploy' )
			);
		}

		if ( $ts < ( time() - self::TTL ) || $ts > ( time() + MINUTE_IN_SECONDS ) ) {
			return new \WP_Error(
				'webba_deploy_state_expired',
				__( 'Setup state expired (valid for 6 hours). Use Reset GitHub authentication if needed, then click Set up with GitHub again.', 'webba-deploy' )
			);
		}

		return true;
	}

	/**
	 * Signing key derived from WordPress salts.
	 */
	private static function key(): string {
		return hash( 'sha256', 'webba-deploy-oauth-state|' . wp_salt( 'nonce' ), true );
	}

	/**
	 * Base64url-encode a string.
	 *
	 * @param string $value Raw value.
	 */
	private static function encode( string $value ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		return rtrim( strtr( base64_encode( $value ), '+/', '-_' ), '=' );
	}

	/**
	 * Base64url-decode a state string.
	 *
	 * @param string $value Encoded value.
	 */
	private static function decode( string $value ): ?string {
		$padded = strtr( $value, '-_', '+/' );
		$mod    = strlen( $padded ) % 4;

		if ( $mod > 0 ) {
			$padded .= str_repeat( '=', 4 - $mod );
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
		$decoded = base64_decode( $padded, true );

		return is_string( $decoded ) && '' !== $decoded ? $decoded : null;
	}
}
