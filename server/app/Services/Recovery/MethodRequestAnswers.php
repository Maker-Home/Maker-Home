<?php

declare(strict_types=1);

namespace App\Services\Recovery;

use App\Enums\SignIn\SinglePurposeLinkType;
use App\Http\Resources\Recovery\RecoveryMethodRequest;
use App\Models\People\Person;
use App\Models\Recovery\MethodRequest;
use App\Services\SignIn\SinglePurposeLinkService;
use Carbon\CarbonImmutable;

/**
 * The answers of requests to save a payment method (docs/design.md PAY-49): each with where it stands and
 * what became of its links, when one was last opened and when the newest runs out, read for a whole page
 * at once, so a page costs a fixed number of statements.
 */
final readonly class MethodRequestAnswers
{
    /**
     * @param  SinglePurposeLinkService  $links  When the requests' links were opened, and when they run out.
     */
    public function __construct(private SinglePurposeLinkService $links) {}

    /**
     * The answers of some requests.
     *
     * @param  list<array{0: MethodRequest, 1: Person, 2: ?CarbonImmutable}>  $requests  Each request, its person, and when they saved a method after it.
     * @return list<RecoveryMethodRequest>
     */
    public function of(array $requests): array
    {
        $ids = array_map(static fn (array $one): string => $one[0]->public_id, $requests);
        $opened = $this->links->lastExchangedAtOf(SinglePurposeLinkType::SaveMethod, $ids);
        $expires = $this->links->newestExpiresAtOf(SinglePurposeLinkType::SaveMethod, $ids);

        return array_map(static fn (array $one): RecoveryMethodRequest => RecoveryMethodRequest::of($one[0], $one[1], $one[2], $opened[$one[0]->public_id] ?? null, $expires[$one[0]->public_id] ?? null), $requests);
    }
}
