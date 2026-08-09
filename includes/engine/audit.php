<?php

// SPDX-FileCopyrightText: 2026 Taibur Rahaman <https://github.com/Taibur-Rahaman>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/**
 * Agent2Wp audit log.
 *
 * DESIGN RULE: THE AUDIT TABLE MUST NOT BE WORTH STEALING.
 *
 * There is no payload column. Ability input never reaches the database in raw
 * form — not truncated, not escaped, not "probably safe". What is stored is:
 *
 *   payload_sha256   irreversible digest, proves recurrence, reveals nothing
 *   payload_bytes    size of the canonical encoding
 *   payload_summary  an ALLOWLIST-GENERATED description, built from structural
 *                    facts only; it never contains a value copied from input
 *
 * The summary is generated per action by summarize_input(). Any action without an
 * explicit summarizer gets no summary at all. This is a denylist-free design on
 * purpose: a denylist of key names ("password", "token", ...) fails the moment an
 * unexpected key appears, whereas an allowlist that copies nothing cannot leak a
 * value that was never read.
 *
 * If summarization throws for any reason, the record stores REDACTION_FAILED and
 * the event is escalated to CRITICAL. It never falls back to the original input.
 *
 * Audit is observability, not authorization. A failed audit write is logged and
 * swallowed: it must never cause an action to run that would otherwise not run,
 * and in Stage 2 it cannot, because nothing here gates anything.
 */

namespace Agent2Wp\Engine\Audit;

use Agent2Wp\Engine\Identity;
use Agent2Wp\Engine\Registry;

if (!defined('ABSPATH')) {
    exit();
}

/** Recorded intent; outcome not yet known. */
const OUTCOME_INTENT = 'intent';

/** Permitted and observed to completion. */
const OUTCOME_SUCCEEDED = 'succeeded';

/** Permitted and observed to fail. */
const OUTCOME_FAILED = 'failed';

/**
 * Permitted, but this execution path does not expose an observable outcome.
 *
 * REST ability execution and internal execution reach the permission callback but
 * not the MCP result filter, so their result is genuinely unavailable in P0. This
 * value states that honestly instead of implying success.
 */
const OUTCOME_ALLOWED_UNOBSERVED = 'allowed_unobserved';

/**
 * Gate denial outcomes.
 *
 * Each denial reason is distinct so the audit log distinguishes an administrator
 * switching an ability off from Agent2Wp not knowing what an ability does — those
 * are the same refusal to the caller but very different facts to an operator.
 */
const OUTCOME_DENIED_DISABLED = 'denied_disabled';

const OUTCOME_DENIED_DISABLED_ABILITY = 'denied_disabled_ability';

const OUTCOME_DENIED_UNCLASSIFIED = 'denied_unclassified';

const OUTCOME_DENIED_RESOLVER = 'denied_resolver';

const OUTCOME_DENIED_CAPABILITY = 'denied_capability';

const OUTCOME_DENIED_CRITICAL = 'denied_critical';

const OUTCOME_DENIED_APPROVAL_UNAVAILABLE = 'denied_approval_unavailable';

const OUTCOME_DENIED_RATE_LIMITED = 'denied_rate_limited';

const OUTCOME_DENIED_WORDPRESS_CONSTANT = 'denied_wordpress_constant';

/** Marker stored when summarization fails. Never accompanied by raw input. */
const REDACTION_FAILED = '[REDACTION_FAILED]';

/** Boundary labels for paths that do not traverse the Agent Gate. */
const BOUNDARY_ABILITY = 'ability';

const BOUNDARY_GUTENBERG_FINALIZER = 'gutenberg_finalizer';

const BOUNDARY_UPLOAD_LINK = 'upload_link';

const BOUNDARY_ADMIN_ACCESS_LINK = 'admin_access_link';

const MAX_SUMMARY_LENGTH = 255;

const MAX_ERROR_LENGTH = 500;

/**
 * Audit table name for the current site.
 */
function table_name(): string
{
    // @mago-expect lint:no-global
    /** @var \wpdb|null $wpdb */
    $wpdb = $GLOBALS['wpdb'] ?? null;
    $prefix = $wpdb === null ? 'wp_' : $wpdb->prefix;

    return $prefix . 'agent2wp_audit';
}

/**
 * Correlation id for the current request, stable across repeated calls.
 *
 * Lets the intent row written by the permission callback be matched to the
 * outcome row written after execution, and de-duplicates the repeated
 * permission checks the MCP dispatcher performs.
 */
