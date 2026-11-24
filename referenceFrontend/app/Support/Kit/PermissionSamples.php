<?php

declare(strict_types=1);

namespace App\Support\Kit;

use App\Support\Admin\Permissions\PermissionGrid;
use Illuminate\Contracts\Foundation\Application;
use Psr\Log\LoggerInterface;

/**
 * The catalogues the kit's page of the permissions draws (/components/permissions), cut from the
 * catalogue as it will be generated and written in the contract's shape: `resources/kit/permissionsSample.json`.
 * It holds the Members card's People, with its ticks, and Profile fields, the Money card's Invoices,
 * Invoice adjustments and Payments, and the Events card whole; the built-in permissions of People and of
 * Registrations; All permissions; the titles of the relationships and of the other built-in holders, the
 * tags' areas and titles, and each area's title; and the permissions the Events starting role holds there. None of it is a record, and nothing
 * reaches the API. The kit's pages are served in development and testing alone (routes/web/kit.php).
 */
final readonly class PermissionSamples
{
    /** The sample catalogues, in the contract's shape. */
    public const string FILE = 'kit/permissionsSample.json';

    /**
     * @param  LoggerInterface  $log  Where the grid logs what it leaves out.
     * @param  Application  $app  Where the frontend's resources are.
     */
    public function __construct(private LoggerInterface $log, private Application $app) {}

    /**
     * The grid the sample catalogues give.
     */
    public function grid(): PermissionGrid
    {
        $sample = $this->sample();

        return PermissionGrid::read(
            self::part($sample, 'permissions'),
            self::part($sample, 'permissionRows'),
            self::part($sample, 'relationships'),
            self::part($sample, 'tags'),
            array_filter(self::part($sample, 'areas'), is_string(...)),
            $this->log,
        );
    }

    /**
     * The permissions the Events starting role holds of the sample's rows.
     *
     * @return list<string>
     */
    public function eventsRole(): array
    {
        return array_values(array_filter(self::part($this->sample(), 'given'), is_string(...)));
    }

    /**
     * The sample catalogues, as the file holds them.
     *
     * @return array<array-key, mixed>
     */
    private function sample(): array
    {
        $read = json_decode((string) file_get_contents($this->app->resourcePath(self::FILE)), true, 32, JSON_THROW_ON_ERROR);

        return is_array($read) ? $read : [];
    }

    /**
     * One part of the sample: a list or a map; empty where it holds no such part.
     *
     * @param  array<array-key, mixed>  $sample  The sample.
     * @param  string  $part  The part.
     * @return array<array-key, mixed>
     */
    private static function part(array $sample, string $part): array
    {
        return is_array($sample[$part] ?? null) ? $sample[$part] : [];
    }
}
