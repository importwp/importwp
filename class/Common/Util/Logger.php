<?php

namespace ImportWP\Common\Util;

use DateTime;
use ImportWP\Common\Filesystem\Filesystem;
use ImportWP\Common\Importer\ImporterManager;
use ImportWP\Container;

class Logger
{
    private static $id = null;
    private static $requestType = null;
    private static $time = -1;
    private static $disabled = false;

    public static function setId($id = null)
    {
        self::$id = $id;
    }

    public static function disable()
    {
        self::$disabled = true;
    }

    public static function setRequestType($requestType = null)
    {
        self::$requestType = $requestType;
    }

    public static function clearRequestType()
    {
        self::$requestType = null;
    }

    public static function timer()
    {
        $tmp = self::$time;
        self::$time = microtime(true);

        return $tmp > -1 ? self::$time - $tmp : 0;
    }

    public static function clear($id)
    {

        /**
         * @var ImporterManager $importer_manager
         */
        $importer_manager = Container::getInstance()->get('importer_manager');
        if (false === $importer_manager->is_debug()) {
            return;
        }

        $log_file = self::getLogFile($id);
        file_put_contents($log_file, '');
    }
    public static function write($message, $id = null, $type = 'DEBUG')
    {
        if (self::$disabled) {
            return;
        }

        if (is_null($id) && !is_null(self::$id) && intval(self::$id) > 0) {
            $id = self::$id;
        }

        /**
         * @var ImporterManager $importer_manager
         */
        $importer_manager = Container::getInstance()->get('importer_manager');
        if (false === $importer_manager->is_debug()) {
            return;
        }

        $log_file = self::getLogFile($id);

        $now = DateTime::createFromFormat('U.u', number_format(microtime(true), 6, '.', ''));
        $log = $now->format('Y-m-d H:i:s.u') . ' ' . $type;
        if (!is_null(self::$requestType)) {
            $log .= ' ' . self::$requestType;
        }

        $log .= ' - ' . $message;

        $log .= ' -memory=' . self::formatBytes(memory_get_usage(), 2);

        file_put_contents($log_file,  $log . "\n", FILE_APPEND);
    }

    public static function debug($message, $id = null)
    {
        self::write($message, $id, 'DEBUG');
    }

    public static function info($message, $id = null)
    {
        self::write($message, $id, 'INFO');
    }

    public static function error($message, $id = null)
    {
        self::write($message, $id, 'ERROR');
    }

    public static function warn($message, $id = null)
    {
        self::write($message, $id, 'WARN');
    }

    public static function getLogFile($id = null, $url = false)
    {
        /**
         * @var Filesystem $filesystem
         */
        $filesystem = Container::getInstance()->get('filesystem');

        $token = self::get_log_token($id);
        $directory = $filesystem->get_temp_directory($url);
        $separator = $url ? '/' : DIRECTORY_SEPARATOR;

        if (is_null($id)) {
            $filename = 'debug-' . $token . '.log';
            $legacy = 'debug.log';
        } else {
            $filename = 'debug-' . intval($id) . '-' . $token . '.log';
            $legacy = 'debug-' . intval($id) . '.log';
        }

        if (!$url) {
            self::maybe_rename_legacy_log($directory . DIRECTORY_SEPARATOR . $legacy, $directory . DIRECTORY_SEPARATOR . $filename);
        }

        return $directory . $separator . $filename;
    }

    /**
     * @param int|null $id
     * @return string
     */
    public static function get_log_token($id = null)
    {
        if (is_null($id)) {
            $token = get_option('iwp_debug_log_token', '');
            if (!is_string($token) || !preg_match('/^[a-f0-9]{32}$/', $token)) {
                $token = bin2hex(random_bytes(16));
                update_option('iwp_debug_log_token', $token, false);
            }

            return $token;
        }

        $token = get_post_meta(intval($id), '_iwp_debug_log_token', true);
        if (!is_string($token) || !preg_match('/^[a-f0-9]{32}$/', $token)) {
            $token = bin2hex(random_bytes(16));
            update_post_meta(intval($id), '_iwp_debug_log_token', $token);
        }

        return $token;
    }

    /**
     * @param string $legacy_path
     * @param string $new_path
     * @return void
     */
    private static function maybe_rename_legacy_log($legacy_path, $new_path)
    {
        if (!file_exists($new_path) && file_exists($legacy_path)) {
            rename($legacy_path, $new_path);
        }
    }

    static function formatBytes($bytes, $precision = 2)
    {
        $units = array('B', 'KB', 'MB', 'GB', 'TB');

        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);

        // Uncomment one of the following alternatives
        $bytes /= pow(1024, $pow);
        // $bytes /= (1 << (10 * $pow)); 

        return round($bytes, $precision) . ' ' . $units[$pow];
    }
}