function request_id(): string
{
    static $id = '';

    if ($id === '') {
        /** @var mixed $generated */
        $generated = function_exists('wp_generate_uuid4') ? wp_generate_uuid4() : bin2hex(random_bytes(16));
        $id = is_string($generated) ? $generated : bin2hex(random_bytes(16));
    }

    return $id;
}

/**
 * Record an event.
 *
 * @param array{
 *     action: string,
 *     risk?: string,
 *     action_state?: string,
 *     outcome?: string,
 *     boundary?: string,
 *     out_of_boundary?: bool,
 *     input?: mixed,
 *     target_type?: string|null,
 *     target_id?: int|null,
 *     verification?: string|null,
 *     error?: string|null,
 * } $event
 * @return int Insert id, or 0 when the write could not be performed.
 */
function record(array $event): int
{
    try {
        $row = build_row($event);
    } catch (\Throwable $e) {
        error_log('Agent2Wp audit: could not build the audit row: ' . $e->getMessage());

        return 0;
    }

    // @mago-expect lint:no-global
    /** @var \wpdb|null $wpdb */
    $wpdb = $GLOBALS['wpdb'] ?? null;

    if ($wpdb === null || !method_exists($wpdb, 'insert')) {
        return 0;
    }

    $inserted = $wpdb->insert(table_name(), $row);
    if ($inserted === false) {
        // Observability failure only. Never blocks or permits execution.
        error_log('Agent2Wp audit: insert failed for action ' . (string) ($row['action_id'] ?? ''));

        return 0;
    }

    return (int) $wpdb->insert_id;
}

/**
 * Record the intent to perform an action, before it runs.
 *
 * @param mixed $input
 */
function record_intent(string $action, mixed $input = null, string $outcome = OUTCOME_INTENT): int
{
    return record([
        'action' => $action,
        'input' => $input,
        'outcome' => $outcome,
        'boundary' => BOUNDARY_ABILITY,
        'out_of_boundary' => false,
    ]);
}

/**
 * Record an event on a path that does not traverse the Agent Gate.
 *
 * @param mixed $input
 */
function record_out_of_boundary(
    string $boundary,
    string $action,
    string $outcome,
    mixed $input = null,
    ?string $error = null,
): int {
    return record([
        'action' => $action,
        'input' => $input,
        'outcome' => $outcome,
        'boundary' => $boundary,
        'out_of_boundary' => true,
        'error' => $error,
    ]);
}

/**
 * Attach an outcome to a previously recorded intent row.
 */
function record_outcome(int $audit_id, string $outcome, ?string $verification = null, ?string $error = null): bool
{
    if ($audit_id <= 0) {
        return false;
    }

    // @mago-expect lint:no-global
    /** @var \wpdb|null $wpdb */
    $wpdb = $GLOBALS['wpdb'] ?? null;

    if ($wpdb === null || !method_exists($wpdb, 'update')) {
        return false;
    }

    $updated = $wpdb->update(
        table_name(),
        [
            'outcome' => $outcome,
            'verification' => $verification,
            'error' => $error === null ? null : clamp($error, limit: MAX_ERROR_LENGTH),
            'completed_at' => gmdate('Y-m-d H:i:s'),
        ],
        ['id' => $audit_id],
    );

    if ($updated === false) {
        error_log('Agent2Wp audit: outcome update failed for row ' . $audit_id);

        return false;
    }

    return true;
}

/**
 * Assemble a storable row. Never returns raw input in any field.
 *
 * @param array<string, mixed> $event
 * @return array<string, mixed>
 */
function build_row(array $event): array
{
    $action = event_string($event, key: 'action') ?? '';
    /** @var mixed $input */
    $input = $event['input'] ?? null;

    $identity = Identity\resolve();
    $described = describe_input($action, $input, event_string($event, key: 'risk'));
    $target_type = event_string($event, key: 'target_type');
    $error = event_string($event, key: 'error');

    return [
        'request_id' => request_id(),
        'created_at' => gmdate('Y-m-d H:i:s'),
        'completed_at' => null,
        'user_id' => $identity['user_id'],
        'session_ref' => $identity['session_ref'],
        'agent_label' => $identity['agent_label'],
        'identity_source' => $identity['source'],
        'action_id' => clamp($action, limit: 191),
        'action_state' => event_string($event, key: 'action_state') ?? Registry\state($action),
        'risk' => $described['risk'],
        'boundary' => event_string($event, key: 'boundary') ?? BOUNDARY_ABILITY,
        'out_of_boundary' => $event['out_of_boundary'] ?? false ? 1 : 0,
        'target_type' => $target_type === null ? null : clamp($target_type, limit: 64),
        'target_id' => is_numeric($event['target_id'] ?? null) ? (int) $event['target_id'] : null,
        'payload_sha256' => $described['sha256'],
        'payload_bytes' => $described['bytes'],
        'payload_summary' => $described['summary'],
        'outcome' => event_string($event, key: 'outcome') ?? OUTCOME_INTENT,
        'verification' => event_string($event, key: 'verification'),
        'error' => $error === null ? null : clamp($error, limit: MAX_ERROR_LENGTH),
    ];
}

