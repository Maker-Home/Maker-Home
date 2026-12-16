<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

use App\ApiClient\ApiPool;
use App\ApiClient\PersonInclude;
use App\ApiClient\Refusal;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\MinorSignatures;
use App\Support\Portal\OnboardingAgreements;
use App\Support\Portal\OnboardingFrom;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /portal/onboarding/{personId}/paper-signatures/new`: Record paper signature, step 1 of onboarding
 * (docs/design.md MEM-22, AGR-5, AGR-7, recordPaperSignature), a form's own page that the person's page
 * opens in the modal. The person is read with their agreements, for the one the step's address names
 * ({@see OnboardingAgreements}), while they are not current in it, offered at its current version, and for the guardians on record, who may have signed for a child.
 * Signed on is today in the organization's time zone. Where the person's agreements take a parent or
 * guardian's part (`signers`, {@see MinorSignatures::takesGuardian()}), the paper has two parts, the
 * member's and a parent or guardian's; otherwise the one name. A paper the server refuses is drawn at
 * the form in its words. The form carries an idempotency key
 * ({@see IdempotencyKeys}), the one it last sent where that sending's outcome is not known, so a press
 * after an unsure answer records no second signature.
 */
final readonly class ShowRecordPaperSignature
{
    /** The page's title. */
    public const string TITLE = 'Record paper signature';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalResponses  $responses  The page when the person cannot be read.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  OrganizationTime  $organization  The time zone today is in.
     * @param  ClockInterface  $clock  Today.
     * @param  UrlGenerator  $urls  The person's page and the form's address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private PortalResponses $responses,
        private IdempotencyKeys $keys,
        private OrganizationTime $organization,
        private ClockInterface $clock,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $this->access->token();
        $person = $this->pool->readPerson($personId, PersonInclude::Agreements->value)->answer();
        if ($person instanceof Refusal) {
            return $this->responses->refusedPage($person, 'readPerson', self::TITLE);
        }
        $agreements = OnboardingAgreements::named($person->included?->agreements->items ?? [], $request);
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());

        return new Response($this->views->make('portal.onboarding.paperSignature', [
            'title' => self::TITLE,
            'person' => $person,
            'agreements' => $agreements,
            'guardians' => $person->guardians ?? [],
            'minor' => MinorSignatures::takesGuardian($agreements),
            'today' => $now->setTimezone($this->organization->zone())->format('Y-m-d'),
            'back' => $this->urls->route('portal.onboarding.person', ['personId' => $personId, ...OnboardingFrom::query($request)]),
            'action' => $this->urls->route('portal.onboarding.paperSignatures.store', ['personId' => $personId, ...OnboardingFrom::query($request)]),
            'idempotencyKey' => $this->keys->forForm($request, RecordPaperSignature::FORM),
        ])->render());
    }
}
