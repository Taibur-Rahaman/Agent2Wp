<?php

// SPDX-FileCopyrightText: 2026 Taibur Rahaman <https://github.com/Taibur-Rahaman>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/**
 * Engine mode.
 *
 * Developer Mode is NOT "no security". It is the existing WordPress authorization
 * model operating through the Gate, with classification, rate limiting, safety
 * checks and audit added on top.
 *
 * Managed Mode adds policy and approval requirements. Its infrastructure exists
 * here so the Gate has a real decision point, but the policy and approval engines
 * land in Stage 4. Until they do, Managed Mode denies anything that would need
 * them rather than fabricating an approved result.
 *
 * The mode is read from the option Stage 2 persisted at install. It is never
 * inferred from the environment, never derived from agent2wp_looks_like_production(),
 * and never taken from a request parameter — an agent cannot talk its way into a
 * different mode.
 */

namespace Agent2Wp\Engine\Mode;

use Agent2Wp\Engine\Install;

if (!defined('ABSPATH')) {
    exit();
}

const DEVELOPER = 'developer';

const MANAGED = 'managed';

/**
 * Optional wp-config override, for recovering a site whose stored mode is wrong.
 *
 * wp-config.php sits outside the filesystem base directory and outside the
 * sandbox, so an agent cannot write it.
 */
const OVERRIDE_CONSTANT = 'AGENT2WP_ENGINE_MODE';

/**
 * The active mode.
 *
 * An unrecognised stored value falls back to Developer: the stored option is
 * operator configuration, and an unreadable one must not silently promote a site
 * into a mode whose enforcement machinery is not finished.
 */
function current(): string
{
    if (defined(OVERRIDE_CONSTANT)) {
        /** @var mixed $override */
        $override = constant(OVERRIDE_CONSTANT);
        if (is_string($override) && is_valid($override)) {
            return $override;
        }
    }

    $stored = Install\mode();

    return is_valid($stored) ? $stored : DEVELOPER;
}

/**
 * Whether a mode name is one this release implements.
 */
function is_valid(string $mode): bool
{
    return in_array($mode, [DEVELOPER, MANAGED], strict: true);
}

/**
 * Whether Managed Mode is active.
 */
function is_managed(): bool
{
    return current() === MANAGED;
}
