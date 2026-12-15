<?php

declare(strict_types=1);

namespace App\Services\TeachingOffers;

use App\Enums\TeachingOffers\TeachingOfferStatus;
use App\Http\Resources\Reference;
use App\Http\Resources\SessionRequests\SessionSummary;
use App\Http\Resources\TeachingOffers\TeachingOffer as TeachingOfferResource;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Models\TeachingOffers\TeachingOffer;
use App\Services\Sessions\SessionRules;
use App\Support\Sessions\SessionRuleSet;

/**
 * The answers of offers to teach (docs/design.md EVT-18): each with its instructor, its program, its class
 * and its status, for a page in a fixed number of statements.
 */
final readonly class TeachingOfferResources
{
    /**
     * @param  SessionRules  $rules  Each session's title.
     */
    public function __construct(
        private SessionRules $rules,
    ) {}

    /**
     * The answers for offers, in the order given.
     *
     * @param  list<TeachingOffer>  $offers  The offers.
     * @return list<TeachingOfferResource>
     *
     * @throws \LogicException When an offer names a program not on record.
     */
    public function of(array $offers): array
    {
        if ($offers === []) {
            return [];
        }
        $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (TeachingOffer $offer): int => $offer->person_id, $offers))))->get()->keyBy('id');
        $programs = Program::query()->whereKey(array_values(array_unique(array_map(static fn (TeachingOffer $offer): int => $offer->program_id, $offers))))->get()->keyBy('id');
        $sessions = array_values(Session::query()->whereKey(array_values(array_unique(array_filter(array_map(static fn (TeachingOffer $offer): ?int => $offer->session_id, $offers)))))->get()->all());
        $titles = array_map(static fn (SessionRuleSet $set): string => $set->title, $this->rules->of($sessions));
        $classes = [];
        foreach ($sessions as $session) {
            $classes[$session->id] = new SessionSummary($session->publicId(), $titles[$session->id], $session->starts_at);
        }

        return array_map(static function (TeachingOffer $offer) use ($people, $programs, $classes): TeachingOfferResource {
            $person = $people->get($offer->person_id);
            $program = $programs->get($offer->program_id);
            if (! $program instanceof Program) {
                throw new \LogicException('An offer to teach names a program on record.');
            }

            return new TeachingOfferResource(
                $offer->publicId(),
                $person instanceof Person ? Reference::of($person) : null,
                Reference::of($program),
                $offer->session_id === null ? null : ($classes[$offer->session_id] ?? null),
                $offer->startList(),
                $offer->note,
                TeachingOfferStatus::of($offer->ended_as),
                $offer->created_at,
                $offer->ended_at,
            );
        }, $offers);
    }
}
