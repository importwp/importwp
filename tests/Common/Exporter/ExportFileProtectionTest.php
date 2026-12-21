<?php

namespace ImportWPTests\Common\Exporter;

use ImportWP\Common\Exporter\ExporterManager;
use ImportWP\Common\Exporter\File\CSVFile;
use ImportWP\Common\Exporter\File\JSONFile;
use ImportWP\Common\Exporter\File\XMLFile;
use ImportWP\Common\Exporter\State\ExporterState;
use ImportWP\Common\Migration\Migrations;
use ImportWP\Common\Model\ExporterModel;
use ImportWP\Common\Util\Logger;
use ImportWP\Container;

class ExportFileProtectionTest extends \WP_UnitTestCase
{
    /**
     * @var ExporterManager
     */
    private $exporter_manager;

    /**
     * @var int
     */
    private $admin_id;

    public function set_up()
    {
        parent::set_up();

        $this->exporter_manager = Container::getInstance()->get('exporter_manager');
        $this->admin_id = $this->factory()->user->create(['role' => 'administrator']);
        wp_set_current_user($this->admin_id);
    }

    public function tear_down()
    {
        $_GET = [];
        $this->cleanup_working_dirs();
        parent::tear_down();
    }

    public function test_csv_xml_and_json_file_names_include_unguessable_token()
    {
        $csv = $this->create_exporter('csv');
        $xml = $this->create_exporter('xml');
        $json = $this->create_exporter('json');

        $this->assertRegExp('/^' . $csv->getId() . '-[a-f0-9]{32}\.csv$/', (new CSVFile($csv))->get_file_name());
        $this->assertRegExp('/^' . $xml->getId() . '-[a-f0-9]{32}\.xml$/', (new XMLFile($xml))->get_file_name());
        $this->assertRegExp('/^' . $json->getId() . '-[a-f0-9]{32}\.json$/', (new JSONFile($json))->get_file_name());

        $this->assertNotSame($csv->getId() . '.csv', (new CSVFile($csv))->get_file_name());
        $this->assertSame('export-' . $csv->getId() . '.csv', (new CSVFile($csv))->get_download_file_name());
    }

    public function test_export_directory_still_writes_htaccess_deny_rules()
    {
        $exporter = $this->create_exporter('csv');
        $file = new CSVFile($exporter);
        $path = $file->get_file_path();
        $dir = dirname($path);

        $this->assertFileExists($dir . '/.htaccess');
        $this->assertFileExists($dir . '/index.html');
        $this->assertStringContainsString('Options -Indexes', file_get_contents($dir . '/.htaccess'));
        $this->assertStringNotContainsString('Require all denied', file_get_contents($dir . '/.htaccess'));
    }

    public function test_export_writes_tokenized_csv_and_not_predictable_id_name()
    {
        $this->factory()->post->create([
            'post_title' => 'Export Protection Post',
            'post_status' => 'publish',
        ]);

        $exporter = $this->create_exporter('csv');
        $status = $this->run_export_until_complete($exporter->getId());

        $this->assertSame('complete', $status['status']);
        $this->assertNotEmpty($status['file']);

        $predictable = $this->export_dir() . '/' . $exporter->getId() . '.csv';
        $this->assertFileNotExists($predictable);

        $download_data = get_post_meta($exporter->getId(), '_ewp_file_' . $status['file'], true);
        $this->assertIsArray($download_data);
        $this->assertFileExists($download_data['path']);
        $this->assertRegExp('/^' . $exporter->getId() . '-[a-f0-9]{32}\.csv$/', basename($download_data['path']));
        $this->assertSame('export-' . $exporter->getId() . '.csv', $download_data['name']);
        $this->assertStringContainsString('Export Protection Post', file_get_contents($download_data['path']));
    }

    public function test_chunked_file_handles_reuse_the_same_tokenized_path()
    {
        $exporter = $this->create_exporter('csv');

        $first = new CSVFile($exporter);
        $second = new CSVFile($exporter);

        $this->assertSame($first->get_file_path(), $second->get_file_path());
        $this->assertRegExp('/^' . $exporter->getId() . '-[a-f0-9]{32}\.csv$/', basename($first->get_file_path()));
    }

