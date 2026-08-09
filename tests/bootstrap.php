<?php

// SPDX-FileCopyrightText: 2026 Taibur Rahaman <https://github.com/Taibur-Rahaman>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

/**
 * PHPUnit bootstrap for Agent2Wp unit tests.
 *
 * These are pure unit tests: WordPress is never loaded. Brain Monkey supplies the
 * hook functions (apply_filters, add_filter, ...) once a test calls Monkey\setUp(),
 * and individual tests stub the handful of WordPress functions they touch.
 *
 * Filesystem helpers are exercised against a real temporary directory tree because
 * agent2wp_resolve_path() relies on realpath() semantics — symlink resolution and
 * traversal collapsing cannot be faithfully mocked.
 */

require_once dirname(__DIR__) . '/vendor/autoload.php';

// -----------------------------------------------------------------------------
// Fixture root — a real directory tree standing in for a WordPress install.
// -----------------------------------------------------------------------------

$agent2wp_test_root = sys_get_temp_dir() . '/agent2wp-tests-' . getmypid();

// A stale root from a killed run would poison realpath() results.
if (is_dir($agent2wp_test_root)) {
    agent2wp_test_rmdir_recursive($agent2wp_test_root);
}

@mkdir($agent2wp_test_root . '/wp-content/agent2wp-sandbox', 0777, true);
@mkdir($agent2wp_test_root . '/wp-content/plugins', 0777, true);
@mkdir($agent2wp_test_root . '/wp-includes', 0777, true);
@mkdir($agent2wp_test_root . '/wp-admin/includes', 0777, true);

// Engine\Install requires wp-admin/includes/upgrade.php for dbDelta(). Provide a
// recording stub at the fixture path so installation can be exercised.
file_put_contents($agent2wp_test_root . '/wp-admin/includes/upgrade.php', <<<'STUB'
    <?php
    if (!function_exists('dbDelta')) {
        function dbDelta(string $sql): array
        {
            $GLOBALS['agent2wp_test_dbdelta_calls'][] = $sql;

            return [];
        }
    }
    STUB);

$agent2wp_test_root = realpath($agent2wp_test_root);
if ($agent2wp_test_root === false) {
    fwrite(STDERR, "Agent2Wp tests: could not create the fixture root.\n");
    exit(1);
}

register_shutdown_function(static function () use ($agent2wp_test_root): void {
    agent2wp_test_rmdir_recursive($agent2wp_test_root);
});

/**
 * Remove a directory tree without following symlinks out of it.
 */
function agent2wp_test_rmdir_recursive(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }

    $entries = scandir($dir);
    if ($entries === false) {
        return;
    }

    foreach ($entries as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }

        $path = $dir . '/' . $entry;

        // is_dir() follows symlinks; unlink the link itself rather than its target.
        if (is_link($path)) {
            unlink($path);
            continue;
        }

        if (is_dir($path)) {
            agent2wp_test_rmdir_recursive($path);
            continue;
        }

        unlink($path);
    }

    rmdir($dir);
}

// -----------------------------------------------------------------------------
// WordPress constants that Agent2Wp reads. Mirrors stubs/wordpress-constants.php,
// but pointed at the fixture root so realpath() has something real to resolve.
// -----------------------------------------------------------------------------

define('ABSPATH', $agent2wp_test_root . '/');
define('WP_CONTENT_DIR', $agent2wp_test_root . '/wp-content');
define('WP_PLUGIN_DIR', $agent2wp_test_root . '/wp-content/plugins');
define('WPINC', 'wp-includes');

define('MINUTE_IN_SECONDS', 60);
define('HOUR_IN_SECONDS', 3600);
define('DAY_IN_SECONDS', 86400);
define('WEEK_IN_SECONDS', 604800);
define('MONTH_IN_SECONDS', 2592000);
define('YEAR_IN_SECONDS', 31536000);

// Defined by agent2wp.php in production; the sandbox helpers read it directly.
define('AGENT2WP_SANDBOX_DIR', WP_CONTENT_DIR . '/agent2wp-sandbox/');
define('AGENT2WP_VERSION', 'test');
define('AGENT2WP_MAX_EXECUTION_TIME', 30);

// -----------------------------------------------------------------------------
// Minimal WordPress shims. Only what the code under test actually calls.
// Brain Monkey owns the hook functions, so nothing here may define them.
// -----------------------------------------------------------------------------

