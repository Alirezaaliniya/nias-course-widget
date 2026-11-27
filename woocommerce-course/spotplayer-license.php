<?php

/**
 * SpotPlayer License integration for Nias Course Widget.
 *
 * A self-contained, improved port of the standalone "اسپات پلیر" plugin.
 * Everything lives under the nias_spot_* prefix and the _nias_spot_* option /
 * meta namespace so it never collides with the original plugin. The whole
 * feature is gated behind the "nias_spotplayer_enabled" toggle which is set on
 * the main Nias settings page; when off, none of the runtime hooks register.
 *
 * Settings are stored as individual Carbon-compatible options (_nias_spot_<key>)
 * just like the rest of the plugin, instead of the original single-array option.
 */

if (!defined('ABSPATH')) {
    exit;
}

/* =========================================================================
 * Options helpers
 * ===================================================================== */

/** Whether the SpotPlayer License feature is turned on. */
function nias_spot_enabled()
{
    return get_option('_nias_spotplayer_enabled') === 'on';
}

/** Read a SpotPlayer setting (stored as _nias_spot_<key>). */
function nias_spot_opt($key, $default = '')
{
    $value = get_option('_nias_spot_' . $key, null);
    if ($value === null || $value === false || $value === '') {
        // Compatible with the original «اسپات پلیر» plugin: use its settings
        // (API key, license code, domain …) until ours are saved.
        $legacy = nias_spot_legacy_opt($key, $value === null);
        return $legacy !== null ? $legacy : $default;
    }
    return $value;
}

/**
 * A setting of the original SpotPlayer plugin (option "spotplayer").
 * Text settings are used whenever ours are empty; on/off flags only while
 * ours were never saved.
 */
function nias_spot_legacy_opt($key, $never_saved)
{
    static $legacy = null;
    if ($legacy === null) {
        $legacy = get_option('spotplayer');
        $legacy = is_array($legacy) ? $legacy : array();
    }
    if (in_array($key, array('api', 'code', 'domain', 'color'), true)) {
        return isset($legacy[$key]) && $legacy[$key] !== '' ? (string) $legacy[$key] : null;
    }
    if ($never_saved && in_array($key, array('test', 'download', 'wccrs', 'wcspc', 'completed'), true) && isset($legacy[$key])) {
        return !empty($legacy[$key]) && $legacy[$key] !== 'off' ? 'on' : 'off';
    }
    if ($never_saved && $key === 'time' && !empty($legacy['time'])) {
        return (int) $legacy['time'];
    }
    return null;
}

/* -------------------------------------------------------------------------
 * Licenses issued by the original «اسپات پلیر» plugin
 *
 * That plugin stores the license on the order as _spotplayer_data (EDD:
 * _spot_data) and the course ids on the product as _spotplayer_course (EDD:
 * _spot_course). Every read here falls back to those keys, so licenses issued
 * before keep showing in «لایسنس‌های من» and are never issued a second time.
 * nias_spot_migrate_legacy() copies them to our keys (the originals stay).
 * ---------------------------------------------------------------------- */

/** License data of a WooCommerce order (ours, else the original plugin's). */
function nias_spot_order_meta($ord)
{
    if (!$ord) {
        return array();
    }
    $d = $ord->get_meta('_nias_spot_data');
    if (empty($d) || !is_array($d)) {
        $d = $ord->get_meta('_spotplayer_data');
    }
    return is_array($d) ? $d : array();
}

/** SpotPlayer course ids of a product (ours, else the original plugin's). */
function nias_spot_product_course($p)
{
    if (!$p) {
        return '';
    }
    $c = $p->get_meta('_nias_spot_course');
    if ($c === '' || $c === null || $c === false) {
        $c = $p->get_meta('_spotplayer_course');
    }
    return is_string($c) ? $c : '';
}

/** EDD: license data of a payment / course ids of a download. */
function nias_spot_edd_payment_meta($pay)
{
    $d = $pay ? $pay->get_meta('_nias_spot_data') : array();
    if (empty($d) && $pay) {
        $d = $pay->get_meta('_spot_data');
    }
    return is_array($d) ? $d : array();
}
function nias_spot_edd_download_course($dl_id)
{
    $c = get_post_meta($dl_id, '_nias_spot_course', true);
    if (empty($c)) {
        $c = get_post_meta($dl_id, '_spot_course', true);
    }
    return is_array($c) ? $c : array();
}

/** How much data the original plugin left (for the settings page). */
function nias_spot_legacy_counts()
{
    global $wpdb;
    $out = array('orders' => 0, 'orders_done' => 0, 'products' => 0, 'products_done' => 0, 'settings' => (bool) get_option('spotplayer'));
    if (function_exists('wc_get_orders')) {
        $hpos = class_exists('\Automattic\WooCommerce\Utilities\OrderUtil') && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
        $t    = $hpos ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta;
        $col  = $hpos ? 'order_id' : 'post_id';
        $out['orders']      = (int) $wpdb->get_var("SELECT COUNT(DISTINCT $col) FROM $t WHERE meta_key = '_spotplayer_data'");
        $out['orders_done'] = (int) $wpdb->get_var("SELECT COUNT(DISTINCT a.$col) FROM $t a JOIN $t b ON b.$col = a.$col AND b.meta_key = '_nias_spot_data' WHERE a.meta_key = '_spotplayer_data'");
    }
    $out['products']      = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->postmeta} WHERE meta_key IN ('_spotplayer_course','_spot_course') AND meta_value <> ''");
    $out['products_done'] = (int) $wpdb->get_var("SELECT COUNT(DISTINCT a.post_id) FROM {$wpdb->postmeta} a JOIN {$wpdb->postmeta} b ON b.post_id = a.post_id AND b.meta_key = '_nias_spot_course' AND b.meta_value <> '' WHERE a.meta_key IN ('_spotplayer_course','_spot_course') AND a.meta_value <> ''");
    return $out;
}

/**
 * Copy one batch of the original plugin's data to our keys.
 *
 * @return array {orders, products, settings, more}
 */
function nias_spot_migrate_legacy($batch = 50, $only = null)
{
    global $wpdb;
    $done = array('orders' => 0, 'products' => 0, 'settings' => 0, 'more' => false);
    // Settings: only those we do not have yet.
    $legacy = get_option('spotplayer');
    if (is_array($legacy)) {
        foreach (array('api', 'code', 'domain', 'color') as $k) {
            if (!empty($legacy[$k]) && (string) get_option('_nias_spot_' . $k, '') === '') {
                update_option('_nias_spot_' . $k, (string) $legacy[$k]);
                $done['settings']++;
            }
        }
        foreach (array('test', 'download', 'wccrs') as $k) {
            if (isset($legacy[$k]) && get_option('_nias_spot_' . $k, null) === null) {
                update_option('_nias_spot_' . $k, !empty($legacy[$k]) && $legacy[$k] !== 'off' ? 'on' : 'off');
                $done['settings']++;
            }
        }
    }
    // Products / downloads.
    $rows = $wpdb->get_results("SELECT a.post_id, a.meta_key, a.meta_value FROM {$wpdb->postmeta} a LEFT JOIN {$wpdb->postmeta} b ON b.post_id = a.post_id AND b.meta_key = '_nias_spot_course' WHERE a.meta_key IN ('_spotplayer_course','_spot_course') AND a.meta_value <> '' AND (b.meta_id IS NULL OR b.meta_value = '')" . ($only ? ' AND a.post_id IN (' . implode(',', array_map('intval', (array) $only)) . ')' : '') . " LIMIT " . (int) $batch);
    foreach ($rows as $r) {
        update_post_meta((int) $r->post_id, '_nias_spot_course', maybe_unserialize($r->meta_value));
        $done['products']++;
    }
    // Orders (WooCommerce, HPOS or not).
    if (function_exists('wc_get_orders') || class_exists('\Automattic\WooCommerce\Utilities\OrderUtil')) {
        $hpos = class_exists('\Automattic\WooCommerce\Utilities\OrderUtil') && \Automattic\WooCommerce\Utilities\OrderUtil::custom_orders_table_usage_is_enabled();
        $t    = $hpos ? $wpdb->prefix . 'wc_orders_meta' : $wpdb->postmeta;
        $col  = $hpos ? 'order_id' : 'post_id';

        $order_ids = $wpdb->get_col("SELECT DISTINCT a.$col FROM $t a LEFT JOIN $t b ON b.$col = a.$col AND b.meta_key = '_nias_spot_data' WHERE a.meta_key = '_spotplayer_data' AND b.$col IS NULL" . ($only ? ' AND a.' . $col . ' IN (' . implode(',', array_map('intval', (array) $only)) . ')' : '') . " LIMIT " . (int) $batch);

        if (!empty($order_ids)) {
            $in_clause = implode(',', array_map('intval', $order_ids));
            // Bulk-copy the original SpotPlayer data directly to the Nias key.
            $wpdb->query("INSERT INTO $t ($col, meta_key, meta_value) SELECT a.$col, '_nias_spot_data', a.meta_value FROM $t a LEFT JOIN $t b ON b.$col = a.$col AND b.meta_key = '_nias_spot_data' WHERE a.meta_key = '_spotplayer_data' AND b.$col IS NULL AND a.$col IN ($in_clause)");
            if ($hpos) {
                // Keep the compatibility postmeta table synchronized if HPOS is active.
                $wpdb->query("INSERT INTO {$wpdb->postmeta} (post_id, meta_key, meta_value) SELECT a.order_id, '_nias_spot_data', a.meta_value FROM $t a LEFT JOIN {$wpdb->postmeta} b ON b.post_id = a.order_id AND b.meta_key = '_nias_spot_data' WHERE a.meta_key = '_spotplayer_data' AND b.post_id IS NULL AND a.order_id IN ($in_clause)");
            }
            $done['orders'] = count($order_ids);
        }
    }
    // EDD payments.
    $pays = $wpdb->get_col("SELECT a.post_id FROM {$wpdb->postmeta} a LEFT JOIN {$wpdb->postmeta} b ON b.post_id = a.post_id AND b.meta_key = '_nias_spot_data' WHERE a.meta_key = '_spot_data' AND b.meta_id IS NULL LIMIT " . (int) $batch);
    foreach ($pays as $pid) {
        update_post_meta((int) $pid, '_nias_spot_data', get_post_meta((int) $pid, '_spot_data', true));
        $done['orders']++;
    }
    $c = nias_spot_legacy_counts();
    $done['more'] = ($c['orders'] > $c['orders_done'] && $done['orders'] > 0) || ($c['products'] > $c['products_done'] && $done['products'] > 0);
    return $done;
}

add_action('wp_ajax_nias_spot_migrate', function () {
    if (!current_user_can('manage_options') || !check_ajax_referer('nias_spot_migrate', 'nonce', false)) {
        wp_send_json_error(array('message' => __('You do not have access.', 'nias-course-widget')), 403);
    }
    $r = nias_spot_migrate_legacy(50);
    $r['counts'] = nias_spot_legacy_counts();
    wp_send_json_success($r);
});

/** Both plugins active = two licenses per order. Warn. */
add_action('admin_notices', function () {
    if (!current_user_can('manage_options') || !function_exists('nias_spot_enabled') || !nias_spot_enabled() || !function_exists('spot_url_handler')) {
        return;
    }
    echo '<div class="notice notice-warning"><p>' . wp_kses_post(sprintf(
        __('<b>Nias Course Builder:</b> the original "SpotPlayer" plugin is also active. When Nias Course Builder\'s "SpotPlayer License" is on, having both active may create two licenses for one order. The original plugin\'s licenses and settings are read automatically; after <a href="%s">migration</a>, deactivate the original plugin.', 'nias-course-widget'),
        esc_url(admin_url('admin.php?page=nias-spotplayer-license#nias-spot-legacy'))
    )) . '</p></div>';
});

/** Detect the active shop platform: 1 = WooCommerce, 2 = EDD, 0 = none. */
function nias_spot_woo_or_edd()
{
    return function_exists('wc_get_orders') ? 1 : (function_exists('edd_get_payments') ? 2 : 0);
}

/** hex color -> rgba() string. */
function nias_spot_hex2rgba($h, $o = 1)
{
    if (!preg_match('/^#[0-9A-F]{6}$/i', $h)) {
        $h = '#6611DD';
    }
    $h = substr($h, 1);
    $rgb = array_map('hexdec', array($h[0] . $h[1], $h[2] . $h[3], $h[4] . $h[5]));
    return 'rgba(' . implode(',', $rgb) . ',' . min($o, 1) . ')';
}

/* =========================================================================
 * data.expires / data.confs / awm helpers
 *
 * Field semantics confirmed against the live panel API (panel.spotplayer.ir),
 * not the public docs — the docs list neither expires nor the confs bits.
 *
 *   data.expires = { "<courseId>": <value> }   "مدت دسترسی دوره‌ها"
 *       -1            دسترسی غیرفعال (revokes access)
 *        0            بدون انقضا
 *        1..N         مدت به روز, counted from license activation
 *        >=1e12       تاریخ مطلق, unix ms at midnight Asia/Tehran
 * ===================================================================== */

/** Bit values of data.confs, in the order the panel defines them. */
function nias_spot_confs_map()
{
    return array(
        'conf_hidden'   => 1,   // نمایش مطالب غیرفعال
        'conf_record'   => 2,   // نمایش برنامه هنگام ضبط
        'conf_vm'       => 4,   // اجرا در ماشین مجازی
        'conf_disabled' => 8,   // لایسنس غیرفعال
        'conf_noproc'   => 16,  // عدم بررسی پردازش‌ها
    );
}

/** Build the data.confs bitmask from the saved toggles. */
function nias_spot_confs_value()
{
    $confs = 0;
    foreach (nias_spot_confs_map() as $key => $bit) {
        if (nias_spot_opt($key) === 'on') {
            $confs |= $bit;
        }
    }
    return $confs;
}

/**
 * Normalize a user-entered access duration into the value the API expects.
 * Accepts: '' (unset), '0', '-1', a day count, or a YYYY-MM-DD date.
 *
 * @return string '' when unset/invalid, otherwise the numeric value as a string.
 */
function nias_spot_sanitize_expires($value)
{
    $value = trim((string) $value);
    if ($value === '' || $value === '0') {
        return $value === '0' ? '0' : '';
    }
    if ($value === '-1') {
        return '-1';
    }
    if (preg_match('/^\d{1,5}$/', $value)) {
        return (string) (int) $value;
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        try {
            $d = new DateTime($value . ' 00:00:00', new DateTimeZone('Asia/Tehran'));
            return (string) ($d->getTimestamp() * 1000);
        } catch (Exception $e) {
            return '';
        }
    }
    return '';
}

/** Whether a normalized expires value is usable in a payload. */
function nias_spot_expires_set($value)
{
    return $value !== '' && $value !== null;
}

/** Render a stored expires value back into the form the admin typed. */
function nias_spot_expires_label($value)
{
    if ($value === '' || $value === null) {
        return '';
    }
    $value = (int) $value;
    if ($value >= 1000000000000) {
        try {
            $d = new DateTime('@' . (int) ($value / 1000));
            $d->setTimezone(new DateTimeZone('Asia/Tehran'));
            return $d->format('Y-m-d');
        } catch (Exception $e) {
            return (string) $value;
        }
    }
    return (string) $value;
}

/**
 * Derive the audio-watermark payload from the license watermark texts.
 * The panel requires exactly 10 digits, so an Iranian 09xxxxxxxxx number is
 * used without its leading zero. Returns null when no text qualifies.
 */
function nias_spot_awm_payload($j)
{
    if (nias_spot_opt('awm') !== 'on' || empty($j['watermark']['texts'])) {
        return null;
    }
    foreach ($j['watermark']['texts'] as $t) {
        $digits = preg_replace('/\D+/', '', isset($t['text']) ? $t['text'] : '');
        if (strlen($digits) === 11 && $digits[0] === '0') {
            $digits = substr($digits, 1);
        }
        if (strlen($digits) === 10) {
            return array('text' => $digits);
        }
    }
    return null;
}

