<?php
/** @noinspection MultipleReturnStatementsInspection */

namespace WpAssetCleanUp\OptimiseAssets;

use WpAssetCleanUp\Admin\MiscAdmin;
use WpAssetCleanUp\Admin\Plugin;
use WpAssetCleanUp\Admin\Tools;
use WpAssetCleanUp\CleanUp;
use WpAssetCleanUp\Debug;
use WpAssetCleanUp\FileSystem;
use WpAssetCleanUp\HardcodedAssets;
use WpAssetCleanUp\Main;
use WpAssetCleanUp\MainFront;
use WpAssetCleanUp\Menu;
use WpAssetCleanUp\MetaBoxes;
use WpAssetCleanUp\Misc;
use WpAssetCleanUp\MiscArray;
use WpAssetCleanUp\Settings;

/**
 * Class OptimizeCommon
 * @package WpAssetCleanUp
 */
class OptimizeCommon
{
    /**
     * POST field shared by the cache forms in the toolbar and plugin header.
     */
    const CLEAR_CACHE_NONCE_FIELD = 'wpacu_clear_cache_nonce';

    const MINIFY_CACHE_GENERATION = '_' . WPACU_PLUGIN_ID . '_minify_cache_generation';

    /**
     * Pin each site's generation while an optimization is in progress in this request.
     * @var array
     */
    private static $minifyCacheGroups = array();

	/**
	 * @var string
	 */
	public static $relPathPluginCacheDirDefault = '/cache/asset-cleanup/'; // keep forward slash at the end

    /**
     * @var string
     */
    public static $cacheDirNameSingleNoMultiSite = 'one';

	/**
	 * @var string
	 */
	public static $optimizedSingleFilesDir = 'item';

	/**
	 * @var float|int
	 */
	public static $cachedAssetFileExpiresIn = 86400; // 1 day in seconds

	/**
	 * @var array
	 */
	public static $wellKnownExternalHosts = array(
		'googleapis.com',
		'bootstrapcdn.com',
		'cloudflare.com',
		'jsdelivr.net'
	);

    /**
     *
     */
    public static function initBufferingForAjaxCallFromTheDashboard()
    {
        ob_start();

        add_action('shutdown', static function () {
            if (ob_get_level() > 1) {
                ob_end_flush();
            }

            $htmlSource = '';

            // We'll need to get the number of ob levels we're in, so that we can iterate over each, collecting
            // that buffer's output into the final output.
            $htmlSourceLevel = ob_get_level();

            for ($wpacuI = 0; $wpacuI < $htmlSourceLevel; $wpacuI++) {
                $htmlSource .= ob_get_clean();
            }

            $anyHardCodedAssets = HardcodedAssets::getAll($htmlSource, false); // Fetch all for this type of request
            if ( ! empty($anyHardCodedAssets) && Main::instance()->isAjaxCall ) {
                HardcodedAssets::attachExternalHardcodedAssetsUrlsToCurrentExternalUrlsList($anyHardCodedAssets);
            }

            $reps = array('{wpacu_hardcoded_assets}' => Main::encodeFetchList($anyHardCodedAssets, Main::START_DEL_HARDCODED));

            if (isset($_GET['wpacu_print']) && Menu::userCanAccessPlugin()) {
                // This replacement is inserted into an HTML comment, not a plain-text response.
                $anyHardCodedAssetsPrinted               = esc_html(print_r($anyHardCodedAssets, true));
                $reps['{wpacu_hardcoded_assets_printed}'] = $anyHardCodedAssetsPrinted;
            }

            echo str_replace(array_keys($reps), array_values($reps), $htmlSource);
        }, 0);
    }

    /**
     *
     */
    public static function initBufferingForFrontendManagement()
    {
        // Used to print the hardcoded CSS/JS
        ob_start();

        add_action('shutdown', static function () {
            if (ob_get_level() > 1) {
                ob_end_flush();
            }

            $htmlSource = '';

            // We'll need to get the number of ob levels we're in, so that we can iterate over each, collecting
            // that buffer's output into the final output.
            $htmlSourceLevel = ob_get_level();

            for ($wpacuI = 0; $wpacuI < $htmlSourceLevel; $wpacuI++) {
                $htmlSource .= ob_get_clean();
            }

            echo OptimizeCommon::alterHtmlSource($htmlSource);

            }, 0);
    }

    /**
     * @return bool
     */
    public static function useBufferingForEditFrontEndView()
    {
        // The logged-in admin needs to be outside the Dashboard (in the front-end view)
        // "Manage in the Front-end" is enabled in "Settings" -> "Plugin Usage Preferences"
        return ! is_admin() && is_user_logged_in() && ! Main::instance()->isGetAssetsCall && Menu::userCanAccessPlugin() && Main::showAssetsManagerInFrontend();
    }

    /**
	 *
     * @noinspection PhpUndefinedConstantInspection
     */
	public function init()
	{
        // The transient is checked in "OwnAssets" -- "generateObjectData"
        // If it's still set, the AJAX call will be triggered to clear the cache
		add_action('switch_theme',       function() { set_transient(WPACU_PLUGIN_ID.'_clear_assets_cache', true); });
		add_action('after_switch_theme', function() { set_transient(WPACU_PLUGIN_ID.'_clear_assets_cache', true); });

		// WP Rocket fires this action only after its purge request has passed
		// the plugin's own nonce and capability checks.
		add_action('rocket_purge_cache', static function() {
			OptimizeCommon::clearCache();
		}, PHP_INT_MAX);

		add_action('admin_post_assetcleanup_clear_assets_cache', static function() {
			if ( ! isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST' ) {
				wp_die(esc_html__('Invalid request method.', 'wp-asset-clean-up'), '', array('response' => 405));
			}

			if ( ! Menu::userCanAccessPlugin() ) {
				wp_die(esc_html__('You are not allowed to clear the Asset CleanUp cache.', 'wp-asset-clean-up'), '', array('response' => 403));
			}

            // Forms opened before the update can still submit their original WordPress nonce.
            $nonceField = isset($_POST[self::CLEAR_CACHE_NONCE_FIELD]) ? self::CLEAR_CACHE_NONCE_FIELD : '_wpnonce';
            check_admin_referer('assetcleanup_clear_assets_cache', $nonceField);

			self::clearCache();

            // Cache Enabler has already received its purge hook. Only Autoptimize needs the browser.
            if (wpacuIsPluginActive('autoptimize/autoptimize.php') && assetCleanUpClearAutoptimizeCache()) {
                set_transient(WPACU_PLUGIN_ID . '_clear_assets_cache_via_link', 'autoptimize', 10 * MINUTE_IN_SECONDS);
            }

			if ( ! empty($_POST['wpacu_dash_area']) ) {
				set_transient(WPACU_PLUGIN_ID . '_cache_just_cleared_via_link_dash_area', true);
			}

			$redirectUrl = wp_get_referer();

			if ( ! $redirectUrl ) {
				$redirectUrl = admin_url();
			}

			wp_safe_redirect(add_query_arg(array('wpacu_cache_cleared' => 1), $redirectUrl));
			exit();
		});

		// In the admin area, show a notice that the caching has been cleared along with the clearing date and time
		if (isset($_GET['wpacu_cache_cleared']) && $_GET['wpacu_cache_cleared'] && is_admin() && get_transient(WPACU_PLUGIN_ID . '_cache_just_cleared_via_link_dash_area')) {
			add_action('admin_notices', array($this, 'noticeCacheCleared'));
			delete_transient(WPACU_PLUGIN_ID . '_cache_just_cleared_via_link_dash_area');
		}

		// When a post is moved to the trash / deleted
		// clear its cache as its useless and there's no point in having extra files/directories in the caching directory
		add_action('wp_trash_post', array($this, 'clearItemStorageForPost' )); // $postId is passed as a parameter
		add_action('delete_post',   array($this, 'clearItemStorageForPost' )); // $postId is passed as a parameter

		// When a post is edited within the Dashboard
		add_action('current_screen', static function($screen) {
            // Only post edit screens
            if ( ! $screen || empty($screen->base) || $screen->base !== 'post' ) {
                return;
            }

            // Only when editing an existing post (not new)
            $postId = 0;

            // post.php uses GET, Gutenberg still loads this screen
            if ( isset($_GET['post']) ) {
                $postId = absint($_GET['post']);
            }

            if ( ! $postId ) {
                return;
            }

            // Only if action=edit (classic)
            if ( isset($_GET['action']) && $_GET['action'] !== 'edit' ) {
                return;
            }

            // Authorization check
            if ( ! current_user_can('edit_post', $postId) ) {
                return;
            }

            self::clearItemStorageForPost($postId, true);
		});

		// Keep used resources to the minimum and trigger any clearing of the page's CSS/JS caching
		// for the admin while he has the right privileges and a single "post" page is visited
		add_action('wp', static function() {
            // Only in the front-end view for singular pages
            if ( is_admin() || ! MainFront::isSingularPage() ) {
                return;
            }

            // Ensure logged-in amd with the right privilegesd
            if ( ! is_user_logged_in() || ! Menu::userCanAccessPlugin() ) {
                return;
            }

            global $post;

            if ( isset($post->ID) && $post->ID ) {
                self::clearItemStorageForPost($post->ID, true);
            }
		});

		// Autoptimize Compatibility: Make sure Asset CleanUp's changes are applied
		add_filter('autoptimize_filter_html_before_minify', static function($htmlSource) {
			return self::alterHtmlSource($htmlSource, true);
		});

		if (wpacuIsPluginActive('cache-enabler/cache-enabler.php')) {
			if (defined('CE_VERSION') && version_compare(CE_VERSION, '1.6.0', '<')) {
				// Cache Enabler: BEFORE 1.6.0 (1.5.5 and below)
				// Make sure HTML changes are applied to cached pages from "Cache Enabler" plugin
				add_filter( 'cache_enabler_before_store', static function( $htmlSource ) {
					return self::alterHtmlSource( $htmlSource ); // deprecated, include it in case other users have an older version of "Cache Enabler"
				}, 1, 1 );
			} else {
				// Cache Enabler: 1.6.0+
				global $cache_enabler_constants;

				if (isset($cache_enabler_constants['CACHE_ENABLER_VERSION']) && version_compare($cache_enabler_constants['CACHE_ENABLER_VERSION'], '1.6.0', '>=')) {
					add_filter( 'cache_enabler_page_contents_before_store', static function( $htmlSource ) {
						return self::alterHtmlSource( $htmlSource );
					}, 1, 1 );
				}
			}
		}

		// In case HTML Minify is enabled in W3 Total Cache, make sure any settings (e.g. JS combine) in Asset CleanUp will be applied
		add_filter('w3tc_minify_before', static function ($htmlSource) {
			return self::alterHtmlSource($htmlSource);
		}, 1, 1);

		// LiteSpeed Cache (partial compatibility)
		add_filter('litespeed_optm_html_head', static function($htmlHead) {
			if (! Main::instance()->preventAssetRules()) {
				$htmlHead = OptimizeCss::ignoreDependencyRuleAndKeepChildrenLoaded($htmlHead);
				$htmlHead = OptimizeJs::ignoreDependencyRuleAndKeepChildrenLoaded($htmlHead);
			}
			return $htmlHead;
		});
		add_filter('litespeed_optm_html_foot', static function($htmlFoot) {
			if (! Main::instance()->preventAssetRules()) {
				$htmlFoot = OptimizeCss::ignoreDependencyRuleAndKeepChildrenLoaded($htmlFoot);
				$htmlFoot = OptimizeJs::ignoreDependencyRuleAndKeepChildrenLoaded($htmlFoot);
			}
			return $htmlFoot;
		});

		// Make sure HTML changes, especially rules such as the ones from "Ignore dependency rules and keep 'children' loaded"
		// are applied to cached pages from "WP Rocket" plugin
		if (wpacuIsPluginActive('wp-rocket/wp-rocket.php')) {
			add_filter('rocket_buffer', static function($htmlSource) {
				return self::alterHtmlSource($htmlSource, true);
			});
		}

		// "Hide My WP Ghost – Security Plugin" - Make sure the alter the HTML (some files might be cached) before the security plugin proceeds with the alteration of the paths
		// This way, "Hide My WP Ghost – Security Plugin" would process the paths to the CSS/JS files that are already cached from /wp-content/cache/
		if ( ! wpacuIsDefinedConstant('DOING_AJAX') // not when /wp-admin/admin-ajax.php is called
             && class_exists('\HMWP_Classes_ObjController')
		    && method_exists('\HMWP_Models_Rewrite', 'find_replace')
		    && apply_filters('hmwp_process_buffer', true) // only when processing the buffer is turned ON
		) {
			add_filter('hmwp_process_buffer', '__return_false');
			add_filter('wpacu_print_info_comments_in_cached_assets', '__return_false'); // hide comments revealing the paths to serve the purpose of "Hide My WP Ghost – Security Plugin"

			add_filter('wpacu_html_source_after_optimization', function($htmlSource) {
				return \HMWP_Classes_ObjController::getClass('HMWP_Models_Rewrite')->find_replace($htmlSource);
			});
		}

		$this->maybeHtmlSourceAlterActions();

        // [START] Initiate Hardcoded Assets
		add_action( 'init', static function() {
			if (Main::instance()->isGetAssetsCall) {
				// Case 1: An AJAX call is made from the Dashboard
				self::initBufferingForAjaxCallFromTheDashboard();
                return;
			}

            if (self::useBufferingForEditFrontEndView()) {
				// Case 2: The logged-in admin manages the assets from the front-end view
				self::initBufferingForFrontendManagement();
                return;
			}

            do_action('wpacu_internal_optimize_common_maybe_init_different_html_alteration_for_frontend_view');
            do_action('wpacu_pro_optimize_common_maybe_init_different_html_alteration_for_frontend_view'); // legacy fallback
		});
		// [END] Initiate Hardcoded Assets
	}

    /**
     * @return void
     */
    public function maybeHtmlSourceAlterActions()
    {
        if (in_array(Main::instance()->settings['alter_html_source_method'], array('wp_loaded', ''))) {
            // "wp_loaded" (legacy): This has been used since the release of the plugin
            // However, it's often not the most effective due to the fact that functions such as is_front_page()
            // are not available, due to early processing of the HTML source (before specific queries are triggered)
            add_action('wp_loaded', array($this, 'maybeAlterHtmlSourceViaWpLoaded'), 1);
        } else {
            // This has proven to be more effective in many environments, and users should test this one as well
            // As it usually waits until other optimization plugins did their changes, and then if it's something that is still updateable
            // it will update it (e.g. minify CSS files, if a plugin hasn't already done that)
            add_action('init', array($this, 'maybeStartBufferForAlterHtmlSource'), 0);

            if ( ! Main::instance()->isGetAssetsCall ) {
                // Trigger it on a regular page load
                add_action('shutdown', static function () {
                    /** @global bool $wpacuTriggerShutdownForHtmlAlter */
                    global $wpacuTriggerShutdownForHtmlAlter;

                    if ( ! $wpacuTriggerShutdownForHtmlAlter ) {
                        return;
                    }

                    if (ob_get_level() > 1) {
                        ob_end_flush();
                    }

                    $htmlSource = '';

                    // We'll need to get the number of ob levels we're in, so that we can iterate over each, collecting
                    // that buffer's output into the final output.
                    $htmlSourceLevel = ob_get_level();

                    for ($wpacuI = 0; $wpacuI < $htmlSourceLevel; $wpacuI++) {
                        $htmlSource .= ob_get_clean();
                    }

                    echo self::alterHtmlSource($htmlSource);
                }, -PHP_INT_MAX);
            }
        }
    }

