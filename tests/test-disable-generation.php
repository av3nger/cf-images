<?php /* phpcs:ignore WordPress.Files.FileName.InvalidClassFileName */
/**
 * Test cases for the Disable_Generation module
 *
 * @package Cf_Images
 */

use CF_Images\App\Modules\Disable_Generation;

/**
 * Class Test_Disable_Generation.
 */
class Test_Disable_Generation extends Unit_Test_Base {
	/**
	 * Test: browser does not generate the image sizes that the server is told to skip.
	 *
	 * @covers Disable_Generation::init()
	 */
	public function test_client_side_media_processing_is_disabled() {
		$module = $this->getMockBuilder( Disable_Generation::class )
			->disableOriginalConstructor()
			->onlyMethods( array( 'is_module_enabled' ) )
			->getMock();

		$module->init();

		$this->assertFalse( apply_filters( 'wp_client_side_media_processing_enabled', true ), 'Client-side media processing should be disabled.' );
		$this->assertSame( array(), apply_filters( 'intermediate_image_sizes_advanced', array( 'thumbnail' => array() ) ), 'Server should not generate image sizes.' );
	}
}
