<?php

// SPDX-FileCopyrightText: 2026 Taibur Rahaman <https://github.com/Taibur-Rahaman>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Agent2Wp\Tests\Unit;

use Agent2Wp\Tests\Support\FakeWpdb;
use Brain\Monkey;
use PHPUnit\Framework\TestCase;

use function Agent2Wp\Engine\Audit\record;
use function Agent2Wp\Engine\Audit\record_intent;
use function Agent2Wp\Engine\Audit\record_out_of_boundary;
use function Agent2Wp\Engine\Audit\record_outcome;
use function Agent2Wp\Engine\Audit\request_id;

use const Agent2Wp\Engine\Audit\BOUNDARY_ABILITY;
use const Agent2Wp\Engine\Audit\BOUNDARY_ADMIN_ACCESS_LINK;
use const Agent2Wp\Engine\Audit\BOUNDARY_GUTENBERG_FINALIZER;
use const Agent2Wp\Engine\Audit\BOUNDARY_UPLOAD_LINK;
use const Agent2Wp\Engine\Audit\OUTCOME_ALLOWED_UNOBSERVED;
use const Agent2Wp\Engine\Audit\OUTCOME_FAILED;
use const Agent2Wp\Engine\Audit\OUTCOME_INTENT;
use const Agent2Wp\Engine\Audit\OUTCOME_SUCCEEDED;

/**
 * Audit event semantics, asserted against what actually reaches the database.
 */
