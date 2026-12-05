<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\AccessCardList;
use App\ApiClient\ApiPool;
use App\ApiClient\BadgeEnrollmentList;
use App\ApiClient\CertificationHoldingList;
use App\ApiClient\PendingCall;
use App\ApiClient\Person;
use App\ApiClient\PersonInclude;
use App\Contracts\PooledReader;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * The cards of the Access section of a person's page ({@see ShowPerson}): the certifications they hold,
 * their access cards and the phones enrolled for their badge, the cards and the phones a page at a time by
 * the cursors the address carries. Each comes with the person ({@see PersonPageRecord}), as the includes
 * `certificationHoldings`, `accessCards` and `badgeEnrollments`, the last two named only for the first page;
 * a later page, where the address asks for one, is asked of its list once the person is read and only
 * where the read offers its include. A card the caller may not see is left out whole.
 *
 * It is bound for the request, and opening it forgets what an earlier opening asked.
 */
final class PersonAccessReader implements PooledReader
{
    /** The query's name of the access cards' cursor. */
    public const string CARDS_CURSOR = 'accessCardsCursor';

    /** The query's name of the badge's phones' cursor. */
    public const string PHONES_CURSOR = 'phonesCursor';

    /** The parts Assign card, Replace and Unassign redraw in place (public/assets/parts.js): the Access cards card, and the Summary of the At a glance column, which counts the current cards. */
    public const string CARDS = 'personAccessCards personSummary';

    /** The parts Revoke redraws in place: the Badge card, and the Summary, which counts the badge's phones. */
    public const string BADGE = 'personBadge personSummary';

    /** How many cards or phones a later page shows: as many as the include gives the first. */
    public const int PAGE = 50;

    /** The cursor of the page of access cards; null for the first. */
    private ?string $cardsCursor = null;

    /** The cursor of the page of phones; null for the first. */
    private ?string $phonesCursor = null;

    /** Whether the reads were asked since the page opened. */
    private bool $asked = false;

    /** @var ?PendingCall<AccessCardList> A later page of access cards; null where it was not asked. */
    private ?PendingCall $accessCards = null;

    /** @var ?PendingCall<BadgeEnrollmentList> A later page of the badge's phones; null where it was not asked. */
    private ?PendingCall $phones = null;

    /**
     * The name of the form of a row's act on the page, which its refusal is drawn beside.
     *
     * @param  string  $id  The access card's or the phone's id.
     */
    public static function formFor(string $id): string
    {
        return 'access'.$id;
    }

    /**
     * @param  PersonPageRecord  $record  The person, read in the page's first round.
     * @param  ApiPool  $pool  The request's reads sent together.
     */
    public function __construct(
        private readonly PersonPageRecord $record,
        private readonly ApiPool $pool,
    ) {}

    /**
     * Take the cursors the page's address carries, forgetting what was asked before, and name the includes
     * of the first pages the cards draw.
     *
     * @param  Request  $request  The page's request.
     */
    public function open(Request $request): void
    {
        $this->cardsCursor = FormInput::query($request, self::CARDS_CURSOR);
        $this->phonesCursor = FormInput::query($request, self::PHONES_CURSOR);
        $this->asked = false;
        $this->accessCards = $this->phones = null;
        $this->record->include(...array_merge(
            [PersonInclude::CertificationHoldings],
            $this->cardsCursor === null ? [PersonInclude::AccessCards] : [],
            $this->phonesCursor === null ? [PersonInclude::BadgeEnrollments] : [],
        ));
    }

    /**
     * Ask, once, for each later page the address asks for, where the person's read offers its include.
     */
    #[\Override]
    public function ask(): void
    {
        $person = $this->record->person();
        if ($this->asked || ! $person instanceof Person) {
            return;
        }
        $this->asked = true;
        if ($this->cardsCursor !== null && $this->record->offers(PersonInclude::AccessCards)) {
            $this->accessCards = $this->pool->listAccessCards($person->id, $this->cardsCursor, self::PAGE, returnTotalSize: true);
        }
        if ($this->phonesCursor !== null && $this->record->offers(PersonInclude::BadgeEnrollments)) {
            $this->phones = $this->pool->listBadgeEnrollments($person->id, $this->phonesCursor, self::PAGE, returnTotalSize: true);
        }
    }

    /**
     * What the section's cards draw, by the names its view takes: each list, or its refusal fit to show;
     * null for a card the caller may not see, which is left out whole.
     *
     * @return array{certifications: CertificationHoldingList|ShownRefusal|null, accessCards: AccessCardList|ShownRefusal|null, phones: BadgeEnrollmentList|ShownRefusal|null}
     */
    public function shown(): array
    {
        $this->ask();
        $person = $this->record->person();
        $included = $person instanceof Person ? $person->included : null;

        return [
            'certifications' => $this->record->listed(PersonInclude::CertificationHoldings, $included?->certificationHoldings, null, 'readPerson'),
            'accessCards' => $this->record->listed(PersonInclude::AccessCards, $included?->accessCards, $this->accessCards, 'listAccessCards'),
            'phones' => $this->record->listed(PersonInclude::BadgeEnrollments, $included?->badgeEnrollments, $this->phones, 'listBadgeEnrollments'),
        ];
    }
}
