<?php

namespace ImportWP\Common\Exporter\File;

use ImportWP\Common\Model\ExporterModel;
use ImportWP\Container;

class File
{
    const TOKEN_META_KEY = '_ewp_export_file_token';

    /**
     * @var bool|resource
     */
    protected $fh;

    /**
     * @var ExporterModel $exporter
     */
    protected $exporter;

    /**
     * EWP_File constructor.
     *
     * @param ExporterModel $exporter
     *
     * @throws Exception
     */
    public function __construct($exporter)
    {
        $this->exporter = $exporter;

        $file_path = $this->get_write_path();
        $this->fh = fopen($file_path, 'a+');
    }

    public function wipe()
    {
        if (is_resource($this->fh)) {
            fclose($this->fh);
        }

        if ($this->is_scheduled_feed()) {
            $this->get_file_token();
            $this->delete_stale_export_files(true);
        } else {
            $this->delete_exporter_export_files();
            $this->rotate_file_token();
        }

        $file_path = $this->get_write_path();
        $this->fh = fopen($file_path, 'w');
    }

    public function getFieldLabel($field)
    {
        $label = '';
        if (isset($field['label']) && !empty($field['label'])) {
            $label = $field['label'];
        } elseif (isset($field['selection']) && !empty($field['selection'])) {
            $label =  $field['selection'];
        }
        return $label;
    }

    public function getValue($item, $data)
    {
        $value = isset($data[$item['id']]) ? $data[$item['id']] : '';
        if (is_array($value)) {
            return implode(',', $value);
        }

        return $value;
    }

    public function get_file_extension()
    {
        throw new \Exception("get_file_extension");
    }

    public function is_scheduled_feed()
    {
        return $this->exporter->getExportMethod() === 'schedule';
    }

    public function get_file_name()
    {
        return $this->exporter->getId() . '-' . $this->get_file_token() . '.' . $this->get_file_extension();
    }

    public function get_download_file_name()
    {
        return 'export-' . $this->exporter->getId() . '.' . $this->get_file_extension();
    }

    public function get_file_token()
    {
        $token = get_post_meta($this->exporter->getId(), self::TOKEN_META_KEY, true);
        if (!is_string($token) || !preg_match('/^[a-f0-9]{32}$/', $token)) {
            $token = $this->rotate_file_token();
        }

        return $token;
    }

    public function rotate_file_token()
    {
        $token = bin2hex(random_bytes(16));
        update_post_meta($this->exporter->getId(), self::TOKEN_META_KEY, $token);

        return $token;
    }

    public function get_export_dir()
    {
        /**
         * @var \ImportWP\Common\Filesystem\Filesystem $filesystem
         */
        $filesystem = Container::getInstance()->get('filesystem');

        return wp_normalize_path($filesystem->get_temp_directory(false, 'exportwp'));
    }

    public function get_write_path()
    {
        return $this->get_export_dir() . '/' . $this->get_file_name() . '.part';
    }

    public function get_file_path()
    {
        return $this->get_export_dir() . '/' . $this->get_file_name();
    }

    public function get_file_url()
    {
        /**
         * @var \ImportWP\Common\Filesystem\Filesystem $filesystem
         */
        $filesystem = Container::getInstance()->get('filesystem');
        $url = $filesystem->get_temp_directory(true, 'exportwp');

        return $url . '/' . $this->get_file_name();
    }

    /**
     * Close the working file and publish it to the stable feed/download path.
     *
     * @return void
     */
    public function publish()
    {
        if (is_resource($this->fh)) {
            fclose($this->fh);
            $this->fh = false;
        }

        $write_path = $this->get_write_path();
        $final_path = $this->get_file_path();

        if (file_exists($write_path)) {
            rename($write_path, $final_path);
        }
    }

    /**
     * Remove leftover export files for this exporter, including legacy
     * names that used only the exporter ID.
     *
     * @return void
     */
    public function delete_exporter_export_files()
    {
        $this->delete_stale_export_files(false);
    }

    /**
     * @param bool $keep_published_feed Keep the current scheduled feed file.
     * @return void
     */
    public function delete_stale_export_files($keep_published_feed = false)
    {
        $dir = $this->get_export_dir();
        $id = intval($this->exporter->getId());

        if ($id < 1 || !is_dir($dir)) {
            return;
        }

        $keep = [];
        if ($keep_published_feed) {
            $keep[] = $this->get_file_name();
        }

        $patterns = [
            $dir . '/' . $id . '.csv',
            $dir . '/' . $id . '.xml',
            $dir . '/' . $id . '.json',
            $dir . '/' . $id . '-*.csv',
            $dir . '/' . $id . '-*.xml',
            $dir . '/' . $id . '-*.json',
            $dir . '/' . $id . '-*.csv.part',
            $dir . '/' . $id . '-*.xml.part',
            $dir . '/' . $id . '-*.json.part',
        ];

        foreach ($patterns as $pattern) {
            foreach (glob($pattern) as $file) {
                if (is_file($file) && !in_array(basename($file), $keep, true)) {
                    unlink($file);
                }
            }
        }
    }
}