/**
 * Default / stored license-building code.
 * NOTE: $order / $user / $payment variable names are intentional — user code
 * stored in this field relies on them, identical to the original plugin.
 */
function nias_spot_license_code()
{
    $code = nias_spot_opt('code');
    if ($code) {
        return $code;
    }
    $dgts = function_exists('digits_version') ? "\$user->get('digits_phone')" : null;
    return nias_spot_woo_or_edd() === 1
        ? "[\n\t'name' => \$order->get_formatted_billing_full_name(), \n\t'watermark' => ['texts' => [['text' => " . ($dgts ?: '$order->get_billing_phone()') . "]]]\n]"
        : "[\n\t'name' => \$payment->first_name . ' ' . \$payment->last_name, \n\t'watermark' => ['texts' => [['text' => " . ($dgts ?: '$payment->email') . "]]]\n]";
}

/* =========================================================================
 * Remote API (rewritten with the WordPress HTTP API)
 * ===================================================================== */

/**
 * Perform a request against the SpotPlayer panel.
 *
 * @param string     $url
 * @param array|null $data POST body (null => GET)
 * @return array
 * @throws Exception
 */
function nias_spot_request($url, $data = null)
{
    $args = array(
        'method'    => ($data !== null) ? 'POST' : 'GET',
        'timeout'   => 60,
        'sslverify' => true, // the API key / license cookie travel in these requests
        'headers'   => array(
            'Content-Type' => 'application/json',
            '$Level'       => '-1',
            '$API'         => nias_spot_opt('api'),
            'X-WpSpot'     => 'nias-' . (defined('NIAS_COURSE_VERSION') ? NIAS_COURSE_VERSION : '1'),
        ),
    );
    if ($data !== null) {
        $args['body'] = json_encode($data, JSON_UNESCAPED_UNICODE);
    }

    $response = wp_remote_request($url, $args);
    if (is_wp_error($response)) {
        throw new Exception($response->get_error_message());
    }

    $code = (int) wp_remote_retrieve_response_code($response);
    $rep  = json_decode(wp_remote_retrieve_body($response), true);

    if (is_array($rep) && ($ex = isset($rep['ex']) ? $rep['ex'] : null)) {
        // The panel's own message, plus the status so a generic "خطای نامشخصی"
        // can still be told apart from a missing/deleted license.
        throw new Exception(trim($ex['msg']) . ' (HTTP ' . $code . ')');
    }
    // Without this a non-JSON error page (502, timeout page) decoded to null and
    // was returned as an empty array, so a failed save reported success.
    if ($code < 200 || $code >= 300) {
        throw new Exception('پاسخ نامعتبر از پنل اسپات پلیر (HTTP ' . $code . ').');
    }
    return is_array($rep) ? $rep : array();
}

/** @throws Exception */
function nias_spot_request_license_get($id)
{
    return nias_spot_request('https://panel.spotplayer.ir/license/edit/' . $id . '?d=1');
}

/**
 * Apply the global watermark style settings (size, opacity, repeat, margin,
 * position) to a license payload. Values already present in the payload —
 * e.g. set explicitly by the license-building code — are left untouched.
 */
function nias_spot_apply_watermark_style($j)
{
    if (empty($j['watermark']['texts']) || !is_array($j['watermark']['texts'])) {
        return $j;
    }

    $size     = (int) nias_spot_opt('wm_size');
    $opacity  = (int) nias_spot_opt('wm_opacity');
    $repeat   = (int) nias_spot_opt('wm_repeat');
    $margin   = (int) nias_spot_opt('wm_margin');
    $position = (int) nias_spot_opt('wm_position');

    $reposition = (int) nias_spot_opt('wm_reposition');

    if ($margin >= 1 && !isset($j['watermark']['margin'])) {
        $j['watermark']['margin'] = $margin;
    }
    if ($position >= 1 && !isset($j['watermark']['position'])) {
        $j['watermark']['position'] = $position;
    }
    if ($reposition >= 1 && !isset($j['watermark']['reposition'])) {
        $j['watermark']['reposition'] = $reposition;
    }

    foreach ($j['watermark']['texts'] as &$t) {
        if (!is_array($t) || empty($t['text'])) {
            continue;
        }
        if ($size >= 1 && !isset($t['size'])) {
            $t['size'] = $size;
        }
        if ($repeat >= 1 && !isset($t['repeat'])) {
            $t['repeat'] = $repeat;
        }
        if ($opacity >= 1 && !isset($t['color'])) {
            // White text; opacity percent becomes the alpha byte (0x80FFFFFF = 50%).
            $t['color'] = (min(255, (int) round($opacity * 255 / 100)) << 24) | 0xFFFFFF;
        }
    }
    unset($t);

    return $j;
}

/** @throws Exception */
function nias_spot_request_license_put($j)
{
    if (empty($j['name'])) {
        throw new Exception('نام لایسنس خالی بود.', 999);
    }
    if (empty($j['watermark']['texts'][0]['text'])) {
        throw new Exception('واترمارک لایسنس خالی بود.', 999);
    }
    $j = nias_spot_apply_watermark_style($j);

    // confs / awm are accepted only at creation time — the panel locks them afterwards.
    if ($confs = nias_spot_confs_value()) {
        $j['data']['confs'] = $confs;
    }
    if ($awm = nias_spot_awm_payload($j)) {
        $j['awm'] = $awm;
    }

    return nias_spot_request('https://panel.spotplayer.ir/license/edit/', array_merge($j, array(
        'test' => nias_spot_opt('test') === 'on' ? 1 : 0,
    )));
}

/* =========================================================================
 * Admin notices (queued)
 * ===================================================================== */

function nias_spot_admin_notice($notice = '', $type = 'error', $dismissible = true)
{
    $notices   = get_option('nias_spot_notices', array());
    $notices[] = array(
        'notice'      => $notice,
        'type'        => $type,
        'dismissible' => $dismissible ? 'is-dismissible' : '',
    );
    update_option('nias_spot_notices', $notices);
}

function nias_spot_admin_notices()
{
    $notices = get_option('nias_spot_notices', array());
    foreach ($notices as $n) {
        printf('<div class="notice notice-%1$s %2$s"><p>%3$s</p></div>', esc_attr($n['type']), esc_attr($n['dismissible']), wp_kses_post($n['notice']));
    }
    if (!empty($notices)) {
        delete_option('nias_spot_notices');
    }
}
add_action('admin_notices', 'nias_spot_admin_notices', 10);

/* =========================================================================
 * Settings page (rendered as the "لایسنس اسپات پلیر" tab)
 * ===================================================================== */

/** Persist the SpotPlayer settings with field-aware sanitization. */
function nias_spot_save_settings()
{
    if (!current_user_can('manage_options')) {
        return;
    }

    // Text-ish fields.
    update_option('_nias_spot_api', sanitize_text_field(wp_unslash($_POST['nias_spot_api'] ?? nias_spot_opt('api'))));
    update_option('_nias_spot_domain', sanitize_text_field(wp_unslash($_POST['nias_spot_domain'] ?? '')));

    $color = sanitize_hex_color(wp_unslash($_POST['nias_spot_color'] ?? ''));
    update_option('_nias_spot_color', $color ?: '#6611DD');

    // License code is raw PHP — keep it verbatim (admins only reach this).
    update_option('_nias_spot_code', trim((string) wp_unslash($_POST['nias_spot_code'] ?? '')));

    // Watermark style (numbers; empty = panel default).
    foreach (array('wm_size' => 500, 'wm_opacity' => 100, 'wm_repeat' => 99, 'wm_margin' => 1000, 'wm_position' => 511, 'wm_reposition' => 3600) as $key => $max) {
        $v = trim((string) wp_unslash($_POST['nias_spot_' . $key] ?? ''));
        update_option('_nias_spot_' . $key, ($v !== '' && (int) $v >= 1) ? min($max, (int) $v) : '');
    }

    // On/off toggles. conf_* map to the data.confs bitmask, awm to the audio watermark.
    foreach (array('test', 'completed', 'web', 'webonly', 'download', 'wccrs', 'wcspc', 'awm', 'conf_hidden', 'conf_record', 'conf_vm', 'conf_disabled', 'conf_noproc') as $flag) {
        update_option('_nias_spot_' . $flag, (($_POST['nias_spot_' . $flag] ?? 'off') === 'on') ? 'on' : 'off');
    }

    // Default access duration applied to every course of a new license.
    update_option('_nias_spot_expires', nias_spot_sanitize_expires(wp_unslash($_POST['nias_spot_expires'] ?? '')));

    // "Skip old orders" stores the timestamp it was enabled at.
    if (($_POST['nias_spot_time'] ?? 'off') === 'on') {
        $existing = (int) nias_spot_opt('time', 0);
        update_option('_nias_spot_time', $existing ?: time());
    } else {
        update_option('_nias_spot_time', 0);
    }
}

/** «سازگاری با افزونهٔ اصلی اسپات پلیر» card. */
function nias_spot_legacy_card()
{
    $c = nias_spot_legacy_counts();
    if (!$c['orders'] && !$c['products'] && !$c['settings']) {
        return;
    }
    $left  = max(0, $c['orders'] - $c['orders_done']) + max(0, $c['products'] - $c['products_done']);
    $nonce = wp_create_nonce('nias_spot_migrate');
    $fa    = function ($n) { return function_exists('nias_fa_digits') ? nias_fa_digits($n) : $n; };
    nias_set_card_open('<svg width="20" height="20" viewBox="0 0 24 24" fill="none"><path d="M4 12a8 8 0 0 1 14-5.3M20 12a8 8 0 0 1-14 5.3M18 3v4h-4M6 21v-4h4" stroke="#3858e9" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>', __('Compatibility with previous licenses (original SpotPlayer plugin)', 'nias-course-widget'));
    ?>
    <div class="nias-card-pad nias-stack" id="nias-spot-legacy" data-nonce="<?php echo esc_attr($nonce); ?>" data-ajax="<?php echo esc_url(admin_url('admin-ajax.php')); ?>">
        <div class="nias-row-desc" style="line-height:2">
            <?php echo esc_html(sprintf(__('Data from the original SpotPlayer plugin was found on this site: %1$s orders with issued licenses and %2$s products with course IDs%3$s. These are already read automatically (previous licenses appear in "My licenses" and no new license is created for those orders). The button below copies them into the Nias Course Builder structure so they remain after the original plugin is deactivated or deleted; the original plugin\'s data is not touched.', 'nias-course-widget'), $fa($c['orders']), $fa($c['products']), $c['settings'] ? __(' and its settings (API key, license creation code, …)', 'nias-course-widget') : '')); ?>
        </div>
        <div data-spl-status style="font-weight:700;color:<?php echo $left ? '#b45309' : '#137a3a'; ?>">
            <?php echo esc_html($left ? sprintf(__('Not migrated: %1$s orders and %2$s products', 'nias-course-widget'), $fa(max(0, $c['orders'] - $c['orders_done'])), $fa(max(0, $c['products'] - $c['products_done']))) : __('All previous licenses and products have been migrated.', 'nias-course-widget')); ?>
        </div>
        <div><button type="button" class="nias-btn-primary" data-spl-go style="border:0"><?php echo esc_html__('Migrate previous licenses', 'nias-course-widget'); ?></button></div>
    </div>
    <script>
    (function () {
        var box = document.getElementById('nias-spot-legacy'); if (!box) return;
        var btn = box.querySelector('[data-spl-go]'), st = box.querySelector('[data-spl-status]'), tot = { o: 0, p: 0, s: 0 };
        var fa = function (n) { return String(n).replace(/\d/g, function (d) { return '۰۱۲۳۴۵۶۷۸۹'[d]; }); };
        function run() {
            var b = new URLSearchParams(); b.append('action', 'nias_spot_migrate'); b.append('nonce', box.getAttribute('data-nonce'));
            fetch(box.getAttribute('data-ajax'), { method: 'POST', credentials: 'same-origin', body: b }).then(function (r) { return r.json(); }).then(function (r) {
                if (!r || !r.success) { st.textContent = (r && r.data && r.data.message) || 'خطا'; btn.disabled = false; return; }
                tot.o += r.data.orders; tot.p += r.data.products; tot.s += r.data.settings;
                if (r.data.more) { st.textContent = 'در حال انتقال… ' + fa(tot.o) + ' سفارش'; run(); return; }
                var c = r.data.counts;
                st.style.color = '#137a3a';
                st.textContent = 'انجام شد: ' + fa(tot.o) + ' سفارش، ' + fa(tot.p) + ' محصول' + (tot.s ? ' و ' + fa(tot.s) + ' تنظیم' : '') + ' منتقل شد. سازگار: ' + fa(c.orders_done) + ' از ' + fa(c.orders) + ' سفارش، ' + fa(c.products_done) + ' از ' + fa(c.products) + ' محصول.';
                btn.disabled = false;
            }).catch(function () { st.textContent = 'خطای ارتباط؛ دوباره بزنید.'; btn.disabled = false; });
        }
        btn.addEventListener('click', function () { btn.disabled = true; st.textContent = 'در حال انتقال…'; run(); });
    })();
    </script>
    <?php
    nias_set_card_close();
}