    public function test_new_export_rotates_file_token()
    {
        $this->factory()->post->create([
            'post_title' => 'Rotate Token Post',
            'post_status' => 'publish',
        ]);

        $exporter = $this->create_exporter('csv');
        $first_status = $this->run_export_until_complete($exporter->getId());
        $first_path = get_post_meta($exporter->getId(), '_ewp_file_' . $first_status['file'], true)['path'];

        ExporterState::clear_options($exporter->getId());
        $second_status = $this->run_export_until_complete($exporter->getId());
        $second_path = get_post_meta($exporter->getId(), '_ewp_file_' . $second_status['file'], true)['path'];

        $this->assertNotSame($first_path, $second_path);
        $this->assertFileNotExists($first_path);
        $this->assertFileExists($second_path);
    }

    public function test_serve_export_download_streams_then_unlinks_file()
    {
        $this->factory()->post->create([
            'post_title' => 'Download Cleanup Post',
            'post_status' => 'publish',
        ]);

        $exporter = $this->create_exporter('csv');
        $status = $this->run_export_until_complete($exporter->getId());
        $download_data = get_post_meta($exporter->getId(), '_ewp_file_' . $status['file'], true);
        $path = $download_data['path'];

        $this->assertFileExists($path);

        ob_start();
        $served = $this->exporter_manager->serve_export_download($exporter->getId(), $status['file']);
        $output = ob_get_clean();

        $this->assertTrue($served);
        $this->assertStringContainsString('Download Cleanup Post', $output);
        $this->assertFileNotExists($path);
        $this->assertSame('', get_post_meta($exporter->getId(), '_ewp_file_' . $status['file'], true));
    }

    public function test_serve_export_download_rejects_path_outside_export_directory()
    {
        $exporter = $this->create_exporter('csv');
        $outside = wp_upload_dir()['basedir'] . '/outside-export.csv';
        file_put_contents($outside, 'secret');

        $key = 'deadbeefdeadbeefdeadbeefdeadbeef';
        add_post_meta($exporter->getId(), '_ewp_file_' . $key, [
            'path' => $outside,
            'type' => 'csv',
            'name' => 'export.csv',
        ]);

        $served = $this->exporter_manager->serve_export_download($exporter->getId(), $key);

        $this->assertFalse($served);
        $this->assertFileExists($outside);
        unlink($outside);
    }

    public function test_download_file_requires_manage_options()
    {
        $exporter = $this->create_exporter('csv');
        wp_set_current_user($this->factory()->user->create(['role' => 'subscriber']));

        $_GET = [
            'page' => 'importwp',
            'exporter' => (string) $exporter->getId(),
            'download' => 'abc',
            '_wpnonce' => wp_create_nonce('iwp_export_download'),
        ];

        $this->expectException('WPDieException');
        $this->exporter_manager->download_file();
    }

    public function test_cleanup_expired_export_files_removes_old_exports_only()
    {
        $dir = $this->export_dir();
        $old = $dir . '/99-' . str_repeat('a', 32) . '.csv';
        $fresh = $dir . '/99-' . str_repeat('b', 32) . '.csv';
        file_put_contents($old, 'old');
        file_put_contents($fresh, 'fresh');
        touch($old, time() - ExporterManager::EXPORT_FILE_TTL - 10);

        $removed = $this->exporter_manager->cleanup_expired_export_files();

        $this->assertGreaterThanOrEqual(1, $removed);
        $this->assertFileNotExists($old);
        $this->assertFileExists($fresh);
        $this->assertFileExists($dir . '/.htaccess');
    }

    public function test_migration_deletes_legacy_predictable_export_files()
    {
        $dir = $this->export_dir();
        $legacy = $dir . '/42.csv';
        $tokenized = $dir . '/42-' . str_repeat('c', 32) . '.csv';
        file_put_contents($legacy, 'legacy');
        file_put_contents($tokenized, 'tokenized');

        $migrations = new Migrations();
        $migrations->migration_12_protect_working_files(true);

        $this->assertFileNotExists($legacy);
        $this->assertFileExists($tokenized);
    }