/**
 * Read an optional string field from an event payload.
 *
 * @param array<string, mixed> $event
 */
function event_string(array $event, string $key): ?string
{
    /** @var mixed $value */
    $value = $event[$key] ?? null;

    return is_string($value) ? $value : null;
}

/**
 * Describe an input safely: digest, size, summary, and resulting risk.
 *
 * A failed summarization escalates the event to CRITICAL rather than guessing at
 * how sensitive the undescribable input was.
 *
 * @param mixed $input
 * @return array{sha256: string, bytes: int, summary: string, risk: string}
 */
function describe_input(string $action, mixed $input, ?string $declared_risk): array
{
    $digest = digest($input);
    $summary = safe_summary($action, $input);
    $risk = $declared_risk ?? safe_risk($action, $input);

    return [
        'sha256' => $digest['sha256'],
        'bytes' => $digest['bytes'],
        'summary' => $summary,
        'risk' => $summary === REDACTION_FAILED ? Registry\RISK_CRITICAL : $risk,
    ];
}

/**
 * Irreversible digest and size of the input.
 *
 * @param mixed $input
 * @return array{sha256: string, bytes: int}
 */
function digest(mixed $input): array
{
    if ($input === null) {
        return ['sha256' => hash('sha256', data: ''), 'bytes' => 0];
    }

    /** @var mixed $encoded */
    $encoded = null;
    try {
        $encoded = function_exists('wp_json_encode') ? wp_json_encode($input) : json_encode($input);
    } catch (\Throwable) {
        $encoded = null;
    }

    if (!is_string($encoded)) {
        // Unencodable input (resources, recursion). Hash a stable marker rather
        // than reaching for serialize(), which could embed object state.
        return ['sha256' => hash('sha256', data: '__agent2wp_unencodable__'), 'bytes' => 0];
    }

    return ['sha256' => hash('sha256', data: $encoded), 'bytes' => strlen($encoded)];
}

/**
 * Classify risk, converting any failure into CRITICAL.
 *
 * Risk classification resolves paths, which applies filters that third-party code
 * can hook. A fault there must not lose the audit record — the event is still
 * recorded, at the most severe level, rather than dropped.
 *
 * @param mixed $input
 */
function safe_risk(string $action, mixed $input): string
{
    try {
        return Registry\risk($action, $input);
    } catch (\Throwable $e) {
        error_log('Agent2Wp audit: risk classification failed for ' . $action . ': ' . $e->getMessage());

        return Registry\RISK_CRITICAL;
    }
}

/**
 * Summarize input, converting any failure into REDACTION_FAILED.
 *
 * @param mixed $input
 */
function safe_summary(string $action, mixed $input): string
{
    try {
        return clamp(summarize_input($action, $input), limit: MAX_SUMMARY_LENGTH);
    } catch (\Throwable $e) {
        error_log('Agent2Wp audit: summarization failed for ' . $action . ': ' . $e->getMessage());

        return REDACTION_FAILED;
    }
}

/**
 * Build an allowlisted, value-free description of an action's input.
 *
 * Every branch emits structural facts computed from the input. No branch copies
 * a value out of the input, which is why an unexpected secret in an unexpected
 * field cannot be leaked here.
 *
 * @param mixed $input
 */
function summarize_input(string $action, mixed $input): string
{
    if (!is_array($input)) {
        return '';
    }

    return match ($action) {
        // The code body is never described beyond its size and which WordPress
        // APIs it mentions, drawn from a fixed vocabulary.
        'agent2wp/execute-php' => summarize_php($input),
        // Only the leading subcommand words, which are command names rather than
        // arguments. "wp config set DB_PASSWORD hunter2" summarizes as "config set".
        'agent2wp/run-wp-cli' => summarize_wp_cli($input),
        'agent2wp/write-file',
        'agent2wp/edit-file',
        'agent2wp/delete-file',
        'agent2wp/read-file',
        'agent2wp/enable-file',
        'agent2wp/disable-file',
        'agent2wp/list-directory',
            => summarize_path($input),
        'agent2wp/create-post', 'agent2wp/update-post', 'agent2wp/get-post', 'agent2wp/delete-post' => summarize_post(
            $input,
        ),
        default => '',
    };
}