final class AuditEventTest extends TestCase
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
    // Intent and outcome
    // -------------------------------------------------------------------------

    public function test_intent_is_recorded_before_an_outcome_exists(): void
    {
        $id = record_intent('agent2wp/update-post', ['post_id' => 12]);

        self::assertGreaterThan(0, $id);

        $row = $this->lastInsert();
        self::assertSame(OUTCOME_INTENT, $row['outcome']);
        self::assertNull($row['completed_at'], 'intent rows have no completion time');
        self::assertNotSame('', $row['created_at']);
    }

    public function test_outcome_updates_the_intent_row(): void
    {
        $id = record_intent('agent2wp/update-post', ['post_id' => 12]);

        self::assertTrue(record_outcome($id, OUTCOME_SUCCEEDED, 'VERIFIED'));

        $update = $this->wpdb->updates[0];
        self::assertSame(['id' => $id], $update['where']);
        self::assertSame(OUTCOME_SUCCEEDED, $update['data']['outcome']);
        self::assertSame('VERIFIED', $update['data']['verification']);
        self::assertNotNull($update['data']['completed_at']);
    }

    public function test_outcome_is_ignored_for_an_invalid_row_id(): void
    {
        self::assertFalse(record_outcome(0, OUTCOME_SUCCEEDED));
        self::assertSame([], $this->wpdb->updates);
    }

    /**
     * REST and internal execution reach the permission callback but not the MCP
     * result filter, so their outcome is genuinely unobservable in P0. That state
     * is recorded explicitly rather than implied to be success.
     */
    public function test_allowed_unobserved_is_a_distinct_state(): void
    {
        record_intent('agent2wp/read-file', ['path' => 'wp-content/x.txt'], OUTCOME_ALLOWED_UNOBSERVED);

        $row = $this->lastInsert();
        self::assertSame(OUTCOME_ALLOWED_UNOBSERVED, $row['outcome']);
        self::assertNotSame(OUTCOME_SUCCEEDED, $row['outcome'], 'unobserved must never read as success');
        self::assertNull($row['completed_at']);
    }

    // -------------------------------------------------------------------------
    // Correlation
    // -------------------------------------------------------------------------

    public function test_request_id_is_stable_within_a_request(): void
    {
        self::assertSame(request_id(), request_id());
    }

    public function test_all_rows_from_one_request_share_a_correlation_id(): void
    {
        record_intent('agent2wp/read-file', ['path' => 'wp-content/a.txt']);
        record_intent('agent2wp/read-file', ['path' => 'wp-content/b.txt']);

        self::assertSame($this->wpdb->inserts[0]['data']['request_id'], $this->wpdb->inserts[1]['data']['request_id']);
        self::assertSame(request_id(), $this->wpdb->inserts[0]['data']['request_id']);
    }

    // -------------------------------------------------------------------------
    // Risk and classification are carried onto the record
    // -------------------------------------------------------------------------

    public function test_risk_is_recorded_from_the_registry(): void
    {
        record_intent('agent2wp/execute-php', ['code' => 'return 1;']);
        self::assertSame('CRITICAL', $this->lastInsert()['risk']);

        record_intent('agent2wp/read-file', ['path' => 'wp-content/x.txt']);
        self::assertSame('LOW', $this->lastInsert()['risk']);
    }

    public function test_path_sensitive_risk_escalation_is_recorded(): void
    {
        record_intent('agent2wp/write-file', ['path' => 'wp-content/agent2wp-sandbox/x.php']);

        $row = $this->lastInsert();
        self::assertSame('CRITICAL', $row['risk'], 'a PHP sandbox write is privilege-establishing');
        self::assertStringContainsString('php-execution-affecting', (string) $row['payload_summary']);
    }

    public function test_unknown_action_is_recorded_as_unknown_and_critical(): void
    {
        record_intent('some-plugin/unheard-of', []);

        $row = $this->lastInsert();
        self::assertSame('unknown', $row['action_state']);
        self::assertSame('CRITICAL', $row['risk']);
    }

    // -------------------------------------------------------------------------
    // Boundary flagging
    // -------------------------------------------------------------------------

    public function test_ability_events_are_inside_the_boundary(): void
    {
        record_intent('agent2wp/read-file', ['path' => 'wp-content/x.txt']);

        $row = $this->lastInsert();
        self::assertSame(BOUNDARY_ABILITY, $row['boundary']);
        self::assertSame(0, $row['out_of_boundary']);
    }

    /**
     * @dataProvider outOfBoundaryProvider
     */
    public function test_out_of_boundary_paths_are_flagged(string $boundary, string $action): void
    {
        record_out_of_boundary($boundary, $action, OUTCOME_SUCCEEDED);

        $row = $this->lastInsert();
        self::assertSame($boundary, $row['boundary']);
        self::assertSame(1, $row['out_of_boundary'], 'this path does not traverse the Agent Gate');
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function outOfBoundaryProvider(): array
    {
        return [
            'gutenberg finalizer' => [BOUNDARY_GUTENBERG_FINALIZER, 'agent2wp/gutenberg-finalizer-complete'],
            'upload link' => [BOUNDARY_UPLOAD_LINK, 'agent2wp/upload-link-redeem'],
            'admin access link' => [BOUNDARY_ADMIN_ACCESS_LINK, 'agent2wp/admin-access-login'],
        ];
    }

    public function test_out_of_boundary_failures_record_the_error_code_only(): void
    {
        record_out_of_boundary(
            BOUNDARY_UPLOAD_LINK,
            'agent2wp/upload-link-redeem',
            OUTCOME_FAILED,
            null,
            'invalid_upload_token',
        );

        $row = $this->lastInsert();
        self::assertSame(OUTCOME_FAILED, $row['outcome']);
        self::assertSame('invalid_upload_token', $row['error']);
    }

    /**
     * Token-route audits must carry no request input at all: every field on those
     * requests is authentication material.
     */
    public function test_token_route_audits_carry_no_input_derived_summary(): void
    {
        record_out_of_boundary(BOUNDARY_ADMIN_ACCESS_LINK, 'agent2wp/admin-access-login', OUTCOME_SUCCEEDED);

        $row = $this->lastInsert();
        self::assertSame('', $row['payload_summary']);
        self::assertSame(0, $row['payload_bytes']);
    }

    // -------------------------------------------------------------------------
    // Identity is carried onto the record
    // -------------------------------------------------------------------------

    public function test_identity_source_is_recorded(): void
    {
        record_intent('agent2wp/read-file', ['path' => 'wp-content/x.txt']);

        $row = $this->lastInsert();
        self::assertSame('wp_user_only', $row['identity_source']);
        self::assertSame(5, $row['user_id']);
        self::assertNull($row['session_ref']);
    }

    // -------------------------------------------------------------------------
    // Audit is observability, never authorization
    // -------------------------------------------------------------------------

    /**
     * A failed audit write must be swallowed. Stage 2 has no gate, so this cannot
     * change what executes; the property is pinned now so a later stage cannot
     * accidentally make execution depend on a successful insert.
     */
    public function test_write_failure_is_swallowed_and_reported_as_no_row(): void
    {
        $this->wpdb->fail_writes = true;

        self::assertSame(0, record_intent('agent2wp/read-file', ['path' => 'wp-content/x.txt']));
        self::assertFalse(record_outcome(1, OUTCOME_SUCCEEDED));
    }

    public function test_missing_wpdb_does_not_raise(): void
    {
        unset($GLOBALS['wpdb']);

        self::assertSame(0, record(['action' => 'agent2wp/read-file', 'input' => null]));
    }

    // -------------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function lastInsert(): array
    {
        self::assertNotEmpty($this->wpdb->inserts, 'expected an audit row to be written');

        return $this->wpdb->inserts[count($this->wpdb->inserts) - 1]['data'];
    }
}
