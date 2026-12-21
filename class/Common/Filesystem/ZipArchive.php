<?php

namespace ImportWP\Common\Filesystem;

class ZipArchive
{
    public function __construct()
    {
        if (self::has_requirements_met()) {
            add_filter('iwp/importer/file_uploaded/file_path', [$this, 'read_file_matching_ext'], 10, 2);
        }
    }

    public static function has_requirements_met()
    {
        return class_exists('\ZipArchive');
    }

    /**
     * @param string $input_filepath
     * @param \ImportWP\Common\Model\ImporterModel $importer_model
     * @return void
     */
    function read_file_matching_ext($input_filepath, $importer_model)
    {
        $ext = strtolower($this->get_ext($input_filepath));

        switch ($ext) {
            case 'zip':

                $zip = new \ZipArchive();
                if (true !== $zip->open($input_filepath)) {
                    return $input_filepath;
                }

                $allowed = $this->allowed_data_extensions($importer_model);
                $file_found = false;
                $file_found_ext = '';

                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $filename = $zip->getNameIndex($i);
                    $entry_ext = $this->zip_entry_extension($filename);

                    // Always enforce the allow-list, including single-file archives.
                    // A one-entry zip of shell.php used to be written with a .php extension.
                    if ($entry_ext === '' || !$this->is_extractable_extension($entry_ext, $allowed)) {
                        continue;
                    }

                    $file_found = $filename;
                    $file_found_ext = $entry_ext;
                    break;
                }

                if (!$file_found) {
                    $zip->close();
                    return $input_filepath;
                }

                $file_contents = $zip->getFromName($file_found);
                $zip->close();

                if ($file_contents === false) {
                    return $input_filepath;
                }

                $output_filepath = $this->build_output_filepath($input_filepath, $file_found_ext);
                if ($output_filepath === false) {
                    return $input_filepath;
                }

                if (file_put_contents($output_filepath, $file_contents) === false) {
                    return $input_filepath;
                }

                update_post_meta($importer_model->getId(), '_iwp_zip', $input_filepath);

                return $output_filepath;
            case 'gz':

                $allowed = $this->allowed_data_extensions($importer_model);
                $inner_ext = $this->wrapped_extension($input_filepath);
                if (!$this->is_extractable_extension($inner_ext, $allowed)) {
                    return $input_filepath;
                }

                $output_filepath = $this->build_output_filepath($input_filepath, $inner_ext);
                if ($output_filepath === false) {
                    return $input_filepath;
                }

                $sfp = @gzopen($input_filepath, "rb");
                if (!$sfp) {
                    return $input_filepath;
                }

                $fp = @fopen($output_filepath, "wb");
                if (!$fp) {
                    gzclose($sfp);
                    return $input_filepath;
                }

                while (!gzeof($sfp)) {
                    $string = gzread($sfp, 4096);
                    if ($string === false) {
                        break;
                    }
                    fwrite($fp, $string, strlen($string));
                }
                gzclose($sfp);
                fclose($fp);

                if ($input_filepath !== $output_filepath && file_exists($output_filepath)) {
                    @unlink($input_filepath);
                }

                return $output_filepath;
        }

