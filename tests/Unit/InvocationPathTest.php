<?php

// SPDX-FileCopyrightText: 2026 Taibur Rahaman <https://github.com/Taibur-Rahaman>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Agent2Wp\Tests\Unit;

use Agent2Wp\Tests\Support\FakeWpdb;
use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;

/**
 * Every Agent2Wp ability invocation path must reach the Gate.
 *
 * This is the file that has to fail if somebody later introduces a route around
 * the boundary. Each path is exercised through the shape WordPress actually uses,
 * and the assertion is not "it returned something sensible" but "the Gate ran and
 * recorded a decision".
 *
 * The three paths converge because all of them end in
 * WP_Ability::check_permissions() -> agent2wp_permission_callback() -> Gate.
 *
 * Scope note: these use the faithful WP_Ability double from tests/bootstrap.php.
 * They prove the convergence of the paths and the fail-closed behavior. Live
 * validation against a real WordPress 6.9 install remains a pre-release
 * requirement and is NOT claimed by this suite.
 */
final class InvocationPathTest extends TestCase
{
    /** The four highest-risk abilities, which must be gated on every path. */
    private const CRITICAL_ABILITIES = [
        'agent2wp/execute-php',
        'agent2wp/run-wp-cli',
        'agent2wp/delete-file',
        'agent2wp/delete-post',
    ];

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
    // REST bypass — the mandatory case
    // -------------------------------------------------------------------------

    /**
     * POST /wp-abilities/v1/abilities/{name}/run must reach the Gate.
     *
     * WP_REST_Abilities_V1_Run_Controller::execute_ability() calls
     * $ability->execute($input) — it does not re-implement authorization — so the
     * simulation below reproduces exactly that, and the Gate must deny when the
     * caller lacks capability even though the REST route was reached.
     *
     * @dataProvider criticalAbilityProvider
     */
    public function test_rest_run_route_cannot_bypass_the_gate(string $action): void
    {
        Functions\when('current_user_can')->justReturn(false);

        $result = $this->viaRestRunController($action, ['code' => 'return 1;']);

        self::assertInstanceOf(\WP_Error::class, $result, $action . ' must be denied over REST');
        self::assertSame('agent2wp_insufficient_capability', $result->get_error_code());
        self::assertSame('denied_capability', $this->lastAudit()['outcome']);
        self::assertSame($action, $this->lastAudit()['action_id'], 'the Gate identified the right action');
    }

