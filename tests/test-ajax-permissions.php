<?php /* phpcs:ignore WordPress.Files.FileName.InvalidClassFileName */
/**
 * Test cases for AJAX request permissions
 *
 * @package Cf_Images
 */

use CF_Images\App\Media;
use CF_Images\App\Settings;

/**
 * Class Test_Ajax_Permissions.
 */
class Test_Ajax_Permissions extends WP_Ajax_UnitTestCase {
	/**
	 * Author user ID.
	 *
	 * @var int
	 */
	private static $author_id;

	/**
	 * Administrator user ID.
	 *
	 * @var int
	 */
	private static $admin_id;

	/**
	 * Runs the routine before setting up all tests
	 *
	 * @param WP_UnitTest_Factory $factory Factory instance.
	 */
	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ) {
		self::$author_id = $factory->user->create( array( 'role' => 'author' ) );
		self::$admin_id  = $factory->user->create( array( 'role' => 'administrator' ) );
	}

	/**
	 * Make the next request come from the selected user, with a valid nonce.
	 *
	 * @param int $user_id User ID.
	 */
	private function act_as( int $user_id ) {
		wp_set_current_user( $user_id );

		$_REQUEST['_ajax_nonce'] = wp_create_nonce( 'cf-images-nonce' );
		$_POST['data']           = array();
	}

	/**
	 * Run an AJAX handler and report if the request went past the permission checks.
	 *
	 * @param callable $handler AJAX handler.
	 *
	 * @return bool
	 */
	private function is_request_allowed( callable $handler ): bool {
		ob_start();

		try {
			$handler();
			ob_end_clean();
		} catch ( WPAjaxDieStopException $e ) {
			return false;
		} catch ( WPAjaxDieContinueException $e ) {
			return true;
		}

		return true;
	}

	/**
	 * Test: author cannot change the plugin settings.
	 *
	 * @covers Settings::ajax_update_settings()
	 */
	public function test_author_cannot_update_settings() {
		update_option( 'cf-images-custom-domain', 'https://example.org' );
		$this->act_as( self::$author_id );

		$allowed = $this->is_request_allowed( array( new Settings(), 'ajax_update_settings' ) );

		$this->assertFalse( $allowed, 'Author should not be able to update settings.' );
		$this->assertSame( 'https://example.org', get_option( 'cf-images-custom-domain' ), 'Custom domain should not change.' );
	}

	/**
	 * Test: administrator can change the plugin settings.
	 *
	 * @covers Settings::ajax_update_settings()
	 */
	public function test_administrator_can_update_settings() {
		update_option( 'cf-images-custom-domain', 'https://example.org' );
		$this->act_as( self::$admin_id );

		$allowed = $this->is_request_allowed( array( new Settings(), 'ajax_update_settings' ) );

		$this->assertTrue( $allowed, 'Administrator should be able to update settings.' );
		$this->assertFalse( get_option( 'cf-images-custom-domain' ), 'Custom domain should be removed with the module disabled.' );
	}

	/**
	 * Test: author cannot set the custom domain.
	 *
	 * @covers Settings::ajax_set_custom_domain()
	 */
	public function test_author_cannot_set_custom_domain() {
		update_option( 'cf-images-custom-domain', 'https://example.org' );
		$this->act_as( self::$author_id );

		$allowed = $this->is_request_allowed( array( new Settings(), 'ajax_set_custom_domain' ) );

		$this->assertFalse( $allowed, 'Author should not be able to set the custom domain.' );
		$this->assertSame( 'https://example.org', get_option( 'cf-images-custom-domain' ), 'Custom domain should not change.' );
	}

	/**
	 * Test: notices cannot be dismissed without a nonce.
	 *
	 * @covers Settings::ajax_hide_sidebar()
	 */
	public function test_hide_sidebar_requires_nonce() {
		wp_set_current_user( self::$admin_id );

		$allowed = $this->is_request_allowed( array( new Settings(), 'ajax_hide_sidebar' ) );

		$this->assertFalse( $allowed, 'Request without a nonce should be rejected.' );
		$this->assertFalse( get_site_option( 'cf-images-hide-sidebar' ), 'Sidebar option should not change.' );
	}

	/**
	 * Test: author cannot delete an image that belongs to another user.
	 *
	 * @covers Media::ajax_delete_image()
	 */
	public function test_author_cannot_delete_attachment_of_another_user() {
		$attachment_id = self::factory()->attachment->create( array( 'post_author' => self::$admin_id ) );
		$this->act_as( self::$author_id );

		$media   = new Media();
		$allowed = $this->is_request_allowed(
			function () use ( $media, $attachment_id ) {
				$media->ajax_delete_image( $attachment_id );
			}
		);

		$this->assertFalse( $allowed, 'Author should not be able to delete the image of another user.' );
	}

	/**
	 * Test: bulk offload from the media library skips images that belong to other users.
	 *
	 * @covers Media::bulk_action_handler()
	 */
	public function test_bulk_offload_skips_attachments_of_other_users() {
		$own_id   = self::factory()->attachment->create( array( 'post_author' => self::$author_id ) );
		$other_id = self::factory()->attachment->create( array( 'post_author' => self::$admin_id ) );
		wp_set_current_user( self::$author_id );

		$media = $this->getMockBuilder( Media::class )
			->disableOriginalConstructor()
			->onlyMethods( array( 'upload_image' ) )
			->getMock();

		$media->expects( $this->once() )
			->method( 'upload_image' )
			->with( $this->anything(), $own_id );

		$redirect = $media->bulk_action_handler( 'upload.php', 'cf-offload', array( $own_id, $other_id ) );

		$this->assertSame( 'upload.php?cf_offload_done=1', $redirect, 'Only the image of the current user should be processed.' );
	}
}