/**
 * @param array<array-key, mixed> $input
 */
function summarize_php(array $input): string
{
    /** @var mixed $code */
    $code = $input['code'] ?? null;
    $length = is_string($code) ? strlen($code) : 0;

    // Fixed vocabulary. Only names from this list can ever appear in the summary.
    $vocabulary = [
        'wpdb',
        'update_option',
        'delete_option',
        'wp_insert_post',
        'wp_delete_post',
        'wp_update_post',
        'wp_insert_user',
        'wp_delete_user',
        'unlink',
        'file_put_contents',
        'wp_remote_get',
        'wp_remote_post',
        'exec',
        'shell_exec',
        'eval',
    ];

    $seen = [];
    if (is_string($code)) {
        foreach ($vocabulary as $needle) {
            if (!str_contains($code, $needle)) {
                continue;
            }

            $seen[] = $needle;
        }
    }

    $summary = sprintf('php:%db', $length);

    return $seen === [] ? $summary : $summary . ' mentions:' . implode(',', array_slice($seen, offset: 0, length: 6));
}

/**
 * @param array<array-key, mixed> $input
 */
function summarize_wp_cli(array $input): string
{
    /** @var mixed $args */
    $args = $input['args'] ?? $input['command'] ?? null;

    if (is_string($args)) {
        $split = preg_split('/\s+/', trim($args));
        $args = $split === false ? [] : $split;
    }

    if (!is_array($args)) {
        return 'wp-cli';
    }

    $words = [];
    /** @var mixed $arg */
    foreach ($args as $arg) {
        if (count($words) >= 2) {
            break;
        }
        if (!is_string($arg)) {
            break;
        }
        // Stop at the first thing that is not a bare subcommand word: flags and
        // values may carry secrets and are never described.
        if (preg_match('/^[a-z][a-z0-9-]*$/', $arg) !== 1) {
            break;
        }
        $words[] = $arg;
    }

    return $words === [] ? 'wp-cli' : 'wp-cli:' . implode(' ', $words);
}

/**
 * Describe a filesystem action by its resolved location, never its contents.
 *
 * @param array<array-key, mixed> $input
 */
function summarize_path(array $input): string
{
    /** @var mixed $path */
    $path = $input['path'] ?? null;
    if (!is_string($path) || trim($path) === '') {
        return 'path:none';
    }

    $resolved = \agent2wp_resolve_path($path, must_exist: false);
    if (!is_string($resolved)) {
        return 'path:unresolvable';
    }

    $base = defined('ABSPATH') ? ABSPATH : '';
    $relative = $base !== '' && str_starts_with($resolved, $base)
        ? substr($resolved, offset: strlen($base))
        : basename($resolved);

    $extension = strtolower(pathinfo($resolved, PATHINFO_EXTENSION));

    return sprintf(
        'path:%s ext:%s%s',
        $relative,
        $extension === '' ? 'none' : $extension,
        \agent2wp_path_requires_php_sandbox($resolved) ? ' php-execution-affecting' : '',
    );
}

/**
 * @param array<array-key, mixed> $input
 */
function summarize_post(array $input): string
{
    $parts = [];

    /** @var mixed $id */
    $id = $input['post_id'] ?? $input['id'] ?? null;
    if (is_numeric($id)) {
        $parts[] = 'post:' . (int) $id;
    }

    /** @var mixed $type */
    $type = $input['post_type'] ?? null;
    // Post types are a constrained identifier space, not free text; still
    // validated rather than copied verbatim.
    if (is_string($type) && preg_match('/^[a-z0-9_-]{1,32}$/', $type) === 1) {
        $parts[] = 'type:' . $type;
    }

    /** @var mixed $status */
    $status = $input['status'] ?? $input['post_status'] ?? null;
    if (is_string($status) && preg_match('/^[a-z-]{1,20}$/', $status) === 1) {
        $parts[] = 'status:' . $status;
    }

    return $parts === [] ? 'post' : implode(' ', $parts);
}

/**
 * Trim to a byte budget without splitting a multibyte character.
 */
function clamp(string $value, int $limit): string
{
    if (strlen($value) <= $limit) {
        return $value;
    }

    return mb_strcut($value, start: 0, length: $limit);
}
