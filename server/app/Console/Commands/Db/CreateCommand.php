<?php

declare(strict_types=1);

namespace App\Console\Commands\Db;

use App\Services\Audit\MigrationWindow;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\DatabaseManager;

/**
 * `mh db create <name>`: make a database from scratch on the server the environment names, then install
 * into it as `mh db install` does.
 *
 * The name is a plain lower-case identifier. A database of that name that already exists is refused.
 * The account needs the right to create databases, which the development account has.
 */
#[Signature('mh:db:create
    {name : The new database\'s name: lower-case letters, digits and _}
    {--load-samples : Also load the sample data, for development}')]
#[Description('Create a database from scratch')]
final class CreateCommand extends DatabaseCommand
{
    /**
     * Create and install.
     *
     * @param  Repository  $config  The connection's settings, pointed at the new database.
     * @param  DatabaseManager  $databases  The connections, made again after the change.
     * @param  MigrationWindow  $migrations  Lets the one schema statement through.
     */
    public function handle(Repository $config, DatabaseManager $databases, MigrationWindow $migrations): int
    {
        $name = (string) $this->argument('name');
        if (preg_match('/^[a-z_][a-z0-9_]{0,62}\z/', $name) !== 1) {
            $this->error("'{$name}' is not a database name here: lower-case letters, digits and _, starting with a letter or _.");

            return self::FAILURE;
        }
        $connectionName = $databases->getDefaultConnection();
        $setting = "database.connections.{$connectionName}.database";
        $original = $config->get($setting);

        $config->set($setting, 'postgres');
        $databases->purge($connectionName);
        $server = $databases->connection();
        $exists = $server->selectOne('SELECT EXISTS (SELECT 1 FROM pg_database WHERE datname = ?) AS found', [$name]);
        if (is_object($exists) && ($exists->found ?? false) === true) {
            $config->set($setting, $original);
            $databases->purge($connectionName);
            $this->error("A database {$name} already exists; nothing was done.");

            return self::FAILURE;
        }
        $migrations->during(static fn (): bool => $server->statement('CREATE DATABASE "'.$name.'"'));
        $this->line("Created the database {$name}.");

        $config->set($setting, $name);
        $databases->purge($connectionName);

        return $this->call('mh:db:install', ['--load-samples' => $this->option('load-samples') === true]);
    }
}
