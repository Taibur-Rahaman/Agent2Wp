<?php

// SPDX-FileCopyrightText: 2026 Taibur Rahaman <https://github.com/Taibur-Rahaman>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/**
 * Agent2Wp engine module entry point.
 *
 * Stage 1 loads risk classification only. Nothing here registers hooks, and no
 * behavior changes: the registry is a pure lookup consumed by the Gate in a later
 * stage. Identity, audit, gating, policy, approvals, dry-run, and verification
 * arrive in Stages 2-5 and will be required from this same file.
 *
 * The engine depends on includes/helpers.php for path resolution and the ability
 * rules option, so it must be loaded after it.
 */

namespace Agent2Wp\Engine;

if (!defined('ABSPATH')) {
    exit();
}

require_once __DIR__ . '/registry.php';
require_once __DIR__ . '/identity.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/install.php';
require_once __DIR__ . '/resolver.php';
require_once __DIR__ . '/mode.php';
require_once __DIR__ . '/gate.php';
require_once __DIR__ . '/../admin/audit-page.php';

// Schema and one-time option initialization. Runs on admin requests only: it is
// idempotent and cheap (a single option read once the version stamp matches), and
// front-end requests have no reason to migrate.
add_action('admin_init', __NAMESPACE__ . '\\Install\\maybe_install');
add_action('admin_menu', __NAMESPACE__ . '\\AuditPage\\register_menu', priority: 12);

// Execution safe mode is loud by design: if ability identity cannot be resolved,
// every invocation is denied and the administrator is told why.
add_action('admin_notices', __NAMESPACE__ . '\\render_safe_mode_notice');
add_action('network_admin_notices', __NAMESPACE__ . '\\render_safe_mode_notice');

/**
 * Warn that Agent2Wp ability execution has been disabled.
 */
function render_safe_mode_notice(): void
{
    if (!\agent2wp_current_user_can_manage() || Resolver\self_test_passes()) {
        return;
    }

    wp_admin_notice(
        esc_html__(
            'Agent2Wp has disabled all ability execution. It can no longer reliably identify which ability is being invoked, so it cannot apply risk classification or security policy, and fails closed rather than running without them. This usually follows a WordPress core update; please report it with your WordPress version.',
            domain: 'agent2wp',
        ),
        ['type' => 'error', 'dismissible' => false],
    );
}
