<?php

declare(strict_types=1);

/*
 * Renders the SQL every Proxyma migration executes into OUT_DIR/<migration>.sql, for Squawk.
 *
 * The schema classes build DDL from catalog lookups and PL/pgSQL bodies, so Laravel's pretend
 * mode would not see the real statements. The migrations therefore run for real inside a
 * throwaway schema of the guarded test database (TestDatabaseGuard), which is dropped afterwards.
 *
 *     php scripts/migration-sql.php OUT_DIR
 */

use Illuminate\Database\Events\MigrationEnded;
use Illuminate\Database\Events\MigrationStarted;
use Illuminate\Database\Events\QueryExecuted;
use Orchestra\Testbench\Foundation\Application;
use Packman\PackmanServiceProvider;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Packman\Schema\Contracts\Migration\SchemaMigrator;
use Packman\Schema\Laravel\SchemaServiceProvider;
use Packman\Testkit\Support\Database\SuiteDatabaseConnection;
use Packman\Testkit\Support\Database\TestDatabaseGuard;
use Proxyma\Laravel\ProxymaServiceProvider;

require dirname(__DIR__).'/vendor/autoload.php';

$out = $argv[1] ?? '';
if ($out === '') {
    fwrite(STDERR, "usage: php scripts/migration-sql.php OUT_DIR\n");
    exit(2);
}

$identity = SuiteDatabaseConnection::pgsqlIdentity();
TestDatabaseGuard::assertDestructiveSafe($identity);

$app = Application::create(options: ['extra' => ['providers' => [
    PackmanServiceProvider::class, SchemaServiceProvider::class, PluginsServiceProvider::class,
]]]);
$app['config']->set('database.default', 'pgsql');
$app['config']->set('database.connections.pgsql', SuiteDatabaseConnection::laravelPgsqlConfig($identity));
$app['db']->purge('pgsql');
$app->register(ProxymaServiceProvider::class);

$db = $app['db']->connection('pgsql');
$schema = 'pxm_sql_'.bin2hex(random_bytes(6));
$current = null;
/** @var array<string, list<string>> $statements */
$statements = [];

$app['events']->listen(MigrationStarted::class, static function (MigrationStarted $event) use (&$current): void {
    $current = basename((string) new ReflectionClass($event->migration)->getFileName(), '.php');
});
$app['events']->listen(MigrationEnded::class, static function () use (&$current): void {
    $current = null;
});
$db->listen(static function (QueryExecuted $query) use (&$current, &$statements): void {
    if ($current !== null && preg_match('/^\s*(select|insert|update|delete|set)\b/i', $query->sql) !== 1) {
        $statements[$current][] = rtrim(trim($query->sql), ';').';';
    }
});

$db->statement('CREATE SCHEMA '.$schema);
try {
    $db->statement('SET search_path TO '.$schema);
    $app->make(SchemaMigrator::class)->migrateSets(['axiomasoft/proxyma-core:proxyma'], 'pgsql');
} finally {
    $db->statement('SET search_path TO public');
    $db->statement('DROP SCHEMA '.$schema.' CASCADE');
}

if ($statements === []) {
    fwrite(STDERR, "migration-sql: no migration statements were captured\n");
    exit(1);
}
if (! is_dir($out) && ! mkdir($out, 0o755, true)) {
    fwrite(STDERR, "migration-sql: cannot create {$out}\n");
    exit(1);
}
foreach ($statements as $migration => $sql) {
    // The random schema name is the only run-specific token; keep the files stable across runs.
    file_put_contents($out.'/'.$migration.'.sql', str_replace($schema, 'proxyma', implode("\n\n", $sql))."\n");
}
echo count($statements).' migrations rendered into '.$out."\n";