    /**
     * The route reaching the Gate is not enough: the Gate must classify correctly
     * over REST too, or a CRITICAL action could be treated as something milder.
     *
     * @dataProvider criticalAbilityProvider
     */
    public function test_rest_run_route_classifies_critical_actions_as_critical(string $action): void
    {
        $this->viaRestRunController($action, ['code' => 'return 1;', 'path' => 'wp-content/x.php']);

        self::assertSame('CRITICAL', $this->lastAudit()['risk'], $action);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function criticalAbilityProvider(): array
    {
        $cases = [];
        foreach (self::CRITICAL_ABILITIES as $action) {
            $cases[$action] = [$action];
        }

        return $cases;
    }

    /**
     * A disabled Agent2Wp must not be reachable through the REST route either.
     */
    public function test_rest_run_route_respects_the_disabled_state(): void
    {
        \agent2wp_test_set_option('agent2wp_ai_abilities_enabled', '0');

        $result = $this->viaRestRunController('agent2wp/execute-php', ['code' => 'return 1;']);

        self::assertInstanceOf(\WP_Error::class, $result);
        self::assertSame('agent2wp_disabled', $result->get_error_code());
    }

    // -------------------------------------------------------------------------
    // Internal execution
    // -------------------------------------------------------------------------

    public function test_internal_execute_reaches_the_gate(): void
    {
        Functions\when('current_user_can')->justReturn(false);

        $ability = $this->ability('agent2wp/delete-file');
        $result = $ability->execute(['path' => 'wp-content/x.txt']);

        self::assertInstanceOf(\WP_Error::class, $result);
        self::assertSame('denied_capability', $this->lastAudit()['outcome']);
    }

    public function test_internal_execute_runs_the_callback_only_when_allowed(): void
    {
        $ran = false;
        $ability = new \WP_Ability('agent2wp/list-posts', [
            'permission_callback' => 'agent2wp_permission_callback',
            'execute_callback' => static function () use (&$ran): bool {
                $ran = true;

                return true;
            },
        ]);

        Functions\when('current_user_can')->justReturn(false);
        $ability->execute(null);
        self::assertFalse($ran, 'a denied invocation must never reach the execute callback');

        Functions\when('current_user_can')->justReturn(true);
        $ability->execute(null);
        self::assertTrue($ran);
    }

    // -------------------------------------------------------------------------
    // MCP execution
    // -------------------------------------------------------------------------

    /**
     * The MCP dispatcher runs the inner ability through its own execute(), so the
     * Gate sees the inner ability — not the dispatcher — and classifies it.
     */
    public function test_mcp_dispatch_reaches_the_gate_for_the_inner_ability(): void
    {
        $result = $this->viaMcpDispatch('agent2wp/execute-php', ['code' => 'return 1;']);

        self::assertTrue($result);
        self::assertSame('agent2wp/execute-php', $this->lastAudit()['action_id']);
        self::assertSame('CRITICAL', $this->lastAudit()['risk']);
    }

    public function test_mcp_dispatch_is_denied_without_capability(): void
    {
        Functions\when('current_user_can')->justReturn(false);

        $result = $this->viaMcpDispatch('agent2wp/run-wp-cli', ['args' => ['plugin', 'install']]);

        self::assertInstanceOf(\WP_Error::class, $result);
        self::assertSame('denied_capability', $this->lastAudit()['outcome']);
    }

    // -------------------------------------------------------------------------
    // Adapter presence is never proof the Gate ran
    // -------------------------------------------------------------------------

    /**
     * The Gate has no dependency on the bundled MCP Adapter. With the adapter
     * absent the internal and REST paths must behave identically.
     */
    public function test_gate_runs_with_the_adapter_absent(): void
    {
        self::assertFalse(
            class_exists('WP\\MCP\\Core\\McpAdapter', autoload: false),
            'fixture assumption: the adapter core class is not loaded in unit tests',
        );

        Functions\when('current_user_can')->justReturn(false);

        self::assertInstanceOf(\WP_Error::class, $this->viaRestRunController('agent2wp/execute-php', null));
        self::assertSame('denied_capability', $this->lastAudit()['outcome']);
    }

    public function test_gate_runs_with_the_adapter_present(): void
    {
        // SessionManager ships with the bundled adapter and is autoloadable here,
        // which is as close to "adapter present" as a unit test gets.
        self::assertTrue(class_exists('WP\\MCP\\Transport\\Infrastructure\\SessionManager'));

        Functions\when('current_user_can')->justReturn(false);

        self::assertInstanceOf(\WP_Error::class, $this->viaMcpDispatch('agent2wp/execute-php', null));
        self::assertSame('denied_capability', $this->lastAudit()['outcome']);
    }

    // -------------------------------------------------------------------------
    // Convergence
    // -------------------------------------------------------------------------

    /**
     * All three paths must produce the same decision for the same action.
     */
    public function test_all_paths_converge_on_the_same_decision(): void
    {
        Functions\when('current_user_can')->justReturn(false);

        $rest = $this->viaRestRunController('agent2wp/delete-post', ['post_id' => 1]);
        $internal = $this->ability('agent2wp/delete-post')->execute(['post_id' => 1]);
        $mcp = $this->viaMcpDispatch('agent2wp/delete-post', ['post_id' => 1]);

        foreach (['rest' => $rest, 'internal' => $internal, 'mcp' => $mcp] as $path => $result) {
            self::assertInstanceOf(\WP_Error::class, $result, $path);
            self::assertSame('agent2wp_insufficient_capability', $result->get_error_code(), $path);
        }

        self::assertCount(3, $this->wpdb->inserts, 'each path audits its own decision');
    }

    // -------------------------------------------------------------------------

    /**
     * Reproduce WP_REST_Abilities_V1_Run_Controller::execute_ability().
     *
     * The controller resolves the ability from the route and calls execute() on
     * it. It performs no authorization of its own beyond a coarse REST permission
     * check, which is precisely why the Gate must be inside the ability.
     *
     * @param array<string, mixed>|null $input
     */
    private function viaRestRunController(string $action, ?array $input): mixed
    {
        // The route encodes the ability name, e.g.
        // POST /wp-abilities/v1/abilities/agent2wp%2Fexecute-php/run
        $route_name = rawurldecode(rawurlencode($action));
        self::assertSame($action, $route_name, 'route encoding round-trips');

        return $this->ability($route_name)->execute($input);
    }

    /**
     * Reproduce the MCP path: mcp-adapter/execute-ability dispatching inward.
     *
     * @param array<string, mixed>|null $input
     */
    private function viaMcpDispatch(string $action, ?array $input): mixed
    {
        $inner = $this->ability($action);

        $dispatcher = new \WP_Ability('mcp-adapter/execute-ability', [
            // The dispatcher carries the adapter's own permission callback, not
            // Agent2Wp's; the inner ability is what the Gate protects.
            'permission_callback' => static fn(): bool => true,
            'execute_callback' => static fn(): mixed => $inner->execute($input),
        ]);

        return $dispatcher->execute(['ability_name' => $action, 'parameters' => $input]);
    }

    private function ability(string $action): \WP_Ability
    {
        return new \WP_Ability($action, [
            'permission_callback' => 'agent2wp_permission_callback',
            'execute_callback' => static fn(): bool => true,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function lastAudit(): array
    {
        self::assertNotEmpty($this->wpdb->inserts, 'expected the Gate to record a decision');

        return $this->wpdb->inserts[count($this->wpdb->inserts) - 1]['data'];
    }
}