    /**
     * This works like /?wpacu_no_load with a fundamental difference:
     * It needs to be triggered through a very early 'init' / 'setup_theme' action hook after all plugins are loaded, thus it can't be used in /early-triggers.php
     * e.g. in situations when the page is an AMP one, prevent any changes to the HTML source by Asset CleanUp (Pro)
     *
     * @param string $tagActionName
     * @param string $htmlSource
     *
     * @return bool
     * @noinspection PhpUndefinedFunctionInspection
     * @noinspection NestedAssignmentsUsageInspection
     */
    public static function preventAnyFrontendOptimization($tagActionName = '', $htmlSource = '')
    {
        if (!is_admin() && !empty($GLOBALS['wpacu_debug_page_options']['no_assets_settings'])) {
            return true;
        }
        if (isset($GLOBALS['wpacu_prevent_any_frontend_optimization'])) {
            return $GLOBALS['wpacu_prevent_any_frontend_optimization'];
        }

        // Not relevant in the Dashboard
        if (is_admin()) {
            $GLOBALS['wpacu_prevent_any_frontend_optimization'] = false;
            return false;
        }

        // Perhaps the editor from "Pro" (theme.co) is on OR a page such as /?amp is in use
        if (apply_filters('wpacu_prevent_any_frontend_optimization', false)) {
            $GLOBALS['wpacu_prevent_any_frontend_optimization'] = true;
            return true;
        }

        // e.g. /amp/ - /amp? - /amp/? - /?amp or ending in /amp
        $isAmpInRequestUri = ( (isset($_SERVER['REQUEST_URI']) && (preg_match('/(\/amp$|\/amp\?)|(\/amp\/|\/amp\/\?)/', $_SERVER['REQUEST_URI'])))
                               || isset($_GET['amp']) );

        // Is it an AMP endpoint?
        if ( ($isAmpInRequestUri && wpacuIsPluginActive('accelerated-mobile-pages/accelerated-mobile-pages.php')) // "AMP for WP – Accelerated Mobile Pages"
             || ($isAmpInRequestUri && wpacuIsPluginActive('amp/amp.php')) // "AMP – WordPress plugin"
             || (function_exists('is_wp_amp') && wpacuIsPluginActive('wp-amp/wp-amp.php') && is_wp_amp()) // "WP AMP — Accelerated Mobile Pages for WordPress and WooCommerce" (Premium plugin)
        ) {
            $GLOBALS['wpacu_prevent_any_frontend_optimization'] = true;
            return true; // do not print anything on an AMP page
        }

        // Some pages are AMP but their URI does not end in /amp
        if ( ! defined('WPACU_DO_EXTRA_CHECKS_FOR_AMP') &&
             ( wpacuIsPluginActive('accelerated-mobile-pages/accelerated-mobile-pages.php')
               || wpacuIsPluginActive('amp/amp.php')
               || wpacuIsPluginActive('wp-amp/wp-amp.php') )
        ) {
            define('WPACU_DO_EXTRA_CHECKS_FOR_AMP', true);
        }

        if (Main::isTestModeActiveAndVisitorNonAdmin()) {
            $GLOBALS['wpacu_prevent_any_frontend_optimization'] = true;
            return true;
        }

        // $tagActionName needs to be different from 'parse_query' because is_singular() would trigger too soon and cause notice errors
        // Has the following page option set: "Do not apply any front-end optimization on this page (this includes any changes related to CSS/JS files)"
        if ($tagActionName !== 'parse_query' && defined('WPACU_CURRENT_PAGE_ID') && MetaBoxes::hasNoFrontendOptimizationPageOption()) {
            $GLOBALS['wpacu_prevent_any_frontend_optimization'] = true;
            return true;
        }

        // Only relevant if all the plugins are already loaded and in the front-end view
        if ( ! defined('WPACU_ALL_ACTIVE_PLUGINS_LOADED') ) {
            return false;
        }

        // e.g. it could be JS content loaded dynamically such as /?wpml-app=ate-widget
        // in this case, any Asset CleanUp alteration of the content should be avoided
        // often, the code below is not reached as extra measures are taken before if well known plugins are used
        if ($htmlSource !== '') {
            $startsWithPassed = $endsWithPassed = false;

            // More common delimiters can be added with time
            // This is just an extra measure to prevent possible empty pages due to lots of memory used in case a possible JavaScript output is too large
            $startsWithAnyFromTheList = array(
                '/*!',
                '(function()'
            );

            $endsWithAnyFromTheList = array(
                ');',
                ')'
            );

            // Possible JS content
            foreach ($startsWithAnyFromTheList as $startsWithString) {
                if (substr(trim($htmlSource), 0, strlen($startsWithString)) === $startsWithString) {
                    $startsWithPassed = true;
                    break;
                }
            }

            if ($startsWithPassed) {
                foreach ($endsWithAnyFromTheList as $endsWithString) {
                    if (substr(trim($htmlSource), -strlen($endsWithString)) === $endsWithString) {
                        $endsWithPassed = true;
                        break;
                    }
                }
            }

            if ($startsWithPassed && $endsWithPassed) {
                $GLOBALS['wpacu_prevent_any_frontend_optimization'] = true;
                return true;
            }
        }

        // An early "allowed" result is provisional: the page options are not known yet.
        if ($tagActionName !== 'parse_query' && defined('WPACU_CURRENT_PAGE_ID')) {
            $GLOBALS['wpacu_prevent_any_frontend_optimization'] = false;
        }
        return false;
    }

    /**
     * Triggers only in the front-end view (e.g. Homepage URL, /contact/, /about/ etc.)
     * Except the situations below: no page builder in edit mode etc.
     *
     * @return bool
     */
    public static function triggerFrontendOptimization()
    {
        // Not when the CSS/JS is fetched
        if (WPACU_GET_LOADED_ASSETS_ACTION === true) {
            return false;
        }

        // "Elementor" Edit Mode
        if (isset($_GET['elementor-preview']) && $_GET['elementor-preview']) {
            return false;
        }

        // "Divi" Edit Mode
        if (isset($_GET['et_fb']) && $_GET['et_fb']) {
            return false;
        }

        // Not within the Dashboard
        if (is_admin()) {
            return false;
        }

        // Default (triggers in most cases)
        return true;
    }

    /**
     * @return bool
     */
    public static function isWorthCheckingForCssOptimization()
    {
        // At least one of these options has to be enabled
        // Otherwise, we will not perform specific useless actions and save resources
        if (isset($GLOBALS['wpacu_optimize_css_is_worth_checking_for_optimization'])) {
            return $GLOBALS['wpacu_optimize_css_is_worth_checking_for_optimization'];
        }

        if (isset($_GET['wpacu_css_minify']) && Menu::userCanAccessPlugin()) {
            $isMinifyCssEnabled = true;
        } elseif ( isset($_REQUEST['wpacu_no_css_minify']) || // not on query string request (debugging purposes)
                is_admin() || // not for Dashboard view
                ( ! Main::instance()->settings['minify_loaded_css'] ) || // Minify CSS has to be Enabled
                ( Main::instance()->settings['test_mode'] && ! Menu::userCanAccessPlugin() ) ) { // Does not trigger if "Test Mode" is Enabled
            $isMinifyCssEnabled = false;
        } else {
            $isMinifyCssEnabled = MinifyCss::isMinifyCssEnabled(); // finally, call it
        }

        $GLOBALS['wpacu_optimize_css_is_worth_checking_for_optimization'] =
            Main::instance()->settings['cache_dynamic_loaded_css'] ||
            Main::instance()->settings['combine_loaded_css'] ||
            Main::instance()->settings['local_fonts_display'] ||
            Main::instance()->settings['google_fonts_local'] ||
            Main::instance()->settings['google_fonts_display'] ||
            Main::instance()->settings['google_fonts_remove'] ||
            FontsGoogleRemove::hasSpecificRules() ||
            $isMinifyCssEnabled;

        return $GLOBALS['wpacu_optimize_css_is_worth_checking_for_optimization'];
    }

    /**
     * @return bool
     */
    public static function isWorthCheckingForJsOptimization()
    {
        // At least one of these options has to be enabled
        // Otherwise, we will not perform specific useless actions and save resources
        if (isset($GLOBALS['wpacu_optimize_js_is_worth_checking_for_optimization'])) {
            return $GLOBALS['wpacu_optimize_js_is_worth_checking_for_optimization'];
        }

        if (isset($_GET['wpacu_js_minify']) && Menu::userCanAccessPlugin()) {
            $isMinifyJsEnabled = true;
        } elseif ( isset($_REQUEST['wpacu_no_js_minify']) || // not on query string request (debugging purposes)
                   is_admin() || // not for Dashboard view
                   ( ! Main::instance()->settings['minify_loaded_js'] ) || // Minify JS has to be Enabled
                   ( Main::instance()->settings['test_mode'] && ! Menu::userCanAccessPlugin() ) ) { // Does not trigger if "Test Mode" is Enabled
            $isMinifyJsEnabled = false;
        } else {
            $isMinifyJsEnabled = MinifyJs::isMinifyJsEnabled(); // finally, call it
        }

        $GLOBALS['wpacu_optimize_js_is_worth_checking_for_optimization'] =
            Main::instance()->settings['cache_dynamic_loaded_js'] ||
            Main::instance()->settings['combine_loaded_js'] ||
            Main::instance()->settings['google_fonts_display'] ||
            Main::instance()->settings['google_fonts_remove'] ||
            FontsGoogleRemove::hasSpecificRules() ||
            $isMinifyJsEnabled;

        return $GLOBALS['wpacu_optimize_js_is_worth_checking_for_optimization'];
    }

	/**
	 * @return void
	 */
	public function noticeCacheCleared()
	{
		?>
		<div class="updated notice is-dismissible">
			<p><span class="dashicons dashicons-yes"></span>
				<?php
				echo WPACU_PLUGIN_TITLE . ': '. __('The caching of the optimized assets has just been cleared', 'wp-asset-clean-up')
				     . ' @  '. date_i18n( get_option( 'date_format' ), strtotime( get_transient(WPACU_PLUGIN_ID . '_last_clear_cache') ) )
				        . ' '.date_i18n( get_option( 'time_format' ), strtotime( get_transient(WPACU_PLUGIN_ID . '_last_clear_cache') ) );
				?>
			</p>
		</div>
		<?php
	}

    /**
     * @return bool
     */
    public static function triggerDifferentHtmlAlterationForFrontendView()
    {
        $triggerDifferentHtmlAlterationForFrontendView = apply_filters(
            'wpacu_internal_optimize_common_trigger_different_html_alteration_for_frontend_view',
            false
        );

        if ( ! $triggerDifferentHtmlAlterationForFrontendView ) {
            $triggerDifferentHtmlAlterationForFrontendView = apply_filters(
                'wpacu_pro_optimize_common_trigger_different_html_alteration_for_frontend_view',
                false
            ); // legacy fallback
        }

        return (bool)$triggerDifferentHtmlAlterationForFrontendView;
    }

	/**
	 *
	 */
	public static function maybeAlterHtmlSourceViaWpLoaded()
	{
		if (is_admin()) {
			// Don't apply any changes if not in the front-end view (e.g. Dashboard view)
			return;
		}

		if (is_feed()) {
			// The plugin should be inactive for feed URLs
			return;
		}

		/*
		 * The admin is logged in and manages the assets in the front-end view
		 * */
		if (self::useBufferingForEditFrontEndView()) {
			// Alter the HTML via "shutdown" action hook to catch hardcoded CSS/JS that is added via output buffering such as the ones in "Smart Slider 3"
			// via HardcodedAssets.php
			return;
		}

        if (self::triggerDifferentHtmlAlterationForFrontendView()) {
            return; // it will be called within the 'init' action mentioned above in this class
        }

		/*
		 * The visitor is just a guest (most common), OR the admin is logged in, but "Manage in the front-end" is deactivated
		 * */
		ob_start(static function($htmlSource) {
            // Do not do any optimization if "Test Mode" is Enabled
                if ( Main::instance()->settings['test_mode'] && ! Menu::userCanAccessPlugin() ) {
                    return $htmlSource;
                }

                return self::alterHtmlSource($htmlSource);

            });
	}

    /**
     *
     */
    public static function maybeStartBufferForAlterHtmlSource()
    {
        /*
         * The admin is logged in and manages the assets in the front-end view
         * */
        if (self::useBufferingForEditFrontEndView()) {
            // Alter the HTML via "shutdown" action hook to catch hardcoded CSS/JS that is added via output buffering such as the ones in "Smart Slider 3"
            // via HardcodedAssets.php
            return;
        }

        /** @global bool $wpacuTriggerShutdownForHtmlAlter */
        global $wpacuTriggerShutdownForHtmlAlter;

        // Set the variable to true (or any value) when this hook fires.
        $wpacuTriggerShutdownForHtmlAlter = true;

        /*
         * The visitor is just a guest (most common), OR the admin is logged in, but "Manage in the front-end" is deactivated
         * */
        // Start buffering only if it hasn't already been started
        if (ob_get_level() === 0) {
            ob_start();
        }
    }

	/**
	 * @param $htmlSource
	 * @param $triggerOnlyOnce bool
	 *
	 * @return string
	 */
	public static function alterHtmlSource($htmlSource, $triggerOnlyOnce = false)
	{
        // e.g. if it was called from "autoptimize_filter_html_before_minify", then there's no point in triggering it again from a different hook
		if (defined('WPACU_ALTER_HTML_SOURCE_DONE')) {
			return $htmlSource;
		}

		if ($triggerOnlyOnce && ! defined('WPACU_ALTER_HTML_SOURCE_DONE')) {
			define('WPACU_ALTER_HTML_SOURCE_DONE', 1);
		}

		if (is_feed()) {
			// The plugin should not do any alterations for the feed content
			return $htmlSource;
		}

		// Dashboard View
		// Return the HTML as it is without performing any optimisations to save resources
		// Since the page has to be as clean as possible when fetching the assets
		if (Main::instance()->isGetAssetsCall) {
			return $htmlSource;
		}

		/* [wpacu_timing] */ Misc::scriptExecTimer( 'alter_html_source' ); /* [/wpacu_timing] */

		// Front-end View
		// The printing of the hardcoded assets is made via "wpacu_final_frontend_output" filter hook
		// located within "shutdown" action hook only if the user is logged-in and has the right permissions

		// This is useful to avoid changing the DOM via no matter which of the following actions are used: "wp_loaded", "template_redirect", "shutdown"
		//  to check how fast the page loads without the DOM changes (for debugging purposes)
		$wpacuNoHtmlChanges = isset($_REQUEST['wpacu_no_html_changes']) || wpacuIsDefinedConstant('WPACU_NO_HTML_CHANGES');

		// Not a normal WordPress page load
		// e.g. it could be JS content loaded dynamically such as /?wpml-app=ate-widget
		if ( self::preventAnyFrontendOptimization('', $htmlSource) && ! (did_action('wp_head') && did_action('wp_footer')) ) {
			/* [wpacu_timing] */ Misc::scriptExecTimer( 'alter_html_source', 'end' ); /* [/wpacu_timing] */
			return $htmlSource;
		}

		if ( $wpacuNoHtmlChanges || self::preventAnyFrontendOptimization() ) {
			/* [wpacu_timing] */ Misc::scriptExecTimer( 'alter_html_source', 'end' ); /* [/wpacu_timing] */
			return $htmlSource;
		}

		$htmlSource = apply_filters( 'wpacu_html_source_before_optimization', $htmlSource );

        $htmlSource = apply_filters('wpacu_internal_optimize_common_alter_html_source_for_hardcoded_assets', $htmlSource);
        $htmlSource = apply_filters('wpacu_pro_optimize_common_alter_html_source_for_hardcoded_assets', $htmlSource); // legacy fallback

        /* [wpacu_timing] */ $wpacuTimingName = 'alter_html_source_strip_any_references_for_unloaded_assets'; Misc::scriptExecTimer($wpacuTimingName); /* [/wpacu_timing] */
        $htmlSource = self::stripAnyReferencesForUnloadedAssets($htmlSource);
        /* [wpacu_timing] */ Misc::scriptExecTimer($wpacuTimingName, 'end'); /* [/wpacu_timing] */

        // Defer cosmetic marker cleanup until all optimization stages have finished.
        $htmlSource = OptimizeCss::alterHtmlSource($htmlSource, false);
        $htmlSource = OptimizeJs::alterHtmlSource($htmlSource, false);

        /* [wpacu_timing] */ Misc::scriptExecTimer('alter_html_source_for_resource_loading'); /* [/wpacu_timing] */
        if (isset(Main::instance()->settings['resource_loading']['_enabled']) && Main::instance()->settings['resource_loading']['_enabled']) {
            $resourceLoadingImagesAttrEnabled = isset(Main::instance()->settings['resource_loading']['images']['attr']['_enabled'])
                    ? Main::instance()->settings['resource_loading']['images']['attr']['_enabled'] : false;

            $resourceLoadingImagesLazyLoadEnabled = isset(Main::instance()->settings['resource_loading']['images']['lazy_load']['_enabled']) ?
                    Main::instance()->settings['resource_loading']['images']['lazy_load']['_enabled'] : false;

            if ($resourceLoadingImagesAttrEnabled || $resourceLoadingImagesLazyLoadEnabled) {
                $htmlSource = ResourceLoading::alterHtmlSource($htmlSource);
            }
        }
        /* [wpacu_timing] */ Misc::scriptExecTimer('alter_html_source_for_resource_loading', 'end'); /* [/wpacu_timing] */

		/* [wpacu_timing] */ Misc::scriptExecTimer( 'alter_html_source_cleanup' ); /* [/wpacu_timing] */

		/* [wpacu_timing] */ Misc::scriptExecTimer('alter_html_source_for_remove_html_comments'); /* [/wpacu_timing] */
		$htmlSource = Main::instance()->settings['remove_html_comments'] ? CleanUp::removeHtmlComments( $htmlSource ) : $htmlSource;
		/* [wpacu_timing] */ Misc::scriptExecTimer('alter_html_source_for_remove_html_comments', 'end'); /* [/wpacu_timing] */

		/* [wpacu_timing] */ Misc::scriptExecTimer('alter_html_source_for_remove_meta_generators'); /* [/wpacu_timing] */
		$htmlSource = Main::instance()->settings['remove_generator_tag'] ? CleanUp::removeMetaGenerators( $htmlSource ) : $htmlSource;
		/* [wpacu_timing] */ Misc::scriptExecTimer('alter_html_source_for_remove_meta_generators', 'end'); /* [/wpacu_timing] */

        $htmlSource = HtmlCleanup::removeTemporaryAssetAttributes($htmlSource);
		$htmlSource = preg_replace('#<link(\s+)rel=\'stylesheet\' id=\'#Umi', '<link rel=\'stylesheet\' id=\'', $htmlSource);

		/* [wpacu_timing] */ Misc::scriptExecTimer( 'alter_html_source_cleanup', 'end' ); /* [/wpacu_timing] */

		if ( in_array( Main::instance()->settings['disable_xmlrpc'], array( 'disable_all', 'disable_pingback' ) ) ) {
			// Also clean it up from the <head> in case it's hardcoded
			$htmlSource = CleanUp::cleanPingbackLinkRel( $htmlSource );
		}

		// A script like this one shouldn't be in an AMP page
		if (defined('WPACU_DO_EXTRA_CHECKS_FOR_AMP') && strpos($htmlSource, '<style amp-boilerplate>') !== false && (strpos($htmlSource, '<style amp-custom>') !== false || strpos($htmlSource, '<html amp ') !== false)) {
			$htmlSource = str_replace(Misc::preloadAsyncCssFallbackOutput(true), '', $htmlSource);
		}

		$htmlSource = apply_filters( 'wpacu_html_source', $htmlSource ); // legacy

		/* [wpacu_timing] */ Misc::scriptExecTimer( 'alter_html_source', 'end' ); /* [/wpacu_timing] */

		// [wpacu_debug]
		if ( isset($_GET['wpacu_debug']) ) {
			$htmlSource = Debug::applyDebugTiming($htmlSource);
		}
		// [wpacu_debug]

		return apply_filters( 'wpacu_html_source_after_optimization', $htmlSource );
	}

