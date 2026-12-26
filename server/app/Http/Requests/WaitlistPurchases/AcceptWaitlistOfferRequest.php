<?php

declare(strict_types=1);

namespace App\Http\Requests\WaitlistPurchases;

use App\Contracts\People\PersonAges;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Support\Api\InputIdNames;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use App\Support\Contract\PartOf;
use App\Support\Registrations\TypedChild;
use App\Support\Sessions\GuestRule;
use Illuminate\Validation\Validator;

/**
 * The input of taking a seat offered to a place on a session's waitlist (EVT-31, EVT-4), as buying seats
 * takes it: for a place of a person, whether they attend and the other people on record they register; for
 * a place made without signing in, a name, and a date of birth where the session asks it, with each child
 * registered along. The address is the place's own, so no email is sent. Which of these the session asks,
 * and whether the caller may send them, is the operation's to answer.
 */
#[Describes('The buyer\'s name, as they would have it on record. Sent for a place made without signing in, and refused for a person\'s.', field: 'name')]
#[Describes('The buyer\'s day of birth, no later than today: asked where the session says `dateOfBirthAsked`, and where children are registered, since a guardian is an adult. Refused for a person\'s place.', field: 'dateOfBirth', checkedBeyondRules: true)]
#[Describes('Whether the buyer takes a seat themselves. A parent who only registers a child sends false.', field: 'attends')]
#[InputDefault('attends', true)]
#[Describes('Children a place made without signing in registers along with themselves, each a name and a day of birth under 18 years ago, each taking a seat. Refused for a person\'s place.', field: 'children', checkedBeyondRules: true)]
#[Describes('Other people on record the caller may register by their own sign-in, the people of their household and the children they are guardian of, registered along with the place\'s person, each taking a seat at their own price, at most 8, each once. Refused for a place made without signing in.', field: 'attendeeIds')]
#[Example(['name' => 'Example Person', 'attends' => true])]
#[Describes('The pricing level of each person\'s seat, by its id, in the order they are seated: the buyer\'s first where they attend, then each person of attendeeIds or children in order (EVT-43). The buyer\'s guests take the buyer\'s. Needed where the session offers several levels, and left out where it offers one. A level that is not one the session offers is refused with unknownReference, one sold out with pricingLevelSoldOut, and more ids than people seated, or none for a person where the session offers several, with invalidArgument.', field: 'pricingLevelIds')]
#[Describes('How many guests the buyer brings, 0 to 8, where the session takes them: each takes a seat, and none is named. A buyer who does not attend brings none. Left out for none.', field: 'guestCount')]
#[PartOf('pricingLevelIds', 'sessionWaitlistEntryId')]
#[Describes('The child\'s name, as one line.', field: 'children.*.name')]
#[Describes('The day the child was born: a day no later than today.', field: 'children.*.dateOfBirth')]
final class AcceptWaitlistOfferRequest extends ApiRequest
{
    /** The most other people on record, or children typed, one purchase registers along with the buyer. */
    public const int MOST_ATTENDEES = 8;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'min:1', 'max:200'],
            'dateOfBirth' => ['sometimes', 'string', PlanFields::DAY_FORMAT],
            'attends' => ['sometimes', 'boolean:strict'],
            'children' => ['sometimes', 'list', 'max:'.self::MOST_ATTENDEES],
            'children.*' => ['array:name,dateOfBirth'],
            'children.*.name' => ['required', 'string', 'min:1', 'max:200'],
            'children.*.dateOfBirth' => ['required', 'string', PlanFields::DAY_FORMAT],
            'attendeeIds' => ['sometimes', 'list', 'max:'.self::MOST_ATTENDEES],
            'attendeeIds.*' => ['string', PlanFields::ID_PATTERN, 'distinct'],
            'guestCount' => ['sometimes', 'integer:strict', 'min:0', 'max:'.GuestRule::MOST],
            'pricingLevelIds' => ['sometimes', 'list', 'max:'.GuestRule::MOST_SEATS_A_CALL],
            'pricingLevelIds.*' => ['string', 'regex:'.InputIdNames::ID_PATTERN],
        ];
    }

    /**
     * The checks that no day of birth is after today, and that each child is under 18 on it.
     *
     * @param  PersonAges  $ages  Today, as ages count it.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(PersonAges $ages): array
    {
        return [
            'dateOfBirth' => function (Validator $validator) use ($ages): void {
                $day = $this->input('dateOfBirth');
                if ($validator->errors()->isEmpty() && is_string($day) && $day > $ages->today()->format('Y-m-d')) {
                    $validator->errors()->add('dateOfBirth', 'A date of birth is not after today.');
                }
            },
            'children' => function (Validator $validator) use ($ages): void {
                $children = $this->input('children');
                if (! $validator->errors()->isEmpty() || ! is_array($children)) {
                    return;
                }
                $today = $ages->today()->format('Y-m-d');
                $adultFrom = $ages->today()->modify('-18 years')->format('Y-m-d');
                foreach (array_values($children) as $place => $child) {
                    $day = is_array($child) ? ($child['dateOfBirth'] ?? null) : null;
                    if (is_string($day) && ($day > $today || $day <= $adultFrom)) {
                        $validator->errors()->add("children.{$place}.dateOfBirth", 'A child is under 18, and born no later than today.');
                    }
                }
            },
        ];
    }

    /** The name typed; null where none was sent. */
    public function name(): ?string
    {
        $name = $this->validated('name');

        return is_string($name) ? $name : null;
    }

    /** The buyer's day of birth; null where none was sent. */
    public function dateOfBirth(): ?\DateTimeImmutable
    {
        $day = $this->validated('dateOfBirth');

        return is_string($day) ? self::day($day) : null;
    }

    /** Whether the buyer takes a seat themselves. */
    public function attends(): bool
    {
        return $this->validated('attends', InputDefault::of(self::class, 'attends')) === true;
    }

    /**
     * The children typed, in the order sent.
     *
     * @return list<TypedChild>
     */
    public function children(): array
    {
        $children = $this->validated('children');
        $typed = [];
        foreach (is_array($children) ? array_values($children) : [] as $child) {
            $sent = is_array($child) ? ($child['dateOfBirth'] ?? null) : null;
            $day = is_string($sent) ? self::day($sent) : null;
            if ($day !== null && is_string($child['name'] ?? null)) {
                $typed[] = new TypedChild($child['name'], $day);
            }
        }

        return $typed;
    }

    /**
     * The public ids of the other people on record, in the order sent.
     *
     * @return list<string>
     */
    public function attendeeIds(): array
    {
        $ids = $this->validated('attendeeIds');

        return is_array($ids) ? array_values(array_map(static fn (mixed $id): string => is_string($id) ? $id : '', $ids)) : [];
    }

    /**
     * Whether a field was sent at all.
     *
     * @param  string  $field  The field.
     */
    public function sent(string $field): bool
    {
        return array_key_exists($field, $this->validated());
    }

    /**
     * A day as sent, in `Y-m-d`; null for none.
     *
     * @param  string  $day  The day sent.
     */
    private static function day(string $day): ?\DateTimeImmutable
    {
        return \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC')) ?: null;
    }

    /** How many guests the first person registered brings; 0 where none was sent. */
    public function guestCount(): int
    {
        $count = $this->validated('guestCount');

        return is_int($count) ? $count : 0;
    }

    /**
     * The pricing level of each person's seat, in the order they are seated, as sent; none where none was sent.
     *
     * @return list<string>
     */
    public function pricingLevelIds(): array
    {
        $ids = $this->validated('pricingLevelIds');

        return is_array($ids) ? array_values(array_filter($ids, 'is_string')) : [];
    }
}
