<?php

declare(strict_types=1);

namespace App\Http\Requests\Registrations;

use App\Contracts\People\PersonAges;
use App\Http\Requests\ApiRequest;
use App\Http\Requests\Checkouts\StartCheckoutRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Http\Requests\Purchases\PurchaseSecretRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use App\Support\Contract\NamedInput;
use App\Support\Events\GuestRule;
use App\Support\People\EmergencyContact;
use App\Support\Purchases\PurchaseReplacement;
use App\Support\Registrations\TypedChild;
use Illuminate\Validation\Validator;

/**
 * The input of buying seats at an event (docs/design.md EVT-4, AGE-6, R419, R524). A caller nobody signed
 * in types who they are: a name, an email, and a date of birth and an emergency contact where the event
 * asks them, with each child they register along with themselves. A caller signed in types none of it,
 * since it is on record, and names their children on record by id. Which of these the event asks, and
 * whether the caller may send them, is the operation's to answer.
 */
#[NamedInput('emergencyContact', 'emergencyContactInput')]
#[Describes('The buyer\'s name, as they would have it on record. Sent by a caller nobody signed in, and refused from one signed in.', field: 'name')]
#[Describes('The address the confirmation and every later message go to. Sent by a caller nobody signed in, and refused from one signed in.', field: 'email')]
#[Describes('The buyer\'s day of birth, no later than today: asked where the event says `dateOfBirthAsked`, and where children are registered, since a guardian is an adult. Refused from a caller signed in.', field: 'dateOfBirth', checkedBeyondRules: true)]
#[Describes('Who to call in an emergency: asked where the event says `emergencyContactAsked`, and kept on each person the purchase puts on record. Refused from a caller signed in.', field: 'emergencyContact')]
#[Describes('Whether the buyer takes a seat themselves. A parent who only registers a child sends false.', field: 'attends')]
#[InputDefault('attends', true)]
#[Describes('Children a caller nobody signed in registers along with themselves, each a name and a day of birth under 18 years ago, each taking a seat. Refused from a caller signed in.', field: 'children', checkedBeyondRules: true)]
#[Describes('Children on record a signed-in caller is the guardian of, registered along with them, each taking a seat. Refused from a caller nobody signed in.', field: 'childIds')]
#[Example(['name' => 'Example Person', 'email' => 'person@example.org', 'attends' => true])]
#[Describes('How many guests the buyer brings, 0 to 8, where the event takes them: each takes a seat, and none is named. A buyer who does not attend brings none. Left out for none.', field: 'guestCount')]
#[NamedInput('replacementFor', 'replacementForInput')]
#[Describes('The earlier purchase of seats at this event this one replaces, sent by a caller not signed in who started it: its id and the secret it was made with. It is canceled before this one is opened, so its seats are not counted against the new one, and stays open where this one is refused. Another event\'s purchase is refused, and a wrong secret is answered as a purchase that does not exist. Refused from a caller signed in, whose own earlier purchases there are replaced. Left out, no other purchase is touched.', field: 'replacementFor')]
#[Describes('The earlier purchase\'s id.', field: 'replacementFor.purchaseId')]
#[Describes('The secret the earlier purchase was made with.', field: 'replacementFor.secret')]
final class StartEventPurchaseRequest extends ApiRequest
{
    /** The most children one purchase registers. */
    public const int MOST_CHILDREN = 8;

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
            'emergencyContact' => ['sometimes', 'array', 'min:1'],
            'emergencyContact.name' => ['required_with:emergencyContact', 'string', 'min:1', 'max:200'],
            'emergencyContact.phone' => ['required_with:emergencyContact', 'string', 'min:3', 'max:40'],
            'emergencyContact.relationship' => ['sometimes', 'string', 'max:100'],
            'attends' => ['sometimes', 'boolean:strict'],
            'children' => ['sometimes', 'list', 'max:'.self::MOST_CHILDREN],
            'children.*' => ['array:name,dateOfBirth'],
            'children.*.name' => ['required', 'string', 'min:1', 'max:200'],
            'children.*.dateOfBirth' => ['required', 'string', PlanFields::DAY_FORMAT],
            'childIds' => ['sometimes', 'list', 'max:'.self::MOST_CHILDREN],
            'childIds.*' => ['string', PlanFields::ID_PATTERN, 'distinct'],
            'guestCount' => ['sometimes', 'integer:strict', 'min:0', 'max:'.GuestRule::MOST],
            'replacementFor' => ['sometimes', 'array', 'min:1'],
            'replacementFor.purchaseId' => ['required_with:replacementFor', 'string', StartCheckoutRequest::ID_PATTERN],
            'replacementFor.secret' => ['required_with:replacementFor', 'string', 'max:'.PurchaseSecretRequest::SECRET_MAX_LENGTH],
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

    /**
     * The name typed; null where none was sent.
     */
    public function name(): ?string
    {
        $name = $this->validated('name');

        return is_string($name) ? $name : null;
    }

    /**
     * The email typed; null where none was sent.
     */
    public function email(): ?string
    {
        $email = $this->validated('email');

        return is_string($email) ? $email : null;
    }

    /**
     * The buyer's day of birth; null where none was sent.
     */
    public function dateOfBirth(): ?\DateTimeImmutable
    {
        $day = $this->validated('dateOfBirth');

        return is_string($day) ? self::day($day) : null;
    }

    /**
     * The emergency contact; null where none was sent.
     */
    public function emergencyContact(): ?EmergencyContact
    {
        if (! $this->sent('emergencyContact')) {
            return null;
        }
        $relationship = $this->validated('emergencyContact.relationship');

        return new EmergencyContact((string) $this->validated('emergencyContact.name'), (string) $this->validated('emergencyContact.phone'), is_string($relationship) ? $relationship : null);
    }

    /**
     * Whether the buyer takes a seat themselves.
     */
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
     * The public ids of the children on record, in the order sent.
     *
     * @return list<string>
     */
    public function childIds(): array
    {
        $ids = $this->validated('childIds');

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

    /**
     * How many guests the first person registered brings; 0 where none was sent.
     */
    public function guestCount(): int
    {
        $count = $this->validated('guestCount');

        return is_int($count) ? $count : 0;
    }

    /**
     * The earlier purchase this one replaces, as sent; null where none was.
     */
    public function replacementFor(): ?PurchaseReplacement
    {
        $id = $this->validated('replacementFor.purchaseId');
        $secret = $this->validated('replacementFor.secret');

        return is_string($id) && is_string($secret) ? new PurchaseReplacement($id, $secret) : null;
    }
}
