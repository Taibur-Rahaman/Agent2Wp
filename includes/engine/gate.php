<?php

// SPDX-FileCopyrightText: 2026 Taibur Rahaman <https://github.com/Taibur-Rahaman>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/**
 * The Agent2Wp execution Gate.
 *
 * Reached from agent2wp_permission_callback(), which WordPress invokes from
 * WP_Ability::check_permissions() on every ability invocation — MCP, REST
 * (/wp-abilities/v1/.../run), and internal $ability->execute() alike.
 *
 * Decision order, highest authority first:
 *
 *   SYSTEM SAFETY     safe mode, enabled state, ability identity, classification,
 *                     WordPress file-modification constants, capability
 *   BUSINESS POLICY   policy engine (Stage 4)
 *   USER INSTRUCTION  approval grants (Stage 4), persisted mode
 *   AGENT REQUEST     the invocation itself, which decides nothing
 *
 * A lower layer can only ever narrow the decision. Nothing an agent supplies —
 * input fields, a dry_run flag, tool metadata — participates in authorization.
 *
 * WHAT THE GATE DOES NOT PROTECT, by design and documented elsewhere:
 *   - PHP already persisted to wp-content/agent2wp-sandbox/, which
 *     sandbox-loader.php executes on every request
 *   - the Gutenberg finalizer REST routes (audit-only in P0)
 *   - the upload-link and admin-access-link token endpoints (audit-only in P0)
 */

namespace Agent2Wp\Engine\Gate;

use Agent2Wp\Engine\Audit;
use Agent2Wp\Engine\Mode;
use Agent2Wp\Engine\Registry;
use Agent2Wp\Engine\Resolver;

if (!defined('ABSPATH')) {
    exit();
}

/**
 * Sliding rate-limit windows, in seconds, and their allowances per user.
 *
 * Deliberately minimal: a transient-backed counter, sized for the smallest thing
 * consistent with the approved design. It is a resource control, never an
 * authorization mechanism — it can only ever deny a request that everything above
 * it already allowed.
 */
const RATE_WINDOW_SECONDS = 300;

const RATE_LIMITS = [
    Registry\RISK_CRITICAL => 10,
    Registry\RISK_HIGH => 60,
];

/**
 * Abilities blocked when WordPress is configured to forbid file modification.
 *
 * DISALLOW_FILE_EDIT and DISALLOW_FILE_MODS are operator directives that predate
 * Agent2Wp. The Gate honours them; it does not replace the write-time checks that
 * each ability already performs.
 */
const FILE_MODIFICATION_ABILITIES = [
    'agent2wp/write-file',
    'agent2wp/edit-file',
    'agent2wp/delete-file',
    'agent2wp/enable-file',
    'agent2wp/disable-file',
];

/**
 * Authorize an ability invocation.
 *
 * @param mixed $input The ability's own input, used only for path-sensitive
 *                     classification. It never influences authorization.
 * @return bool|\WP_Error True to allow; WP_Error to deny.
 */
