<?php

// SPDX-FileCopyrightText: 2026 Taibur Rahaman <https://github.com/Taibur-Rahaman>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/**
 * Agent2Wp risk classification.
 *
 * THIS IS NOT A SECOND ABILITY REGISTRY.
 *
 * WordPress owns the registry of abilities (`wp_get_abilities()`), and
 * `agent2wp_get_ability_rules()` owns the administratively-disabled overlay that
 * the Abilities Hub writes. This file adds exactly one thing on top of those two
 * canonical sources: a risk classification per ability name. It never enumerates,
 * registers, unregisters, or caches abilities itself.
 *
 * It is also not an enforcement layer. Nothing here denies anything — the Gate
 * (Stage 3) consumes these classifications. The existing write-time protections
 * remain authoritative and unchanged:
 *
 *   - agent2wp_resolve_path()                base-directory confinement
 *   - agent2wp_check_php_execution_sandbox() PHP sandbox boundary
 *   - agent2wp_reject_final_path_symlink()   symlink rejection
 *   - agent2wp_validate_sandbox_path()       sandbox confinement
 *   - agent2wp_permission_callback()         authorization
 *
 * Classification is deliberately pessimistic: anything this file cannot classify
 * with certainty is CRITICAL.
 */

namespace Agent2Wp\Engine\Registry;

if (!defined('ABSPATH')) {
    exit();
}

const RISK_LOW = 'LOW';

const RISK_MEDIUM = 'MEDIUM';

const RISK_HIGH = 'HIGH';

const RISK_CRITICAL = 'CRITICAL';

/** The ability is present in the classification table below. */
const STATE_CLASSIFIED = 'classified';

/** An administrator switched the ability off in the Abilities Hub. */
const STATE_DISABLED = 'disabled';

/** Registered somewhere, but Agent2Wp has no classification for it. */
const STATE_UNKNOWN = 'unknown';

/**
 * Dynamic ability family registered per Skill by includes/skills/prompts.php.
 *
 * These are prompt-mode readers of Skill content, so they classify LOW. The slug
 * suffix is validated rather than trusted, so an arbitrary name cannot inherit
 * the family's low risk by prefix alone.
 */
const DYNAMIC_SKILL_PROMPT_PREFIX = 'agent2wp/skill-prompt-';

/**
 * Abilities whose risk depends on the resolved target path rather than the action alone.
 *
 * A write to wp-content/agent2wp-sandbox/x.php is not the same act as a write to
 * notes.txt: the first one establishes code that sandbox-loader.php executes on
 * every subsequent request, outside the Gate entirely.
 */
const PATH_SENSITIVE_ABILITIES = ['agent2wp/write-file', 'agent2wp/edit-file', 'agent2wp/enable-file'];

/**
 * Meta-abilities registered by the bundled MCP Adapter rather than by Agent2Wp.
 *
 * They carry their own permission callbacks and never route through
 * agent2wp_permission_callback(), so the Gate is not consulted for them and they
 * are intentionally absent from the classification table. Asking this registry
 * about one yields STATE_UNKNOWN / RISK_CRITICAL, which is the fail-closed answer.
 * `mcp-adapter/execute-ability` is a dispatcher: the inner ability it invokes is
 * classified and gated on its own.
 */
const VENDOR_OWNED_ABILITIES = ['mcp-adapter/execute-ability', 'mcp-adapter/get-ability-info'];

/**
 * Base risk for every ability Agent2Wp registers.
 *
 * There is no default. An ability missing from this table is STATE_UNKNOWN and
 * classifies CRITICAL — adding an ability without classifying it is a test
 * failure, not a silent LOW.
 *
 * @return array<string, string>
 */
