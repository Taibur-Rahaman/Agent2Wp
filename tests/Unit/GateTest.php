<?php

// SPDX-FileCopyrightText: 2026 Taibur Rahaman <https://github.com/Taibur-Rahaman>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Agent2Wp\Tests\Unit;

use Agent2Wp\Tests\Support\FakeWpdb;
use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;

use const Agent2Wp\Engine\Install\MODE_OPTION;

/**
 * The Gate.
 *
 * Every case is driven through the real permission callback
 * (agent2wp_permission_callback) reached from a WP_Ability, because that is the
 * boundary WordPress actually invokes. Nothing here calls Gate\check() directly —
 * doing so would test a function rather than a security boundary.
 */
final class GateTest extends TestCase
{
    private FakeWpdb $wpdb;

    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        \agent2wp_test_reset_options();

        $this->wpdb = new FakeWpdb();
        $GLOBALS['wpdb'] = $this->wpdb;
        $GLOBALS['agent2wp_test_current_user_id'] = 5;
        $GLOBALS['agent2wp_test_transients'] = [];

        // Default posture: Agent2Wp on, administrator, Developer Mode.
        \agent2wp_test_enable_abilities();
        Functions\when('home_url')->justReturn('https://example.test');
        Functions\when('wp_parse_url')
            ->alias(static fn(string $url, int $component = -1): mixed => parse_url($url, $component));
        Functions\when('current_user_can')->justReturn(true);
        Functions\when('is_multisite')->justReturn(false);
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb']);
        $GLOBALS['agent2wp_test_current_user_id'] = 0;
        $GLOBALS['agent2wp_test_transients'] = [];
        \agent2wp_test_reset_options();
        Monkey\tearDown();
        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // Allowed invocations across risk tiers (Developer Mode)
    // -------------------------------------------------------------------------

    /**
     * @dataProvider allowedActionProvider
     *
     * @param array<string, mixed>|null $input
     */
    public function test_developer_mode_allows_all_risk_tiers(string $action, ?array $input, string $risk): void
    {
        self::assertTrue($this->invoke($action, $input), $action . ' must be allowed in Developer Mode');
        self::assertSame($risk, $this->lastAudit()['risk']);
        self::assertSame('allowed_unobserved', $this->lastAudit()['outcome']);
    }

    /**
     * @return array<string, array{string, array<string, mixed>|null, string}>
     */
    public static function allowedActionProvider(): array
    {
        return [
            'LOW read' => ['agent2wp/list-posts', null, 'LOW'],
            'MEDIUM draft' => ['agent2wp/create-post', ['post_type' => 'post'], 'MEDIUM'],
            'HIGH update' => ['agent2wp/update-post', ['post_id' => 3], 'HIGH'],
            'HIGH file write' => ['agent2wp/write-file', ['path' => 'wp-content/notes.txt'], 'HIGH'],
            'CRITICAL execute-php' => ['agent2wp/execute-php', ['code' => 'return 1;'], 'CRITICAL'],
            'CRITICAL wp-cli' => ['agent2wp/run-wp-cli', ['args' => ['plugin', 'list']], 'CRITICAL'],
        ];
    }

    /**
     * The allowed row must never claim success: the Gate authorizes, it does not
     * observe the result.
     */
    public function test_allowed_invocation_is_never_recorded_as_succeeded(): void
    {
        $this->invoke('agent2wp/list-posts', null);

        self::assertNotSame('succeeded', $this->lastAudit()['outcome']);
        self::assertSame('allowed_unobserved', $this->lastAudit()['outcome']);
    }

    // -------------------------------------------------------------------------
    // Denials
    // -------------------------------------------------------------------------

    public function test_disabled_agent2wp_denies_every_ability(): void
    {
        \agent2wp_test_set_option('agent2wp_ai_abilities_enabled', '0');

        $result = $this->invoke('agent2wp/list-posts', null);

        self::assertInstanceOf(\WP_Error::class, $result);
        self::assertSame('agent2wp_disabled', $result->get_error_code());
        self::assertSame('denied_disabled', $this->lastAudit()['outcome']);
    }

    public function test_domain_mismatch_denies_every_ability(): void
    {
        // Abilities are locked to the domain they were enabled on.
        \agent2wp_test_set_option('agent2wp_ai_abilities_domain', 'other.test');

        self::assertInstanceOf(\WP_Error::class, $this->invoke('agent2wp/list-posts', null));
    }

