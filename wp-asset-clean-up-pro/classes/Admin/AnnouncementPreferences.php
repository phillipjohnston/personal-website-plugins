<?php
namespace WpAssetCleanUp\Admin;

use WpAssetCleanUp\Menu;
use WpAssetCleanUp\MiscArray;

/**
 * Site announcement choices, eligible Dashboard screens and settings persistence.
 */
class AnnouncementPreferences
{
    /**
     * Read the saved choice before Settings supplies the default disabled value.
     *
     * @return string 'on' for all announcements, 'important', 'off' or 'undecided'.
     */
    public static function storedMode()
    {
        $option = get_option(WPACU_PLUGIN_ID . '_settings');
        $stored = is_string($option) ? json_decode($option, true) : $option;
        $global = isset($stored['announcements']['global']) && is_array($stored['announcements']['global'])
            ? $stored['announcements']['global'] : array();

        if ( ! empty($global['never_show_any']) ) {
            return 'off';
        }

        if (isset($global['enabled'])) {
            if (in_array($global['enabled'], array(1, '1', true), true)) {
                return isset($global['mode']) && $global['mode'] === 'important' ? 'important' : 'on';
            }

            return 'off';
        }

        return 'undecided';
    }

    /**
     * @param array $announcements Stored announcement settings.
     *
     * @return array Selected screen groups in display order.
     */
    public static function locations($announcements)
    {
        return self::normalizeLocations(
            isset($announcements['global']['locations']) ? $announcements['global']['locations'] : null
        );
    }

    /**
     * @param mixed $locations A missing preference uses all three supported screen groups.
     *
     * @return array
     */
    private static function normalizeLocations($locations)
    {
        $allowed = array('dashboard', 'plugins', 'plugin_pages');

        if ($locations === null) {
            return $allowed;
        }

        return is_array($locations) ? array_values(array_intersect($allowed, array_filter($locations, 'is_string'))) : array();
    }

    /**
     * Apply deliberate changes to the latest stored choices. Other tabs, an old
     * form, or a feed without a previously dismissed campaign must retain them.
     *
     * @param array $submitted
     * @param array $stored
     *
     * @return array
     */
    public static function fromSettingsForm($submitted, $stored)
    {
        $submitted  = is_array($submitted) ? $submitted : array();
        $stored     = is_array($stored) ? $stored : array();
        $preference = self::storedMode();

        if ( ! isset($stored['global']) || ! is_array($stored['global']) ) {
            $stored['global'] = array();
        }

        $currentForm = isset($submitted['previous_preference'], $submitted['preference'])
            && $submitted['previous_preference'] === $preference;

        if ($currentForm
            && $submitted['preference'] !== $preference
            && in_array($submitted['preference'], array('on', 'important', 'off'), true)) {
            $preference = $submitted['preference'];

            if ($preference === 'off') {
                $stored['global']['off_source'] = 'settings';
            }
        }

        if ($preference === 'off') {
            $stored['global']['enabled']        = 0;
            $stored['global']['never_show_any'] = 1;
        } elseif ($preference === 'on' || $preference === 'important') {
            $stored['global']['enabled'] = 1;
            unset($stored['global']['never_show_any'], $stored['global']['off_source']);
        }

        if ($preference === 'important') {
            $stored['global']['mode'] = 'important';
        } else {
            unset($stored['global']['mode']);
        }

        if ($currentForm && isset($submitted['previous_locations'])
            && in_array($submitted['preference'], array('on', 'important'), true)) {
            $locations = self::normalizeLocations(isset($submitted['locations']) ? $submitted['locations'] : array());
            if (empty($locations)) {
                wp_die(
                    esc_html__('Choose at least one place to show announcements, or select “Keep announcements off”.', 'wp-asset-clean-up'),
                    '', array('response' => 400, 'back_link' => true)
                );
            }

            $currentLocations = self::locations($stored);
            if ($locations !== $currentLocations && implode(',', $locations) !== $submitted['previous_locations']) {
                if (implode(',', $currentLocations) !== $submitted['previous_locations']) {
                    wp_die(
                        esc_html__('Announcement locations changed after you opened Settings. Reload the page to review the current choices.', 'wp-asset-clean-up'),
                        '', array('response' => 409, 'back_link' => true)
                    );
                }

                $stored['global']['locations'] = $locations;
            }
        }

        if (empty($submitted['list']) || ! is_array($submitted['list'])) {
            return $stored;
        }

        foreach ($submitted['list'] as $formId => $row) {
            if ( ! is_array($row) || ! isset($row['was_seen']) || ! in_array($row['was_seen'], array('0', '1'), true) ) {
                continue;
            }

            $seen = isset($row['seen']) && $row['seen'] === '1';

            if ($seen === ($row['was_seen'] === '1')) {
                continue;
            }

            // Form names encode the ID so literal brackets survive PHP's array-field parsing.
            $id = rawurldecode((string)$formId);

            if ($seen) {
                if ( ! isset($stored['list']) || ! is_array($stored['list']) ) {
                    $stored['list'] = array();
                }
                if ( ! isset($stored['list'][$id]) || ! is_array($stored['list'][$id]) ) {
                    $stored['list'][$id] = array();
                }
                $stored['list'][$id]['seen'] = 1;
                unset($stored['list'][$id]['snoozed']);
            } elseif (isset($stored['list'][$id]) && is_array($stored['list'][$id])) {
                unset($stored['list'][$id]['seen']);
            }
        }

        return $stored;
    }