function nias_spot_render_license_settings()
{
    if (!current_user_can('manage_options')) {
        return;
    }

    $saved = false;
    if (isset($_POST['nias_save_spot_settings']) && check_admin_referer('nias_spot_settings', 'nias_spot_nonce')) {
        nias_spot_save_settings();
        $saved = true;
    }

    $platform     = nias_spot_woo_or_edd();
    $current_user = wp_get_current_user();
    $is_admin     = in_array('administrator', (array) $current_user->roles, true);
    ?>
    <div class="nias-settings-app" dir="rtl">
        <?php nias_settings_topbar('spot'); ?>
        <div class="nias-set-shell">
        <div class="nias-set-main">
            <?php nias_set_saved_banner($saved); ?>

            <?php if (!$platform) : ?>
                <div class="nias-alert">
                    <span class="nias-alert-bar"></span>
                    <div class="nias-alert-ic">
                        <svg width="22" height="22" viewBox="0 0 24 24" fill="none"><path d="M12 9v4m0 4h.01M10.3 3.86 1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.7 3.86a2 2 0 0 0-3.42 0Z" stroke="#ef4444" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    </div>
                    <div class="nias-alert-body">
                        <div class="nias-alert-title"><?php echo esc_html__('Neither WooCommerce nor EDD is active', 'nias-course-widget'); ?></div>
                        <div class="nias-alert-desc"><?php echo esc_html__('To use the SpotPlayer license, the WooCommerce (or EDD) plugin must be active.', 'nias-course-widget'); ?></div>
                    </div>
                </div>
            <?php endif; ?>

            <?php nias_spot_legacy_card(); ?>
            <form method="post">
                <?php wp_nonce_field('nias_spot_settings', 'nias_spot_nonce'); ?>

                <!-- Connection card -->
                <?php nias_set_card_open('<svg width="20" height="20" viewBox="0 0 24 24" fill="none"><path d="M10 13a5 5 0 0 0 7.07 0l3-3a5 5 0 0 0-7.07-7.07L11.5 4.5M14 11a5 5 0 0 0-7.07 0l-3 3a5 5 0 0 0 7.07 7.07L12.5 19.5" stroke="#3858e9" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>', __('Connect to SpotPlayer', 'nias-course-widget')); ?>
                    <div class="nias-card-pad nias-stack">
                        <?php if ($is_admin) : ?>
                            <div class="nias-field">
                                <label class="nias-flabel"><?php echo esc_html__('API key', 'nias-course-widget'); ?></label>
                                <input type="text" class="nias-input nias-sp-ltr" name="nias_spot_api" value="<?php echo esc_attr(nias_spot_opt('api')); ?>" pattern="^(?:[A-Za-z0-9+/]{4})*(?:[A-Za-z0-9+/]{2}==|[A-Za-z0-9+/]{3}=)?$">
                                <div class="nias-fhint"><?php echo esc_html__('The API key is available in the SpotPlayer dashboard. Note: changing your SpotPlayer password changes the API key.', 'nias-course-widget'); ?></div>
                            </div>
                        <?php else : ?>
                            <input type="hidden" name="nias_spot_api" value="<?php echo esc_attr(nias_spot_opt('api')); ?>">
                        <?php endif; ?>

                        <div class="nias-field">
                            <label class="nias-flabel"><?php echo esc_html__('Rebranding domain', 'nias-course-widget'); ?></label>
                            <input type="text" class="nias-input nias-sp-ltr" name="nias_spot_domain" value="<?php echo esc_attr(nias_spot_opt('domain')); ?>" pattern="^app[0-9]?(\.[a-z0-9\-]+){2,}$" placeholder="app.example.com">
                            <div class="nias-fhint"><?php echo esc_html__('Only if you have enabled the rebranding service, enter the domain as app.example.com.', 'nias-course-widget'); ?></div>
                        </div>

                        <div class="nias-field" style="max-width:200px">
                            <label class="nias-flabel"><?php echo esc_html__('Main color', 'nias-course-widget'); ?></label>
                            <input type="color" class="nias-sp-color" name="nias_spot_color" value="<?php echo esc_attr(nias_spot_opt('color', '#6611DD')); ?>">
                        </div>
                    </div>
                <?php nias_set_card_close(); ?>

                <!-- License code card -->
                <?php nias_set_card_open('<svg width="20" height="20" viewBox="0 0 24 24" fill="none"><path d="m8 16-4-4 4-4m8 0 4 4-4 4M14 4l-4 16" stroke="#3858e9" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>', __('License creation code', 'nias-course-widget')); ?>
                    <div class="nias-card-pad nias-stack">
                        <div class="nias-field">
                            <textarea class="nias-input nias-sp-code" name="nias_spot_code" rows="6" dir="ltr"><?php echo esc_textarea(nias_spot_license_code()); ?></textarea>
                            <div class="nias-fhint"><?php echo esc_html__('The code used to create the license. To restore the default, leave this field empty and save.', 'nias-course-widget'); ?></div>
                        </div>

                        <div class="nias-sp-preview">
                            <div class="nias-sp-preview-head"><?php echo esc_html__('Code output for the latest order:', 'nias-course-widget'); ?></div>
                            <div class="nias-sp-preview-body" dir="ltr">
                                <?php nias_spot_render_last_order_preview(); ?>
                            </div>
                        </div>

                        <?php nias_spot_render_code_help($platform); ?>
                    </div>
                <?php nias_set_card_close(); ?>

                <!-- License build settings -->
                <?php nias_set_card_open('<svg width="20" height="20" viewBox="0 0 24 24" fill="none"><path d="M12 15a3 3 0 1 0 0-6 3 3 0 0 0 0 6Z" stroke="#3858e9" stroke-width="1.8"/><path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-2.81 1.17V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 7 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 2.6 14H2.5a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4 8.6l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 6.6V6.5a2 2 0 1 1 4 0v.09A1.65 1.65 0 0 0 15 8a1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 21 13h.5a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1Z" stroke="#3858e9" stroke-width="1.4"/></svg>', __('License creation settings', 'nias-course-widget')); ?>
                    <?php
                    nias_set_toggle_row(
                        'nias_spot_test',
                        __('Test license mode', 'nias-course-widget'),
                        __('With this option on, test licenses are created after purchases and each new test license replaces the previous one. <b style="color:#b91c1c">Be sure to turn this option off after testing.</b>', 'nias-course-widget'),
                        'off',
                        __('Test', 'nias-course-widget')
                    );
                    nias_set_toggle_row(
                        'nias_spot_time',
                        __('Do not create licenses for old orders', 'nias-course-widget'),
                        __('When enabled, no license is created for orders placed before this option was enabled.', 'nias-course-widget'),
                        'off'
                    );
                    nias_set_toggle_row(
                        'nias_spot_completed',
                        __('Create the license after manually completing the order', 'nias-course-widget'),
                        __('When enabled, the order stays "Processing" after payment and no license is created until it is approved; useful to check the name and watermark before creating the license.', 'nias-course-widget'),
                        'off'
                    );
                    ?>
                <?php nias_set_card_close(); ?>

                <!-- Watermark style -->
                <?php nias_set_card_open('<svg width="20" height="20" viewBox="0 0 24 24" fill="none"><path d="M12 2 4 7v10l8 5 8-5V7l-8-5Z" stroke="#3858e9" stroke-width="1.8" stroke-linejoin="round"/><path d="M12 22V12M4 7l8 5 8-5" stroke="#3858e9" stroke-width="1.8" stroke-linejoin="round"/></svg>', __('Watermark style', 'nias-course-widget')); ?>
                    <div class="nias-card-pad nias-stack">
                        <div class="nias-fdesc"><?php echo esc_html__('Style of the watermark texts of licenses created from now on. Empty fields use the SpotPlayer panel defaults.', 'nias-course-widget'); ?></div>
                        <div class="nias-sp-wmgrid">
                            <div class="nias-field">
                                <label class="nias-flabel"><?php echo esc_html__('Font size', 'nias-course-widget'); ?></label>
                                <input type="number" class="nias-input nias-sp-ltr" name="nias_spot_wm_size" min="1" max="500" value="<?php echo esc_attr(nias_spot_opt('wm_size')); ?>" placeholder="50">
                            </div>
                            <div class="nias-field">
                                <label class="nias-flabel"><?php echo esc_html__('Opacity (%)', 'nias-course-widget'); ?></label>
                                <input type="number" class="nias-input nias-sp-ltr" name="nias_spot_wm_opacity" min="1" max="100" value="<?php echo esc_attr(nias_spot_opt('wm_opacity')); ?>" placeholder="50">
                            </div>
                            <div class="nias-field">
                                <label class="nias-flabel"><?php echo esc_html__('Text repetition', 'nias-course-widget'); ?></label>
                                <input type="number" class="nias-input nias-sp-ltr" name="nias_spot_wm_repeat" min="1" max="99" value="<?php echo esc_attr(nias_spot_opt('wm_repeat')); ?>" placeholder="10">
                            </div>
                            <div class="nias-field">
                                <label class="nias-flabel"><?php echo esc_html__('Margin', 'nias-course-widget'); ?></label>
                                <input type="number" class="nias-input nias-sp-ltr" name="nias_spot_wm_margin" min="1" max="500" value="<?php echo esc_attr(nias_spot_opt('wm_margin')); ?>" placeholder="40">
                            </div>
                            <div class="nias-field">
                                <label class="nias-flabel"><?php echo esc_html__('Position', 'nias-course-widget'); ?></label>
                                <input type="number" class="nias-input nias-sp-ltr" name="nias_spot_wm_position" min="1" max="511" value="<?php echo esc_attr(nias_spot_opt('wm_position')); ?>" placeholder="511">
                            </div>
                            <div class="nias-field">
                                <label class="nias-flabel"><?php echo esc_html__('Movement (seconds)', 'nias-course-widget'); ?></label>
                                <input type="number" class="nias-input nias-sp-ltr" name="nias_spot_wm_reposition" min="1" max="3600" value="<?php echo esc_attr(nias_spot_opt('wm_reposition')); ?>" placeholder="15">
                            </div>
                        </div>
                        <div class="nias-fhint"><?php echo esc_html__('The position is a bit number per the SpotPlayer API guide; 511 means showing at all points of the screen. The watermark color is white and only its opacity is set.', 'nias-course-widget'); ?></div>
                    </div>
                <?php nias_set_card_close(); ?>

                <!-- License configuration (data.confs) — creation-time only -->
                <?php nias_set_card_open('<svg width="20" height="20" viewBox="0 0 24 24" fill="none"><rect x="4" y="4" width="16" height="16" rx="3" stroke="#3858e9" stroke-width="1.8"/><path d="m8 12 3 3 5-6" stroke="#3858e9" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>', __('License configuration', 'nias-course-widget')); ?>
                    <div class="nias-card-pad">
                        <div class="nias-fdesc"><b style="color:#b91c1c"><?php echo esc_html__('Note: the SpotPlayer panel accepts these options only when the license is created and they cannot be changed afterwards. Changing these settings only affects licenses created from now on.', 'nias-course-widget'); ?></b></div>
                    </div>
                    <?php
                    nias_set_toggle_row(
                        'nias_spot_conf_disabled',
                        __('Disabled license', 'nias-course-widget'),
                        __('The license is created but disabled and the user cannot use it.', 'nias-course-widget'),
                        'off'
                    );
                    nias_set_toggle_row(
                        'nias_spot_conf_hidden',
                        __('Show disabled content', 'nias-course-widget'),
                        __('Content the license has no access to is not shown in the player\'s list.', 'nias-course-widget'),
                        'off'
                    );
                    nias_set_toggle_row(
                        'nias_spot_conf_record',
                        __('Show the app while recording', 'nias-course-widget'),
                        __('Lets the player\'s image be visible while the screen is recorded. By default the player blocks screen recording. (No effect on Linux and the web version.)', 'nias-course-widget'),
                        'off'
                    );
                    nias_set_toggle_row(
                        'nias_spot_conf_vm',
                        __('Run in a virtual machine', 'nias-course-widget'),
                        __('Allows the player to run inside a virtual machine.', 'nias-course-widget'),
                        'off'
                    );
                    nias_set_toggle_row(
                        'nias_spot_conf_noproc',
                        __('Do not check processes', 'nias-course-widget'),
                        __('The player does not check the system\'s running processes.', 'nias-course-widget'),
                        'off'
                    );
                    nias_set_toggle_row(
                        'nias_spot_awm',
                        __('Audio watermark', 'nias-course-widget'),
                        __('The buyer\'s mobile number is embedded in the content as an audio watermark. The first watermark text that is a valid number is used.', 'nias-course-widget'),
                        'off'
                    );
                    ?>
                    <div class="nias-card-pad nias-stack">
                        <div class="nias-field" style="max-width:260px">
                            <label class="nias-flabel"><?php echo esc_html__('Default access period', 'nias-course-widget'); ?></label>
                            <input type="text" class="nias-input nias-sp-ltr" name="nias_spot_expires" value="<?php echo esc_attr(nias_spot_opt('expires')); ?>" placeholder="0">
                            <div class="nias-fhint"><?php echo esc_html__('For courses without a separate access period. Empty or 0 = no expiry, number = days from activation, Gregorian date as YYYY-MM-DD = absolute expiry, and -1 = access disabled.', 'nias-course-widget'); ?></div>
                        </div>
                    </div>
                <?php nias_set_card_close(); ?>

                <!-- Display settings -->
                <?php nias_set_card_open('<svg width="20" height="20" viewBox="0 0 24 24" fill="none"><path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z" stroke="#3858e9" stroke-width="1.8"/><circle cx="12" cy="12" r="3" stroke="#3858e9" stroke-width="1.8"/></svg>', __('Display settings', 'nias-course-widget')); ?>
                    <?php
                    nias_set_toggle_row(
                        'nias_spot_web',
                        __('Show the "Watch in the web player" section', 'nias-course-widget'),
                        __('If the web version is enabled for the license, the web player is shown on your site. When off, this section is not shown to the user.', 'nias-course-widget'),
                        'off'
                    );
                    nias_set_toggle_row(
                        'nias_spot_webonly',
                        __('Show the web version only', 'nias-course-widget'),
                        __('Only the web version is shown; the native versions and the download list are not shown.', 'nias-course-widget'),
                        'off',
                        '',
                        'data-nias-show-when="nias_spot_web=on"'
                    );
                    // Not gated on webonly: a stale webonly=on used to hide this row
                    // with no way to reach it again.
                    nias_set_toggle_row(
                        'nias_spot_download',
                        __('Show the "Download videos" section', 'nias-course-widget'),
                        __('Since the app downloads and shows the files automatically, enabling this option is not recommended, and user support in this mode is the publisher\'s responsibility. In "Show the web version only" mode this section is not shown.', 'nias-course-widget'),
                        'off'
                    );
                    if ($platform === 1) {
                        nias_set_toggle_row(
                            'nias_spot_wccrs',
                            __('Show "My licenses" in the WooCommerce account menu', 'nias-course-widget'),
                            __('An item in the account menu linking to the courses shortcode page.', 'nias-course-widget'),
                            'off'
                        );
                    }
                    if (class_exists('Studiare_Core')) {
                        nias_set_toggle_row(
                            'nias_spot_wcspc',
                            __('Remove the Ostadyar theme\'s purchased courses link from the account menu', 'nias-course-widget'),
                            '',
                            'off'
                        );
                    }
                    ?>
                <?php nias_set_card_close(); ?>

                <!-- Shortcode card -->
                <div class="nias-shortcodes">
                    <div class="nias-sc-head">
                        <svg width="19" height="19" viewBox="0 0 24 24" fill="none"><path d="m8 16-4-4 4-4m8 0 4 4-4 4M14 4l-4 16" stroke="#c98a16" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/></svg>
                        <span><?php echo esc_html__('Shortcode', 'nias-course-widget'); ?></span>
                    </div>
                    <div class="nias-sc-sub"><?php echo esc_html__('This shortcode shows all of the user\'s licensed courses with online viewing and license download.', 'nias-course-widget'); ?></div>
                    <div class="nias-sc-list">
                        <div class="nias-sc-item"><code dir="ltr">[nias_spotplayer_courses]</code><span><?php echo esc_html__('Show the user\'s courses', 'nias-course-widget'); ?></span></div>
                    </div>
                </div>

                <?php nias_set_save_button('nias_save_spot_settings'); ?>
            </form>

            <div class="nias-foot"><?php echo wp_kses_post(__('Powered by <span style="color:#3858e9;font-weight:600">SpotPlayer</span> — integrated with Nias Course Builder.', 'nias-course-widget')); ?></div>
        </div>
        <?php nias_settings_ads_sidebar(); ?>
        </div>
    </div>
    <?php
}

/** Render the live preview of the eval'd code against the most recent order. */
function nias_spot_render_last_order_preview()
{
    try {
        $platform = nias_spot_woo_or_edd();
        if ($platform === 1) {
            $orders = wc_get_orders(array('limit' => 1));
            $j      = !empty($orders) ? nias_spot_woo_license_data_eval($orders[0]) : null;
        } elseif ($platform === 2) {
            $payments = edd_get_payments(array('number' => 1));
            $j        = !empty($payments) ? nias_spot_edd_license_data_eval($payments[0]) : null;
        } else {
            $j = null;
        }

        if (!$j) {
            echo '<div class="nias-sp-preview-warn">' . esc_html__('There are no active orders. Create an order to test.', 'nias-course-widget') . '</div>';
            return;
        }

        echo '<pre>' . esc_html(json_encode($j, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT)) . '</pre>';

        if (empty($j['name']) || empty($j['watermark']['texts'][0]['text'])) {
            $id  = $platform === 1 ? wc_get_orders(array('limit' => 1))[0]->get_id() : edd_get_payments(array('number' => 1))[0]->ID;
            $dbg = '<div class="nias-sp-preview-warn" dir="rtl"><a target="_blank" href="' . esc_url(parse_url(get_home_url(), PHP_URL_PATH) . '/niasspdeb?id=' . $id) . '">' . esc_html__('Debug information', 'nias-course-widget') . '</a></div>';
            if (empty($j['name'])) {
                echo '<div class="nias-sp-preview-warn" dir="rtl">' . esc_html__('The name value is empty. Use another field for the name.', 'nias-course-widget') . '</div>' . $dbg;
            }
            if (empty($j['watermark']['texts'][0]['text'])) {
                echo '<div class="nias-sp-preview-warn" dir="rtl">' . esc_html__('The first watermark value is empty. Use another field.', 'nias-course-widget') . '</div>' . $dbg;
            }
        }
    } catch (Error $e) {
        echo '<div class="nias-sp-preview-warn">' . esc_html($e->getMessage()) . '</div>';
        echo '<div class="nias-sp-preview-warn" dir="rtl">' . esc_html__('Check and fix the syntax of the entered code and save the settings.', 'nias-course-widget') . '</div>';
    }
}

