<?php

namespace ImportWP\Common\Filesystem;

use ImportWP\Common\Http\Http;
use ImportWP\Common\Util\Logger;
use ImportWP\Common\Util\Singleton;
use ImportWP\Container;
use ImportWP\EventHandler;

class Filesystem
{
    use Singleton;

    /**
     * @var ImportWP\Container\Container
     */
    private $container;

    /**
     * @var EventHandler $event_handler
     */
    private $event_handler;

    public function __construct(EventHandler $event_handler)
    {
        $this->event_handler = $event_handler;
        $this->container = Container::getInstance();
    }

    public function copy($source, $destination, $allowed_mimes = null, $filetype = null)
    {

        if (!file_exists($source)) {
            Logger::write('File doesn`t exist on local filesystem: ' . $source);
            return new \WP_Error('IWP_FS_7', __('File doesn`t exist on local filesystem.', 'jc-importer'));
        }

        if (is_null($filetype)) {
            $filetype = $this->get_filetype($source);
        }

        if (!is_null($allowed_mimes)) {

            if (!$filetype) {
                Logger::write('Unable to determine filetype: ' . $source);
                return new \WP_Error('IWP_FS_6', __('Unable to determine filetype.', 'jc-importer'));
            }

            if (!in_array($filetype, $allowed_mimes, true)) {
                Logger::write('Invalid filetype: ' . $filetype . ', allowed(' . implode(', ', $allowed_mimes) . ')');
                return new \WP_Error('IWP_FS_4', __('Invalid filetype.', 'jc-importer'));
            }
        }

        if (!copy($source, $destination)) {
            return new \WP_Error('IWP_FS_4', sprintf(__('Unable to copy file: %s.', 'jc-importer'), $source));
        }

        $type = $this->get_file_mime($source);
        Logger::write('Copied file: ' . $destination . ' -type=' . $filetype . ' -mime=' . $type);
        return true;
    }

    public function upload_file($attachment, $allowed_mimes = null)
    {
        // use built in wordpress file upload
        if (!function_exists('wp_handle_upload')) {
            require_once ABSPATH . "wp-admin" . '/includes/file.php';
        }

        $uploaded_file = wp_handle_upload($attachment, ['test_form' => false, 'test_type' => false]);

        if (isset($uploaded_file['error'])) {
            Logger::write($uploaded_file['error']);
            return new \WP_Error('IWP_FS_UF', $uploaded_file['error']);
        }

        $file = $uploaded_file['file'];
        $type = $uploaded_file['type'];

        $filetype = $this->check_mime_header($uploaded_file['type']);

        // if header doesnt match check for file extension.
        if (!$filetype) {
            $filetype = $this->get_filetype_from_ext($attachment['name']);
        }

        if (!is_null($allowed_mimes) && !$this->uploaded_file_is_allowed($file, $filetype, $allowed_mimes)) {
            @unlink($file);
            Logger::write('Invalid filetype: ' . $filetype . ', allowed(' . implode(', ', $allowed_mimes) . ')');
            return new \WP_Error('IWP_FS_4', __('Invalid filetype.', 'jc-importer'));
        }

        Logger::write('Uploaded file: ' . $file . ' -type=' . $filetype . ' -mime=' . $type);

        return array(
            'dest' => $file,
            'type' => $filetype,
            'mime' => $type
        );
    }

