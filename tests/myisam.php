<?php

declare(strict_types=1);

/*
 * Index keys within the MyISAM limit of 1000 bytes.
 *
 * Always: the indexed column lengths of the create migrations, the models' INDEXED_LENGTHS and the key
 * budget agree, and the models refuse longer values (SQLite).
 * With STASK_TEST_MYSQL=user:password@host:port (and pdo_mysql): fresh installs on MyISAM utf8mb4,
 * MyISAM utf8mb3 and InnoDB, and the repair of tables a failed MyISAM create left without indexes.
 */

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Migrations\DatabaseMigrationRepository;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Events\Dispatcher;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Support\Facades\Facade;
use Seiger\sTask\Models\sSupervisorState;
use Seiger\sTask\Models\sTaskModel;
use Seiger\sTask\Models\sWorker;

require_once __DIR__ . '/bootstrap.php';

$myisamChecks = 0;
$myisamCheck = static function (bool $condition, string $message) use (&$myisamChecks): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
    $myisamChecks++;
    echo "PASS {$message}\n";
};
$migrationDirectory = dirname(__DIR__) . '/database/migrations';

// The create migrations and the models name the same lengths, and every key fits 1000 bytes at 4 bytes a character.
$createTasks = (string) file_get_contents($migrationDirectory . '/2025_10_15_000000_create_task_tables.php');
$createStates = (string) file_get_contents($migrationDirectory . '/2026_07_16_000000_create_supervisor_states_table.php');
$myisamCheck(
    str_contains($createTasks, "string('identifier', " . sWorker::INDEXED_LENGTHS['identifier'] . ")->unique()")
    && str_contains($createTasks, "string('scope', " . sWorker::INDEXED_LENGTHS['scope'] . ')')
    && str_contains($createTasks, "string('identifier', " . sTaskModel::INDEXED_LENGTHS['identifier'] . ');')
    && str_contains($createTasks, "string('action', " . sTaskModel::INDEXED_LENGTHS['action'] . ')')
    && str_contains($createTasks, "string('priority', " . sTaskModel::INDEXED_LENGTHS['priority'] . ')')
    && str_contains($createStates, "string('identifier', " . sSupervisorState::INDEXED_LENGTHS['identifier'] . ')'),
    'Create migrations use the indexed lengths of the models'
);
$myisamCheck(
    max(sWorker::INDEXED_LENGTHS) * 4 <= 1000
    && (sTaskModel::INDEXED_LENGTHS['identifier'] + sTaskModel::INDEXED_LENGTHS['action']) * 4 <= 1000
    && sSupervisorState::INDEXED_LENGTHS['identifier'] * 4 <= 1000,
    'Every key fits the MyISAM limit in utf8mb4'
);

/** Capsule with facades, Eloquent events and the Evolution tables the permission migration needs. */
$bootDatabase = static function (array $connection): array {
    $container = new Container();
    Container::setInstance($container);
    $database = new Capsule($container);
    $database->addConnection($connection);
    $database->setEventDispatcher(new Dispatcher($container));
    $database->setAsGlobal();
    $database->bootEloquent();
    // models booted by an earlier fixture without a dispatcher would skip their saving listeners
    \Illuminate\Database\Eloquent\Model::clearBootedModels();
    $container->instance('db', $database->getDatabaseManager());
    $container->instance('db.schema', $database->schema());
    Facade::clearResolvedInstances();
    Facade::setFacadeApplication($container);
    $schema = $database->schema();
    $schema->create('permissions_groups', static function (Blueprint $table): void {
        $table->increments('id');
        $table->string('name', 100);
        $table->string('lang_key', 100);
        $table->timestamps();
    });
    $schema->create('permissions', static function (Blueprint $table): void {
        $table->increments('id');
        $table->string('key', 100)->unique();
        $table->string('name', 100);
        $table->string('lang_key', 100);
        $table->unsignedInteger('group_id');
        $table->boolean('disabled');
        $table->timestamps();
    });
    $schema->create('role_permissions', static function (Blueprint $table): void {
        $table->increments('id');
        $table->integer('role_id');
        $table->string('permission', 100);
        $table->timestamps();
    });
    $repository = new DatabaseMigrationRepository($database->getDatabaseManager(), 'migrations');
    $repository->createRepository();

    return [$database, $repository, new Migrator($repository, $database->getDatabaseManager(), new Filesystem())];
};