function check(mixed $input = null): bool|\WP_Error
{
    // --- SYSTEM SAFETY -------------------------------------------------------

    // If the identity mechanism is broken, Agent2Wp cannot establish what is being
    // invoked, so nothing may be invoked. See includes/engine/resolver.php.
    if (!Resolver\self_test_passes()) {
        return deny(
            code: 'agent2wp_safe_mode',
            message: __(
                'Agent2Wp ability execution is disabled: the plugin cannot reliably identify which ability is being invoked.',
                domain: 'agent2wp',
            ),
            event: [
                'action' => '',
                'outcome' => Audit\OUTCOME_DENIED_RESOLVER,
            ],
        );
    }

    if (!\agent2wp_is_enabled()) {
        return deny(
            code: 'agent2wp_disabled',
            message: __('Agent2Wp AI Abilities are disabled.', domain: 'agent2wp'),
            event: [
                'action' => '',
                'outcome' => Audit\OUTCOME_DENIED_DISABLED,
            ],
        );
    }

    $action = Resolver\resolve();
    if ($action === null) {
        return deny(
            code: 'agent2wp_unresolved_action',
            message: __(
                'Agent2Wp could not identify the ability being invoked, so the request was denied.',
                domain: 'agent2wp',
            ),
            event: [
                'action' => '',
                'outcome' => Audit\OUTCOME_DENIED_RESOLVER,
            ],
        );
    }

    // Classification. Any failure here is CRITICAL by construction; the Registry
    // has no permissive default. `disabled` and `unknown` stay distinguishable.
    $state = safe_state($action);
    if ($state === Registry\STATE_DISABLED) {
        return deny(
            code: 'agent2wp_ability_disabled',
            message: __('This ability has been disabled in the Agent2Wp Abilities Hub.', domain: 'agent2wp'),
            event: [
                'action' => $action,
                'outcome' => Audit\OUTCOME_DENIED_DISABLED_ABILITY,
            ],
        );
    }

    if ($state !== Registry\STATE_CLASSIFIED) {
        return deny(
            code: 'agent2wp_unclassified_action',
            message: __(
                'Agent2Wp has no risk classification for this ability, so the request was denied.',
                domain: 'agent2wp',
            ),
            event: [
                'action' => $action,
                'outcome' => Audit\OUTCOME_DENIED_UNCLASSIFIED,
                'input' => $input,
            ],
        );
    }

    $risk = safe_risk($action, $input);

    if (blocks_file_modification() && in_array($action, FILE_MODIFICATION_ABILITIES, strict: true)) {
        return deny(
            code: 'agent2wp_file_modification_disallowed',
            message: __(
                'This site sets DISALLOW_FILE_EDIT or DISALLOW_FILE_MODS, so file-modifying abilities are unavailable.',
                domain: 'agent2wp',
            ),
            event: [
                'action' => $action,
                'outcome' => Audit\OUTCOME_DENIED_WORDPRESS_CONSTANT,
                'input' => $input,
            ],
        );
    }

    // WordPress capability. Unchanged from the pre-Gate behavior: the Gate adds
    // checks around this one, it never substitutes for it.
    if (!\agent2wp_current_user_can_manage()) {
        return deny(
            code: 'agent2wp_insufficient_capability',
            message: __('You do not have permission to run Agent2Wp abilities.', domain: 'agent2wp'),
            event: [
                'action' => $action,
                'outcome' => Audit\OUTCOME_DENIED_CAPABILITY,
                'input' => $input,
            ],
        );
    }

    // --- BUSINESS POLICY / USER INSTRUCTION ----------------------------------

    $mode_decision = mode_decision($action, $risk);
    if ($mode_decision instanceof \WP_Error) {
        return $mode_decision;
    }

    // --- RESOURCE CONTROL ----------------------------------------------------

    $rate_decision = rate_limit_decision($action, $risk, $input);
    if ($rate_decision instanceof \WP_Error) {
        return $rate_decision;
    }

    // --- ALLOW ---------------------------------------------------------------
    //
    // Recorded as allowed_unobserved, not succeeded: the Gate authorizes, it does
    // not observe the result. The executor that can complete this row arrives in
    // Stage 5. Nothing here may ever be reported as success.
    Audit\record([
        'action' => $action,
        'input' => $input,
        'risk' => $risk,
        'action_state' => $state,
        'outcome' => Audit\OUTCOME_ALLOWED_UNOBSERVED,
        'boundary' => Audit\BOUNDARY_ABILITY,
        'out_of_boundary' => false,
    ]);

    return true;
}

/**
 * Apply the active mode.
 *
 * Developer Mode adds no additional restriction beyond everything above — that is
 * what makes it behaviourally equivalent to the pre-Gate authorization model.
 *
 * Managed Mode requires policy and approval machinery that Stage 4 delivers. Until
 * then it denies HIGH and CRITICAL rather than inventing an approved result.
 */
function mode_decision(string $action, string $risk): bool|\WP_Error
{
    if (!Mode\is_managed()) {
        return true;
    }

    if ($risk === Registry\RISK_CRITICAL) {
        return deny(
            code: 'agent2wp_critical_blocked',
            message: __(
                'Managed Mode blocks critical-risk abilities. Enable this ability explicitly for this site to use it.',
                domain: 'agent2wp',
            ),
            event: [
                'action' => $action,
                'outcome' => Audit\OUTCOME_DENIED_CRITICAL,
                'input' => null,
            ],
        );
    }

    if ($risk === Registry\RISK_HIGH) {
        return deny(
            code: 'agent2wp_approval_unavailable',
            message: __(
                'Managed Mode requires approval for high-risk abilities, and the approval workflow is not available in this release.',
                domain: 'agent2wp',
            ),
            event: [
                'action' => $action,
                'outcome' => Audit\OUTCOME_DENIED_APPROVAL_UNAVAILABLE,
                'input' => null,
            ],
        );
    }

    return true;
}