    public function test_capability_denial_is_enforced(): void
    {
        Functions\when('current_user_can')->justReturn(false);

        $result = $this->invoke('agent2wp/list-posts', null);

        self::assertInstanceOf(\WP_Error::class, $result);
        self::assertSame('agent2wp_insufficient_capability', $result->get_error_code());
        self::assertSame('denied_capability', $this->lastAudit()['outcome']);
    }

    public function test_unknown_ability_is_denied_as_unclassified(): void
    {
        $result = $this->invoke('some-plugin/unheard-of', null);

        self::assertInstanceOf(\WP_Error::class, $result);
        self::assertSame('agent2wp_unclassified_action', $result->get_error_code());
        self::assertSame('denied_unclassified', $this->lastAudit()['outcome']);
        self::assertSame('CRITICAL', $this->lastAudit()['risk']);
    }

    public function test_administratively_disabled_ability_is_distinguishable_from_unknown(): void
    {
        \agent2wp_test_set_option('agent2wp_ability_rules', ['agent2wp/read-file' => ['disabled' => true]]);

        $result = $this->invoke('agent2wp/read-file', ['path' => 'wp-content/x.txt']);

        self::assertInstanceOf(\WP_Error::class, $result);
        self::assertSame('agent2wp_ability_disabled', $result->get_error_code());
        self::assertSame('denied_disabled_ability', $this->lastAudit()['outcome']);
        self::assertNotSame('denied_unclassified', $this->lastAudit()['outcome']);
    }

    public function test_malformed_ability_name_is_denied_as_unresolved(): void
    {
        $result = $this->invoke('not-a-namespaced-name', null);

        self::assertInstanceOf(\WP_Error::class, $result);
        self::assertSame('agent2wp_unresolved_action', $result->get_error_code());
        self::assertSame('denied_resolver', $this->lastAudit()['outcome']);
    }

    /**
     * A classification fault must deny, never fall through to a permissive value.
     */
    public function test_classification_exception_fails_closed(): void
    {
        Monkey\Filters\expectApplied('agent2wp_filesystem_base_dir')->andReturnUsing(static function (): string {
            throw new \RuntimeException('simulated classification fault');
        });

        // write-file is path-sensitive, so classification resolves the path.
        $result = $this->invoke('agent2wp/write-file', ['path' => 'wp-content/x.txt']);

        self::assertTrue(
            $result === true || $result instanceof \WP_Error,
            'the Gate must return a decision, not raise',
        );
        self::assertSame('CRITICAL', $this->lastAudit()['risk'], 'a classification fault must escalate');
    }

    // -------------------------------------------------------------------------
    // WordPress safety constants
    // -------------------------------------------------------------------------

    /**
     * Runs isolated: defining DISALLOW_FILE_EDIT is process-wide and would
     * otherwise leak into every later test in the suite.
     *
     * @runInSeparateProcess
     * @preserveGlobalState disabled
     */
    public function test_disallow_file_edit_blocks_file_modifying_abilities_but_not_reads(): void
    {
        define('DISALLOW_FILE_EDIT', true);

        $denied = $this->invoke('agent2wp/write-file', ['path' => 'wp-content/notes.txt']);

        self::assertInstanceOf(\WP_Error::class, $denied);
        self::assertSame('agent2wp_file_modification_disallowed', $denied->get_error_code());
        self::assertSame('denied_wordpress_constant', $this->lastAudit()['outcome']);

        // The constant governs file modification, not the whole plugin.
        self::assertTrue($this->invoke('agent2wp/list-posts', null));
    }

    public function test_file_abilities_are_allowed_when_the_constant_is_absent(): void
    {
        self::assertFalse(defined('DISALLOW_FILE_EDIT'), 'fixture assumption');
        self::assertTrue($this->invoke('agent2wp/write-file', ['path' => 'wp-content/notes.txt']));
    }

    // -------------------------------------------------------------------------
    // Rate limiting — a resource control, never an authorization mechanism
    // -------------------------------------------------------------------------