    public function download_file($remote_url, $filetype = null, $allowed_mimes = null, $override_filename = null, $prefix = '')
    {
        $remote_url_temp = strtok($remote_url, '?');

        if (!is_null($allowed_mimes)) {
            if (is_null($filetype)) {
                $filetype = $this->get_filetype_from_ext($remote_url_temp);
            }
            if (!in_array($filetype, $allowed_mimes, true)) {
                Logger::write('Invalid filetype: ' . $filetype . ', allowed(' . implode(', ', $allowed_mimes) . ')');
                return new \WP_Error('IWP_FS_4', __('Invalid filetype.', 'jc-importer'));
            }
        }

        $wp_upload_dir = wp_upload_dir();
        $filename = !empty($override_filename) ? $override_filename : $prefix . basename($remote_url_temp);

        // force extension of file if it doesnt match 
        if ($filetype === 'xml') {
            if (preg_match('/\.(xml|zip|gz)$/', $filename) === 0) {
                $filename .= '.xml';
            }
        } elseif ($filetype === 'csv') {
            if (preg_match('/\.(csv|zip|gz)$/', $filename) === 0) {
                $filename .= '.csv';
            }
        } elseif ($filetype === 'json') {
            if (preg_match('/\.(json|zip|gz)$/', $filename) === 0) {
                $filename .= '.json';
            }
        }

        if (self::filename_has_blocked_extension($filename)) {
            if (is_string($filetype) && preg_match('/^[a-z0-9]+$/', $filetype) && !self::is_blocked_import_extension($filetype)) {
                $filename .= '.' . strtolower($filetype);
            } else {
                Logger::write('Invalid filetype: ' . $filetype . ', filename=' . $filename);
                return new \WP_Error('IWP_FS_4', __('Invalid filetype.', 'jc-importer'));
            }
        }

        if (!is_null($allowed_mimes) && !$this->is_import_filename_allowed($filename, $allowed_mimes)) {
            Logger::write('Invalid filetype: ' . $filetype . ', allowed(' . implode(', ', $allowed_mimes) . ')');
            return new \WP_Error('IWP_FS_4', __('Invalid filetype.', 'jc-importer'));
        }

        $dest    = wp_unique_filename($wp_upload_dir['path'], $filename);
        $wp_dest = $wp_upload_dir['path'] . '/' . $dest;
        touch($wp_dest);

        /**
         * @var Http $http
         */
        $http = Container::getInstance()->get('http');

        $headers = [];
        if ($filetype === 'xml') {
            $headers['Content-Type'] = 'text/xml';
            $headers['Accept'] = 'text/xml';
        } elseif ($filetype === 'csv') {
            $headers['Content-Type'] = 'text/csv';
            $headers['Accept'] = 'text/csv';
        } elseif ($filetype === 'json') {
            $headers['Content-Type'] = 'application/json';
            $headers['Accept'] = 'application/json';
        }

        $result = $http->download_file_stream($remote_url, $wp_dest, $headers);
        if (is_wp_error($result)) {
            @unlink($wp_dest);
            Logger::write($result->get_error_message());
            return $result;
        }

        if (is_string($result)) {
            $filename = !empty($override_filename) ? $override_filename : $prefix . basename($result);
            $rename_allowed = !self::filename_has_blocked_extension($filename);
            if ($rename_allowed && !is_null($allowed_mimes)) {
                $rename_allowed = $this->is_import_filename_allowed($filename, $allowed_mimes);
            }

            // Ignore Content-Disposition names that would replace the saved file with a disallowed extension.
            if ($rename_allowed) {
                $dest    = wp_unique_filename($wp_upload_dir['path'], $filename);
                $wp_tmp_dest = $wp_upload_dir['path'] . '/' . $dest;

                if (copy($wp_dest, $wp_tmp_dest)) {
                    Logger::write('Rename file: ' . $wp_dest . ' -output=' . $wp_tmp_dest);
                    unlink($wp_dest);
                    $wp_dest = $wp_tmp_dest;
                }
            }
        }

        $exists = $this->file_exists($wp_dest);
        if (is_wp_error($exists)) {
            return $exists;
        }

        $type = $this->get_file_mime($wp_dest);
        Logger::write('Downloaded file: ' . $wp_dest . ' -type=' . $filetype . ' -mime=' . $type);

        return array(
            'dest' => $wp_dest,
            'type' => $filetype,
            'mime' => $type
        );
    }

