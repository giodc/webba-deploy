<?php
/**
 * Tests for HMAC OAuth/manifest state and auth reset.
 *
 * @package WebbaDeploy
 */

declare(strict_types=1);

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;
use WebbaDeploy\GitHub\ConnectController;
use WebbaDeploy\GitHub\OAuthState;

final class OAuthStateTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();

		Functions\when( 'wp_salt' )->justReturn( 'test-nonce-salt' );
		Functions\when( 'get_current_user_id' )->justReturn( 7 );
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	public function test_create_and_verify_round_trip(): void {
		$state = OAuthState::create( 'webba_deploy_github_manifest_callback', 7 );

		$result = OAuthState::verify( $state, 'webba_deploy_github_manifest_callback', 7 );

		$this->assertTrue( $result );
	}

	public function test_verify_rejects_empty_state(): void {
		$result = OAuthState::verify( '', 'webba_deploy_github_manifest_callback', 7 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'webba_deploy_state_missing', $result->get_error_code() );
	}

	public function test_verify_rejects_tampered_state(): void {
		Functions\when( 'wp_verify_nonce' )->justReturn( false );

		$state = OAuthState::create( 'webba_deploy_github_manifest_callback', 7 );
		$bad   = substr( $state, 0, -4 ) . 'XXXX';

		$result = OAuthState::verify( $bad, 'webba_deploy_github_manifest_callback', 7 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'webba_deploy_state_invalid', $result->get_error_code() );
	}

	public function test_verify_rejects_wrong_user(): void {
		$state = OAuthState::create( 'webba_deploy_github_manifest_callback', 7 );

		$result = OAuthState::verify( $state, 'webba_deploy_github_manifest_callback', 99 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'webba_deploy_state_user', $result->get_error_code() );
	}

	public function test_verify_rejects_wrong_action(): void {
		$state = OAuthState::create( 'webba_deploy_github_manifest_callback', 7 );

		$result = OAuthState::verify( $state, 'webba_deploy_github_connect', 7 );

		$this->assertInstanceOf( \WP_Error::class, $result );
		$this->assertSame( 'webba_deploy_state_invalid', $result->get_error_code() );
	}

	public function test_verify_accepts_legacy_wordpress_nonce(): void {
		Functions\expect( 'wp_verify_nonce' )
			->once()
			->with( 'abc123nonce', 'webba_deploy_github_connect' )
			->andReturn( 1 );

		// Non-HMAC-looking token falls through to wp_verify_nonce.
		$result = OAuthState::verify( 'abc123nonce', 'webba_deploy_github_connect', 7 );

		$this->assertTrue( $result );
	}

	public function test_reset_authentication_clears_stored_options_and_state(): void {
		Functions\when( 'get_option' )->justReturn( null );

		$deleted_options    = array();
		$deleted_transients = array();

		Functions\when( 'delete_option' )->alias(
			static function ( $key ) use ( &$deleted_options ): void {
				$deleted_options[] = $key;
			}
		);

		Functions\when( 'delete_transient' )->alias(
			static function ( $key ) use ( &$deleted_transients ): void {
				$deleted_transients[] = $key;
			}
		);

		( new ConnectController() )->reset_authentication();

		$this->assertSame(
			array( 'webba_deploy_github', 'webba_deploy_github_app_credentials' ),
			$deleted_options
		);

		$this->assertSame(
			array( 'webba_deploy_github_manifest_7', 'webba_deploy_github_state_7' ),
			$deleted_transients
		);
	}
}
