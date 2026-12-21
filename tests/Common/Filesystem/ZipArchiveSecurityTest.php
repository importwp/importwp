<?php

namespace ImportWPTests\Common\Filesystem;

use ImportWP\Common\Filesystem\Filesystem;
use ImportWP\Common\Filesystem\ZipArchive;
use ImportWP\Common\Model\ImporterModel;

class ZipArchiveSecurityTest extends \WP_UnitTestCase
{
    private $dir;

    public function set_up()
    {
        parent::set_up();

        if (!class_exists('\ZipArchive')) {
            $this->markTestSkipped('ZipArchive extension is not available.');
        }

        $this->dir = wp_upload_dir()['basedir'] . '/importwp/uploads/zip-security-' . wp_generate_password(6, false, false);
        wp_mkdir_p($this->dir);
    }

    public function tear_down()
    {
        if ($this->dir && is_dir($this->dir)) {
            foreach (glob($this->dir . '/*') as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            rmdir($this->dir);
        }

        parent::tear_down();
    }

    public function test_single_file_php_zip_is_not_extracted()
    {
        $zip_path = $this->dir . '/feed.xml.zip';
        $this->write_zip($zip_path, [
            'shell.php' => '<?php echo "pwned";',
        ]);

        $result = $this->extractor()->read_file_matching_ext($zip_path, $this->importer());

        $this->assertSame($zip_path, $result);
        $this->assertNoExecutableFiles();
    }

    public function test_php_entry_is_skipped_when_an_allowed_file_is_present()
    {
        $zip_path = $this->dir . '/catalog.xml.zip';
        $this->write_zip($zip_path, [
            'shell.php' => '<?php echo "pwned";',
            'products.xml' => '<catalog/>',
        ]);

        $result = $this->extractor()->read_file_matching_ext($zip_path, $this->importer());

        $this->assertStringEndsWith('.xml', $result);
        $this->assertSame('<catalog/>', file_get_contents($result));
        $this->assertNoExecutableFiles();
    }

    public function test_allowed_xml_inside_zip_is_extracted()
    {
        $zip_path = $this->dir . '/products.zip';
        $this->write_zip($zip_path, [
            'products.xml' => '<catalog/>',
        ]);

        $result = $this->extractor()->read_file_matching_ext($zip_path, $this->importer());

        $this->assertStringEndsWith('.xml', $result);
        $this->assertSame('<catalog/>', file_get_contents($result));
        $this->assertNoExecutableFiles();
    }

    public function test_path_traversal_entry_is_not_written()
    {
        $zip_path = $this->dir . '/traversal.xml.zip';
        $this->write_zip($zip_path, [
            '../../shell.php' => '<?php echo "pwned";',
        ]);

        $result = $this->extractor()->read_file_matching_ext($zip_path, $this->importer());

        $this->assertSame($zip_path, $result);
        $this->assertNoExecutableFiles();
    }

    public function test_php_gz_is_not_decompressed_to_php()
    {
        $gz_path = $this->dir . '/shell.php.gz';
        $fp = gzopen($gz_path, 'wb');
        gzwrite($fp, '<?php echo "pwned";');
        gzclose($fp);

        $result = $this->extractor()->read_file_matching_ext($gz_path, $this->importer());

        $this->assertSame($gz_path, $result);
        $this->assertNoExecutableFiles();
    }

    public function test_double_extension_gz_is_not_decompressed_to_php()
    {
        $gz_path = $this->dir . '/feed.xml.php.gz';
        $fp = gzopen($gz_path, 'wb');
        gzwrite($fp, '<?php echo "pwned";');
        gzclose($fp);

        $result = $this->extractor()->read_file_matching_ext($gz_path, $this->importer());

        $this->assertSame($gz_path, $result);
        $this->assertNoExecutableFiles();
    }

    public function test_xml_gz_is_decompressed_to_xml()
    {
        $gz_path = $this->dir . '/feed.xml.gz';
        $fp = gzopen($gz_path, 'wb');
        gzwrite($fp, '<catalog/>');
        gzclose($fp);

        $result = $this->extractor()->read_file_matching_ext($gz_path, $this->importer());

        $this->assertStringEndsWith('.xml', $result);
        $this->assertSame('<catalog/>', file_get_contents($result));
        $this->assertNoExecutableFiles();
    }

    public function test_blocked_extensions_match_the_final_extension_only()
    {
        $this->assertTrue(Filesystem::filename_has_blocked_extension('shell.php'));
        $this->assertTrue(Filesystem::filename_has_blocked_extension('feed.xml.php'));
        $this->assertTrue(Filesystem::filename_has_blocked_extension('feed.php.zip'));
        $this->assertTrue(Filesystem::filename_has_blocked_extension('feed.PHTML'));
        $this->assertFalse(Filesystem::filename_has_blocked_extension('feed.xml'));
        $this->assertFalse(Filesystem::filename_has_blocked_extension('php.xml'));
        $this->assertFalse(Filesystem::filename_has_blocked_extension('feed.xml.zip'));
        $this->assertFalse(Filesystem::filename_has_blocked_extension('feed.csv.gz'));
    }

    private function extractor()
    {
        return new ZipArchive();
    }

    private function importer()
    {
        $importer = new ImporterModel();
        $importer->save();

        return $importer;
    }

    private function write_zip($path, $entries)
    {
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path, \ZipArchive::CREATE) === true);
        foreach ($entries as $name => $contents) {
            $zip->addFromString($name, $contents);
        }
        $zip->close();
    }

    private function assertNoExecutableFiles()
    {
        $matches = [];
        foreach (glob($this->dir . '/*') as $file) {
            $ext = strtolower((string) pathinfo($file, PATHINFO_EXTENSION));
            if (Filesystem::is_blocked_import_extension($ext)) {
                $matches[] = $file;
            }
        }

        $this->assertSame([], $matches);
    }
}
