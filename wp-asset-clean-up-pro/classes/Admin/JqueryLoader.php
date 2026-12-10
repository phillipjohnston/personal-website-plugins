<?php
namespace WpAssetCleanUp\Admin;

use WpAssetCleanUp\OptimiseAssets\HtmlCleanup;
use WpAssetCleanUp\OwnAssets;

/**
 * Provide the WordPress jQuery library to Asset CleanUp scripts that use it.
 */
class JqueryLoader
{
    /**
     * @var array Scripts in an Asset CleanUp dependency chain that uses jQuery.
     */
    private static $consumers = array();

    /**
     * @var bool
     */
    private static $delayed = false;

    /**
     * @var array WordPress scripts used directly by the plugin.
     */
    private static $requested = array();

    public static function includeConsumer($handle)
    {
        self::$requested[$handle] = true;
    }

    public static function printForQueuedScripts()
    {
        global $wp_scripts;
        if (empty($wp_scripts->queue)) {
            return;
        }

        $seen = array();
        foreach ($wp_scripts->queue as $handle) {
            self::collectConsumers($wp_scripts, $handle, false, $seen);
        }
        if ( ! self::$consumers ) {
            return;
        }

        self::printLibrary();
        if (self::$delayed && is_admin()) {
            // load-scripts.php bypasses script_loader_tag. Keep the editor's core
            // dependencies (e.g. jQuery UI) individually printable in admin.
            foreach (self::$consumers as $handle => $unused) {
                $src = $wp_scripts->registered[$handle]->src;
                if ($src && $wp_scripts->in_default_dir($src) && ! in_array($handle, $wp_scripts->done, true)
                    && ! $wp_scripts->get_data($handle, 'before') && ! $wp_scripts->get_data($handle, 'after')) {
                    wp_add_inline_script($handle, '/* Asset CleanUp jQuery dependency. */', 'before');
                }
            }
        }
    }

    private static function collectConsumers($scripts, $handle, $forPlugin, &$seen)
    {
        if (in_array($handle, array('jquery', 'jquery-core', 'jquery-migrate'), true)) {
            if ($forPlugin) {
                self::$requested[$handle] = true;
            }
            return true;
        }

        $forPlugin = $forPlugin || isset(self::$requested[$handle]) || strpos($handle, WPACU_PLUGIN_ID . '-') === 0 || strpos($handle, 'wpacu-') === 0;
        $context = (int)$forPlugin;
        if (isset($seen[$context][$handle])) {
            return $seen[$context][$handle];
        }

        $seen[$context][$handle] = false;
        if (isset($scripts->registered[$handle])) {
            foreach ($scripts->registered[$handle]->deps as $dependency) {
                if (self::collectConsumers($scripts, $dependency, $forPlugin, $seen)) {
                    $seen[$context][$handle] = true;
                }
            }
        }
        if ($forPlugin && $seen[$context][$handle]) {
            self::$consumers[$handle] = true;
        }
        return $seen[$context][$handle];
    }

    /**
     * Keep each delayed consumer's
     * inline-before, external script and inline-after together in registry order.
     */
    public static function filterScriptTag($tag, $handle)
    {
        if (isset(self::$consumers[$handle]) && $tag !== '') {
            return '<template>' . $tag . '</template>' . OwnAssets::getInlineScriptTag(
                'window.wpacuQueueJqueryScripts(document.currentScript.previousElementSibling);'
            );
        }
        return $tag;
    }

    /**
     * @return void
     */
    public static function printLibrary()
    {
        static $printed = false;
        if ($printed) {
            return;
        }
        $printed = true;

        $scripts = wp_scripts();
        $folder  = 'js/jquery/';
        $minFile = is_file(ABSPATH . WPINC . '/' . $folder . 'jquery.min.js') ? 'jquery.min.js' : 'jquery.js';

        if ( ! isset($scripts->registered['jquery']) ) {
            wp_register_script('jquery', false, array('jquery-core', 'jquery-migrate'));
        }

        $jquery = $scripts->registered['jquery'];
        // Some installations register the library directly on the jquery handle.
        $handle = $jquery->src && ! in_array('jquery-core', $jquery->deps, true) ? 'jquery' : 'jquery-core';

        if ($handle === 'jquery-core' && ! isset($scripts->registered[$handle])) {
            wp_register_script($handle, includes_url($folder . $minFile));
        }
        if (in_array('jquery-migrate', $jquery->deps, true) && ! isset($scripts->registered['jquery-migrate'])) {
            wp_register_script('jquery-migrate', includes_url($folder . 'jquery-migrate.min.js'), array('jquery-core'));
        }

        self::printReadyHelper();

        // A late footer consumer may find the library already printed in the head.
        self::$delayed = in_array($handle, $scripts->done, true);
        $observeTag = static function ($tag, $printedHandle) use ($handle) {
            if ($printedHandle === $handle) {
                // Inspect a copy so the browser receives the developer's exact tag.
                self::$delayed = HtmlCleanup::removeTemporaryAttributes($tag, array('SCRIPT' => array('async', 'defer'))) !== $tag;
            }
            return $tag;
        };

        // Observe only the primary library printed by this registry. Other code,
        // including the private front-end iframe, can run tag filters independently.
        add_filter('script_loader_tag', $observeTag, PHP_INT_MAX, 2);
        try {
            $scripts->do_items(array($handle));
        } finally {
            remove_filter('script_loader_tag', $observeTag, PHP_INT_MAX);
        }
        if (self::$delayed) {
            add_filter('script_loader_tag', array(__CLASS__, 'filterScriptTag'), PHP_INT_MAX, 2);
        }

        // The admin concatenator otherwise bypasses script_loader_tag for Migrate
        // and can put it ahead of the deferred library in load-scripts.php.
        if (self::$delayed && isset(self::$requested['jquery']) && in_array('jquery-migrate', $jquery->deps, true)) {
            $scripts->do_items(array('jquery-migrate'));
        }
        if ( ! self::$delayed ) {
            echo self::fallbackTag($scripts->registered[$handle]->src);
        }
    }

