<?php

declare(strict_types=1);

namespace App\Http\Requests\SessionPurchases;

use App\Contracts\People\PersonAges;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Checkouts\StartCheckoutRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Http\Requests\Purchases\PurchaseSecretRequest;
use App\Http\Requests\Registrations\WalkInCodeFields;
use App\Support\Api\Caller;
use App\Support\Api\InputIdNames;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use App\Support\Contract\NamedInput;
use App\Support\Contract\NotARecord;
use App\Support\Contract\PartOf;
use App\Support\Purchases\PurchaseReplacement;
use App\Support\Registrations\TypedChild;
use App\Support\Registrations\WalkInCodeSent;
use App\Support\Sessions\GuestRule;
use Illuminate\Validation\Validator;

/**
 * The input of buying seats at a session (EVT-3, EVT-4, AGE-6). A caller nobody signed in types who they
 * are: a name, an email, and a date of birth where the session asks it, with each child they register along
 * with themselves. A caller signed in types none of it, since it is on record, and names the other people on
 * record they register by id. Which of these the session asks, and whether the caller may send them, is the
 * operation's to answer.
 */
#[Describes('The buyer\'s name, as they would have it on record. Sent by a caller nobody signed in, and refused from one signed in.', field: 'name')]
#[Describes('The address the confirmation and every later message go to. Sent by a caller nobody signed in, and refused from one signed in.', field: 'email')]
#[Describes('The buyer\'s day of birth, no later than today: asked where the session says `dateOfBirthAsked`, and where children are registered, since a guardian is an adult. Refused from a caller signed in.', field: 'dateOfBirth', checkedBeyondRules: true)]
#[Describes('Whether the buyer takes a seat themselves. A parent who only registers a child sends false.', field: 'attends')]
#[InputDefault('attends', true)]
#[Describes('Children a caller nobody signed in registers along with themselves, each a name and a day of birth under 18 years ago, each taking a seat. Refused from a caller signed in.', field: 'children', checkedBeyondRules: true)]
#[Describes('Other people on record a signed-in caller may register, the people of their household and the children they are guardian of, registered along with them, each taking a seat at their own price, at most 8, each once. Refused from a caller nobody signed in.', field: 'attendeeIds', checkedBeyondRules: true)]
#[Example(['name' => 'Example Person', 'email' => 'person@example.org', 'attends' => true])]
#[Describes('How many guests the buyer brings, 0 to 8, where the session takes them: each takes a seat, and none is named. A buyer who does not attend brings none. Left out for none.', field: 'guestCount')]
#[NamedInput('replacementFor', 'replacementForInput')]
#[Describes('The earlier purchase of seats at this session this one replaces, sent by a caller not signed in who started it: its id and the secret it was made with. It is canceled before this one is opened, so its seats are not counted against the new one, and stays open where this one is refused. Another session\'s purchase is refused, and a wrong secret is answered as a purchase that does not exist. Refused from a caller signed in, whose own earlier purchases there are replaced. Left out, no other purchase is touched.', field: 'replacementFor')]
#[Describes('The earlier purchase\'s id.', field: 'replacementFor.purchaseId')]
#[Describes('The secret the earlier purchase was made with.', field: 'replacementFor.secret')]
#[NamedInput(WalkInCodeFields::FIELD, WalkInCodeFields::SCHEMA)]
#[Describes(WalkInCodeFields::WORDS, field: WalkInCodeFields::FIELD)]
#[Describes('The code\'s id.', field: 'walkInCode.id')]
#[Describes('The pricing level of each person\'s seat, by its id, in the order they are seated: the buyer\'s first where they attend, then each person of attendeeIds or children in order (EVT-43). The buyer\'s guests take the buyer\'s. Needed where the session offers several levels, and left out where it offers one. A level that is not one the session offers is refused with unknownReference, one sold out with pricingLevelSoldOut, and more ids than people seated, or none for a person where the session offers several, with invalidArgument.', field: 'pricingLevelIds')]
#[Describes('The code\'s secret.', field: 'walkInCode.secret')]
#[PartOf('pricingLevelIds', 'sessionId')]
#[NotARecord('replacementFor.purchaseId', 'The earlier purchase of a caller not signed in, which the operation finds by its id and its secret together, so that a wrong secret and an id of none are answered alike.')]
#[Describes('The child\'s name, as one line.', field: 'children.*.name')]
#[Describes('The day the child was born: a day no later than today.', field: 'children.*.dateOfBirth')]
final class StartSessionPurchaseRequest extends ApiRequest
{
    /** The fields that say who the buyer is, which a caller signed in does not send: they are on record. */
    private const array ON_RECORD = ['name', 'email', 'dateOfBirth', 'children', 'replacementFor'];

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
            'email' => ['sometimes', 'string', 'email', 'max:254'],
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
            'replacementFor' => ['sometimes', 'array', 'min:1'],
            'replacementFor.purchaseId' => ['required_with:replacementFor', 'string', StartCheckoutRequest::ID_PATTERN],
            'replacementFor.secret' => ['required_with:replacementFor', 'string', 'max:'.PurchaseSecretRequest::SECRET_MAX_LENGTH],
            ...WalkInCodeFields::rules(),
        ];
    }

    /**
     * The checks that no day of birth is after today, and that each child is under 18 on it; and that a
     * caller signed in sends nothing of who they are, which is on record, while a caller not signed in names
     * nobody on record. The last two are asked of the input, before any id it names is looked for, so a person
     * named and an id of none are refused alike.
     *
     * @param  PersonAges  $ages  Today, as ages count it.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(PersonAges $ages): array
    {
        return [
            'attendeeIds' => function (Validator $validator): void {
                $signedIn = Caller::of($this)->signedInPersonId() !== null;
                foreach ($signedIn ? self::ON_RECORD : [] as $field) {
                    if ($this->has($field)) {
                        $validator->errors()->add($field, 'This is on record already, so it is not sent when signed in.');
                    }
                }
                if (! $signedIn && $this->has('attendeeIds')) {
                    $validator->errors()->add('attendeeIds', 'Sign in to register people on your family account.');
                }
            },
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

    /** The email typed; null where none was sent. */
    public function email(): ?string
    {
        $email = $this->validated('email');

        return is_string($email) ? $email : null;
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

    /** The earlier purchase this one replaces, as sent; null where none was. */
    public function replacementFor(): ?PurchaseReplacement
    {
        $id = $this->validated('replacementFor.purchaseId');
        $secret = $this->validated('replacementFor.secret');

        return is_string($id) && is_string($secret) ? new PurchaseReplacement($id, $secret) : null;
    }

    /** The walk-in code sent, its id and its secret; null where none was. */
    public function walkInCode(): ?WalkInCodeSent
    {
        /** @var array<string, mixed> $validated */
        $validated = $this->validated();

        return WalkInCodeFields::of($validated);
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