$refuses = static function (callable $save): bool {
    try {
        $save();
    } catch (InvalidArgumentException $exception) {
        return true;
    }

    return false;
};

[$db, , $migrator] = $bootDatabase(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'evo_']);
$migrator->run([$migrationDirectory]);
$myisamCheck(
    $refuses(static fn () => sWorker::query()->create(['identifier' => str_repeat('w', 129), 'class' => 'LongWorker']))
    && sWorker::query()->create(['identifier' => str_repeat('w', 128), 'class' => 'FittingWorker'])->exists,
    'A worker identifier longer than its column is refused'
);
$myisamCheck(
    $refuses(static fn () => sTaskModel::query()->create(['identifier' => 'gallery', 'action' => str_repeat('a', 97)]))
    && $refuses(static fn () => sTaskModel::query()->create(['identifier' => 'gallery', 'action' => 'optimize', 'priority' => str_repeat('p', 17)]))
    && sTaskModel::query()->create(['identifier' => 'gallery', 'action' => str_repeat('a', 96)])->exists,
    'A task action or priority longer than its column is refused'
);
$legacyAction = str_repeat('l', 120);
$db->table('s_tasks')->insert(['identifier' => 'gallery', 'action' => $legacyAction]);
$legacyTask = sTaskModel::query()->where('action', $legacyAction)->firstOrFail();
$legacyTask->status = sTaskModel::TASK_STATUS_FINISHED;
$myisamCheck(
    $legacyTask->save() && sTaskModel::query()->whereKey($legacyTask->getKey())->value('status') == sTaskModel::TASK_STATUS_FINISHED,
    'A row stored before the limit can still be updated'
);
$myisamCheck(
    $refuses(static fn () => sSupervisorState::query()->create(['worker_id' => 1, 'identifier' => str_repeat('s', 129), 'supervisor_key' => 'main', 'key_hash' => str_repeat('a', 64)])),
    'A supervisor identifier longer than its column is refused'
);

$server = (string) getenv('STASK_TEST_MYSQL');
if ($server === '' || !extension_loaded('pdo_mysql')) {
    echo "SKIP MySQL key-limit checks (set STASK_TEST_MYSQL=user:password@host:port)\n";
    echo "sTask MyISAM regressions OK ({$myisamChecks} assertions)\n";

    return;
}

$url = parse_url('mysql://' . $server);
$mysql = [
    'driver' => 'mysql',
    'host' => $url['host'] ?? '127.0.0.1',
    'port' => (int) ($url['port'] ?? 3306),
    'username' => urldecode($url['user'] ?? 'root'),
    'password' => urldecode($url['pass'] ?? ''),
    'prefix' => 'evo_',
    'strict' => false,
];
$freshDatabase = static function (string $engine, string $charset, string $collation) use ($mysql, $bootDatabase): array {
    $name = 'stask_myisam_' . getmypid();
    $root = new PDO('mysql:host=' . $mysql['host'] . ';port=' . $mysql['port'], $mysql['username'], $mysql['password']);
    $root->exec("DROP DATABASE IF EXISTS `{$name}`");
    $root->exec("CREATE DATABASE `{$name}` CHARACTER SET {$charset} COLLATE {$collation}");

    return $bootDatabase($mysql + ['database' => $name, 'engine' => $engine, 'charset' => $charset, 'collation' => $collation]);
};
$dropDatabase = static function (Capsule $db): void {
    $db->getConnection()->statement('DROP DATABASE IF EXISTS `' . $db->getConnection()->getDatabaseName() . '`');
    $db->getConnection()->disconnect();
};
/** @return array{lengths: array<string, int>, indexes: list<string>, engine: string} */
$describe = static function (Capsule $db, string $table): array {
    $schema = $db->schema();
    $lengths = [];
    foreach ($schema->getColumns($table) as $column) {
        if (preg_match('/^varchar\((\d+)\)/i', (string) $column['type'], $match)) {
            $lengths[$column['name']] = (int) $match[1];
        }
    }
    $indexes = [];
    foreach ($schema->getIndexes($table) as $index) {
        if (!$index['primary']) {
            $indexes[] = ($index['unique'] ? 'unique ' : 'index ') . implode(',', $index['columns']);
        }
    }
    sort($indexes);
    $engine = (string) $db->getConnection()->selectOne(
        'SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
        [$db->getConnection()->getTablePrefix() . $table]
    )->engine;

    return ['lengths' => $lengths, 'indexes' => $indexes, 'engine' => $engine];
};
$fullIndexes = [
    's_workers' => ['index active', 'index identifier', 'index position', 'index scope', 'unique identifier', 'unique uuid'],
    's_tasks' => ['index created_at', 'index identifier,action', 'index priority', 'index start_at', 'index started_by', 'index status'],
    's_supervisor_states' => ['index identifier', 'index last_seen_at', 'index state', 'index worker_id', 'unique key_hash'],
];
$names = array_map(static fn (string $file): string => basename($file, '.php'), glob($migrationDirectory . '/*.php'));