/** Help block listing the variables available inside the license code. */
function nias_spot_render_code_help($platform)
{
    ?>
    <div class="nias-sp-help">
        <?php if ($platform === 1) : ?>
            <div><?php echo esc_html__('The WooCommerce $order variable contains the order data (default methods and get_meta for metadata).', 'nias-course-widget'); ?></div>
            <ul dir="ltr">
                <li><b>$order</b> — <a target="_blank" href="https://woocommerce.github.io/code-reference/classes/WC-Order.html"><small>WC_Order</small></a></li>
                <li>$order-&gt;get_formatted_billing_full_name()</li>
                <li>$order-&gt;get_billing_phone()</li>
                <li>$order-&gt;get_billing_email()</li>
                <li>$order-&gt;get_meta("_meta_key")</li>
            </ul>
        <?php elseif ($platform === 2) : ?>
            <ul dir="ltr">
                <li><b>$payment</b> — <a target="_blank" href="https://docs.easydigitaldownloads.com/article/1113-eddpayment"><small>EDD_Payment</small></a></li>
                <li>$payment-&gt;first_name</li>
                <li>$payment-&gt;last_name</li>
                <li>$payment-&gt;email</li>
            </ul>
        <?php endif; ?>
        <?php if ($platform) : ?>
            <div><?php echo esc_html__('The WordPress $user variable contains the buyer\'s data (the get method and default fields).', 'nias-course-widget'); ?></div>
            <ul dir="ltr">
                <li><b>$user</b> — <a target="_blank" href="https://developer.wordpress.org/reference/classes/wp_user/"><small>WP_User</small></a></li>
                <li>$user-&gt;user_login</li>
                <li>$user-&gt;user_firstname</li>
                <li>$user-&gt;user_lastname</li>
                <li>$user-&gt;user_email</li>
                <li>$user-&gt;get('digits_phone')</li>
            </ul>
            <div><b style="color:#b91c1c"><?php echo esc_html__('To trace watermarks, be sure to use a phone verification system (e.g. Digits) at sign-up.', 'nias-course-widget'); ?></b></div>
        <?php endif; ?>
    </div>
    <?php
}

/* =========================================================================
 * Shared admin order/payment box
 * ===================================================================== */

function nias_spot_admin_order_box_ui($data)
{
    $texts       = isset($data['watermark']['texts']) ? $data['watermark']['texts'] : array();
    $has_license = !empty($data['_id']);
    $disable     = $has_license ? 'disabled readonly' : '';
    ?>
    <div class="nias-spbox">

        <div class="nias-spbox-status <?php echo $has_license ? 'is-done' : 'is-pending'; ?>">
            <span class="nias-spbox-status-ic">
                <?php if ($has_license) : ?>
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none"><path d="M20 6 9 17l-5-5" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"/></svg>
                <?php else : ?>
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none"><circle cx="12" cy="12" r="9" stroke="currentColor" stroke-width="2"/><path d="M12 7v5l3 3" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                <?php endif; ?>
            </span>
            <span class="nias-spbox-status-txt">
                <?php echo $has_license
                    ? esc_html__('The license for this order has been created.', 'nias-course-widget')
                    : esc_html__('No license has been created for this order yet.', 'nias-course-widget'); ?>
            </span>
            <?php if ($has_license) : ?>
                <a class="nias-spbox-status-link" target="_blank" href="<?php echo esc_url('https://panel.spotplayer.ir/license/edit/' . $data['_id']); ?>">
                    <?php echo esc_html__('View in the SpotPlayer panel', 'nias-course-widget'); ?>
                </a>
            <?php endif; ?>
        </div>

        <div class="nias-spbox-grid">
            <div class="nias-spbox-field">
                <label class="nias-spbox-label"><?php echo esc_html__('License ID', 'nias-course-widget'); ?></label>
                <div class="nias-spbox-idrow">
                    <input type="text" class="nias-spbox-input nias-spbox-ltr" name="nias-spot-id" value="<?php echo esc_attr($data['_id'] ?? ''); ?>" placeholder="<?php echo esc_attr__('24-character ID', 'nias-course-widget'); ?>" <?php echo $disable; ?>/>
                    <?php if (!$disable) : ?>
                        <button type="submit" class="nias-spbox-btn nias-spbox-btn-soft" name="nias-spot-retrieve" value="1"><?php echo esc_html__('Fetch by ID', 'nias-course-widget'); ?></button>
                    <?php endif; ?>
                </div>
                <?php if (!$disable) : ?>
                    <div class="nias-spbox-hint"><?php echo esc_html__('If the license was already created in the SpotPlayer panel, enter its ID and fetch it.', 'nias-course-widget'); ?></div>
                <?php endif; ?>
            </div>

            <div class="nias-spbox-field">
                <label class="nias-spbox-label"><?php echo esc_html__('First name', 'nias-course-widget'); ?></label>
                <input type="text" class="nias-spbox-input" name="nias-spot-name" value="<?php echo esc_attr($data['name'] ?? ''); ?>"/>
                <?php if ($has_license) : ?>
                    <div class="nias-spbox-hint"><?php echo esc_html__('"Save changes in the panel" updates the license name.', 'nias-course-widget'); ?></div>
                <?php endif; ?>
            </div>
        </div>

        <div class="nias-spbox-grid nias-spbox-grid-3">
            <?php for ($i = 0; $i < 3; $i++) : ?>
                <div class="nias-spbox-field">
                    <label class="nias-spbox-label"><?php echo esc_html(sprintf(__('Watermark %d', 'nias-course-widget'), $i + 1)); ?></label>
                    <input type="text" class="nias-spbox-input nias-spbox-ltr" name="nias-spot-text[<?php echo $i; ?>]" value="<?php echo esc_attr($texts[$i]['text'] ?? ''); ?>" <?php echo $disable; ?>/>
                </div>
            <?php endfor; ?>
        </div>

        <?php if ($has_license) : ?>

            <?php if (!empty($data['key'])) : ?>
                <div class="nias-spbox-field nias-spbox-keywrap">
                    <label class="nias-spbox-label"><?php echo esc_html__('License key', 'nias-course-widget'); ?></label>
                    <div class="nias-spbox-idrow">
                        <textarea class="nias-spbox-input nias-spbox-ltr nias-spbox-key" readonly rows="2"><?php echo esc_textarea($data['key']); ?></textarea>
                        <button type="button" class="nias-spbox-btn nias-spbox-btn-soft" onclick="niasSpBoxCopy(this)"><?php echo esc_html__('Copy key', 'nias-course-widget'); ?></button>
                    </div>
                </div>
                <script type="application/javascript">
                    function niasSpBoxCopy(btn) {
                        var ta = btn.closest('.nias-spbox-idrow').querySelector('textarea');
                        try { navigator.clipboard.writeText(ta.value); } catch (e) { ta.select(); document.execCommand('copy'); }
                        var t = btn.textContent; btn.textContent = '✓'; setTimeout(function () { btn.textContent = t; }, 1200);
                    }
                </script>
            <?php endif; ?>

            <div class="nias-spbox-manage">
                <div class="nias-spbox-manage-title"><?php echo esc_html__('Manage the license in the panel', 'nias-course-widget'); ?></div>
                <div class="nias-spbox-grid">
                    <div class="nias-spbox-field">
                        <label class="nias-spbox-label"><?php echo esc_html__('Maximum devices', 'nias-course-widget'); ?></label>
                        <input type="number" class="nias-spbox-input nias-spbox-ltr" name="nias-spot-devices" min="1" max="99" value="<?php echo esc_attr(nias_spot_device_slot($data['device'] ?? array(), 'p0')); ?>" placeholder="<?php echo esc_attr__('No change', 'nias-course-widget'); ?>"/>
                        <div class="nias-spbox-hint"><?php echo esc_html__('Total number of devices the buyer can use. This value takes precedence over each platform\'s limit.', 'nias-course-widget'); ?></div>
                    </div>
                    <div class="nias-spbox-field">
                        <label class="nias-spbox-label"><?php echo esc_html__('Device limit per platform', 'nias-course-widget'); ?></label>
                        <div class="nias-spbox-platgrid">
                            <?php foreach (nias_spot_platforms() as $pkey => $plabel) : ?>
                                <div class="nias-spbox-plat">
                                    <span><?php echo esc_html($plabel); ?></span>
                                    <input type="number" class="nias-spbox-input nias-spbox-ltr" name="nias-spot-dev[<?php echo esc_attr($pkey); ?>]" min="0" max="9"
                                           value="<?php echo esc_attr(nias_spot_device_slot($data['device'] ?? array(), $pkey)); ?>"
                                           placeholder="<?php echo esc_attr__('Automatic', 'nias-course-widget'); ?>"/>
                                </div>
                            <?php endforeach; ?>
                        </div>
                        <div class="nias-spbox-hint"><?php echo esc_html__('At most 9 per platform. Empty = follow the total limit, and 0 = that platform is disabled.', 'nias-course-widget'); ?></div>
                    </div>
                    <div class="nias-spbox-field">
                        <label class="nias-spbox-label"><?php echo esc_html__('Accessible lesson range', 'nias-course-widget'); ?></label>
                        <textarea class="nias-spbox-input nias-spbox-ltr" name="nias-spot-limit" rows="2" placeholder="courseId:1,4-6,10-"><?php
                        if (!empty($data['data']['limit']) && is_array($data['data']['limit'])) {
                            $lines = array();
                            foreach ($data['data']['limit'] as $cid => $range) {
                                $lines[] = $cid . ':' . nias_spot_limit_label($range);
                            }
                            echo esc_textarea(implode("\n", $lines));
                        }
                        ?></textarea>
                        <div class="nias-spbox-hint"><?php echo esc_html__('Each line: "course ID:range" — or just a range for all courses of the order. Empty = no change.', 'nias-course-widget'); ?></div>
                    </div>
                    <div class="nias-spbox-field">
                        <label class="nias-spbox-label"><?php echo esc_html__('Courses access period', 'nias-course-widget'); ?></label>
                        <textarea class="nias-spbox-input nias-spbox-ltr" name="nias-spot-expires" rows="2" placeholder="courseId:30"><?php
                        if (!empty($data['data']['expires']) && is_array($data['data']['expires'])) {
                            $lines = array();
                            foreach ($data['data']['expires'] as $cid => $val) {
                                $lines[] = $cid . ':' . nias_spot_expires_label($val);
                            }
                            echo esc_textarea(implode("\n", $lines));
                        }
                        ?></textarea>
                        <div class="nias-spbox-hint"><?php echo esc_html__('Each line: "course ID:value" — or just a value for all courses of the order. Value: 0 = no expiry, number = days from activation, YYYY-MM-DD = expiry date, -1 = cut access. Empty = no change.', 'nias-course-widget'); ?></div>
                    </div>
                </div>
            </div>

        <?php endif; ?>

        <div class="nias-spbox-actions">
            <?php if ($has_license) : ?>
                <button class="nias-spbox-btn nias-spbox-btn-primary" type="submit" name="nias-spot-update" value="1">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none"><path d="M19 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11l5 5v11a2 2 0 0 1-2 2z" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/><path d="M17 21v-8H7v8M7 3v5h8" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    <?php echo esc_html__('Save changes in the panel', 'nias-course-widget'); ?>
                </button>
                <button class="nias-spbox-btn nias-spbox-btn-soft" type="submit" name="nias-spot-refresh" value="1">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none"><path d="M21 12a9 9 0 1 1-2.64-6.36M21 3v6h-6" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>
                    <?php echo esc_html__('Update from the panel', 'nias-course-widget'); ?>
                </button>
                <button class="nias-spbox-btn nias-spbox-btn-danger" type="submit" name="nias-spot-remove" value="1"><?php echo esc_html__('Delete license data from WordPress', 'nias-course-widget'); ?></button>
            <?php else : ?>
                <button class="nias-spbox-btn nias-spbox-btn-primary" type="submit" name="nias-spot-create" value="1">
                    <svg width="15" height="15" viewBox="0 0 24 24" fill="none"><path d="M12 5v14M5 12h14" stroke="currentColor" stroke-width="2.2" stroke-linecap="round"/></svg>
                    <?php echo esc_html__('Create license', 'nias-course-widget'); ?>
                </button>
                <button class="nias-spbox-btn nias-spbox-btn-danger" type="submit" name="nias-spot-remove" value="1"><?php echo esc_html__('Reset data', 'nias-course-widget'); ?></button>
            <?php endif; ?>
        </div>

    </div>
    <?php
}

/* =========================================================================
 * WooCommerce — product / variation course IDs
 * ===================================================================== */

/**
 * Validate and store a course-ID string on a product/variation post.
 * Shared by the Nias metabox (simple products) and the variation field.
 *
 * @return bool whether a valid course string was stored.
 */
function nias_spot_store_course_meta($post_id, $course)
{
    $course = is_string($course) ? trim($course) : '';
    if (preg_match('/^[0-9a-f]{24}(,[0-9a-f]{24})*$/i', $course)) {
        update_post_meta($post_id, '_nias_spot_course', $course);
        // SpotPlayer courses are virtual & limited to one per order.
        update_post_meta($post_id, '_virtual', 'yes');
        update_post_meta($post_id, '_sold_individually', 'yes');
        return true;
    }
    update_post_meta($post_id, '_nias_spot_course', '');
    return false;
}

/**
 * Store the per-product license extras (device cap, offline days, lesson
 * ranges) with validation. Empty/invalid values are stored as ''.
 */
function nias_spot_store_license_extras($post_id, $devices, $offline, $limit, $expires = '', $plat = '')
{
    $devices = trim((string) $devices);
    $offline = trim((string) $offline);
    $limit   = trim((string) $limit);

    update_post_meta($post_id, '_nias_spot_devices', ($devices !== '' && (int) $devices >= 1) ? min(99, (int) $devices) : '');
    update_post_meta($post_id, '_nias_spot_devices_plat', nias_spot_format_plat(nias_spot_parse_plat($plat)));
    update_post_meta($post_id, '_nias_spot_offline', ($offline !== '' && (int) $offline >= 1) ? min(65536, (int) $offline) : '');
    update_post_meta($post_id, '_nias_spot_limit', preg_match('/^\d+(-\d*)?(,\d+(-\d*)?)*$/', $limit) ? $limit : '');
    update_post_meta($post_id, '_nias_spot_expires', nias_spot_sanitize_expires($expires));
}

/** Validate a lesson-range string like "0-", "1,4-6,10-". */
function nias_spot_valid_limit_range($range)
{
    return (bool) preg_match('/^\d+(-\d*)?(,\d+(-\d*)?)*$/', (string) $range);
}

/** Read an extra meta from a product, falling back to the parent for variations. */
function nias_spot_product_extra(WC_Product $p, $key)
{
    $v = $p->get_meta($key);
    if ($v === '' && $p->get_parent_id()) {
        $parent = wc_get_product($p->get_parent_id());
        if ($parent) {
            $v = $parent->get_meta($key);
        }
    }
    return $v;
}

/**
 * Build a full device object from a total-devices cap (p0).
 * Despite the docs claiming 0-99, the API rejects per-platform values
 * above 9 ("مقدار باید حداکثر 9 باشد"), so platform slots are capped at 9.
 */
