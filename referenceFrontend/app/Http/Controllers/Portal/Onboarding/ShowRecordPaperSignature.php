<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

use App\ApiClient\ApiClient;
use App\ApiClient\PersonAgreement;
use App\ApiClient\PersonInclude;
use App\ApiClient\Refusal;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PortalAnswers;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\MinorSignatures;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /portal/onboarding/{personId}/paperSignatures/new`: Record paper signature, step 1 of onboarding
 * (docs/design.md MEM-22, AGR-5, AGR-7, recordPaperSignature), a form's own page that the person's page
 * opens in the modal. The person is read with their agreements, for those they are not current in, each
 * offered at its current version, and for the guardians on record, who may have signed for a child.
 * Signed on is today in the organization's time zone. For a person under 18, as an agreement's answer
 * says it (a parent or guardian's part to sign, or signed) or else their record ({@see MinorSignatures}),
 * the paper has two parts, the member's and a parent or guardian's. The form carries an idempotency key
 * ({@see IdempotencyKeys}), the one it last sent where that sending's outcome is not known, so a press
 * after an unsure answer records no second signature.
 */
final readonly class ShowRecordPaperSignature
{
    /** The page's title. */
    public const string TITLE = 'Record paper signature';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalAnswers  $answers  The page when the person cannot be read.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  OrganizationTime  $organization  The time zone today is in.
     * @param  ClockInterface  $clock  Today.
     * @param  UrlGenerator  $urls  The person's page and the form's address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalAnswers $answers,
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
        $person = $this->api->readPerson($personId, PersonInclude::Agreements->value);
        if ($person instanceof Refusal) {
            return $this->answers->refusedPage($person, 'readPerson', self::TITLE);
        }
        $agreements = array_values(array_filter($person->included?->agreements->items ?? [], static fn (PersonAgreement $agreement): bool => ! $agreement->current));
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $minor = array_filter($person->included?->agreements->items ?? [], MinorSignatures::isMinors(...)) !== [] || MinorSignatures::isUnder18($person, $now, $this->organization->zone());

        return new Response($this->views->make('portal.onboarding.paperSignature', [
            'title' => self::TITLE,
            'person' => $person,
            'agreements' => $agreements,
            'guardians' => $person->guardians ?? [],
            'minor' => $minor,
            'today' => $now->setTimezone($this->organization->zone())->format('Y-m-d'),
            'back' => $this->urls->route('portal.onboarding.person', ['personId' => $personId]),
            'action' => $this->urls->route('portal.onboarding.paperSignatures.store', ['personId' => $personId]),
            'idempotencyKey' => $this->keys->forForm($request, RecordPaperSignature::FORM),
        ])->render());
    }
}
