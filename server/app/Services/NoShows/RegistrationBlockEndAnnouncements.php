<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Enums\Catalogue\HookName;
use App\Enums\NoShows\RegistrationBlockDecision;
use App\Jobs\NoShows\SendRegistrationBlockNotice;
use App\Models\NoShows\RegistrationBlock;
use App\Models\People\Person;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Collection;

/**
 * Tells of each approved block from registering that ran out, once (EVT-21): for each whose
 * end has passed and whose end is not announced, the moment is written on the block, the person is told
 * they can register again and `registrationBlock.ended` is announced, in one transaction with the block's
 * row locked, so a run tried again and two runs at once tell of each block once. A block an admin ended
 * early was announced when it was ended. Nothing is done while the migration of the no-shows' records is
 * pending.
 */
final readonly class RegistrationBlockEndAnnouncements
{
    /** How many blocks a run reads at once. */
    private const int CHUNK = 200;

    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each block is announced in. Its default connection is asked at each call.
     * @param  RegistrationBlockDecisions  $decisions  Announces the hook.
     * @param  RegistrationBlockTerms  $terms  The moment now.
     * @param  Dispatcher  $jobs  Pushes each notice.
     * @param  NoShowsTable  $table  Whether the no-shows' records are there yet.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private RegistrationBlockDecisions $decisions,
        private RegistrationBlockTerms $terms,
        private Dispatcher $jobs,
        private NoShowsTable $table,
    ) {}

    /**
     * Announce every approved block whose end has passed and is not announced.
     *
     * @return int How many were announced in this run.
     */
    public function announce(): int
    {
        if (! $this->table->isThere()) {
            return 0;
        }
        $now = CarbonImmutable::instance($this->terms->now());
        $announced = 0;
        RegistrationBlock::query()->where('state', RegistrationBlockDecision::Approved->value)->whereNull('end_announced_at')
            ->where('ends_at', '<=', $now->utc()->format(self::MOMENT_FORMAT))
            ->chunkById(self::CHUNK, function (Collection $chunk) use ($now, &$announced): void {
                foreach ($chunk->all() as $block) {
                    if ($this->announceOnce($block, $now)) {
                        $announced++;
                    }
                }
            });

        return $announced;
    }

    /**
     * Mark one block's end announced, and announce it, once.
     *
     * @param  RegistrationBlock  $block  The block.
     * @param  CarbonImmutable  $now  The moment of the run.
     * @return bool Whether it was announced now; false where an earlier run announced it.
     */
    private function announceOnce(RegistrationBlock $block, CarbonImmutable $now): bool
    {
        return $this->connections->connection()->transaction(function () use ($block, $now): bool {
            $locked = RegistrationBlock::query()->whereKey($block->id)->lockForUpdate()->first();
            if ($locked === null || $locked->end_announced_at !== null) {
                return false;
            }
            $person = Person::query()->whereKey($locked->person_id)->firstOrFail();
            $locked->end_announced_at = $now;
            $locked->save();
            $this->jobs->dispatch(new SendRegistrationBlockNotice(RegistrationBlockNotices::ENDED, $locked->public_id));
            $this->decisions->announce(HookName::RegistrationBlockEnded, $locked, $person);

            return true;
        });
    }
}
