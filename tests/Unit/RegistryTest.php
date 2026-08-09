<?php

// SPDX-FileCopyrightText: 2026 Taibur Rahaman <https://github.com/Taibur-Rahaman>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Agent2Wp\Tests\Unit;

use Brain\Monkey;
use PHPUnit\Framework\TestCase;

use function Agent2Wp\Engine\Registry\descriptor;
use function Agent2Wp\Engine\Registry\is_dynamic_skill_prompt;
use function Agent2Wp\Engine\Registry\is_path_sensitive;
use function Agent2Wp\Engine\Registry\risk;
use function Agent2Wp\Engine\Registry\risk_table;
use function Agent2Wp\Engine\Registry\state;

use const Agent2Wp\Engine\Registry\RISK_CRITICAL;
use const Agent2Wp\Engine\Registry\RISK_HIGH;
use const Agent2Wp\Engine\Registry\RISK_LOW;
use const Agent2Wp\Engine\Registry\RISK_MEDIUM;
use const Agent2Wp\Engine\Registry\STATE_CLASSIFIED;
use const Agent2Wp\Engine\Registry\STATE_DISABLED;
use const Agent2Wp\Engine\Registry\STATE_UNKNOWN;
use const Agent2Wp\Engine\Registry\VENDOR_OWNED_ABILITIES;

/**
 * Risk classification tests.
 *
 * The classifier must be deterministic, fail closed, and — for path-sensitive
 * abilities — agree exactly with the resolver the ability itself uses.
 */
