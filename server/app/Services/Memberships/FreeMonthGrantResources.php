<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Http\Resources\Memberships\FreeMonthGrant as FreeMonthGrantResource;
use App\Models\Memberships\FreeMonthGrant;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The grants of free months of a membership as the API gives them (docs/design.md PAY-73): a page of them,
 * the newest first, and one grant as a row of that page gives it, which the answer of a taking back and the
 * check of its `If-Match` give. A page is read in the same statements however many grants it holds: the
 * grants, the months used, the people who gave and took them back with the membership's person, and the keys
 * among them.
 */
final readonly class FreeMonthGrantResources
{
    /**
     * @param  CursorPager  $pager  Pages the grants.
     * @param  FreeMonthCounts  $counts  The months each grant has used.
     * @param  IntegrationKeyService  $keys  The public ids of the keys that gave and took back grants.
     */
    public function __construct(
        private CursorPager $pager,
        private FreeMonthCounts $counts,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * One page of a membership's grants, the newest first.
     *
     * @param  Membership  $membership  The membership.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<FreeMonthGrantResource>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Membership $membership, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = FreeMonthGrant::query()->where('membership_id', $membership->id)->orderByDesc('id');
        /** @var Page<FreeMonthGrant>|Refusal $grants */
        $grants = $this->pager->page($query, $page);
        if ($grants instanceof Refusal) {
            return $grants;
        }

        return $grants->withItems($this->getResources($membership, $grants->items));
    }

    /**
     * One grant, as a row of its membership's list gives it.
     *
     * @param  FreeMonthGrant  $grant  The grant.
     */
    public function one(FreeMonthGrant $grant): FreeMonthGrantResource
    {
        $membership = Membership::query()->whereKey($grant->membership_id)->firstOrFail();

        return $this->getResources($membership, [$grant])[0];
    }

    /**
     * The answers for some grants of one membership, in their order.
     *
     * @param  Membership  $membership  The membership.
     * @param  list<FreeMonthGrant>  $grants  Its grants.
     * @return list<FreeMonthGrantResource>
     */
    private function getResources(Membership $membership, array $grants): array
    {
        $memberKey = $membership->personKey();
        $personKeys = [$memberKey];
        $keyKeys = [];
        foreach ($grants as $grant) {
            $personKeys[] = $grant->granted_by_person_id;
            $personKeys[] = $grant->taken_back_by_person_id;
            $keyKeys[] = $grant->granted_by_integration_key_id;
            $keyKeys[] = $grant->taken_back_by_integration_key_id;
        }
        /** @var array<int, Person> $people */
        $people = Person::query()->whereKey(array_values(array_unique(array_filter($personKeys, static fn (?int $key): bool => $key !== null))))->get()->keyBy('id')->all();
        $keys = array_filter($keyKeys, static fn (?int $key): bool => $key !== null) === [] ? [] : $this->keys->referencesOf($keyKeys);
        $used = $this->counts->usedByGrant($membership, $grants);
        $member = ($people[$memberKey] ?? throw new \LogicException('A membership\'s person is always on file.'))->publicId();

        return array_map(static fn (FreeMonthGrant $grant): FreeMonthGrantResource => FreeMonthGrantResource::of($grant, $membership->publicId(), $used[$grant->id] ?? 0, $people, $keys, $member), $grants);
    }
}
