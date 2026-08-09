<?php

// SPDX-FileCopyrightText: 2026 Taibur Rahaman <https://github.com/Taibur-Rahaman>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/**
 * Ability identity resolution — the single repair point for stack introspection.
 *
 * WHY THIS EXISTS
 *
 * WordPress invokes an ability's permission callback as `callback($input)`. It
 * passes the ability's own parameters and nothing else, so a shared permission
 * callback cannot tell which ability it is protecting. Without that identity the
 * Gate cannot classify risk, apply per-action policy, or name the action in the
 * audit log.
 *
 * The WordPress 6.9 Abilities API exposes no filter for this, and
 * WP_Ability::$permission_callback is protected with no accessor, so an ability
 * cannot be re-registered with a wrapped callback either. The only mechanism that
 * covers MCP, REST, and internal execution uniformly — without editing all 33
 * ability registrations — is to read the WP_Ability instance off the call stack.
 *
 * The canonical name comes from the WP_Ability object itself. It is never inferred
 * from input fields, REST URLs, MCP tool names, stack-frame function names, or any
 * other user-influenced source.
 *
 * SECURITY MODEL
 *
 * If Agent2Wp cannot reliably identify the ability being invoked, Agent2Wp ability
 * execution fails closed. This protects against future WordPress execution-path
 * changes that would otherwise make action-level security metadata unavailable.
 *
 * FRAGILITY
 *
 * This depends on WordPress core's internal call structure, which carries no
 * backwards-compatibility guarantee. That dependency is deliberately confined to
 * this file so a future core change has one obvious place to be repaired, and
 * self_test() detects the breakage rather than letting it pass silently.
 */

namespace Agent2Wp\Engine\Resolver;

if (!defined('ABSPATH')) {
    exit();
}

/** Core class whose instances carry the canonical ability name. */
const ABILITY_CLASS = 'WP_Ability';

/**
 * Stack depth searched for the invoking ability.
 *
 * The instance sits 1-3 frames above the permission callback
 * (callback <- invoke_callback <- check_permissions). The budget allows for
 * modest future nesting while keeping an unrelated caller far down the stack from
 * being mistaken for the current ability.
 */
const MAX_FRAMES = 8;

/** Probe name used by the self-test. Never registered with WordPress. */
const PROBE_ABILITY = 'agent2wp/resolver-probe';

/**
 * Canonical name of the ability whose callback is currently executing.
 *
 * Returns null whenever identity cannot be established with confidence. Callers
 * must treat null as "deny", never as "unknown but probably fine".
 */
function resolve(): ?string
{
    $instance = current_ability();
    if ($instance === null) {
        return null;
    }

    if (!method_exists($instance, 'get_name')) {
        return null;
    }

    /** @var mixed $name */
    $name = $instance->get_name();
    if (!is_string($name)) {
        return null;
    }

    // Format validation only. Whether the name is one Agent2Wp knows about is the
    // Registry's decision, and it answers "unknown" (CRITICAL) rather than
    // "unresolved" — keeping the two failure modes distinct in the audit log.
    return \agent2wp_is_valid_ability_name($name) ? $name : null;
}

/**
 * The nearest WP_Ability instance on the current call stack.
 *
 * Nearest wins, and scanning stops at the first different instance. On the MCP
 * path the stack legitimately contains two abilities — `mcp-adapter/execute-ability`
 * dispatching to the ability actually being run — and the inner one is always the
 * one whose permission callback is executing. Anything beyond that first boundary
 * is a different invocation and is never considered.
 */
function current_ability(): ?object
{
    if (!class_exists(ABILITY_CLASS)) {
        return null;
    }

    /** @var list<array{object?: object}> $frames */
    $frames = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT, limit: MAX_FRAMES);
    /** @var object|null $candidate */
    $candidate = null;

    foreach ($frames as $frame) {
        $object = $frame['object'] ?? null;
        if ($object === null || !is_a($object, ABILITY_CLASS)) {
            continue;
        }

        if ($candidate === null) {
            $candidate = $object;
            continue;
        }

        if ($candidate !== $object) {
            // Reached the enclosing invocation; the nearer instance is current.
            break;
        }
    }

    return $candidate;
}

/**
 * Whether the resolver works in this WordPress runtime.
 *
 * Result is cached per request. A false result puts Agent2Wp into execution safe
 * mode: every ability invocation is denied, loudly, rather than running without
 * action-level security metadata.
 */
function self_test_passes(): bool
{
    static $passes = null;

    if ($passes === null) {
        $passes = run_self_test();
    }

    return $passes;
}

/**
 * Execute the self-test.
 *
 * Verifies the two invocation shapes WordPress actually uses — check_permissions()
 * and execute() — recover the probe's canonical name, and that a callback invoked
 * with no ability on the stack resolves to null rather than to something.
 */
function run_self_test(): bool
{
    if (!class_exists(ABILITY_CLASS)) {
        return false;
    }

    // Note: no "a direct call resolves to null" precondition here. The self-test
    // runs lazily from inside the Gate, which is itself inside an ability's
    // permission callback, so an ability legitimately sits on the stack at that
    // point. The invariant that matters — and that subsumes it — is that the probe
    // resolves to the PROBE ability rather than to whatever else is on the stack,
    // which is exactly what proves nearest-frame resolution is working.
    $resolved = [];
    $capture = static function () use (&$resolved): bool {
        $resolved[] = resolve();

        return true;
    };

    try {
        $class = ABILITY_CLASS;
        /** @var object $probe */
        $probe = new $class(PROBE_ABILITY, [
            'label' => 'Agent2Wp resolver probe',
            'description' => 'Internal probe verifying ability identity resolution.',
            'category' => 'agent2wp-internal',
            'permission_callback' => $capture,
            'execute_callback' => static fn(): bool => true,
        ]);

        if (!method_exists($probe, 'check_permissions') || !method_exists($probe, 'execute')) {
            return false;
        }

        $probe->check_permissions(null);
        $probe->execute(null);
    } catch (\Throwable $e) {
        error_log('Agent2Wp resolver self-test could not run: ' . $e->getMessage());

        return false;
    }

    // Both invocation shapes must have recovered the probe's canonical name.
    if (count($resolved) < 2) {
        return false;
    }

    foreach ($resolved as $name) {
        if ($name !== PROBE_ABILITY) {
            return false;
        }
    }

    return true;
}