function nias_spot_device_payload($total, $plat = array())
{
    $total  = min(99, max(1, (int) $total));
    $per    = min(9, $total);
    $device = array('p0' => $total);
    foreach (nias_spot_platforms() as $key => $label) {
        $v = isset($plat[$key]) ? trim((string) $plat[$key]) : '';
        // Empty means "follow the overall cap"; 0 disables the platform entirely.
        $device[$key] = ($v === '') ? $per : min(9, max(0, (int) $v));
    }
    return $device;
}

/** Per-platform device slots, in the order the panel defines them. */
function nias_spot_platforms()
{
    return array(
        'p1' => 'ویندوز',
        'p2' => 'مکینتاش',
        'p3' => 'لینوکس',
        'p4' => 'اندروید',
        'p5' => 'آیفون',
        'p6' => 'وب',
    );
}

/** "2,1,,1,0,1" -> array('p1'=>2,'p2'=>1,'p3'=>'',...). Invalid entries become ''. */
function nias_spot_parse_plat($str)
{
    $parts = array_map('trim', explode(',', (string) $str));
    $out   = array();
    $i     = 0;
    foreach (array_keys(nias_spot_platforms()) as $key) {
        $v         = isset($parts[$i]) ? $parts[$i] : '';
        $out[$key] = ($v !== '' && ctype_digit($v)) ? (string) min(9, (int) $v) : '';
        $i++;
    }
    return $out;
}

/** Inverse of nias_spot_parse_plat(); returns '' when nothing is set. */
function nias_spot_format_plat($plat)
{
    $vals = array();
    $any  = false;
    foreach (array_keys(nias_spot_platforms()) as $key) {
        $v = isset($plat[$key]) ? trim((string) $plat[$key]) : '';
        $v = ($v !== '' && ctype_digit($v)) ? (string) min(9, (int) $v) : '';
        if ($v !== '') {
            $any = true;
        }
        $vals[] = $v;
    }
    return $any ? implode(',', $vals) : '';
}

/**
 * Render a lesson-range back into the "1,4-6,10-" form the admin types.
 * The API returns ranges as [[start,end]] pairs (999999 = open ended), so the
 * stored value cannot be printed directly.
 */
function nias_spot_limit_label($range)
{
    if (!is_array($range)) {
        return (string) $range;
    }
    $parts = array();
    foreach ($range as $pair) {
        if (!is_array($pair) || !isset($pair[0])) {
            continue;
        }
        $a = (int) $pair[0];
        $b = isset($pair[1]) ? (int) $pair[1] : $a;
        if ($b >= 999999) {
            $parts[] = $a . '-';
        } elseif ($a === $b) {
            $parts[] = (string) $a;
        } else {
            $parts[] = $a . '-' . $b;
        }
    }
    return implode(',', $parts);
}

/** Read a device slot from an API response, which uses {"max":N} or a bare N. */
function nias_spot_device_slot($device, $key)
{
    if (!isset($device[$key])) {
        return '';
    }
    $v = $device[$key];
    if (is_array($v)) {
        return isset($v['max']) ? (string) $v['max'] : '';
    }
    return (string) $v;
}

/**
 * Aggregate the per-product license extras across the order's SpotPlayer
 * items into API fields: device (max cap), offline (max days) and
 * data.limit (course-id => lesson ranges).
 */
function nias_spot_woo_order_license_extras(WC_Order $ord, ?array $courses = null)
{
    $extras  = array();
    $devices = 0;
    $offline = 0;
    $limit   = array();
    $expires = array();
    $plat    = array_fill_keys(array_keys(nias_spot_platforms()), '');

    // Falls back to the global default when a product sets no duration of its own.
    $default_expires = nias_spot_sanitize_expires(nias_spot_opt('expires'));

    foreach ($ord->get_items() as $i) {
        if (!($i instanceof WC_Order_Item_Product) || !(($p = $i->get_product()) instanceof WC_Product) || !($c = nias_spot_product_course($p))) {
            continue;
        }
        $ids = nias_spot_course_ids($c);
        if ($courses !== null) {
            $ids = array_intersect($ids, $courses);
        }
        if (!$ids) {
            continue;
        }
        $devices = max($devices, (int) nias_spot_product_extra($p, '_nias_spot_devices'));
        $offline = max($offline, (int) nias_spot_product_extra($p, '_nias_spot_offline'));

        // Per-platform caps: the most permissive value across the order's items wins.
        foreach (nias_spot_parse_plat(nias_spot_product_extra($p, '_nias_spot_devices_plat')) as $k => $v) {
            if ($v !== '') {
                $plat[$k] = ($plat[$k] === '') ? $v : (string) max((int) $plat[$k], (int) $v);
            }
        }

        $range   = trim((string) nias_spot_product_extra($p, '_nias_spot_limit'));
        $exp     = nias_spot_sanitize_expires(nias_spot_product_extra($p, '_nias_spot_expires'));
        if (!nias_spot_expires_set($exp)) {
            $exp = $default_expires;
        }
        foreach ($ids as $cid) {
            if ($range !== '' && nias_spot_valid_limit_range($range)) {
                $limit[$cid] = $range;
            }
            if (nias_spot_expires_set($exp)) {
                $expires[$cid] = (int) $exp;
            }
        }
    }

    if ($devices >= 1) {
        $extras['device'] = nias_spot_device_payload($devices, $plat);
    }
    if ($offline >= 1) {
        $extras['offline'] = $offline;
    }
    if (!empty($limit)) {
        $extras['data']['limit'] = $limit;
    }
    if (!empty($expires)) {
        $extras['data']['expires'] = $expires;
    }
    return $extras;
}

function nias_spot_woo_admin_variation_panel($i, $data)
{
    ?>
    <div id="nias-spotplayer-product"><?php woocommerce_wp_textarea_input(array(
        'id'            => "nias_spot_course$i",
        'name'          => "nias_spot_course[$i]",
        'value'         => $data['_nias_spot_course'][0] ?? ($data['_spotplayer_course'][0] ?? ''),
        'label'         => 'شناسه‌های دوره اسپات پلیر',
        'wrapper_class' => 'form-row form-row-full',
        'class'         => 'ltr',
        'desc_tip'      => true,
        'description'   => 'شناسه دوره‌های مد نظر را از پنل اسپات پلیر کپی و با جداکننده , وارد کنید.',
    )); ?></div>
    <?php
}

function nias_spot_woo_admin_variation_update(WC_Product_Variation $variation, $i)
{
    nias_spot_woo_admin_product_save($variation, $_POST['nias_spot_course'][$i] ?? '');
}

function nias_spot_woo_admin_product_save($product, $course)
{
    if (!current_user_can('administrator')) {
        return;
    }
    $course = is_string($course) ? trim($course) : '';
    if (preg_match('/^[0-9a-f]{24}(,[0-9a-f]{24})*$/i', $course)) {
        $product->update_meta_data('_nias_spot_course', $course);
        $product->set_virtual(true);
        $product->set_sold_individually(true);
    } else {
        $product->update_meta_data('_nias_spot_course', '');
    }
}

/* =========================================================================
 * WooCommerce — order license metabox
 * ===================================================================== */

function nias_spot_woo_admin_order()
{
    if (function_exists('wc_get_order') && count(nias_spot_woo_order_items(wc_get_order() ?: null))) {
        add_meta_box('nias-spot-order', 'اسپات پلیر', 'nias_spot_woo_admin_order_box', null, 'normal', 'high');
    }
}

function nias_spot_woo_admin_order_box()
{
    $ord = wc_get_order();
    $data = nias_spot_woo_license_data($ord);
    $licenses = nias_spot_woo_course_licenses($ord);
    echo '<div id="nias-sp-order">';
    if (count(nias_spot_woo_order_items($ord)) > 1 || !empty($data['_nias_course_sources'])) {
        echo '<ul>';
        foreach (nias_spot_woo_course_products($ord) as $cid => $product) {
            $license = $licenses[$cid] ?? null;
            echo '<li><strong>' . esc_html($product->get_name()) . '</strong> <code>' . esc_html($cid) . '</code> ';
            if ($license) {
                echo '<input type="text" readonly dir="ltr" value="' . esc_attr($license['key']) . '" aria-label="کلید لایسنس">';
                if (isset($data['_nias_course_sources'][$cid])) {
                    $source_id = (int) $data['_nias_course_sources'][$cid]['order'];
                    $source = wc_get_order($source_id);
                    if ($source) {
                        echo ' <a href="' . esc_url($source->get_edit_order_url()) . '">' . esc_html('مدیریت در سفارش ' . $source->get_order_number()) . '</a>';
                    }
                }
            } else {
                echo esc_html('لایسنس در دسترس نیست');
            }
            echo '</li>';
        }
        echo '</ul>';
    }
    if (!empty($data['_id']) || empty($data['_nias_course_sources'])) {
        nias_spot_admin_order_box_ui($data);
    } else {
        echo '<button type="submit" class="button" name="nias-spot-remove" value="1">' . esc_html__('Reset data', 'nias-course-widget') . '</button>';
    }
    echo '</div>';
}

/**
 * Build the license-edit payload (name / device / data.limit) from the
 * metabox POST fields. $courses is used for limit lines without a course id.
 */
function nias_spot_build_update_payload($courses)
{
    $payload = array();

    $name = sanitize_text_field(wp_unslash($_POST['nias-spot-name'] ?? ''));
    if ($name !== '') {
        $payload['name'] = $name;
    }

    $devices = trim((string) ($_POST['nias-spot-devices'] ?? ''));
    if ($devices !== '' && (int) $devices >= 1) {
        $plat = array();
        foreach (array_keys(nias_spot_platforms()) as $pkey) {
            $plat[$pkey] = trim((string) ($_POST['nias-spot-dev'][$pkey] ?? ''));
        }
        $payload['device'] = nias_spot_device_payload($devices, $plat);
    }

    $limit = array();
    foreach (preg_split('/[\r\n]+/', (string) wp_unslash($_POST['nias-spot-limit'] ?? '')) as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        if (strpos($line, ':') !== false) {
            list($cid, $range) = array_map('trim', explode(':', $line, 2));
            if (preg_match('/^[0-9a-f]{24}$/i', $cid) && nias_spot_valid_limit_range($range)) {
                $limit[$cid] = $range;
            }
        } elseif (nias_spot_valid_limit_range($line)) {
            foreach ($courses as $cid) {
                $limit[$cid] = $line;
            }
        }
    }
    if (!empty($limit)) {
        $payload['data']['limit'] = $limit;
    }

    $expires = array();
    foreach (preg_split('/[\r\n]+/', (string) wp_unslash($_POST['nias-spot-expires'] ?? '')) as $line) {
        $line = trim($line);
        if ($line === '') {
            continue;
        }
        if (strpos($line, ':') !== false) {
            list($cid, $val) = array_map('trim', explode(':', $line, 2));
            $val = nias_spot_sanitize_expires($val);
            if (preg_match('/^[0-9a-f]{24}$/i', $cid) && nias_spot_expires_set($val)) {
                $expires[$cid] = (int) $val;
            }
        } elseif (nias_spot_expires_set($val = nias_spot_sanitize_expires($line))) {
            foreach ($courses as $cid) {
                $expires[$cid] = (int) $val;
            }
        }
    }
    if (!empty($expires)) {
        $payload['data']['expires'] = $expires;
    }

    return $payload;
}

function nias_spot_woo_admin_order_save($oid, $order_or_post = null)
{
    $ord = ($order_or_post instanceof WC_Order) ? $order_or_post : wc_get_order($oid);
    if (!$ord || !count(nias_spot_woo_order_items($ord))) {
        return;
    }

    $status = $ord->get_status();
    if (!empty($_POST['order_status'])) {
        $status = preg_replace('/^wc-/', '', sanitize_text_field(wp_unslash($_POST['order_status'])));
    }

    if (current_user_can('edit_shop_orders') || current_user_can('manage_woocommerce') || current_user_can('administrator')) {
        if ($status === 'completed') {
            if ($ord->get_meta('_nias_spot_manual_status')) {
                $ord->delete_meta_data('_nias_spot_manual_status');
                $ord->save_meta_data();
            }
        } else {
            if ($ord->get_meta('_nias_spot_manual_status') !== '1') {
                $ord->update_meta_data('_nias_spot_manual_status', '1');
                $ord->save_meta_data();
            }
        }
    }

    if (!current_user_can('administrator')) {
        return;
    }

    if (!empty($_POST['nias-spot-remove'])) {
        $ord->delete_meta_data('_nias_spot_data');
        $ord->delete_meta_data('_spotplayer_data'); // the original plugin's copy too
        $ord->save_meta_data();
        $ord->add_order_note('اطلاعات لایسنس اسپات پلیر حذف شد.');
        return;
    }

    $data = nias_spot_woo_license_data($ord);
    if (!empty($data['_id'])) {
        if (!empty($_POST['nias-spot-refresh'])) {
            try {
                $rep = nias_spot_request_license_get($data['_id']);
                if (empty($rep['_id'])) {
                    throw new Exception('909');
                }
                $ord->update_meta_data('_nias_spot_data', array_merge($data, $rep));
                $ord->save_meta_data();
                nias_spot_admin_notice('اطلاعات لایسنس از پنل اسپات پلیر بروزرسانی شد.', 'info');
            } catch (Exception $ex) {
                nias_spot_admin_notice('هنگام بروزرسانی اطلاعات لایسنس خطای ' . $ex->getMessage() . ' روی داد.');
            }
        } elseif (!empty($_POST['nias-spot-update'])) {
            $issued_courses = nias_spot_woo_issued_courses($ord, $data);
            $payload = nias_spot_build_update_payload($issued_courses);
            if (isset($data['_nias_course_ids'])) {
                foreach (array('limit', 'expires') as $field) {
                    if (isset($payload['data'][$field])) {
                        $payload['data'][$field] = array_intersect_key($payload['data'][$field], array_fill_keys($issued_courses, true));
                        if (!$payload['data'][$field]) {
                            unset($payload['data'][$field]);
                        }
                    }
                }
                if (empty($payload['data'])) {
                    unset($payload['data']);
                }
            }
            if (empty($payload)) {
                nias_spot_admin_notice('مقداری برای بروزرسانی لایسنس وارد نشده بود.', 'warning');
                return;
            }
            try {
                nias_spot_request('https://panel.spotplayer.ir/license/edit/' . $data['_id'], $payload);
                $ord->update_meta_data('_nias_spot_data', array_replace_recursive($data, $payload));
                $ord->save_meta_data();
                $ord->add_order_note('تغییرات لایسنس اسپات پلیر در پنل ذخیره شد.');
                nias_spot_admin_notice('تغییرات لایسنس در پنل اسپات پلیر ذخیره شد.', 'info');
            } catch (Exception $ex) {
                nias_spot_admin_notice('هنگام ذخیره تغییرات لایسنس خطای ' . $ex->getMessage() . ' روی داد.');
            }
        }
        return;
    }

    if (!empty($_POST['nias-spot-retrieve'])) {
        if (!preg_match('/^[0-9a-f]{24}$/i', $id = $_POST['nias-spot-id'])) {
            nias_spot_admin_notice('شناسه لایسنس اسپات پلیر باید یک رشته هگز ۲۴ کاراکتری باشد.', 'warning');
            return;
        }
        try {
            $rep = nias_spot_request_license_get($id);
            if (!($id = $rep['_id'] ?? null)) {
                throw new Exception('909');
            }
            $ord->update_meta_data('_nias_spot_data', $rep);
            $ord->save_meta_data();
            $note = sprintf('اطلاعات لایسنس %s دریافت شد.', '<a href="https://panel.spotplayer.ir/license/edit/' . $id . '" target="_blank">' . $id . '</a>');
            $ord->add_order_note($note);
            nias_spot_admin_notice($note . ' <a href="' . get_edit_post_link($ord->get_id()) . '">سفارش ' . $ord->get_id() . '</a>', 'info');
        } catch (Exception $ex) {
            nias_spot_admin_notice('هنگام دریافت لایسنس ' . $ex->getMessage());
        }
    } elseif (!empty($_POST['nias-spot-create'])) {
        if ($status !== 'completed') {
            nias_spot_admin_notice('برای ایجاد لایسنس اسپات پلیر، وضعیت سفارش باید «تکمیل شده» باشد.', 'warning');
            return;
        }
        if (($n = $_POST['nias-spot-name'] ?? '') && ($t = $_POST['nias-spot-text'] ?? '')) {
            try {
                $ord->update_meta_data('_nias_spot_data', array_merge($data, array(
                    'name'      => sanitize_text_field($n),
                    'watermark' => array('texts' => array_values(array_filter(
                        array(array('text' => $t[0] ?? ''), array('text' => $t[1] ?? ''), array('text' => $t[2] ?? '')),
                        function ($e) {
                            return strlen($e['text']) > 3;
                        }
                    ))),
                )));
                $ord->save_meta_data();
                nias_spot_woo_order_license_request($ord, true);
            } catch (Exception $ex) {
            }
        } else {
            nias_spot_admin_notice('نام و متن واترمارک اول وارد نشده بود.', 'warning');
        }
    }
}