foreach ([['MyISAM', 'utf8mb4', 'utf8mb4_unicode_ci'], ['MyISAM', 'utf8', 'utf8_general_ci'], ['InnoDB', 'utf8mb4', 'utf8mb4_unicode_ci']] as [$engine, $charset, $collation]) {
    [$db, $history, $migrator] = $freshDatabase($engine, $charset, $collation);
    try {
        $migrator->run([$migrationDirectory]);
        $ok = $history->getRan() === $names;
        foreach ($fullIndexes as $table => $indexes) {
            $state = $describe($db, $table);
            $ok = $ok && $state['indexes'] === $indexes && strcasecmp($state['engine'], $engine) === 0;
        }
        $ok = $ok && $describe($db, 's_tasks')['lengths']['action'] === 96;
        $myisamCheck($ok, "Fresh install on {$engine} {$charset} creates every index");
    } finally {
        $dropDatabase($db);
    }
}

// What a failed MyISAM create of 2.3.2 left: 255-character columns, no keys, migrations recorded by the next run.
$legacyTables = static function (Capsule $db): void {
    $connection = $db->getConnection();
    $connection->statement("CREATE TABLE evo_s_workers (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, uuid char(36) NULL,
        identifier varchar(255) CHARACTER SET utf8mb3 COLLATE utf8mb3_general_ci NOT NULL, scope varchar(255) NOT NULL DEFAULT '', class varchar(255) NOT NULL, active tinyint(1) NOT NULL DEFAULT 0,
        position int unsigned NOT NULL DEFAULT 0, settings json NULL, hidden int unsigned NOT NULL DEFAULT 0, created_at timestamp NULL, updated_at timestamp NULL) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
    $connection->statement("CREATE TABLE evo_s_tasks (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, identifier varchar(255) NOT NULL,
        action varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL, status smallint unsigned NOT NULL DEFAULT 10, message text NULL, started_by int unsigned NULL, meta longtext NULL,
        result longtext NULL, start_at timestamp NULL, finished_at timestamp NULL, attempts int NOT NULL DEFAULT 0, max_attempts int NOT NULL DEFAULT 3,
        priority varchar(255) NOT NULL DEFAULT 'normal', progress int NOT NULL DEFAULT 0, created_at timestamp NULL, updated_at timestamp NULL) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
    $connection->statement("CREATE TABLE evo_s_supervisor_states (id bigint unsigned NOT NULL AUTO_INCREMENT PRIMARY KEY, worker_id bigint unsigned NOT NULL,
        identifier varchar(255) NOT NULL, supervisor_key varchar(255) NOT NULL, key_hash char(64) NOT NULL, state varchar(24) NOT NULL DEFAULT 'stopped',
        pid bigint unsigned NULL, heartbeat_at timestamp NULL, supervisor_started_at timestamp NULL, uptime_seconds bigint unsigned NULL, message text NULL,
        fingerprint char(64) NULL, last_transition_at timestamp NULL, last_seen_at timestamp NULL, repeat_count int unsigned NOT NULL DEFAULT 0,
        launch_requested_at timestamp NULL, created_at timestamp NULL, updated_at timestamp NULL) ENGINE=MyISAM DEFAULT CHARSET=utf8mb4");
    $connection->table('s_workers')->insert(['identifier' => 'gallery', 'class' => 'GalleryWorker', 'settings' => '[]']);
    $connection->table('s_tasks')->insert(['identifier' => 'gallery', 'action' => 'optimize']);
};
$repairName = '2026_12_06_000000_fit_indexed_columns_to_myisam';
$recordAllBut = static function (DatabaseMigrationRepository $history, string $skip) use ($names): void {
    foreach ($names as $name) {
        if ($name !== $skip) {
            $history->log($name, 1);
        }
    }
};

