<?php

declare(strict_types=1);

namespace App\Support\Database;

use App\Services\Database\DiskProbeInstaller;

/**
 * The function that lets the database host report its own free disk, and the statements that install
 * and remove it.
 *
 * PostgreSQL has no function that reports free disk. This one has the server run `df` on its own host,
 * against its own data directory, through `COPY ... FROM PROGRAM`, and returns the bytes available to
 * it. Running a program is a superuser's power, so the function is `SECURITY DEFINER`, owned by a
 * superuser, and takes no argument. What keeps an account allowed to execute it from doing anything more
 * than learn the free space:
 *
 * - The program is fixed: `df` and the server's own data directory, which no session can change.
 * - The search path is fixed to `pg_catalog, pg_temp`. PostgreSQL never looks in `pg_temp` for a
 *   function or an operator, and `pg_catalog` comes first for every name the body uses.
 * - The table the program's output is copied into is the function's own, made fresh at each call. A
 *   table of that name that the caller made first, with triggers that would run as the superuser, is
 *   dropped without being written (dropping fires no trigger); anything else of that name, or anything
 *   that depends on it, makes the call fail rather than be used. The table goes at the end of the
 *   transaction, and the caller has no privilege on it while it lasts.
 * - Nobody but its owner may execute it: every privilege is taken from PUBLIC, and a superuser grants
 *   `EXECUTE` to the one account that needs it, the application's.
 *
 * It is installed by a superuser, once per database ({@see DiskProbeInstaller}):
 * by `mh db upgrade` and `mh db install` when their account is one, as in development, and after a base
 * file is loaded, since `mh db release` leaves the probe out of the base file. Otherwise the guard
 * reports the disk as unknown and refuses, and a superuser runs what `mh db disk-probe` prints: these
 * statements and the grant of `EXECUTE` to the account.
 */
final class DatabaseHostDiskProbe
{
    /** The function's name. */
    public const string FUNCTION_NAME = 'mh_database_host_free_bytes';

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
                DROP TABLE IF EXISTS pg_temp.mh_disk_probe_output;
                CREATE TEMPORARY TABLE mh_disk_probe_output (line text) ON COMMIT DROP;
                EXECUTE format(
                    'COPY pg_temp.mh_disk_probe_output FROM PROGRAM %L',
                    'df -B1 --output=avail ' || \$q\$'\$q\$ || replace(data_folder, \$q\$'\$q\$, \$q\$'"'"'\$q\$) || \$q\$'\$q\$
                );
                SELECT trim(line) INTO reported FROM pg_temp.mh_disk_probe_output WHERE trim(line) ~ '^[0-9]+$' LIMIT 1;
                DROP TABLE pg_temp.mh_disk_probe_output;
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

    /**
     * The function's body as {@see installStatements()} writes it, the text PostgreSQL keeps as its
     * source, so an installed probe can be told from an earlier one.
     *
     * @throws \LogicException When the install statement holds no body, which would be a defect here.
     */
    public static function body(): string
    {
        if (preg_match('/\$probe\$(.*)\$probe\$/s', self::installStatements()[0], $parts) !== 1) {
            throw new \LogicException('The probe\'s install statement has no body.');
        }

        return $parts[1];
    }

    /**
     * The statement that removes the function, when it is there.
     *
     * @return literal-string
     */
    public static function removeStatement(): string
    {
        return 'DROP FUNCTION IF EXISTS '.self::FUNCTION_NAME.'()';
    }
}
