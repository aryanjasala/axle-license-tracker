<?php
/**
 * Tests for the download helper.
 *
 * @package AryanX\Axle\LicenseTracker
 */

namespace AryanX\Axle\LicenseTracker\Tests\Unit;

use AryanX\Axle\LicenseTracker\Download;

/**
 * Compression and output buffers must not break a streamed file.
 */
final class DownloadTest extends TestCase {

	public function test_compression_is_off_in_the_test_run(): void {
		$this->assertFalse( Download::compressing() );
	}

	public function test_prepare_stream_closes_every_open_buffer(): void {
		$level = ob_get_level();
		ob_start();
		ob_start();
		Download::prepare_stream();
		$this->assertSame( 0, ob_get_level() );
		// PHPUnit keeps its own buffer: put it back so the run reports cleanly.
		for ( $i = 0; $i < $level; $i++ ) {
			ob_start();
		}
	}
}