function risk_table(): array
{
    return [
        // --- Reads -----------------------------------------------------------
        'agent2wp/get-post' => RISK_LOW,
        'agent2wp/list-posts' => RISK_LOW,
        'agent2wp/read-file' => RISK_LOW,
        'agent2wp/list-directory' => RISK_LOW,
        'agent2wp/get-wp-cli-job' => RISK_LOW,
        'agent2wp/skill-get' => RISK_LOW,
        'agent2wp/gutenberg-get-content' => RISK_LOW,
        'agent2wp/gutenberg-get-pending-batch' => RISK_LOW,
        'agent2wp/gutenberg-list-pending-batches' => RISK_LOW,
        'agent2wp/gutenberg-get-finalizer-runtime' => RISK_LOW,
        'agent2wp/gutenberg-get-finalization-url' => RISK_LOW,
        'mcp-adapter/discover-abilities' => RISK_LOW,

        // --- Reversible or staged writes -------------------------------------
        // Gutenberg queue entries are proposals; nothing reaches post_content
        // until the finalizer commits them.
        'agent2wp/create-post' => RISK_MEDIUM,
        'agent2wp/gutenberg-create-pending-batch' => RISK_MEDIUM,
        'agent2wp/gutenberg-add-pending-change' => RISK_MEDIUM,
        'agent2wp/gutenberg-delete-pending-change' => RISK_MEDIUM,
        'agent2wp/gutenberg-delete-pending-batch' => RISK_MEDIUM,
        'agent2wp/skill-write' => RISK_MEDIUM,
        'agent2wp/skill-edit' => RISK_MEDIUM,
        'agent2wp/skill-delete' => RISK_MEDIUM,

        // --- Live mutations and capability grants ----------------------------
        'agent2wp/update-post' => RISK_HIGH,
        'agent2wp/gutenberg-write-content' => RISK_HIGH,
        // Releases a queued batch for commit to live content.
        'agent2wp/gutenberg-enable-batch-finalization' => RISK_HIGH,
        // Mints an HMAC-signed token that permits an upload outside the Gate.
        'agent2wp/create-upload-link' => RISK_HIGH,
        'agent2wp/disable-file' => RISK_HIGH,

        // Path-sensitive: HIGH here, raised to CRITICAL by effective_path_risk()
        // when the resolved target can affect PHP execution.
        'agent2wp/write-file' => RISK_HIGH,
        'agent2wp/edit-file' => RISK_HIGH,
        'agent2wp/enable-file' => RISK_HIGH,

        // --- Unconditional CRITICAL ------------------------------------------
        'agent2wp/execute-php' => RISK_CRITICAL,
        'agent2wp/run-wp-cli' => RISK_CRITICAL,
        'agent2wp/delete-file' => RISK_CRITICAL,
        'agent2wp/delete-post' => RISK_CRITICAL,
        // Mints a one-time wp-admin session that then operates outside the Gate.
        'agent2wp/create-admin-access-link' => RISK_CRITICAL,
    ];
}

/**
 * Whether a name belongs to the dynamic per-Skill prompt family.
 */
function is_dynamic_skill_prompt(string $ability_name): bool
{
    if (!str_starts_with($ability_name, DYNAMIC_SKILL_PROMPT_PREFIX)) {
        return false;
    }

    $slug = substr($ability_name, strlen(DYNAMIC_SKILL_PROMPT_PREFIX));

    return $slug !== '' && preg_match('/^[a-z0-9-]+$/', $slug) === 1;
}

/**
 * Whether Agent2Wp has a classification for this ability name.
 */
function is_classified(string $ability_name): bool
{
    return array_key_exists($ability_name, risk_table()) || is_dynamic_skill_prompt($ability_name);
}

/**
 * Whether the ability's risk depends on its resolved target path.
 */
function is_path_sensitive(string $ability_name): bool
{
    return in_array($ability_name, PATH_SENSITIVE_ABILITIES, strict: true);
}

/**
 * Resolve the administrative state of an ability name.
 *
 * `disabled` and `unknown` are deliberately distinct: the first is a deliberate
 * administrator choice that can be undone in the Abilities Hub, the second means
 * Agent2Wp does not know what the ability does. Both are denied by the Gate, but
 * they are never reported as the same condition.
 *
 * Reads the same rules option the Abilities Hub writes; it does not keep its own copy.
 */