    public function test_scheduled_exporter_keeps_the_same_feed_token_across_runs()
    {
        $this->factory()->post->create([
            'post_title' => 'Scheduled Feed Post',
            'post_status' => 'publish',
        ]);

        $exporter = $this->create_exporter('csv', 'schedule');
        $first_status = $this->run_export_until_complete($exporter->getId());
        $first_path = get_post_meta($exporter->getId(), '_ewp_file_' . $first_status['file'], true)['path'];
        $first_token = get_post_meta($exporter->getId(), '_ewp_export_file_token', true);

        ExporterState::clear_options($exporter->getId());
        $second_status = $this->run_export_until_complete($exporter->getId());
        $second_path = get_post_meta($exporter->getId(), '_ewp_file_' . $second_status['file'], true)['path'];
        $second_token = get_post_meta($exporter->getId(), '_ewp_export_file_token', true);

        $this->assertSame($first_token, $second_token);
        $this->assertSame($first_path, $second_path);
        $this->assertFileExists($second_path);
        $this->assertRegExp('/^' . $exporter->getId() . '-[a-f0-9]{32}\.csv$/', basename($second_path));
    }

    public function test_scheduled_feed_file_is_kept_after_download_and_cleanup()
    {
        $this->factory()->post->create([
            'post_title' => 'Scheduled Feed Keep Post',
            'post_status' => 'publish',
        ]);

        $exporter = $this->create_exporter('csv', 'schedule');
        $status = $this->run_export_until_complete($exporter->getId());
        $path = get_post_meta($exporter->getId(), '_ewp_file_' . $status['file'], true)['path'];

        ob_start();
        $served = $this->exporter_manager->serve_export_download($exporter->getId(), $status['file']);
        ob_end_clean();

        $this->assertTrue($served);
        $this->assertFileExists($path);

        touch($path, time() - ExporterManager::EXPORT_FILE_TTL - 10);
        $this->exporter_manager->cleanup_expired_export_files();
        $this->assertFileExists($path);
    }

    public function test_scheduled_exporter_exposes_stable_feed_url()
    {
        $exporter = $this->create_exporter('csv', 'schedule');
        $data = $exporter->data();

        $this->assertNotEmpty($data['feed_url']);
        $this->assertRegExp('#/exportwp/' . $exporter->getId() . '-[a-f0-9]{32}\.csv$#', $data['feed_url']);
        $this->assertSame($data['feed_url'], $exporter->data()['feed_url']);
    }

    public function test_exporter_delete_removes_export_files()
    {
        $this->factory()->post->create([
            'post_title' => 'Delete Exporter Post',
            'post_status' => 'publish',
        ]);

        $exporter = $this->create_exporter('csv');
        $status = $this->run_export_until_complete($exporter->getId());
        $path = get_post_meta($exporter->getId(), '_ewp_file_' . $status['file'], true)['path'];

        $this->assertFileExists($path);

        $this->exporter_manager->delete_exporter($exporter->getId());

        $this->assertFileNotExists($path);
    }

    public function test_debug_log_path_includes_unguessable_token()
    {
        $importer_id = $this->factory()->post->create([
            'post_type' => IWP_POST_TYPE,
            'post_status' => 'publish',
            'post_title' => 'Debug Log Importer',
        ]);

        $path = Logger::getLogFile($importer_id);
        $this->assertRegExp('/^debug-' . $importer_id . '-[a-f0-9]{32}\.log$/', basename($path));
        $this->assertNotSame('debug-' . $importer_id . '.log', basename($path));
        $this->assertStringContainsString('/importwp/', wp_normalize_path($path));
        $this->assertSame($path, Logger::getLogFile($importer_id));
    }

    public function test_legacy_debug_log_is_renamed_to_tokenized_path()
    {
        $importer_id = $this->factory()->post->create([
            'post_type' => IWP_POST_TYPE,
            'post_status' => 'publish',
            'post_title' => 'Legacy Debug Log Importer',
        ]);

        $filesystem = Container::getInstance()->get('filesystem');
        $dir = $filesystem->get_temp_directory();
        $legacy = $dir . '/debug-' . $importer_id . '.log';
        file_put_contents($legacy, 'legacy-debug');

        $path = Logger::getLogFile($importer_id);

        $this->assertFileNotExists($legacy);
        $this->assertFileExists($path);
        $this->assertSame('legacy-debug', file_get_contents($path));
    }