[$db, $history, $migrator] = $freshDatabase('MyISAM', 'utf8mb4', 'utf8mb4_unicode_ci');
try {
    $legacyTables($db);
    $db->table('s_workers')->insert(['identifier' => 'second-worker', 'uuid' => null, 'class' => 'SecondWorker', 'settings' => '[]']);
    $originalWorkers = $db->table('s_workers')->orderBy('id')->get()->all();
    $recordAllBut($history, $repairName);
    $migrator->run([$migrationDirectory]);
    // Execute repair again, not just the migrator's already-recorded no-op.
    (require $migrationDirectory . '/' . $repairName . '.php')->up();
    $migrator->run([$migrationDirectory]);
    $ok = true;
    foreach ($fullIndexes as $table => $indexes) {
        $ok = $ok && $describe($db, $table)['indexes'] === $indexes;
    }
    $workers = $describe($db, 's_workers')['lengths'];
    $tasks = $describe($db, 's_tasks')['lengths'];
    $myisamCheck(
        $db->table('s_workers')->orderBy('id')->get()->all() == $originalWorkers
        && $db->table('s_workers')->whereNull('uuid')->count() === 2
        && $describe($db, 's_workers')['indexes'] === $fullIndexes['s_workers'],
        'Two distinct workers with NULL UUIDs keep every row and regain both unique keys after repeated repair'
    );
    $collation = static fn (string $table, string $column): string => (string) $db->getConnection()->selectOne(
        'SELECT COLLATION_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?',
        ['evo_' . $table, $column]
    )->c;
    $myisamCheck(
        $collation('s_tasks', 'action') === 'utf8mb4_bin'
        && in_array($collation('s_workers', 'identifier'), ['utf8mb3_general_ci', 'utf8_general_ci'], true),
        'Shortened columns keep their own collation'
    );
    $myisamCheck(
        $ok && $workers['identifier'] === 128 && $workers['scope'] === 128 && $workers['class'] === 255
        && $tasks['identifier'] === 128 && $tasks['action'] === 96 && $tasks['priority'] === 16
        && $db->table('s_workers')->value('identifier') === 'gallery' && $db->table('s_tasks')->value('action') === 'optimize',
        'A table set left without keys by a failed MyISAM create gets its keys back, rows kept'
    );
} finally {
    $dropDatabase($db);
}

