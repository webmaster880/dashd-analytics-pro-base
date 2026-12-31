<?php
/** Explicit, network-scoped publication policy for analytical sources. */
if (!defined('ABSPATH')) exit;

function dashd_public_source_keys() {
    $grants = dashd_data_option('dashd_public_sources', []);
    if (!is_array($grants)) return [];
    $registered = dashd_api_get_allowed_source_map();
    $keys = [];
    foreach ($grants as $source => $id) {
        // A deleted/recreated source must not inherit the old publication grant.
        if ((is_string($source) || is_int($source)) && is_int($id) && $id > 0 && ($registered[$source] ?? null) === $id) $keys[] = (string) $source;
    }
    return $keys;
}

function dashd_source_preview_nonce() {
    return current_user_can('manage_options') && dashd_can_manage_shared_data()
        ? wp_create_nonce('dashd_private_source_preview') : '';
}

function dashd_api_can_preview_sources(array $query) {
    $nonce = $query['source_preview_nonce'] ?? '';
    return is_string($nonce) && $nonce !== ''
        && current_user_can('manage_options') && dashd_can_manage_shared_data()
        && (bool) wp_verify_nonce($nonce, 'dashd_private_source_preview');
}

function dashd_set_source_publication($source, $publish) {
    if (!current_user_can('manage_options') || !dashd_can_manage_shared_data()) {
        return new WP_Error('forbidden', __('Access denied.', 'dashd-analytics-pro'));
    }
    $source = dashd_normalize_source_key((string) $source);
    if ($source === '' || !isset(dashd_api_get_allowed_source_map()[$source])) {
        return new WP_Error('invalid_source', __('Unknown source.', 'dashd-analytics-pro'));
    }
    // Serialize policy edits so a concurrent grant cannot restore a revoked source.
    if (!dashd_network_sync_lock()) {
        return new WP_Error('busy', __('A data operation is running. Please try again.', 'dashd-analytics-pro'));
    }
    try {
        $registered = dashd_api_get_allowed_source_map();
        if (!isset($registered[$source])) return new WP_Error('invalid_source', __('Unknown source.', 'dashd-analytics-pro'));
        $grants = [];
        foreach (dashd_public_source_keys() as $key) $grants[$key] = $registered[$key];
        unset($grants[$source]);
        if ($publish) $grants[$source] = $registered[$source];
        ksort($grants);
        dashd_update_data_option('dashd_public_sources', $grants);
        if (dashd_data_option('dashd_public_sources', []) !== $grants) {
            return new WP_Error('save_failed', __('Could not save publication settings.', 'dashd-analytics-pro'));
        }
        dashd_clear_all_caches();
        return true;
    } finally {
        dashd_network_sync_unlock();
    }
}

function dashd_set_sources_publication(array $public_sources) {
    if (!current_user_can('manage_options') || !dashd_can_manage_shared_data()) {
        return new WP_Error('forbidden', __('Access denied.', 'dashd-analytics-pro'));
    }
    if (!dashd_network_sync_lock()) {
        return new WP_Error('busy', __('A data operation is running. Please try again.', 'dashd-analytics-pro'));
    }
    try {
        $registered = dashd_api_get_allowed_source_map();
        $grants = [];
        foreach ($public_sources as $raw_source) {
            if (!is_scalar($raw_source)) continue;
            $source = dashd_normalize_source_key((string) $raw_source);
            if ($source !== '' && isset($registered[$source])) {
                $grants[$source] = $registered[$source];
            }
        }
        ksort($grants);
        dashd_update_data_option('dashd_public_sources', $grants);
        if (dashd_data_option('dashd_public_sources', []) !== $grants) {
            return new WP_Error('save_failed', __('Could not save publication settings.', 'dashd-analytics-pro'));
        }
        dashd_clear_all_caches();
        $public_keys = array_map('strval', array_keys($grants));
        $private_keys = array_values(array_diff(array_map('strval', array_keys($registered)), $public_keys));
        return [
            'public' => $public_keys,
            'private' => $private_keys,
        ];
    } finally {
        dashd_network_sync_unlock();
    }
}