	/**
	 * @param $htmlSource
	 * @param string $for
	 *
	 * @return \DOMDocument
	 */
	public static function getDomLoadedTag($htmlSource, $for = '')
	{
		$htmlSourceBefore = $htmlSource;

		$domTag = Misc::initDOMDocument();

		$cleanerDomRegEx = '';

		// [HTML CleanUp]
		if ($for === 'removeHtmlComments') {
			// They could contain anything
			$cleanerDomRegEx = '';
		}

		if ($for === 'removeMetaGenerators') {
			$cleanerDomRegEx = array('@<(noscript|style|script)[^>]*?>.*?</\\1>@si', '#<(link|img)([^<>]+)/?>#iU');
		}
		// [/HTML CleanUp]

		// [CSS Optimisation]
		if ($for === 'combineCss') {
			// Inline styles delimit the cascade and must remain visible to the combiner.
			$cleanerDomRegEx = array('@<(noscript|script)[^>]*?>.*?</\\1>@si', '#<(meta|img)([^<>]+)/?>#iU');
		}

		if ($for === 'minifyInlineStyleTags') {
			$cleanerDomRegEx = array('@<(noscript|script)[^>]*?>.*?</\\1>@si', '#<(meta|link|img)([^<>]+)/?>#iU');
		}
		// [/CSS Optimisation]

		// [JS Optimisation]
		if ($for === 'moveInlinejQueryAfterjQuerySrc') {
			$cleanerDomRegEx = '@<(noscript|style)[^>]*?>.*?</\\1>@si';
		}

		if ($for === 'minifyOrAlterInlineScriptTags') {
			$cleanerDomRegEx = array('@<(noscript|style)[^>]*?>.*?</\\1>@si', '#<(meta|link|img)([^<>]+)/?>#iU');
		}

		if ($for === 'combineJs') {
			$cleanerDomRegEx = '@<(noscript|style)[^>]*?>.*?</\\1>@si';
		}
		// [/JS Optimisation]

		if ($cleanerDomRegEx !== '') {
			$htmlSource = preg_replace( $cleanerDomRegEx, '', $htmlSource );
		}

        if ($for === 'removeMetaGenerators') {
            preg_match_all('#<head[^>]*>(.*?)</head>(.*?)<body#Umsi', $htmlSource, $matchesContentsInHeadTag);
            preg_match_all('#<body[^>]*>(.*?)</body#Umsi', $htmlSource, $matchesContentsInBodyTag);

            $headTagContent = isset($matchesContentsInHeadTag[1][0]) ? $matchesContentsInHeadTag[1][0] : '';
            $bodyTagContent = isset($matchesContentsInBodyTag[1][0]) ? $matchesContentsInBodyTag[1][0] : '';

            $htmlSourceToCheck = '';

            if (preg_match('#name(\s+|)=(\s+|)("|\'|)generator("|\'|)#Umi', $headTagContent)) {
                $htmlSourceToCheck .= $headTagContent;
            }

            if (preg_match('#name(\s+|)=(\s+|)("|\'|)generator("|\'|)#Umi', $bodyTagContent)) {
                $htmlSourceToCheck .= $bodyTagContent;
            }

            if ($htmlSourceToCheck) {
                $htmlSource = $htmlSourceToCheck;
            }
        }

		if (Main::instance()->isFrontendEditView) {
            $htmlSource = self::clearFrontendFormFromHtmlSourceForProcessing($htmlSource);
        }

		// Avoid "Warning: DOMDocument::loadHTML(): Empty string supplied as input"
		// Just in case $htmlSource has been altered incorrectly for any reason, fallback to the original $htmlSource value ($htmlSourceBefore)
		if ( ! $htmlSource ) {
			$domTag->loadHTML($htmlSourceBefore);
			return $domTag;
		}

		$domTag->loadHTML($htmlSource);
		return $domTag;
	}

    /**
     * e.g. if an asset is unloaded, strip any LINK/SCRIPT tag that preloads that asset (e.g. added by other plugins)
     *
     * @param $htmlSource
     *
     * @return array|mixed|string|string[]
     * @noinspection NestedAssignmentsUsageInspection
     */
    public static function stripAnyReferencesForUnloadedAssets($htmlSource)
    {
        // Gather all HREFs of the unloaded styles (if any) that have "preload"
        $unloadedStyleRelHrefs = $unloadedScriptRelSrcs = $unloadAssetsRelSources = array();

        if ( ! empty( Main::instance()->allUnloadedAssets['styles'] ) ) {
            foreach ( array_unique( Main::instance()->allUnloadedAssets['styles'] ) as $styleHandle ) {
                if ( ! (isset(Main::instance()->wpAllStyles['registered'][ $styleHandle ]->src) && Main::instance()->wpAllStyles['registered'][ $styleHandle ]->src) ) {
                    continue; // does not have a "src" (e.g. inline CSS)
                }

                $sourceRelPath = self::getSourceRelPath( Main::instance()->wpAllStyles['registered'][ $styleHandle ]->src );

                if ( strpos($htmlSource, $sourceRelPath) !== false ) {
                    $unloadedStyleRelHrefs[] = $sourceRelPath;
                    $unloadAssetsRelSources[] = $sourceRelPath;
                }
            }
        }

        if ( ! empty( Main::instance()->allUnloadedAssets['scripts'] ) ) {
            foreach ( array_unique( Main::instance()->allUnloadedAssets['scripts'] ) as $scriptHandle ) {
                if ( ! (isset(Main::instance()->wpAllScripts['registered'][ $scriptHandle ]->src) && Main::instance()->wpAllScripts['registered'][ $scriptHandle ]->src) ) {
                    continue; // does not have a "src" (e.g. inline JS)
                }

                $sourceRelPath = self::getSourceRelPath( Main::instance()->wpAllScripts['registered'][ $scriptHandle ]->src );

                if ( strpos($htmlSource, $sourceRelPath) !== false ) {
                    $unloadedScriptRelSrcs[] = self::getSourceRelPath( Main::instance()->wpAllScripts['registered'][ $scriptHandle ]->src );
                    $unloadAssetsRelSources[] = $sourceRelPath;
                }
            }
        }

        if ( ! empty($unloadAssetsRelSources) ) {
            if ( ! empty($unloadedStyleRelHrefs) && ! empty($unloadedScriptRelSrcs) ) {
                $checkTagsFor = 'styles_scripts';
            } elseif ( ! empty($unloadedStyleRelHrefs) ) {
                $checkTagsFor = 'styles';
            } else {
                $checkTagsFor = 'scripts';
            }

            return self::stripTagsWithAsAttributeRelatedToUnloadAssets($htmlSource, $checkTagsFor);
        }

        return $htmlSource;
    }

    /**
     * @param $htmlSource
     * @param string $checkTagsFor ("styles_scripts", "styles",  "scripts")
     *
     * @return string
     */
    public static function stripTagsWithAsAttributeRelatedToUnloadAssets($htmlSource, $checkTagsFor = 'styles_scripts')
    {
        $matchesSourcesFromTags = array();

        $regExPartAsToGet = 'style|script';
        $domTagSelectorExp = '//link[@as="style"]|//link[@as="script"]';

        if ($checkTagsFor === 'styles') {
            $regExPartAsToGet = 'style';
            $domTagSelectorExp = '//link[@as="style"]';
        } elseif ($checkTagsFor === 'scripts') {
            $regExPartAsToGet = 'script';
            $domTagSelectorExp = '//link[@as="script"]';
        }

	    /*
		  * Option 1: DOM + Regular Expression (Best)
		 */
	    if ( Misc::isDOMDocumentOn() ) {
            $dom = Misc::initDOMDocument();

            preg_match_all('#<head[^>]*>(.*?)</head>(.*?)<body#Umsi', $htmlSource, $matchesContentsInHeadTag);
            preg_match_all('#<body[^>]*>(.*?)</body#Umsi', $htmlSource, $matchesContentsInBodyTag);

            $headTagContent = isset($matchesContentsInHeadTag[1][0]) ? $matchesContentsInHeadTag[1][0] : '';
            $bodyTagContent = isset($matchesContentsInBodyTag[1][0]) ? $matchesContentsInBodyTag[1][0] : '';

            $htmlSourceToCheck = '';

            if ( preg_match('#<link[^>]*(as(\s+|)=(\s+|)(|"|\')'.$regExPartAsToGet.'(|"|\'))[^>]*>#Umi', $headTagContent) ) {
                $htmlSourceToCheck .= $headTagContent;
            }

            if ( preg_match('#<link[^>]*(as(\s+|)=(\s+|)(|"|\')'.$regExPartAsToGet.'(|"|\'))[^>]*>#Umi', $bodyTagContent) ) {
                $htmlSourceToCheck .= $bodyTagContent;
            }

            if ($htmlSourceToCheck === '') {
                $htmlSourceToCheck = $htmlSource;
            }

            $dom->loadHTML( self::cleanerHtmlSource( $htmlSourceToCheck, array( 'for_fetching_link_as_tags' ) ) );
            $selector = new \DOMXPath( $dom );

            $domTagQuery = $selector->query( $domTagSelectorExp );

		    if (count($domTagQuery) < 1) {
			    // No LINK tags found with the specified "as" attribute? Stop here!
			    return $htmlSource;
		    }

            foreach ($domTagQuery as $link) {
			    $linkTagParts   = array('<link ');

			    foreach ($link->attributes as $attr) {
				    $attrName  = $attr->nodeName;
				    $attrValue = $attr->nodeValue;

				    if ($attrName) {
					    if ($attrValue !== '') {
						    $linkTagParts[] = '(\s+|)' . preg_quote($attrName, '/') . '(\s+|)=(\s+|)(|"|\')' . preg_quote($attrValue, '/') . '(|"|\')(|\s+)';
					    } else {
						    $linkTagParts[] = '(\s+|)' . preg_quote($attrName, '/') . '(|((\s+|)=(\s+|)(|"|\')(|"|\')))';
					    }
				    }
			    }

			    $linkTagParts[] = '(|\s+)(|/)>';

			    $linkTagFinalRegExPart = implode('', $linkTagParts);

                preg_match_all(
				    '#'.$linkTagFinalRegExPart.'#Umi',
				    $htmlSource,
				    $matchSourceFromTag,
				    PREG_SET_ORDER
			    );

                // It always has to be a match from the DOM generated tag
			    // Otherwise, default it to RegEx
			    if ( empty($matchSourceFromTag[0]) ) {
				    $fallbackToRegex = true;
				    break;
			    }

                $matchesSourcesFromTags[] = $matchSourceFromTag[0];
		    }
	    }

        /*
		  * Option 2: Regular Expression (Fallback)
		 */
	    if ( (isset($fallbackToRegex) && $fallbackToRegex) || ! Misc::isDOMDocumentOn() ) {
		    preg_match_all( '#<link[^>]*(as(\s+|)=(\s+|)(|"|\')'.$regExPartAsToGet.'(|"|\'))[^>]*>#Umi', self::cleanerHtmlSource( $htmlSource, array( 'for_fetching_link_as_tags' ) ), $matchesSourcesFromTags, PREG_SET_ORDER );
	    }

        if ( empty($matchesSourcesFromTags) ) {
            return $htmlSource;
        }

        $matchedLinkTags = array();

        foreach ( $matchesSourcesFromTags as $matchedTagArr ) {
            $matchedLinkTag = isset( $matchedTagArr[0] ) ? $matchedTagArr[0] : '';
            $matchedLinkTags[$matchedLinkTag] = '';
        }

        return strtr($htmlSource, $matchedLinkTags);
    }

	/**
     * @param bool $forCurrentSite
     *
	 * @return string
	 */
	public static function getRelPathPluginCacheDir($forCurrentSite = true)
	{
		// In some cases, hosting companies put restriction for writable folders
		// Pantheon, for instance, allows only /wp-content/uploads/ to be writable
		// For security reasons, do not allow ../
		$getRelPathPluginCacheDir = defined('WPACU_CACHE_DIR') && strpos(WPACU_CACHE_DIR, '../') === false
			? WPACU_CACHE_DIR
			: self::$relPathPluginCacheDirDefault;

        if ($forCurrentSite) {
            if (is_multisite()) {
                $currentSiteId = get_current_blog_id();

                if ($currentSiteId === 0) {
                    $currentSiteId = 1;
                }
            } else {
                $currentSiteId = self::$cacheDirNameSingleNoMultiSite;
            }

            $getRelPathPluginCacheDir = rtrim($getRelPathPluginCacheDir, '/') . '/'. $currentSiteId . '/';
        }

        return $getRelPathPluginCacheDir;
	}

    /**
     * @param $htmlSource
     *
     * @return array|string|string[]
     */
    public static function clearFrontendFormFromHtmlSourceForProcessing($htmlSource)
    {
        $wpacuFrontendFormOutput = Misc::extractBetween(
                $htmlSource,
                '<span data-wpacu-delimiter-frontend-form-start="1" style="display:none;"></span>',
                '<span data-wpacu-delimiter-frontend-form-end="1" style="display:none;"></span>'
        );

        return str_replace( $wpacuFrontendFormOutput, '', $htmlSource );
    }