function nias_spot_woo_admin_status_changed($order_id, $old_status, $new_status, $order)
{
    if (!is_admin() || !$order || !count(nias_spot_woo_order_items($order))) {
        return;
    }
    if ($new_status === 'completed') {
        if ($order->get_meta('_nias_spot_manual_status')) {
            $order->delete_meta_data('_nias_spot_manual_status');
            $order->save_meta_data();
        }
    } else {
        if ($order->get_meta('_nias_spot_manual_status') !== '1') {
            $order->update_meta_data('_nias_spot_manual_status', '1');
            $order->save_meta_data();
        }
    }
}

/* =========================================================================
 * EDD — download / payment
 * ===================================================================== */

function nias_spot_edd_admin_dl($dl_id)
{
    ?>
    <div id="nias-spot-course">
        <label for="nias_spot_course"><?php echo esc_html__('SpotPlayer course IDs', 'nias-course-widget'); ?></label>
        <textarea id="nias_spot_course" name="nias_spot_course"><?php echo esc_textarea(implode(',', nias_spot_edd_download_course($dl_id))); ?></textarea>
        <div><?php echo esc_html__('IDs of one or more courses separated by , .', 'nias-course-widget'); ?></div>
    </div>
    <?php
}

function nias_spot_edd_admin_dl_save($dl_id)
{
    update_post_meta($dl_id, '_nias_spot_course', array_filter(explode(',', $_POST['nias_spot_course'] ?? ''), function ($id) {
        return preg_match('/^[0-9a-f]{24}$/i', $id);
    }));
}

function nias_spot_edd_admin_payment_box($pid)
{
    ?>
    <div id="nias-sp-order" class="postbox">
        <h3 class="hndle"><span><?php echo esc_html__('SpotPlayer information', 'nias-course-widget'); ?></span></h3>
        <div class="inside edd-clearfix"><?php nias_spot_admin_order_box_ui(nias_spot_edd_license_data(edd_get_payment($pid))); ?></div>
    </div>
    <?php
}

function nias_spot_edd_admin_payment_save($pid)
{
    if (!current_user_can('administrator')) {
        return;
    }
    $pay = edd_get_payment($pid);
    if (!$pay || !count(nias_spot_edd_payment_items($pay))) {
        return;
    }
    if (!empty($_POST['nias-spot-remove'])) {
        $pay->delete_meta('_nias_spot_data');
        edd_insert_payment_note($pay->ID, 'اطلاعات لایسنس اسپات پلیر حذف شد.');
        return;
    }
    $data = nias_spot_edd_license_data($pay);
    if (!empty($data['_id'])) {
        if (!empty($_POST['nias-spot-refresh'])) {
            try {
                $rep = nias_spot_request_license_get($data['_id']);
                if (empty($rep['_id'])) {
                    throw new Exception('909');
                }
                $pay->update_meta('_nias_spot_data', array_merge($data, $rep));
                nias_spot_admin_notice('اطلاعات لایسنس از پنل اسپات پلیر بروزرسانی شد.', 'info');
            } catch (Exception $ex) {
                nias_spot_admin_notice('هنگام بروزرسانی اطلاعات لایسنس خطای ' . $ex->getMessage() . ' روی داد.');
            }
        } elseif (!empty($_POST['nias-spot-update'])) {
            $payload = nias_spot_build_update_payload(nias_spot_edd_payment_items($pay));
            if (empty($payload)) {
                nias_spot_admin_notice('مقداری برای بروزرسانی لایسنس وارد نشده بود.', 'warning');
                return;
            }
            try {
                nias_spot_request('https://panel.spotplayer.ir/license/edit/' . $data['_id'], $payload);
                $pay->update_meta('_nias_spot_data', array_replace_recursive($data, $payload));
                edd_insert_payment_note($pay->ID, 'تغییرات لایسنس اسپات پلیر در پنل ذخیره شد.');
                nias_spot_admin_notice('تغییرات لایسنس در پنل اسپات پلیر ذخیره شد.', 'info');
            } catch (Exception $ex) {
                nias_spot_admin_notice('هنگام ذخیره تغییرات لایسنس خطای ' . $ex->getMessage() . ' روی داد.');
            }
        }
        return;
    }

    if (!empty($_POST['nias-spot-retrieve'])) {
        if (!preg_match('/^[0-9a-f]{24}$/i', $id = $_POST['nias-spot-id'])) {
            nias_spot_admin_notice('شناسه لایسنس اسپات پلیر باید یک رشته هگز ۲۴ کاراکتری باشد.', 'warning');
            return;
        }
        try {
            $rep = nias_spot_request_license_get($id);
            if (!($id = $rep['_id'] ?? null)) {
                throw new Exception('909');
            }
            $pay->update_meta('_nias_spot_data', $rep);
            $note = sprintf('اطلاعات لایسنس %s دریافت شد.', '<a href="https://panel.spotplayer.ir/license/edit/' . $id . '" target="_blank">' . $id . '</a>');
            edd_insert_payment_note($pay->ID, $note);
            nias_spot_admin_notice($note . ' <a href="' . get_edit_post_link($pay->ID) . '">سفارش ' . $pay->ID . '</a>', 'info');
        } catch (Exception $ex) {
            nias_spot_admin_notice('هنگام دریافت لایسنس خطای ' . $ex->getMessage() . ' روی داد.');
        }
    } elseif (!empty($_POST['nias-spot-create'])) {
        $pay_status = !empty($_POST['edd-payment-status']) ? sanitize_text_field(wp_unslash($_POST['edd-payment-status'])) : edd_get_payment_status($pay);
        if (!in_array($pay_status, array('complete', 'publish'), true)) {
            nias_spot_admin_notice('برای ایجاد لایسنس اسپات پلیر، وضعیت سفارش باید «تکمیل شده» باشد.', 'warning');
            return;
        }
        if (($n = $_POST['nias-spot-name'] ?? '') && ($t = $_POST['nias-spot-text'] ?? '')) {
            try {
                $pay->update_meta('_nias_spot_data', array_merge($data, array(
                    'name'      => sanitize_text_field($n),
                    'watermark' => array('texts' => array_values(array_filter(
                        array(array('text' => $t[0] ?? ''), array('text' => $t[1] ?? ''), array('text' => $t[2] ?? '')),
                        function ($e) {
                            return strlen($e['text']) > 3;
                        }
                    ))),
                )));
                nias_spot_edd_payment_license_request($pay, true);
            } catch (Exception $ex) {
            }
        } else {
            nias_spot_admin_notice('نام و متن واترمارک اول وارد نشده بود.', 'warning');
        }
    }
}

/* =========================================================================
 * WooCommerce shop (frontend)
 * ===================================================================== */

function nias_spot_woo_shop_order(WC_Order $ord)
{
    if ($ord->get_customer_id() !== get_current_user_id()) {
        return;
    }
    if (!in_array($status = $ord->get_status(), array('processing', 'completed', 'partial-payment'), true)) {
        return;
    }
    if (!count(nias_spot_woo_order_items($ord))) {
        return;
    }

    $completed = ($status === 'completed');
    if (!$completed && (nias_spot_opt('completed') === 'on' || $ord->get_meta('_nias_spot_manual_status') === '1' || $ord->get_created_via() === 'admin')) {
        return;
    }

    try {
        $data = nias_spot_woo_order_license_request($ord);
        if (!empty($data['_nias_course_sources'])) {
            if (absint($_GET['spo'] ?? 0) === $ord->get_id()) {
                nias_spot_woo_render_order_license($ord);
            } else {
                nias_spot_woo_render_course_links($ord, nias_spot_woo_course_licenses($ord));
            }
        } else {
            nias_spot_shop_success($data);
        }

        if ($completed) {
            return;
        }
        foreach ($ord->get_items() as $item) {
            if (($item instanceof WC_Order_Item_Product) &&
                (($product = $item->get_product()) instanceof WC_Product) &&
                !($product->is_downloadable() || nias_spot_product_course($product))) {
                return;
            }
        }
        $ord->update_status('completed');
    } catch (Exception $ex) {
        nias_spot_shop_failed($ex->getMessage());
    }
}

function nias_spot_woo_render_course_links(WC_Order $ord, array $licenses, array $courses = array())
{
    $account = nias_spot_opt('wccrs') === 'on' ? wc_get_account_endpoint_url('nias-licenses') : $ord->get_view_order_url();
    echo '<ul>';
    foreach (nias_spot_woo_course_products($ord) as $cid => $product) {
        if ($courses && !in_array($cid, $courses, true)) {
            continue;
        }
        $title = esc_html($product->get_name());
        echo '<li>';
        if (isset($licenses[$cid])) {
            $url = add_query_arg(array('spo' => $ord->get_id(), 'spp' => $product->get_id(), 'spc' => $cid), $account);
            echo '<a href="' . esc_url($url) . '">' . $title . '</a>';
        } else {
            echo $title . ' · ' . esc_html('لایسنس در دسترس نیست');
        }
        echo '</li>';
    }
    echo '</ul>';
}

/**
 * SpotPlayer courses shortcode — courses purchased by the current user.
 */
function nias_spot_woo_shortcode()
{
    $uid = get_current_user_id();
    if (!$uid) {
        return '<script type="application/javascript">window.location.href = "' . esc_url(get_home_url()) . '"</script>';
    }

    if (isset($_GET['spo'])) {
        $ord = wc_get_order($_GET['spo']);
        if (!$ord || $ord->get_customer_id() !== $uid) {
            return '<script type="application/javascript">window.location.href = "' . esc_url(get_home_url()) . '"</script>';
        }
    }

    ob_start();

    if (isset($ord)) {
        nias_spot_woo_render_order_license($ord);
    } else {
        $found = 0;
        ?>
        <div id="nias-sp_courses">
            <?php
            foreach (wc_get_orders(array('customer' => $uid, 'limit' => -1)) as $ord) {
                $licenses = nias_spot_woo_course_licenses($ord);
                if ($licenses) {
                    foreach (nias_spot_woo_order_items($ord, true) as $p) {
                        $courses = array_intersect(nias_spot_course_ids(nias_spot_product_course($p)), array_keys($licenses));
                        if (!$courses) {
                            continue;
                        }
                        $found++;
                        ?>
                        <a href="<?php echo esc_url(add_query_arg(array('spo' => $ord->get_id(), 'spp' => $p->get_id(), 'spc' => implode(',', $courses)), '?')); ?>">
                            <?php echo $p->get_image(); ?>
                            <h2><?php echo esc_html($p->get_name()); ?></h2>
                        </a>
                        <?php
                    }
                }
            }
            ?>
        </div>
        <?php
        if (!$found) {
            echo '<div class="woocommerce-info" style="margin:20px 0;line-height:1.8;">' . esc_html__('شما هنوز در دوره‌ای ثبت نام نکرده‌اید یا لایسنسی برای حساب کاربری شما صادر نشده است.', 'nias-course-widget') . '</div>';
        }
    }

    return ob_get_clean();
}

function nias_spot_woo_render_order_license(WC_Order $ord)
{
    $licenses = nias_spot_woo_course_licenses($ord);
    $courses = nias_spot_course_ids(wp_unslash($_GET['spc'] ?? ''));
    $product_id = absint($_GET['spp'] ?? 0);
    $product = null;
    if ($product_id) {
        foreach (nias_spot_woo_order_items($ord, true) as $item) {
            if ($item->get_id() === $product_id) {
                $product = $item;
                $ids = nias_spot_course_ids(nias_spot_product_course($item));
                $courses = $courses ? array_intersect($courses, $ids) : $ids;
                break;
            }
        }
        if (!$product || !$courses) {
            return;
        }
    }
    $selected = $courses ? array_intersect_key($licenses, array_fill_keys($courses, true)) : $licenses;
    $keys = array_unique(array_column($selected, '_id'));
    if (count($keys) === 1) {
        nias_spot_shop_success(reset($selected), $product ? $product->get_name() : '', count($selected) === 1 ? key($selected) : null);
    } else {
        nias_spot_woo_render_course_links($ord, $licenses, $courses);
    }
}

function nias_spot_woo_shop_my_menu($links)
{
    if (class_exists('Studiare_Core') && nias_spot_opt('wcspc') === 'on') {
        unset($links['purchased-products']);
    }
    if (nias_spot_opt('wccrs') !== 'on') {
        return $links;
    }
    return array_slice($links, 0, 1, true) + array('nias-licenses' => 'لایسنس‌های من') + array_slice($links, 1, null, true);
}

function nias_spot_woo_shop_my_licenses_init()
{
    add_rewrite_endpoint('nias-licenses', EP_PAGES);
    if (!function_exists('spot_url_handler')) {
        add_rewrite_endpoint('licenses', EP_PAGES); // old links of the original plugin
    }
    // Flush once, and again whenever the rule went missing (e.g. after
    // another plugin flushed while this module was off).
    $rules = get_option('rewrite_rules');
    if (get_option('nias_spot_flush_rewrite') !== 'done2' || (is_array($rules) && strpos(implode(' ', array_keys($rules)), 'nias-licenses') === false)) {
        add_action('wp_loaded', function () {
            flush_rewrite_rules(false);
            update_option('nias_spot_flush_rewrite', 'done2');
        });
    }
}

function nias_spot_woo_shop_my_licenses_content()
{
    echo nias_spot_shortcode();
}

/* =========================================================================
 * EDD shop (frontend)
 * ===================================================================== */

function nias_spot_edd_shop_order(EDD_Payment $pay)
{
    if (intval(edd_get_payment_user_id($pay->ID)) !== get_current_user_id()) {
        return;
    }
    if (edd_get_payment_status($pay) !== 'complete') {
        return;
    }
    try {
        nias_spot_shop_success(nias_spot_edd_payment_license_request($pay));
    } catch (Exception $ex) {
        nias_spot_shop_failed($ex->getMessage());
    }
}

function nias_spot_edd_shortcode()
{
    if (!($uid = get_current_user_id()) || (($o = $_GET['spo'] ?? null) && (intval(edd_get_payment_customer_id($o)) !== $uid))) {
        return '<script type="application/javascript">window.location.href = "' . esc_url(get_home_url()) . '"</script>';
    }

    ob_start();
    if ($o) {
        nias_spot_shop_success(nias_spot_edd_payment_meta(edd_get_payment($o)), get_the_title($o), $_GET['spc'] ?? null);
    } else {
        ?>
        <div id="nias-sp_courses">
            <?php foreach (edd_get_payments(array('user' => $uid, 'output' => 'payments')) as $pay) :
                if (!empty(nias_spot_edd_payment_meta($pay)['_id'])) :
                    foreach (nias_spot_edd_payment_items($pay, true) as $d) : ?>
                        <a href="<?php echo esc_url("?spo=$pay->ID&spp={$d['id']}&spc={$d['course']}"); ?>">
                            <?php echo get_the_post_thumbnail($d['id']); ?>
                            <h2><?php echo esc_html($d['name']); ?></h2>
                        </a>
                    <?php endforeach;
                endif;
            endforeach; ?>
        </div>
        <?php
    }
    return ob_get_clean();
}

