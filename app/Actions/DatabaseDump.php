<?php

namespace App\Actions;

use Generator;
use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Writes the application's database into an SQL file, and loads such a file back, with the command line tools of
 * MariaDB (mariadb-dump and mariadb; they work with MySQL servers too). The password goes in an option file only
 * readable by the current user, never on the command line. Tests swap it for a fake.
 */
class DatabaseDump
{
    /**
     * The longest a dump or a load may run, in seconds.
     */
    private const int TIMEOUT_SECONDS = 3600;

    /**
     * The database drivers the tools work with.
     */
    private const array SUPPORTED_DRIVERS = ['mariadb', 'mysql'];

    /**
     * @param  string|null  $connectionName  the database connection to dump and load; null: the default one
     */
    public function __construct(private ?string $connectionName = null) {}

    /**
     * Dump the database into the file. Reads one consistent snapshot, so the application may keep running meanwhile.
     */
    public function create(string $path): void
    {
        $this->withOptionFile(function (string $optionFile) use ($path): void {
            $result = Process::timeout(self::TIMEOUT_SECONDS)->run([
                'mariadb-dump',
                "--defaults-extra-file={$optionFile}",
                '--single-transaction',
                '--quick',
                '--hex-blob',
                '--no-tablespaces',
                "--result-file={$path}",
                $this->connection()['database'],
            ]);

            if ($result->failed()) {
                throw new RuntimeException('The database could not be dumped: '.trim($result->errorOutput()));
            }
        });
    }

    /**
     * Replace the whole database with the dump: the database is dropped and created again first, so no table of a
     * newer version is left behind. The application must not use the database meanwhile.
     */
    public function load(string $path): void
    {
        if (! is_readable($path)) {
            throw new RuntimeException("The dump {$path} cannot be read.");
        }

        $this->withOptionFile(function (string $optionFile) use ($path): void {
            $result = Process::timeout(self::TIMEOUT_SECONDS)
                ->input($this->recreateDatabaseThen($path))
                ->run(['mariadb', "--defaults-extra-file={$optionFile}", '--binary-mode']);

            if ($result->failed()) {
                throw new RuntimeException('The dump could not be loaded: '.trim($result->errorOutput()));
            }
        });
    }

    /**
     * The statements that empty the database, followed by the dump, read in pieces.
     *
     * @return Generator<int, string>
     */
    private function recreateDatabaseThen(string $path): Generator
    {
        $connection = $this->connection();
        $database = '`'.str_replace('`', '``', $connection['database']).'`';
        $charset = $connection['charset'] ?? 'utf8mb4';
        $collation = $connection['collation'] ?? 'utf8mb4_unicode_ci';

        yield "DROP DATABASE IF EXISTS {$database};\n"
            ."CREATE DATABASE {$database} CHARACTER SET {$charset} COLLATE {$collation};\n"
            ."USE {$database};\n";

        $handle = fopen($path, 'rb');

        if ($handle === false) {
            throw new RuntimeException("The dump {$path} cannot be read.");
        }

        try {
            while (! feof($handle)) {
                yield (string) fread($handle, 1024 * 1024);
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Run the callback with an option file holding the connection details, deleted afterwards.
     *
     * @param  callable(string): void  $callback
     */
    private function withOptionFile(callable $callback): void
    {
        $connection = $this->connection();

        $lines = ['[client]', 'user='.$this->optionValue($connection['username'] ?? '')];
        $lines[] = 'password='.$this->optionValue($connection['password'] ?? '');

        if (filled($connection['unix_socket'] ?? null)) {
            $lines[] = 'socket='.$this->optionValue($connection['unix_socket']);
        } else {
            $lines[] = 'host='.$this->optionValue($connection['host'] ?? '127.0.0.1');
            $lines[] = 'port='.(int) ($connection['port'] ?? 3306);
        }

        $optionFile = tempnam(sys_get_temp_dir(), 'mailbat-db-');

        if ($optionFile === false) {
            throw new RuntimeException('No temporary file could be created for the database password.');
        }

        try {
            chmod($optionFile, 0600);
            file_put_contents($optionFile, implode("\n", $lines)."\n");

            $callback($optionFile);
        } finally {
            @unlink($optionFile);
        }
    }

    /**
     * A value of the option file, quoted, so spaces and special characters of a password are kept.
     */
    private function optionValue(mixed $value): string
    {
        return '"'.addcslashes((string) $value, '\\"').'"';
    }

    /**
     * The configuration of the database connection.
     *
     * @return array{driver: string, database: string, host?: string, port?: int|string, username?: string, password?: string, unix_socket?: string, charset?: string, collation?: string}
     */
    private function connection(): array
    {
        $name = $this->connectionName ?? (string) config('database.default');

        /** @var array{driver: string, database: string, host?: string, port?: int|string, username?: string, password?: string, unix_socket?: string, charset?: string, collation?: string} $connection */
        $connection = config("database.connections.{$name}");

        if (! in_array($connection['driver'], self::SUPPORTED_DRIVERS, true)) {
            throw new RuntimeException("Backups need a MariaDB or MySQL database; the {$name} connection uses {$connection['driver']}.");
        }

        return $connection;
    }
}