    public function file_exists($src)
    {
        try {
            if (!is_string($src) || $src === '' || !file_exists($src)) {
                throw new \Exception(sprintf(__("File not found: %s", 'jc-importer'), is_string($src) ? $src : ''));
            }

            $size = filesize($src);
            if ($size == 0) {
                unlink($src);
                throw new \Exception(sprintf(__("File not found or empty: %s", 'jc-importer'), $src));
            }
        } catch (\Exception $e) {
            return new \WP_Error('IWP_FS_8', $e->getMessage());
        }

        return true;
    }

    public function copy_file($remote_url, $allowed_mimes = null, $override_filename = null, $prefix = '', $filetype = null)
    {
        $remote_url = strtok($remote_url, '?');

        $wp_upload_dir = wp_upload_dir();

        $filename = !empty($override_filename) ? $override_filename : $prefix . basename($remote_url);
        if (self::filename_has_blocked_extension($filename) || (!is_null($allowed_mimes) && !$this->is_import_filename_allowed($filename, $allowed_mimes))) {
            Logger::write('Invalid filetype for local copy: ' . $filename);
            return new \WP_Error('IWP_FS_4', __('Invalid filetype.', 'jc-importer'));
        }

        $dest    = wp_unique_filename($wp_upload_dir['path'], $filename);
        $wp_dest = $wp_upload_dir['path'] . '/' . $dest;

        $result = $this->copy($remote_url, $wp_dest, $allowed_mimes, $filetype);
        if (is_wp_error($result)) {
            return $result;
        }

        return array(
            'dest' => $wp_dest,
            'type' => is_null($filetype) ? $this->get_filetype($wp_dest) : $filetype,
            'mime' => $this->get_file_mime($wp_dest)
        );
    }

    public function string_to_file($string, $filename)
    {
        if (self::filename_has_blocked_extension($filename)) {
            return new \WP_Error('IWP_FS_SF', __('Invalid filetype.', 'jc-importer'));
        }

        $wp_upload_dir = wp_upload_dir();
        $dest    = wp_unique_filename($wp_upload_dir['path'], $filename);
        $wp_dest = $wp_upload_dir['path'] . '/' . $dest;

        if (file_put_contents($wp_dest, $string) === false) {
            return new \WP_Error('IWP_FS_SF', __("Unable to write string to file", 'jc-importer'));
        }

        return array(
            'dest' => $wp_dest,
            'type' => $this->get_filetype($wp_dest),
            'mime' => $this->get_file_mime($wp_dest)
        );
    }



    /**
     * Get and/or create the plugins tmp directory
     *
     * @return string
     */

    public function get_temp_directory($url = false, $folder = 'importwp')
    {
        $dir = wp_upload_dir();

        $base = $url ? $dir['baseurl'] : $dir['basedir'];
        $ds = $url ? '/' : DIRECTORY_SEPARATOR;
        $path = $base . $ds . $folder;

        // create folders and files if required, force to be dir path instead of url.
        $dir_path = $dir['basedir'] . DIRECTORY_SEPARATOR . $folder;
        if (!is_dir($dir_path)) {
            mkdir($dir_path);
        }

        $this->write_directory_protection($dir_path, $folder);

        if (!file_exists($dir_path . '/index.html')) {
            touch($dir_path . '/index.html');
        }

        return $path;
    }

    /**
     * Write web-server protection for plugin working directories.
     *
     * importwp stays denied. exportwp only disables indexes so scheduled
     * feeds can be fetched from a stable unguessable URL.
     *
     * @param string $dir_path
     * @param string $folder
     * @return void
     */
    public function write_directory_protection($dir_path, $folder = 'importwp')
    {
        $htaccess = $dir_path . '/.htaccess';
        $rules = $this->get_directory_protection_rules($folder);
        $current = file_exists($htaccess) ? file_get_contents($htaccess) : '';

        if ($current !== $rules) {
            file_put_contents($htaccess, $rules);
        }
    }

