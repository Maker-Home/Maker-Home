<?php

declare(strict_types=1);

namespace App\Services\Admin\Sessions;

use App\ApiClient\ApiPool;
use App\ApiClient\CategoryHeading;
use App\ApiClient\CategoryHeadingList;
use App\ApiClient\Certification;
use App\ApiClient\CertificationList;
use App\ApiClient\PendingCall;
use App\ApiClient\Program;
use App\ApiClient\ProgramList;
use App\ApiClient\Reference;
use App\ApiClient\ReferenceList;
use App\ApiClient\Refusal;
use App\ApiClient\RosterType;
use App\ApiClient\RosterTypeList;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;

/**
 * What the session forms offer to choose from, as the API answers it now (EVT-1, EVT-25, EVT-29, CERT-5): the
 * areas a session can be held in, the categories, the programs in use, the certifications a program can grant or
 * require, each the first page of its list, the largest the API gives, and the roster types a program can
 * choose, every page of them. The areas come from the sessions part's own list, so that whoever manages sessions
 * chooses one without being able to see areas. Nothing is kept: a form asks again each time it is drawn, so an
 * area retired a minute ago is not offered. A list the API refuses is offered empty, beside the refusal.
 */
final readonly class SessionChoices
{
    /** The most of each offered: the largest page the API gives. */
    public const int MOST = 200;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show.
     */
    public function __construct(
        private ApiPool $pool,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * The areas that are not retired, by name, which a session may be held in: the API offers no other.
     *
     * @return list<Reference>|ShownRefusal
     */
    public function areas(): array|ShownRefusal
    {
        return $this->areasOf($this->pool->listSessionAreas(limit: self::MOST)->answer());
    }

    /**
     * The areas from listSessionAreas's answer, as {@see areas()} gives them, for a page that read it with others.
     *
     * @param  ReferenceList|Refusal  $areas  The answer.
     * @return list<Reference>|ShownRefusal
     */
    public function areasOf(ReferenceList|Refusal $areas): array|ShownRefusal
    {
        return $areas instanceof Refusal ? $this->refusals->forPerson($areas, 'listSessionAreas') : $areas->items;
    }

    /**
     * The categories in use, by name.
     *
     * @return list<CategoryHeading>|ShownRefusal
     */
    public function categories(): array|ShownRefusal
    {
        return $this->categoriesOf($this->pool->listCategories(limit: self::MOST)->answer());
    }

    /**
     * The categories from listCategories's answer, as {@see categories()} gives them.
     *
     * @param  CategoryHeadingList|Refusal  $categories  The answer.
     * @return list<CategoryHeading>|ShownRefusal
     */
    public function categoriesOf(CategoryHeadingList|Refusal $categories): array|ShownRefusal
    {
        return $categories instanceof Refusal ? $this->refusals->forPerson($categories, 'listCategories') : $categories->items;
    }

    /**
     * The programs in use, by name.
     *
     * @return list<Program>|ShownRefusal
     */
    public function programs(): array|ShownRefusal
    {
        return $this->programsOf($this->pool->listPrograms(limit: self::MOST)->answer());
    }

    /**
     * The programs from listPrograms's answer, as {@see programs()} gives them.
     *
     * @param  ProgramList|Refusal  $programs  The answer.
     * @return list<Program>|ShownRefusal
     */
    public function programsOf(ProgramList|Refusal $programs): array|ShownRefusal
    {
        return $programs instanceof Refusal ? $this->refusals->forPerson($programs, 'listPrograms') : $programs->items;
    }

    /**
     * The certifications the person may see that are not deleted, by name, which a program can grant or
     * require.
     *
     * @param  ?PendingCall<CertificationList>  $asked  The list, asked; null to read it here.
     * @return list<Certification>|ShownRefusal
     */
    public function certifications(?PendingCall $asked = null): array|ShownRefusal
    {
        $certifications = ($asked ?? $this->pool->listCertifications(limit: self::MOST))->answer();

        return $certifications instanceof Refusal ? $this->refusals->forPerson($certifications, 'listCertifications') : array_values(array_filter($certifications->items, static fn (Certification $certification): bool => $certification->retiredAt === null));
    }

    /**
     * Ask, in the request's pool, for the first page of the roster types, the largest the API gives.
     *
     * @return PendingCall<RosterTypeList>
     */
    public function askRosterTypes(): PendingCall
    {
        return $this->pool->listRosterTypes(limit: self::MOST);
    }

    /**
     * The roster types a program can choose, in the order the server declares them, every page of them.
     *
     * @param  ?PendingCall<RosterTypeList>  $asked  The first page, asked; null to read it here.
     * @return list<RosterType>|ShownRefusal
     */
    public function rosterTypes(?PendingCall $asked = null): array|ShownRefusal
    {
        $page = ($asked ?? $this->askRosterTypes())->answer();
        $types = [];
        while (! $page instanceof Refusal) {
            $types = [...$types, ...$page->items];
            if ($page->nextCursor === null) {
                return $types;
            }
            $page = $this->pool->listRosterTypes(cursor: $page->nextCursor, limit: self::MOST)->answer();
        }

        return $this->refusals->forPerson($page, 'listRosterTypes');
    }
}
