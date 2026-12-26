<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Enums\Access\AccessCredentialType;
use App\Http\Resources\Reference;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\PublicId;

/**
 * A registration checked in at its session, as the roster gives it (EVT-9, AGR-6): who, how many guests
 * they bring and how many of those came, when they arrived and when they were checked in, whether they have
 * still to sign anything the session asks, with who still signs each, whether they came late or left early,
 * and the type of code scanned to check them in, where one was (POR-12). A person who waits to sign has
 * arrived and is not checked in until they are current in everything the session asks.
 */
#[Example(['id' => 'Bs5kD8tL', 'registrationId' => 'Wd8fJ5kE', 'guestCount' => 1, 'guestsPresent' => 1, 'arrivedAt' => '2030-05-11T17:58:00Z', 'checkedInAt' => '2030-05-11T17:58:00Z', 'late' => false, 'leftEarly' => false, 'credentialType' => 'badge'])]
final readonly class CheckIn
{
    /**
     * @param  PublicId  $id  The check-in's id.
     * @param  PublicId  $registrationId  The registration.
     * @param  Reference  $person  Who is registered.
     * @param  int  $guestCount  How many guests the registration brings.
     * @param  int  $guestsPresent  How many of those guests came, whom this check-in covers: 0 to `guestCount`, and 0 while it waits to sign.
     * @param  \DateTimeInterface  $arrivedAt  When they were marked as arrived.
     * @param  ?\DateTimeInterface  $checkedInAt  When they were checked in; null while it waits to sign.
     * @param  list<CheckInToSign>  $toSign  Each document the session asks to be signed that they are not current in now, with who still signs it, in order: where the session asks what its place requires, the agreements its area and each area above list, nearest first (held elsewhere, what the areas at the top list; online, none); then each its program asks; empty where nothing is left. A check-in waits until it is empty.
     * @param  bool  $late  Whether they came late.
     * @param  bool  $leftEarly  Whether they left before the session ended.
     * @param  ?AccessCredentialType  $credentialType  The type of code scanned to check them in; null where they were checked in by a tap on their name.
     */
    public function __construct(
        public PublicId $id,
        public PublicId $registrationId,
        #[References('person')] public Reference $person,
        public int $guestCount,
        public int $guestsPresent,
        public \DateTimeInterface $arrivedAt,
        public ?\DateTimeInterface $checkedInAt,
        #[Derived] public array $toSign,
        public bool $late,
        public bool $leftEarly,
        public ?AccessCredentialType $credentialType,
    ) {}
}
