<?php
/**
 * Auto offload new images
 *
 * Allow users to automatically offload images on upload to media library.
 *
 * @link https://vcore.au
 *
 * @package CF_Images
 * @subpackage CF_Images/App/Modules
 * @author Anton Vanyukov <a.vanyukov@vcore.ru>
 * @since 1.3.0  Moved out into its own module.
 */

namespace CF_Images\App\Modules;

use CF_Images\App\Media;
use CF_Images\App\Traits\Helpers;
use WP_Post;
use WP_REST_Request;

if ( ! defined( 'WPINC' ) ) {
	die;
}

/**
 * Auto_Offload class.
 *
 * @since 1.3.0
 */
class Auto_Offload extends Module {
	use Helpers;

	/**
	 * Media instance that handles the uploads.
	 *
	 * @since 1.10.5
	 *
	 * @var Media|null
	 */
	private $uploader;

	/**
	 * Init the module.
	 *
	 * @since 1.3.0
	 */
	public function init() {
		add_action( 'admin_init', array( $this, 'auto_offload' ) );
		add_action( 'rest_api_init', array( $this, 'auto_offload' ) );
		add_action( 'rest_insert_attachment', array( $this, 'handle_api_upload' ), 10, 3 );
	}

	/**
	 * Get the media instance, which the core class only creates in the admin area.
	 *
	 * @since 1.10.5
	 *
	 * @return Media
	 */
	private function uploader(): Media {
		if ( ! $this->uploader ) {
			$this->uploader = is_admin() ? $this->media() : new Media();
		}

		return $this->uploader;
	}

	/**
	 * Run auto offload.
	 *
	 * @since 1.3.0
	 */
	public function auto_offload() {
		// If async uploads are disabled, use the default hook.
		if ( $this->is_module_enabled( false, 'disable-async' ) ) {
			add_filter( 'wp_generate_attachment_metadata', array( $this->uploader(), 'maybe_upload_image' ), 10, 3 );
			add_filter( 'wp_update_attachment_metadata', array( $this->uploader(), 'update_image' ), 10, 2 );
		} else {
			add_filter( 'wp_async_wp_generate_attachment_metadata', array( $this->uploader(), 'maybe_upload_image' ), 10, 3 );
			add_filter( 'wp_async_wp_save_image_editor_file', array( $this->uploader(), 'upload_image' ), 10, 3 );
		}
	}

	/**
	 * Fires after a single attachment is created or updated via the REST API.
	 *
	 * @since 1.7.0
	 * @since 1.10.5 Added the $request and $creating parameters.
	 *
	 * @param WP_Post              $attachment Inserted or updated attachment object.
	 * @param WP_REST_Request|null $request    Request object.
	 * @param bool                 $creating   True when creating an attachment, false when updating.
	 */
	public function handle_api_upload( WP_Post $attachment, $request = null, bool $creating = false ) {
		// The browser is still processing the image, the upload happens when it finalizes the attachment.
		if ( $creating && $request instanceof WP_REST_Request && false === $request['generate_sub_sizes'] ) {
			Media::defer_upload( $attachment->ID );
			return;
		}

		if ( ! $this->is_module_enabled( false, 'offload-rest-api' ) ) {
			return;
		}

		$file = get_attached_file( $attachment->ID );

		if ( empty( $file ) ) {
			return;
		}

		$metadata = array(
			'file' => $file,
		);

		$this->uploader()->maybe_upload_image( $metadata, $attachment->ID );
	}
}
