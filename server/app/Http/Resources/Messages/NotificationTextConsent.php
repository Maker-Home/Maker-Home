<?php

declare(strict_types=1);

namespace App\Http\Resources\Messages;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Notifications\NotificationTextConsentPlace;
use App\Models\Notifications\TextConsent;
use App\Models\People\Person;
use App\Services\Notifications\TextConsentRepository;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\PublicId;

/**
 * A person's consent to texts, as the API gives it (MSG-9, POR-9): the wording a person is
 * shown before they agree, with its version, which agreeing names; whether they hold a consent, and if so
 * at which number, with which version of the wording, where and when; and whether they may be texted now,
 * which they may only while the number consented at is still their own number for messages, confirmed.
 */
#[Example(['wording' => 'I agree to get texts about my membership and classes. Reply STOP to stop.', 'wordingVersion' => '3', 'consented' => true, 'phone' => '+18135550142', 'consentedWordingVersion' => '3', 'place' => 'portal', 'givenAt' => '2030-01-15T14:10:00Z', 'mayBeTexted' => true])]
final readonly class NotificationTextConsent implements PersonRecordResource
{
    /**
     * @param  PublicId  $personId  Whose consent it is; not a field.
     * @param  string  $wording  The wording shown before a person agrees, as it stands now.
     * @param  string  $wordingVersion  The version of that wording, which agreeing names.
     * @param  bool  $consented  Whether they hold a consent that is not withdrawn.
     * @param  ?string  $phone  The number consented at, as its digits; null with no consent.
     * @param  ?string  $consentedWordingVersion  The version of the wording they agreed to; null with no consent.
     * @param  ?NotificationTextConsentPlace  $place  Where they agreed; null with no consent.
     * @param  ?\DateTimeInterface  $givenAt  When they agreed; null with no consent.
     * @param  bool  $mayBeTexted  Whether a text may be sent to them now: their consent stands at their own confirmed number.
     */
    public function __construct(
        private PublicId $personId,
        #[Visibility(VisibilityClass::Profile)] #[AlwaysPresent] #[Derived] public string $wording,
        #[Visibility(VisibilityClass::Profile)] #[AlwaysPresent] #[Derived] public string $wordingVersion,
        #[Visibility(VisibilityClass::Profile)] #[AlwaysPresent] public bool $consented,
        #[Visibility(VisibilityClass::Profile)] #[AlwaysPresent] public ?string $phone,
        #[Visibility(VisibilityClass::Profile)] #[AlwaysPresent] public ?string $consentedWordingVersion,
        #[Visibility(VisibilityClass::Profile)] #[AlwaysPresent] public ?NotificationTextConsentPlace $place,
        #[Visibility(VisibilityClass::Profile)] #[AlwaysPresent] public ?\DateTimeInterface $givenAt,
        #[Visibility(VisibilityClass::Profile)] #[AlwaysPresent] #[Derived] public bool $mayBeTexted,
    ) {}

    /**
     * The answer for a person's consent as it stands now, as its read gives it.
     *
     * @param  Person  $person  Whose it is.
     * @param  TextConsentRepository  $consents  The wording in force and the person's consent.
     */
    public static function read(Person $person, TextConsentRepository $consents): self
    {
        return self::of($person->publicId(), $consents->wording(), $consents->wordingVersion(), $consents->standing($person), $consents->findNumber($person) !== null);
    }

    /**
     * The answer for a person's consent.
     *
     * @param  PublicId  $personId  Whose it is.
     * @param  string  $wording  The wording as it stands now.
     * @param  string  $wordingVersion  Its version.
     * @param  ?TextConsent  $consent  Their standing consent; null where they hold none.
     * @param  bool  $mayBeTexted  Whether they may be texted now.
     */
    public static function of(PublicId $personId, string $wording, string $wordingVersion, ?TextConsent $consent, bool $mayBeTexted): self
    {
        return new self($personId, $wording, $wordingVersion, $consent !== null, $consent?->phone, $consent?->wording_version, $consent?->place, $consent?->given_at, $mayBeTexted);
    }

    /**
     * The person whose consent it is.
     */
    #[\Override]
    public function personId(): PublicId
    {
        return $this->personId;
    }
}