	/**
	 * The following output is ONLY used for fetching purposes
	 * It will not be part of the final output
	 *
	 * @param $htmlSourceToFetchFrom
	 * @param $params
	 *
	 * @return string|string[]|null
	 */
	public static function cleanerHtmlSource($htmlSourceToFetchFrom, $params = array('strip_content_between_conditional_comments'))
	{
        if ( ! $htmlSourceToFetchFrom ) {
            return $htmlSourceToFetchFrom;
        }

        $htmlSourceToFetchFromUnchanged = $htmlSourceToFetchFrom;

        if (Main::instance()->isFrontendEditView) {
            $htmlSourceToFetchFrom = self::clearFrontendFormFromHtmlSourceForProcessing($htmlSourceToFetchFrom);
        }

        if (in_array('for_fetching_link_tags', $params)) {
			$htmlSourceToFetchFrom = preg_replace( array(
				'@<(style|script|noscript|a)[^>]*?>.*?</\\1>@si',
				'#<(meta|img)([^<>]+)/?>#iU'
			), '', $htmlSourceToFetchFrom );
		} elseif (in_array('for_fetching_link_as_tags', $params)) {
            $htmlSourceToFetchFrom = preg_replace( array(
                '@<(style|script|noscript|a)[^>]*?>.*?</\\1>@si',
                '#<(meta|img)([^<>]+)/?>#iU',
                '#<link[^>]*(rel(\s+|)=(\s+|)(|"|\')stylesheet|profile|alternate(|"|\'))[^>]*(>)#Umi'
            ), '', $htmlSourceToFetchFrom );
        } else {
			// Strip NOSCRIPT tags
			$htmlSourceToFetchFrom = preg_replace( '@<(noscript)[^>]*?>.*?</\\1>@si', '', $htmlSourceToFetchFrom );
		}

		// Case: Return the HTML source without any conditional comments and the content within them
		if ( in_array('strip_content_between_conditional_comments', $params) && ! empty($htmlSourceToFetchFrom) ) {
			preg_match_all('#<!--\[if(.*?)]>(<!-->|-->|\s|)(.*?)(<!--<!|<!)\[endif]-->#si', $htmlSourceToFetchFrom, $matchedContent);

			if ( ! empty($matchedContent[0]) ) {
				foreach ($matchedContent[0] as $conditionalHtmlContent) {
					$htmlSourceToFetchFrom = str_replace($conditionalHtmlContent, '', $htmlSourceToFetchFrom);
				}
			}
		}

        if (empty($htmlSourceToFetchFrom)) {
            return $htmlSourceToFetchFromUnchanged;
        }

		return trim($htmlSourceToFetchFrom);
	}

	/**
	 * Is this a regular WordPress page (not feed, REST API etc.)?
	 * If not, do not proceed with any CSS/JS combine
	 *
	 * @return bool
	 */
	public static function doCombineIsRegularPage()
	{
		// In particular situations, do not process this
		if (strpos($_SERVER['REQUEST_URI'], '/wp-content/themes/') !== false && strpos($_SERVER['REQUEST_URI'], '/'.Misc::getPluginsDir().'/') !== false) {
			return false;
		}

		if (Misc::endsWith($_SERVER['REQUEST_URI'], '/comments/feed/')) {
			return false;
		}

		if (str_replace('//', '/', site_url() . '/feed/') === $_SERVER['REQUEST_URI']) {
			return false;
		}

		if (is_feed()) { // any kind of feed page
			return false;
		}

		return true;
	}

    /**
     * Build the relative cache name for one individually optimized CSS or JavaScript asset.
     * The caller places it under css/item/ or js/item/ and adds the final .css or .js extension.
     * In these examples HASH is the SHA-1 of the optimized content passed in as $fileVer.
     *
     * Source path (standard WordPress layout) -> cache path after css/item/ or js/item/
     * wp-content/plugins/woocommerce/assets/css/woocommerce.css -> p/woocommerce/assets/css/woocommerce-vHASH.css
     * wp-content/themes/savoy/style.css                         -> t/savoy/style-vHASH.css
     * wp-includes/js/jquery/jquery.min.js                       -> i/js/jquery/jquery-min-vHASH.js
     * wp-admin/css/common.css                                   -> a/css/common-vHASH.css
     * wp-content/mu-plugins/tools/banner.css                    -> mu/tools/banner-vHASH.css
     * wp-content/uploads/elementor/css/post-42.css              -> u/elementor/css/post-42-vHASH.css
     * wp-content/custom/app.css                                 -> c/custom/app-vHASH.css
     * assets/app.js (relative to the WordPress root)            -> s/assets/app-vHASH.js
     * /outside/custom/banner.css                                -> l/fa5dcce5c21a/banner-vHASH.css
     *
     * For external paths, the 12 hex digits identify the source directory by its SHA-1.
     * Plugin and theme directory names below the short prefix remain visible in the URL.
     *
     * @param bool $isFile Whether the source is a local file.
     * @param string|false $localAssetPath Local source path, when available.
     * @param string $assetHandle WordPress handle used for non-file sources.
     * @param string $fileVer Content hash supplied by the optimizer.
     *
     * @return string Relative cache name without the final extension.
     */
    public static function generateUniqueNameForCachedAsset($isFile, $localAssetPath, $assetHandle, $fileVer)
    {
        if ( ! $isFile ) {
            return sanitize_title($assetHandle) . '-v' . $fileVer;
        }

        // Match specific directories before their content and site roots.
        $path  = wp_normalize_path($localAssetPath);
        $roots = array(
            'mu' => WPMU_PLUGIN_DIR,
            'p'  => WP_PLUGIN_DIR,
            't'  => WP_CONTENT_DIR . '/themes',
            'u'  => WP_CONTENT_DIR . '/uploads',
            'i'  => ABSPATH . WPINC,
            'a'  => ABSPATH . 'wp-admin',
            'c'  => WP_CONTENT_DIR,
            's'  => ABSPATH
        );

        // An external filesystem location must never become part of a public cache URL.
        $relative = 'l/' . substr(sha1(dirname($path)), 0, 12) . '/' . basename($path);

        foreach ($roots as $origin => $root) {
            $prefix = rtrim(wp_normalize_path($root), '/') . '/';

            if ( strpos($path, $prefix) === 0 && ! preg_match('~(?:^|/)\.{1,2}(?:/|$)~', $path) ) {
                $relative = $origin . '/' . substr($path, strlen($prefix));
                break;
            }
        }

        $parts   = explode('/', $relative);
        $stem    = pathinfo(array_pop($parts), PATHINFO_FILENAME);
        $parts[] = $stem;

        foreach ($parts as $index => $part) {
            // Cache components are URL-safe and cannot introduce another extension or directory.
            $slug = trim(preg_replace('/[^a-zA-Z0-9_-]+/', '-', $part), '-');

            if ($slug === '' || strlen($slug) > 160) {
                $slug = substr($slug, 0, 140) . '-' . substr(sha1($part), 0, 12);
            }
            $parts[$index] = $slug;
        }

        return implode('/', $parts) . '-v' . $fileVer;
    }

    /**
     * Allow cleanup to prune empty source directories from both cache layouts.
     *
     * @param string $relative Directory relative to the site's cache root.
     * @return bool
     */
    public static function isMirroredAssetDirectory($relative)
    {
        $parts = explode('/', $relative, 4);

        return isset($parts[2]) && ($parts[0] === 'css' || $parts[0] === 'js')
            && $parts[1] === self::$optimizedSingleFilesDir
            && in_array($parts[2], array(
                'p', 'mu', 't', 'u', 'i', 'a', 'c', 's', 'l',
                // Earlier versions wrote these directory names under item/.
                'plugins', 'mu-plugins', 'themes', 'uploads', 'content', 'site', 'local'
            ), true);
    }

	/**
	 * @param $href
	 * @param $assetType
	 *
	 * @return bool|string
	 */
	public static function getLocalAssetPath($href, $assetType)
	{
		// Check if it starts without "/" or a protocol; e.g. "wp-content/theme/style.css", "wp-content/theme/script.js"
		if (strncmp($href, '/', 1) !== 0 &&
            strncmp($href, '//', 2) !== 0 &&
            strncasecmp($href, 'http://', 7) !== 0 &&
            strncasecmp($href, 'https://', 8) !== 0
		) {
			$href = '/'.$href; // append the forward slash to be processed as relative later on
		}

		// starting with "/", but not with "//"
		$isRelHref = (strncmp($href, '/', 1) === 0 && strncmp($href, '//', 2) !== 0);

		if (! $isRelHref) {
			$href = self::isSourceFromSameHost($href);

			if (! $href) {
				return false;
			}
		}

		$hrefRelPath = self::getSourceRelPath($href);

		if (strncmp($hrefRelPath, '/', 1) === 0) {
			$hrefRelPath = substr($hrefRelPath, 1);
		}

        $localPathToUseForRoot = Misc::getWpRootDirPathBasedOnPath($hrefRelPath);

		$localAssetPossiblePaths = array($localPathToUseForRoot . $hrefRelPath);

		// Perhaps the URL starts with / (not //) and site_url() was not used
		$parseSiteUrlPath = (string)parse_url(site_url(), PHP_URL_PATH);

		// This is in case we have something like this in the source (hardcoded or generated through a plugin)
		// /blog/wp-content/plugins/custom-plugin-slug/script.js
		// and the site_url() is equal with https://www.mysite.com/blog
		if ($parseSiteUrlPath !== '/' && strlen($parseSiteUrlPath) > 1 && strpos($href, $parseSiteUrlPath) === 0) {
			$relPathFromWpRootDir = str_replace($parseSiteUrlPath, '', $href);
			$altHrefRelPath = str_replace('//', '/', $localPathToUseForRoot . $relPathFromWpRootDir);
			$localAssetPossiblePaths[] = $altHrefRelPath;
		}

		foreach ($localAssetPossiblePaths as $localAssetPath) {
			if ( strpos( $localAssetPath, '?ver' ) !== false ) {
				list( $localAssetPathAlt, ) = explode( '?ver', $localAssetPath );
				$localAssetPath = $localAssetPathAlt;
			}

			// Not using "?ver="
			if ( strpos( $localAssetPath, '.' . $assetType . '?' ) !== false ) {
				list( $localAssetPathAlt, ) = explode( '.' . $assetType . '?', $localAssetPath );
				$localAssetPath = $localAssetPathAlt . '.' . $assetType;
			}

			if ( strrchr( $localAssetPath, '.' ) === '.' . $assetType && is_file( $localAssetPath ) ) {
				return $localAssetPath;
			}
		}

		return false;
	}

	/**
	 * @param $assetHref
	 *
	 * @return array|false|string|string[]
	 */
	public static function getPathToAssetDir($assetHref)
	{
		$posLastSlash   = strrpos($assetHref, '/');
		$pathToAssetDir = substr($assetHref, 0, $posLastSlash);

		$parseUrl = parse_url($pathToAssetDir);

		if ((isset($parseUrl['scheme']) && $parseUrl['scheme'] !== '') || strncmp($pathToAssetDir, '//', 2) === 0) {
			// Use the parsed path instead of stripping only the host. The latter leaves the
			// port behind (e.g. ":8888/path") and corrupts relative URLs in optimized CSS.
			$pathToAssetDir = isset($parseUrl['path']) ? $parseUrl['path'] : '';
		}

		return $pathToAssetDir;
	}

	/**
	 * @param $sourceTag
	 *
	 * @return array|bool
     * @noinspection NestedAssignmentsUsageInspection
     */
	public static function getLocalCleanSourceFromTag($sourceTag)
	{
		$sourceFromTag = Misc::getValueFromTag($sourceTag);

		if (! $sourceFromTag) {
			return false;
		}

		// Check if it starts without "/" or a protocol; e.g. "wp-content/theme/style.css", "wp-content/theme/script.js"
		if (strncmp($sourceFromTag, '/', 1) !== 0 &&
            strncmp($sourceFromTag, '//', 2) !== 0 &&
            strncasecmp($sourceFromTag, 'http://', 7) !== 0 &&
            strncasecmp($sourceFromTag, 'https://', 8) !== 0
		) {
			$sourceFromTag = '/'.$sourceFromTag; // append the forward slash to be processed as relative later on
		}

		// Perhaps the URL starts with / (not //) and site_url() was not used
		$altFilePathForRelSource = $isRelPath = false;
		$parseSiteUrlPath = (string)parse_url(site_url(), PHP_URL_PATH);

		// This is in case we have something like this in the HTML source (hardcoded or generated through a plugin)
		// <link href="/blog/wp-content/plugins/custom-plugin-slug/script.js" rel="preload" as="script" type="text/javascript">
		// and the site_url() is equal with https://www.mysite.com/blog
		if ($parseSiteUrlPath !== '/' && strlen($parseSiteUrlPath) > 1 && strpos($sourceFromTag, $parseSiteUrlPath) !== false) {
			$relPathFromRootDir = str_replace($parseSiteUrlPath, '', $sourceFromTag);
			$altFilePathForRelSource = str_replace('//', '/', Misc::getWpRootDirPathBasedOnPath($relPathFromRootDir) . $relPathFromRootDir);
		} elseif (strncmp($sourceFromTag, '/', 1) === 0 && strncmp($sourceFromTag, '//', 2) !== 0) {
			$altFilePathForRelSource = str_replace('//', '/', Misc::getWpRootDirPathBasedOnPath($sourceFromTag) . $sourceFromTag);
		}

		if ($altFilePathForRelSource && (strpos($altFilePathForRelSource, '.css?') !== false || strpos($altFilePathForRelSource, '.js?') !== false)) {
			list($altFilePathForRelSource) = explode('?', $altFilePathForRelSource);
		}

		if ( $altFilePathForRelSource && (is_file(Misc::getWpRootDirPathBasedOnPath($sourceFromTag) . $sourceFromTag) || is_file($altFilePathForRelSource)) ) {
			$isRelPath = true;
		}

		// In case the match was something like "src='//mydomain.com/file.js'"
		// Leave nothing to chance as often the prefix is stripped
		$cleanSiteUrl = str_replace(array('http://', 'https://'), '//', site_url());

		if ($isRelPath || (stripos($sourceFromTag, $cleanSiteUrl) !== false) || (stripos($sourceFromTag, site_url()) !== false)) {
			$cleanSourceUrlFromTag = trim($sourceFromTag, '?&');
			$afterQuestionMark = WPACU_PLUGIN_VERSION;

			// Is it a dynamic URL? Keep the full path
			if (strpos($cleanSourceUrlFromTag, '.php') !== false ||
			    strpos($cleanSourceUrlFromTag, '/?') !== false ||
			    strpos($cleanSourceUrlFromTag, rtrim(site_url(), '/').'?') !== false) {
				list(,$afterQuestionMark) = explode('?', $sourceFromTag);
			} elseif (strpos($sourceFromTag, '?') !== false) {
				list($cleanSourceUrlFromTag, $afterQuestionMark) = explode('?', $sourceFromTag);
			}

			if (! $afterQuestionMark) {
				return false;
			}

			return array('source' => $cleanSourceUrlFromTag, 'after_question_mark' => $afterQuestionMark);
		}

		return false;
	}

