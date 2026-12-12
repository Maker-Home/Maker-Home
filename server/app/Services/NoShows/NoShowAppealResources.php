<?php

declare(strict_types=1);

namespace App\Services\NoShows;

use App\Contracts\NoShows\NoShows;
use App\Enums\NoShows\RegistrationBlockState;
use App\Enums\NoShows\RegistrationBlockStatus;
use App\Http\Resources\NoShows\NoShowAppeal as NoShowAppealResource;
use App\Http\Resources\NoShows\PersonNoShowBlock;
use App\Http\Resources\Reference;
use App\Models\NoShows\NoShowAppeal;
use App\Models\NoShows\RegistrationBlock;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\IntegrationKeys\IntegrationKeyService;

/**
 * The answers of appeals of no-shows (docs/design.md EVT-22): each with its person, its no-show and its
 * class, its status worked out now, and the block its no-show called for, in a fixed number of statements
 * whatever the person's history.
 */
final readonly class NoShowAppealResources
{
    /**
     * @param  NoShows  $noShows  Whether each appealed no-show counts now.
     * @param  RegistrationBlockResources  $blocks  Each registration with its class, as a block gives it.
     * @param  RegistrationBlockTerms  $terms  The moment the blocks' statuses are read at.
     * @param  IntegrationKeyService  $keys  The id of a key that declined one.
     */
    public function __construct(
        private NoShows $noShows,
        private RegistrationBlockResources $blocks,
        private RegistrationBlockTerms $terms,
        private IntegrationKeyService $keys,
    ) {}

    /**
     * The answer for one appeal.
     *
     * @param  NoShowAppeal  $appeal  The appeal.
     */
    public function of(NoShowAppeal $appeal): NoShowAppealResource
    {
        $registration = Registration::query()->whereKey($appeal->event_registration_id)->firstOrFail();
        /** @var array<int, Person> $people */
        $people = Person::query()->whereKey($appeal->declined_by_person_id === null ? [$registration->person_id] : [$registration->person_id, $appeal->declined_by_person_id])->get()->keyBy('id')->all();
        $person = $people[$registration->person_id] ?? throw new \LogicException('An appeal names a registration of a person on file.');
        $counts = false;
        foreach ($this->noShows->getByPerson([$person])[$person->id] as $noShow) {
            $counts = $counts || ($noShow->registration->id === $registration->id && $noShow->counts);
        }
        $block = null;
        foreach (RegistrationBlock::query()->where('event_registration_id', $registration->id)->orderBy('id')->get()->all() as $each) {
            if ($block === null || $block->state === RegistrationBlockState::Withdrawn) {
                $block = $each;
            }
        }
        $endedEarly = $block !== null && $block->end_reason !== null ? $block : null;
        $decider = $appeal->declined_by_person_id === null ? null : ($people[$appeal->declined_by_person_id] ?? null);

        return new NoShowAppealResource(
            $appeal->publicId(),
            Reference::of($person),
            $this->blocks->registrationsOf([$registration])[$registration->id],
            NoShowAppealStatusService::statusOf($appeal, $registration, $counts, $endedEarly),
            $appeal->reason,
            $appeal->created_at,
            $decider === null ? null : Reference::of($decider),
            $this->keys->referenceOf($appeal->declined_by_integration_key_id),
            $appeal->declined_at,
            $appeal->decline_reason,
            $block === null ? null : new PersonNoShowBlock($block->publicId(), RegistrationBlockStatus::of($block->state, $block->ends_at, $this->terms->now())),
            $registration,
        );
    }
}