    /**
     * @param string $folder
     * @return string
     */
    public function get_directory_protection_rules($folder = 'importwp')
    {
        if ($folder === 'exportwp') {
            return "# Scheduled export feeds are fetched by remote sites.
# Keep directory listing off; file access uses unguessable names.
Options -Indexes
";
        }

        return "# Apache 2.4+
<IfModule mod_authz_core.c>
    Require all denied
</IfModule>

# Apache 2.2 and older (or when mod_authz_core isn't available)
<IfModule !mod_authz_core.c>
    Deny from all
</IfModule>";
    }

    /**
     * Whether a path looks absolute (Unix or Windows).
     *
     * @param string $path
     * @return bool
     */
    public static function is_absolute_path($path)
    {
        if (!is_string($path) || $path === '') {
            return false;
        }

        if ($path[0] === '/' || $path[0] === '\\') {
            return true;
        }

        return strlen($path) > 2 && ctype_alpha($path[0]) && $path[1] === ':';
    }

    /**
     * Convert an absolute path under the uploads basedir to a relative path.
     * Paths outside uploads are returned unchanged.
     *
     * @param string $path
     * @return string
     */
    public static function to_uploads_relative_path($path)
    {
        $path = wp_normalize_path((string) $path);
        $basedir = wp_normalize_path(untrailingslashit(wp_upload_dir()['basedir']));

        if ($path === $basedir) {
            return '';
        }

        if (strpos($path, $basedir . '/') === 0) {
            return ltrim(substr($path, strlen($basedir)), '/');
        }

        return $path;
    }

    /**
     * Resolve a stored importer file path to an absolute path under the current uploads directory.
     *
     * Avoids calling file_exists() on legacy absolute paths that may sit outside open_basedir
     * after a site move / hosting path change.
     *
     * @param string $stored
     * @return string|false Absolute filesystem path if the file exists, otherwise false.
     */
    public static function resolve_importer_file_path($stored)
    {
        if (!is_string($stored) || $stored === '') {
            return false;
        }

        $stored = wp_normalize_path(trim($stored));
        $basedir = wp_normalize_path(untrailingslashit(wp_upload_dir()['basedir']));
        $candidates = [];

        if (self::is_absolute_path($stored)) {
            if (strpos($stored, $basedir . '/') === 0 || $stored === $basedir) {
                $candidates[] = $stored;
            } else {
                // Remap legacy absolute paths that still contain the importwp suffix.
                if (preg_match('#/(importwp(?:/[^/]+)*/.+)$#', $stored, $matches)) {
                    $candidates[] = $basedir . '/' . ltrim($matches[1], '/');
                }
                $candidates[] = $basedir . '/importwp/uploads/' . basename($stored);
            }
        } else {
            $candidates[] = $basedir . '/' . ltrim($stored, '/');
        }

        foreach (array_unique($candidates) as $candidate) {
            $candidate = wp_normalize_path($candidate);

            // Never probe paths outside the current uploads basedir (open_basedir safe).
            if ($candidate !== $basedir && strpos($candidate, $basedir . '/') !== 0) {
                continue;
            }

            if (file_exists($candidate)) {
                return $candidate;
            }
        }

        return false;
    }

    public function check_mime_header($mime)
    {
        switch ($mime) {
            case 'text/comma-separated-values':
            case 'text/csv':
            case 'application/csv':
            case 'application/excel':
            case 'application/vnd.ms-excel':
            case 'application/vnd.msexcel':
            case 'text/anytext':
            case 'text/plain':
                return 'csv';
            case 'text/xml':
            case 'application/xml':
            case 'application/x-xml':
                return 'xml';
            case 'application/json':
            case 'text/json':
                return 'json';
        }

        return $this->event_handler->run('importer.allowed_mime_types', [false, $mime]);
    }