        return $input_filepath;
    }

    /**
     * Data extensions this importer may extract from a zip/gz container.
     *
     * @param \ImportWP\Common\Model\ImporterModel $importer_model
     * @return string[]
     */
    private function allowed_data_extensions($importer_model)
    {
        $defaults = ['xml', 'csv', 'json'];
        $allowed = apply_filters('iwp/importer/datasource/allowed_file_types', $defaults, $importer_model);
        if (!is_array($allowed)) {
            $allowed = $defaults;
        }

        $clean = [];
        foreach ($allowed as $ext) {
            $ext = strtolower(trim((string) $ext));
            if (preg_match('/^[a-z0-9]+$/', $ext) && !Filesystem::is_blocked_import_extension($ext)) {
                $clean[] = $ext;
            }
        }

        if (empty($clean)) {
            $clean = $defaults;
        }

        return array_values(array_unique($clean));
    }

    /**
     * Extension of a zip entry, or an empty string when the name is unsafe.
     *
     * @param string $filename
     * @return string
     */
    private function zip_entry_extension($filename)
    {
        if (!is_string($filename) || $filename === '' || strpos($filename, "\0") !== false) {
            return '';
        }

        $normalized = str_replace('\\', '/', $filename);
        if ($normalized[0] === '/' || strpos($normalized, '../') !== false) {
            return '';
        }

        if (substr($normalized, -1) === '/') {
            return '';
        }

        return $this->extension_of($normalized);
    }

    /**
     * Extension immediately inside a .zip or .gz filename.
     *
     * @param string $filepath
     * @return string
     */
    private function wrapped_extension($filepath)
    {
        $name = basename((string) $filepath);
        $name = preg_replace('/\.(zip|gz)$/i', '', $name);

        return $this->extension_of($name);
    }

    /**
     * @param string $filename
     * @return string
     */
    private function extension_of($filename)
    {
        $ext = pathinfo(basename((string) $filename), PATHINFO_EXTENSION);
        if (!is_string($ext) || !preg_match('/^[A-Za-z0-9]+$/', $ext)) {
            return '';
        }

        return strtolower($ext);
    }

    /**
     * @param string $ext
     * @param string[] $allowed
     * @return bool
     */
    private function is_extractable_extension($ext, $allowed)
    {
        $ext = strtolower((string) $ext);
        if ($ext === '' || !preg_match('/^[a-z0-9]+$/', $ext)) {
            return false;
        }

        if (Filesystem::is_blocked_import_extension($ext)) {
            return false;
        }

        if (in_array($ext, $allowed, true)) {
            return true;
        }

        // Addons such as XLSX map their own extension onto an allowed data type.
        $detected = apply_filters('iwp/get_filetype_from_ext', '', 'import.' . $ext);

        return is_string($detected) && in_array(strtolower($detected), $allowed, true);
    }

    /**
     * Write beside the archive using only a validated extension.
     *
     * @param string $input_filepath
     * @param string $ext
     * @return string|false
     */
    private function build_output_filepath($input_filepath, $ext)
    {
        if (!preg_match('/^[a-z0-9]+$/', $ext) || Filesystem::is_blocked_import_extension($ext)) {
            return false;
        }

        $dir = dirname($input_filepath);
        $stem = pathinfo(basename($input_filepath), PATHINFO_FILENAME);
        $stem = str_replace(['/', '\\', "\0"], '', (string) $stem);
        $stem_parts = explode('.', $stem);
        $safe_parts = [];
        foreach ($stem_parts as $part) {
            if (!Filesystem::is_blocked_import_extension($part)) {
                $safe_parts[] = $part;
            }
        }
        $stem = implode('.', $safe_parts);
        if ($stem === '' || $stem === '.' || $stem === '..') {
            $stem = 'import';
        }

        $filename = wp_unique_filename($dir, $stem . '.' . $ext);
        $filename = basename($filename);
        if ($filename === '' || strtolower(pathinfo($filename, PATHINFO_EXTENSION)) !== $ext) {
            return false;
        }

        $output = $dir . '/' . $filename;
        $output_dir = rtrim(str_replace('\\', '/', $dir), '/');
        $written_dir = rtrim(str_replace('\\', '/', dirname($output)), '/');
        if ($output_dir !== $written_dir) {
            return false;
        }

        return $output;
    }



    function get_ext($filepath)
    {
        $file_parts = explode('.', basename($filepath));
        return $file_parts[count($file_parts) - 1];
    }

    function get_output_filepath($filepath)
    {
        $file_parts = explode('.', $filepath);
        array_pop($file_parts);

        $last_part = $file_parts[count($file_parts) - 1];
        $matches = [];
        if (preg_match('/([^_]+)/', $last_part, $matches) !== false) {
            $file_parts[count($file_parts) - 1] = $matches[1];
        }

        return implode('.', $file_parts);
    }

    function unique_filename($filepath)
    {
        $filename = basename($filepath);
        $dir = substr($filepath, 0, -strlen($filename));
        $filename = wp_unique_filename($dir, basename($filename));

        return $dir . '/' . $filename;
    }
}
