<?php

declare(strict_types=1);

namespace App\Support\Backups;

use Illuminate\Database\Connection;

/**
 * How PostgreSQL's tools reach one database (docs/design.md OPS-3): the connection's own settings, with
 * the password kept out of every dump and every log.
 */
final readonly class DatabaseAddress
{
    /** @var \Closure(): string Gives the password. */
    private \Closure $password;

    /**
     * @param  string  $host  The database server's host.
     * @param  string  $port  Its port.
     * @param  string  $username  The account.
     * @param  string  $password  The account's password.
     * @param  string  $database  The database's name.
     */
    public function __construct(
        public string $host,
        public string $port,
        public string $username,
        #[\SensitiveParameter] string $password,
        public string $database,
    ) {
        $this->password = static fn (): string => $password;
    }

    /**
     * How PostgreSQL's tools reach a connection's database.
     *
     * @param  Connection  $connection  The connection.
     */
    public static function of(Connection $connection): self
    {
        $setting = static fn (string $key, string $default = ''): string => is_scalar($value = $connection->getConfig($key)) ? (string) $value : $default;

        return new self($setting('host', 'localhost'), $setting('port', '5432'), $setting('username'), $setting('password'), $connection->getDatabaseName());
    }

    /**
     * The same server and account, another database.
     *
     * @param  string  $database  The other database's name.
     */
    public function withDatabase(string $database): self
    {
        return new self($this->host, $this->port, $this->username, ($this->password)(), $database);
    }

    /**
     * The password, for the child process's environment alone.
     */
    public function password(): string
    {
        return ($this->password)();
    }

    /**
     * Everything but the password.
     *
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['host' => $this->host, 'port' => $this->port, 'username' => $this->username, 'database' => $this->database];
    }
}
