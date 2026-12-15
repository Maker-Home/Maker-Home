<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Models\Registrations\Registration;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Clock\ClockInterface;

/**
 * The coming registrations (docs/design.md ADM-1): a registration that is not canceled, for an
 * session that is not canceled, that has not ended. This is the one place that says what
 * a coming registration is: the list of people keeps to those who have, or have not, one by it.
 */
final readonly class ComingRegistrations
{
    /**
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(private ClockInterface $clock) {}

    /**
     * The coming registrations, now.
     *
     * @return Builder<Registration>
     */
    public function query(): Builder
    {
        $now = CarbonImmutable::instance($this->clock->now())->utc()->format('Y-m-d H:i:s.uP');

        return Registration::query()
            ->whereNull('canceled_at')
            ->whereExists(static function (QueryBuilder $session) use ($now): void {
                $session->selectRaw('1')->from('sessions')->whereColumn('sessions.id', 'registrations.session_id')->whereNull('sessions.canceled_at')->where('sessions.ends_at', '>', $now);
            });
    }

    /**
     * The row keys of the people who hold a coming registration now (`registrations.person_id`), for
     * a list to keep to or leave out.
     */
    public function holders(): QueryBuilder
    {
        return $this->query()->select('registrations.person_id')->toBase();
    }
}
