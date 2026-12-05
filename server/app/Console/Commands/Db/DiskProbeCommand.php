<?php

declare(strict_types=1);

namespace App\Console\Commands\Db;

use App\Support\Database\DatabaseHostDiskProbe;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Contracts\Config\Repository;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * `mh db disk-probe`: print the statements a database superuser runs, once, to install the probe through
 * which the database host reports its free disk, and to let this server's account execute it
 * (docs/design.md OPS-11, OPS-35; {@see DatabaseHostDiskProbe}).
 *
 * Where the server's account is not a superuser, as in production, the migrations cannot install the
 * probe, and until a superuser does, the disk shows as unknown: every deferred step refuses and the
 * restore test refuses to make its scratch database. This writes nothing and connects to nothing: it
 * prints SQL on standard output alone, for the superuser to run against the server's database in one
 * transaction, after a comment naming that database. The schema and the account are the ones the server
 * connects with. The statements remove any probe there first and make it anew, so the probe is always
 * the superuser's own: `CREATE OR REPLACE` keeps a function's owner, and a probe that a restore made
 * (`pg_restore --no-owner` makes every object the restoring account's) would otherwise stay the
 * server's account's, which may not run a program, and the disk would stay unknown. So running it again
 * is how a restored database's probe is repaired, and how an earlier probe that an upgrade stops at is
 * replaced.
 *
 *     mh db disk-probe | docker compose -f compose.yml -f production/compose.yml \
 *         --env-file /etc/makerhome/makerhome.env exec -T mh-db \
 *         psql -U postgres -d makerhome -v ON_ERROR_STOP=1 --single-transaction
 */
#[Signature('mh:db:disk-probe')]
#[Description('Print the statements a database superuser runs to install the disk probe and let this server execute it')]
final class DiskProbeCommand extends Command
{
    /**
     * Print the statements.
     *
     * @param  Repository  $config  The connection the server uses: its database, schema and account.
     */
    public function handle(Repository $config): int
    {
        $connection = 'database.connections.'.$this->text($config->get('database.default'));
        $database = $this->text($config->get($connection.'.database'));
        $schema = trim(explode(',', $this->text($config->get($connection.'.search_path')))[0]);
        $account = $this->text($config->get($connection.'.username'));
        if ($database === '' || $schema === '' || $account === '') {
            $this->error('The server\'s database, schema or account is not set (MH_DB, MH_DB_USERNAME), so the statements cannot name them.');

            return self::FAILURE;
        }

        $this->sql("-- The disk probe for the database {$database}, run once by a database superuser, in one transaction.");
        $this->sql('SET LOCAL search_path TO '.self::identifier($schema).';');
        $this->sql(DatabaseHostDiskProbe::removeStatement().';');
        foreach (DatabaseHostDiskProbe::installStatements() as $statement) {
            $this->sql($statement.';');
        }
        $this->sql('GRANT EXECUTE ON FUNCTION '.DatabaseHostDiskProbe::FUNCTION_NAME.'() TO '.self::identifier($account).';');

        return self::SUCCESS;
    }

    /**
     * Write SQL as it is, never read for the console's style tags.
     *
     * @param  string  $text  One or more lines of SQL.
     */
    private function sql(string $text): void
    {
        $this->output->writeln($text, OutputInterface::OUTPUT_RAW);
    }

    /**
     * A name as PostgreSQL reads it quoted, whatever it holds.
     *
     * @param  string  $name  A schema's or an account's name.
     */
    private static function identifier(string $name): string
    {
        return '"'.str_replace('"', '""', $name).'"';
    }

    /**
     * A configuration value as text: empty when it is not text.
     *
     * @param  string|int|bool|array<mixed>|null  $value  The value, as the configuration holds it.
     */
    private function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }
}