	/**
	 * @param $href
	 *
	 * @return bool
	 */
	public static function isSourceFromSameHost($href)
	{
		if (! is_string($href) || trim($href) === '') {
			return false;
		}

		$href      = trim($href);
		$siteDbUrl = (string) get_option('siteurl');
		$siteParts = wp_parse_url($siteDbUrl);

		if (! is_array($siteParts) || empty($siteParts['host'])) {
			return false;
		}

		if (strncmp($href, '//', 2) === 0) {
			$siteScheme = isset($siteParts['scheme']) && in_array(strtolower($siteParts['scheme']), array('http', 'https'), true)
				? strtolower($siteParts['scheme'])
				: 'https';
			$href = $siteScheme . ':' . $href;
		}

		$assetParts = wp_parse_url($href);

		if (! is_array($assetParts) || empty($assetParts['scheme']) || empty($assetParts['host'])) {
			return false;
		}

		$assetScheme = strtolower($assetParts['scheme']);
		$assetHost   = strtolower(rtrim($assetParts['host'], '.'));

		if (! in_array($assetScheme, array('http', 'https'), true) || isset($assetParts['user']) || isset($assetParts['pass'])) {
			return false;
		}

		// Configured CDN URLs are trusted origins, but the host (and any configured
		// path prefix) must match structurally. A substring in a path or query is
		// not enough to classify an unrelated URL as local.
		foreach (self::getAnyCdnUrls() as $cdnUrl) {
			$cdnUrl = trim($cdnUrl);

			if ($cdnUrl === '') {
				continue;
			}

			if (strncmp($cdnUrl, '//', 2) === 0) {
				$cdnUrl = $assetScheme . ':' . $cdnUrl;
			} elseif (strpos($cdnUrl, '://') === false) {
				$cdnUrl = $assetScheme . '://' . ltrim($cdnUrl, '/');
			}

			$cdnParts = wp_parse_url($cdnUrl);

			if (! is_array($cdnParts) || empty($cdnParts['host'])) {
				continue;
			}

			$cdnHost = strtolower(rtrim($cdnParts['host'], '.'));

			if ($assetHost !== $cdnHost) {
				continue;
			}

			$cdnPath   = isset($cdnParts['path']) ? '/' . trim($cdnParts['path'], '/') : '';
			$assetPath = isset($assetParts['path']) ? '/' . ltrim($assetParts['path'], '/') : '/';

			if ($cdnPath !== '' && $assetPath !== $cdnPath && strpos($assetPath, trailingslashit($cdnPath)) !== 0) {
				continue;
			}

			return $href;
		}

		foreach (self::$wellKnownExternalHosts as $knownExternalHost) {
			$knownExternalHost = strtolower(trim($knownExternalHost, '.'));

			if ($assetHost === $knownExternalHost || substr($assetHost, -strlen('.' . $knownExternalHost)) === '.' . $knownExternalHost) {
				return false;
			}
		}

		$siteUrlHost = strtolower(rtrim($siteParts['host'], '.'));

		// Different host name (most likely a third-party host such as fonts.googleapis.com)
		// must not be treated as a local source.
		if ($assetHost !== $siteUrlHost) {
			return false;
		}

		return $href;
	}

	/**
	 * @param $href
     * @param bool $stripVerIfLocal
	 *
	 * @return mixed
     * @noinspection NestedAssignmentsUsageInspection
     */
	public static function getSourceRelPath($href, $stripVerIfLocal = false)
	{
		// Already starts with / but not with //
		// Path is relative, just return it
		if (strncmp($href, '/', 1) === 0 && strncmp($href, '//', 2) !== 0) {
			return $href;
		}

		// Starts with // (protocol is missing)
		// Add a dummy one to validate the whole URL and get the host
		if (strncmp($href, '//', 2) === 0) {
			$href = (Misc::isHttpsSecure() ? 'https:' : 'http:') . $href;
		}

		$parseUrl = parse_url($href);
		$hrefHost = isset($parseUrl['host']) ? $parseUrl['host'] : false;

		if (! $hrefHost) {
			return $href;
		}

		// Sometimes host is different on Staging websites such as the ones from Siteground
		// e.g. staging1.domain.com and domain.com
		// We need to make sure that the URI path is fetched correctly based on the host value from the $href
		$siteDbUrl     = get_option('siteurl');

        $dbSiteUrlHost = parse_url($siteDbUrl, PHP_URL_HOST);
		$finalBaseUrl  = str_replace($dbSiteUrlHost, $hrefHost, $siteDbUrl);

		$hrefAlt = $finalRelPath = $href;

		$cdnUrls = self::getAnyCdnUrls();

		// Are there any CDN urls set? Filter them out in order to retrieve the relative path
		if (! empty($cdnUrls)) {
			foreach ($cdnUrls as $cdnUrl) {
				$hrefCleanArray = self::getCleanHrefAfterCdnStrip(trim($cdnUrl), $hrefAlt);
				$cdnNoPrefix = $hrefCleanArray['cdn_no_prefix'];

				$finalRelPath = str_replace(
					array('http://'.$cdnNoPrefix, 'https://'.$cdnNoPrefix, '//'.$cdnNoPrefix),
					'',
					$finalRelPath
				);
			}
		}

		if (strncmp($finalRelPath, 'http', 4) === 0) {
			list(,$noProtocol) = explode('://', $finalBaseUrl);
			$finalBaseUrls = array(
				'http://'.$noProtocol,
				'https://'.$noProtocol
			);
		} else {
			$finalBaseUrls = array($finalBaseUrl);
		}

		$finalRelPath = str_replace($finalBaseUrls, '', $finalRelPath);

		if (defined('WP_ROCKET_CACHE_BUSTING_URL') && function_exists('get_current_blog_id') && get_current_blog_id()) {
			$finalRelPath = str_replace(
				array(WP_ROCKET_CACHE_BUSTING_URL . get_current_blog_id(), WP_ROCKET_CACHE_BUSTING_URL),
				'',
				$finalRelPath
			);
		}

        if ($stripVerIfLocal) {
            $possiblePathToLocalFile = str_replace('//', '/', Misc::getWpRootDirPathBasedOnPath($finalRelPath) . $finalRelPath);

            if (strpos($possiblePathToLocalFile, '?') !== false) {
                list ($pathToLocalFile) = explode('?', $possiblePathToLocalFile);

                if (is_file($pathToLocalFile)) {
                    // Strip anything after '?'
                    // e.g. 'file.min.css?ver=10' -- 'file.min.css'
                    // e.g. 'other-file.min.js?version=11' -- 'other-file.min.js'
                    list ($finalRelPath) = explode('?', $finalRelPath);
                }
            }
        }

		return $finalRelPath;
	}

	/**
	 * @param $cdnUrl
	 * @param $hrefAlt
	 *
	 * @return array
	 */
	public static function getCleanHrefAfterCdnStrip($cdnUrl, $hrefAlt)
	{
		if (strpos($cdnUrl, '//') !== false) {
			$parseUrl = parse_url($cdnUrl);
			$cdnNoPrefix = $parseUrl['host'];

			if (isset($parseUrl['path']) && $parseUrl['path'] !== '') {
				$cdnNoPrefix .= $parseUrl['path'];
			}
		} else {
			$cdnNoPrefix = $cdnUrl; // CNAME
		}

		$hrefAlt = str_ireplace(array('http://' . $cdnNoPrefix, 'https://' . $cdnNoPrefix, '//'.$cdnNoPrefix), '', $hrefAlt);

		return array('cdn_no_prefix' => $cdnNoPrefix, 'rel_href' => $hrefAlt);
	}

    /**
     * A cached group is valid only for the current tags, inline data, settings and sources.
     * Include every source, including the first tag which is replaced before stripping.
     * The parsed document is also reused when rebuilding groups.
     *
     * @param \DOMDocument $dom
     * @param string $assetType
     * @return string
     */
    public static function getCombineSourceSignature($dom, $assetType, &$sourceHashes = array(), &$inertSources = array(), &$sourceFiles = array(), &$registeredInline = array(), &$resolvedTranslations = null)
    {
        global $wp_scripts;
        $registeredScripts = isset($wp_scripts->registered) ? $wp_scripts->registered : array();
        $inertSources = self::getInertAssetSources($dom, $assetType);
        // Version the validation schema so older indices are rebuilt once.
        $parts = array('combine-validation-v4', Main::instance()->settings, $inertSources);
        $xpath = new \DOMXPath($dom);
        $query = $assetType === 'css'
            ? './/link[(@rel="stylesheet" or @rel="preload") and not(ancestor::template)] | .//style[not(ancestor::template)]'
            : './/script[not(ancestor::template)]';
        foreach (array('head', 'body') as $location) {
            $section = $dom->getElementsByTagName($location)->item(0);
            if (! $section) { continue; }
            $parts[] = $location;
            foreach ($xpath->query($query, $section) as $node) {
                $separateInline = $assetType === 'js' && ! $node->hasAttribute('src')
                    && ! CombineJs::isAttachedInlineScript($node, $registeredScripts, $resolvedTranslations);
                // Nonces vary per response. Compare their presence, retaining the live
                // value in the document and every other attribute/content difference.
                $comparisonNode = ($separateInline || $node->hasAttribute('nonce')) ? $node->cloneNode(! $separateInline) : $node;
                if ($comparisonNode->hasAttribute('nonce')) { $comparisonNode->setAttribute('nonce', ''); }
                if ($separateInline) {
                    // Separate inline code stays in the current HTML. Only its attributes,
                    // position and empty/nonempty state can affect grouping/body defer.
                    $parts[] = array('separate-inline', $dom->saveHTML($comparisonNode), trim($node->nodeValue) !== '');
                } else {
                    // Eligible attached inline data can enter the bundle and must invalidate it.
                    $parts[] = $dom->saveHTML($comparisonNode);
                }
                $url = $node->getAttribute($assetType === 'css' ? 'href' : 'src');
                $handle = $assetType === 'js' ? trim($node->getAttribute('data-wpacu-script-handle')) : '';
                if ($assetType === 'js' && $url && $handle !== '') {
                    if (! isset($registeredInline[$handle])) {
                        $registeredInline[$handle] = CombineJs::getRegisteredInlineSignature($handle, $registeredScripts, $resolvedTranslations);
                    }
                    $parts[] = array('registered-inline', $handle, $registeredInline[$handle]);
                }
                if ($url) {
                    $path = self::getLocalAssetPath($url, $assetType);
                    $sourceFiles[$url] = self::getCombineSourceFileHash($path, $assetType, $sourceHashes);
                    if ($path) { $parts[] = $sourceFiles[$url]; }
                }
            }
        }
        return sha1(wp_json_encode($parts));
    }

    /**
     * CSS can depend on local imports. Validate the expanded contents alongside
     * the raw file hash used to identify its original link.
     *
     * @param string|false $path
     * @param string $assetType
     * @param array $sourceHashes
     *
     * @return string|false
     */
    private static function getCombineSourceFileHash($path, $assetType, &$sourceHashes)
    {
        if ( ! $path || $assetType !== 'css' ) {
            return self::getCombineFileHash($path, $sourceHashes);
        }

        if ( ! array_key_exists($path, $sourceHashes) ) {
            $raw = FileSystem::fileJustGetContents($path);
            $sourceHashes[$path] = is_string($raw) ? sha1($raw) : false;
            if (is_string($raw) && OptimizeCss::hasImportRule($raw)) {
                $expanded = (new CombineCssImports())->resolveStylesheet($path, $raw);
                $sourceHashes['imports:' . $path] = OptimizeCss::hasImportRule($expanded) ? false : sha1($expanded);
            }
        }

        return isset($sourceHashes['imports:' . $path])
            ? 'imports:' . sha1($sourceHashes[$path] . ':' . $sourceHashes['imports:' . $path])
            : $sourceHashes[$path];
    }

    /**
     * Reuse reads only within the caller's current combine operation. Each new
     * operation starts with an empty map, so unchanged mtime/size cannot hide edits.
     * @return string|false
     */
    public static function getCombineFileHash($path, &$sourceHashes)
    {
        if (! $path) { return false; }
        if (! array_key_exists($path, $sourceHashes)) {
            $sourceHashes[$path] = is_file($path) && is_readable($path) ? sha1_file($path) : false;
        }
        return $sourceHashes[$path];
    }

    /** The fast path requires identical complete input, not only matching asset URLs. */
    public static function getCombineDocumentSignature($htmlSource)
    {
        return sha1('combine-validation-v4' . "\0" . wp_json_encode(Main::instance()->settings)
            . "\0" . (int) Main::instance()->isFrontendEditView . "\0" . $htmlSource);
    }

    /** Store one validation manifest per index, using public URLs rather than disk paths. */
    public static function attachCombineValidation(&$groups, $documentSignature, $sourceFiles, $registeredInline = array())
    {
        foreach ($groups as &$locationGroups) {
            foreach ($locationGroups as &$group) {
                $group['source_validation'] = array(
                    'version' => 5,
                    'document_signature' => $documentSignature,
                    'sources' => $sourceFiles,
                    'registered_inline' => $registeredInline
                );
                return;
            }
        }
    }

    /**
     * Skip DOM validation only for byte-identical HTML/settings and freshly checked
     * source contents. Missing/unresolved URLs are recorded too, so newly created
     * local files cannot slip through. Metadata alone never establishes a hit.
     * Call only after getAssetCachedData() has checked every generated bundle.
     */
    public static function combineCacheMatchesDocument($groups, $documentSignature, $assetType, &$sourceHashes, &$resolvedTranslations = null)
    {
        if (! is_array($groups) || ! $groups) { return false; }
        $validation = null;
        $sourceSignature = null;
        foreach ($groups as $locationGroups) {
            if (! is_array($locationGroups)) { return false; }
            foreach ($locationGroups as $group) {
                if (! is_array($group) || empty($group['source_signature'])) { return false; }
                if ($validation === null) {
                    if (! isset($group['source_validation']) || ! is_array($group['source_validation'])) { return false; }
                    $validation = $group['source_validation'];
                    $sourceSignature = $group['source_signature'];
                } elseif ($group['source_signature'] !== $sourceSignature) {
                    return false;
                }
            }
        }
        if (! isset($validation['version'], $validation['document_signature'], $validation['sources'], $validation['registered_inline'])
            || $validation['version'] !== 5 || $validation['document_signature'] !== $documentSignature
            || ! is_array($validation['sources']) || ! is_array($validation['registered_inline'])) { return false; }
        if ($assetType === 'js') {
            global $wp_scripts;
            $registeredScripts = isset($wp_scripts->registered) ? $wp_scripts->registered : array();
            foreach ($validation['registered_inline'] as $handle => $expectedHash) {
                if (CombineJs::getRegisteredInlineSignature($handle, $registeredScripts, $resolvedTranslations) !== $expectedHash) { return false; }
            }
        }
        foreach ($validation['sources'] as $url => $expectedHash) {
            $path = self::getLocalAssetPath($url, $assetType);
            // Ordinary files need only their original streaming hash on a cache hit.
            $checkImports = $assetType === 'css' && is_string($expectedHash) && strncmp($expectedHash, 'imports:', 8) === 0;
            $hash         = $checkImports ? self::getCombineSourceFileHash($path, $assetType, $sourceHashes)
                                          : self::getCombineFileHash($path, $sourceHashes);
            if ($hash !== $expectedHash) {
                // A formerly ordinary file may now contain an import.
                unset($sourceHashes[$path]);
                return false;
            }
        }
        return true;
    }

    /** @return bool */
    public static function combineCacheMatchesSource($groups, $signature)
    {
        if (! is_array($groups) || ! $groups) { return false; }
        foreach ($groups as $locationGroups) {
            if (! is_array($locationGroups)) { return false; }
            foreach ($locationGroups as $group) {
                if (! isset($group['source_signature']) || $group['source_signature'] !== $signature) { return false; }
            }
        }
        return true;
    }

    /**
     * Replacement helpers match URLs throughout the HTML. Keep shared template URLs
     * separate so replacing a live asset cannot consume or activate an inert tag.
     * @return array
     */
    public static function getInertAssetSources($dom, $assetType)
    {
        $xpath = new \DOMXPath($dom);
        $attribute = $assetType === 'css' ? 'href' : 'src';
        $query = $assetType === 'css' ? '//template//link[@href]' : '//template//script[@src]';
        $sources = array();
        foreach ($xpath->query($query) as $node) {
            $sources[self::getCombineSourceKey($node->getAttribute($attribute))] = true;
        }
        return $sources;
    }

    /** Replacement matching ignores versions, including on root-relative URLs. */
    public static function getCombineSourceKey($url)
    {
        return preg_replace('/[?#].*$/', '', self::getSourceRelPath($url, true));
    }

    /**
     * Validate the decoded spelling, but keep the original spelling on disk so existing cache keys still match.
     */
    private static function isStoragePathComponent($part)
    {
        if ( ! is_string($part) || $part === '' ) {
            return false;
        }

        $decoded = rawurldecode($part);

        if ($decoded === '.' || $decoded === '..' || strpbrk($decoded, "/\\") !== false
            || preg_match('/[\x00-\x1f\x7f]/', $decoded)) {
            return false;
        }

        // Windows also treats trailing dots/spaces, device names and alternate streams specially.
        return DIRECTORY_SEPARATOR !== '\\' || ! preg_match('/[<>:"|?*]|[. ]$|^(?:con|prn|aux|nul|com[1-9]|lpt[1-9])(?:\.|$)/i', $decoded);
    }

