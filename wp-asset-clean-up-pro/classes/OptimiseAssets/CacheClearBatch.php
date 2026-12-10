<?php

namespace WpAssetCleanUp\OptimiseAssets;

use WpAssetCleanUp\Misc;

if ( ! defined('ABSPATH') ) {
    exit;
}

/**
 * Resumable manual cleanup. Keep directory cursors in WordPress and stream the
 * deletion queue to disk so a large flat directory never becomes a PHP array.
 */
class CacheClearBatch
{
    /**
     * Transient that stores the scan and deletion cursors for the current job.
     */
    const STATE_KEY = '_' . WPACU_PLUGIN_ID . '_cache_clear_batch';

    /**
     * Advance a manual cache clear and return its current progress.
     *
     * @param string $job Job ID from the previous request, or an empty string to start or join a job.
     *
     * @return array
     *
     * @throws \RuntimeException
     */
    public static function advance($job)
    {
        $root = WP_CONTENT_DIR . OptimizeCommon::getRelPathPluginCacheDir();

        if ( OptimizeCommon::doNotClearCache() || ( ! is_dir($root) && ! wp_mkdir_p($root) ) ) {
            throw new \RuntimeException('Cache directory unavailable.');
        }

        $root = realpath($root);

        if ($root === false) {
            throw new \RuntimeException('Cache directory unavailable.');
        }

        // Keep the inode for the lock even after truncating the finished queue.
        $root  = wp_normalize_path($root);
        $path  = $root . '/.wpacu-clear-' . substr(wp_hash($root), 0, 24) . '.dat';
        $queue = is_link($path) ? false : @fopen($path, 'c+b');

        if ( ! $queue ) {
            throw new \RuntimeException('Cannot open the cache cleanup queue.');
        }

        try {
            if ( ! flock($queue, LOCK_EX | LOCK_NB) ) {
                return array(
                    'phase' => 'busy',
                    'job'   => $job
                );
            }

            $state = get_transient(self::STATE_KEY);

            if ( $job !== '' && ( ! $state || $job !== $state['job'] ) ) {
                throw new \RuntimeException('The cleanup session expired. Start again.');
            }

            if ( ! $state || ($state['phase'] === 'done' && $job === '') ) {
                $state = self::start();
            }

            if ($state['phase'] === 'scan') {
                // A request interrupted before its checkpoint may have appended extra entries.
                if (fstat($queue)['size'] < $state['length']) {
                    delete_transient(self::STATE_KEY);

                    throw new \RuntimeException('The cache cleanup queue is incomplete.');
                }

                if ( ! ftruncate($queue, $state['length']) || fseek($queue, $state['length']) !== 0 ) {
                    throw new \RuntimeException('Cannot resume the cache cleanup queue.');
                }

                self::scan($root, $queue, $state);

                if ( ! fflush($queue) ) {
                    throw new \RuntimeException('Cannot save the cache cleanup queue.');
                }

                $state['length'] = ftell($queue);
            }

            if ($state['phase'] === 'clear') {
                self::clear($root, $queue, $state);
            }

            if ( ! set_transient(self::STATE_KEY, $state, DAY_IN_SECONDS) && get_transient(self::STATE_KEY) !== $state ) {
                throw new \RuntimeException('Cannot save cache cleanup progress.');
            }

            if ($state['phase'] === 'done') {
                ftruncate($queue, 0);
            }

            return array_intersect_key(
                $state,
                array_flip(array('job', 'phase', 'scanned', 'total', 'processed', 'cleared', 'failed'))
            );
        } finally {
            fclose($queue);
        }
    }