    /**
     * Also used by the isolated front-end manager, which has its own document.
     */
    public static function fallbackTag($primarySrc)
    {
        $folder = 'js/jquery/';
        $minFile = is_file(ABSPATH . WPINC . '/' . $folder . 'jquery.min.js') ? 'jquery.min.js' : 'jquery.js';
        $primaryPath = wp_parse_url($primarySrc, PHP_URL_PATH);
        $file = basename((string)$primaryPath) === 'jquery.min.js' && is_file(ABSPATH . WPINC . '/' . $folder . 'jquery.js')
            ? 'jquery.js' : $minFile;
        $url = includes_url($folder . $file);
        $tag = function_exists('wp_get_script_tag')
            ? wp_get_script_tag(array('src' => $url))
            : '<script src="' . esc_url($url) . '"></script>';

        // A dynamically appended script would race the inline code that follows this tag.
        $encodedTag = wp_json_encode($tag, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        return OwnAssets::getInlineScriptTag(
            'if (document.readyState === "loading" && !(window.jQuery && window.jQuery.fn && window.jQuery.fn.jquery)) { document.write(' . $encodedTag . '); }'
        );
    }

    /**
     * Standalone inline features can wait for an intentionally deferred library.
     * Share a single recovery request among their DOM-ready callbacks.
     */
    public static function printReadyHelper()
    {
        static $printed = false;
        if ($printed) {
            return;
        }
        $printed = true;

        $folder = 'js/jquery/';
        $file = is_file(ABSPATH . WPINC . '/' . $folder . 'jquery.js') ? 'jquery.js' : 'jquery.min.js';
        $url = wp_json_encode(includes_url($folder . $file), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $alternate = is_file(ABSPATH . WPINC . '/' . $folder . 'jquery.min.js') ? includes_url($folder . 'jquery.min.js') : '';
        $alternateUrl = wp_json_encode($alternate, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        $script = <<<JS
(function () {
    var callbacks = [], scripts = [], loading = false, recovering = false;
    var domReady = document.readyState === 'complete';
    var nonce = document.currentScript && document.currentScript.nonce;

    function resume() {
        loading = false;
        drain();
    }

    function drain() {
        var jq = window.jQuery;
        if (loading || !domReady || (!scripts.length && !callbacks.length)) { return; }
        if (!(jq && jq.fn && jq.fn.jquery)) {
            if (recovering) { return; }
            // DOMContentLoaded waits for defer. Async scripts can finish later.
            if (document.readyState !== 'complete' && document.querySelector('script[async]#jquery-core-js, script[async]#jquery-js')) { return; }
            recovering = true;
            var fallback = document.createElement('script');
            var primary = document.getElementById('jquery-core-js') || document.getElementById('jquery-js');
            fallback.src = primary && primary.src && primary.src.split(/[?#]/)[0] === $url && $alternateUrl ? $alternateUrl : $url;
            if (nonce) { fallback.nonce = nonce; }
            fallback.onload = drain;
            fallback.onerror = function () { callbacks.length = scripts.length = 0; };
            document.head.appendChild(fallback);
            return;
        }

        loading = true;
        while (scripts.length) {
            var item = scripts.shift(), original = item.script;
            if (!item.anchor.parentNode) { continue; }
            var tag = document.createElement('script');
            Array.prototype.forEach.call(original.attributes, function (attr) {
                tag.setAttribute(attr.name, attr.value);
            });
            if (original.nonce) { tag.nonce = original.nonce; }
            tag.textContent = original.textContent;
            if (original.hasAttribute('src')) {
                tag.addEventListener('load', resume);
                tag.addEventListener('error', resume);
                item.anchor.parentNode.replaceChild(tag, item.anchor);
                return;
            }
            item.anchor.parentNode.replaceChild(tag, item.anchor);
        }
        loading = false;
        callbacks.splice(0).forEach(function (callback) { jq(callback); });
    }

    window.wpacuQueueJqueryScripts = function (template) {
        Array.prototype.forEach.call(template.content.querySelectorAll('script'), function (script) {
            var anchor = document.createComment('wpacu-script');
            script.parentNode.replaceChild(anchor, script);
            scripts.push({script: script, anchor: anchor});
        });
        template.parentNode.replaceChild(template.content, template);
        if (document.readyState !== 'loading') { drain(); }
    };
    window.wpacuJqueryReady = function (callback) {
        callbacks.push(callback);
        drain();
    };
    function ready() {
        domReady = true;
        drain();
    }
    document.addEventListener('DOMContentLoaded', ready);
    window.addEventListener('load', ready);
})();
JS;
        echo OwnAssets::getInlineScriptTag($script);
    }
}
