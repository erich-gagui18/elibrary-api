<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * One-off helper for moving the catalog to a hosted database.
 * Reads the books table from your LOCAL MySQL and writes it to the database in .env
 * (for example TiDB Cloud). Safe to run twice: rows are matched by id and updated.
 */
class CopyLocalBooks extends Command
{
    protected $signature = 'books:copy-local
        {--host=127.0.0.1 : Local MySQL host}
        {--port=3306 : Local MySQL port}
        {--database=elibrary : Local database name}
        {--username=root : Local MySQL user}
        {--password= : Local MySQL password}';

    protected $description = 'Copy the books table from the local MySQL database into the database configured in .env';

    public function handle(): int
    {
        config(['database.connections.local_source' => [
            'driver'    => 'mysql',
            'host'      => $this->option('host'),
            'port'      => $this->option('port'),
            'database'  => $this->option('database'),
            'username'  => $this->option('username'),
            'password'  => (string) $this->option('password'),
            'charset'   => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix'    => '',
            'strict'    => true,
        ]]);

        $target = DB::connection()->getDatabaseName();
        $host = config('database.connections.'.config('database.default').'.host');
        $this->info("Copying books from local '{$this->option('database')}' to '{$target}' on {$host}");

        try {
            $total = DB::connection('local_source')->table('books')->count();
        } catch (\Throwable $e) {
            $this->error('Cannot read the local database. Is MySQL running in XAMPP? '.$e->getMessage());
            return self::FAILURE;
        }

        $copied = 0;
        DB::connection('local_source')->table('books')->orderBy('id')->chunk(25, function ($rows) use (&$copied, $total) {
            $batch = $rows->map(fn ($r) => (array) $r)->all();
            DB::table('books')->upsert($batch, ['id']);
            $copied += count($batch);
            $this->line("  {$copied} / {$total}");
        });

        $this->info('Done. Books now in the target database: '.DB::table('books')->count());

        return self::SUCCESS;
    }
}
