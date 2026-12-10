<?php
namespace WpAssetCleanUp\Admin;

/**
 * Read, sanitize and select announcement records for the current Asset CleanUp edition.
 */
class AnnouncementFeed
{
    /**
     * @var array Allowed tags and attributes for titles.
     */
    private $allowedTitleHtmlTags;

    /**
     * @var array Allowed tags and attributes for messages.
     */
    private $allowedMessageHtmlTags;

    /**
     * @var array Campaign themes supported by the renderer.
     */
    private $themes;

    /**
     * @param array $titleTags
     * @param array $messageTags
     * @param array $themes
     */
    public function __construct($titleTags, $messageTags, $themes)
    {
        $this->allowedTitleHtmlTags   = $titleTags;
        $this->allowedMessageHtmlTags = $messageTags;
        $this->themes                 = $themes;
    }

    /**
     * Cache the full, sanitized feed so changing the preference takes effect
     * immediately without a second download.
     *
     * @param bool   $allowFetch Whether to request the feed on a cache miss.
     * @param string $prefix     Edition-specific query argument and transient prefix.
     *
     * @return array
     */
    public function readAnnouncementFeed($allowFetch, $prefix)
    {
        $cacheKey      = self::getCacheKey($prefix);
        $announcements = get_transient($cacheKey);

        $records = $this->decodeCachedFeed($announcements);

        if ($records !== null) {
            return $records;
        }

        if ( ! $allowFetch ) {
            return array();
        }

        if ($announcements !== false) {
            delete_transient($cacheKey);
        }

        $fetchUrl = add_query_arg($prefix, wp_rand(), WPACU_ANNOUNCEMENTS_FEED_URL);

        $response = wp_safe_remote_get($fetchUrl, array(
            'timeout'             => 8,
            'limit_response_size' => 262144,
            'headers'             => array(
                'User-Agent'    => 'WordPress-Plugin',
                'Cache-Control' => 'no-cache',
                'Pragma'        => 'no-cache',
            ),
        ));

        if ( is_wp_error( $response ) ) {
            $this->cacheFeedFailure($cacheKey);
            return array();
        }

        $responseCode = (int)wp_remote_retrieve_response_code($response);

        if ($responseCode < 200 || $responseCode >= 300) {
            $this->cacheFeedFailure($cacheKey);
            return array();
        }

        $body          = wp_remote_retrieve_body( $response );
        $announcements = json_decode( $body, true );

        if (json_last_error() !== JSON_ERROR_NONE || ! is_array( $announcements )) {
            $this->cacheFeedFailure($cacheKey);
            return array();
        }

        $announcements = $this->sanitizeAnnouncements($announcements);

        set_transient($cacheKey, $announcements, 12 * HOUR_IN_SECONDS);

        return $announcements;
    }

    /**
     * Cache an empty result briefly so an unavailable or invalid feed does not
     * delay every eligible Dashboard request.
     *
     * @param string $cacheKey
     *
     * @return void
     */
    private function cacheFeedFailure($cacheKey)
    {
        set_transient($cacheKey, array(), 10 * MINUTE_IN_SECONDS);
    }

    /**
     * @param string $prefix
     *
     * @return string
     */
    public static function getCacheKey($prefix)
    {
        return $prefix . '_announcements';
    }

    /**
     * @param string $prefix
     *
     * @return array|null Sanitized records, or null until a regular feed refresh can supply them.
     */
    public function readCachedAnnouncementFeed($prefix)
    {
        return $this->decodeCachedFeed(get_transient(self::getCacheKey($prefix)));
    }

    /**
     * @param mixed $cached
     *
     * @return array|null
     */
    private function decodeCachedFeed($cached)
    {
        if (is_array($cached)) {
            return $this->sanitizeAnnouncements($cached);
        }

        if ( ! is_string($cached) ) {
            return null;
        }

        $records = json_decode($cached, true);

        if ( ! is_array($records) || empty($records) ) {
            $records = maybe_unserialize($cached);
        }

        return is_array($records) && ! empty($records) ? $this->sanitizeAnnouncements($records) : null;
    }

