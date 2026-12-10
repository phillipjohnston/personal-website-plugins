<?php
namespace WpAssetCleanUpPro;

if ( ! defined('ABSPATH') ) {
    exit;
}

/**
 * Validate the identity of a store release before displaying or installing its update.
 */
final class PackageIdentityPro
{
    /**
     * The store builds ZIPs with this numeric version and may append a prerelease suffix.
     *
     * @param mixed $version
     *
     * @return bool
     */
    private static function validVersion($version)
    {
        return is_string($version) && strlen($version) <= 48
            && preg_match('/^\d+(?:\.\d+){1,5}(?:[-.]?(?:alpha|beta|rc)[.-]?\d*)?$/iD', $version) === 1;
    }

    /**
     * @param mixed $url
     * @param string $version
     * @param bool $rollback Rollbacks receive a freshly signed, direct S3 URL.
     *
     * @return bool
     */
    public static function validUrl($url, $version, $rollback = false)
    {
        if ( ! self::validVersion($version) || ! is_string($url) || strlen($url) > 16384
            || preg_match('/[\x00-\x20\x7f\\\\]/', $url) ) {
            return false;
        }

        $parts = wp_parse_url($url);

        if ( ! isset($parts['scheme'], $parts['host'], $parts['path']) || $parts['scheme'] !== 'https'
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || (isset($parts['port']) && $parts['port'] !== 443) ) {
            return false;
        }

        $host  = strtolower($parts['host']);
        $path  = $parts['path'];
        $store = in_array($host, array('www.gabelivan.com', 'gabelivan.com'), true);
        $s3    = preg_match('/^(?:[a-z0-9-]+\.)*s3(?:[.-](?:dualstack\.)?[a-z0-9-]+)?\.amazonaws\.com(?:\.cn)?$/D', $host) === 1;

        if ($store && strpos($path, '/edd-sl/package_download/') === 0) {
            return ! $rollback && ! isset($parts['query']) && self::validStoreToken(substr($path, strlen('/edd-sl/package_download/')));
        }

        if ( ! $s3 && ($rollback || ! $store) ) {
            return false;
        }

        if ($store && isset($parts['query']) && ! in_array($parts['query'], array('v=' . $version, 'ver=' . $version), true)) {
            return false;
        }

        // Compare the literal final component. Escaped separators, traversal, suffixes
        // and a ZIP name appearing only in query parameters do not identify a release.
        return preg_match('~^/(?:[A-Za-z0-9_.-]+/)*wp-asset-clean-up-pro-v' . preg_quote($version, '~') . '\.zip$~D', $path) === 1
            && preg_match('~/(?:\.|\.\.)/~', $path) === 0;
    }

    /**
     * Store tokens carry expiry, license, download ID, MD5, site URL and beta flag.
     * EDD verifies entitlement and hash server-side. The client only checks routing.
     *
     * @param string $token
     *
     * @return bool
     */
    private static function validStoreToken($token)
    {
        if ( ! preg_match('~^[A-Za-z0-9+]+={0,2}$~D', $token) ) {
            return false;
        }

        $decoded = base64_decode($token, true);

        if ( ! is_string($decoded) || base64_encode($decoded) !== $token || preg_match('/[\x00-\x20\x7f]/', $decoded) ) {
            return false;
        }

        $fields = explode(':', $decoded);

        return count($fields) === 6 && preg_match('/^[1-9][0-9]{0,11}$/D', $fields[0]) === 1
            && $fields[1] !== '' && $fields[2] === '17193' && preg_match('/^[0-9a-f]{32}$/D', $fields[3]) === 1
            && preg_match('~^https?@//[^/]+(?:/.*)?$~D', $fields[4]) === 1 && in_array($fields[5], array('0', '1'), true);
    }

    /**
     * Check both links in an EDD response. Unlicensed releases may have empty links.
     *
     * @param mixed $offer
     *
     * @return bool
     */
    public static function validOffer($offer)
    {
        if ( ! is_object($offer) || ! isset($offer->new_version) || ! self::validVersion($offer->new_version) ) {
            return false;
        }

        if (isset($offer->item_id) && ! in_array($offer->item_id, array(17193, '17193'), true)) {
            return false;
        }

        if (isset($offer->slug) && ! in_array($offer->slug, array('wpacu', WPACU_PLUGIN_SLUG), true)) {
            return false;
        }

        if (isset($offer->name) && ( ! is_string($offer->name) || ! preg_match('/^(?:WP )?Asset CleanUp Pro\b/i', trim($offer->name)))) {
            return false;
        }

        foreach (array('package', 'download_link') as $field) {
            if (isset($offer->{$field}) && $offer->{$field} !== '' && $offer->{$field} !== false
                && ! self::validUrl($offer->{$field}, $offer->new_version)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Discard stale private-package entries in the WordPress network update transient.
     *
     * @param mixed $updates
     *
     * @return mixed
     */
    public static function filterUpdates($updates)
    {
        if ( ! is_object($updates) ) {
            return $updates;
        }

        foreach (array('response', 'no_update') as $field) {
            if ( ! isset($updates->{$field}) ) {
                continue;
            }

            if (is_object($updates->{$field})) {
                $updates->{$field} = (array)$updates->{$field};
            }

            if (is_array($updates->{$field}) && isset($updates->{$field}[WPACU_PLUGIN_BASE])
                && ! self::validOffer($updates->{$field}[WPACU_PLUGIN_BASE])) {
                unset($updates->{$field}[WPACU_PLUGIN_BASE]);
            }
        }

        return $updates;
    }

    /**
     * @return object|false Current validated core update offer, including the temporary rollback offer.
     */
    public static function currentOffer()
    {
        $updates = self::filterUpdates(get_site_transient('update_plugins'));
        $offer   = isset($updates->response[WPACU_PLUGIN_BASE]) ? $updates->response[WPACU_PLUGIN_BASE] : false;

        return self::validOffer($offer) ? $offer : false;
    }
}