[$db, $history, $migrator] = $freshDatabase('MyISAM', 'utf8mb4', 'utf8mb4_unicode_ci');
try {
    $legacyTables($db);
    $uuid = '11111111-1111-4111-8111-111111111111';
    $db->table('s_workers')->update(['uuid' => $uuid]);
    $db->table('s_workers')->insert(['identifier' => 'second-worker', 'uuid' => $uuid, 'class' => 'SecondWorker', 'settings' => '[]']);
    $originalWorkers = $db->table('s_workers')->orderBy('id')->get()->all();
    $warnings = [];
    // Capture the migration's warning without booting a consuming application's logger.
    /** Collect only migration warnings inside this isolated fixture. */
    Container::getInstance()->instance('log', new class($warnings) {
        /**
         * Bind the fixture's warning buffer by reference so assertions see each repair attempt.
         *
         * @param list<string> $warnings Captured warnings owned by the fixture.
         * @since 2.4.0
         */
        public function __construct(private array &$warnings) {}

        /**
         * Record a warning without writing to application logs.
         *
         * @param string $message Migration diagnostic to assert after repair.
         * @return void
         * @since 2.4.0
         */
        public function warning(string $message): void
        {
            $this->warnings[] = $message;
        }
    });
    Facade::clearResolvedInstance('log');
    $recordAllBut($history, $repairName);
    $migrator->run([$migrationDirectory]);
    $firstState = $describe($db, 's_workers');
    (require $migrationDirectory . '/' . $repairName . '.php')->up();
    $migrator->run([$migrationDirectory]);
    $expectedIndexes = array_values(array_diff($fullIndexes['s_workers'], ['unique uuid']));
    $myisamCheck(
        $firstState['indexes'] === $expectedIndexes && $describe($db, 's_workers') === $firstState
        && $db->table('s_workers')->orderBy('id')->get()->all() == $originalWorkers
        && $describe($db, 's_tasks')['indexes'] === $fullIndexes['s_tasks']
        && $describe($db, 's_supervisor_states')['indexes'] === $fullIndexes['s_supervisor_states'],
        'A repeated non-NULL UUID blocks only its unique key and repeated repair preserves every row and other key'
    );
    $myisamCheck(
        $warnings === array_fill(0, 2, 'sTask migration: s_workers: no unique key on uuid: rows share a value.'),
        'Each repair warns only about the duplicate non-NULL UUID'
    );
} finally {
    $dropDatabase($db);
}

[$db, $history, $migrator] = $freshDatabase('MyISAM', 'utf8mb4', 'utf8mb4_unicode_ci');
try {
    $legacyTables($db);
    $recordAllBut($history, $repairName);
    // a duplicate worker blocks only its unique key; an over-long action keeps its column and its index out
    $db->table('s_workers')->insert(['identifier' => 'gallery', 'class' => 'GalleryWorkerCopy', 'settings' => '[]']);
    $db->table('s_tasks')->insert(['identifier' => 'gallery', 'action' => str_repeat('a', 120)]);
    $migrator->run([$migrationDirectory]);
    $workers = $describe($db, 's_workers');
    $tasks = $describe($db, 's_tasks');
    $myisamCheck(
        !in_array('unique identifier', $workers['indexes'], true) && in_array('index identifier', $workers['indexes'], true)
        && $workers['lengths']['identifier'] === 128
        && !in_array('index identifier,action', $tasks['indexes'], true) && in_array('index status', $tasks['indexes'], true)
        && $tasks['lengths']['action'] === 255 && $tasks['lengths']['identifier'] === 128
        && $db->table('s_workers')->count() === 2 && $db->table('s_tasks')->count() === 2,
        'Duplicates and over-long values keep their rows and only block their own keys'
    );
} finally {
    $dropDatabase($db);
}

[$db, $history, $migrator] = $freshDatabase('InnoDB', 'utf8mb4', 'utf8mb4_unicode_ci');
try {
    // a 2.3.2 site on InnoDB: 255-character columns with every key, left alone
    $migrator->run([$migrationDirectory]);
    $db->getConnection()->statement('ALTER TABLE evo_s_tasks MODIFY action varchar(255) NOT NULL');
    $history->delete((object) ['migration' => $repairName]);
    $migrator->run([$migrationDirectory]);
    $myisamCheck(
        $describe($db, 's_tasks')['lengths']['action'] === 255 && $describe($db, 's_tasks')['indexes'] === $fullIndexes['s_tasks'],
        'A table with all its keys is left as it is'
    );
} finally {
    $dropDatabase($db);
}

echo "sTask MyISAM regressions OK ({$myisamChecks} assertions)\n";
