<?php

// SPDX-FileCopyrightText: 2026 Taibur Rahaman <https://github.com/Taibur-Rahaman>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Agent2Wp\Tests\Unit;

use Agent2Wp\Tests\Support\FakeWpdb;
use Brain\Monkey;
use PHPUnit\Framework\TestCase;

use function Agent2Wp\Engine\Install\install;
use function Agent2Wp\Engine\Install\maybe_install;
use function Agent2Wp\Engine\Install\mode;

use const Agent2Wp\Engine\Install\MODE_DEVELOPER;
use const Agent2Wp\Engine\Install\MODE_OPTION;
use const Agent2Wp\Engine\Install\SCHEMA_VERSION;
use const Agent2Wp\Engine\Install\VERSION_OPTION;

/**
 * Installation and migration.
 *
 * The decisive properties: installation is idempotent, and it never switches an
 * existing site to Managed mode.
 */
final class InstallTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        \agent2wp_test_reset_options();
        $GLOBALS['agent2wp_test_dbdelta_calls'] = [];
        $GLOBALS['wpdb'] = new FakeWpdb();
    }

    protected function tearDown(): void
    {
        \agent2wp_test_reset_options();
        $GLOBALS['agent2wp_test_dbdelta_calls'] = [];
        unset($GLOBALS['wpdb']);
        Monkey\tearDown();
        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // First install
    // -------------------------------------------------------------------------

    public function test_first_install_creates_the_schema_and_stamps_the_version(): void
    {
        install();

        self::assertCount(1, $GLOBALS['agent2wp_test_dbdelta_calls']);
        self::assertSame(SCHEMA_VERSION, get_option(VERSION_OPTION));
    }

    public function test_first_install_initializes_developer_mode(): void
    {
        install();

        self::assertSame(MODE_DEVELOPER, get_option(MODE_OPTION));
        self::assertSame(MODE_DEVELOPER, mode());
    }

    /**
     * Managed mode must not be introduced in this release, and the production
     * heuristic must not be consulted during installation.
     */
    public function test_install_never_selects_managed_mode(): void
    {
        install();

        self::assertNotSame('managed', get_option(MODE_OPTION));
        self::assertSame(MODE_DEVELOPER, get_option(MODE_OPTION));
    }

    public function test_schema_has_no_payload_column(): void
    {
        install();

        $sql = (string) ($GLOBALS['agent2wp_test_dbdelta_calls'][0] ?? '');

        foreach (['payload ', 'payload_raw', 'request_body', 'input '] as $forbidden) {
            self::assertStringNotContainsString($forbidden, $sql, "schema must not define a {$forbidden} column");
        }

        // What the schema does carry.
        foreach (['payload_sha256', 'payload_summary', 'out_of_boundary', 'request_id', 'identity_source'] as $col) {
            self::assertStringContainsString($col, $sql);
        }
    }

    // -------------------------------------------------------------------------
    // Repeated install — idempotency
    // -------------------------------------------------------------------------

    public function test_repeated_install_is_idempotent(): void
    {
        install();
        install();
        install();

        // dbDelta itself is idempotent, so being called again is safe; what must
        // not change is the resulting configuration.
        self::assertSame(SCHEMA_VERSION, get_option(VERSION_OPTION));
        self::assertSame(MODE_DEVELOPER, get_option(MODE_OPTION));
    }

    public function test_maybe_install_runs_once_then_short_circuits(): void
    {
        maybe_install();
        self::assertCount(1, $GLOBALS['agent2wp_test_dbdelta_calls']);

        maybe_install();
        maybe_install();

        self::assertCount(1, $GLOBALS['agent2wp_test_dbdelta_calls'], 'schema work must not repeat once stamped');
    }

    public function test_maybe_install_runs_again_after_a_schema_version_change(): void
    {
        \agent2wp_test_set_option(VERSION_OPTION, 'an-older-version');

        maybe_install();

        self::assertCount(1, $GLOBALS['agent2wp_test_dbdelta_calls']);
        self::assertSame(SCHEMA_VERSION, get_option(VERSION_OPTION));
    }

    // -------------------------------------------------------------------------
    // Existing configuration is preserved
    // -------------------------------------------------------------------------

    /**
     * An administrator who has chosen a mode must keep it across upgrades. This is
     * the guarantee that an existing installation is never silently switched.
     */
    public function test_existing_mode_is_never_overwritten(): void
    {
        \agent2wp_test_set_option(MODE_OPTION, 'managed');

        install();
        install();

        self::assertSame('managed', get_option(MODE_OPTION), 'installation must not reset an operator choice');
    }

    public function test_existing_unrelated_options_are_preserved(): void
    {
        \agent2wp_test_set_option('agent2wp_ai_abilities_enabled', '1');
        \agent2wp_test_set_option('agent2wp_ability_rules', ['agent2wp/read-file' => ['disabled' => true]]);

        install();

        self::assertSame('1', get_option('agent2wp_ai_abilities_enabled'));
        self::assertSame(['agent2wp/read-file' => ['disabled' => true]], get_option('agent2wp_ability_rules'));
    }

    public function test_mode_falls_back_to_developer_when_unset(): void
    {
        self::assertSame(MODE_DEVELOPER, mode());
    }
}
