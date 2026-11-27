<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\AccessCardList;
use App\ApiClient\ApiPool;
use App\ApiClient\BadgeEnrollmentList;
use App\ApiClient\CertificationHoldingList;
use App\ApiClient\PendingCall;
use App\ApiClient\Person;
use App\ApiClient\Refusal;
use App\Contracts\PooledReader;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\Relationships;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * The reads of the cards of the Access tab of a person's page ({@see ShowPersonAccess}), asked together
 * once the person is read ({@see PersonPageRecord}), each only where the caller may see it: the
 * certifications they hold, their access cards and the phones enrolled for their badge, the cards and the
 * phones a page at a time by the cursors the address carries.
 *
 * It is bound for the request, and opening it forgets what an earlier opening asked.
 */
final class PersonAccessReader implements PooledReader
{
    /** The cursor of the page of access cards; null for the first. */
    private ?string $cardsCursor = null;

    /** The cursor of the page of phones; null for the first. */
    private ?string $phonesCursor = null;

    /** Whether the reads were asked since the page opened. */
    private bool $asked = false;

    /** @var ?PendingCall<CertificationHoldingList> The certifications held; null where it was not asked. */
    private ?PendingCall $certifications = null;

    /** @var ?PendingCall<AccessCardList> A page of access cards; null where it was not asked. */
    private ?PendingCall $accessCards = null;

    /** @var ?PendingCall<BadgeEnrollmentList> A page of the badge's phones; null where it was not asked. */
    private ?PendingCall $phones = null;

    /**
     * @param  PersonPageRecord  $record  The person, read in the page's first round.
     * @param  CurrentPerson  $access  What the caller may do.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RefusalsForPeople  $refusals  Makes a card's refusal fit to show.
     */
    public function __construct(
        private readonly PersonPageRecord $record,
        private readonly CurrentPerson $access,
        private readonly ApiPool $pool,
        private readonly RefusalsForPeople $refusals,
    ) {}

    /**
     * Take the cursors the page's address carries, forgetting what was asked before.
     *
     * @param  Request  $request  The page's request.
     */
    public function open(Request $request): void
    {
        $this->cardsCursor = FormInput::query($request, ShowPersonAccess::CARDS_CURSOR);
        $this->phonesCursor = FormInput::query($request, ShowPersonAccess::PHONES_CURSOR);
        $this->asked = false;
        $this->certifications = $this->accessCards = $this->phones = null;
    }

    /**
     * Ask, once, for each card's read the caller may make, where the person was read.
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
        if ($this->access->mayCallAs('listPersonCertificationHoldings', $relationships)) {
            $this->certifications = $this->pool->listPersonCertificationHoldings($person->id);
        }
        if ($this->access->mayCallAs('listAccessCards', $relationships)) {
            $this->accessCards = $this->pool->listAccessCards($person->id, $this->cardsCursor, ShowPersonAccess::PAGE, returnTotalSize: true);
        }
        if ($this->access->mayCallAs('listBadgeEnrollments', $relationships)) {
            $this->phones = $this->pool->listBadgeEnrollments($person->id, $this->phonesCursor, ShowPersonAccess::PAGE, returnTotalSize: true);
        }
    }

    /**
     * What the tab's cards draw from these reads, by the names its view takes: each answer, or its refusal
     * fit to show; null for a card the caller may not see, which is left out whole.
     *
     * @return array{certifications: CertificationHoldingList|ShownRefusal|null, accessCards: AccessCardList|ShownRefusal|null, phones: BadgeEnrollmentList|ShownRefusal|null}
     */
    public function shown(): array
    {
        $this->ask();

        return [
            'certifications' => $this->part($this->certifications, 'listPersonCertificationHoldings'),
            'accessCards' => $this->part($this->accessCards, 'listAccessCards'),
            'phones' => $this->part($this->phones, 'listBadgeEnrollments'),
        ];
    }

    /**
     * One card as the API answered it: the answer, or its refusal fit to show; null where it was not asked.
     *
     * @template T of object
     *
     * @param  ?PendingCall<T>  $asked  The read.
     * @param  string  $operation  The operation, for the log.
     * @return T|ShownRefusal|null
     */
    private function part(?PendingCall $asked, string $operation): ?object
    {
        $answer = $asked?->answer();

        return $answer instanceof Refusal ? $this->refusals->forPerson($answer, $operation) : $answer;
    }
}
