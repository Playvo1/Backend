<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Copies every row from one database connection into another, already migrated, one.
 * Used once to move production from MySQL to PostgreSQL:
 *
 *   php artisan migrate --database=pgsql --force
 *   php artisan db:copy --from=copy_source --to=pgsql
 *
 * The target tables are emptied first, rows are inserted in foreign-key order, values are
 * converted to the target column types (MySQL 0/1 to PostgreSQL booleans) and PostgreSQL id
 * sequences are moved past the copied ids. Nothing is written to the source.
 */
class CopyDatabase extends Command
{
    protected $signature = 'db:copy
        {--from=copy_source : Connection to read from}
        {--to=pgsql : Connection to write to (must already be migrated)}
        {--chunk=500 : Rows per insert}
        {--force : Do not ask for confirmation}';

    protected $description = 'Copy all rows from one database connection into another migrated one';

    /** Framework tables that are rebuilt or not worth moving. */
    private const SKIPPED_TABLES = ['migrations', 'cache', 'cache_locks', 'sessions', 'jobs', 'job_batches'];

    public function handle(): int
    {
        $from = (string) $this->option('from');
        $to = (string) $this->option('to');
        $chunk = max(1, (int) $this->option('chunk'));

        if ($from === $to) {
            $this->error('--from and --to must be different connections.');

            return self::FAILURE;
        }

        $source = DB::connection($from);
        $target = DB::connection($to);

        $sourceTables = $this->tables($from);
        $tables = array_values(array_diff(
            array_intersect($this->orderedTables($to), $sourceTables),
            self::SKIPPED_TABLES
        ));

        $missing = array_diff($sourceTables, $this->tables($to), self::SKIPPED_TABLES);
        if ($missing !== []) {
            $this->warn('Not in the target (run its migrations first?): '.implode(', ', $missing));
        }

        $this->info(sprintf('Copying %d tables from [%s] (%s) to [%s] (%s).',
            count($tables), $from, $source->getDriverName(), $to, $target->getDriverName()));

        if (! $this->option('force') && ! $this->confirm('Every listed table in the target is emptied first. Continue?')) {
            return self::FAILURE;
        }

        $target->transaction(function () use ($source, $target, $tables, $chunk, $to) {
            $this->emptyTables($target, $tables);

            foreach ($tables as $table) {
                $copied = $this->copyTable($source, $target, $table, $chunk, $to);
                $this->line(sprintf('  %-34s %6d rows', $table, $copied));
            }

            if ($target->getDriverName() === 'pgsql') {
                $this->resetSequences($target, $tables, $to);
            }
        });

        $this->verifyCounts($source, $target, $tables);

        return self::SUCCESS;
    }

    /** @return list<string> table names of the connection's default schema */
    private function tables(string $connection): array
    {
        $schema = Schema::connection($connection);
        $driver = DB::connection($connection)->getDriverName();

        return collect($schema->getTables())
            ->when($driver === 'pgsql', fn ($c) => $c->where('schema', 'public'))
            ->pluck('name')
            ->values()
            ->all();
    }

    /**
     * Target tables sorted so that every table comes after the tables its foreign keys point to.
     *
     * @return list<string>
     */
    private function orderedTables(string $connection): array
    {
        $schema = Schema::connection($connection);
        $tables = $this->tables($connection);

        $dependsOn = [];
        foreach ($tables as $table) {
            $dependsOn[$table] = collect($schema->getForeignKeys($table))
                ->pluck('foreign_table')
                ->reject(fn ($parent) => $parent === $table || ! in_array($parent, $tables, true))
                ->unique()
                ->values()
                ->all();
        }

        $ordered = [];
        $visiting = [];
        $visit = function (string $table) use (&$visit, &$ordered, &$visiting, $dependsOn) {
            if (in_array($table, $ordered, true) || isset($visiting[$table])) {
                return;
            }
            $visiting[$table] = true;
            foreach ($dependsOn[$table] as $parent) {
                $visit($parent);
            }
            $ordered[] = $table;
        };

        foreach ($tables as $table) {
            $visit($table);
        }

        return $ordered;
    }

    private function emptyTables($target, array $tables): void
    {
        if ($tables === []) {
            return;
        }

        if ($target->getDriverName() === 'pgsql') {
            $list = implode(', ', array_map(fn ($t) => '"'.$t.'"', $tables));
            $target->statement("TRUNCATE TABLE {$list} RESTART IDENTITY CASCADE");

            return;
        }

        // Children first, so no foreign key blocks a delete.
        foreach (array_reverse($tables) as $table) {
            $target->table($table)->delete();
        }
    }

    private function copyTable($source, $target, string $table, int $chunk, string $to): int
    {
        $targetColumns = collect(Schema::connection($to)->getColumns($table))->keyBy('name');
        $sourceColumns = collect(Schema::connection($source->getName())->getColumns($table))->pluck('name');
        $columns = $sourceColumns->filter(fn ($c) => $targetColumns->has($c))->values()->all();

        if ($columns === []) {
            return 0;
        }

        $query = $source->table($table)->select($columns);
        $orderBy = in_array('id', $columns, true) ? ['id'] : $columns;
        foreach ($orderBy as $column) {
            $query->orderBy($column);
        }

        $copied = 0;
        $query->chunk($chunk, function ($rows) use ($target, $table, $targetColumns, &$copied) {
            $batch = $rows->map(function ($row) use ($targetColumns) {
                $values = [];
                foreach ((array) $row as $column => $value) {
                    $values[$column] = $this->convert($value, $targetColumns[$column]);
                }

                return $values;
            })->all();

            $target->table($table)->insert($batch);
            $copied += count($batch);
        });

        return $copied;
    }

    /** Converts a source value to what the target column accepts. */
    private function convert(mixed $value, array $column): mixed
    {
        if ($value === null) {
            return null;
        }

        $type = strtolower((string) ($column['type_name'] ?? ''));

        if (in_array($type, ['bool', 'boolean'], true)) {
            return in_array(strtolower((string) $value), ['1', 'true', 't', 'yes'], true);
        }

        // MySQL "zero dates" are not valid PostgreSQL dates.
        if (is_string($value) && str_starts_with($value, '0000-00-00')) {
            return $column['nullable'] ? null : $value;
        }

        return $value;
    }

    /** Moves each id sequence past the highest copied id, so new rows do not collide. */
    private function resetSequences($target, array $tables, string $to): void
    {
        foreach ($tables as $table) {
            $hasSerialId = collect(Schema::connection($to)->getColumns($table))
                ->contains(fn ($c) => $c['name'] === 'id' && ($c['auto_increment'] ?? false));

            if (! $hasSerialId) {
                continue;
            }

            $target->statement(
                "SELECT setval(pg_get_serial_sequence(?, 'id'), COALESCE((SELECT MAX(id) FROM \"{$table}\"), 1), (SELECT MAX(id) FROM \"{$table}\") IS NOT NULL)",
                [$table]
            );
        }
    }

    private function verifyCounts($source, $target, array $tables): void
    {
        $mismatches = [];
        foreach ($tables as $table) {
            $a = $source->table($table)->count();
            $b = $target->table($table)->count();
            if ($a !== $b) {
                $mismatches[] = "{$table}: source {$a}, target {$b}";
            }
        }

        if ($mismatches === []) {
            $this->info('Done. Row counts match in every table.');
        } else {
            $this->error("Row counts differ:\n  ".implode("\n  ", $mismatches));
        }
    }
}