    /**
     * Sanitize announcements to ensure valid structure and priorities.
     *
     * @param array $announcements List of announcements.
     *
     * @return array
     */
    public function sanitizeAnnouncements($announcements)
    {
        if ( ! is_array($announcements) || empty($announcements) ) {
            return array();
        }

        $sanitizedAnnouncements = array();
        $usedIds                = array();

        $announcements = array_slice($announcements, 0, 50);

        foreach ($announcements as $ann) {
            if ( ! is_array($ann) ) {
                continue;
            }

            if ( ! isset($ann['id']) || ! is_scalar($ann['id']) ) {
                continue;
            }

            $id = self::limitAnnouncementString(sanitize_text_field((string)$ann['id']), 191);
            if ($id === '' || isset($usedIds[$id])) {
                continue;
            }

            $startTime = isset($ann['start_date']) ? self::parseAnnouncementDate($ann['start_date']) : false;
            $endTime   = isset($ann['end_date']) ? self::parseAnnouncementDate($ann['end_date']) : false;
            if ($startTime === false || $endTime === false || $endTime < $startTime) {
                continue;
            }

            $title   = isset($ann['title']) && is_string($ann['title']) ? force_balance_tags(wp_kses(self::limitAnnouncementString($ann['title'], 500), $this->allowedTitleHtmlTags)) : '';
            $message = isset($ann['message']) && is_string($ann['message']) ? force_balance_tags(wp_kses(self::limitAnnouncementString($ann['message'], 20000), $this->allowedMessageHtmlTags)) : '';
            if (trim(wp_strip_all_tags($title)) === '' && trim(wp_strip_all_tags($message)) === '') {
                continue;
            }

            $type      = isset($ann['type']) && in_array($ann['type'], array('important', 'offer'), true) ? $ann['type'] : 'general';
            $sanitized = array(
                'id'              => $id,
                'title'           => $title,
                'message'         => $message,
                'priority'        => self::normalizePriority(isset($ann['priority']) ? $ann['priority'] : ''),
                'type'            => $type,
                'start_date'      => gmdate('Y-m-d H:i:s', $startTime),
                'end_date'        => gmdate('Y-m-d H:i:s', $endTime),
                'start_time_unix' => $startTime,
                'end_time_unix'   => $endTime,
            );

            if (isset($ann['menu_discount_percent']) && is_int($ann['menu_discount_percent'])
                && $ann['menu_discount_percent'] >= 1 && $ann['menu_discount_percent'] <= 100) {
                $sanitized['menu_discount_percent'] = $ann['menu_discount_percent'];
            }
            if ($type === 'offer') {
                if (isset($ann['discount_renewal_percentage']) && is_int($ann['discount_renewal_percentage'])
                    && $ann['discount_renewal_percentage'] >= 1 && $ann['discount_renewal_percentage'] <= 100) {
                    $sanitized['discount_renewal_percentage'] = $ann['discount_renewal_percentage'];
                }

                $discount = $this->getOfferPercentage($ann);

                if ($discount > 0) {
                    $sanitized['discount_percentage'] = $discount;
                }
            }

            if (isset($ann['theme']) && is_string($ann['theme']) && array_key_exists($ann['theme'], $this->themes)) {
                $sanitized['theme'] = $ann['theme'];
            }

            if (isset($ann['link']) && is_string($ann['link'])) {
                $link = esc_url_raw(self::limitAnnouncementString(trim($ann['link']), 2048));
                if ($link !== '') {
                    $sanitized['link'] = $link;
                }
            }
            if ( ! empty($sanitized['link']) && isset($ann['link_label']) && is_string($ann['link_label']) ) {
                $sanitized['link_label'] = sanitize_text_field(self::limitAnnouncementString($ann['link_label'], 120));
            }
            if (array_key_exists('conditions', $ann)) {
                if ( ! is_array($ann['conditions']) ) {
                    continue;
                }

                $operator = isset($ann['conditions']['operator']) && is_string($ann['conditions']['operator'])
                    ? strtolower(trim($ann['conditions']['operator']))
                    : '';
                $rules = array();

                if (in_array($operator, array('and', 'or'), true) && isset($ann['conditions']['rules']) && is_array($ann['conditions']['rules'])) {
                    foreach ($ann['conditions']['rules'] as $ruleKey => $ruleValue) {
                        if (is_string($ruleKey) && is_scalar($ruleValue) && is_numeric($ruleValue)) {
                            $rules[sanitize_key($ruleKey)] = (int)$ruleValue;
                        }
                    }
                }

                if ( ! in_array($operator, array('and', 'or'), true) || empty($rules) ) {
                    continue;
                }

                $sanitized['conditions'] = array('operator' => $operator, 'rules' => $rules);
            }

            $usedIds[$id]             = true;
            $sanitizedAnnouncements[] = $sanitized;
        }

        return $sanitizedAnnouncements;
    }

