<?php

// SPDX-FileCopyrightText: 2026 Taibur Rahaman <https://github.com/Taibur-Rahaman>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/**
 * Engine installation and upgrade.
 *
 * Owns exactly three things: the audit table schema, the one-time explicit mode
 * initialization, and the version stamp that says both have been done.
 *
 * Idempotent by construction. Repeated runs must not duplicate data, reset
 * options, overwrite configuration, or alter behavior — dbDelta is inherently
 * idempotent, and the mode is written only when the option is genuinely absent.
 *
 * MODE POLICY: existing installations are initialized to Developer, always.
 * agent2wp_looks_like_production() is deliberately NOT consulted here. Managed
 * mode is not the default in this release, and the mode is persisted explicitly
 * so it is never re-inferred on a later request.
 */

namespace Agent2Wp\Engine\Install;

use Agent2Wp\Engine\Audit;

if (!defined('ABSPATH')) {
    exit();
}

const VERSION_OPTION = 'agent2wp_engine_version';

const MODE_OPTION = 'agent2wp_engine_mode';

/** Bump when the schema below changes so dbDelta runs again. */
const SCHEMA_VERSION = '1';

const MODE_DEVELOPER = 'developer';

/**
 * Run installation when the stored version does not match the current one.
 */
function maybe_install(): void
{
    if (get_option(VERSION_OPTION, default_value: '') === SCHEMA_VERSION) {
        return;
    }

    install();
}

/**
 * Create or update the schema and initialize options. Safe to call repeatedly.
 */
function install(): void
{
    create_audit_table();
    initialize_mode();

    update_option(VERSION_OPTION, SCHEMA_VERSION, autoload: false);
}

/**
 * Create or migrate the audit table.
 *
 * There is deliberately no payload column: raw ability input has nowhere to be
 * stored. See includes/engine/audit.php.
 */
function create_audit_table(): void
{
    // @mago-expect lint:no-global
    /** @var \wpdb|null $wpdb */
    $wpdb = $GLOBALS['wpdb'] ?? null;

    if ($wpdb === null) {
        return;
    }

    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    $table = Audit\table_name();
    $charset_collate = method_exists($wpdb, 'get_charset_collate') ? $wpdb->get_charset_collate() : '';

    $sql = "CREATE TABLE {$table} (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        request_id char(36) NOT NULL DEFAULT '',
        created_at datetime NOT NULL,
        completed_at datetime DEFAULT NULL,
        user_id bigint(20) unsigned NOT NULL DEFAULT 0,
        session_ref varchar(16) DEFAULT NULL,
        agent_label varchar(100) DEFAULT NULL,
        identity_source varchar(20) NOT NULL DEFAULT 'unknown',
        action_id varchar(191) NOT NULL DEFAULT '',
        action_state varchar(20) NOT NULL DEFAULT 'unknown',
        risk varchar(16) NOT NULL DEFAULT 'CRITICAL',
        boundary varchar(32) NOT NULL DEFAULT 'ability',
        out_of_boundary tinyint(1) NOT NULL DEFAULT 0,
        target_type varchar(64) DEFAULT NULL,
        target_id bigint(20) unsigned DEFAULT NULL,
        payload_sha256 char(64) NOT NULL DEFAULT '',
        payload_bytes int(10) unsigned NOT NULL DEFAULT 0,
        payload_summary varchar(255) NOT NULL DEFAULT '',
        outcome varchar(24) NOT NULL DEFAULT 'intent',
        verification varchar(24) DEFAULT NULL,
        error text DEFAULT NULL,
        PRIMARY KEY  (id),
        KEY created_at (created_at),
        KEY action_created (action_id, created_at),
        KEY user_created (user_id, created_at),
        KEY request (request_id)
    ) {$charset_collate};";

    dbDelta($sql);
}

/**
 * Write the engine mode exactly once, and only when it has never been set.
 *
 * Using add_option() rather than update_option() is the guarantee: an existing
 * value — including one an administrator chose — is never overwritten.
 */
function initialize_mode(): void
{
    if (get_option(MODE_OPTION, default_value: null) !== null) {
        return;
    }

    add_option(MODE_OPTION, MODE_DEVELOPER, autoload: false);
}

/**
 * Current engine mode. Persisted, never re-inferred from the environment.
 *
 * Stage 2 records this for context only; nothing enforces it yet.
 */
function mode(): string
{
    /** @var mixed $mode */
    $mode = get_option(MODE_OPTION, default_value: MODE_DEVELOPER);

    return is_string($mode) && $mode !== '' ? $mode : MODE_DEVELOPER;
}
