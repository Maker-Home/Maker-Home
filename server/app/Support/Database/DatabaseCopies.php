<?php

declare(strict_types=1);

namespace App\Support\Database;

/**
 * A copy of the default database connection under a name of its own, such as the stored log's, which
 * writes outside the request's transaction: named in `pg_stat_activity` by its `application_name`, and,
 * where the default is kept between requests, kept in a pool of its own by naming the pool in
 * `PDO::ATTR_PERSISTENT`, so it never shares the default's session (config/database.php).
 */
final class DatabaseCopies
{
    /**
     * The configuration of a copy of a connection.
     *
     * @param  array<array-key, mixed>  $config  The configuration copied.
     * @param  string  $name  The copy's connection name.
     * @return array<array-key, mixed>
     */
    public static function of(array $config, string $name): array
    {
        $options = is_array($config['options'] ?? null) ? $config['options'] : [];
        if (($options[\PDO::ATTR_PERSISTENT] ?? false) !== false) {
            $options[\PDO::ATTR_PERSISTENT] = $name;
        }

        return [...$config, 'application_name' => $name, 'options' => $options];
    }
}
