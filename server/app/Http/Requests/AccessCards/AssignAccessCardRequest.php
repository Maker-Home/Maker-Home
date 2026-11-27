<?php

declare(strict_types=1);

namespace App\Http\Requests\AccessCards;

use App\Http\Requests\ApiRequest;
use App\Services\AccessCards\AccessCards;
use App\Support\AccessCards\AccessCardNumber;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use App\Support\Contract\PresentedCredentialInput;
use Illuminate\Validation\Validator;

/**
 * The input of assigning an access card (docs/design.md ACC-6, ACC-18, LOG-3): the card's number, as a
 * reader at a desk types it, what to list it by, and the person's card it replaces, if any. The number is
 * a scanned credential: never logged, kept as given or repeated back.
 */
#[Describes('The card\'s number, as a card reader at a desk types it: 1 to 64 letters and digits, kept as given, with nothing after the last, or a 26-bit card\'s facility code and card number joined by a dash or a space, kept as the facility code followed by the card number in five digits, so 123-45678 is 12345678. It is matched, here and at every reader, whatever zeros lead it and whatever case its letters have, and in no other way: 0000510001 and 510001 are one card, ab12 and AB12 are one card, and 123-45678 and 12345678 are one card. It is never shown again.', field: 'number', checkedBeyondRules: true)]
#[Describes('What the card is listed by, so it can be told from the person\'s others and unassigned by itself.', field: 'name')]
#[Describes('The id of the person\'s card this one replaces, which is unassigned in the same step; left out where it replaces none.', field: 'replacementFor')]
#[InputDefault('name', AccessCards::DEFAULT_NAME)]
#[PresentedCredentialInput('number')]
#[Example(['number' => '0004213377', 'name' => 'Sample card'])]
final class AssignAccessCardRequest extends ApiRequest
{
    /**
     * The number, the name and the card replaced.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'number' => ['required', 'string', 'regex:/^([0-9A-Za-z]{1,64}|[0-9]{1,3}[- ][0-9]{1,5})$/'],
            'name' => ['sometimes', 'string', 'min:1', 'max:100'],
            'replacementFor' => ['sometimes', 'string', 'min:1', 'max:64'],
        ];
    }

    /**
     * The check the rules cannot state: the pattern's end lets a line ending through, which no number has.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            'number' => function (Validator $validator): void {
                $number = $this->input('number');
                if ($validator->errors()->has('number') || ! is_string($number) || AccessCardNumber::parse($number) !== null) {
                    return;
                }
                $validator->errors()->add('number', 'A card\'s number is 1 to 64 letters and digits, or a facility code and card number such as 123-45678, with nothing after the last.');
            },
        ];
    }

    /**
     * The card's number.
     *
     * @throws \LogicException When it passed the rules and is still not a number, which cannot be.
     */
    public function number(): AccessCardNumber
    {
        return AccessCardNumber::parse((string) $this->validated('number'))
            ?? throw new \LogicException('A number that passed its rule is the shape of a number.');
    }

    /**
     * What the card is listed by.
     */
    public function name(): string
    {
        return (string) $this->validated('name', InputDefault::of(self::class, 'name'));
    }

    /**
     * The id of the card it replaces; null for none.
     */
    public function replacementFor(): ?string
    {
        $replaced = $this->validated('replacementFor');

        return is_string($replaced) ? $replaced : null;
    }
}