/* =========================================================================
 * Shared shop output
 * ===================================================================== */

function nias_spot_shortcode()
{
    $p = nias_spot_woo_or_edd();
    return $p === 1 ? nias_spot_woo_shortcode() : ($p === 2 ? nias_spot_edd_shortcode() : 'ووکامرس یا EDD نصب نشده است.');
}

/* =========================================================================
 * Remote JS lists (player downloads / course files) fetched server-side
 *
 * The SpotPlayer panel exposes these two lists only as JS files that assign
 * window.spotplayer_players / window.spotplayer_courses. Loading them with a
 * <script src> in the page and rendering via document.write is unreliable:
 * the block renders nothing whenever the panel is slow or unreachable, and
 * document.write is a no-op when the account page is injected over AJAX.
 * So we fetch the same URLs from PHP, pull the array out of the JS, cache it
 * and render plain HTML — no external script involved.
 * ===================================================================== */

/** Pull the balanced JSON array assigned to <var> out of a JS source string. */
function nias_spot_extract_js_array($body, $var)
{
    if (!is_string($body) || !preg_match('/' . preg_quote($var, '/') . '\s*=\s*(?=\[)/', $body, $m, PREG_OFFSET_CAPTURE)) {
        return null;
    }

    $start  = $m[0][1] + strlen($m[0][0]);
    $depth  = 0;
    $in_str = false;
    $quote  = '';
    $esc    = false;

    for ($i = $start, $len = strlen($body); $i < $len; $i++) {
        $ch = $body[$i];
        if ($in_str) {
            if ($esc) {
                $esc = false;
            } elseif ($ch === '\\') {
                $esc = true;
            } elseif ($ch === $quote) {
                $in_str = false;
            }
            continue;
        }
        if ($ch === '"' || $ch === "'") {
            $in_str = true;
            $quote  = $ch;
        } elseif ($ch === '[' || $ch === '{') {
            $depth++;
        } elseif ($ch === ']' || $ch === '}') {
            if (--$depth === 0) {
                $decoded = json_decode(substr($body, $start, $i - $start + 1), true);
                return is_array($decoded) ? $decoded : null;
            }
        }
    }
    return null;
}

/**
 * Fetch one of the panel's JS list endpoints and return the decoded array.
 * Successes are cached for $ttl; failures for 5 minutes so an unreachable
 * panel doesn't add a timeout to every single page view.
 *
 * @return array|null
 */
function nias_spot_fetch_js_array($url, $var, $cache_key, $ttl)
{
    $cached = get_transient($cache_key);
    if (is_array($cached)) {
        return $cached;
    }
    if ($cached === 'fail') {
        return null;
    }

    $response = wp_remote_get($url, array(
        'timeout'   => 15,
        'sslverify' => true, // the API key / license cookie travel in these requests
        'headers'   => array('X-WpSpot' => 'nias-' . (defined('NIAS_COURSE_VERSION') ? NIAS_COURSE_VERSION : '1')),
    ));

    $data = (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200)
        ? null
        : nias_spot_extract_js_array(wp_remote_retrieve_body($response), $var);

    if ($data === null) {
        set_transient($cache_key, 'fail', 5 * MINUTE_IN_SECONDS);
        return null;
    }

    set_transient($cache_key, $data, $ttl);
    return $data;
}

/** Message shown in place of a remote list that could not be fetched. */
function nias_spot_render_remote_fail($text, $link_url, $link_text)
{
    ?>
    <div class="nias-sp_remote-fail">
        <span><?php echo esc_html($text); ?></span>
        <a href="<?php echo esc_url($link_url); ?>" target="_blank" rel="noopener"><?php echo esc_html($link_text); ?></a>
    </div>
    <?php
}

/** Step ❶ — the player download buttons, rendered from the cached panel list. */
function nias_spot_render_players($domain, $license_id)
{
    $players = nias_spot_fetch_js_array(
        'https://' . $domain . '/player/?f=js&l=' . rawurlencode((string) $license_id),
        'spotplayer_players',
        'nias_spot_players_' . md5($domain),
        12 * HOUR_IN_SECONDS
    );

    if (!$players) {
        nias_spot_render_remote_fail(
            __('The list of player versions is not available.', 'nias-course-widget'),
            'https://' . $domain . '/player/',
            __('Download the player from the SpotPlayer site', 'nias-course-widget')
        );
        return;
    }

    foreach ($players as $p) {
        $file = isset($p['file']) ? $p['file'] : '';
        $name = isset($p['name']) ? $p['name'] : '';
        ?>
        <a target="_blank" rel="noopener"
           <?php echo $file ? 'href="' . esc_url('https://' . $domain . $file) . '"' : ''; ?>
           class="<?php echo !empty($p['disable']) ? 'disable' : ''; ?>">
            <?php if (!empty($p['image'])) : ?>
                <img alt="<?php echo esc_attr($name); ?>" src="<?php echo esc_url('https://' . $domain . $p['image']); ?>">
            <?php endif; ?>
            <b><?php echo esc_html($name); ?></b>
            <u><?php echo esc_html($file ? ($p['version'] ?? '') : __('Coming soon', 'nias-course-widget')); ?></u>
        </a>
        <?php
    }
}

/** Step ❸ — the per-lesson download list, rendered from the cached panel list. */
function nias_spot_render_download_list($burl, $icon_url)
{
    $courses = nias_spot_fetch_js_array(
        $burl . '?f=js',
        'spotplayer_courses',
        'nias_spot_courses_' . md5($burl),
        HOUR_IN_SECONDS
    );

    if (!$courses) {
        nias_spot_render_remote_fail(
            __('The course file list is not available. The player downloads the files automatically.', 'nias-course-widget'),
            $burl,
            __('Open the list in SpotPlayer', 'nias-course-widget')
        );
        return;
    }

    foreach ($courses as $c) {
        ?>
        <li>
            <h4 onclick="niasSpotToggle(this.parentNode)">
                <img src="<?php echo esc_url($icon_url); ?>" alt=""><?php echo esc_html($c['name'] ?? ''); ?>
            </h4>
            <ul>
                <?php foreach ((isset($c['items']) && is_array($c['items'])) ? $c['items'] : array() as $v) : ?>
                    <li class="nias-sp_<?php echo esc_attr($v['type'] ?? ''); ?>">
                        <a href="<?php echo esc_url($burl . ($c['_id'] ?? '') . '/' . ($v['_id'] ?? '') . '.spot'); ?>">
                            <img src="<?php echo esc_url($icon_url); ?>" alt=""><?php echo esc_html($v['name'] ?? ''); ?>
                        </a>
                    </li>
                <?php endforeach; ?>
            </ul>
        </li>
        <?php
    }
}

function nias_spot_shop_failed($err)
{
    ?>
    <div id="nias-sp_fail">
        <p><?php echo esc_html($err); ?></p>
        <button onclick="window.location.reload();"><?php echo esc_html__('Try again', 'nias-course-widget'); ?></button>
    </div>
    <?php
}

function nias_spot_shop_success($data, $product = '', $course = null)
{
    if (!$data) {
        return;
    }

    $domain   = nias_spot_opt('domain') ?: 'app.spotplayer.ir';
    $icon_url = plugin_dir_url(__FILE__) . 'arow.svg';
    $show_web = nias_spot_opt('web') === 'on';
    // "Web only" is meaningless without the web player itself; honouring a stale
    // webonly=on while web is off would hide every section and leave a blank page.
    $web_only = $show_web && nias_spot_opt('webonly') === 'on';
    ?>
    <script type="application/javascript">
        function niasSpotCopy(txt, lbl) {
            try {
                navigator.clipboard.writeText(txt).catch(function () { niasSpotCopyLegacy(txt); });
            } catch (e) { niasSpotCopyLegacy(txt); }
            finally { alert(lbl + ' به کلیپ بورد کپی شد.'); }
        }
        function niasSpotCopyLegacy(txt) {
            const el = document.createElement('textarea');
            el.value = txt; el.style.position = 'absolute'; el.style.opacity = '0';
            document.body.appendChild(el); el.select(); document.execCommand('copy'); document.body.removeChild(el);
        }
        function niasSpotToggle(el) { el.className = el.className === 'active' ? '' : 'active'; }
    </script>
    <div id="nias-sp">
        <?php if ($product) : ?><h1><?php echo esc_html($product); ?></h1><?php endif; ?>
        <div id="nias-sp-warn"><?php echo esc_html__('This course\'s content carries visible and hidden watermarks; any copying or sharing of it can be traced and will lead to legal action.', 'nias-course-widget'); ?></div>

        <?php if ($show_web) : ?>
            <div id="nias-sp-web">
                <h2><?php echo esc_html__('Watch in the web player', 'nias-course-widget'); ?></h2>
                <p><?php echo esc_html__('After activating the license in this browser, you can only watch the course on this device and browser, and one device is deducted from the license capacity.', 'nias-course-widget'); ?></p>
                <div id="spotplayer"></div>
                <script src="https://<?php echo esc_attr($domain); ?>/assets/js/app-api.js"></script>
                <script type="application/javascript">
                    (async function () {
                        (new SpotPlayer(document.getElementById('spotplayer'), '<?php echo esc_js(parse_url(get_home_url(), PHP_URL_PATH)); ?>/niasspotx'))
                            .Open('<?php echo esc_js($data['key']); ?>', <?php echo preg_match('/^[0-9a-f]{24}$/i', (string) $course) ? "'" . esc_js($course) . "'" : 'null'; ?>);
                    })();
                </script>
            </div>
        <?php endif; ?>

        <?php if (!$web_only) : ?>
            <div id="nias-sp-app">
                <h2><?php echo esc_html__('Watch in the app', 'nias-course-widget'); ?></h2>
                <p><?php echo esc_html__('First download and install the player for your operating system. Then on the add new course page enter the license key, choose the storage location and confirm the form.', 'nias-course-widget'); ?></p>

                <div id="nias-sp_players">
                    <h3><?php echo esc_html__('Download and install the player', 'nias-course-widget'); ?></h3>
                    <div>
                        <?php nias_spot_render_players($domain, $data['_id']); ?>
                    </div>
                </div>

                <div id="nias-sp_license">
                    <h3><?php echo esc_html__('Copy the key and enter it in the player', 'nias-course-widget'); ?></h3>
                    <textarea readonly><?php echo esc_textarea($data['key']); ?></textarea>
                    <button class="nias-sp_color_back" onclick="niasSpotCopy('<?php echo esc_js($data['key']); ?>', 'کلید لایسنس')"><?php echo esc_html__('Copy key', 'nias-course-widget'); ?></button>
                </div>

                <?php if (nias_spot_opt('download') === 'on') :
                    $burl = 'https://' . $domain . '/' . $data['_id'] . '/' . md5(hex2bin(substr($data['key'], 24, 64))) . '/'; ?>
                    <div id="nias-sp_videos">
                        <h3><?php echo esc_html__('Download videos', 'nias-course-widget'); ?></h3>
                        <p><?php echo esc_html__('Although the player downloads and shows the course files automatically, you can download the files separately from the links below.', 'nias-course-widget'); ?></p>
                        <ul>
                            <?php nias_spot_render_download_list($burl, $icon_url); ?>
                        </ul>
                    </div>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </div>
    <?php
}

/* =========================================================================
 * Web player cookie route + debug route
 * ===================================================================== */

function nias_spot_url_handler()
{
    $p = str_replace(parse_url(get_home_url(), PHP_URL_PATH), '', $_SERVER['REQUEST_URI']);
    $s = substr($p, 0, 9);
    if ($s === '/niasspot') {
        nias_spot_shop_x();
    }
    if (substr($p, 0, 9) === '/niasspde') {
        nias_spot_debug();
    }
}

function nias_spot_shop_x()
{
    if (substr($_SERVER['REQUEST_URI'], 0, strlen(parse_url(get_home_url(), PHP_URL_PATH) . '/niasspotx')) !== parse_url(get_home_url(), PHP_URL_PATH) . '/niasspotx') {
        return;
    }
    $cookie = isset($_COOKIE['X']) ? $_COOKIE['X'] : '';
    if ($cookie && (microtime(true) * 1000) > hexdec(substr($cookie, 24, 12))) {
        $response = wp_remote_head('https://app.spotplayer.ir/', array(
            'headers'   => array('cookie' => 'X=' . $cookie),
            'sslverify' => true, // the API key / license cookie travel in these requests
        ));
        if (!is_wp_error($response)) {
            $cookies = wp_remote_retrieve_cookies($response);
            foreach ($cookies as $c) {
                if ($c->name === 'X') {
                    setcookie('X', $c->value, time() + 9e9, '/', parse_url(get_home_url(), PHP_URL_HOST), true, false);
                }
            }
        }
    }
    die();
}

