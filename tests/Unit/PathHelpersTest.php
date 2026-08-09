<?php

// SPDX-FileCopyrightText: 2026 Taibur Rahaman <https://github.com/Taibur-Rahaman>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Agent2Wp\Tests\Unit;

use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;

/**
 * Characterization tests for the filesystem and environment helpers.
 *
 * These helpers were previously untested and are load-bearing for security:
 * the Stage 1 risk classifier reuses agent2wp_resolve_path() and
 * agent2wp_path_requires_php_sandbox() rather than reimplementing path
 * normalization, so their behavior is pinned here first.
 *
 * @covers ::agent2wp_normalize_absolute_path
 * @covers ::agent2wp_resolve_path
 * @covers ::agent2wp_path_requires_php_sandbox
 * @covers ::agent2wp_check_php_execution_sandbox
 * @covers ::agent2wp_validate_sandbox_path
 * @covers ::agent2wp_is_disabled_file
 * @covers ::agent2wp_looks_like_production
 */
final class PathHelpersTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Monkey\setUp();
    }

    protected function tearDown(): void
    {
        Monkey\tearDown();
        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // agent2wp_normalize_absolute_path
    // -------------------------------------------------------------------------

    /**
     * @dataProvider normalizationProvider
     */
    public function test_normalize_absolute_path_collapses_traversal(string $input, string $expected): void
    {
        self::assertSame($expected, agent2wp_normalize_absolute_path($input));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function normalizationProvider(): array
    {
        return [
            'plain absolute' => ['/var/www/site', '/var/www/site'],
            'single dot' => ['/var/./www', '/var/www'],
            'double dot' => ['/var/www/../log', '/var/log'],
            'trailing double dot' => ['/var/www/..', '/var'],
            'repeated slashes' => ['/var//www///site', '/var/www/site'],
            'stacked traversal' => ['/a/b/c/../../d', '/a/d'],
            'traversal past root' => ['/../../etc/passwd', '/etc/passwd'],
            'backslashes normalized' => ['/var\\www\\site', '/var/www/site'],
            'relative stays relative' => ['a/b/../c', 'a/c'],
        ];
    }

    // -------------------------------------------------------------------------
    // agent2wp_resolve_path — traversal and base-directory confinement
    // -------------------------------------------------------------------------

    public function test_relative_path_is_resolved_under_abspath(): void
    {
        $resolved = agent2wp_resolve_path('wp-content/agent2wp-sandbox/foo.php');

        self::assertIsString($resolved);
        self::assertSame($this->sandboxDir() . 'foo.php', $resolved);
    }

    public function test_nested_relative_path_is_resolved_under_abspath(): void
    {
        $resolved = agent2wp_resolve_path('wp-content/agent2wp-sandbox/subdir/foo.php');

        self::assertIsString($resolved);
        self::assertSame($this->sandboxDir() . 'subdir/foo.php', $resolved);
    }

    public function test_traversal_back_into_sandbox_resolves_to_the_sandbox(): void
    {
        // "../agent2wp-sandbox/foo.php" from wp-content/plugins lands back in the sandbox.
        $resolved = agent2wp_resolve_path('wp-content/plugins/../agent2wp-sandbox/foo.php');

        self::assertIsString($resolved);
        self::assertSame($this->sandboxDir() . 'foo.php', $resolved);
    }

    public function test_traversal_outside_the_base_directory_is_rejected(): void
    {
        $resolved = agent2wp_resolve_path('wp-content/../../outside.php');

        self::assertInstanceOf(\WP_Error::class, $resolved);
        self::assertSame('path_outside_base', $resolved->get_error_code());
    }

    public function test_absolute_path_outside_the_base_directory_is_rejected(): void
    {
        $resolved = agent2wp_resolve_path('/etc/passwd');

        self::assertInstanceOf(\WP_Error::class, $resolved);
        self::assertSame('path_outside_base', $resolved->get_error_code());
    }

    /**
     * Percent-encoded traversal must NOT be decoded into a real traversal.
     *
     * The helpers treat "%2e%2e" as an ordinary directory name, so the path stays
     * confined. If a future change introduces urldecode() before normalization,
     * this test fails — which is the point.
     */
    public function test_encoded_traversal_does_not_escape_the_base_directory(): void
    {
        $resolved = agent2wp_resolve_path('wp-content/%2e%2e%2f%2e%2e%2fetc/passwd');

        self::assertIsString($resolved);
        self::assertStringStartsWith(realpath(ABSPATH) . '/', $resolved);
        self::assertStringNotContainsString('/etc/passwd', $resolved);
    }

    public function test_missing_intermediate_directories_still_resolve(): void
    {
        $resolved = agent2wp_resolve_path('wp-content/agent2wp-sandbox/does/not/exist/yet.php');

        self::assertIsString($resolved);
        self::assertSame($this->sandboxDir() . 'does/not/exist/yet.php', $resolved);
    }

    public function test_must_exist_returns_error_for_missing_path(): void
    {
        $resolved = agent2wp_resolve_path('wp-content/agent2wp-sandbox/absent.php', must_exist: true);

        self::assertInstanceOf(\WP_Error::class, $resolved);
        self::assertSame('path_not_found', $resolved->get_error_code());
    }

    /**
     * A symlinked parent directory is resolved to its real target, so a symlink
     * cannot disguise a sandbox path as something else (or vice versa).
     */
    public function test_symlinked_parent_directory_resolves_to_its_real_target(): void
    {
        $link = ABSPATH . 'wp-content/linked-sandbox';
        if (!@symlink($this->sandboxDir(), $link)) {
            self::markTestSkipped('The filesystem does not permit symlink creation.');
        }

        try {
            $resolved = agent2wp_resolve_path('wp-content/linked-sandbox/foo.php');

            self::assertIsString($resolved);
            self::assertSame($this->sandboxDir() . 'foo.php', $resolved);
        } finally {
            unlink($link);
        }
    }

    // -------------------------------------------------------------------------
    // agent2wp_path_requires_php_sandbox — which paths can affect PHP execution
    // -------------------------------------------------------------------------

    /**
     * @dataProvider phpExecutionAffectingProvider
     */
    public function test_path_requires_php_sandbox(string $path, bool $expected, string $why): void
    {
        self::assertSame($expected, agent2wp_path_requires_php_sandbox($path), $why);
    }

    /**
     * @return array<string, array{string, bool, string}>
     */
    public static function phpExecutionAffectingProvider(): array
    {
        return [
            'php file' => ['/site/wp-content/agent2wp-sandbox/foo.php', true, '.php executes'],
            'nested php file' => ['/site/wp-content/agent2wp-sandbox/subdir/foo.php', true, '.php executes'],
            'uppercase extension' => ['/site/wp-content/agent2wp-sandbox/FOO.PHP', true, 'extension is lowercased'],
            'user ini' => ['/site/wp-content/agent2wp-sandbox/.user.ini', true, 'can set auto_prepend_file'],
            'htaccess' => ['/site/wp-content/agent2wp-sandbox/.htaccess', true, 'can set php_value'],
            'php ini' => ['/site/wp-content/agent2wp-sandbox/php.ini', true, 'alters PHP config'],
            'dot php ini' => ['/site/wp-content/agent2wp-sandbox/.php.ini', true, 'alters PHP config'],
            'web config' => ['/site/wp-content/agent2wp-sandbox/web.config', true, 'alters IIS handler config'],
            'plain text' => ['/site/wp-content/agent2wp-sandbox/notes.txt', false, 'inert'],
            'json' => ['/site/wp-content/agent2wp-sandbox/data.json', false, 'inert'],
        ];
    }

    /**
     * Documents a real gap that the Stage 1 classifier must close.
     *
     * "foo.php.disabled" has the extension "disabled", so this predicate returns
     * false even though agent2wp_enable_file() can rename it back to "foo.php"
     * and make it execute. The Stage 1 risk classifier therefore strips a trailing
     * ".disabled" before calling this function. This assertion pins the current
     * behavior so that the classifier's compensation stays visible and required.
     */
    public function test_disabled_suffix_currently_hides_php_from_this_predicate(): void
    {
        self::assertFalse(
            agent2wp_path_requires_php_sandbox('/site/wp-content/agent2wp-sandbox/foo.php.disabled'),
            'Known gap: the Stage 1 classifier must strip ".disabled" before classifying.',
        );

        self::assertTrue(
            agent2wp_path_requires_php_sandbox('/site/wp-content/agent2wp-sandbox/foo.php'),
            'The same path without the suffix is PHP-execution-affecting.',
        );
    }

    public function test_is_disabled_file_detects_the_suffix(): void
    {
        self::assertTrue(agent2wp_is_disabled_file('/site/foo.php.disabled'));
        self::assertFalse(agent2wp_is_disabled_file('/site/foo.php'));
    }

    // -------------------------------------------------------------------------
    // Sandbox boundary enforcement
    // -------------------------------------------------------------------------

    public function test_php_inside_the_sandbox_passes_the_execution_boundary(): void
    {
        $result = agent2wp_check_php_execution_sandbox($this->sandboxDir() . 'feature.php');

        self::assertTrue($result);
    }

    public function test_php_outside_the_sandbox_is_rejected(): void
    {
        $result = agent2wp_check_php_execution_sandbox(ABSPATH . 'wp-content/plugins/evil.php');

        self::assertInstanceOf(\WP_Error::class, $result);
        self::assertSame('php_sandbox_required', $result->get_error_code());
    }

    public function test_non_php_outside_the_sandbox_is_allowed(): void
    {
        // Intentional: the sandbox is not a boundary for ordinary file writes.
        self::assertTrue(agent2wp_check_php_execution_sandbox(ABSPATH . 'wp-content/uploads/notes.txt'));
    }

    public function test_validate_sandbox_path_rejects_paths_outside_the_sandbox(): void
    {
        $result = agent2wp_validate_sandbox_path(ABSPATH . 'wp-content/plugins/evil.php');

        self::assertInstanceOf(\WP_Error::class, $result);
        self::assertSame('outside_sandbox', $result->get_error_code());
    }

    public function test_validate_sandbox_path_accepts_paths_inside_the_sandbox(): void
    {
        self::assertTrue(agent2wp_validate_sandbox_path($this->sandboxDir() . 'feature.php'));
    }

    public function test_reject_final_path_symlink_blocks_symlinked_targets(): void
    {
        $target = $this->sandboxDir() . 'real.txt';
        $link = $this->sandboxDir() . 'link.txt';
        file_put_contents($target, 'x');

        if (!@symlink($target, $link)) {
            unlink($target);
            self::markTestSkipped('The filesystem does not permit symlink creation.');
        }

        try {
            $result = agent2wp_reject_final_path_symlink($link);

            self::assertInstanceOf(\WP_Error::class, $result);
            self::assertSame('symlink_write_rejected', $result->get_error_code());
            self::assertTrue(agent2wp_reject_final_path_symlink($target));
        } finally {
            unlink($link);
            unlink($target);
        }
    }

    // -------------------------------------------------------------------------
    // agent2wp_looks_like_production — the basis for the Stage 3 mode default
    // -------------------------------------------------------------------------

    /**
     * @dataProvider productionHostProvider
     */
    public function test_looks_like_production(string $host, bool $expected): void
    {
        Functions\when('home_url')->justReturn('https://' . $host);
        Functions\when('wp_parse_url')
            ->alias(static fn(string $url, int $component = -1): mixed => parse_url($url, $component));
        Functions\when('wp_get_environment_type')->justReturn('production');

        self::assertSame($expected, agent2wp_looks_like_production());
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function productionHostProvider(): array
    {
        return [
            'live domain' => ['example.com', true],
            'www live domain' => ['www.acme-corp.com', true],
            'localhost' => ['localhost', false],
            'test tld' => ['mysite.test', false],
            'local tld' => ['mysite.local', false],
            'dev tld' => ['mysite.dev', false],
            'staging subdomain' => ['staging.example.com', false],
            'dev subdomain' => ['dev.example.com', false],
            'ipv4 literal' => ['127.0.0.1', false],
            'host with port' => ['localhost:8080', false],
        ];
    }

    // -------------------------------------------------------------------------

    /**
     * Absolute sandbox directory with a trailing slash, symlinks resolved.
     */
    private function sandboxDir(): string
    {
        $real = realpath(AGENT2WP_SANDBOX_DIR);
        self::assertIsString($real, 'The sandbox fixture directory should exist.');

        return $real . '/';
    }
}
