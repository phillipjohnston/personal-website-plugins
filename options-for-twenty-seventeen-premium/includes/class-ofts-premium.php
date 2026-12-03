<?php
/*
 * Version: 1.2.10
 */

if (!defined('ABSPATH')) {
    exit('This isn\'t the page you\'re looking for. Move along, move along.');
}

if (!class_exists('oftsPremium')) {

    class oftsPremium {

        public static $plugin_name = 'Options for Twenty Seventeen';
        public static $plugin_text_domain = 'options-for-twenty-seventeen';
        public static $free_plugin_name = 'Options for Twenty Seventeen';
        public static $premium_plugin_name = 'Options for Twenty Seventeen Premium';
        public static $plugin_prefix = 'ofts';
        public static $plugin_slug = 'options-for-twenty-seventeen-premium';
        public static $minimum_required_free_version = '1.0';
        public static $parent_plugin_text_domain = 'options-for-twenty-seventeen';

        public static function plugin_version() {

            return options_for_twenty_seventeen_premium_class::VERSION;

        }

        private static $timeout = 30;

        public static function plugin_common_class() {

            return str_replace('Premium', 'Common', get_called_class());

        }

        public static function plugin_row_meta($plugin_meta, $plugin_file, $plugin_data, $status) {

            $plugin_to_check = self::plugin_to_check();

            if (
                !self::is_ip_or_local() &&
                $plugin_file === $plugin_to_check['plugin'] &&
                !get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_purchased') &&
                get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_trial_date') &&
                time() < strtotime('+1 week', get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_trial_date'))
            ) {

                $expiring_in = ceil(abs((strtotime('+1 week', get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_trial_date'))) - time())/60/60/24);
                $expiring_color = ceil(abs((strtotime('+1 week', get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_trial_date'))) - time()) * 200 / 604800);
                /* translators: number of days until the trial expires */
                $plugin_meta[] = '<span id="' . call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_row_meta" style="font-weight: bold; color: #' . str_pad(dechex(200 - $expiring_color), 2, '0', STR_PAD_LEFT) . str_pad(dechex($expiring_color), 2, '0', STR_PAD_LEFT) . '00">' . sprintf(_n('Trial expires in %s day!', 'Trial expires in %s days!', $expiring_in, 'options-for-twenty-seventeen'), $expiring_in) . '</span>';

            } elseif (
                !self::is_ip_or_local() &&
                $plugin_file === $plugin_to_check['plugin'] &&
                !get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_purchased') &&
                get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_trial_date') &&
                time() > strtotime('+1 week', get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_trial_date'))
            ) {

                $plugin_meta[] = '<span id="' . call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_row_meta" style="font-weight: bold; color: red;">' . __('Trial expired!', 'options-for-twenty-seventeen') . '</span>';

            } elseif (
                self::is_ip_or_local() &&
                $plugin_file === $plugin_to_check['plugin'] &&
                !get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_purchased') &&
                get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_trial_date')
            ) {

                $plugin_meta[] = '<span id="' . call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_row_meta" style="color: brown;">' . __('Dev Mode', 'options-for-twenty-seventeen') . '</span>';

            }

            return $plugin_meta;

        }

        public static function check_plugin_update($update, $plugin_data, $plugin_file, $locales) {

            $plugin_to_check = self::plugin_to_check();

            if (
                $plugin_file === $plugin_to_check['plugin'] &&
                isset($_SERVER['HTTP_HOST'])
            ) {

                $plugin_version = false;

                $url = add_query_arg(
                    array(
                        'action' => 'plugin_version',
                        'plugin' => $plugin_to_check['slug'],
                        'version' => self::plugin_version(),
                        'purchased' => get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_purchased'),
                        'trial_date' => get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_trial_date'),
                        'url' => ((isset($_SERVER['HTTPS']) ? 'https' : 'http') . '://' . filter_var(wp_unslash($_SERVER['HTTP_HOST']), FILTER_SANITIZE_URL))
                    ),
                    'https://webd.uk/wp-admin/admin-ajax.php'
                );

                $response = wp_remote_request($url, array('timeout' => self::$timeout));

                if (
                    !is_wp_error($response) &&
                    isset($response['response']['code']) &&
                    $response['response']['code'] === 200 &&
                    isset($response['body'])
                ) {

                    $plugin_version = json_decode($response['body']);

                    if (
                        is_object($plugin_version) &&
                        isset($plugin_version->new_version) &&
                        preg_replace("/[^0-9.]/", '', $plugin_version->new_version) &&
                        isset($plugin_version->tested) &&
                        preg_replace("/[^0-9.]/", '', $plugin_version->tested) &&
                        isset($plugin_version->changelog) &&
                        sanitize_text_field($plugin_version->changelog)
                    ) {

                        $plugin_version->new_version = preg_replace("/[^0-9.]/", '', $plugin_version->new_version);
                        $plugin_version->tested = preg_replace("/[^0-9.]/", '', $plugin_version->tested);
                        $plugin_version->changelog = sanitize_textarea_field($plugin_version->changelog);

                        $plugin_update = new stdClass();
                        $plugin_update->id = $plugin_data['UpdateURI'];
                        $plugin_update->slug = $plugin_to_check['slug'];
                        $plugin_update->version = $plugin_version->new_version;
                        $plugin_update->new_version = $plugin_version->new_version;
                        $plugin_update->url = call_user_func(self::plugin_common_class() . '::upgrade_link');
                        $plugin_update->package = 'https://webd.uk/downloads/' . $plugin_to_check['slug'] . '.' . $plugin_version->new_version . '.zip';
                        $plugin_update->tested = $plugin_version->tested;
                        $plugin_update->plugin = $plugin_to_check['plugin'];

                        if ($plugin_to_check['hosted']) {

                            $plugin_update->icons = array(
                                '2x' => 'https://ps.w.org/' . call_user_func(self::plugin_common_class() . '::plugin_text_domain') . '/assets/icon-256x256.jpg',
                                '1x' => 'https://ps.w.org/' . call_user_func(self::plugin_common_class() . '::plugin_text_domain') . '/assets/icon-128x128.jpg'
                            );

                        }

                        $plugin_update->upgrade_notice = sanitize_text_field($plugin_version->changelog);

                        return $plugin_update;

                    }

                }

            }

            return $update;

        }

        public static function get_plugin_information($result, $action, $args) {

            $plugin_to_check = self::plugin_to_check();

            if (
                $action === 'plugin_information' &&
                isset($args->slug) &&
                $args->slug === $plugin_to_check['slug'] &&
                isset($_SERVER['HTTP_HOST'])
            ) {

                $url = add_query_arg(
                    array(
                        'action' => 'plugin_information',
                        'plugin' => $plugin_to_check['slug'],
                        'version' => self::plugin_version(),
                        'purchased' => get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_purchased'),
                        'trial_date' => get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_trial_date'),
                        'url' => ((isset($_SERVER['HTTPS']) ? 'https' : 'http') . '://' . filter_var(wp_unslash($_SERVER['HTTP_HOST']), FILTER_SANITIZE_URL))
                    ),
                    'https://webd.uk/wp-admin/admin-ajax.php'
                );
                $response = wp_remote_request($url, array('timeout' => self::$timeout));

                if (
                    !is_wp_error($response) &&
                    isset($response['response']['code']) &&
                    $response['response']['code'] === 200 &&
                    isset($response['body'])
                ) {

                    $plugin_information = json_decode($response['body']);

                    if (
                        !self::is_ip_or_local() &&
                        isset($plugin_information->trial_date) &&
                        isset($plugin_information->purchased)
                    ) {

                        self::premium_check($plugin_information->trial_date, $plugin_information->purchased);

                    }

                    if (
                        is_object($plugin_information) &&
                        isset($plugin_information->version) &&
                        isset($plugin_information->tested) &&
                        isset($plugin_information->requires) &&
                        isset($plugin_information->sections->changelog)
                    ) {

                        $clean_information = new stdClass();
                        $clean_information->last_updated = sanitize_text_field($plugin_information->last_updated);
                        $clean_information->slug = $plugin_to_check['slug'];
                        $clean_information->version = preg_replace("/[^0-9.]/", '', $plugin_information->version);
                        $clean_information->author = '<a href=\"https://webd.uk\">webd.uk</a>';
                        $clean_information->homepage = call_user_func(self::plugin_common_class() . '::upgrade_link');
                        $clean_information->download_link = 'https://webd.uk/downloads/' . $plugin_to_check['slug'] . '.' . $clean_information->version . '.zip';
                        $clean_information->tested = preg_replace("/[^0-9.]/", '', $plugin_information->tested);
                        $clean_information->requires = preg_replace("/[^0-9.]/", '', $plugin_information->requires);
                        $clean_information->name = $plugin_to_check['name'];
                        $clean_information->sections = array(
                            'changelog' => wp_kses($plugin_information->sections->changelog, array(
                                'h4' => array(),
                                'ul' => array(),
                                'li' => array()
                            ))
                        );

                        return $clean_information;

                    }

                }

            }

            return $result;
        }

        public static function plugin_to_check() {

            $plugin_to_check = array(
                'name' => self::premium_plugin_name(),
                'slug' => self::$plugin_slug,
                'plugin' => self::$plugin_slug . '/' . self::$plugin_slug . '.php',
                'hosted' => true,
                'version' => self::plugin_version()
            );

            if (self::validate_plugin($plugin_to_check['plugin']) !== 0) {

                $plugin_to_check['name'] = call_user_func(self::plugin_common_class() . '::plugin_name');
                $plugin_to_check['slug'] = call_user_func(self::plugin_common_class() . '::plugin_text_domain');
                $plugin_to_check['plugin'] = call_user_func(self::plugin_common_class() . '::plugin_text_domain') . '/' . call_user_func(self::plugin_common_class() . '::plugin_text_domain') . '.php';
                $plugin_to_check['hosted'] = false;

            }

            return $plugin_to_check;

        }

        public static function start_trial() {

            if (
                !absint(get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_trial_date')) &&
                !get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_purchased')
            ) {

                update_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_trial_date', time());
                add_action('admin_notices', array(get_called_class(), 'trial_started_notice'));

            }

        }

        public static function trial_started_notice() {

            if (self::is_ip_or_local()) {

?>
<div class="notice notice-info">
<p><strong><?php
/* translators: name of the premium plugin */
echo esc_html(sprintf(__('%s Dev Mode Enabled', 'options-for-twenty-seventeen'), self::premium_plugin_name())); ?></strong><br />
<?php
/* translators: name of the premium plugin */
echo esc_html(sprintf(__('It looks like you are using a test server so development mode for %s has been enabled.', 'options-for-twenty-seventeen'), self::premium_plugin_name())); ?></p>
</div>
<?php

            } else {

?>
<div class="notice notice-info">
<p><strong><?php
/* translators: name of the premium plugin */
echo esc_html(sprintf(__('%s Trial Started', 'options-for-twenty-seventeen'), self::premium_plugin_name())); ?></strong><br />
<?php
/* translators: name of the premium plugin */
echo esc_html(sprintf(__('Your free 7 day trial of %s has started.', 'options-for-twenty-seventeen'), self::premium_plugin_name())); ?></p>
</div>
<?php

            }

        }

        public static function activate_purchase_js($plugin_file, $plugin_data, $status) {

            if (!get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_purchased')) {

?>
<script>
    jQuery(<?php echo wp_json_encode('#' . call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_activate_upgrade'); ?>).attr('onclick', 'return false;').attr('href', '#').one('click', function(event) {
        event.preventDefault();
        jQuery(this).after(<?php echo wp_json_encode(' <span id="' . call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_activate_purchase_loading_wrapper"><img src="' . site_url('wp-admin/images/loading.gif', 'relative') . '" style="float: none; width: 13px; height: 13px; padding: 0;" /> <span class="countdown" style="color: #000;">30</span></span>'); ?>);
        var timeleft = 29;
        var activateTimer = setInterval(function() {
            if (timeleft <= 0) {
                clearInterval(activateTimer);
            }
            jQuery(<?php echo wp_json_encode('#' . call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_activate_purchase_loading_wrapper span'); ?>).text(timeleft);
            timeleft -= 1;
        }, 1000);
        jQuery.ajax({
            url: ajaxurl,
            data: {
                action: <?php echo wp_json_encode(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_activate_purchase'); ?>,
                _ajax_nonce: <?php echo wp_json_encode(wp_create_nonce(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '-activate-purchase')); ?>
            },
            success: function(result){
                if (result.success) {
                    jQuery(<?php echo wp_json_encode('#' . call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_activate_upgrade'); ?>).removeAttr('href').text(<?php echo wp_json_encode(__('Purchase Confirmed', 'options-for-twenty-seventeen')); ?>).css('color', 'green').css('font-weight', 'bold');
                    if (jQuery(<?php echo wp_json_encode('#' . call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_row_meta'); ?>).length) {
                        jQuery(jQuery(<?php echo wp_json_encode('#' . call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_row_meta'); ?>).get(0).previousSibling).remove();
                    }
                    jQuery(<?php echo wp_json_encode('#' . call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_row_meta'); ?>).remove();
                } else {
                    if (result.data[0]) {
                        alert(result.data[0].message);
                    } else {
                        alert(<?php echo wp_json_encode(__('Something went wrong, sorry!', 'options-for-twenty-seventeen')); ?>);
                    }
                    jQuery(<?php echo wp_json_encode('#' . call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_activate_upgrade'); ?>).removeAttr('href').text(<?php echo wp_json_encode(__('Activation Failed', 'options-for-twenty-seventeen')); ?>).css('color', 'red');
                }
                jQuery(<?php echo wp_json_encode('#' . call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_activate_purchase_loading_wrapper'); ?>).remove();
            },
            error: function(){
                alert(<?php echo wp_json_encode(__('Activation failed. Please purchase an upgrade first. If you have already purchased an upgrade for this plugin, please contact us so we can investigate the issue.', 'options-for-twenty-seventeen')); ?>);
                jQuery(<?php echo wp_json_encode('#' . call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_activate_purchase_loading_wrapper'); ?>).remove();
                jQuery(<?php echo wp_json_encode('#' . call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_activate_upgrade'); ?>).removeAttr('href').text(<?php echo wp_json_encode(__('Activation Failed', 'options-for-twenty-seventeen')); ?>).css('color', 'red');
            }
        });
    });
</script>
<?php

            }

        }

        public static function activate_purchase() {

            check_ajax_referer(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '-activate-purchase');

            if (current_user_can('manage_options')) {

                if (self::is_ip_or_local()) {

                    update_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_purchased', true);
                    wp_send_json_success();

                } elseif (!isset($_SERVER['HTTP_HOST'])) {

                    wp_send_json_error(new WP_Error('failed', __('Server hostname unknown.', 'options-for-twenty-seventeen')));

                } else {

                    $plugin_to_check = self::plugin_to_check();
                    $url = add_query_arg(
                        array(
                            'action' => 'plugin_version',
                            'plugin' => $plugin_to_check['slug'],
                            'version' => self::plugin_version(),
                            'purchased' => get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_purchased'),
                            'trial_date' => get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_trial_date'),
                            'url' => ((isset($_SERVER['HTTPS']) ? 'https' : 'http') . '://' . filter_var(wp_unslash($_SERVER['HTTP_HOST']), FILTER_SANITIZE_URL))
                        ),
                        'https://webd.uk/wp-admin/admin-ajax.php'
                    );
                    $response = wp_remote_request($url, array('timeout' => self::$timeout));

                    if (
                        !is_wp_error($response) &&
                        isset($response['response']['code']) &&
                        $response['response']['code'] === 200 &&
                        isset($response['body'])
                    ) {

                        $plugin_version = json_decode($response['body']);

                        if (
                            isset($plugin_version->purchased) &&
                            $plugin_version->purchased
                        ) {

                            update_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_purchased', true);
                            wp_send_json_success();

                        } else {

                            delete_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_purchased');
                            wp_send_json_error(new WP_Error('failed', __('Activation failed. Please purchase an upgrade first. If you have already purchased an upgrade for this plugin, please contact us so we can investigate the issue.', 'options-for-twenty-seventeen')));

                        }

                    } else {

                        delete_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_purchased');
                        wp_send_json_error(new WP_Error('failed', __('The purchase activation has failed because your website cannot connect to webd.uk to confirm your purchase. Please contact your Service provider to ask them to unblock webd.uk and if they cannot help you please contact us so we can investigate further.', 'options-for-twenty-seventeen')));

                    }

                }

            } else {

                wp_send_json_error(new WP_Error('denied', __('Permission denied!', 'options-for-twenty-seventeen')));

            }

            wp_die();

        }

        public static function is_ip_or_local() {

            if (isset($_SERVER['HTTP_HOST'])) {

                $client_host = filter_var(wp_unslash($_SERVER['HTTP_HOST']), FILTER_SANITIZE_URL);

                if (strpos($client_host, ':')) {

                    $client_host = substr($client_host, 0, strpos($client_host, ':'));

                }

                if (
                    filter_var($client_host, FILTER_VALIDATE_IP) ||
                    !strpos($client_host, '.') ||
                    preg_match('#.local$#', $client_host) ||
                    preg_match('#^(dev|staging|test).#', $client_host)
                ) {

                    return true;

                } else {

                    return false;

                }

            }

            return false;

        }

        public static function request_permission() {

            if (
                (
                    get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_trial_date') &&
                    time() < (strtotime('+1 week', get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_trial_date')))
                ) ||
                get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_purchased') ||
                self::is_ip_or_local()
            ) {

                return true;

            } else {

                return false;

            }

        }

        private static function premium_plugin_name() {

            if (
                class_exists(self::plugin_common_class()) &&
                method_exists(self::plugin_common_class(), 'plugin_premium_name')
            ) {

                return call_user_func(self::plugin_common_class() . '::plugin_premium_name');

            }

            return self::$premium_plugin_name;

        }

        public static function upgrade_notice() {

            if (
                time() > (strtotime('+1 hour', filectime(__DIR__))) &&
                !get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_purchased') &&
                get_user_meta(get_current_user_id(), call_user_func(self::plugin_common_class() . '::plugin_prefix') . '-notice-dismissed', true) !== call_user_func(self::plugin_common_class() . '::plugin_version')
            ) {

                if (
                    !self::is_ip_or_local() &&
                    method_exists(self::plugin_common_class(), 'plugin_trial') &&
                    call_user_func(self::plugin_common_class() . '::plugin_trial') &&
                    get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_trial_date') &&
                    time() < (strtotime('+1 week', get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_trial_date'))) &&
                    time() > (strtotime('+5 days', get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_trial_date')))
                ) {

                    $expiring_in = ceil(abs((strtotime('+1 week', get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_trial_date'))) - time())/60/60/24);

?>

<div class="notice notice-warning is-dismissible <?php echo esc_attr(call_user_func(self::plugin_common_class() . '::plugin_prefix')); ?>-notice">

<p><strong><?php
echo esc_html(
    sprintf(
        /* translators: 1: plugin name, 2: number of days until the trial expires */
        _n(
            '%1$s plugin trial expires in less than %2$d day!',
            '%1$s plugin trial expires in less than %2$d days!',
            $expiring_in,
            'options-for-twenty-seventeen'
        ),
        self::premium_plugin_name(),
        $expiring_in
    )
); ?></strong><br />
<?php esc_html_e('Upgrade this plugin to retain access to premium features and help fund further development.', 'options-for-twenty-seventeen'); ?></p>

<p><a href="<?php echo esc_url(call_user_func(self::plugin_common_class() . '::upgrade_link')); ?>" title="<?php
/* translators: name of the plugin */
echo esc_attr(sprintf(__('Upgrade %s', 'options-for-twenty-seventeen'), self::premium_plugin_name())); ?>" class="button-primary"><?php
/* translators: name of the plugin */
echo esc_html(sprintf(__('Upgrade %s', 'options-for-twenty-seventeen'), self::premium_plugin_name())); ?></a></p>

</div>

<script type="text/javascript">
    jQuery(document).on('click', <?php echo wp_json_encode('.' . call_user_func(self::plugin_common_class() . '::plugin_prefix') . '-notice .notice-dismiss'); ?>, function() {
        jQuery.ajax({
            url: ajaxurl,
            data: {
                action: <?php echo wp_json_encode('dismiss_' . call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_notice_handler'); ?>,
                _ajax_nonce: <?php echo wp_json_encode(wp_create_nonce(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '-ajax-nonce')); ?>
            }
        });
    });
</script>

<?php

                } elseif (
                    !self::is_ip_or_local() &&
                    method_exists(self::plugin_common_class(), 'plugin_trial') &&
                    call_user_func(self::plugin_common_class() . '::plugin_trial') &&
                    get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_trial_date') &&
                    time() > (strtotime('+1 week', get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_trial_date')))
                ) {

?>

<div class="notice notice-error is-dismissible <?php echo esc_attr(call_user_func(self::plugin_common_class() . '::plugin_prefix')); ?>-notice">

<p><strong><?php
/* translators: name of the plugin */
echo esc_html(sprintf(__('%s plugin free trial has expired', 'options-for-twenty-seventeen'), self::premium_plugin_name())); ?></strong><br />
<?php esc_html_e('Upgrade this plugin to retain access to premium features and help fund further development.', 'options-for-twenty-seventeen'); ?></p>

<p><a href="<?php echo esc_url(call_user_func(self::plugin_common_class() . '::upgrade_link')); ?>" title="<?php
/* translators: name of the plugin */
echo esc_attr(sprintf(__('Upgrade %s', 'options-for-twenty-seventeen'), self::premium_plugin_name())); ?>" class="button-primary"><?php
/* translators: name of the plugin */
echo esc_html(sprintf(__('Upgrade %s', 'options-for-twenty-seventeen'), self::premium_plugin_name())); ?></a></p>

</div>

<script type="text/javascript">
    jQuery(document).on('click', <?php echo wp_json_encode('.' . call_user_func(self::plugin_common_class() . '::plugin_prefix') . '-notice .notice-dismiss'); ?>, function() {
        jQuery.ajax({
            url: ajaxurl,
            data: {
                action: <?php echo wp_json_encode('dismiss_' . call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_notice_handler'); ?>,
                _ajax_nonce: <?php echo wp_json_encode(wp_create_nonce(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '-ajax-nonce')); ?>
            }
        });
    });
</script>

<?php

                } elseif (
                    !self::is_ip_or_local() &&
                    method_exists(self::plugin_common_class(), 'plugin_trial') &&
                    call_user_func(self::plugin_common_class() . '::plugin_trial') &&
                    get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_trial_date') &&
                    time() < strtotime('+1 week', get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_trial_date'))
                ) {

                    $expiring_in = ceil(abs((strtotime('+1 week', get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_trial_date'))) - time())/60/60/24);

?>

<div class="notice notice-info is-dismissible <?php echo esc_attr(call_user_func(self::plugin_common_class() . '::plugin_prefix')); ?>-notice">

<p><strong><?php
/* translators: name of the plugin */
echo esc_html(sprintf(__('Upgrade to %s', 'options-for-twenty-seventeen'), self::premium_plugin_name())); ?></strong><br />
<?php

/* translators: number of days until the trial expires */
                    echo esc_html(sprintf(_n('Upgrade this plugin to keep access to premium features and help fund further development. Your trial expires in %s day!', 'Upgrade this plugin to keep access to premium features and help fund further development. Your trial expires in %s days!', $expiring_in, 'options-for-twenty-seventeen'), $expiring_in));

?></p>

<p><a href="<?php echo esc_url(call_user_func(self::plugin_common_class() . '::upgrade_link')); ?>" title="<?php
/* translators: name of the plugin */
echo esc_attr(sprintf(__('Upgrade to %s', 'options-for-twenty-seventeen'), self::premium_plugin_name())); ?>" class="button-primary"><?php
/* translators: name of the plugin */
echo esc_html(sprintf(__('Upgrade to %s', 'options-for-twenty-seventeen'), self::premium_plugin_name())); ?></a></p>

</div>

<script type="text/javascript">
    jQuery(document).on('click', <?php echo wp_json_encode('.' . call_user_func(self::plugin_common_class() . '::plugin_prefix') . '-notice .notice-dismiss'); ?>, function() {
        jQuery.ajax({
            url: ajaxurl,
            data: {
                action: <?php echo wp_json_encode('dismiss_' . call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_notice_handler'); ?>,
                _ajax_nonce: <?php echo wp_json_encode(wp_create_nonce(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '-ajax-nonce')); ?>
            }
        });
    });
</script>

<?php

                } elseif (
                    method_exists(self::plugin_common_class(), 'plugin_upgrade') &&
                    !call_user_func(self::plugin_common_class() . '::plugin_upgrade')
                ) {

?>

<div class="notice notice-info is-dismissible <?php echo esc_attr(call_user_func(self::plugin_common_class() . '::plugin_prefix')); ?>-notice">

<p><strong><?php
/* translators: name of the plugin */
echo esc_html(sprintf(__('Purchase %s', 'options-for-twenty-seventeen'), call_user_func(self::plugin_common_class() . '::plugin_name'))); ?></strong><br />
<?php esc_html_e('Purchase this plugin to use its features and help fund further development.', 'options-for-twenty-seventeen'); ?></p>

<p><a href="<?php echo esc_url(call_user_func(self::plugin_common_class() . '::upgrade_link')); ?>" title="<?php
/* translators: name of the plugin */
echo esc_attr(sprintf(__('Buy %s', 'options-for-twenty-seventeen'), call_user_func(self::plugin_common_class() . '::plugin_name'))); ?>" class="button-primary"><?php
/* translators: name of the plugin */
echo esc_html(sprintf(__('Buy %s', 'options-for-twenty-seventeen'), call_user_func(self::plugin_common_class() . '::plugin_name'))); ?></a></p>

</div>

<script type="text/javascript">
    jQuery(document).on('click', <?php echo wp_json_encode('.' . call_user_func(self::plugin_common_class() . '::plugin_prefix') . '-notice .notice-dismiss'); ?>, function() {
        jQuery.ajax({
            url: ajaxurl,
            data: {
                action: <?php echo wp_json_encode('dismiss_' . call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_notice_handler'); ?>,
                _ajax_nonce: <?php echo wp_json_encode(wp_create_nonce(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '-ajax-nonce')); ?>
            }
        });
    });
</script>

<?php

                } else {

?>

<div class="notice notice-info is-dismissible <?php echo esc_attr(call_user_func(self::plugin_common_class() . '::plugin_prefix')); ?>-notice">

<p><strong><?php
/* translators: name of the plugin */
echo esc_html(sprintf(__('Upgrade to %s', 'options-for-twenty-seventeen'), self::premium_plugin_name())); ?></strong><br />
<?php esc_html_e('Upgrade this plugin to gain access to premium features and help fund further development.', 'options-for-twenty-seventeen'); ?></p>

<p><a href="<?php echo esc_url(call_user_func(self::plugin_common_class() . '::upgrade_link')); ?>" title="<?php
/* translators: name of the plugin */
echo esc_attr(sprintf(__('Upgrade to %s', 'options-for-twenty-seventeen'), self::premium_plugin_name())); ?>" class="button-primary"><?php
/* translators: name of the plugin */
echo esc_html(sprintf(__('Upgrade to %s', 'options-for-twenty-seventeen'), self::premium_plugin_name())); ?></a></p>

</div>

<script type="text/javascript">
    jQuery(document).on('click', <?php echo wp_json_encode('.' . call_user_func(self::plugin_common_class() . '::plugin_prefix') . '-notice .notice-dismiss'); ?>, function() {
        jQuery.ajax({
            url: ajaxurl,
            data: {
                action: <?php echo wp_json_encode('dismiss_' . call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_notice_handler'); ?>,
                _ajax_nonce: <?php echo wp_json_encode(wp_create_nonce(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '-ajax-nonce')); ?>
            }
        });
    });
</script>

<?php

                }

            }

        }

        public static function validate_plugin($plugin) {

            if (!function_exists('validate_plugin')) {

                require_once(ABSPATH . 'wp-admin/includes/plugin.php');

            }

            return validate_plugin($plugin);

        }

        public static function free_plugin_notice() {

            $current_screen = get_current_screen();

            if (
                !(
                    $current_screen->base === 'update' &&
                    $current_screen->parent_base === 'plugins'
                )
            ) {

                $free_plugin = self::$parent_plugin_text_domain . '/' . self::$parent_plugin_text_domain . '.php';
                $free_plugin_installed = self::validate_plugin($free_plugin) === 0;
                $free_plugin_active = $free_plugin_installed && is_plugin_active($free_plugin);
                $free_plugin_version = $free_plugin_active ? call_user_func(self::plugin_common_class() . '::plugin_version') : false;

?>

<div class="notice notice-error <?php echo esc_attr(self::$plugin_prefix); ?>-notice">

<p><strong><?php echo esc_html(self::premium_plugin_name()); ?></strong><br />
<?php


                if (
                    $free_plugin_active &&
                    (
                        !$free_plugin_version ||
                        version_compare($free_plugin_version, self::$minimum_required_free_version, '<')
                    )
                ) {

?>
<?php echo esc_html(sprintf(
    /* translators: 1: plugin name, 2: minimum required version */
    __('In order to use this plugin, you need to update %1$s to version %2$s or newer.', 'options-for-twenty-seventeen'),
    self::$free_plugin_name,
    self::$minimum_required_free_version
)); ?></p>

<p><a href="<?php echo

                    esc_url(wp_nonce_url(
                        self_admin_url('update.php?action=upgrade-plugin&plugin=' . urlencode($free_plugin)),
                        'upgrade-plugin_' . $free_plugin
                    ));

?>" title="<?php
/* translators: name of the plugin */
echo esc_attr(sprintf(__('Update %s', 'options-for-twenty-seventeen'), self::$free_plugin_name)); ?>" class="button-primary"><?php
/* translators: name of the plugin */
echo esc_html(sprintf(__('Update %s', 'options-for-twenty-seventeen'), self::$free_plugin_name)); ?></a></p>
<?php

                } elseif (
                    $free_plugin_installed &&
                    !$free_plugin_active
                ) {

?>
<?php esc_html_e('In order to use this plugin, you need to activate the free version ...', 'options-for-twenty-seventeen'); ?></p>

<p><a href="<?php echo

                    esc_url(wp_nonce_url(add_query_arg(
                        array(
                            'action' => 'activate',
                            'plugin' => $free_plugin,
                            'plugin_status' => 'all',
                            'paged' => '1'
                        ),
                        admin_url('plugins.php')
                    ), 'activate-plugin_' . $free_plugin));

?>" title="<?php
/* translators: name of the plugin */
echo esc_attr(sprintf(__('Activate %s', 'options-for-twenty-seventeen'), self::$free_plugin_name)); ?>" class="button-primary"><?php
/* translators: name of the plugin */
echo esc_html(sprintf(__('Activate %s', 'options-for-twenty-seventeen'), self::$free_plugin_name)); ?></a></p>
<?php

                } else {

?>
<?php esc_html_e('In order to use this plugin, you need to install and activate the free version ...', 'options-for-twenty-seventeen'); ?></p>

<p><a href="<?php echo

                    esc_url(wp_nonce_url(add_query_arg(
                        array(
                            'action' => 'install-plugin',
                            'plugin' => self::$parent_plugin_text_domain
                        ),
                        self_admin_url('update.php')
                    ), 'install-plugin_' . self::$parent_plugin_text_domain));

?>" title="<?php
/* translators: name of the plugin */
echo esc_attr(sprintf(__('Install %s', 'options-for-twenty-seventeen'), self::$free_plugin_name)); ?>" class="button-primary"><?php
/* translators: name of the plugin */
echo esc_html(sprintf(__('Install %s', 'options-for-twenty-seventeen'), self::$free_plugin_name)); ?></a></p>
<?php

                }

            }

?>
</div>

<?php

        }

        public static function premium_check($trial_date, $purchased) {

            if (self::is_ip_or_local()) {

                return;

            }

            if (
                get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_purchased') &&
                !$purchased
            ) {

                delete_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_purchased');

                if (!get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_trial_date')) {

                    if (absint($trial_date)) {

                        update_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_trial_date', absint($trial_date));

                    } else {

                        update_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_trial_date', time()-604800);

                    }

                }

            }

            if (absint($trial_date)) {

                if (
                    !get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_trial_date') ||
                    (absint($trial_date) !== absint(get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_trial_date')))
                ) {

                    update_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_trial_date', absint($trial_date));

                }

            }

        }

        public static function upgrader_pre_download($reply, $package, $updater) {

            $plugin_to_check = self::plugin_to_check();

            if (
                $plugin_to_check['hosted'] &&
                isset($updater->skin->plugin_info['TextDomain']) &&
                $updater->skin->plugin_info['TextDomain'] === $plugin_to_check['slug'] &&
                !get_option(call_user_func(self::plugin_common_class() . '::plugin_prefix') . '_purchased')
            ) {

                if (
                    method_exists(self::plugin_common_class(), 'plugin_upgrade') &&
                    true === call_user_func(self::plugin_common_class() . '::plugin_upgrade')
                ) {

                    return new WP_Error(
                        'no_credentials',
                        sprintf(
                            wp_kses(
                                /* translators: 1: purchase URL, 2: plugin name in the link title, 3: plugin name in the link text */
                                __(
                                    'To receive plugin updates, purchase a license for the plugin ...<br /><a href="%1$s" title="Buy %2$s" class="button-primary">Buy %3$s</a>',
                                    'options-for-twenty-seventeen'
                                ),
                                array(
                                    'a' => array('href' => array(), 'title' => array()),
                                    'br' => array()
                                )
                            ),
                            esc_url(call_user_func(self::plugin_common_class() . '::upgrade_link')),
                            $plugin_to_check['name'],
                            $plugin_to_check['name']
                        )
                    );

                } else {

                    return new WP_Error(
                        'no_credentials',
                        sprintf(
                            wp_kses(
                                /* translators: 1: upgrade URL, 2: plugin name in the link title, 3: plugin name in the link text */
                                __(
                                    'To receive premium plugin updates, purchase a license for the plugin ...<br /><a href="%1$s" title="Upgrade %2$s" class="button-primary">Upgrade %3$s</a>',
                                    'options-for-twenty-seventeen'
                                ),
                                array(
                                    'a' => array('href' => array(), 'title' => array()),
                                    'br' => array()
                                )
                            ),
                            esc_url(call_user_func(self::plugin_common_class() . '::upgrade_link')),
                            $plugin_to_check['name'],
                            $plugin_to_check['name']
                        )
                    );

                }

            } else {

                return $reply;

            }

        }

    }

}