function nias_spot_debug()
{
    if (substr($_SERVER['REQUEST_URI'], 0, strlen(parse_url(get_home_url(), PHP_URL_PATH) . '/niasspdeb')) !== parse_url(get_home_url(), PHP_URL_PATH) . '/niasspdeb') {
        return;
    }
    current_user_can('administrator') or die('Access denied');
    header('Content-Type: application/json');

    if (nias_spot_woo_or_edd() === 1) {
        $o = wc_get_order($_GET['id']);
        header('Content-Disposition: attachment; filename=nias-debug-' . $o->get_id() . '.json');
        die(json_encode(array(
            'code' => nias_spot_license_code(),
            'user' => get_user_meta($o->get_user_id()),
            'data' => $o->get_data(),
            'meta' => $o->get_meta_data(),
        ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    } else {
        $p = edd_get_payment($_GET['id']);
        header('Content-Disposition: attachment; filename=nias-debug-' . $p->ID . '.json');
        die(json_encode(array(
            'code' => nias_spot_license_code(),
            'user' => get_user_meta($p->user_id),
            'data' => $p,
        ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    }
}

/* =========================================================================
 * WooCommerce data helpers
 * ===================================================================== */

/** @return WC_Product[]|string[] */
function nias_spot_course_ids($value)
{
    $ids = array();
    foreach (is_array($value) ? $value : explode(',', (string) $value) as $id) {
        $id = is_array($id) ? ($id['_id'] ?? '') : $id;
        if (is_string($id) && preg_match('/^[a-f0-9]{24}$/i', $id = trim($id))) {
            $ids[] = strtolower($id);
        }
    }
    return array_values(array_unique($ids));
}

function nias_spot_woo_order_items($ord, $products = false)
{
    $r = array();
    if ($ord) {
        foreach ($ord->get_items() as $i) {
            if (($i instanceof WC_Order_Item_Product) && (($p = $i->get_product()) instanceof WC_Product) && ($c = nias_spot_product_course($p))) {
                $products ? array_push($r, $p) : ($r = array_merge($r, nias_spot_course_ids($c)));
            }
        }
    }
    return $products ? $r : array_values(array_unique($r));
}

function nias_spot_woo_course_products(WC_Order $ord)
{
    $products = array();
    foreach (nias_spot_woo_order_items($ord, true) as $product) {
        foreach (nias_spot_course_ids(nias_spot_product_course($product)) as $cid) {
            $products[$cid] = $product;
        }
    }
    return $products;
}

function nias_spot_woo_issued_courses(WC_Order $ord, array $data)
{
    return nias_spot_course_ids($data['_nias_course_ids'] ?? $data['course'] ?? nias_spot_woo_order_items($ord));
}

function nias_spot_woo_course_licenses(WC_Order $ord)
{
    $data = nias_spot_order_meta($ord);
    $licenses = array();
    $courses = nias_spot_woo_order_items($ord);
    if (!empty($data['_id']) && !empty($data['key'])) {
        foreach (array_intersect($courses, nias_spot_woo_issued_courses($ord, $data)) as $cid) {
            $licenses[$cid] = $data;
        }
    }
    $sources = array();
    foreach ($data['_nias_course_sources'] ?? array() as $cid => $ref) {
        if (isset($licenses[$cid]) || !$ord->get_customer_id() || !in_array($cid, $courses, true)) {
            continue;
        }
        $source_id = (int) $ref['order'];
        if (!array_key_exists($source_id, $sources)) {
            $source = wc_get_order($source_id);
            $sources[$source_id] = $source && $source->get_customer_id() === $ord->get_customer_id()
                && $source->has_status(array('completed', 'processing')) ? nias_spot_order_meta($source) : array();
        }
        $license = $sources[$source_id];
        if (!empty($license['key']) && ($license['_id'] ?? '') === $ref['license']) {
            $licenses[$cid] = $license;
        }
    }
    return $licenses;
}

/** Use the API's current license settings to check access before sharing a key. */
function nias_spot_woo_reusable_courses(WC_Order $ord, array $courses)
{
    if (!$ord->get_customer_id() || nias_spot_opt('test') === 'on' || nias_spot_opt('conf_disabled') === 'on') {
        return array();
    }
    $sources = array();
    $wanted = nias_spot_woo_order_license_extras($ord, $courses);
    $page = 1;
    do {
        $orders = wc_get_orders(array(
            'customer_id' => $ord->get_customer_id(),
            'status' => array('wc-completed', 'wc-processing'),
            'exclude' => array($ord->get_id()),
            'limit' => 25,
            'paged' => $page++,
        ));
        foreach ($orders as $source) {
            $old = nias_spot_order_meta($source);
            if (empty($old['key']) || empty($old['_id']) || !empty($old['_nias_test'])) {
                continue;
            }
            $ids = array_intersect($courses, nias_spot_woo_issued_courses($source, $old));
            $ids = array_diff($ids, array_keys($sources));
            if (!$ids || !preg_match('/^[a-f0-9]{24}$/i', $old['_id'])) {
                continue;
            }
            try {
                $remote = nias_spot_request_license_get($old['_id']);
            } catch (Exception $ex) {
                continue;
            }
            if (($remote['_id'] ?? '') !== $old['_id'] || !empty($remote['test'])
                || ((int) ($remote['data']['confs'] ?? $old['data']['confs'] ?? 0) & 8)) {
                continue;
            }
            if (isset($wanted['offline']) && (int) ($remote['offline'] ?? $old['offline'] ?? -1) !== $wanted['offline']) {
                continue;
            }
            foreach ($wanted['device'] ?? array() as $platform => $cap) {
                if ((int) ($remote['device'][$platform] ?? $old['device'][$platform] ?? -1) !== $cap) {
                    continue 2;
                }
            }
            $known_courses = $remote['course'] ?? $remote['courses'] ?? null;
            $confirmed = nias_spot_course_ids($known_courses ?? array());
            $path = $remote['url'] ?? $old['url'] ?? '';
            if ($known_courses === null && is_string($path) && preg_match('~^/[a-f0-9]{24}/[a-f0-9]{32}/?$~i', $path)) {
                $domain = nias_spot_opt('domain') ?: 'dl.spotplayer.ir';
                $url = 'https://' . $domain . $path;
                $known_courses = nias_spot_fetch_js_array($url . '?f=js', 'spotplayer_courses', 'nias_spot_courses_' . md5($url), HOUR_IN_SECONDS);
            }
            if (!$confirmed) {
                $confirmed = nias_spot_course_ids($known_courses ?? $old['_nias_course_ids'] ?? array());
            }
            foreach (array_intersect($ids, $confirmed) as $cid) {
                $range = (string) ($remote['data']['limit'][$cid] ?? $old['data']['limit'][$cid] ?? '0-');
                $needed_range = (string) ($wanted['data']['limit'][$cid] ?? '0-');
                $expiry = $remote['data']['expires'][$cid] ?? $old['data']['expires'][$cid] ?? 0;
                $needed_expiry = $wanted['data']['expires'][$cid] ?? 0;
                // A relative lifetime may already have started on a prior activation.
                $expiry_ok = is_numeric($expiry) && ((int) $expiry === 0 || ((int) $needed_expiry > 100000000000
                    && (int) $expiry >= max((int) $needed_expiry, time() * 1000)));
                if ((int) $needed_expiry !== -1 && $expiry_ok && ($range === '0-' || $range === $needed_range)) {
                    $sources[$cid] = array('order' => $source->get_id(), 'license' => $old['_id']);
                }
            }
            if (count($sources) === count($courses)) {
                break 2;
            }
        }
    } while (count($orders) === 25);
    return $sources;
}

/** @throws Exception */
function nias_spot_woo_order_license_request(WC_Order $ord, $admin = false)
{
    $data = nias_spot_woo_license_data($ord);
    if (!empty($data['_id']) || !empty($data['_nias_course_sources'])) {
        return $data;
    }
    if (!count($courses = nias_spot_woo_order_items($ord))) {
        return null;
    }
    if (!$admin) {
        $status = $ord->get_status();
        if (!in_array($status, array('processing', 'completed', 'partial-payment'), true)) {
            return null;
        }
        if ($status !== 'completed' && (nias_spot_opt('completed') === 'on' || $ord->get_meta('_nias_spot_manual_status') === '1' || $ord->get_created_via() === 'admin')) {
            return null;
        }
        if ($ord->get_date_created()->getTimestamp() < (int) nias_spot_opt('time', 0)) {
            return null;
        }
    }

    global $wpdb;
    $owner = $ord->get_customer_id() ? 'customer:' . $ord->get_customer_id() : 'order:' . $ord->get_id();
    $lock = 'nias_spot_' . md5(DB_NAME . ':' . $wpdb->prefix . ':' . $owner);
    if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 2)', $lock)) !== 1) {
        throw new Exception('صدور لایسنس در حال انجام است. دوباره تلاش کنید.');
    }
    try {
        $ord->read_meta_data(true);
        $data = nias_spot_woo_license_data($ord);
        if (!empty($data['_id']) || !empty($data['_nias_course_sources'])) {
            return $data;
        }
        $sources = nias_spot_woo_reusable_courses($ord, $courses);
        $new_courses = array_values(array_diff($courses, array_keys($sources)));
        if ($new_courses) {
            $payload = array_merge(
                $data,
                nias_spot_woo_order_license_extras($ord, $new_courses),
                array('course' => $new_courses, 'payload' => strval($ord->get_id()))
            );
            $rep = nias_spot_request_license_put($payload);
            if (empty($rep['_id'])) {
                throw new Exception('999');
            }
            $data = array_merge($payload, $rep, array(
                '_nias_course_ids' => $new_courses,
                '_nias_test' => nias_spot_opt('test') === 'on',
            ));
        }
        if ($sources) {
            $data['_nias_course_sources'] = $sources;
        }
        $ord->update_meta_data('_nias_spot_data', $data);
        $ord->save_meta_data();
        if ($new_courses) {
            $id = esc_attr($data['_id']);
            $ord->add_order_note(sprintf('لایسنس با شناسه %s برای این سفارش ایجاد شد.', '<a href="https://panel.spotplayer.ir/license/edit/' . $id . '" target="_blank">' . $id . '</a>'));
        }
        if ($sources) {
            $ord->add_order_note(sprintf('دسترسی %d دوره از لایسنس‌های قبلی همین مشتری تأمین شد.', count($sources)));
        }
        return $data;
    } catch (Exception $ex) {
        $err = sprintf('خطای %s هنگام ایجاد لایسنس روی داد.', '<b>«' . $ex->getMessage() . '»</b>');
        $ord->add_order_note($err . (($ex->getCode() == 999) ? ' <a target="_blank" href="' . parse_url(get_home_url(), PHP_URL_PATH) . '/niasspdeb?id=' . $ord->get_id() . '">اطلاعات دیباگ</a>' : ''));
        nias_spot_admin_notice($err . ' <a href="' . get_edit_post_link($ord->get_id()) . '">سفارش ' . $ord->get_id() . '</a>');
        throw new Exception($err);
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}

function nias_spot_woo_license_data(WC_Order $ord) // $order name preserved for eval code
{
    $data = nias_spot_order_meta($ord); // ours, else the original plugin's (never a second license)
    if (in_array($ord->get_status(), array('auto-draft', 'draft'), true)) {
        return $data;
    }
    return $data ?: nias_spot_woo_license_data_eval($ord);
}

function nias_spot_woo_license_data_eval(?WC_Order $order) // $order & $user preserved for eval code
{
    if (!$order) {
        return null;
    }
    $user = $order->get_user();
    return @eval('return ' . nias_spot_license_code() . ';');
}

/* =========================================================================
 * EDD data helpers
 * ===================================================================== */

function nias_spot_edd_payment_items($pay, $downloads = false)
{
    $r = array();
    if ($pay) {
        foreach (edd_get_payment_meta_cart_details($pay->ID) as $i) {
            $c = nias_spot_edd_download_course($i['id']);
            if (!$downloads) {
                $r = array_merge($r, $c ?: array());
            } elseif ($i['course'] = join(',', $c ?: array())) {
                $r[] = $i;
            }
        }
    }
    return $r;
}

/** @throws Exception */
function nias_spot_edd_payment_license_request(EDD_Payment $pay, $admin = false)
{
    $data = nias_spot_edd_license_data($pay);
    if (!empty($data['_id'])) {
        return $data;
    }
    if (!count($courses = nias_spot_edd_payment_items($pay))) {
        return null;
    }
    if (!$admin && (strtotime(edd_get_payment_completed_date($pay->ID)) < (int) nias_spot_opt('time', 0))) {
        return null;
    }

    try {
        $rep = nias_spot_request_license_put(array_merge($data, array('course' => $courses, 'payload' => strval($pay->ID))));
        if (!($id = $rep['_id'] ?? null)) {
            throw new Exception('999');
        }
        $pay->update_meta('_nias_spot_data', $data = array_merge($data, $rep));
        edd_insert_payment_note($pay->ID, sprintf('لایسنس با شناسه %s برای این سفارش ایجاد شد.', '<a href="https://panel.spotplayer.ir/license/edit/' . $id . '" target="_blank">' . $id . '</a>'));
        return $data;
    } catch (Exception $ex) {
        $err = sprintf('خطای %s هنگام ایجاد لایسنس روی داد.', '<b>«' . $ex->getMessage() . '»</b>');
        edd_insert_payment_note($pay->ID, $err . (($ex->getCode() == 999) ? ' <a target="_blank" href="' . parse_url(get_home_url(), PHP_URL_PATH) . '/niasspdeb?id=' . $pay->ID . '">اطلاعات دیباگ</a>' : ''));
        nias_spot_admin_notice($err . ' <a href="' . get_edit_post_link($pay->ID) . '">سفارش ' . $pay->ID . '</a>');
        throw new Exception($err);
    }
}

function nias_spot_edd_license_data(EDD_Payment $pay)
{
    if ($data = nias_spot_edd_payment_meta($pay)) {
        return $data;
    }
    return nias_spot_edd_license_data_eval($pay);
}

function nias_spot_edd_license_data_eval(?EDD_Payment $payment) // $payment & $user preserved for eval code
{
    if (!$payment) {
        return null;
    }
    $user = get_userdata(edd_get_payment_user_id($payment->ID));
    return @eval('return ' . nias_spot_license_code() . ';');
}

/* =========================================================================
 * Assets
 * ===================================================================== */

function nias_spot_shop_css()
{
    wp_enqueue_style('nias-spot-shop', NIASADMIN_URL . '/spotplayer-shop.css', array(), NIAS_COURSE_VERSION);
    $c = nias_spot_opt('color', '#6611DD');
    if (!preg_match('/^#[0-9A-F]{6}$/i', $c)) {
        $c = '#6611DD';
    }
    wp_add_inline_style('nias-spot-shop', "#nias-sp_license > button{background:$c} #nias-sp b{color:$c} #nias-sp_players > div{background:" . nias_spot_hex2rgba($c, 0.05) . "}");
}

function nias_spot_admin_css($hook)
{
    wp_enqueue_style('nias-spot-admin', NIASADMIN_URL . '/spotplayer-admin.css', array(), NIAS_COURSE_VERSION);
    if (function_exists('nias_course_font_face_css')) {
        wp_add_inline_style('nias-spot-admin', nias_course_font_face_css());
    }
}

/* =========================================================================
 * Hook registration (only when the feature is enabled)
 * ===================================================================== */

function nias_spot_register_hooks()
{
    if (!nias_spot_enabled()) {
        return;
    }

    // Routes.
    add_action('parse_request', 'nias_spot_url_handler');

    // Assets.
    add_action('wp_enqueue_scripts', 'nias_spot_shop_css');
    add_action('admin_enqueue_scripts', 'nias_spot_admin_css');

    $platform = nias_spot_woo_or_edd();

    if ($platform === 1) {
        // The simple-product course-ID field lives in the Nias "تنظیمات اسپات پلیر"
        // metabox (see woocommerce-course/function-course.php). Variable products
        // still get a per-variation field below.
        add_action('woocommerce_product_after_variable_attributes', 'nias_spot_woo_admin_variation_panel', 10, 2);
        add_action('woocommerce_admin_process_variation_object', 'nias_spot_woo_admin_variation_update', 10, 2);

        // Order metabox.
        add_action('add_meta_boxes', 'nias_spot_woo_admin_order', 0);
        add_action('woocommerce_process_shop_order_meta', 'nias_spot_woo_admin_order_save', 50, 2);
        add_action('woocommerce_order_status_changed', 'nias_spot_woo_admin_status_changed', 10, 4);

        // Shop.
        add_action('woocommerce_order_details_before_order_table', 'nias_spot_woo_shop_order');
        add_filter('woocommerce_account_menu_items', 'nias_spot_woo_shop_my_menu', 50);
        add_action('init', 'nias_spot_woo_shop_my_licenses_init');
        add_action('woocommerce_account_nias-licenses_endpoint', 'nias_spot_woo_shop_my_licenses_content');
        // WooCommerce only routes account endpoints it knows about.
        add_filter('woocommerce_get_query_vars', function ($vars) {
            if (nias_spot_opt('wccrs') === 'on') {
                $vars['nias-licenses'] = 'nias-licenses';
            }
            return $vars;
        });
        add_filter('woocommerce_endpoint_nias-licenses_title', function () {
            return __('My licenses', 'nias-course-widget');
        });
        // Old links of the original plugin (/my-account/licenses/) → ours.
        add_action('template_redirect', function () {
            if (function_exists('spot_url_handler') || !function_exists('is_account_page') || !is_account_page()) {
                return;
            }
            $uri = isset($_SERVER['REQUEST_URI']) ? (string) wp_unslash($_SERVER['REQUEST_URI']) : '';
            if (preg_match('#/licenses/?(\?.*)?$#', $uri) && strpos($uri, 'nias-licenses') === false) {
                wp_safe_redirect(wc_get_account_endpoint_url('nias-licenses'));
                exit;
            }
        }, 5);
    } elseif ($platform === 2) {
        // EDD.
        add_action('edd_price_field', 'nias_spot_edd_admin_dl', 10, 1);
        add_action('edd_save_download', 'nias_spot_edd_admin_dl_save', 10, 2);
        add_action('edd_view_order_details_main_before', 'nias_spot_edd_admin_payment_box', 10, 1);
        add_action('edd_updated_edited_purchase', 'nias_spot_edd_admin_payment_save', 10, 1);
        add_action('edd_payment_receipt_after_table', 'nias_spot_edd_shop_order', 10, 1);
    }

    // Shortcode (both platforms).
    add_shortcode('nias_spotplayer_courses', 'nias_spot_shortcode');
}
// This file loads before WooCommerce (plugin load order is alphabetical), so
// the platform detection must run after all plugins are loaded.
add_action('plugins_loaded', 'nias_spot_register_hooks');
