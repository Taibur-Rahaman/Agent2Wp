<?php

// SPDX-FileCopyrightText: 2026 Taibur Rahaman <https://github.com/Taibur-Rahaman>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Agent2Wp\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;

use function Agent2Wp\Engine\Identity\request_session_id;
use function Agent2Wp\Engine\Identity\resolve;
use function Agent2Wp\Engine\Identity\session_reference;

use const Agent2Wp\Engine\Identity\SOURCE_MCP_SESSION;
use const Agent2Wp\Engine\Identity\SOURCE_UNKNOWN;
use const Agent2Wp\Engine\Identity\SOURCE_WP_USER_ONLY;

/**
 * Identity resolution.
 *
 * Identity is never fabricated: a session that cannot be verified against the
 * bundled MCP Adapter's SessionManager degrades to wp_user_only, and an
 * unauthenticated request degrades to unknown.
 */
final class IdentityTest extends TestCase
{
    private const SESSION_ID = '3f2504e0-4f89-11d3-9a0c-0305e82c3301';

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        \agent2wp_test_reset_options();

        unset($_SERVER['HTTP_MCP_SESSION_ID']);
        $GLOBALS['agent2wp_test_current_user_id'] = 0;
    }

    protected function tearDown(): void
    {
        unset($_SERVER['HTTP_MCP_SESSION_ID']);
        $GLOBALS['agent2wp_test_current_user_id'] = 0;
        \agent2wp_test_reset_options();
        Monkey\tearDown();
        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // 1. Valid MCP session
    // -------------------------------------------------------------------------

    public function test_valid_mcp_session_resolves_to_mcp_session_identity(): void
    {
        $this->givenUser(7);
        $this->givenSessionHeader(self::SESSION_ID);
        $this->givenStoredSessions(7, [
            self::SESSION_ID => [
                'created_at' => time(),
                'last_activity' => time(),
                'client_params' => ['client_name' => 'Claude Desktop'],
            ],
        ]);

        $identity = resolve();

        self::assertSame(SOURCE_MCP_SESSION, $identity['source']);
        self::assertSame(7, $identity['user_id']);
        self::assertSame('Claude Desktop', $identity['agent_label']);
        self::assertNotNull($identity['session_ref']);
    }

    /**
     * The raw session identifier is treated as authentication-adjacent material.
     * Only an irreversible reference is exposed.
     */
    public function test_raw_session_id_is_never_returned(): void
    {
        $this->givenUser(7);
        $this->givenSessionHeader(self::SESSION_ID);
        $this->givenStoredSessions(7, [
            self::SESSION_ID => ['created_at' => time(), 'last_activity' => time(), 'client_params' => []],
        ]);

        $identity = resolve();

        self::assertStringNotContainsString(self::SESSION_ID, (string) json_encode($identity));
        self::assertSame(16, strlen((string) $identity['session_ref']));
        self::assertSame(session_reference(self::SESSION_ID), $identity['session_ref']);
    }

    public function test_session_reference_is_stable_and_irreversible(): void
    {
        self::assertSame(session_reference(self::SESSION_ID), session_reference(self::SESSION_ID));
        self::assertNotSame(session_reference(self::SESSION_ID), session_reference('other-session-id'));
        self::assertStringNotContainsString('3f2504e0', session_reference(self::SESSION_ID));
    }

    // -------------------------------------------------------------------------
    // 2. Missing MCP session  /  4. REST user-only identity
    // -------------------------------------------------------------------------

    public function test_missing_session_header_resolves_to_wp_user_only(): void
    {
        $this->givenUser(7);

        $identity = resolve();

        self::assertSame(SOURCE_WP_USER_ONLY, $identity['source']);
        self::assertSame(7, $identity['user_id']);
        self::assertNull($identity['session_ref']);
        self::assertNull($identity['agent_label']);
    }

    /**
     * REST ability execution carries no Mcp-Session-Id, so it lands here. This is
     * the identity recorded for the /wp-abilities/v1/.../run path.
     */
    public function test_rest_ability_execution_identity_is_wp_user_only(): void
    {
        $this->givenUser(42);

        self::assertSame(SOURCE_WP_USER_ONLY, resolve()['source']);
    }

    // -------------------------------------------------------------------------
    // 3. Invalid / unavailable session
    // -------------------------------------------------------------------------

    public function test_unverifiable_session_degrades_to_wp_user_only(): void
    {
        $this->givenUser(7);
        $this->givenSessionHeader(self::SESSION_ID);
        // No sessions stored for this user: SessionManager cannot confirm it.
        $this->givenStoredSessions(7, []);

        $identity = resolve();

        self::assertSame(SOURCE_WP_USER_ONLY, $identity['source'], 'an unverified session must never be trusted');
        self::assertNull($identity['session_ref']);
    }

    public function test_expired_session_degrades_to_wp_user_only(): void
    {
        $this->givenUser(7);
        $this->givenSessionHeader(self::SESSION_ID);
        $this->givenStoredSessions(7, [
            self::SESSION_ID => [
                'created_at' => 1,
                // Far outside any inactivity window.
                'last_activity' => 1,
                'client_params' => ['client_name' => 'Stale Client'],
            ],
        ]);

        self::assertSame(SOURCE_WP_USER_ONLY, resolve()['source']);
    }

    /**
     * @dataProvider malformedSessionHeaderProvider
     */
    public function test_malformed_session_header_is_ignored(string $header): void
    {
        $this->givenUser(7);
        $this->givenSessionHeader($header);

        self::assertSame('', request_session_id(), 'malformed header must not be treated as a session id');
        self::assertSame(SOURCE_WP_USER_ONLY, resolve()['source']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function malformedSessionHeaderProvider(): array
    {
        return [
            'empty' => [''],
            'too short' => ['abc'],
            'sql-ish' => ["' OR 1=1 --"],
            'path traversal' => ['../../etc/passwd'],
            'script' => ['<script>alert(1)</script>'],
            'oversized' => [str_repeat('a', 300)],
        ];
    }

    // -------------------------------------------------------------------------
    // 5. Unknown fallback
    // -------------------------------------------------------------------------

    public function test_unauthenticated_request_resolves_to_unknown(): void
    {
        $GLOBALS['agent2wp_test_current_user_id'] = 0;

        $identity = resolve();

        self::assertSame(SOURCE_UNKNOWN, $identity['source']);
        self::assertSame(0, $identity['user_id']);
        self::assertNull($identity['session_ref']);
        self::assertNull($identity['agent_label']);
    }

    public function test_unauthenticated_request_with_a_session_header_is_still_unknown(): void
    {
        $GLOBALS['agent2wp_test_current_user_id'] = 0;
        $this->givenSessionHeader(self::SESSION_ID);

        self::assertSame(SOURCE_UNKNOWN, resolve()['source'], 'a header alone can never establish identity');
    }

    // -------------------------------------------------------------------------
    // Agent label hygiene — client-supplied and therefore bounded
    // -------------------------------------------------------------------------

    public function test_agent_label_is_bounded_and_stripped_of_control_characters(): void
    {
        $this->givenUser(7);
        $this->givenSessionHeader(self::SESSION_ID);
        $this->givenStoredSessions(7, [
            self::SESSION_ID => [
                'created_at' => time(),
                'last_activity' => time(),
                'client_params' => ['client_name' => "Evil\x00Client\n" . str_repeat('x', 400)],
            ],
        ]);

        $label = (string) resolve()['agent_label'];

        self::assertLessThanOrEqual(100, mb_strlen($label));
        self::assertStringNotContainsString("\x00", $label);
        self::assertStringNotContainsString("\n", $label);
    }

    public function test_missing_client_name_yields_a_null_label(): void
    {
        $this->givenUser(7);
        $this->givenSessionHeader(self::SESSION_ID);
        $this->givenStoredSessions(7, [
            self::SESSION_ID => ['created_at' => time(), 'last_activity' => time(), 'client_params' => []],
        ]);

        self::assertNull(resolve()['agent_label']);
    }

    // -------------------------------------------------------------------------

    private function givenUser(int $user_id): void
    {
        $GLOBALS['agent2wp_test_current_user_id'] = $user_id;
    }

    private function givenSessionHeader(string $value): void
    {
        $_SERVER['HTTP_MCP_SESSION_ID'] = $value;
    }

    /**
     * @param array<string, mixed> $sessions
     */
    private function givenStoredSessions(int $user_id, array $sessions): void
    {
        Functions\when('get_user_meta')->justReturn($sessions);
        Functions\when('update_user_meta')->justReturn(true);
    }
}
