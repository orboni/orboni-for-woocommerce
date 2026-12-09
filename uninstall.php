<?php

// Deleted from the Plugins screen: the settings go (the secret key with them).
// Orders keep their notes and Orboni's session ids, which are the store's records.
defined('WP_UNINSTALL_PLUGIN') || exit;

delete_option('woocommerce_orboni_settings');

// What an interrupted request may have left, and the closes a busy one kept for a read-back.
global $wpdb;
// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- these rows are kept outside the options' cache.
$wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s OR option_name LIKE %s", $wpdb->esc_like('orboni_wc_lock_').'%', $wpdb->esc_like('orboni_wc_actions_').'%', $wpdb->esc_like('orboni_wc_close_').'%'));

if (function_exists('as_unschedule_all_actions')) {
    // By its hook alone: with a group and no arguments only checks without arguments are found, and there are none.
    as_unschedule_all_actions('orboni_wc_check_order');
    as_unschedule_all_actions('orboni_wc_close_kept');
}
