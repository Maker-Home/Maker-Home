<?php

declare(strict_types=1);

namespace App\Support\Database;

/**
 * The function that lets the database host report its own free disk, and the statements that install it.
 *
 * PostgreSQL has no function that reports free disk. This one has the server run `df` on its own host,
 * against its own data directory, through `COPY ... FROM PROGRAM`, and returns the bytes available to
 * it. Running a program is a superuser's power, so the function is `SECURITY DEFINER`, owned by a
 * superuser, takes no argument and runs one fixed command: an account allowed to execute it can learn
 * the free space and nothing more. Nobody but its owner and the accounts granted it may execute it.
 *
 * It is installed by a superuser, once per database. The migration that adds it installs it when the
 * account running the migrations is one, as in development, where that account owns the database
 * server; otherwise the guard reports the disk as unknown and refuses, and a superuser runs
 * {@see installStatements()} by hand, then grants the account `EXECUTE` on it.
 */
final class DatabaseHostDiskProbe
{
    /** The function's name. */
    public const string FUNCTION_NAME = 'mh_database_host_free_bytes';

    /** The migration that installs it, named in the reason a person reads when it is missing. */
    public const string MIGRATION = '0001_01_01_000002_create_database_host_disk_probe';

    /**
     * The statements that install the function, in order.
     *
     * @return list<literal-string>
     */
    public static function installStatements(): array
    {
        $function = self::FUNCTION_NAME;

        return [
            <<<SQL
            CREATE OR REPLACE FUNCTION {$function}() RETURNS bigint
            LANGUAGE plpgsql
            SECURITY DEFINER
            SET search_path = pg_catalog, pg_temp
            AS \$probe\$
            DECLARE
                data_folder text := current_setting('data_directory');
                reported text;
            BEGIN
                CREATE TEMPORARY TABLE IF NOT EXISTS mh_disk_probe_output (line text);
                TRUNCATE pg_temp.mh_disk_probe_output;
                EXECUTE format(
                    'COPY pg_temp.mh_disk_probe_output FROM PROGRAM %L',
                    'df -B1 --output=avail ' || \$q\$'\$q\$ || replace(data_folder, \$q\$'\$q\$, \$q\$'"'"'\$q\$) || \$q\$'\$q\$
                );
                SELECT trim(line) INTO reported FROM pg_temp.mh_disk_probe_output WHERE trim(line) ~ '^[0-9]+$' LIMIT 1;
                IF reported IS NULL THEN
                    RAISE EXCEPTION 'df gave no free space figure for the data directory';
                END IF;
                RETURN reported::bigint;
            END
            \$probe\$
            SQL,
            "REVOKE ALL ON FUNCTION {$function}() FROM PUBLIC",
        ];
    }
}