    public function test_importer_config_path_includes_unguessable_token()
    {
        $importer_id = $this->factory()->post->create([
            'post_type' => IWP_POST_TYPE,
            'post_status' => 'publish',
            'post_title' => 'Config Path Importer',
        ]);

        $manager = Container::getInstance()->get('importer_manager');
        $path = $manager->get_config_path($importer_id);

        $this->assertRegExp('/^config-' . $importer_id . '-[a-f0-9]{32}\.json$/', basename($path));
        $this->assertNotSame('config-' . $importer_id . '.json', basename($path));
        $this->assertSame($path, $manager->get_config_path($importer_id));
    }

    public function test_legacy_importer_config_is_renamed_to_tokenized_path()
    {
        $importer_id = $this->factory()->post->create([
            'post_type' => IWP_POST_TYPE,
            'post_status' => 'publish',
            'post_title' => 'Legacy Config Importer',
        ]);

        $filesystem = Container::getInstance()->get('filesystem');
        $dir = $filesystem->get_temp_directory();
        $legacy = $dir . '/config-' . $importer_id . '.json';
        file_put_contents($legacy, '{"ok":true}');

        $manager = Container::getInstance()->get('importer_manager');
        $path = $manager->get_config_path($importer_id);

        $this->assertFileNotExists($legacy);
        $this->assertFileExists($path);
        $this->assertSame('{"ok":true}', file_get_contents($path));
    }

    public function test_import_directory_still_writes_htaccess_deny_rules()
    {
        $filesystem = Container::getInstance()->get('filesystem');
        $dir = $filesystem->get_temp_directory();

        $this->assertFileExists($dir . '/.htaccess');
        $this->assertFileExists($dir . '/index.html');
        $this->assertStringContainsString('Require all denied', file_get_contents($dir . '/.htaccess'));
    }

    /**
     * @param string $file_type
     * @return ExporterModel
     */
    private function create_exporter($file_type, $export_method = 'run')
    {
        $exporter = new ExporterModel([
            'id' => null,
            'name' => 'Export Protection ' . $file_type,
            'type' => 'post',
            'file_type' => $file_type,
            'file_settings' => [],
            'fields' => [],
            'filters' => [],
            'unique_identifier' => 'ID',
            'export_method' => $export_method,
            'cron' => [],
        ]);
        $exporter->save();

        $this->assertGreaterThan(0, $exporter->getId());

        return $exporter;
    }

    /**
     * @param int $exporter_id
     * @return array
     */
    private function run_export_until_complete($exporter_id)
    {
        $session = null;
        $status = [];

        for ($i = 0; $i < 20; $i++) {
            $status = $this->exporter_manager->export($exporter_id, 'phpunit', $session);
            $session = isset($status['id']) ? $status['id'] : $session;

            if (isset($status['status']) && in_array($status['status'], ['complete', 'error'], true)) {
                return $status;
            }
        }

        $this->fail('Export did not complete: ' . wp_json_encode($status));
    }

    /**
     * @return string
     */
    private function export_dir()
    {
        $dir = wp_upload_dir()['basedir'] . '/exportwp';
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }

        $filesystem = Container::getInstance()->get('filesystem');
        $filesystem->get_temp_directory(false, 'exportwp');

        return $dir;
    }

    private function cleanup_working_dirs()
    {
        foreach (['exportwp', 'importwp'] as $folder) {
            $dir = wp_upload_dir()['basedir'] . '/' . $folder;
            if (!is_dir($dir)) {
                continue;
            }

            foreach (glob($dir . '/*') as $file) {
                if (is_file($file) && !in_array(basename($file), ['.htaccess', 'index.html'], true)) {
                    unlink($file);
                }
            }
            foreach (glob($dir . '/*.part') as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
        }
    }
}