    /**
     * Per-page records use the host from WordPress and the original URL path, including any site subdirectory.
     */
    private static function pageStorageParts($path)
    {
        $host = parse_url(site_url(), PHP_URL_HOST);

        if ( ! self::isStoragePathComponent($host) || ! is_string($path) || substr($path, 0, 1) !== '/' ) {
            return false;
        }

        $parts = array($host);

        foreach (explode('/', $path) as $part) {
            if ($part === '') {
                continue;
            }

            if ( ! self::isStoragePathComponent($part) ) {
                return false;
            }

            $parts[] = $part;
        }

        return $parts;
    }

    private static function currentPageStorageParts()
    {
        $uri = isset($_SERVER['REQUEST_URI']) ? $_SERVER['REQUEST_URI'] : '';
        $path = explode('?', $uri, 2);
        $parts = self::pageStorageParts($path[0]);

        if ($parts === false) {
            return false;
        }

        if (is_404() || is_date() || MainFront::isHomePage()) {
            return array($parts[0]);
        }

        $page = get_query_var('paged');

        if ($page && (is_archive() || MainFront::isSingularPage())) {
            $base = isset($GLOBALS['wp_rewrite']->pagination_base) ? $GLOBALS['wp_rewrite']->pagination_base : 'page';
            $unpagedPath = str_replace('/'.$base.'/'.$page.'/', '', $path[0]);

            return self::pageStorageParts($unpagedPath === '' ? '/' : $unpagedPath);
        }

        return $parts;
    }

    /**
     * Walk only physical directories below the configured cache root. Check each component before mkdir
     * so that a missing subdirectory under a symbolic link cannot be created outside the cache.
     */
    private static function storageDirectory($parts, $create = false)
    {
        $siteDirectory = basename(self::getRelPathPluginCacheDir());

        if ($parts === false || ! self::isStoragePathComponent($siteDirectory)) {
            return false;
        }

        $base = rtrim(WP_CONTENT_DIR . self::getRelPathPluginCacheDir(false), '/');

        if ($create && ! is_dir($base) && ! @mkdir($base, FS_CHMOD_DIR, true) && ! is_dir($base)) {
            return false;
        }

        $dir = realpath($base);

        if ($dir === false) {
            return false;
        }

        array_unshift($parts, $siteDirectory, '_storage');

        foreach ($parts as $part) {
            $dir .= DIRECTORY_SEPARATOR . $part;

            if (is_link($dir)) {
                return false;
            }

            if ( ! is_dir($dir) ) {
                if ( ! $create || ( ! @mkdir($dir, FS_CHMOD_DIR) && ! is_dir($dir) ) ) {
                    return false;
                }
            }

            // Also catch a Windows junction before using it as a parent for the next component.
            if (DIRECTORY_SEPARATOR === '\\' && realpath($dir) !== $dir) {
                return false;
            }
        }

        return realpath($dir) === $dir ? $dir : false;
    }

    private static function storageFilePath($name, $type, $create = false)
    {
        if ( ! is_string($name) ) {
            return false;
        }

        if ($type === 'combine') {
            $parts = self::currentPageStorageParts();
            $name = self::filterStorageFileName($name);
        } elseif ($type === 'item' && self::isStoragePathComponent(self::$optimizedSingleFilesDir)) {
            $parts = array(self::$optimizedSingleFilesDir);
        } else {
            return false;
        }

        if ( ! self::isStoragePathComponent($name) || ! in_array(strrchr($name, '.'), array('.json', '.txt'), true) ) {
            return false;
        }

        $dir = self::storageDirectory($parts, $create);

        if ($dir === false) {
            return false;
        }

        $file = $dir . DIRECTORY_SEPARATOR . $name;

        return is_link($file) || ($create && file_exists($file) && ! is_file($file)) ? false : $file;
    }

	/**
	 * @param $jsonStorageFile
	 * @param $relPathAssetCacheDir
	 * @param $assetType
	 * @param $forType
	 *
	 * @return array|mixed|object
	 */
	public static function getAssetCachedData($jsonStorageFile, $relPathAssetCacheDir, $assetType, $forType = 'combine')
	{
        if (dirname($relPathAssetCacheDir) !== rtrim(self::getRelPathPluginCacheDir(), '/')) {
            return array();
        }

        $assetsFile = self::storageFilePath($jsonStorageFile, $forType);

        if ($assetsFile === false || ! is_file($assetsFile)) {
            return array();
        }

		if ($assetType === 'css' || $assetType === 'js') {
			$cachedAssetsFileExpiresIn = self::$cachedAssetFileExpiresIn;
		} else {
			return array();
		}

		// Delete cached file after it expired as it will be regenerated
		if (filemtime($assetsFile) < (time() - $cachedAssetsFileExpiresIn)) {
			self::clearAssetCachedData($jsonStorageFile);
			return array();
		}

		$optionValue = FileSystem::fileGetContents($assetsFile);

		if ($optionValue) {
			$optionValueArray = @json_decode($optionValue, ARRAY_A);

			if ($forType === 'combine') {
				if (is_array($optionValueArray) && ! empty($optionValueArray)) {
					$allGroupsExist = true;
					$groupCount = 0;
					foreach ($optionValueArray as $assetsValues) {
						if (! is_array($assetsValues)) { $allGroupsExist = false; break; }
						foreach ($assetsValues as $finalValues) {
							$fileKey = 'uri_to_final_'.$assetType.'_file';
							$sourcesKey = $assetType === 'css' ? 'link_hrefs' : 'script_srcs';
							if (! is_array($finalValues) || empty($finalValues[$fileKey]) || empty($finalValues[$sourcesKey])
							    || ! is_readable(WP_CONTENT_DIR . $relPathAssetCacheDir . $finalValues[$fileKey])
							    || ! is_file(WP_CONTENT_DIR . $relPathAssetCacheDir . $finalValues[$fileKey])) {
								$allGroupsExist = false;
								break 2;
							}
							$groupCount++;
						}
					}
					if ($allGroupsExist && $groupCount > 0) { return $optionValueArray; }
				}
			} elseif ($forType === 'item') {
				return $optionValueArray;
			}
		}

		// File exists, but it's invalid or outdated; Delete it as it has to be re-generated
		self::clearAssetCachedData($jsonStorageFile);

		return array();
	}

	/**
	 * @param $jsonStorageFile
	 * @param $relPathAssetCacheDir
	 * @param $list
	 * @param $forType
	 */
	public static function setAssetCachedData($jsonStorageFile, $relPathAssetCacheDir, $list, $forType = 'combine')
	{
        if (dirname($relPathAssetCacheDir) !== rtrim(self::getRelPathPluginCacheDir(), '/')) {
            return;
        }

        $assetsFile = self::storageFilePath($jsonStorageFile, $forType, true);

        if ($assetsFile !== false) {
            FileSystem::filePutContents($assetsFile, $list);
        }
	}

	/**
	 * @param $jsonStorageFile
     *
     * @return array
	 */
	public static function clearAssetCachedData($jsonStorageFile)
	{
        if (strpos($jsonStorageFile, '-combined') !== false) {
            $type = 'combine';
        } elseif (strpos($jsonStorageFile, '_optimize_') !== false) {
            $type = 'item';
        } else {
            return;
        }

        $assetsFile = self::storageFilePath($jsonStorageFile, $type);

        if ($assetsFile === false) {
            return;
        }

        $clearedFile = false;

		if (is_file($assetsFile)) { // avoid E_WARNING errors | check if it exists first
			$clearedFile = @unlink($assetsFile);
		}

        return array('file' => $assetsFile, 'cleared' => $clearedFile);
	}

	/**
	 * Clears all CSS & JS cache
	 *
	 * @param bool $redirectAfter
     *
     * @return void
     */
	public static function clearCache($redirectAfter = false)
	{
        if (self::doNotClearCache()) {
			return;
		}

		// Any actions before clearing the cache?
		do_action('wpacu_clear_cache_before');

		$isUriRequest = isset($_GET['wpacu_clear_cache_print']);
		$isAjaxCallOrUriRequest = (isset($_REQUEST['action']) && $_REQUEST['action'] === WPACU_PLUGIN_ID . '_clear_cache' && is_admin()) || $isUriRequest;

        $clearedOutput = array();
        $clearedCount  = 0;
        list($assetCutoff, $inlineCutoff) = self::cacheClearCutoffs();

        $cacheDir   = WP_CONTENT_DIR . self::getRelPathPluginCacheDir();
        $storageDir = $cacheDir . '_storage';
        $siteHost   = (string) parse_url(site_url(), PHP_URL_HOST);
        $sitePath   = (string) parse_url(site_url(), PHP_URL_PATH);
        $siteDir    = rtrim($storageDir . '/' . $siteHost . $sitePath, '/');

        // Other per-URL storage trees only contain metadata that we should clear.
        $targetedDirs = array(
            $cacheDir . 'css'       => '.css',
            $cacheDir . 'js'        => '.js',
            $storageDir . '/item'   => '',
            $siteDir . '/category'  => '',
            $siteDir . '/author'    => '',
            $siteDir . '/tag'       => ''
        );

        $cacheRoot = realpath($cacheDir);
        foreach ($targetedDirs as $dir => $assetExt) {
            $resolvedDir = realpath($dir);
            if ($cacheRoot === false || $resolvedDir === false || strpos($resolvedDir, $cacheRoot . DIRECTORY_SEPARATOR) !== 0) {
                continue;
            }

            $inlineDir = $dir . '/' . self::$optimizedSingleFilesDir . '/inline';

            foreach (self::cacheDirectoryEntries($dir) as $path) {
                if (is_dir($path)) {
                    // Only prune directories previously eligible for removal.
                    if ($assetExt !== '' && strpos($path, $dir . '/logged-in/') !== 0
                        && ! self::isMirroredAssetDirectory(substr($path, strlen($cacheDir)))) {
                        continue;
                    }
                    if ( ! Misc::removeEmptyDirectory($path) ) {
                        continue;
                    }
                    $description = $assetExt === '' ? 'storage file cleared and its directory' : 'empty cache directory';
                } else {
                    $ext       = strrchr(basename($path), '.');
                    $isStorage = $ext === '.txt' || $ext === '.json';
                    if ( ! $isStorage && $ext !== '.css' && $ext !== '.js' ) {
                        continue;
                    }
                    if ( ! is_file($path) ) {
                        continue;
                    }
                    if ( ! $isStorage ) {
                        // Inline copies expire independently of the external asset retention setting.
                        $cutoff = $ext === $assetExt && dirname($path) === $inlineDir
                            ? max($assetCutoff, $inlineCutoff) : $assetCutoff;
                        $mtime = @filemtime($path);
                        if ($mtime === false || $mtime >= $cutoff) {
                            continue;
                        }
                    }
                    if ( ! @unlink($path) ) {
                        continue;
                    }
                    $description = $isStorage ? 'storage file' : 'cached asset file';
                }

                if ($isAjaxCallOrUriRequest) {
                    ++$clearedCount;
                    if ($clearedCount <= 100) {
                        $clearedOutput[] = $path . ' (' . $description . ')';
                    }
                }
            }

            Misc::removeEmptyDirectory($dir);
        }

        if (is_dir($cacheDir)) {
            wpacuDefineConstant('WPACU_SITE_URL_HOST', $siteHost);
            self::rmNonEmptyItemsStorageDir($storageDir);
        }


		if ($isAjaxCallOrUriRequest) {
			if (! empty($clearedOutput)) {
				echo 'The following files/directories have been cleared:'."\n";
				if ($isUriRequest) { echo '<br />'; }

				foreach ($clearedOutput as $clearedInfo) {
					echo esc_html($clearedInfo)."\n";
					if ($isUriRequest) { echo '<br />'; }
				}
			}

            if ($clearedCount > count($clearedOutput)) {
                echo ($clearedCount - count($clearedOutput)) . " additional entries cleared.\n";
            }
		}

        self::finishCacheCleanup($isAjaxCallOrUriRequest);

		if ($isUriRequest) {
			exit();
		}

		if ($redirectAfter && wp_get_referer()) {
            if (isset($_GET['wpacu_dash_area']) && is_admin()) {
	            // it will be used later (after the admin reaches the redirected page)
                // to show the admin notice that the cache was cleared
	            set_transient( WPACU_PLUGIN_ID . '_cache_just_cleared_via_link_dash_area', true );
            }

			wp_safe_redirect(add_query_arg(array('wpacu_cache_cleared' => 1), wp_get_referer()));
			exit();
		}
	}

    /**
     * Snapshot the two retention windows when a cleanup starts.
     */
    public static function cacheClearCutoffs()
    {
		// No settings available? Must be triggered very early before 'init' action hook; Get the settings!
		if ( ! isset(Main::instance()->settings['clear_cached_files_after']) ) {
			$wpacuSettingsClass = new Settings();
			Main::instance()->settings = $wpacuSettingsClass->getAll();
		}

        $days = (int) Main::instance()->settings['clear_cached_files_after'];
        $now  = time();
        return array(
            $now - ($days > 0 ? 86400 * $days : self::$cachedAssetFileExpiresIn),
            $now - self::$cachedAssetFileExpiresIn
        );
    }

    /**
     * Finalize both synchronous and batched clears after the filesystem pass.
     */
    public static function finishCacheCleanup($isAjaxCallOrUriRequest = false)
    {
        self::clearAllCacheOldLegacyDirs();

		/*
		 * STEP 2: Remove all transients related to the Minify CSS/JS files feature
		 */
		$toolsClass = new Tools();
		$toolsClass->clearAllCacheTransients();

		// Make sure all the caching files/folders are there in case the plugin was upgraded
		Plugin::createCacheFoldersFiles(array('css', 'js'));
        set_transient(WPACU_PLUGIN_ID . '_last_clear_cache', time());

		// Any actions after clearing the cache?
		do_action('wpacu_clear_cache_after');

		// [START - Clear cache for other plugins if they are enabled]
		// If, for any reason, someone uses Cache Enabler and want to prevent clearing its cache after Asset CleanUp Pro clears its own cache
		// they can do so via the following code (e.g. in functions.php of their Child theme):
		// add_filter('wpacu_clear_cache_enabler_cache', '__return_false');
		if (assetCleanUpClearCacheEnablerCache()) {
			if ($isAjaxCallOrUriRequest) {
				echo '<br />"Cache Enabler" plugin is active. The following action was called: "cache_enabler_clear_complete_cache"';
			}
			do_action('cache_enabler_clear_complete_cache'); // Cache Enabler
		}

		// [END - Clear cache for other plugins if they are enabled]
    }

	/**
     * This link is available in the top admin bar and the top right side of the plugin's pages
     *
	 * @return string
	 */
	public static function generateClearCachingUrl()
    {
		return admin_url('admin-post.php');
    }

    /**
     * Render the cache nonce with a different HTML ID for each form on the page.
     *
     * @param string $fieldId
     *
     * @return string
     */
    public static function getClearCacheNonceField($fieldId)
    {
        return '<input type="hidden" id="' . esc_attr($fieldId) . '" name="' . self::CLEAR_CACHE_NONCE_FIELD
            . '" value="' . esc_attr(wp_create_nonce('assetcleanup_clear_assets_cache')) . '" />'
            . wp_referer_field(false);
    }

	/**
	 * Special Case: Any CSS/JS files from /wp-content/cache//asset-cleanup/(css|js)/item/inline/
	 * These files are never loaded as static, externally (from LINK or SCRIPT tag);
	 * Their content is just pulled (if not expired) into the STYLE/SCRIPT inline tag
	 * If there are any expired files there, remove them
	 *
	 * @return void
	 */
	public static function clearAllCacheInlineContentFromTagsNonStatic()
	{
        $cutoff = time() - self::$cachedAssetFileExpiresIn;
        $dirs   = array(
            '.css' => OptimizeCss::getRelPathCssCacheDir(),
            '.js'  => OptimizeJs::getRelPathJsCacheDir()
        );

        foreach ($dirs as $ext => $dir) {
            $inlineDir = WP_CONTENT_DIR . $dir . self::$optimizedSingleFilesDir . '/inline';
            foreach (self::cacheDirectoryEntries($inlineDir, false) as $path) {
                if (strrchr(basename($path), '.') !== $ext || ! is_file($path)) {
                    continue;
                }

                $mtime = @filemtime($path);
                if ($mtime !== false && $mtime < $cutoff) {
                    @unlink($path);
                }
            }
        }
	}