    /**
     * Initialize the scan cursors and capture the age cutoffs for the entire job.
     *
     * @return array
     */
    private static function start()
    {
        do_action('wpacu_clear_cache_before');

        list($assetCutoff, $inlineCutoff) = OptimizeCommon::cacheClearCutoffs();

        $host = (string) parse_url(site_url(), PHP_URL_HOST);
        $site = rtrim('_storage/' . $host . parse_url(site_url(), PHP_URL_PATH), '/');

        return array(
            'job'       => wp_generate_uuid4(),
            'phase'     => 'scan',
            'stack'     => array(array('_storage', 0), array('js', 0), array('css', 0)),
            'length'    => 0,
            'offset'    => 0,
            'scanned'   => 0,
            'total'     => 0,
            'processed' => 0,
            'cleared'   => 0,
            'failed'    => 0,
            'cutoff'    => $assetCutoff,
            'inline'    => $inlineCutoff,
            'host'      => $host,
            'targets'   => array(
                '_storage/item/',
                $site . '/category/',
                $site . '/author/',
                $site . '/tag/'
            )
        );
    }

    /**
     * Append eligible files and directories to the queue until the scan deadline.
     *
     * @param string $root Normalized cache root.
     * @param resource $queue Open queue stream.
     * @param array $state Job state updated in place.
     *
     * @return void
     *
     * @throws \RuntimeException
     */
    private static function scan($root, $queue, &$state)
    {
        $deadline = microtime(true) + 1.0;
        $handles  = array();

        try {
            while ($state['stack'] && microtime(true) < $deadline) {
                $depth = count($state['stack']) - 1;
                list($dir, $skip) = $state['stack'][$depth];
                $path = $root . '/' . $dir;

                if ( ! isset($handles[$depth]) ) {
                    if ( ! self::samePath($path) || ! is_dir($path) ) {
                        array_pop($state['stack']);
                        continue;
                    }

                    $handle = @opendir($path);

                    if ( ! $handle ) {
                        ++$state['failed'];
                        array_pop($state['stack']);
                        continue;
                    }

                    $handles[$depth] = $handle;
                    $resumeStarted   = microtime(true);

                    while ($skip-- > 0 && readdir($handle) !== false) {
                        // Only skip names; filesystem metadata is read once per scan.
                    }

                    if ($state['stack'][$depth][1] > 0) {
                        $deadline += microtime(true) - $resumeStarted;
                    }
                }

                $name = readdir($handles[$depth]);

                if ($name === false) {
                    closedir($handles[$depth]);
                    unset($handles[$depth]);
                    array_pop($state['stack']);

                    if (self::pruneDirectory($dir, $state)) {
                        self::append($queue, 'D', $dir);
                    }

                    continue;
                }

                ++$state['stack'][$depth][1];

                if ($name === '.' || $name === '..') {
                    continue;
                }

                $relative = $dir . '/' . $name;

                if (is_link($root . '/' . $relative)) {
                    continue;
                }

                if (is_dir($root . '/' . $relative)) {
                    $state['stack'][] = array($relative, 0);
                    continue;
                }

                ++$state['scanned'];

                if (self::eligible($root, $relative, $state)) {
                    self::append($queue, 'F', $relative);
                    ++$state['total'];
                }
            }
        } finally {
            foreach ($handles as $handle) {
                closedir($handle);
            }
        }

        if ( ! $state['stack'] ) {
            $state['phase'] = 'clear';
        }
    }

    /**
     * Check that the path still resolves to its original location.
     *
     * @param string $path Normalized absolute path.
     *
     * @return bool
     */
    private static function samePath($path)
    {
        $resolved = realpath($path);

        return $resolved !== false && wp_normalize_path($resolved) === $path;
    }

    /**
     * Write one entry to the deletion queue.
     *
     * @param resource $queue Open queue stream.
     * @param string $type F for a file or D for a directory.
     * @param string $relative Path relative to the cache root.
     *
     * @return void
     *
     * @throws \RuntimeException
     */
    private static function append($queue, $type, $relative)
    {
        $record = $type . base64_encode($relative) . "\n";

        if (fwrite($queue, $record) !== strlen($record)) {
            throw new \RuntimeException('Cannot write the cache cleanup queue.');
        }
    }