if (!class_exists('WP_Error')) {
    /**
     * Minimal stand-in for WP_Error carrying the surface Agent2Wp uses.
     */
    class WP_Error
    {
        /** @var array<string, list<string>> */
        protected array $errors = [];

        /** @var array<string, mixed> */
        protected array $error_data = [];

        public function __construct(string $code = '', string $message = '', mixed $data = null)
        {
            if ($code === '') {
                return;
            }

            $this->errors[$code][] = $message;

            if ($data !== null) {
                $this->error_data[$code] = $data;
            }
        }

        public function get_error_code(): string
        {
            $codes = array_keys($this->errors);

            return $codes === [] ? '' : (string) $codes[0];
        }

        public function get_error_message(string $code = ''): string
        {
            if ($code === '') {
                $code = $this->get_error_code();
            }

            return $this->errors[$code][0] ?? '';
        }

        public function get_error_data(string $code = ''): mixed
        {
            if ($code === '') {
                $code = $this->get_error_code();
            }

            return $this->error_data[$code] ?? null;
        }
    }
}

if (!function_exists('is_wp_error')) {
    function is_wp_error(mixed $thing): bool
    {
        return $thing instanceof WP_Error;
    }
}

/*
 * The translation functions are declared here rather than stubbed through Brain
 * Monkey because Agent2Wp calls them with a named argument — __('...', domain:
 * 'agent2wp') — and Brain Monkey's generated stubs have a fixed parameter list
 * that rejects it. These mirror the real WordPress signatures.
 */

if (!function_exists('__')) {
    function __(string $text, string $domain = 'default'): string
    {
        return $text;
    }
}

if (!function_exists('esc_html__')) {
    function esc_html__(string $text, string $domain = 'default'): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}

if (!function_exists('esc_html')) {
    function esc_html(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }
}

/*
 * Options are backed by a test-controlled store for the same reason as the
 * translation functions above: Agent2Wp calls get_option() with a named argument
 * — get_option('agent2wp_ability_rules', default_value: []) — which Brain
 * Monkey's fixed-signature stubs reject. This mirrors the WordPress 6.9
 * signature, where the second parameter is $default_value.
 */

/** @var array<string, mixed> */
$GLOBALS['agent2wp_test_options'] = [];

/** @var list<string> */
$GLOBALS['agent2wp_test_dbdelta_calls'] = [];

if (!function_exists('get_option')) {
    function get_option(string $option, mixed $default_value = false): mixed
    {
        return $GLOBALS['agent2wp_test_options'][$option] ?? $default_value;
    }
}

/**
 * Set an option value for the current test.
 */
function agent2wp_test_set_option(string $option, mixed $value): void
{
    $GLOBALS['agent2wp_test_options'][$option] = $value;
}

/**
 * Clear every option value. Call from tearDown so tests cannot leak into each other.
 */
function agent2wp_test_reset_options(): void
{
    $GLOBALS['agent2wp_test_options'] = [];
}

// helpers.php is a pure set of function declarations behind an ABSPATH guard,
// so it can be loaded without WordPress now that the constants above exist.
require_once dirname(__DIR__) . '/includes/helpers.php';

// Engine modules under test. Loaded after helpers.php, mirroring agent2wp.php.

// Minimal WordPress shims used by the engine's audit and install modules.
if (!function_exists('wp_generate_uuid4')) {
    function wp_generate_uuid4(): string
    {
        return sprintf(
            '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            random_int(0, 0xffff),
            random_int(0, 0xffff),
            random_int(0, 0xffff),
            random_int(0, 0x0fff) | 0x4000,
            random_int(0, 0x3fff) | 0x8000,
            random_int(0, 0xffff),
            random_int(0, 0xffff),
            random_int(0, 0xffff),
        );
    }
}

if (!function_exists('wp_json_encode')) {
    function wp_json_encode(mixed $data, int $options = 0, int $depth = 512): string|false
    {
        return json_encode($data, $options, $depth);
    }
}

if (!function_exists('get_current_user_id')) {
    function get_current_user_id(): int
    {
        return (int) ($GLOBALS['agent2wp_test_current_user_id'] ?? 0);
    }
}

if (!function_exists('add_option')) {
    function add_option(string $option, mixed $value = '', mixed $deprecated = '', mixed $autoload = null): bool
    {
        if (array_key_exists($option, $GLOBALS['agent2wp_test_options'])) {
            return false;
        }
        $GLOBALS['agent2wp_test_options'][$option] = $value;

        return true;
    }
}