	/**
	 * @return void
	 */
	public static function clearAllCacheOldLegacyDirs()
	{
        foreach (array(OptimizeCss::getRelPathCssCacheDir(), OptimizeJs::getRelPathJsCacheDir()) as $dir) {
            foreach (array('min', 'one') as $legacy) {
                Misc::removeEmptyDirectory(WP_CONTENT_DIR . $dir . $legacy);
            }
        }
	}

	/**
	 * Legacy: Alias for clearCache() - some developers might have implemented the old clearAllCache()
	 *
	 * @param bool $redirectAfter
	 */
	public static function clearAllCache($redirectAfter = false)
	{
		self::clearCache($redirectAfter);
	}

	/**
	 * This is usually done when the plugin is deactivated
	 * e.g. if you use Autoptimize, and it remains active, you will likely want to have its caching cleared with traces from Asset CleanUp
	 */
	public static function clearOtherPluginsCache()
	{
		self::clearAutoptimizeCache();
		self::clearCacheEnablerCache();
	}

	/**
	 * @return void
	 */
	public static function clearAutoptimizeCache()
	{
		if ( assetCleanUpClearAutoptimizeCache() &&
             class_exists('\autoptimizeCache') &&
             method_exists('\autoptimizeCache', 'clearall') &&
             wpacuIsPluginActive('autoptimize/autoptimize.php') ) {
			\autoptimizeCache::clearall();
		}
	}

	/**
	 * @param string $triggeredFrom (e.g. ajax_call)
	 *
	 * @return void
	 */
	public static function clearCacheEnablerCache($triggeredFrom = '')
	{
		$isCacheEnablerActive = wpacuIsPluginActive('cache-enabler/cache-enabler.php');

		// [IF AJAX CALL]
		if ($triggeredFrom === 'ajax_call') {
			if ($isCacheEnablerActive) {
				echo '"Cache Enabler" plugin is active.<br />';
			} else {
				echo '"Cache Enabler" plugin is NOT active.<br />';
				exit();
			}

			if (assetCleanUpClearCacheEnablerCache()) {
				echo '"Cache Enabler" plugin is set to have its cache cleared.<br />';
			} else {
				echo '"Cache Enabler" plugin is set to not have its caching cleared via "WPACU_DO_NOT_ALSO_CLEAR_CACHE_ENABLER_CACHE" constant';
				exit();
			}
		}
		// [/IF AJAX CALL]

		if ($isCacheEnablerActive && assetCleanUpClearCacheEnablerCache()) {
			do_action('cache_enabler_clear_complete_cache');
		}

		// [IF AJAX CALL]
		if ($triggeredFrom === 'ajax_call') {
			if (did_action('cache_enabler_clear_complete_cache')) {
				echo '"Cache Enabler" plugin had its "cache_enabler_clear_complete_cache" action triggered.<br />';
			}

			exit();
		}
		// [/IF AJAX CALL]
	}

	/**
	 * @param bool $includeHtmlTags
	 * @param bool $directoryTotalsOnly Collect size and count per directory instead of individual sizes.
	 *
	 * @return array
     * @noinspection NestedAssignmentsUsageInspection
     */
	public static function getStorageStats($includeHtmlTags = true, $directoryTotalsOnly = false)
	{
		$assetCleanUpCacheDir = WP_CONTENT_DIR . self::getRelPathPluginCacheDir();

		if (is_dir($assetCleanUpCacheDir)) {
			$dirItems = new \RecursiveDirectoryIterator($assetCleanUpCacheDir, \RecursiveDirectoryIterator::SKIP_DOTS);
			$fileDirs = $fileDirsWithCssJs = array();
            $fileCounts = array();

			// All files
			$totalFiles = 0;
			$totalSize = 0;

			// Just .css & .js
			$totalSizeAssets = 0;
			$totalFilesAssets = 0;

			foreach (new \RecursiveIteratorIterator($dirItems, \RecursiveIteratorIterator::SELF_FIRST, \RecursiveIteratorIterator::CATCH_GET_CHILD) as $item) {
				$fileExt = strrchr($item->getFilename(), '.');

				if ($item->isFile()) {
					$fileSize = $item->getSize();

					$fileDir = $item->getPath();
                    if ($directoryTotalsOnly) {
                        $fileDirs[$fileDir] = isset($fileDirs[$fileDir]) ? $fileDirs[$fileDir] + $fileSize : $fileSize;
                        $fileCounts[$fileDir] = isset($fileCounts[$fileDir]) ? $fileCounts[$fileDir] + 1 : 1;
                    } else {
                        $fileDirs[$fileDir][] = $fileSize;
                    }

					$totalSize += $fileSize;
					$totalFiles ++;

					if (in_array($fileExt, array('.css', '.js'))) {
						$fileDirsWithCssJs[$fileDir] = true;
						$totalSizeAssets += $fileSize;
						$totalFilesAssets ++;
					}
				}
			}

			ksort($fileDirs, SORT_ASC);

			return array(
				'total_size'         => MiscAdmin::formatBytes($totalSize, 2, '', $includeHtmlTags),
				'total_files'        => $totalFiles,

				'total_size_assets'  => MiscAdmin::formatBytes($totalSizeAssets, 2, '', $includeHtmlTags),
				'total_files_assets' => $totalFilesAssets,

				($directoryTotalsOnly ? 'dir_size_totals' : 'dirs_files_sizes') => $fileDirs,
				'dirs_css_js'        => array_keys($fileDirsWithCssJs)
			) + ($directoryTotalsOnly ? array('dir_file_counts' => $fileCounts) : array());
		}

		return array();
	}


    /**
     * List direct files in filesystem order, retaining at most one page of names.
     *
     * @param string $relative Directory relative to this site's configured cache root.
     * @param int $page One-based page number.
     *
     * @return array|false
     */
    public static function getStorageDirectoryPage($relative, $page)
    {
        if ( ! is_string($relative) || strpos($relative, "\0") !== false || strpos($relative, '\\') !== false ) {
            return false;
        }

        $root = realpath(WP_CONTENT_DIR . self::getRelPathPluginCacheDir());

        if ($root === false) {
            return false;
        }

        $directory = $root;

        if ($relative !== '') {
            foreach (explode('/', $relative) as $component) {
                if ($component === '' || $component === '.' || $component === '..') {
                    return false;
                }

                $directory .= DIRECTORY_SEPARATOR . $component;
            }
        }

        // Resolve every component before opening it, including any symlink or junction.
        if (realpath($directory) !== $directory || ! is_dir($directory)) {
            return false;
        }

        $handle = @opendir($directory);

        if ($handle === false) {
            return false;
        }

        $pageSize = 50;
        $page     = max(1, (int)$page);
        $total    = 0;
        $lastPage = 1;
        $files    = array();

        try {
            while (($name = readdir($handle)) !== false) {
                if ($name === '.' || $name === '..' || ! is_file($directory . DIRECTORY_SEPARATOR . $name)) {
                    continue;
                }

                $lastPage = 1 + (int)floor($total / $pageSize);

                // If files disappeared since the last click, return the last available page.
                if ($lastPage <= $page) {
                    if ($total % $pageSize === 0) {
                        $files = array();
                    }

                    $files[] = wp_check_invalid_utf8($name, true);
                }

                ++$total;
            }
        } finally {
            closedir($handle);
        }

        $page = min($page, $lastPage);

        return array(
            'files' => $files,
            'total' => $total,
            'page'  => $page,
            'start' => $total ? ($page - 1) * $pageSize + 1 : 0,
            'end'   => min($page * $pageSize, $total)
        );
    }

	/**
	 * Prevent clear cache function in the following situations
	 *
	 * @return bool
	 */
	public static function doNotClearCache()
	{
		// WooCommerce GET or AJAX call
		if (isset($_GET['wc-ajax']) && $_GET['wc-ajax']) {
			return true;
		}

		if (wpacuIsDefinedConstant('WC_DOING_AJAX')) {
			return true;
		}

		return false;
	}

	/**
	 * @param $fileName
	 *
	 * @return array|string|string[]
	 */
	public static function filterStorageFileName($fileName)
	{
		$filterString = '';

		if (is_404()) {
			$filterString = '-404-not-found';
		} elseif (is_date()) {
			$filterString = '-date';
		} elseif (MainFront::isHomePage()) {
			$filterString = '-homepage';
		}

		$current_user = wp_get_current_user();

		if (isset($current_user->ID) && $current_user->ID > 0) {
			$fileName = str_replace(
				'{maybe-extra-info}',
				$filterString.'-logged-in',
				$fileName
			);
		} else {
			// Just clear {maybe-extra-info}
			$fileName = str_replace('{maybe-extra-info}', $filterString, $fileName);
		}

		return $fileName;
	}

	/**
	 * @param string $anyCdnUrl
	 *
	 * @return array|string|string[]
	 */
	public static function filterWpContentUrl($anyCdnUrl = '')
	{
        $wpContentUrl    = content_url();

        $parseContentUrl = parse_url($wpContentUrl);
        $parseBaseUrl    = parse_url(site_url());

        $contentUrlHost = is_array($parseContentUrl) && isset($parseContentUrl['host']) ? $parseContentUrl['host'] : '';
        $baseUrlHost    = is_array($parseBaseUrl) && isset($parseBaseUrl['host']) ? $parseBaseUrl['host'] : '';
        $contentUrlPath = is_array($parseContentUrl) && isset($parseContentUrl['path']) ? $parseContentUrl['path'] : '';

        if ( $contentUrlHost && $baseUrlHost &&
             ($contentUrlHost !== $baseUrlHost) &&
             (isset($_SERVER['HTTP_HOST']) && $_SERVER['HTTP_HOST'] !== $contentUrlHost) &&
             ($contentUrlPath !== '' && is_dir(rtrim(ABSPATH, '/') . $contentUrlPath)) ) {
            $wpContentUrl = str_replace($contentUrlHost, $baseUrlHost, $wpContentUrl);
        }

		// Is the page loaded via SSL, but the site url from the database starts with 'http://'
		// Then use '//' in front of CSS/JS generated via Asset CleanUp
		if (Misc::isHttpsSecure() && strpos($wpContentUrl, 'http://') !== false) {
			$wpContentUrl = str_replace('http://', '//', $wpContentUrl);
		}

		if ($anyCdnUrl) {
			$wpContentUrl = str_replace(site_url(), self::cdnToUrlFormat($anyCdnUrl, 'raw'), $wpContentUrl);
		}

		return $wpContentUrl;
	}

	/**
	 * @param $assetContent
	 * @param $forAssetType
	 *
	 * @return string|string[]
	 */
	public static function stripSourceMap($assetContent, $forAssetType)
	{
		if ($forAssetType === 'css') {
			$sourceMappingURLStr = '/*# sourceMappingURL=';
			$sourceMappingURLStrReplaceStart = '/*';
		} else {
			$sourceMappingURLStr = '//# sourceMappingURL=';
			$sourceMappingURLStrReplaceStart = '//';
		}

		$assetContent = trim($assetContent);

		if (strpos($assetContent, "\n") !== false) {
			$allContentLines = explode("\n", $assetContent);
			$lastContentLine = end($allContentLines);

			if (strpos($lastContentLine, $sourceMappingURLStr) !== false) {
				return str_replace( $sourceMappingURLStr, $sourceMappingURLStrReplaceStart.'# Current File Updated by '.WPACU_PLUGIN_TITLE.' - Original Source Map: ', $assetContent );
			}
		}

		return $assetContent;
	}

	/**
	 * @param $for ("css" or "js")
	 *
	 * @return bool
	 */
	public static function appendInlineCodeToCombineAssetType($for)
	{
		$settingsIndex = '_combine_loaded_'.$for.'_append_handle_extra';
		return Misc::isWpVersionAtLeast('5.5') &&
		        isset(Main::instance()->settings[$settingsIndex]) &&
	            Main::instance()->settings[$settingsIndex];
	}

	/**
	 * URLs with query strings are not loading Optimised Assets (e.g. combine CSS files into one file)
	 * However, there are exceptions such as the ones below (preview, debugging purposes)
	 *
	 * @return bool
	 */
	public static function loadOptimizedAssetsIfQueryStrings()
	{
		$isPreview = (isset($_GET['preview_id'], $_GET['preview_nonce'], $_GET['preview'])
		              || isset($_GET['preview'])); // show the CSS/JS as combined IF the option is enabled despite the query string (for debugging purposes)

		if ($isPreview) {
			return true;
		}

		$ignoreQueryStrings = array(
			'wpacu_no_css_minify',
			'wpacu_no_js_minify',
			'wpacu_no_css_combine',
			'wpacu_no_js_combine',
			'wpacu_debug',
			'wpacu_preload',
			'wpacu_skip_test_mode',

            // Local-font legacy preload checker: preserve the same optimized
            // CSS/JS output that a normal visit would receive.
            'wpacu_local_font_preload_scan',
            'wpacu_local_font_preload_scan_view',
            'wpacu_font_scan_cb',
            'wpacu_font_scan_task',
            'wpacu_no_frontend_show',
		);

		$queryStringsToIgnoreFromTheURIForOptimizingAssets = array(
			'_ga',
			'_ke',
			'adgroupid',
			'adid',
			'age-verified',
			'ao_noptimize',
			'campaignid',
			'ck_subscriber_id', // ConvertKit's query parameter
			'cn-reloaded',
			'dclid',
			'dm_i', // dotdigital
			'dm_t', // dotdigital
			'ef_id',
			'epik', // Pinterest
			'fb_action_ids',
			'fb_action_types',
			'fb_source',
			'fbclick',
			'fbclid',
			'gclid',
			'gclsrc',
			'mc_cid',
			'mc_eid',
			'mkt_tok',      // Marketo (tracking users)
			'msclkid',      // Microsoft Click ID
			'mtm_campaign',
			'mtm_cid',
			'mtm_content',
			'mtm_keyword',
			'mtm_medium',
			'mtm_source',
			'pk_campaign',  // Piwik PRO URL builder
			'pk_cid',       // Piwik PRO URL builder
			'pk_content',   // Piwik PRO URL builder
			'pk_keyword',   // Piwik PRO URL builder
			'pk_medium',    // Piwik PRO URL builder
			'pk_source',    // Piwik PRO URL builder
			'ref',
			'SSAID',
			'sscid',
			'usqp',
			'utm_campaign',
			'utm_content',
			'utm_expid',
			'utm_expid',
			'utm_medium',
			'utm_referrer',
			'utm_source',
			'utm_term',
		);

		$isQueryString = false;

		foreach (array_merge($ignoreQueryStrings, $queryStringsToIgnoreFromTheURIForOptimizingAssets) as $ignoreQueryString) {
			if (isset($_GET[$ignoreQueryString])) {
				$isQueryString = true;
				break;
			}
		}

		return $isQueryString;
	}

	/**
	 * Possible values returned: 'db', 'disk'
	 *
	 * @return mixed|string
	 */
	public static function fetchCachedFilesFrom()
	{
		if (Main::instance()->settings['fetch_cached_files_details_from'] === 'db_disk') {
			if ( ! isset( $GLOBALS['wpacu_from_location_inc'] ) ) {
				$GLOBALS['wpacu_from_location_inc'] = 1;
			}
			$fromLocation = ( $GLOBALS['wpacu_from_location_inc'] % 2 ) ? 'db' : 'disk';
		} else {
			$fromLocation = Main::instance()->settings['fetch_cached_files_details_from'];
		}

		return $fromLocation;
	}