    /**
     * Check whether the path belongs to a storage prefix selected for cleanup.
     *
     * @param string $relative Path relative to the cache root.
     * @param array $state Current job state.
     *
     * @return bool
     */
    private static function targetedStorage($relative, $state)
    {
        foreach ($state['targets'] as $prefix) {
            if (strpos($relative, $prefix) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Check whether an empty directory may be removed during cleanup.
     *
     * @param string $dir Directory relative to the cache root.
     * @param array $state Current job state.
     *
     * @return bool
     */
    private static function pruneDirectory($dir, $state)
    {
        return $dir === 'css' || $dir === 'js' || OptimizeCommon::isMirroredAssetDirectory($dir)
            || strpos($dir, 'js/logged-in/') === 0 || strpos($dir, 'css/logged-in/') === 0
            || self::targetedStorage($dir . '/', $state)
            || (strpos($dir, '_storage/') === 0 && strpos($dir, '/.') === false
                && $state['host'] !== '' && strpos($dir, $state['host']) !== false);
    }

    /**
     * Check file type, storage location and age against the job cutoffs.
     *
     * @param string $root Normalized cache root.
     * @param string $relative File path relative to the cache root.
     * @param array $state Current job state.
     *
     * @return bool
     */
    private static function eligible($root, $relative, $state)
    {
        $ext     = strrchr(basename($relative), '.');
        $storage = $ext === '.txt' || $ext === '.json';

        if ( ! $storage && $ext !== '.css' && $ext !== '.js' ) {
            return false;
        }

        if ( strpos($relative, '_storage/') === 0 && ! self::targetedStorage($relative, $state)
            && ( ! $storage || strpos($relative, '/.') !== false ) ) {
            return false;
        }

        $path = $root . '/' . $relative;

        if ( ! is_file($path) ) {
            return false;
        }

        if ($storage) {
            return true;
        }

        $inline = substr($ext, 1) . '/' . OptimizeCommon::$optimizedSingleFilesDir . '/inline';
        $cutoff = dirname($relative) === $inline ? max($state['cutoff'], $state['inline']) : $state['cutoff'];
        $mtime  = @filemtime($path);

        return $mtime !== false && $mtime < $cutoff;
    }

    /**
     * Process queued entries until the deadline, rechecking each path before removal.
     *
     * @param string $root Normalized cache root.
     * @param resource $queue Open queue stream.
     * @param array $state Job state updated in place.
     *
     * @return void
     *
     * @throws \RuntimeException
     */
    private static function clear($root, $queue, &$state)
    {
        $deadline = microtime(true) + 1.0;

        if (fseek($queue, $state['offset']) !== 0 || fstat($queue)['size'] !== $state['length']) {
            delete_transient(self::STATE_KEY);

            throw new \RuntimeException('The cache cleanup queue is incomplete.');
        }

        clearstatcache(true);

        while (microtime(true) < $deadline && ($record = fgets($queue, 65536)) !== false) {
            $relative = base64_decode(substr($record, 1), true);

            if ( $relative === false || ! preg_match('~^(?:js|css|_storage)(?:/|$)~D', $relative)
                || strpos($relative, "\0") !== false || substr($record, -1) !== "\n"
                || ($record[0] !== 'D' && $record[0] !== 'F') ) {
                delete_transient(self::STATE_KEY);

                throw new \RuntimeException('The cache cleanup queue is invalid.');
            }

            $path = $root . '/' . $relative;

            // Directories and files can be replaced while another request regenerates assets.
            if ($record[0] === 'D') {
                if (self::samePath($path) && self::pruneDirectory($relative, $state)) {
                    Misc::removeEmptyDirectory($path);
                }
            } else {
                ++$state['processed'];

                if (self::samePath($path) && self::eligible($root, $relative, $state)) {
                    if (@unlink($path)) {
                        ++$state['cleared'];
                    } elseif (file_exists($path)) {
                        ++$state['failed'];
                    }
                }
            }
        }

        $state['offset'] = ftell($queue);

        if ($state['offset'] === $state['length']) {
            OptimizeCommon::finishCacheCleanup();
            $state['phase'] = 'done';
        }
    }
}