final class RegistryTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();

        // state() reads the Abilities Hub rules; default to "nothing disabled".
        \agent2wp_test_reset_options();
    }

    protected function tearDown(): void
    {
        \agent2wp_test_reset_options();
        Monkey\tearDown();
        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // 1. Completeness — derived from the real registration set, not a hard-coded count
    // -------------------------------------------------------------------------

    /**
     * Every ability actually registered in this repository must be classified.
     *
     * The registration set is derived by scanning the source for
     * wp_register_ability() calls rather than asserting a fixed number, so adding
     * a new ability without classifying it fails this test.
     */
    public function test_every_registered_ability_is_classified(): void
    {
        $registered = self::registeredAbilityNames();

        self::assertNotEmpty($registered, 'Failed to discover any wp_register_ability() calls.');

        $unclassified = [];
        foreach ($registered as $name => $file) {
            if (!array_key_exists($name, risk_table())) {
                $unclassified[] = sprintf('%s (registered in %s)', $name, $file);
            }
        }

        self::assertSame(
            [],
            $unclassified,
            "Every registered ability needs a risk classification in risk_table().\nUnclassified:\n- "
                . implode("\n- ", $unclassified),
        );
    }

    /**
     * The classification table must not drift the other way either: an entry with
     * no corresponding registration is dead metadata that hides a real gap.
     */
    public function test_classification_table_has_no_entries_for_unregistered_abilities(): void
    {
        $registered = self::registeredAbilityNames();

        $orphans = [];
        foreach (array_keys(risk_table()) as $name) {
            if (!array_key_exists($name, $registered)) {
                $orphans[] = $name;
            }
        }

        self::assertSame([], $orphans, 'Classification entries without a registration: ' . implode(', ', $orphans));
    }

    public function test_dynamic_skill_prompt_family_is_classified(): void
    {
        self::assertTrue(is_dynamic_skill_prompt('agent2wp/skill-prompt-my-skill'));
        self::assertSame(RISK_LOW, risk('agent2wp/skill-prompt-my-skill'));
        self::assertSame(STATE_CLASSIFIED, state('agent2wp/skill-prompt-my-skill'));
    }

    /**
     * The dynamic prefix must not become a way to inherit LOW risk: only a
     * well-formed slug counts as a member of the family.
     */
    public function test_malformed_skill_prompt_suffix_is_not_treated_as_the_family(): void
    {
        foreach (['agent2wp/skill-prompt-', 'agent2wp/skill-prompt-Bad_Slug', 'agent2wp/skill-prompt-a/b'] as $name) {
            self::assertFalse(is_dynamic_skill_prompt($name), $name);
            self::assertSame(RISK_CRITICAL, risk($name), $name . ' must fail closed');
        }
    }

    // -------------------------------------------------------------------------
    // 2 & 3. Unknown vs disabled — denied alike, reported distinctly
    // -------------------------------------------------------------------------

    public function test_unknown_ability_fails_closed_as_critical(): void
    {
        self::assertSame(STATE_UNKNOWN, state('some-plugin/unheard-of'));
        self::assertSame(RISK_CRITICAL, risk('some-plugin/unheard-of'));
    }

    public function test_malformed_ability_name_fails_closed(): void
    {
        foreach (['', 'no-namespace', 'UPPER/case', '../../etc/passwd'] as $name) {
            self::assertSame(STATE_UNKNOWN, state($name), $name);
            self::assertSame(RISK_CRITICAL, risk($name), $name);
        }
    }

    public function test_disabled_ability_is_distinguishable_from_unknown(): void
    {
        \agent2wp_test_set_option('agent2wp_ability_rules', ['agent2wp/read-file' => ['disabled' => true]]);

        self::assertSame(STATE_DISABLED, state('agent2wp/read-file'));
        self::assertNotSame(STATE_UNKNOWN, state('agent2wp/read-file'));

        // A classified-but-disabled ability keeps its risk classification; the
        // Gate decides what to do with the state.
        self::assertSame(RISK_LOW, risk('agent2wp/read-file'));

        // An ability that is neither registered nor classified stays unknown.
        self::assertSame(STATE_UNKNOWN, state('some-plugin/unheard-of'));
    }

    public function test_hub_protected_abilities_cannot_be_reported_disabled(): void
    {
        \agent2wp_test_set_option('agent2wp_ability_rules', ['mcp-adapter/discover-abilities' => ['disabled' => true]]);

        // Mirrors agent2wp_apply_ability_policy_rule(), which refuses to
        // unregister mcp-adapter/* abilities.
        self::assertSame(STATE_CLASSIFIED, state('mcp-adapter/discover-abilities'));
    }

    public function test_vendor_owned_meta_abilities_are_unknown_and_critical(): void
    {
        foreach (VENDOR_OWNED_ABILITIES as $name) {
            self::assertSame(STATE_UNKNOWN, state($name), $name);
            self::assertSame(RISK_CRITICAL, risk($name), $name);
        }
    }

    // -------------------------------------------------------------------------
    // 4. Unconditional CRITICAL actions
    // -------------------------------------------------------------------------

    /**
     * @dataProvider unconditionalCriticalProvider
     */
    public function test_unconditional_critical_actions(string $ability): void
    {
        self::assertSame(RISK_CRITICAL, risk($ability));
        // No input can lower them.
        self::assertSame(RISK_CRITICAL, risk($ability, ['path' => 'notes.txt']));
        self::assertSame(RISK_CRITICAL, risk($ability, []));
        self::assertSame(RISK_CRITICAL, risk($ability, null));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unconditionalCriticalProvider(): array
    {
        return [
            'execute-php' => ['agent2wp/execute-php'],
            'run-wp-cli' => ['agent2wp/run-wp-cli'],
            'delete-file' => ['agent2wp/delete-file'],
            'delete-post' => ['agent2wp/delete-post'],
            'create-admin-access-link' => ['agent2wp/create-admin-access-link'],
        ];
    }

    public function test_known_risk_levels_are_stable(): void
    {
        $expected = [
            'agent2wp/get-post' => RISK_LOW,
            'agent2wp/read-file' => RISK_LOW,
            'agent2wp/skill-get' => RISK_LOW,
            'agent2wp/create-post' => RISK_MEDIUM,
            'agent2wp/skill-write' => RISK_MEDIUM,
            'agent2wp/gutenberg-add-pending-change' => RISK_MEDIUM,
            'agent2wp/update-post' => RISK_HIGH,
            'agent2wp/create-upload-link' => RISK_HIGH,
            'agent2wp/gutenberg-enable-batch-finalization' => RISK_HIGH,
        ];

        foreach ($expected as $ability => $risk) {
            self::assertSame($risk, risk($ability), $ability);
        }
    }

    // -------------------------------------------------------------------------
    // 5-11. Path-sensitive classification
    // -------------------------------------------------------------------------

    public function test_path_sensitive_abilities_are_marked(): void
    {
        foreach (['agent2wp/write-file', 'agent2wp/edit-file', 'agent2wp/enable-file'] as $ability) {
            self::assertTrue(is_path_sensitive($ability), $ability);
        }

        self::assertFalse(is_path_sensitive('agent2wp/read-file'));
        self::assertFalse(is_path_sensitive('agent2wp/delete-file'));
    }

    /**
     * @dataProvider phpExecutionAffectingPathProvider
     */
    public function test_php_execution_affecting_paths_classify_critical(string $path, string $why): void
    {
        foreach (['agent2wp/write-file', 'agent2wp/edit-file', 'agent2wp/enable-file'] as $ability) {
            self::assertSame(RISK_CRITICAL, risk($ability, ['path' => $path]), $ability . ': ' . $why);
        }
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function phpExecutionAffectingPathProvider(): array
    {
        $sandbox = 'wp-content/agent2wp-sandbox/';

        return [
            'foo.php' => [$sandbox . 'foo.php', 'executes on every request via sandbox-loader'],
            'subdir/foo.php' => [$sandbox . 'subdir/foo.php', 'nested PHP still executes'],
            'foo.php.disabled' => [$sandbox . 'foo.php.disabled', 'enable-file renames it back to .php'],
            'nested foo.php.disabled' => [$sandbox . 'sub/foo.php.disabled', 'suffix stripped at any depth'],
            'uppercase FOO.PHP' => [$sandbox . 'FOO.PHP', 'extension comparison is case-insensitive'],
            '.user.ini' => [$sandbox . '.user.ini', 'can set auto_prepend_file'],
            '.htaccess' => [$sandbox . '.htaccess', 'can set php_value'],
            'php.ini' => [$sandbox . 'php.ini', 'alters PHP configuration'],
            '.php.ini' => [$sandbox . '.php.ini', 'alters PHP configuration'],
            'web.config' => [$sandbox . 'web.config', 'alters IIS handler configuration'],
            'traversal into sandbox' => [
                'wp-content/plugins/../agent2wp-sandbox/foo.php',
                'traversal resolves to a PHP path',
            ],
            'php outside the sandbox' => [
                'wp-content/plugins/evil.php',
                'still PHP-execution-affecting; the sandbox check rejects it at write time',
            ],
        ];
    }

    public function test_inert_paths_keep_their_base_risk(): void
    {
        $inert = 'wp-content/agent2wp-sandbox/notes.txt';

        self::assertSame(RISK_HIGH, risk('agent2wp/write-file', ['path' => $inert]));
        self::assertSame(RISK_HIGH, risk('agent2wp/edit-file', ['path' => $inert]));
        self::assertSame(RISK_HIGH, risk('agent2wp/enable-file', ['path' => $inert]));
    }

    // -------------------------------------------------------------------------
    // 12-16. Traversal, encoding, symlinks, unresolvable and outside-base paths
    // -------------------------------------------------------------------------

    public function test_path_escaping_the_base_directory_fails_closed(): void
    {
        foreach (['wp-content/../../outside.php', '/etc/passwd', 'wp-content/../../../notes.txt'] as $path) {
            self::assertSame(RISK_CRITICAL, risk('agent2wp/write-file', ['path' => $path]), $path);
        }
    }

    /**
     * Percent-encoded traversal is not decoded, so it stays inside the base
     * directory and is classified on its literal (inert) resolved path.
     *
     * The security property under test is that encoding cannot *escape*; it is
     * not a way to reach a lower risk level for a PHP target either — the
     * companion assertion covers an encoded path ending in .php.
     */
    public function test_encoded_traversal_is_not_decoded_and_cannot_escape(): void
    {
        self::assertSame(
            RISK_HIGH,
            risk('agent2wp/write-file', ['path' => 'wp-content/%2e%2e%2f%2e%2e%2fetc/passwd']),
            'stays inside the base directory as a literal directory name',
        );

        self::assertSame(
            RISK_CRITICAL,
            risk('agent2wp/write-file', ['path' => 'wp-content/%2e%2e%2fagent2wp-sandbox/foo.php']),
            'an encoded path still ending in .php is PHP-execution-affecting',
        );
    }

    public function test_symlinked_parent_directory_cannot_disguise_a_php_target(): void
    {
        $sandbox = realpath(AGENT2WP_SANDBOX_DIR);
        self::assertIsString($sandbox);

        $link = ABSPATH . 'wp-content/registry-link';
        if (!@symlink($sandbox, $link)) {
            self::markTestSkipped('The filesystem does not permit symlink creation.');
        }

        try {
            self::assertSame(
                RISK_CRITICAL,
                risk('agent2wp/write-file', ['path' => 'wp-content/registry-link/foo.php']),
                'the symlinked parent resolves to the real sandbox path',
            );
        } finally {
            unlink($link);
        }
    }

    /**
     * @dataProvider unresolvableInputProvider
     */
    public function test_unresolvable_or_missing_path_input_fails_closed(mixed $input, string $why): void
    {
        self::assertSame(RISK_CRITICAL, risk('agent2wp/write-file', $input), $why);
    }

    /**
     * @return array<string, array{mixed, string}>
     */
    public static function unresolvableInputProvider(): array
    {
        return [
            'null input' => [null, 'no input at all'],
            'empty array' => [[], 'no path key'],
            'empty string path' => [['path' => ''], 'empty path'],
            'whitespace path' => [['path' => '   '], 'blank path'],
            'non-string path' => [['path' => 123], 'wrong type'],
            'array path' => [['path' => ['a']], 'wrong type'],
            'null path' => [['path' => null], 'null path'],
            'scalar input' => ['wp-content/foo.php', 'input is not an array'],
        ];
    }

    // -------------------------------------------------------------------------
    // 17. Registry stability
    // -------------------------------------------------------------------------

    public function test_classification_is_deterministic(): void
    {
        $first = descriptor('agent2wp/write-file', ['path' => 'wp-content/agent2wp-sandbox/foo.php']);

        for ($i = 0; $i < 5; $i++) {
            self::assertSame($first, descriptor('agent2wp/write-file', [
                'path' => 'wp-content/agent2wp-sandbox/foo.php',
            ]));
        }

        self::assertSame(
            [
                'ability' => 'agent2wp/write-file',
                'state' => STATE_CLASSIFIED,
                'risk' => RISK_CRITICAL,
                'path_sensitive' => true,
            ],
            $first,
        );
    }

    public function test_every_table_entry_uses_a_valid_risk_level(): void
    {
        $valid = [RISK_LOW, RISK_MEDIUM, RISK_HIGH, RISK_CRITICAL];

        foreach (risk_table() as $ability => $risk) {
            self::assertContains($risk, $valid, $ability . ' has an invalid risk level');
        }
    }

    // -------------------------------------------------------------------------

    /**
     * Discover every ability name registered in this repository.
     *
     * Scans for wp_register_ability() calls so the completeness test tracks the
     * real registration set. Dynamically-named registrations (the per-Skill
     * prompt family) interpolate a variable and are excluded here; they are
     * covered by test_dynamic_skill_prompt_family_is_classified().
     *
     * @return array<string, string> Ability name => relative file it is registered in.
     */
    private static function registeredAbilityNames(): array
    {
        $root = dirname(__DIR__, 2);
        $found = [];

        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(
            $root . '/includes',
            \FilesystemIterator::SKIP_DOTS,
        ));

        /** @var \SplFileInfo $file */
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php') {
                continue;
            }

            $source = file_get_contents($file->getPathname());
            if ($source === false) {
                continue;
            }

            $matches = [];
            preg_match_all('/wp_register_ability\(\s*[\'"]([^\'"]+)[\'"]/', $source, $matches);

            foreach ($matches[1] as $name) {
                // Skip interpolated names such as "agent2wp/skill-prompt-{$slug}".
                if (str_contains($name, '{$')) {
                    continue;
                }

                $found[$name] = ltrim(str_replace($root, '', $file->getPathname()), '/');
            }
        }

        return $found;
    }
}