/**
 * Sliding-window rate limit, keyed on the WordPress user and the risk tier.
 *
 * Keyed on user rather than session so that reconnecting an MCP client cannot
 * reset an allowance. Only HIGH and CRITICAL are limited.
 *
 * Fails closed on uncertainty: with no transient API there is no way to know how
 * much has already been spent, so the limited tiers are denied.
 *
 * @param mixed $input
 */
function rate_limit_decision(string $action, string $risk, mixed $input): bool|\WP_Error
{
    $allowance = RATE_LIMITS[$risk] ?? null;
    if ($allowance === null) {
        return true;
    }

    if (!function_exists('get_transient') || !function_exists('set_transient')) {
        return deny(
            code: 'agent2wp_rate_limit_unavailable',
            message: __(
                'Agent2Wp cannot track rate limits on this site, so higher-risk abilities are unavailable.',
                domain: 'agent2wp',
            ),
            event: [
                'action' => $action,
                'outcome' => Audit\OUTCOME_DENIED_RATE_LIMITED,
                'input' => $input,
            ],
        );
    }

    $key = rate_limit_key($risk);
    /** @var mixed $used */
    $used = get_transient($key);
    $count = is_numeric($used) ? (int) $used : 0;

    if ($count >= $allowance) {
        return deny(
            code: 'agent2wp_rate_limited',
            message: sprintf(
                /* translators: 1: risk level, 2: window length in seconds */
                __('Too many %1$s-risk Agent2Wp requests. Try again in up to %2$d seconds.', domain: 'agent2wp'),
                $risk,
                RATE_WINDOW_SECONDS,
            ),
            event: [
                'action' => $action,
                'outcome' => Audit\OUTCOME_DENIED_RATE_LIMITED,
                'input' => $input,
            ],
        );
    }

    set_transient($key, $count + 1, RATE_WINDOW_SECONDS);

    return true;
}

/**
 * Transient key for the current user's allowance in a risk tier.
 */
function rate_limit_key(string $risk): string
{
    $user_id = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;

    return 'agent2wp_rate_' . strtolower($risk) . '_' . $user_id;
}

/**
 * Whether WordPress is configured to forbid file modification.
 */
function blocks_file_modification(): bool
{
    return (
        defined('DISALLOW_FILE_EDIT')
        && constant('DISALLOW_FILE_EDIT') === true
        || defined('DISALLOW_FILE_MODS')
        && constant('DISALLOW_FILE_MODS') === true
    );
}

/**
 * Registry state, failing closed if classification raises.
 */
function safe_state(string $action): string
{
    try {
        return Registry\state($action);
    } catch (\Throwable $e) {
        error_log('Agent2Wp gate: classification state failed for ' . $action . ': ' . $e->getMessage());

        return Registry\STATE_UNKNOWN;
    }
}

/**
 * Registry risk, failing closed if classification raises.
 *
 * @param mixed $input
 */
function safe_risk(string $action, mixed $input): string
{
    try {
        return Registry\risk($action, $input);
    } catch (\Throwable $e) {
        error_log('Agent2Wp gate: risk classification failed for ' . $action . ': ' . $e->getMessage());

        return Registry\RISK_CRITICAL;
    }
}

/**
 * Record a denial and return the error the caller should surface.
 *
 * Every denial is audited before it is returned, so a refusal is as visible as an
 * allowance.
 *
 * @param array<string, mixed> $event Audit context: action, outcome, input, risk.
 */
function deny(string $code, string $message, array $event): \WP_Error
{
    Audit\record([
        'action' => is_string($event['action'] ?? null) ? $event['action'] : '',
        'input' => $event['input'] ?? null,
        'risk' => is_string($event['risk'] ?? null) ? $event['risk'] : Registry\RISK_CRITICAL,
        'outcome' => is_string($event['outcome'] ?? null) ? $event['outcome'] : Audit\OUTCOME_DENIED_RESOLVER,
        'boundary' => Audit\BOUNDARY_ABILITY,
        'out_of_boundary' => false,
        'error' => $code,
    ]);

    return new \WP_Error($code, $message, ['status' => 403]);
}
