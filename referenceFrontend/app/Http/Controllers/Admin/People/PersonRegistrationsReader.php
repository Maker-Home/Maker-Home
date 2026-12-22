<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\Person;
use App\ApiClient\PersonInclude;
use App\ApiClient\PersonNoShowList;
use App\ApiClient\RegistrationBlockList;
use App\ApiClient\RegistrationList;
use App\Contracts\PooledReader;
use App\Http\Controllers\Admin\NoShows\NoShowHistory;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * The cards of the Registrations section of a person's page ({@see ShowPerson}): a page of the person's
 * registrations, the newest first, and their no-shows and blocks ({@see NoShowHistory}), each by the cursor
 * the address carries. The first page of the registrations and of the no-shows comes with the person
 * ({@see PersonPageRecord}), as the includes `registrations` and `noShows`, named only for the first
 * page; once the person is read, a later page, where the address asks for one, is asked of its list where
 * the read offers its include. The blocks come with the person too, as the include `registrationBlocks`, and
 * are read alone only where it offers the no-shows and did not give them. A card the caller may not see is left
 * out whole.
 *
 * It is bound for the request, and opening it forgets what an earlier opening asked.
 */
final class PersonRegistrationsReader implements PooledReader
{
    /** The query's name of the registrations' cursor. */
    public const string CURSOR = 'registrationsCursor';

    /** The part of the Registrations card. */
    public const string REGISTRATIONS = 'personRegistrations';

    /** How many registrations a page shows: as many as the include gives the first. */
    public const int PAGE = 10;

    /** The cursor of the page of registrations; null for the first. */
    private ?string $registrationsCursor = null;

    /** The cursor of the page of no-shows; null for the first. */
    private ?string $noShowsCursor = null;

    /** Whether the reads were asked since the page opened. */
    private bool $asked = false;

    /** @var ?PendingCall<RegistrationList> A later page of registrations; null where it was not asked. */
    private ?PendingCall $registrations = null;

    /** @var ?PendingCall<PersonNoShowList> A later page of no-shows; null where it was not asked. */
    private ?PendingCall $noShows = null;

    /** @var PendingCall<RegistrationBlockList>|RegistrationBlockList|null The blocks, as the person's read gave them or read alone; null where they were not asked. */
    private PendingCall|RegistrationBlockList|null $blocks = null;

    /**
     * @param  PersonPageRecord  $record  The person, read in the page's first round.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  NoShowHistory  $history  The person's no-shows and blocks.
     */
    public function __construct(
        private readonly PersonPageRecord $record,
        private readonly ApiPool $pool,
        private readonly NoShowHistory $history,
    ) {}

    /**
     * Take the cursors the page's address carries, forgetting what was asked before, and name the includes
     * of the first pages the cards draw.
     *
     * @param  Request  $request  The page's request.
     */
    public function open(Request $request): void
    {
        $this->registrationsCursor = FormInput::query($request, self::CURSOR);
        $this->noShowsCursor = FormInput::query($request, NoShowHistory::CURSOR);
        $this->asked = false;
        $this->registrations = $this->noShows = $this->blocks = null;
        $this->record->include(...array_merge(
            $this->registrationsCursor === null ? [PersonInclude::Registrations] : [],
            $this->noShowsCursor === null ? [PersonInclude::NoShows] : [],
            [PersonInclude::RegistrationBlocks],
        ));
    }

    /**
     * Ask, once, for each later page the address asks for where the person's read offers its include, and
     * for the blocks where it offers the no-shows.
     */
    #[\Override]
    public function ask(): void
    {
        $person = $this->record->person();
        if ($this->asked || ! $person instanceof Person) {
            return;
        }
        $this->asked = true;
        if ($this->registrationsCursor !== null && $this->record->offers(PersonInclude::Registrations)) {
            // Its cursor goes on in the list's own order, the newest first, as the include gave the first page.
            $this->registrations = $this->pool->listPersonRegistrations($person->id, cursor: $this->registrationsCursor, limit: self::PAGE, returnTotalSize: true);
        }
        if ($this->record->offers(PersonInclude::NoShows)) {
            $this->noShows = $this->noShowsCursor === null ? null : $this->pool->listPersonNoShows($person->id, $this->noShowsCursor, returnTotalSize: true);
            // The blocks come with the person, as its include, and are read alone where the read did not give them.
            $this->blocks = $person->included->registrationBlocks ?? $this->history->askBlocks($person->id);
        }
    }

    /**
     * What the section's cards draw, by the names its view takes: each list, or its refusal fit to show;
     * null for a card the caller may not see, which is left out whole.
     *
     * @return array{registrations: RegistrationList|ShownRefusal|null, noShowHistory: ?array{noShows: PersonNoShowList|ShownRefusal, blocks: RegistrationBlockList|ShownRefusal}}
     */
    public function shown(): array
    {
        $this->ask();
        $person = $this->record->person();
        $included = $person instanceof Person ? $person->included : null;
        $noShows = $this->record->listed(PersonInclude::NoShows, $included?->noShows, $this->noShows, 'listPersonNoShows');

        return [
            'registrations' => $this->record->listed(PersonInclude::Registrations, $included?->registrations, $this->registrations, 'listPersonRegistrations'),
            'noShowHistory' => $noShows === null || $this->blocks === null ? null : $this->history->drawnWith($noShows, $this->blocks),
        ];
    }
}
