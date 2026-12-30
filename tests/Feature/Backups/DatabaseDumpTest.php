<?php

use App\Actions\DatabaseDump;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;

beforeEach(function () {
    $this->dumpConfiguration = [
        'driver' => 'mariadb',
        'host' => 'db',
        'port' => 3306,
        'database' => 'mailbat',
        'username' => 'mailbat',
        'password' => 'p4ss "word" \\ with spaces',
        'charset' => 'utf8mb4',
        'collation' => 'utf8mb4_unicode_ci',
    ];
});

/**
 * The tools of a connection to a MariaDB server that is never reached: the processes are faked.
 *
 * @param  array<string, mixed>  $connection
 */
function mariadbDump(array $connection): DatabaseDump
{
    config(['database.connections.backup-test' => $connection]);

    return new DatabaseDump('backup-test');
}

/**
 * The option file a faked process was given, read while it ran (it is deleted afterwards).
 */
function optionFileOf(PendingProcess $process): string
{
    $option = collect($process->command)->first(fn (string $argument): bool => str_starts_with($argument, '--defaults-extra-file='));

    return (string) file_get_contents(substr($option, strlen('--defaults-extra-file=')));
}

test('the dump is written by mariadb-dump from one snapshot, with the password in an option file only', function () {
    $databaseDump = mariadbDump($this->dumpConfiguration);
    $optionFile = null;
    Process::fake(function (PendingProcess $process) use (&$optionFile) {
        $optionFile = optionFileOf($process);

        return Process::result();
    });

    $databaseDump->create('/backups/database.sql');

    Process::assertRan(fn (PendingProcess $process): bool => $process->command[0] === 'mariadb-dump'
        && str_starts_with($process->command[1], '--defaults-extra-file=')
        && in_array('--single-transaction', $process->command, true)
        && in_array('--result-file=/backups/database.sql', $process->command, true)
        && end($process->command) === 'mailbat'
        && ! str_contains(implode(' ', $process->command), 'p4ss'));
    expect($optionFile)->toBe("[client]\nuser=\"mailbat\"\npassword=\"p4ss \\\"word\\\" \\\\ with spaces\"\nhost=\"db\"\nport=3306\n");
});

test('the option file is deleted after the dump', function () {
    $databaseDump = mariadbDump($this->dumpConfiguration);
    $optionFilePath = null;
    Process::fake(function (PendingProcess $process) use (&$optionFilePath) {
        $optionFilePath = substr($process->command[1], strlen('--defaults-extra-file='));

        return Process::result();
    });

    $databaseDump->create('/backups/database.sql');

    expect($optionFilePath)->not->toBeFile();
});

test('a failed dump throws the error of mariadb-dump', function () {
    $databaseDump = mariadbDump($this->dumpConfiguration);
    Process::fake(['*' => Process::result(errorOutput: "mariadb-dump: Got error: 1045: Access denied\n", exitCode: 2)]);

    expect(fn () => $databaseDump->create('/backups/database.sql'))
        ->toThrow(RuntimeException::class, 'The database could not be dumped: mariadb-dump: Got error: 1045: Access denied');
});

test('loading a dump recreates the database first, so no table of a newer version is left', function () {
    $databaseDump = mariadbDump($this->dumpConfiguration);
    $dumpPath = tempnam(sys_get_temp_dir(), 'dump-');
    file_put_contents($dumpPath, "CREATE TABLE `subscribers` (...);\n");
    Process::fake();

    $databaseDump->load($dumpPath);

    Process::assertRan(fn (PendingProcess $process): bool => $process->command[0] === 'mariadb'
        && str_starts_with($process->command[1], '--defaults-extra-file=')
        && implode('', iterator_to_array($process->input, false)) === "DROP DATABASE IF EXISTS `mailbat`;\n"
            ."CREATE DATABASE `mailbat` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\n"
            ."USE `mailbat`;\n"
            ."CREATE TABLE `subscribers` (...);\n");
    unlink($dumpPath);
});

test('a database other than MariaDB or MySQL cannot be backed up', function () {
    config(['database.connections.backup-test' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    Process::fake();

    expect(fn () => (new DatabaseDump('backup-test'))->create('/backups/database.sql'))
        ->toThrow(RuntimeException::class, 'Backups need a MariaDB or MySQL database');

    Process::assertNothingRan();
});