    public function get_filetype($file)
    {
        $mime_type = $this->get_file_mime($file);
        if ($mime_type) {
            return $this->check_mime_header($mime_type);
        }

        return $this->get_filetype_from_ext($file);
    }

    public function get_file_mime($file)
    {
        $check = wp_check_filetype_and_ext($file, basename($file));
        return $check['type'];
    }

    public function get_filetype_from_ext($file)
    {
        $filename = basename((string) $file);
        $ext = strtolower((string) pathinfo($filename, PATHINFO_EXTENSION));

        // data.xml.zip / data.csv.gz are containers. Type them by the wrapped extension.
        if (in_array($ext, ['zip', 'gz'], true)) {
            $wrapped = preg_replace('/\.(zip|gz)$/i', '', $filename);
            $ext = strtolower((string) pathinfo($wrapped, PATHINFO_EXTENSION));
        }

        $filetype = null;
        if ($ext === 'csv') {
            $filetype = 'csv';
        } elseif ($ext === 'xml') {
            $filetype = 'xml';
        } elseif ($ext === 'json') {
            $filetype = 'json';
        }

        $filetype = apply_filters('iwp/get_filetype_from_ext', $filetype, $file);

        return $filetype;
    }

    /**
     * Extensions that must never be written into the uploads directory.
     *
     * @return string[]
     */
    public static function blocked_import_extensions()
    {
        return [
            'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'phtml', 'pht', 'phar', 'phps',
            'cgi', 'pl', 'asp', 'aspx', 'jsp', 'sh', 'bash', 'exe', 'dll', 'so',
            'htaccess', 'ini', 'shtml',
        ];
    }

    /**
     * @param string $ext
     * @return bool
     */
    public static function is_blocked_import_extension($ext)
    {
        $ext = strtolower(ltrim((string) $ext, '.'));
        if ($ext === '') {
            return false;
        }

        return in_array($ext, self::blocked_import_extensions(), true);
    }

    /**
     * @param string $filename
     * @return bool
     */
    public static function filename_has_blocked_extension($filename)
    {
        $parts = explode('.', basename((string) $filename));
        // The first segment is the file name. Later segments are extensions,
        // so feed.php.xml and feed.php.zip are rejected along with feed.php.
        array_shift($parts);

        foreach ($parts as $part) {
            if (self::is_blocked_import_extension($part)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a filename may be stored for an importer datasource.
     * Zip and gz containers are allowed; their contents are validated on extract.
     *
     * @param string $filename
     * @param string[] $allowed_extensions
     * @return bool
     */
    public function is_import_filename_allowed($filename, $allowed_extensions)
    {
        if (self::filename_has_blocked_extension($filename)) {
            return false;
        }

        $ext = strtolower((string) pathinfo(basename((string) $filename), PATHINFO_EXTENSION));
        if ($ext === '') {
            return false;
        }

        if (in_array($ext, ['zip', 'gz'], true)) {
            return true;
        }

        $allowed = [];
        foreach ((array) $allowed_extensions as $allowed_ext) {
            $allowed[] = strtolower((string) $allowed_ext);
        }

        if (in_array($ext, $allowed, true)) {
            return true;
        }

        $detected = $this->get_filetype_from_ext($filename);

        return is_string($detected) && in_array(strtolower($detected), $allowed, true);
    }

    /**
     * @param string $file
     * @param string|false|null $filetype
     * @param string[] $allowed_mimes
     * @return bool
     */
    private function uploaded_file_is_allowed($file, $filetype, $allowed_mimes)
    {
        if (!$this->is_import_filename_allowed(basename($file), $allowed_mimes)) {
            return false;
        }

        $extension = strtolower((string) pathinfo(basename($file), PATHINFO_EXTENSION));
        if (in_array($extension, ['zip', 'gz'], true)) {
            return true;
        }

        return $filetype && in_array($filetype, $allowed_mimes, true);
    }
}