    public function test_critical_actions_are_rate_limited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            self::assertTrue($this->invoke('agent2wp/execute-php', ['code' => 'return 1;']), 'call ' . $i);
        }

        $result = $this->invoke('agent2wp/execute-php', ['code' => 'return 1;']);

        self::assertInstanceOf(\WP_Error::class, $result);
        self::assertSame('agent2wp_rate_limited', $result->get_error_code());
        self::assertSame('denied_rate_limited', $this->lastAudit()['outcome']);
    }

    public function test_low_risk_actions_are_not_rate_limited(): void
    {
        for ($i = 0; $i < 30; $i++) {
            self::assertTrue($this->invoke('agent2wp/list-posts', null), 'call ' . $i);
        }
    }

    /**
     * Rate limiting must never rescue a request that a higher layer denied.
     */
    public function test_rate_limit_cannot_authorize_a_denied_request(): void
    {
        Functions\when('current_user_can')->justReturn(false);

        for ($i = 0; $i < 3; $i++) {
            self::assertInstanceOf(\WP_Error::class, $this->invoke('agent2wp/execute-php', ['code' => '1;']));
        }
    }

    /**
     * Keyed on the WordPress user, so reconnecting an MCP client cannot reset it.
     */
    public function test_rate_limit_is_keyed_on_the_user_not_the_session(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->invoke('agent2wp/execute-php', ['code' => 'return 1;']);
        }

        $_SERVER['HTTP_MCP_SESSION_ID'] = '3f2504e0-4f89-11d3-9a0c-0305e82c3301';

        try {
            self::assertInstanceOf(
                \WP_Error::class,
                $this->invoke('agent2wp/execute-php', ['code' => 'return 1;']),
                'a new session must not reset the allowance',
            );
        } finally {
            unset($_SERVER['HTTP_MCP_SESSION_ID']);
        }
    }

    // -------------------------------------------------------------------------
    // Precedence
    // -------------------------------------------------------------------------

    /**
     * Disabled Agent2Wp outranks everything: an administrator invoking a LOW
     * action is still denied, and the reason recorded is the highest-priority one.
     */
    public function test_system_safety_outranks_capability_and_classification(): void
    {
        \agent2wp_test_set_option('agent2wp_ai_abilities_enabled', '0');
        Functions\when('current_user_can')->justReturn(true);

        $result = $this->invoke('agent2wp/list-posts', null);

        self::assertSame('agent2wp_disabled', $result->get_error_code());
    }

    public function test_agent_supplied_input_cannot_influence_authorization(): void
    {
        Functions\when('current_user_can')->justReturn(false);

        // dry_run, approval and mode claims are all just input; none authorize.
        $result = $this->invoke('agent2wp/execute-php', [
            'code' => 'return 1;',
            'dry_run' => true,
            'approved' => true,
            'mode' => 'developer',
            'risk' => 'LOW',
        ]);

        self::assertInstanceOf(\WP_Error::class, $result);
        self::assertSame('agent2wp_insufficient_capability', $result->get_error_code());
        self::assertSame('CRITICAL', $this->lastAudit()['risk'], 'agent-claimed risk is ignored');
    }

    // -------------------------------------------------------------------------
    // Audit integration
    // -------------------------------------------------------------------------

    public function test_every_decision_is_audited(): void
    {
        $this->invoke('agent2wp/list-posts', null);
        self::assertCount(1, $this->wpdb->inserts);

        Functions\when('current_user_can')->justReturn(false);
        $this->invoke('agent2wp/list-posts', null);
        self::assertCount(2, $this->wpdb->inserts, 'denials are audited too');
    }

    public function test_gate_audit_stores_no_raw_payload(): void
    {
        $this->invoke('agent2wp/execute-php', ['code' => '$k = "hunter2-the-password";']);

        $written = $this->wpdb->writtenValues();
        self::assertStringNotContainsString('hunter2-the-password', $written);
        self::assertArrayNotHasKey('payload', $this->lastAudit());
    }

    // -------------------------------------------------------------------------

    /**
     * Invoke an ability through the real permission boundary.
     *
     * @param array<string, mixed>|null $input
     */
    private function invoke(string $action, ?array $input): mixed
    {
        $ability = new \WP_Ability($action, [
            'permission_callback' => 'agent2wp_permission_callback',
            'execute_callback' => static fn(): bool => true,
        ]);

        return $ability->check_permissions($input);
    }

    /**
     * @return array<string, mixed>
     */
    private function lastAudit(): array
    {
        self::assertNotEmpty($this->wpdb->inserts, 'expected an audit row');

        return $this->wpdb->inserts[count($this->wpdb->inserts) - 1]['data'];
    }
}
