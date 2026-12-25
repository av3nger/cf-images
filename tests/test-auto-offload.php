<?php /* phpcs:ignore WordPress.Files.FileName.InvalidClassFileName */
/**
 * Test cases for the Auto_Offload module
 *
 * @package Cf_Images
 */

use CF_Images\App\Async\Upload;
use CF_Images\App\Media;
use CF_Images\App\Modules\Auto_Offload;
use PHPUnit\Framework\MockObject\MockObject;

require_once dirname( __DIR__ ) . '/app/async/class-task.php';
require_once dirname( __DIR__ ) . '/app/async/class-upload.php';

/**
 * Class Test_Auto_Offload.
 */
class Test_Auto_Offload extends Unit_Test_Base {
	/**
	 * Auto offload module.
	 *
	 * @var Auto_Offload|MockObject
	 */
	private $module;

	/**
	 * Media class with the Cloudflare upload replaced.
	 *
	 * @var Media|MockObject
	 */
	private $media;

	/**
	 * Enabled module IDs.
	 *
	 * @var string[]
	 */
	private $enabled_modules = array();

	/**
	 * Number of uploads to Cloudflare.
	 *
	 * @var int
	 */
	private $upload_count = 0;

	/**
	 * Actions passed to the Cloudflare upload.
	 *
	 * @var string[]
	 */
	private $upload_actions = array();

	/**
	 * Set up before each test.
	 */
	public function set_up() {
		parent::set_up();

		$this->enabled_modules = array();
		$this->upload_count    = 0;
		$this->upload_actions  = array();

		delete_post_meta( self::$attachment_id, '_cloudflare_image_id' );
		$this->start_new_request();

		$this->media = $this->getMockBuilder( Media::class )
			->disableOriginalConstructor()
			->onlyMethods( array( 'upload_image' ) )
			->getMock();

		$this->media
			->method( 'upload_image' )
			->willReturnCallback(
				function ( $metadata, $attachment_id, $action = '' ) {
					++$this->upload_count;
					$this->upload_actions[] = $action;
					update_post_meta( $attachment_id, '_cloudflare_image_id', 'CF_IMAGE_ID' );
					return $metadata;
				}
			);

		$this->module = $this->getMockBuilder( Auto_Offload::class )
			->disableOriginalConstructor()
			->onlyMethods( array( 'is_module_enabled' ) )
			->getMock();

		$this->module
			->method( 'is_module_enabled' )
			->willReturnCallback(
				function ( $fallback = false, $module = '' ) {
					return in_array( $module, $this->enabled_modules, true );
				}
			);

		$uploader = new ReflectionProperty( Auto_Offload::class, 'uploader' );
		$uploader->setAccessible( true );
		$uploader->setValue( $this->module, $this->media );
	}

	/**
	 * Forget the uploads deferred by the previous request.
	 */
	private function start_new_request() {
		$deferred = new ReflectionProperty( Media::class, 'deferred_uploads' );
		$deferred->setAccessible( true );
		$deferred->setValue( null, array() );
	}

	/**
	 * Register the upload hooks the way a request does.
	 *
	 * @param bool $is_async Use asynchronous uploads.
	 */
	private function register_upload_hooks( bool $is_async ) {
		if ( ! $is_async ) {
			$this->enabled_modules[] = 'disable-async';
		}

		$this->module->auto_offload();
	}

	/**
	 * Get a REST request for a new attachment.
	 *
	 * @param bool $is_client_side Browser generates the image sizes.
	 *
	 * @return WP_REST_Request
	 */
	private function get_create_request( bool $is_client_side ): WP_REST_Request {
		$request = new WP_REST_Request( 'POST', '/wp/v2/media' );

		if ( $is_client_side ) {
			$request->set_param( 'generate_sub_sizes', false );
		}

		return $request;
	}

	/**
	 * Test: upload hooks are registered on REST requests, where `admin_init` does not fire.
	 *
	 * @covers Auto_Offload::init()
	 */
	public function test_upload_hooks_are_registered_on_rest_requests() {
		$this->module->init();

		$this->assertNotFalse( has_action( 'rest_api_init', array( $this->module, 'auto_offload' ) ), 'Upload hooks should be registered on REST requests.' );
		$this->assertNotFalse( has_action( 'admin_init', array( $this->module, 'auto_offload' ) ), 'Upload hooks should be registered on admin requests.' );
	}

	/**
	 * Test: synchronous upload offloads the image when the metadata is generated.
	 *
	 * @covers Auto_Offload::auto_offload()
	 */
	public function test_sync_upload_offloads_image() {
		$this->register_upload_hooks( false );
		$metadata = array( 'file' => 'test-image.jpg' );

		$result = apply_filters( 'wp_generate_attachment_metadata', $metadata, self::$attachment_id, 'create' );

		$this->assertSame( 1, $this->upload_count, 'Image should be offloaded once.' );
		$this->assertSame( $metadata, $result, 'Metadata should be returned unchanged.' );
	}

	/**
	 * Test: metadata generated twice for the same attachment offloads the image once.
	 *
	 * @covers Media::maybe_upload_image()
	 */
	public function test_sync_upload_offloads_once_when_metadata_is_generated_twice() {
		$this->register_upload_hooks( false );
		$metadata = array( 'file' => 'test-image.jpg' );

		apply_filters( 'wp_generate_attachment_metadata', $metadata, self::$attachment_id, 'create' );
		$result = apply_filters( 'wp_generate_attachment_metadata', $metadata, self::$attachment_id, 'update' );

		$this->assertSame( 1, $this->upload_count, 'Image should not be offloaded a second time.' );
		$this->assertSame( $metadata, $result, 'Metadata should be returned unchanged.' );
	}

