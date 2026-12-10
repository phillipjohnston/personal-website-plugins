<?php
/** @noinspection MultipleReturnStatementsInspection */

namespace WpAssetCleanUp;

use WpAssetCleanUp\OptimiseAssets\CombineCssImports;
use WpAssetCleanUp\OptimiseAssets\OptimizeCss;
use WpAssetCleanUp\OptimiseAssets\OptimizeJs;

/**
 * Class FileSystem
 * @package WpAssetCleanUp
 */
class FileSystem
{
	/**
	 * @return bool|\WP_Filesystem_Direct
	 */
	public static function init()
	{
		if ( ! defined('WPACU_FS_USED') && ! class_exists('\WP_Filesystem_Base') && ! class_exists('\WP_Filesystem_Direct') ) {
			$wpFileSystemBase   = ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
			$wpFileSystemDirect = ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';

			if (is_file($wpFileSystemBase) && is_file($wpFileSystemDirect)) {
				// Make sure to use the 'direct' method as it's the most effective in this scenario
				require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
				require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
				define('WPACU_FS_USED', true);
			} else {
				// Do not use WordPress FileSystem Direct (fallback to default PHP functions)
				define('WPACU_FS_USED', false);
			}
		}

		if (wpacuIsDefinedConstant('WPACU_FS_USED')) {
			return new \WP_Filesystem_Direct( new \StdClass() );
		}

		return false;
	}

    /**
     * @param string $localPathToFile
     * @param string $alter
     * @param bool $hadImports Whether the file may depend on other stylesheets.
     *
     * @return false|string
     */
    public static function fileGetContents($localPathToFile, $alter = '', &$hadImports = false)
    {
        $content = self::fileJustGetContents($localPathToFile);

        // Inside a combined file, a UTF-8 BOM is no longer at the start and hides the next CSS rule.
        if ($alter === 'combine_css_imports' && is_string($content) && strncmp($content, "\xEF\xBB\xBF", 3) === 0) {
            $content = substr($content, 3);
        }

        $hadImports = $alter === 'combine_css_imports' && is_string($content) && OptimizeCss::hasImportRule($content);

        if ($hadImports) {
            return (new CombineCssImports())->resolveStylesheet($localPathToFile, $content);
        }
        return $content;
    }

	/**
	 * Fetch the contents of the targeted file without any alteration
	 *
	 * @param $localPathToFile
	 *
	 * @return false|string
	 */
	public static function fileJustGetContents($localPathToFile)
	{
		// Fallback
		if (! self::init()) {
			return @file_get_contents($localPathToFile);
		}

		return self::init()->get_contents($localPathToFile);
	}

    /**
     * Publish an individual optimized file only after the complete asset is ready to serve.
     */
    public static function writeOptimizedAsset($itemDirectory, $filename, $contents)
    {
        $parts = explode('/', $filename);
        $name  = array_pop($parts);
        if ( ! preg_match('~^[^/\\\\\x00]+\.(?:css|js)$~D', $name) || is_link(dirname($itemDirectory)) || is_link($itemDirectory) ) {
            return false;
        }

        $directory = $itemDirectory;
        if ( ! is_dir($directory) && ! wp_mkdir_p($directory) && ! is_dir($directory) ) {
            return false;
        }
        foreach ($parts as $part) {
            if ( ! preg_match('~^[a-zA-Z0-9_-]+$~D', $part) ) {
                return false;
            }
            $directory .= '/' . $part;
            if ( is_link($directory) || ( ! is_dir($directory) && ! @mkdir($directory, FS_CHMOD_DIR) && ! is_dir($directory) ) ) {
                return false;
            }
        }

        $temporary = @tempnam($directory, '.wpacu-');
        if ($temporary === false) {
            return false;
        }
        $target = $directory . '/' . $name;
        try {
            if (realpath(dirname($temporary)) !== realpath($directory) || is_link($target)) {
                return false;
            }
            $written = self::filePutContents($temporary, $contents);
            if ( ! $written || (is_int($written) && $written !== strlen($contents)) || ! @chmod($temporary, FS_CHMOD_FILE) ) {
                return false;
            }
            return @rename($temporary, $target);
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

	/**
	 * @param $localPathToFile
	 * @param $contents
	 *
	 * @return bool
	 */
	public static function filePutContents($localPathToFile, $contents)
	{
        $return = false; // default

		if (  (strpos($localPathToFile, WP_CONTENT_DIR . OptimizeCss::getRelPathCssCacheDir()) !== false && ! is_dir(dirname($localPathToFile)))
			|| (strpos($localPathToFile, WP_CONTENT_DIR . OptimizeJs::getRelPathJsCacheDir())  !== false && ! is_dir(dirname($localPathToFile)))
			) {
			$dirToCreate = dirname( $localPathToFile );
			try {
				mkdir( $dirToCreate, FS_CHMOD_DIR, true );
			} catch (\Exception $e) {
				error_log( WPACU_PLUGIN_TITLE . ': Could not make directory ' . $dirToCreate . ' / Error: '.$e->getMessage() );
			}
		}

		// Fallback
		try {
			if ( ! self::init() ) {
				$return = file_put_contents( $localPathToFile, $contents );
			} else {
				$return = self::init()->put_contents( $localPathToFile, $contents, FS_CHMOD_FILE );
			}
		} catch ( \Exception $e ) {
			error_log( WPACU_PLUGIN_TITLE . ': Could not write to ' . $localPathToFile . ' / Error: '.$e->getMessage() );
		}

		return $return;
	}
}
