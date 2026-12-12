<?php

declare(strict_types=1);

namespace App\Support\SecondFactorPages;

use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Enums\SecondFactor\SecondFactorType;
use App\Models\People\Person;
use Illuminate\Contracts\Session\Session;

/**
 * What a step after the first factor offers a person (docs/design.md SEC-2, SEC-59, D117): the ways they
 * can give their second factor now and, where a passkey is one of them, the challenge's options for the
 * browser, and whether the person's passkeys all belong to another address, where a page says so. The
 * challenge itself is kept in the browser's session under the step's name, for its one answer, when the
 * offer is made, so a page drawn from an offer and an operation that answers one make the same challenge
 * in the same place.
 */
final readonly class StepOffer
{
    /**
     * @param  Person  $person  The person proving.
     * @param  list<SecondFactorType>  $ways  The ways offered, none when the person has none to give here.
     * @param  ?array<array-key, mixed>  $passkeyOptions  The passkey challenge's options for the browser; null when no passkey is offered.
     * @param  bool  $elsewhere  Whether the person has a passkey and none of the request's address ({@see SecondFactorChecks::hasPasskeysElsewhere()}).
     */
    public function __construct(
        public Person $person,
        public array $ways,
        public ?array $passkeyOptions,
        public bool $elsewhere,
    ) {}

    /**
     * The offer of a step to a person, its passkey challenge, where it offers a passkey, begun and kept in
     * the browser's session under the step's name in place of any kept there before.
     *
     * @param  SecondFactorChecks  $checks  The ways a person can prove, and a passkey's challenge.
     * @param  Session  $browser  The browser's session, where the challenge is kept.
     * @param  string  $step  The step's name, under which the challenge is kept.
     * @param  Person  $person  The person proving.
     */
    public static function make(SecondFactorChecks $checks, Session $browser, string $step, Person $person): self
    {
        $ways = $checks->listFactors($person);
        $options = null;
        if (in_array(SecondFactorType::PasskeyOrSecurityKey, $ways, true)) {
            $ceremony = $checks->beginPasskeyCheck($person);
            KeptInBrowser::keepCeremony($browser, $step, $ceremony->kept);
            $options = $ceremony->forBrowser;
        }

        return new self($person, $ways, $options, $checks->hasPasskeysElsewhere($person));
    }

    /**
     * The ways offered, by their values.
     *
     * @return list<string>
     */
    public function wayValues(): array
    {
        return array_map(static fn (SecondFactorType $way): string => $way->value, $this->ways);
    }

    /**
     * The passkey challenge's options as the JSON a page hands its script; null when no passkey is offered.
     *
     * @throws \JsonException When the options cannot be written as JSON.
     */
    public function passkeyOptionsJson(): ?string
    {
        return $this->passkeyOptions === null ? null : json_encode($this->passkeyOptions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }
}
