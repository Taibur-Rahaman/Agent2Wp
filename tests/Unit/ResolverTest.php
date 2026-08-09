<?php

// SPDX-FileCopyrightText: 2026 Taibur Rahaman <https://github.com/Taibur-Rahaman>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Agent2Wp\Tests\Unit;

use Brain\Monkey;
use PHPUnit\Framework\TestCase;

use function Agent2Wp\Engine\Resolver\current_ability;
use function Agent2Wp\Engine\Resolver\resolve;
use function Agent2Wp\Engine\Resolver\run_self_test;
use function Agent2Wp\Engine\Resolver\self_test_passes;

use const Agent2Wp\Engine\Resolver\PROBE_ABILITY;

/**
 * Ability identity resolution.
 *
 * The Gate's every decision depends on knowing which ability is running, so this
 * is the most security-load-bearing component in Stage 3. It must resolve the
 * canonical name on the paths WordPress actually uses, and return null — never a
 * guess — on every other shape.
 *
 * These tests exercise a faithful WP_Ability double (see tests/bootstrap.php).
 * They prove the mechanism; they do not prove compatibility with a given
 * WordPress build. Live validation is tracked as a pre-release requirement.
 */
final class ResolverTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
        \agent2wp_test_reset_options();
    }

    protected function tearDown(): void
    {
        \agent2wp_test_reset_options();
        Monkey\tearDown();
        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // Resolution on the real invocation shapes
    // -------------------------------------------------------------------------

    public function test_resolves_the_canonical_name_via_check_permissions(): void
    {
        $seen = null;
        $ability = $this->makeAbility('agent2wp/execute-php', function () use (&$seen): bool {
            $seen = resolve();

            return true;
        });

        $ability->check_permissions(['code' => 'return 1;']);

        self::assertSame('agent2wp/execute-php', $seen);
    }

    public function test_resolves_the_canonical_name_via_execute(): void
    {
        $seen = null;
        $ability = $this->makeAbility('agent2wp/delete-post', function () use (&$seen): bool {
            $seen = resolve();

            return true;
        });

        $ability->execute(['post_id' => 1]);

        self::assertSame('agent2wp/delete-post', $seen);
    }

    /**
     * The MCP path nests one ability inside another: mcp-adapter/execute-ability
     * dispatches to the ability actually being run. The inner one — whose
     * permission callback is executing — must win.
     */
    public function test_nested_dispatch_resolves_to_the_inner_ability(): void
    {
        $seen = null;
        $inner = $this->makeAbility('agent2wp/run-wp-cli', function () use (&$seen): bool {
            $seen = resolve();

            return true;
        });

        $outer = $this->makeAbility('mcp-adapter/execute-ability', static fn(): bool => true, static function () use (
            $inner,
        ): mixed {
            return $inner->execute(['args' => ['plugin', 'list']]);
        });

        $outer->execute(['ability_name' => 'agent2wp/run-wp-cli']);

        self::assertSame(
            'agent2wp/run-wp-cli',
            $seen,
            'the dispatching ability must never be mistaken for the one being run',
        );
    }

    public function test_current_ability_returns_the_instance_itself(): void
    {
        $seen = null;
        $ability = $this->makeAbility('agent2wp/read-file', function () use (&$seen): void {
            $seen = current_ability();
        });

        $ability->check_permissions(null);

        self::assertSame($ability, $seen);
    }

    // -------------------------------------------------------------------------
    // Safe failure
    // -------------------------------------------------------------------------

    public function test_direct_invocation_without_an_ability_resolves_to_null(): void
    {
        self::assertNull(resolve(), 'nothing on the stack means nothing to authorize');
    }

    /**
     * A name the Registry could never match must not be reported as an identity.
     */
    public function test_malformed_ability_name_resolves_to_null(): void
    {
        foreach (['', 'no-namespace', 'UPPER/Case', '../../etc/passwd'] as $name) {
            $seen = 'unset';
            $ability = $this->makeAbility($name, function () use (&$seen): bool {
                $seen = resolve();

                return true;
            });

            $ability->check_permissions(null);

            self::assertNull($seen, 'malformed name must not resolve: ' . $name);
        }
    }

    /**
     * A name the canonical validator accepts but the Registry does not know is a
     * *classification* failure, not a *resolution* failure.
     *
     * agent2wp_is_valid_ability_name() permits slashes in the second segment, so
     * "a//b" is well-formed to it. The resolver reports the canonical name it
     * found rather than second-guessing the shared validator, and the Gate then
     * denies it as unclassified — which keeps the two failure modes distinct in
     * the audit log instead of collapsing them into one.
     */
    public function test_wellformed_but_unknown_name_resolves_and_is_denied_downstream(): void
    {
        $seen = null;
        $ability = $this->makeAbility('a//b', function () use (&$seen): bool {
            $seen = resolve();

            return true;
        });

        $ability->check_permissions(null);

        self::assertSame('a//b', $seen, 'resolution reports what the canonical validator accepts');
        self::assertSame(
            \Agent2Wp\Engine\Registry\STATE_UNKNOWN,
            \Agent2Wp\Engine\Registry\state('a//b'),
            'the Registry is what refuses it',
        );
    }

    /**
     * A callback invoked from an unrelated object must not inherit an identity.
     */
    public function test_unrelated_object_on_the_stack_resolves_to_null(): void
    {
        $unrelated = new class {
            public function run(callable $callback): mixed
            {
                return $callback();
            }
        };

        self::assertNull($unrelated->run(static fn(): ?string => resolve()));
    }

    // -------------------------------------------------------------------------
    // Self-test
    // -------------------------------------------------------------------------

    public function test_self_test_passes_against_the_expected_call_shape(): void
    {
        self::assertTrue(run_self_test());
        self::assertTrue(self_test_passes());
    }

    public function test_self_test_probe_name_is_never_a_real_ability(): void
    {
        // The probe must not collide with anything the Registry classifies, or a
        // passing self-test could mask a classification gap.
        self::assertSame(\Agent2Wp\Engine\Registry\STATE_UNKNOWN, \Agent2Wp\Engine\Registry\state(PROBE_ABILITY));
    }

    public function test_self_test_result_is_cached_within_a_request(): void
    {
        $first = self_test_passes();

        self::assertSame($first, self_test_passes());
        self::assertSame($first, run_self_test(), 'the uncached path agrees with the cached one');
    }

    // -------------------------------------------------------------------------

    private function makeAbility(string $name, callable $permission, ?callable $execute = null): \WP_Ability
    {
        return new \WP_Ability($name, [
            'permission_callback' => $permission,
            'execute_callback' => $execute ?? static fn(): bool => true,
        ]);
    }
}