	/**
	 * Test: two asynchronous postbacks for the same attachment offload the image once.
	 *
	 * @covers Media::maybe_upload_image()
	 */
	public function test_async_postbacks_for_same_attachment_offload_once() {
		$this->register_upload_hooks( true );
		$metadata = array( 'file' => 'test-image.jpg' );

		do_action( 'wp_async_wp_generate_attachment_metadata', $metadata, self::$attachment_id, '' );
		do_action( 'wp_async_wp_generate_attachment_metadata', $metadata, self::$attachment_id, '' );

		$this->assertSame( 1, $this->upload_count, 'Image should not be offloaded a second time.' );
	}

	/**
	 * Test: image processed by the browser is offloaded when the attachment is finalized.
	 *
	 * @covers Auto_Offload::handle_api_upload()
	 */
	public function test_client_side_upload_is_offloaded_on_finalize() {
		$this->register_upload_hooks( false );
		$metadata = array( 'file' => 'test-image.jpg' );

		// Request that creates the attachment.
		$this->module->handle_api_upload( get_post( self::$attachment_id ), $this->get_create_request( true ), true );
		apply_filters( 'wp_generate_attachment_metadata', $metadata, self::$attachment_id, 'create' );

		$this->assertSame( 0, $this->upload_count, 'Image should not be offloaded before the browser finalizes it.' );

		// Request that finalizes the attachment.
		$this->start_new_request();
		apply_filters( 'wp_generate_attachment_metadata', $metadata, self::$attachment_id, 'update' );

		$this->assertSame( 1, $this->upload_count, 'Image should be offloaded when finalized.' );
	}

	/**
	 * Test: image processed on the server is not deferred.
	 *
	 * @covers Auto_Offload::handle_api_upload()
	 */
	public function test_server_side_rest_upload_is_not_deferred() {
		$this->register_upload_hooks( false );

		$this->module->handle_api_upload( get_post( self::$attachment_id ), $this->get_create_request( false ), true );
		apply_filters( 'wp_generate_attachment_metadata', array( 'file' => 'test-image.jpg' ), self::$attachment_id, 'create' );

		$this->assertSame( 1, $this->upload_count, 'Image should be offloaded in the request that creates it.' );
	}

	/**
	 * Test: deferred upload does not schedule an asynchronous postback.
	 *
	 * @covers Upload::launch()
	 */
	public function test_deferred_upload_does_not_schedule_async_postback() {
		$task     = new Upload();
		$metadata = array( 'file' => 'test-image.jpg' );

		Media::defer_upload( self::$attachment_id );
		$result = $task->launch( $metadata, self::$attachment_id );

		$this->assertFalse( has_action( 'shutdown', array( $task, 'launch_on_shutdown' ) ), 'Postback should not be scheduled.' );
		$this->assertSame( $metadata, $result, 'Metadata should be returned unchanged.' );
	}

	/**
	 * Test: asynchronous postback is scheduled for uploads that are not deferred.
	 *
	 * @covers Upload::launch()
	 */
	public function test_async_postback_is_scheduled_when_upload_is_not_deferred() {
		$task     = new Upload();
		$metadata = array( 'file' => 'test-image.jpg' );

		$result = $task->launch( $metadata, self::$attachment_id );

		$this->assertNotFalse( has_action( 'shutdown', array( $task, 'launch_on_shutdown' ) ), 'Postback should be scheduled.' );
		$this->assertSame( $metadata, $result, 'Metadata should be returned unchanged.' );

		remove_action( 'shutdown', array( $task, 'launch_on_shutdown' ) );
	}

	/**
	 * Test: replacing an image offloads it again.
	 *
	 * @covers Media::maybe_upload_image()
	 */
	public function test_replace_action_offloads_already_offloaded_image() {
		update_post_meta( self::$attachment_id, '_cloudflare_image_id', 'OLD_CF_IMAGE_ID' );

		$this->media->maybe_upload_image( array( 'file' => 'test-image.jpg' ), self::$attachment_id, 'replace' );

		$this->assertSame( array( 'replace' ), $this->upload_actions, 'Image should be offloaded with the replace action.' );
	}

	/**
	 * Test: REST API upload is offloaded when the REST API module is enabled.
	 *
	 * @covers Auto_Offload::handle_api_upload()
	 */
	public function test_rest_upload_is_offloaded_when_rest_module_is_enabled() {
		$this->enabled_modules[] = 'offload-rest-api';

		$this->module->handle_api_upload( get_post( self::$attachment_id ), $this->get_create_request( false ), true );

		$this->assertSame( 1, $this->upload_count, 'Image should be offloaded once.' );
	}

	/**
	 * Test: updating an offloaded attachment over the REST API does not offload it again.
	 *
	 * @covers Auto_Offload::handle_api_upload()
	 */
	public function test_rest_update_does_not_offload_image_again() {
		$this->enabled_modules[] = 'offload-rest-api';
		update_post_meta( self::$attachment_id, '_cloudflare_image_id', 'CF_IMAGE_ID' );

		$this->module->handle_api_upload( get_post( self::$attachment_id ), new WP_REST_Request( 'POST', '/wp/v2/media/' . self::$attachment_id ), false );

		$this->assertSame( 0, $this->upload_count, 'Image should not be offloaded a second time.' );
	}
}