    /**
     * Resolve a fixed whole-number discount for an offer in either campaign source.
     *
     * @param array $record
     *
     * @return int
     */
    private function getOfferPercentage($record)
    {
        foreach (array('discount_percentage', 'menu_discount_percent') as $key) {
            if (isset($record[$key]) && is_int($record[$key]) && $record[$key] >= 1 && $record[$key] <= 100) {
                return $record[$key];
            }
        }

        $discount = 0;
        foreach (array('link_label', 'title') as $key) {
            if ( ! isset($record[$key]) || ! is_string($record[$key]) ) {
                continue;
            }
            $text = html_entity_decode(wp_strip_all_tags(self::limitAnnouncementString($record[$key], 500)), ENT_QUOTES, 'UTF-8');
            if ( ! preg_match_all('/\d+(?:[.,]\d+)?\s*%/u', $text, $matches) ) {
                continue;
            }
            if (preg_match('/\b(?:up\s+to|at\s+least|as\s+much\s+as|from)\s+\d|%\s*(?:\+|or\s+(?:more|less))|\d\s*(?:[-–—]|to)\s*\d+(?:[.,]\d+)?\s*%/iu', $text)) {
                return 0;
            }
            // A performance claim such as “50% faster” is not a price discount.
            if ( ! preg_match('/\bsave\s+\d|%\s*(?:off|discount|savings|deal)\b|\b(?:discount|sale|offer|upgrade)\b.*\d\s*%[.!]?\s*$|^\s*\d+\s*%\s*$/iu', $text) ) {
                continue;
            }
            foreach ($matches[0] as $percentage) {
                if ( ! preg_match('/^([1-9]\d?|100)\s*%$/u', $percentage, $match) ) {
                    return 0;
                }
                $value = (int)$match[1];
                if ($discount && $discount !== $value) {
                    return 0;
                }
                $discount = $value;
            }
        }

        return $discount;
    }

    /**
     * @param mixed $value UTC date provided by the publisher.
     *
     * @return int|false
     */
    public static function parseAnnouncementDate($value)
    {
        if ( ! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $value) ) {
            return false;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $value, new \DateTimeZone('UTC'));

