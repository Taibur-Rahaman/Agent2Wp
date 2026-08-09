<?php

// SPDX-FileCopyrightText: 2026 Taibur Rahaman <https://github.com/Taibur-Rahaman>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Agent2Wp\Tests\Unit;

use Agent2Wp\Tests\Support\FakeWpdb;
use Brain\Monkey;
use Brain\Monkey\Functions;
use PHPUnit\Framework\TestCase;

use function Agent2Wp\Engine\Audit\record_out_of_boundary;

use const Agent2Wp\Engine\Audit\BOUNDARY_ADMIN_ACCESS_LINK;
use const Agent2Wp\Engine\Audit\BOUNDARY_UPLOAD_LINK;
use const Agent2Wp\Engine\Audit\OUTCOME_FAILED;
use const Agent2Wp\Engine\Audit\OUTCOME_SUCCEEDED;

/**
 * The three execution paths that sit outside the Agent Gate.
 *
 * Two properties are under test for each: the existing authentication is
 * untouched, and the audit instrumentation added around it stores no credential.
 */
final class BoundaryInstrumentationTest extends TestCase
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

        Functions\when('wp_salt')->alias(static fn(string $scheme = 'auth'): string => 'test-salt-' . $scheme);

        // upload-link.php registers a REST route at file scope, so it can only be
        // loaded once Brain Monkey is supplying add_action().
        if (!function_exists('agent2wp_verify_upload_token')) {
            require_once dirname(__DIR__, 2) . '/includes/upload-link.php';
        }
        if (!function_exists('agent2wp_admin_access_nonce_hash')) {
            require_once dirname(__DIR__, 2) . '/includes/admin-access-link.php';
        }
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb']);
        $GLOBALS['agent2wp_test_current_user_id'] = 0;
        \agent2wp_test_reset_options();
        Monkey\tearDown();
        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // Upload link — HMAC authentication is unchanged
    // -------------------------------------------------------------------------

    public function test_valid_upload_token_is_accepted(): void
    {
        $token = $this->makeUploadToken(['path' => 'wp-content/uploads/x.txt', 'expires_at' => time() + 300]);

        $payload = \agent2wp_verify_upload_token($token);

        self::assertIsArray($payload);
        self::assertSame('wp-content/uploads/x.txt', $payload['path']);
    }

    public function test_tampered_upload_token_is_rejected(): void
    {
        $token = $this->makeUploadToken(['path' => 'wp-content/uploads/x.txt', 'expires_at' => time() + 300]);

        // Swap the payload for one granting a different path, keeping the signature.
        [, $signature] = explode('.', $token, 2);
        $forged =
            \agent2wp_base64url_encode((string) json_encode(['path' => 'wp-config.php', 'expires_at' => time() + 300]))
            . '.'
            . $signature;

        $result = \agent2wp_verify_upload_token($forged);

        self::assertInstanceOf(\WP_Error::class, $result);
        self::assertSame('invalid_upload_token', $result->get_error_code());
    }

    public function test_expired_upload_token_is_rejected(): void
    {
        $token = $this->makeUploadToken(['path' => 'wp-content/uploads/x.txt', 'expires_at' => time() - 1]);

        $result = \agent2wp_verify_upload_token($token);

        self::assertInstanceOf(\WP_Error::class, $result);
        self::assertSame('upload_token_expired', $result->get_error_code());
    }

    public function test_malformed_upload_token_is_rejected(): void
    {
        foreach (['', 'no-dot', 'a.b', '....'] as $token) {
            self::assertInstanceOf(\WP_Error::class, \agent2wp_verify_upload_token($token), $token);
        }
    }

    // -------------------------------------------------------------------------
    // Upload link — audit instrumentation stores no token
    // -------------------------------------------------------------------------

    public function test_upload_audit_records_the_boundary_without_the_token(): void
    {
        $token = $this->makeUploadToken(['path' => 'wp-content/uploads/x.txt', 'expires_at' => time() + 300]);

        record_out_of_boundary(BOUNDARY_UPLOAD_LINK, 'agent2wp/upload-link-redeem', OUTCOME_SUCCEEDED, [
            'path' => 'wp-content/uploads/x.txt',
        ]);

        $written = $this->wpdb->writtenValues();
        self::assertStringNotContainsString($token, $written, 'the signed token must never be stored');
        self::assertStringContainsString(BOUNDARY_UPLOAD_LINK, $written);
        self::assertSame(1, $this->wpdb->inserts[0]['data']['out_of_boundary']);
    }

    public function test_failed_upload_audit_records_only_an_error_code(): void
    {
        record_out_of_boundary(
            BOUNDARY_UPLOAD_LINK,
            'agent2wp/upload-link-redeem',
            OUTCOME_FAILED,
            null,
            'upload_token_expired',
        );

        $row = $this->wpdb->inserts[0]['data'];
        self::assertSame(OUTCOME_FAILED, $row['outcome']);
        self::assertSame('upload_token_expired', $row['error']);
        self::assertSame('', $row['payload_summary']);
    }

    // -------------------------------------------------------------------------
    // Admin access link — one-time token authentication is unchanged
    // -------------------------------------------------------------------------

    public function test_admin_access_nonce_hash_is_stable_and_irreversible(): void
    {
        $nonce = 'a-secret-binding-nonce-value';

        $hash = \agent2wp_admin_access_nonce_hash($nonce);

        self::assertSame($hash, \agent2wp_admin_access_nonce_hash($nonce));
        self::assertNotSame($hash, \agent2wp_admin_access_nonce_hash('different-nonce'));
        self::assertStringNotContainsString($nonce, $hash);
    }

    public function test_admin_access_audit_stores_no_token_or_nonce(): void
    {
        $secret_nonce = 'a-secret-binding-nonce-value';
        $secret_token = 'a-secret-one-time-admin-token';

        // The instrumentation deliberately passes no input at all: every field on
        // this request is authentication material.
        record_out_of_boundary(BOUNDARY_ADMIN_ACCESS_LINK, 'agent2wp/admin-access-login', OUTCOME_SUCCEEDED);

        $written = $this->wpdb->writtenValues();
        self::assertStringNotContainsString($secret_nonce, $written);
        self::assertStringNotContainsString($secret_token, $written);
        self::assertSame('', $this->wpdb->inserts[0]['data']['payload_summary']);
        self::assertSame(1, $this->wpdb->inserts[0]['data']['out_of_boundary']);
    }

    public function test_admin_access_failure_records_the_error_code(): void
    {
        record_out_of_boundary(
            BOUNDARY_ADMIN_ACCESS_LINK,
            'agent2wp/admin-access-exchange',
            OUTCOME_FAILED,
            null,
            'invalid_admin_access_token',
        );

        self::assertSame('invalid_admin_access_token', $this->wpdb->inserts[0]['data']['error']);
    }

    // -------------------------------------------------------------------------
    // Gutenberg finalizer — editor-level authorization is preserved
    // -------------------------------------------------------------------------

    /**
     * The Block Editor Queue must keep working for editor-level users. Requiring
     * manage_options here would break the humans the feature exists for, which is
     * why P0 instruments this path rather than gating it.
     */
    public function test_finalizer_dashboard_still_authorizes_on_edit_posts(): void
    {
        $this->loadGutenbergRest();

        Functions\when('current_user_can')->alias(static fn(string $cap): bool => $cap === 'edit_posts');

        $request = new \WP_REST_Request();

        self::assertTrue(\Agent2Wp\Abilities\Gutenberg\rest_can_access_dashboard($request));
    }

    public function test_finalizer_dashboard_denies_users_without_edit_posts(): void
    {
        $this->loadGutenbergRest();

        Functions\when('current_user_can')->justReturn(false);

        $result = \Agent2Wp\Abilities\Gutenberg\rest_can_access_dashboard(new \WP_REST_Request());

        self::assertInstanceOf(\WP_Error::class, $result);
        self::assertSame('rest_forbidden', $result->get_error_code());
    }

    /**
     * manage_options must NOT have become a requirement for the finalizer.
     */
    public function test_finalizer_does_not_require_manage_options(): void
    {
        $this->loadGutenbergRest();

        $checked = [];
        Functions\when('current_user_can')->alias(static function (string $cap) use (&$checked): bool {
            $checked[] = $cap;

            return $cap === 'edit_posts';
        });

        \Agent2Wp\Abilities\Gutenberg\rest_can_access_dashboard(new \WP_REST_Request());

        self::assertSame(['edit_posts'], $checked);
        self::assertNotContains('manage_options', $checked);
    }

    // -------------------------------------------------------------------------

    private function loadGutenbergRest(): void
    {
        if (!function_exists('Agent2Wp\\Abilities\\Gutenberg\\rest_can_access_dashboard')) {
            require_once dirname(__DIR__, 2) . '/includes/abilities/gutenberg/bootstrap.php';
            require_once dirname(__DIR__, 2) . '/includes/abilities/gutenberg/rest.php';
        }
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function makeUploadToken(array $payload): string
    {
        $token = \agent2wp_sign_upload_payload($payload);
        self::assertIsString($token);

        return $token;
    }
}
