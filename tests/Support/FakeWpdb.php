<?php

// SPDX-FileCopyrightText: 2026 Taibur Rahaman <https://github.com/Taibur-Rahaman>
// SPDX-License-Identifier: AGPL-3.0-or-later

declare(strict_types=1);

namespace Agent2Wp\Tests\Support;

/**
 * Recording stand-in for $wpdb.
 *
 * Captures inserts and updates in memory so tests can assert on exactly what
 * would reach the database — which is how the audit tests prove that no raw
 * payload is ever written.
 */
final class FakeWpdb
{
    public string $prefix = 'wp_';

    public int $insert_id = 0;

    /** @var list<array{table: string, data: array<string, mixed>}> */
    public array $inserts = [];

    /** @var list<array{table: string, data: array<string, mixed>, where: array<string, mixed>}> */
    public array $updates = [];

    /** Set to true to simulate a database write failure. */
    public bool $fail_writes = false;

    /**
     * @param array<string, mixed> $data
     */
    public function insert(string $table, array $data): int|false
    {
        if ($this->fail_writes) {
            return false;
        }

        $this->inserts[] = ['table' => $table, 'data' => $data];
        $this->insert_id = count($this->inserts);

        return 1;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $where
     */
    public function update(string $table, array $data, array $where): int|false
    {
        if ($this->fail_writes) {
            return false;
        }

        $this->updates[] = ['table' => $table, 'data' => $data, 'where' => $where];

        return 1;
    }

    public function get_charset_collate(): string
    {
        return 'DEFAULT CHARACTER SET utf8mb4';
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function get_results(string $query, string $output = 'OBJECT'): array
    {
        return [];
    }

    public function prepare(string $query, mixed ...$args): string
    {
        return $query;
    }

    /**
     * Every field value that has reached this fake, flattened for leak assertions.
     */
    public function writtenValues(): string
    {
        return (string) json_encode([$this->inserts, $this->updates]);
    }
}