function state(string $ability_name): string
{
    if (!\agent2wp_is_valid_ability_name($ability_name)) {
        return STATE_UNKNOWN;
    }

    // Hub-protected abilities (mcp-adapter/*) cannot be disabled, matching
    // agent2wp_apply_ability_policy_rule().
    if (!\agent2wp_ability_is_hub_protected($ability_name)) {
        $rules = \agent2wp_get_ability_rules();
        if ($rules[$ability_name]['disabled'] ?? false) {
            return STATE_DISABLED;
        }
    }

    return is_classified($ability_name) ? STATE_CLASSIFIED : STATE_UNKNOWN;
}

/**
 * Classify the risk of invoking an ability with the given input.
 *
 * Fail-closed in every uncertain case: an unclassified ability, a malformed name,
 * a missing path argument, or a path that cannot be resolved all yield CRITICAL.
 *
 * @param mixed $input The ability input, when available. Path-sensitive abilities
 *                     need it; everything else ignores it.
 */
function risk(string $ability_name, mixed $input = null): string
{
    if (!is_classified($ability_name)) {
        return RISK_CRITICAL;
    }

    if (is_dynamic_skill_prompt($ability_name)) {
        return RISK_LOW;
    }

    if (is_path_sensitive($ability_name)) {
        return effective_path_risk($input, risk_table()[$ability_name]);
    }

    return risk_table()[$ability_name];
}

/**
 * Risk of a filesystem action, derived from the resolved target path.
 *
 * Deliberately reuses agent2wp_resolve_path() — the very function the ability
 * itself calls — so classification and execution can never disagree about what
 * path is being addressed. No normalization, decoding, or traversal handling is
 * reimplemented here.
 *
 * Resolution uses must_exist: false because classification has to work before a
 * file exists (write-file) and because a missing file must never lower the risk.
 *
 * @param mixed  $input     The ability input; a 'path' string is expected.
 * @param string $base_risk Risk to apply when the target cannot affect PHP execution.
 */
function effective_path_risk(mixed $input, string $base_risk): string
{
    if (!is_array($input)) {
        return RISK_CRITICAL;
    }

    /** @var mixed $path */
    $path = $input['path'] ?? null;
    if (!is_string($path) || trim($path) === '') {
        return RISK_CRITICAL;
    }

    $resolved = \agent2wp_resolve_path($path, must_exist: false);
    if (!is_string($resolved)) {
        // Outside the base directory, or otherwise unresolvable. Never downgrade.
        return RISK_CRITICAL;
    }

    return \agent2wp_path_requires_php_sandbox(effective_execution_path($resolved)) ? RISK_CRITICAL : $base_risk;
}

/**
 * Strip a trailing ".disabled" so classification sees the path that would execute.
 *
 * agent2wp_path_requires_php_sandbox() tests the file extension, and
 * "foo.php.disabled" has the extension "disabled". Since agent2wp_enable_file()
 * renames such a file back to "foo.php" — at which point sandbox-loader.php will
 * execute it — the suffix must not be allowed to disguise a PHP write as an
 * ordinary one.
 */
function effective_execution_path(string $resolved): string
{
    return \agent2wp_is_disabled_file($resolved)
        ? substr($resolved, offset: 0, length: -strlen('.disabled'))
        : $resolved;
}

/**
 * Full classification for an ability invocation.
 *
 * @param mixed $input The ability input, when available.
 * @return array{ability: string, state: string, risk: string, path_sensitive: bool}
 */
function descriptor(string $ability_name, mixed $input = null): array
{
    return [
        'ability' => $ability_name,
        'state' => state($ability_name),
        'risk' => risk($ability_name, $input),
        'path_sensitive' => is_path_sensitive($ability_name),
    ];
}
