<?php

// SPDX-FileCopyrightText: 2026 Taibur Rahaman <https://github.com/Taibur-Rahaman>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/**
 * Read-only audit log viewer.
 *
 * Strictly read-only by design: no replay, execute, retry, approve, delete, or
 * any other mutation. The page renders stored columns only — and since the audit
 * table has no payload column, there is no raw request data available to render
 * even by mistake.
 */

namespace Agent2Wp\Engine\AuditPage;

use Agent2Wp\Engine\Audit;

if (!defined('ABSPATH')) {
    exit();
}

const PAGE_SLUG = 'agent2wp-audit';

const PER_PAGE = 50;

/**
 * Register the audit sub-page under the Agent2Wp menu.
 */
function register_menu(): void
{
    add_submenu_page(
        parent_slug: 'agent2wp-connect',
        page_title: __('Audit Log', domain: 'agent2wp'),
        menu_title: __('Audit Log', domain: 'agent2wp'),
        capability: \agent2wp_manage_capability(),
        menu_slug: PAGE_SLUG,
        callback: __NAMESPACE__ . '\\render',
    );
}

/**
 * Fetch the most recent audit rows.
 *
 * @return list<array<string, mixed>>
 */
function recent_rows(int $limit = PER_PAGE): array
{
    // @mago-expect lint:no-global
    /** @var \wpdb|null $wpdb */
    $wpdb = $GLOBALS['wpdb'] ?? null;

    if ($wpdb === null || !method_exists($wpdb, 'get_results')) {
        return [];
    }

    $table = Audit\table_name();
    $limit = max(1, min(200, $limit));

    // No user-supplied value reaches this query: the table name comes from
    // $wpdb->prefix and the limit is an int clamped to 1..200 above, so there is
    // nothing for prepare() to escape.
    /** @var mixed $rows */
    $rows = $wpdb->get_results(sprintf('SELECT * FROM %s ORDER BY id DESC LIMIT %d', $table, $limit), \ARRAY_A);

    if (!is_array($rows)) {
        return [];
    }

    /** @var list<array<string, mixed>> */
    return array_values(array_filter($rows, callback: 'is_array'));
}

/**
 * Render the audit page.
 */
function render(): void
{
    if (!\agent2wp_current_user_can_manage()) {
        wp_die(esc_html__('You do not have permission to view the Agent2Wp audit log.', domain: 'agent2wp'));
    }

    $rows = recent_rows();

    echo '<div class="wrap agent2wp-audit">';
    echo '<h1>' . esc_html__('Agent2Wp Audit Log', domain: 'agent2wp') . '</h1>';

    echo
        '<p class="description">'
            . esc_html__(
                'Every Agent2Wp ability invocation is recorded here, together with events on execution paths that sit outside the Agent Gate. Request payloads are never stored: each row carries a digest and an allowlisted summary only.',
                domain: 'agent2wp',
            )
            . '</p>'
    ;

    if ($rows === []) {
        echo '<p>' . esc_html__('No audit events recorded yet.', domain: 'agent2wp') . '</p>';
        echo '</div>';
        return;
    }

    echo '<table class="widefat striped">';
    echo '<thead><tr>';
    foreach ([
        __('Time (UTC)', domain: 'agent2wp'),
        __('Action', domain: 'agent2wp'),
        __('Risk', domain: 'agent2wp'),
        __('Outcome', domain: 'agent2wp'),
        __('Boundary', domain: 'agent2wp'),
        __('Identity', domain: 'agent2wp'),
        __('Summary', domain: 'agent2wp'),
    ] as $heading) {
        echo '<th scope="col">' . esc_html($heading) . '</th>';
    }
    echo '</tr></thead><tbody>';

    foreach ($rows as $row) {
        render_row($row);
    }

    echo '</tbody></table>';
    echo '</div>';
}

/**
 * Render a single audit row. Every value is escaped on output.
 *
 * @param array<string, mixed> $row
 */
function render_row(array $row): void
{
    $out_of_boundary = (int) column($row, key: 'out_of_boundary') === 1;

    echo '<tr>';
    echo '<td>' . esc_html(column($row, key: 'created_at')) . '</td>';
    echo '<td><code>' . esc_html(column($row, key: 'action_id')) . '</code></td>';
    echo '<td>' . esc_html(column($row, key: 'risk')) . '</td>';
    echo '<td>' . esc_html(column($row, key: 'outcome')) . '</td>';

    echo '<td>';
    echo esc_html(column($row, key: 'boundary'));
    if ($out_of_boundary) {
        echo ' <strong>' . esc_html__('(outside Gate)', domain: 'agent2wp') . '</strong>';
    }
    echo '</td>';

    echo '<td>';
    echo esc_html(column($row, key: 'identity_source'));
    $label = column($row, key: 'agent_label');
    if ($label !== '') {
        echo ' — ' . esc_html($label);
    }
    echo '</td>';

    echo '<td><code>' . esc_html(column($row, key: 'payload_summary')) . '</code></td>';
    echo '</tr>';
}

/**
 * Read a column as a string, tolerating missing or non-scalar values.
 *
 * @param array<string, mixed> $row
 */
function column(array $row, string $key): string
{
    /** @var mixed $value */
    $value = $row[$key] ?? '';

    return is_scalar($value) ? (string) $value : '';
}
