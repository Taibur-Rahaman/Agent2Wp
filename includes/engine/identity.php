<?php

// SPDX-FileCopyrightText: 2026 Taibur Rahaman <https://github.com/Taibur-Rahaman>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/**
 * Who is acting: WordPress user plus, where trustworthy, the MCP agent session.
 *
 * Identity is never invented. There are exactly three sources, and the weakest
 * honest one is used:
 *
 *   mcp_session   an Mcp-Session-Id header that the bundled MCP Adapter's own
 *                 SessionManager confirms belongs to the current user
 *   wp_user_only  an authenticated WordPress user with no trustworthy MCP session
 *                 (this is what REST ability execution and wp-admin produce)
 *   unknown       no authenticated user at all
 *
 * No authentication material is returned or persisted. The session identifier is
 * reduced to an irreversible reference before it can reach the audit record — see
 * session_reference().
 */

namespace Agent2Wp\Engine\Identity;

if (!defined('ABSPATH')) {
    exit();
}

const SOURCE_MCP_SESSION = 'mcp_session';

const SOURCE_WP_USER_ONLY = 'wp_user_only';

const SOURCE_UNKNOWN = 'unknown';

/** Header the MCP Adapter's HTTP transport reads the session identifier from. */
const SESSION_HEADER = 'Mcp-Session-Id';

/** Fully-qualified SessionManager shipped with the bundled MCP Adapter. */
const SESSION_MANAGER_CLASS = 'WP\\MCP\\Transport\\Infrastructure\\SessionManager';

/** Maximum stored length of an agent label; client-supplied, so it is bounded. */
const MAX_AGENT_LABEL_LENGTH = 100;

/**
 * Resolve the acting identity for the current request.
 *
 * @return array{user_id: int, session_ref: string|null, agent_label: string|null, source: string}
 */
function resolve(): array
{
    $user_id = function_exists('get_current_user_id') ? (int) get_current_user_id() : 0;

    if ($user_id <= 0) {
        return [
            'user_id' => 0,
            'session_ref' => null,
            'agent_label' => null,
            'source' => SOURCE_UNKNOWN,
        ];
    }

    $session_id = request_session_id();
    if ($session_id === '' || !session_is_valid($user_id, $session_id)) {
        // An authenticated user with no trustworthy session. Never guess at an
        // agent identity here: REST ability execution legitimately lands in this
        // branch and must be recorded as exactly what it is.
        return [
            'user_id' => $user_id,
            'session_ref' => null,
            'agent_label' => null,
            'source' => SOURCE_WP_USER_ONLY,
        ];
    }

    return [
        'user_id' => $user_id,
        'session_ref' => session_reference($session_id),
        'agent_label' => agent_label($user_id, $session_id),
        'source' => SOURCE_MCP_SESSION,
    ];
}

/**
 * Raw Mcp-Session-Id from the current request, or an empty string.
 *
 * The value is used only to consult SessionManager and to derive an irreversible
 * reference; it is never returned to callers or stored.
 */
function request_session_id(): string
{
    $key = 'HTTP_' . strtoupper(str_replace(search: '-', replace: '_', subject: SESSION_HEADER));
    $raw = $_SERVER[$key] ?? null;

    if (!is_string($raw)) {
        return '';
    }

    // Session identifiers are UUIDs (SessionManager uses wp_generate_uuid4()).
    // Anything else is not a session this code should act on.
    $candidate = trim($raw);

    return preg_match('/^[0-9a-fA-F-]{16,64}$/', $candidate) === 1 ? $candidate : '';
}

/**
 * Whether the bundled MCP Adapter confirms this session belongs to this user.
 *
 * Returns false when the adapter is unavailable: an unverifiable session must
 * never be reported as verified.
 */
function session_is_valid(int $user_id, string $session_id): bool
{
    if (!class_exists(SESSION_MANAGER_CLASS)) {
        return false;
    }

    try {
        // Called dynamically so the bundled adapter stays an optional dependency.
        return [SESSION_MANAGER_CLASS, 'validate_session']($user_id, $session_id) === true;
    } catch (\Throwable) {
        return false;
    }
}

/**
 * Client name the agent reported during the MCP initialize handshake.
 *
 * Client-supplied and therefore untrusted: it is bounded and stripped of control
 * characters before being handed to the audit writer, which escapes on output.
 */
function agent_label(int $user_id, string $session_id): ?string
{
    if (!class_exists(SESSION_MANAGER_CLASS)) {
        return null;
    }

    try {
        /** @var mixed $session */
        $session = [SESSION_MANAGER_CLASS, 'get_session']($user_id, $session_id);
    } catch (\Throwable) {
        return null;
    }

    if (!is_array($session)) {
        return null;
    }

    /** @var mixed $params */
    $params = $session['client_params'] ?? null;
    if (!is_array($params)) {
        return null;
    }

    /** @var mixed $name */
    $name = $params['client_name'] ?? null;
    if (!is_string($name) || trim($name) === '') {
        return null;
    }

    $clean = preg_replace('/[\x00-\x1F\x7F]/u', replacement: '', subject: $name);
    if (!is_string($clean) || trim($clean) === '') {
        return null;
    }

    return mb_substr(trim($clean), start: 0, length: MAX_AGENT_LABEL_LENGTH);
}

/**
 * Irreversible correlation handle for a session identifier.
 *
 * The raw Mcp-Session-Id is treated as authentication-adjacent material and is
 * never persisted. A truncated SHA-256 keeps rows from the same agent session
 * correlatable without storing anything replayable.
 */
function session_reference(string $session_id): string
{
    return substr(hash('sha256', data: $session_id), offset: 0, length: 16);
}
