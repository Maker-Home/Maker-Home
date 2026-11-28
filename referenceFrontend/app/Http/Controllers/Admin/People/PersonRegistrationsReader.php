<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\Person;
use App\ApiClient\PersonNoShowList;
use App\ApiClient\Refusal;
use App\ApiClient\RegistrationBlockList;
use App\ApiClient\RegistrationList;
use App\ApiClient\RegistrationSort;
use App\Contracts\PooledReader;
use App\Http\Controllers\Admin\NoShows\NoShowHistory;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\Relationships;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * The reads of the cards of the Registrations section of a person's page ({@see ShowPerson}),
 * asked together once the person is read ({@see PersonPageRecord}), each only where the caller may see
 * it: a page of the person's registrations, the newest first, and their no-shows and blocks
 * ({@see NoShowHistory}), each by the cursor the address carries.
 *
 * It is bound for the request, and opening it forgets what an earlier opening asked.
 */
final class PersonRegistrationsReader implements PooledReader
{
    /** The query's name of the registrations' cursor. */
    public const string CURSOR = 'registrationsCursor';

    /** The part of the Registrations card. */
    public const string REGISTRATIONS = 'personRegistrations';

    /** How many registrations a page shows. */
    public const int PAGE = 10;

    /** The cursor of the page of registrations; null for the first. */
    private ?string $registrationsCursor = null;

    /** The cursor of the page of no-shows; null for the first. */
    private ?string $noShowsCursor = null;

    /** Whether the reads were asked since the page opened. */
    private bool $asked = false;

    /** @var ?PendingCall<RegistrationList> A page of registrations; null where it was not asked. */
    private ?PendingCall $registrations = null;

    /** @var ?array{noShows: PendingCall<PersonNoShowList>, blocks: PendingCall<RegistrationBlockList>} The no-shows and blocks; null where they were not asked. */
    private ?array $noShows = null;

    /**
     * @param  PersonPageRecord  $record  The person, read in the page's first round.
     * @param  CurrentPerson  $access  What the caller may do.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  NoShowHistory  $history  The person's no-shows and blocks.
     * @param  RefusalsForPeople  $refusals  Makes a card's refusal fit to show.
     */
    public function __construct(
        private readonly PersonPageRecord $record,
        private readonly CurrentPerson $access,
        private readonly ApiPool $pool,
        private readonly NoShowHistory $history,
        private readonly RefusalsForPeople $refusals,
    ) {}

    /**
     * Take the cursors the page's address carries, forgetting what was asked before.
     *
     * @param  Request  $request  The page's request.
     */
    public function open(Request $request): void
    {
        $this->registrationsCursor = FormInput::query($request, self::CURSOR);
        $this->noShowsCursor = FormInput::query($request, NoShowHistory::CURSOR);
        $this->asked = false;
        $this->registrations = null;
        $this->noShows = null;
    }

    /**
     * Ask, once, for each card's reads the caller may make, where the person was read.
     */
    #[\Override]
    public function ask(): void
    {
        $person = $this->record->person();
        if ($this->asked || ! $person instanceof Person) {
            return;
        }
        $this->asked = true;
        $relationships = Relationships::toPerson($person, $this->access);
        if ($this->access->mayCallAs('listPersonEventRegistrations', $relationships)) {
            $this->registrations = $this->pool->listPersonEventRegistrations($person->id, sort: RegistrationSort::MinusCreatedAt, cursor: $this->registrationsCursor, limit: self::PAGE, returnTotalSize: true);
        }
        if ($this->access->mayCallAs('listPersonNoShows', $relationships)) {
            $this->noShows = $this->history->ask($person->id, $this->noShowsCursor);
        }
    }

    /**
     * What the section's cards draw from these reads, by the names its view takes: each answer, or its refusal
     * fit to show; null for a card the caller may not see, which is left out whole.
     *
     * @return array{registrations: RegistrationList|ShownRefusal|null, noShowHistory: ?array{noShows: PersonNoShowList|ShownRefusal, blocks: RegistrationBlockList|ShownRefusal}}
     */
    public function shown(): array
    {
        $this->ask();
        $registrations = $this->registrations?->answer();

        return [
            'registrations' => $registrations instanceof Refusal ? $this->refusals->forPerson($registrations, 'listPersonEventRegistrations') : $registrations,
            'noShowHistory' => $this->noShows === null ? null : $this->history->drawn($this->noShows),
        ];
    }
}