    /**
     * @param string $transient
     *
     * @return string Empty for ordinary WordPress transients and disk-only storage.
     */
    private static function getExternalMinifyCacheGroup($transient)
    {
        if ( ! wp_using_ext_object_cache() || Main::instance()->settings['fetch_cached_files_details_from'] === 'disk' ) {
            return '';
        }

        if (strpos($transient, 'wpacu_css_optimize_') !== 0 && strpos($transient, 'wpacu_js_optimize_') !== 0) {
            return '';
        }

        $blogId = get_current_blog_id();
        if ( ! isset(self::$minifyCacheGroups[$blogId]) ) {
            $generation = wp_cache_get(self::MINIFY_CACHE_GENERATION, 'transient');

            if ( ! $generation ) {
                $generation = wp_generate_uuid4();
                if ( ! wp_cache_add(self::MINIFY_CACHE_GENERATION, $generation, 'transient') ) {
                    // Another request may have initialized the generation during our cache miss.
                    $generation = wp_cache_get(self::MINIFY_CACHE_GENERATION, 'transient', true) ?: $generation;
                }
            }

            self::$minifyCacheGroups[$blogId] = self::minifyCacheGroupName($generation);
        }

        return self::$minifyCacheGroups[$blogId];
    }

    /**
     * Some backends flush a group across the network. Include the site in the group name.
     *
     * @param string $generation
     *
     * @return string
     */
    private static function minifyCacheGroupName($generation)
    {
        return self::MINIFY_CACHE_GENERATION . '_' . get_current_blog_id() . '_' . md5($generation);
    }

    /**
     * Invalidate this site's optimized file records, including on backends without group flushing.
     *
     * @return void
     */
    public static function clearExternalMinifyCache()
    {
        if ( ! wp_using_ext_object_cache() ) {
            return;
        }

        $generation = wp_cache_get(self::MINIFY_CACHE_GENERATION, 'transient', true);
        wp_cache_delete(self::MINIFY_CACHE_GENERATION, 'transient');
        unset(self::$minifyCacheGroups[get_current_blog_id()]);

        if ($generation && function_exists('wp_cache_supports') && wp_cache_supports('flush_group')) {
            wp_cache_flush_group(self::minifyCacheGroupName($generation));
        }
    }

    /**
     * Read cached asset details from the configured storage.
     *
     * @param string $transient
     * @param bool $skipCache Pin the generation for a fresh optimization without reading cached data.
     *
     * @return array
     */
    public static function getTransient($transient, $skipCache = false)
    {
        $cacheGroup = self::getExternalMinifyCacheGroup($transient);
        if ($skipCache) {
            return array();
        }

		$fromLocation = self::fetchCachedFilesFrom();

		// Stored in the "Disk": Local record
		if ($fromLocation === 'disk') {
            $assetsFile = self::storageFilePath($transient . '.txt', 'item');

            if ($assetsFile !== false && is_file($assetsFile)) {
				$contents = trim( FileSystem::fileGetContents( $assetsFile ) );

                if ($contents === 'no_alter') {
                    return array('no_alter');
                }

				if ( ! $contents || strpos( $contents, "\n" ) === false ) {
					// The file is empty, or the contents could not be retrieved
					// If a PHP reading error was triggered, it should be logged in the "error_log" file
					return array();
				}

                $savedValuesArray = explode( "\n", $contents );

                if ( isset( $savedValuesArray[0], $savedValuesArray[1], $savedValuesArray[2] ) ) {
                    return array(
                        'source_uri'   => $savedValuesArray[0],
                        'optimize_uri' => $savedValuesArray[1],
                        'ver'          => (int)$savedValuesArray[2]
                    );
                }
			}

			return array();
		}

        if ($cacheGroup) {
            $value = wp_cache_get($transient, $cacheGroup);
            if ($value === false) {
                // Older releases stored this key indefinitely in the shared transient group.
                wp_cache_delete($transient, 'transient');
            }
        } else {
            $value = get_transient($transient);
        }

        $dbTransientValue = trim((string)$value);

		if ($dbTransientValue === 'no_alter') {
			return array('no_alter');
		}

        if (strpos($dbTransientValue, "\n") !== false) {
	        $savedValuesArray = explode( "\n", $dbTransientValue );

	        if ( isset( $savedValuesArray[0], $savedValuesArray[1], $savedValuesArray[2] ) ) {
		        return array(
			        'source_uri'   => $savedValuesArray[0],
			        'optimize_uri' => $savedValuesArray[1],
			        'ver'          => (int)$savedValuesArray[2]
		        );
	        }
        }

        return array(); // nothing fetched so far? return an empty array
	}

	/**
	 * @param $transient
	 * @param $value
	 * @param int $expiration
	 *
	 * @return void
	 */
	public static function setTransient($transient, $value, $expiration = 0)
	{
		$fetchFrom = Main::instance()->settings['fetch_cached_files_details_from'];

		if (in_array($fetchFrom, array('db', 'db_disk'))) {
            $cacheGroup = self::getExternalMinifyCacheGroup($transient);
            if ($cacheGroup) {
                // Late writes to a retired generation and entries on backends without group flushing expire.
                wp_cache_set($transient, $value, $cacheGroup, $expiration ?: MONTH_IN_SECONDS);
            } else {
                set_transient($transient, $value, $expiration);
            }
		}

		if (in_array($fetchFrom, array('disk', 'db_disk'))) {
			// File record
			self::setAssetCachedData(
				$transient . '.txt',
				OptimizeCss::getRelPathCssCacheDir(),
				$value,
				'item'
			);
		}

		}

	/**
	 * @param $transientName
	 *
	 * @return void
	 */
	public static function deleteTransient($transientName)
	{
		$fetchFrom = Main::instance()->settings['fetch_cached_files_details_from'];

		if (in_array($fetchFrom, array('db', 'db_disk'))) {
            $cacheGroup = self::getExternalMinifyCacheGroup($transientName);
            if ($cacheGroup) {
                wp_cache_delete($transientName, $cacheGroup);
            }

            delete_transient($transientName);
		}

		if (in_array($fetchFrom, array('disk', 'db_disk'))) {
			// File record (in case there is any)
			self::clearAssetCachedData( $transientName . '.txt' );
		}
	}

	/**
	 * @return array
	 */
	public static function getAnyCdnUrls()
	{
		if (! Main::instance()->settings['cdn_rewrite_enable']) {
			return array();
		}

		$cdnUrls = array();

		$cdnCssUrl = trim(Main::instance()->settings['cdn_rewrite_url_css']) ?: '';
		$cdnJsUrl  = trim(Main::instance()->settings['cdn_rewrite_url_js'])  ?: '';

		if ($cdnCssUrl) {
			$cdnUrls['css'] = $cdnCssUrl;
		}

		if ($cdnJsUrl) {
			$cdnUrls['js'] = $cdnJsUrl;
		}

		return $cdnUrls;
	}

	/**
	 * @param $cdnUrl
	 * @param $getType
	 *
	 * @return string
	 */
	public static function cdnToUrlFormat($cdnUrl, $getType)
	{
		if (! $cdnUrl) {
			return site_url();
		}

		$cdnUrlFinal = $cdnUrl;

		// CNAME (not URL) was added
		if (strpos($cdnUrl, '//') === false) {
			$cdnUrlFinal = '//'.$cdnUrl;
		}

		// The URL will start with //
		if ($getType === 'rel') {
			$cdnUrlFinal = trim(str_ireplace(array('http://', 'https://'), '//', $cdnUrl));
		}

		return rtrim($cdnUrlFinal, '/'); // no trailing slash after the CDN URL
	}

	/**
	 * This is related to the cached CSS/JS combined files from _storage directory located within getRelPathPluginCacheDir() caching directory
	 *
	 * @param int $postId
	 * @param bool $checkTiming | if set to "true" it will check if the caching timing expires and if it did, then delete the file
	 */
	public static function clearItemStorageForPost($postId, $checkTiming = false)
	{
        $postId = absint($postId);

        if ( ! $postId ) {
            return;
        }

		$postPermalink = get_permalink($postId);

        if ( ! $postPermalink ) {
            return;
        }

        $path = wp_parse_url($postPermalink, PHP_URL_PATH);
        $dirToFilename = self::storageDirectory(self::pageStorageParts($path === null ? '/' : $path));

        if ($dirToFilename !== false) {
            $clearOlderThanInSeconds = self::$cachedAssetFileExpiresIn;

            if ( ! isset(Main::instance()->settings['clear_cached_files_after']) ) {
                $wpacuSettingsClass = new Settings();
                Main::instance()->settings = $wpacuSettingsClass->getAll();
            }

            $clearFilesOlderThanXDays = Main::instance()->settings['clear_cached_files_after'];

            if ($clearFilesOlderThanXDays > 0) {
                $clearOlderThanInSeconds += (86400 * $clearFilesOlderThanXDays);
            }

			$filesInDir = scandir($dirToFilename);

			if ( ! empty($filesInDir) ) {
				foreach ($filesInDir as $wpacuFile) {
					if ( $wpacuFile === '.' || $wpacuFile === '..' ) {
						continue;
					}

					$pathToFile = $dirToFilename . DIRECTORY_SEPARATOR . $wpacuFile;

					if (strrchr($wpacuFile, '.') === '.json' && ! is_link($pathToFile) && is_file($pathToFile)) {
						if ($checkTiming) {
							$isExpired = ( strtotime( '-' . $clearOlderThanInSeconds . ' seconds' ) > filemtime($pathToFile) );

							if (! $isExpired) {
								// Not expired yet, do not remove it by skipping this loop
								continue;
							}
						}

						@unlink($pathToFile);
					}
				}

				Misc::rmDir($dirToFilename);
			}
		}
	}

    /**
     * Yield children before their directory so empty folders can be removed immediately.
     * Each recursion level holds one directory handle, regardless of the number of files.
     *
     * @param string $dir
     * @param bool $recursive
     * @param bool $skipHidden Match the storage sweep's original glob('*') behavior.
     *
     * @return \Generator
     */
    private static function cacheDirectoryEntries($dir, $recursive = true, $skipHidden = false)
    {
        $handle = is_link($dir) || ! is_dir($dir) ? false : @opendir($dir);

        if ($handle === false) {
            return;
        }

        try {
            while (($name = readdir($handle)) !== false) {
                if ($name === '.' || $name === '..' || ($skipHidden && $name[0] === '.')) {
                    continue;
                }

                $path = $dir . '/' . $name;
                if (is_link($path)) {
                    continue;
                }

                if ($recursive && is_dir($path)) {
                    foreach (self::cacheDirectoryEntries($path, true, $skipHidden) as $child) {
                        yield $child;
                    }
                }
                yield $path;
            }
        } finally {
            closedir($handle);
        }
    }

    /**
     * Remove storage metadata while preserving assets and hidden entries.
     *
     * @param string $targetDir
     *
     * @return void
     */
    public static function rmNonEmptyItemsStorageDir($targetDir)
    {
        foreach (self::cacheDirectoryEntries($targetDir, true, true) as $path) {
            if (is_dir($path)) {
                if (defined('WPACU_SITE_URL_HOST') && strpos($path, WPACU_SITE_URL_HOST) !== false) {
                    Misc::removeEmptyDirectory($path);
                }
            } elseif (in_array(strrchr(basename($path), '.'), array('.txt', '.json'), true) && is_file($path)) {
                @unlink($path);
            }
        }

        if (defined('WPACU_SITE_URL_HOST') && strpos($targetDir, WPACU_SITE_URL_HOST) !== false) {
            Misc::removeEmptyDirectory($targetDir);
        }
    }

	/**
	 * @param $assetContentSha1
	 * @param $assetType
	 *
	 * @return bool
	 */
	public static function originalContentIsAlreadyMarkedAsMinified($assetContentSha1, $assetType)
	{
		$optionToCheck = WPACU_PLUGIN_ID . '_global_data';
		$globalKey = 'already_minified'; // HEAD or BODY

		$existingListEmpty = array('styles' => array($globalKey => array()), 'scripts' => array($globalKey => array()));
		$existingListJson = get_option($optionToCheck);

		$existingListData = Main::instance()->existingList($existingListJson, $existingListEmpty);
		$existingList = $existingListData['list'];

		return isset( $existingList[ $assetType ]['already_minified'] ) && in_array( $assetContentSha1, $existingList[ $assetType ]['already_minified'] );
	}

	/**
	 * @param $assetContentSha1
	 * @param $assetType
	 */
	public static function originalContentMarkAsAlreadyMinified($assetContentSha1, $assetType)
	{
		$optionToUpdate = WPACU_PLUGIN_ID . '_global_data';
		$globalKey = 'already_minified'; // HEAD or BODY

		$existingListEmpty = array('styles' => array($globalKey => array()), 'scripts' => array($globalKey => array()));
		$existingListJson = get_option($optionToUpdate);

		$existingListData = Main::instance()->existingList($existingListJson, $existingListEmpty);
		$existingList = $existingListData['list'];

		// Limit it to 100 maximum entries
		$totalEntries = isset($existingList[$assetType]['already_minified']) ? count($existingList[$assetType]['already_minified']) : 0;

		if ($totalEntries === 100) {
			return; // stop here
		}

		if ($totalEntries < 1) { // declare the array if no entries are there
			$existingList[$assetType]['already_minified'] = array();
		} else if ($totalEntries < 100) { // append to the array
			$existingList[$assetType]['already_minified'][] = $assetContentSha1;
		} else if ($totalEntries > 100) { // already passed the number, trim the list
			$existingList[$assetType]['already_minified'] = array_slice($existingList[$assetType]['already_minified'], 0, 100);
		}

		update_option($optionToUpdate, wp_json_encode(MiscArray::filterList($existingList)));
	}

	// [START] For debugging purposes
	/**
	 * @return array
	 */
	public static function getAlreadyMarkedAsMinified()
	{
		$alreadyMinified = array();

		$optionToUpdate = WPACU_PLUGIN_ID . '_global_data';
		$globalKey = 'already_minified';

		$existingListEmpty = array('styles' => array($globalKey => array()), 'scripts' => array($globalKey => array()));
		$existingListJson = get_option($optionToUpdate);

		$existingListData = Main::instance()->existingList($existingListJson, $existingListEmpty);
		$existingList = $existingListData['list'];

		if (isset($existingList['styles']['already_minified'])) {
			$alreadyMinified['styles'] = $existingList['styles']['already_minified'];
		}

		if (isset($existingList['scripts']['already_minified'])) {
			$alreadyMinified['scripts'] = $existingList['scripts']['already_minified'];
		}

		return $alreadyMinified;
	}

	/**
	 *
	 */
	public static function removeAlreadyMarkedAsMinified()
	{
		$optionToUpdate = WPACU_PLUGIN_ID . '_global_data';
		$globalKey = 'already_minified';

		$existingListEmpty = array('styles' => array($globalKey => array()), 'scripts' => array($globalKey => array()));
		$existingListJson = get_option($optionToUpdate);

		$existingListData = Main::instance()->existingList($existingListJson, $existingListEmpty);
		$existingList = $existingListData['list'];

		if (isset($existingList['styles']['already_minified'])) {
			unset($existingList['styles']['already_minified']);
		}

		if (isset($existingList['scripts']['already_minified'])) {
			unset($existingList['scripts']['already_minified']);
		}

		update_option($optionToUpdate, wp_json_encode(MiscArray::filterList($existingList)));
	}

	/**
	 *
	 */
	public static function limitAlreadyMarkedAsMinified()
	{
		$optionToUpdate = WPACU_PLUGIN_ID . '_global_data';
		$globalKey = 'already_minified';

		$existingListEmpty = array('styles' => array($globalKey => array()), 'scripts' => array($globalKey => array()));
		$existingListJson = get_option($optionToUpdate);

		$existingListData = Main::instance()->existingList($existingListJson, $existingListEmpty);
		$existingList = $existingListData['list'];

		$maxEntries = 100;

		// Limit it to $maxEntries maximum entries
		foreach (array('styles', 'scripts') as $assetType) {
			$totalEntries = isset( $existingList[ $assetType ]['already_minified'] ) ? count( $existingList[ $assetType ]['already_minified'] ) : 0;
			if ($totalEntries > $maxEntries) {
				$existingList[ $assetType ]['already_minified'] = array_slice( $existingList[ $assetType ]['already_minified'], 0, $maxEntries );
			}
		}

		update_option($optionToUpdate, wp_json_encode(MiscArray::filterList($existingList)));
	}
	// [END] For debugging purposes

	}
