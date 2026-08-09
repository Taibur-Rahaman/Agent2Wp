<?php

// SPDX-FileCopyrightText: 2026 Taibur Rahaman <https://github.com/Taibur-Rahaman>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Agent2Wp\Tests\Unit;

use Agent2Wp\Tests\Support\FakeWpdb;
use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;

use function Agent2Wp\Engine\Mode\current;
use function Agent2Wp\Engine\Mode\is_managed;
use function Agent2Wp\Engine\Mode\is_valid;

use const Agent2Wp\Engine\Install\MODE_OPTION;
use const Agent2Wp\Engine\Mode\DEVELOPER;
use const Agent2Wp\Engine\Mode\MANAGED;

/**
 * Engine mode.
 *
 * Two properties matter most: Developer is the default, and the mode comes from
 * persisted operator configuration rather than from the environment or from
 * anything an agent can influence.
 */
final class ModeTest extends TestCase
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
    // Developer is the default
    // -------------------------------------------------------------------------

    public function test_developer_is_the_default_when_no_mode_is_stored(): void
    {
        self::assertSame(DEVELOPER, current());
        self::assertFalse(is_managed());
    }

    public function test_stored_developer_mode_is_honoured(): void
    {
        \agent2wp_test_set_option(MODE_OPTION, DEVELOPER);

        self::assertSame(DEVELOPER, current());
    }

    public function test_managed_never_becomes_the_default_silently(): void
    {
        // Nothing stored, nothing configured: the answer must still be Developer.
        self::assertNotSame(MANAGED, current());
    }

    /**
     * The mode is operator configuration. A production-looking hostname must not
     * change it — that inference was deliberately removed from the install path.
     */
    public function test_production_looking_environment_does_not_change_the_mode(): void
    {
        Functions\when('home_url')->justReturn('https://real-business.com');
        Functions\when('wp_get_environment_type')->justReturn('production');

        self::assertTrue(\agent2wp_looks_like_production(), 'fixture assumption: this host looks like production');
        self::assertSame(DEVELOPER, current(), 'the heuristic must not drive the mode');
    }

    // -------------------------------------------------------------------------
    // Invalid and hostile values
    // -------------------------------------------------------------------------

    /**
     * @dataProvider invalidModeProvider
     */
    public function test_invalid_stored_mode_falls_back_to_developer(mixed $stored): void
    {
        \agent2wp_test_set_option(MODE_OPTION, $stored);

        self::assertSame(DEVELOPER, current());
    }

    /**
     * @return array<string, array{mixed}>
     */
    public static function invalidModeProvider(): array
    {
        return [
            'empty string' => [''],
            'unknown word' => ['supervised'],
            'integer' => [7],
            'array' => [['managed']],
            'null' => [null],
            'boolean' => [true],
            'case mismatch' => ['Managed'],
        ];
    }

    public function test_is_valid_accepts_only_implemented_modes(): void
    {
        self::assertTrue(is_valid(DEVELOPER));
        self::assertTrue(is_valid(MANAGED));

        foreach (['', 'supervised', 'Developer', 'MANAGED'] as $invalid) {
            self::assertFalse(is_valid($invalid), $invalid);
        }
    }

    /**
     * An agent controls ability input; it must not be able to reach the mode.
     */
    public function test_mode_cannot_be_fabricated_from_request_input(): void
    {
        \agent2wp_test_set_option(MODE_OPTION, MANAGED);

        $ability = new \WP_Ability('agent2wp/execute-php', [
            'permission_callback' => 'agent2wp_permission_callback',
            'execute_callback' => static fn(): bool => true,
        ]);

        // Every plausible way an agent might try to claim a mode.
        $result = $ability->check_permissions([
            'code' => 'return 1;',
            'mode' => DEVELOPER,
            'engine_mode' => DEVELOPER,
            MODE_OPTION => DEVELOPER,
        ]);

        self::assertInstanceOf(\WP_Error::class, $result, 'Managed Mode must still apply');
        self::assertSame('agent2wp_critical_blocked', $result->get_error_code());
    }

    // -------------------------------------------------------------------------
    // Managed Mode: infrastructure present, Stage 4 behavior absent
    // -------------------------------------------------------------------------

    public function test_managed_mode_blocks_critical_actions(): void
    {
        \agent2wp_test_set_option(MODE_OPTION, MANAGED);

        $result = $this->invoke('agent2wp/execute-php', ['code' => 'return 1;']);

        self::assertInstanceOf(\WP_Error::class, $result);
        self::assertSame('agent2wp_critical_blocked', $result->get_error_code());
        self::assertSame('denied_critical', $this->lastAudit()['outcome']);
    }

    /**
     * The approval workflow lands in Stage 4. Until then Managed Mode must deny
     * high-risk actions rather than fabricate an approved result.
     */
    public function test_managed_mode_denies_high_risk_rather_than_faking_approval(): void
    {
        \agent2wp_test_set_option(MODE_OPTION, MANAGED);

        $result = $this->invoke('agent2wp/update-post', ['post_id' => 3]);

        self::assertInstanceOf(\WP_Error::class, $result);
        self::assertSame('agent2wp_approval_unavailable', $result->get_error_code());
        self::assertSame('denied_approval_unavailable', $this->lastAudit()['outcome']);
    }

    public function test_managed_mode_still_allows_low_and_medium_risk(): void
    {
        \agent2wp_test_set_option(MODE_OPTION, MANAGED);

        self::assertTrue($this->invoke('agent2wp/list-posts', null));
        self::assertTrue($this->invoke('agent2wp/create-post', ['post_type' => 'post']));
    }

    /**
     * Developer Mode is the current authorization model plus the Gate — not an
     * absence of security. The same action denied for capability in Managed Mode
     * is denied in Developer Mode too.
     */
    public function test_developer_mode_still_enforces_capability(): void
    {
        \agent2wp_test_set_option(MODE_OPTION, DEVELOPER);
        Functions\when('current_user_can')->justReturn(false);

        $result = $this->invoke('agent2wp/list-posts', null);

        self::assertInstanceOf(\WP_Error::class, $result);
        self::assertSame('agent2wp_insufficient_capability', $result->get_error_code());
    }

    // -------------------------------------------------------------------------

    /**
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
