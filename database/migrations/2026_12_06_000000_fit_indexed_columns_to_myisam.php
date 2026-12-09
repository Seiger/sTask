<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * Restore the indexes a MyISAM site never got.
 *
 * Before 2.3.3 the indexed strings were VARCHAR(255): 1020 bytes in utf8mb4, over the MyISAM key limit
 * of 1000 (and identifier + action over it in utf8mb3 too). The create then stopped after the table
 * existed, and the next migrate skipped the existing table, so workers and tasks were stored without
 * their keys. This shortens those columns to the lengths the create migrations use now (only where no
 * stored value is longer) and adds every missing index. Tables with all their indexes are left alone,
 * so the 255-character columns of sites that never failed stay as they are.
 *
 * @since 2.3.3
 */
return new class extends Migration {
    /** Column => characters and how the create migrations define it. */
    private const COLUMNS = [
        's_workers' => ['identifier' => [128, null], 'scope' => [128, '']],
        's_tasks' => ['identifier' => [128, null], 'action' => [96, null], 'priority' => [16, 'normal']],
        's_supervisor_states' => ['identifier' => [128, null]],
    ];

    /** Indexes of the create migrations: [unique?, columns]. */
    private const INDEXES = [
        's_workers' => [
            [true, ['uuid']], [true, ['identifier']], [false, ['identifier']],
            [false, ['scope']], [false, ['active']], [false, ['position']],
        ],
        's_tasks' => [
            [false, ['identifier', 'action']], [false, ['status']], [false, ['started_by']],
            [false, ['start_at']], [false, ['created_at']], [false, ['priority']],
        ],
        's_supervisor_states' => [
            [true, ['key_hash']], [false, ['worker_id']], [false, ['identifier']],
            [false, ['state']], [false, ['last_seen_at']],
        ],
    ];

    public function up(): void
    {
        if (!in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach (self::INDEXES as $table => $indexes) {
            if (Schema::hasTable($table)) {
                $this->repair($table, $indexes);
            }
        }
    }

    public function down(): void
    {
        // the indexes belong to the tables; nothing to undo
    }

    /**
     * Restore missing keys without changing stored rows. Unique-key checks ignore rows with any
     * NULL key column, matching MySQL/MariaDB uniqueness rules; real duplicates skip only that key.
     *
     * @param string $table Table whose missing indexes need repair.
     * @param array<int, array{0: bool, 1: list<string>}> $indexes
     * @return void
     */
    private function repair(string $table, array $indexes): void
    {
        $missing = array_values(array_filter($indexes, fn (array $index): bool => !$this->hasIndex($table, $index[0], $index[1])));
        if ($missing === []) {
            return;
        }

        $lengths = [];
        $collations = [];
        foreach (Schema::getColumns($table) as $column) {
            if (preg_match('/^varchar\((\d+)\)/i', (string) ($column['type'] ?? ''), $match)) {
                $lengths[$column['name']] = (int) $match[1];
                $collations[$column['name']] = $column['collation'] ?? null;
            }
        }

        $tooLong = [];
        $shorten = [];
        foreach (self::COLUMNS[$table] as $name => [$length, $default]) {
            if (($lengths[$name] ?? 0) <= $length) {
                continue;
            }
            $longest = (int) DB::table($table)->max(DB::raw('CHAR_LENGTH(' . DB::getQueryGrammar()->wrap($name) . ')'));
            if ($longest > $length) {
                $tooLong[] = $name;
            } else {
                $shorten[$name] = [$length, $default];
            }
        }

        if ($shorten !== []) {
            Schema::table($table, function (Blueprint $blueprint) use ($shorten, $collations): void {
                foreach ($shorten as $name => [$length, $default]) {
                    $column = $blueprint->string($name, $length);
                    // MODIFY without a collation would move the column to the table's default
                    if (!empty($collations[$name])) {
                        $column->collation($collations[$name]);
                    }
                    if ($default !== null) {
                        $column->default($default);
                    }
                    $column->change();
                }
            });
        }

        $add = [];
        foreach ($missing as [$unique, $columns]) {
            if (array_intersect($columns, $tooLong) !== []) {
                $this->report("{$table}: no index on " . implode(', ', $columns) . ': a stored value is longer than the key allows.');
                continue;
            }
            if ($unique) {
                $duplicates = DB::table($table)->select($columns);
                foreach ($columns as $column) {
                    $duplicates->whereNotNull($column);
                }
                if ($duplicates->groupBy($columns)->havingRaw('COUNT(*) > 1')->exists()) {
                    $this->report("{$table}: no unique key on " . implode(', ', $columns) . ': rows share a value.');
                    continue;
                }
            }
            $add[] = [$unique, $columns];
        }

        if ($add !== []) {
            Schema::table($table, function (Blueprint $blueprint) use ($add): void {
                foreach ($add as [$unique, $columns]) {
                    $unique ? $blueprint->unique($columns) : $blueprint->index($columns);
                }
            });
        }
    }

    /**
     * Whether an index covers exactly these columns, unique where the create made it unique. s_workers
     * has both a unique key and a plain index on identifier, so a unique key stands in for a plain index
     * only where the create made no unique key on the same columns.
     *
     * @param list<string> $columns
     */
    private function hasIndex(string $table, bool $unique, array $columns): bool
    {
        $uniqueMayServe = !in_array([true, $columns], self::INDEXES[$table], true);
        foreach (Schema::getIndexes($table) as $index) {
            if ($index['primary'] || $index['columns'] !== $columns) {
                continue;
            }
            if ($unique ? $index['unique'] : (!$index['unique'] || $uniqueMayServe)) {
                return true;
            }
        }

        return false;
    }

    private function report(string $message): void
    {
        try {
            Log::warning('sTask migration: ' . $message);
        } catch (\Throwable $exception) {
            // the log is not bound in every context a migration runs in
        }
    }
};