if (!function_exists('update_option')) {
    function update_option(string $option, mixed $value, mixed $autoload = null): bool
    {
        $GLOBALS['agent2wp_test_options'][$option] = $value;

        return true;
    }
}

// Engine modules under test. Loaded after helpers.php, mirroring agent2wp.php.
require_once dirname(__DIR__) . '/includes/engine/registry.php';
require_once dirname(__DIR__) . '/includes/engine/identity.php';
require_once dirname(__DIR__) . '/includes/engine/audit.php';
require_once dirname(__DIR__) . '/includes/engine/install.php';
require_once dirname(__DIR__) . '/includes/engine/resolver.php';
require_once dirname(__DIR__) . '/includes/engine/mode.php';
require_once dirname(__DIR__) . '/includes/engine/gate.php';

/**
 * Minimal WP_REST_Request stand-in for permission-callback tests.
 */
if (!class_exists('WP_REST_Request')) {
    class WP_REST_Request
    {
        /** @var array<string, mixed> */
        private array $params;

        /**
         * @param array<string, mixed> $params
         */
        public function __construct(array $params = [])
        {
            $this->params = $params;
        }

        /**
         * @return array<string, mixed>
         */
        public function get_params(): array
        {
            return $this->params;
        }

        /**
         * @return array<string, mixed>
         */
        public function get_query_params(): array
        {
            return $this->params;
        }

        /**
         * @return array<string, mixed>
         */
        public function get_url_params(): array
        {
            return $this->params;
        }

        public function get_header(string $name): ?string
        {
            $value = $this->params[$name] ?? null;

            return is_string($value) ? $value : null;
        }
    }
}

/**
 * Faithful stand-in for WordPress 6.9's WP_Ability.
 *
 * Reproduces the call path documented in php-stubs/wordpress-stubs:
 *
 *   execute() -> validate_input() -> check_permissions() -> invoke_callback()
 *             -> do_execute() -> validate_output()
 *
 * The resolver reads the invoking ability off the call stack, so the *shape* of
 * this class matters: check_permissions() must reach the permission callback
 * through an instance method, exactly as core does.
 *
 * This double proves the mechanism. It does not prove compatibility with any
 * particular WordPress build — live validation is a separate, pre-release step.
 */
if (!class_exists('WP_Ability')) {
    class WP_Ability
    {
        private string $name;

        /** @var callable */
        private $permission_callback;

        /** @var callable */
        private $execute_callback;

        /**
         * @param array<string, mixed> $args
         */
        public function __construct(string $name, array $args)
        {
            if (!is_callable($args['permission_callback'] ?? null)) {
                throw new InvalidArgumentException('permission_callback must be callable');
            }

            $this->name = $name;
            $this->permission_callback = $args['permission_callback'];
            $this->execute_callback = is_callable($args['execute_callback'] ?? null)
                ? $args['execute_callback']
                : static fn(): bool => true;
        }

        public function get_name(): string
        {
            return $this->name;
        }

        protected function invoke_callback(callable $callback, mixed $input = null): mixed
        {
            return $callback($input);
        }

        public function check_permissions(mixed $input = null): mixed
        {
            return $this->invoke_callback($this->permission_callback, $input);
        }

        protected function do_execute(mixed $input = null): mixed
        {
            return $this->invoke_callback($this->execute_callback, $input);
        }

        public function execute(mixed $input = null): mixed
        {
            $permission = $this->check_permissions($input);
            if ($permission !== true) {
                return $permission instanceof WP_Error
                    ? $permission
                    : new WP_Error('ability_permission_denied', 'Permission denied.');
            }

            return $this->do_execute($input);
        }
    }
}

if (!function_exists('get_transient')) {
    function get_transient(string $transient): mixed
    {
        return $GLOBALS['agent2wp_test_transients'][$transient] ?? false;
    }
}

if (!function_exists('set_transient')) {
    function set_transient(string $transient, mixed $value, int $expiration = 0): bool
    {
        $GLOBALS['agent2wp_test_transients'][$transient] = $value;

        return true;
    }
}

/** @var array<string, mixed> */
$GLOBALS['agent2wp_test_transients'] = [];

/**
 * Put the fixture into the "Agent2Wp enabled" state agent2wp_is_enabled() expects.
 */
function agent2wp_test_enable_abilities(string $domain = 'example.test'): void
{
    agent2wp_test_set_option('agent2wp_ai_abilities_enabled', '1');
    agent2wp_test_set_option('agent2wp_ai_abilities_domain', $domain);
}