        return $date && $date->format('Y-m-d H:i:s') === $value ? $date->getTimestamp() : false;
    }

    /**
     * @param string $value
     * @param int    $maxLength
     *
     * @return string
     */
    private static function limitAnnouncementString($value, $maxLength)
    {
        return function_exists('mb_substr') ? mb_substr($value, 0, $maxLength, 'UTF-8') : substr($value, 0, $maxLength);
    }

    /**
     * @param mixed $priority
     *
     * @return string
     */
    private static function normalizePriority($priority)
    {
        $priority = is_string($priority) ? strtolower(trim($priority)) : '';

        return in_array($priority, array('high', 'medium', 'low'), true) ? $priority : 'low';
    }

    /**
     * Select active, eligible records in priority order. Records of equal
     * priority retain their order in the export, including on PHP 5.6.
     *
     * @param array    $announcements
     * @param array    $includingSnoozed Eligible records used to stagger subsequent online notices.
     * @param callable $cookieName Resolves the edition's browser snooze cookie for a campaign.
     *
     * @return array
     */
    public static function getShowableAnnouncements($announcements, &$includingSnoozed, $cookieName)
    {
        $includingSnoozed = array();
        if ( empty($announcements) ) {
            return array();
        }

        $settingsAdmin = new SettingsAdmin();
        $settings      = $settingsAdmin->getOption('announcements');
        $now           = current_time('timestamp', true);
        $byPriority    = array('high' => array(), 'medium' => array(), 'low' => array());

        foreach ($announcements as $ann) {
            $id = isset($ann['id']) ? (string)$ann['id'] : '';
            if ($id === '' || (empty($ann['title']) && empty($ann['message'])) || ! empty($settings['list'][$id]['seen'])) {
                continue;
            }

            if (isset($_COOKIE[$cookieName($id)])) {
                continue;
            }

            $start = isset($ann['start_time_unix']) ? (int)$ann['start_time_unix'] : 0;
            $end   = isset($ann['end_time_unix']) ? (int)$ann['end_time_unix'] : 0;
            if ($start <= 0 || $now < $start || $now > $end) {
                continue;
            }

            $conditions = isset($ann['conditions']) ? $ann['conditions'] : array();
            if ( ! self::isMatchForExtraConditions($conditions, Plugin::getPluginUsageData($conditions)) ) {
                continue;
            }

            $snoozed = isset($settings['list'][$id]['snoozed']) ? (int)$settings['list'][$id]['snoozed'] : 0;
            if ($snoozed > $now) {
                $ann['snoozed']     = $snoozed;
                $includingSnoozed[] = $ann;
                continue;
            }

            $priority                = isset($ann['priority'], $byPriority[$ann['priority']]) ? $ann['priority'] : 'low';
            $byPriority[$priority][] = $ann;
            $includingSnoozed[]      = $ann;
        }

        return array_merge($byPriority['high'], $byPriority['medium'], $byPriority['low']);
    }

    /**
     * @param array $conditions
     * @param array $pluginUsageData
     *
     * @return bool
     */
    public static function isMatchForExtraConditions($conditions, $pluginUsageData)
    {
        // No conditions means that the announcement has no additional usage
        // restrictions. A present but malformed block is rejected below.
        if (empty($conditions)) {
            return true;
        }

        // Check if the condition format is valid
        if ( ! isset($conditions['operator'], $conditions['rules']) || ! is_array($conditions['rules']) ) {
            return false; // Invalid structure, return false
        }

        $operator         = $conditions['operator'];  // "and" or "or"
        $rules            = $conditions['rules'];     // List of conditions

        $conditionResults = array();                  // Array to store evaluation results

        // Loop through each rule and evaluate it
        foreach ( $rules as $key => $expectedValue ) {
            // If the user data does not have this key, consider it a failed condition
            if ( ! isset($pluginUsageData[$key]) ) {
                if ($operator === 'and') {
                    return false; // At least a condition failed, and the "and" operator is used, thus return false directly
                }

                $conditionResults[] = false;

                continue; // Move to the next rule
            }

            $actualValue   = $pluginUsageData[$key]; // The value from the usage data
            $actualValue   = is_numeric($actualValue)   ? (int) $actualValue   : $actualValue;

            $expectedValue = is_numeric($expectedValue) ? (int) $expectedValue : $expectedValue;

            // Evaluate the condition based on comparison
            $conditionResults[] = $actualValue >= $expectedValue;
        }

        // Determine the final result based on the operator
        if ($operator === 'and') {
            return ! in_array(false, $conditionResults); // No `false` values → true
        } elseif ($operator === 'or') {
            return in_array(true, $conditionResults);    // At least one `true` → true
        }

        return false; // Default to false if operator is invalid
    }
}