    /**
     * @param string $preference Saved mode before applying the edition default.
     * @param string|null $location Optional display location for a Dashboard notice.
     *
     * @return bool
     */
    public static function enabled($preference, $location = null)
    {
        if ($preference === 'off') {
            return false;
        }

        if ($preference === 'undecided' && ! apply_filters('wpacu_internal_announcements_enabled_by_default', false)) {
            return false;
        }

        if ($location === null) {
            return true;
        }

        $settingsAdmin = new SettingsAdmin();
        return in_array($location, self::locations($settingsAdmin->getOption('announcements')), true);
    }

    /**
     * Identify one of the three site admin areas that can display a notice.
     *
     * @param \WP_Screen|null $screen
     *
     * @return string An empty string for unrelated screens.
     */
    public static function screenLocation($screen)
    {
        if ( ! isset($screen->base) ) {
            return '';
        }

        if (in_array($screen->base, array('dashboard', 'plugins'), true)) {
            return $screen->base;
        }

        $page = Menu::isPluginPage();
        if ( ! $page ) {
            return '';
        }

        if ($page === 'settings' && isset($_GET['wpacu_selected_sub_tab_area'])
            && $_GET['wpacu_selected_sub_tab_area'] === 'wpacu-plugin-usage-settings-announcements') {
            return '';
        }

        $suffix = '_page_' . WPACU_PLUGIN_ID . '_' . $page;

        return substr($screen->base, -strlen($suffix)) === $suffix ? 'plugin_pages' : '';
    }

    /**
     * This applies to all announcements
     *
     * e.g. Never show any of them
     *
     * @param $settingName
     * @param $settingValue
     *
     * @return void
     */
    public static function updateGlobal($settingName, $settingValue)
    {
        $settingsAdminClass = new SettingsAdmin();

        $currentAnnouncements = $settingsAdminClass->getOption('announcements') ?: array();

        $currentAnnouncements['global'][$settingName] = $settingValue;

        if ($settingName === 'enabled') {
            $currentAnnouncements['global']['never_show_any'] = (int)$settingValue === 1 ? 0 : 1;
        }

        if ( empty($currentAnnouncements['global']['never_show_any']) ) {
            unset($currentAnnouncements['global']['off_source']);
        }

        $settingsAdminClass->updateOption('announcements', MiscArray::filterList($currentAnnouncements));
    }

    /**
     * Preserve the stored refusal when the common settings writer filters empty values.
     *
     * @param mixed $value Announcement settings supplied to the common settings writer.
     * @return array
     */
    public static function forStorage($value)
    {
        $submitted = is_array($value) ? $value : array();
        $normalized = $submitted;
        $normalized['global'] = isset($submitted['global']) && is_array($submitted['global'])
            ? $submitted['global'] : array();

        $normalized['global']['enabled'] = isset($submitted['global']['enabled'])
            && (int)$submitted['global']['enabled'] === 1
            ? 1
            : 0;

        if ( ! empty($submitted['global']['never_show_any']) ) {
            $normalized['global']['enabled'] = 0;
        } elseif ($normalized['global']['enabled'] === 1) {
            unset($normalized['global']['never_show_any']);
        } elseif (isset($submitted['global']['enabled']) && self::storedMode() === 'off') {
            // Even an unrelated background write filters integer zero out
            // of the settings. Preserve an existing refusal in the durable flag.
            $normalized['global']['never_show_any'] = 1;
        }

        if ( isset($submitted['global']['never_show_any']) && (int)$submitted['global']['never_show_any'] === 0 ) {
            unset($normalized['global']['never_show_any']);
        }

        if ( isset($normalized['global']['off_source'])
            && (empty($normalized['global']['never_show_any'])
                || ! in_array($normalized['global']['off_source'], array('notice', 'settings'), true)) ) {
            unset($normalized['global']['off_source']);
        }

        if ( $normalized['global']['enabled'] !== 1 || ! isset($submitted['global']['mode'])
            || $submitted['global']['mode'] !== 'important' ) {
            unset($normalized['global']['mode']);
        }

        if ( MiscArray::isValid($submitted, 'list', true) ) {
            foreach ( $submitted['list'] as $annId => $annStates ) {
                if ( is_array($annStates) && array_key_exists('seen', $annStates) && ! empty($annStates['snoozed']) ) {
                    // If it's marked as "seen", there's no point in having it "snoozed"
                    unset($normalized['list'][$annId]['snoozed']);
                }
            }
        }

        return $normalized;
    }
}
