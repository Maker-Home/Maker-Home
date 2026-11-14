<?php

declare(strict_types=1);

namespace App\Http\Requests\People;

use App\Contracts\People\PersonAges;
use App\Http\Requests\Memberships\PlanFields;
use Illuminate\Validation\Validator;

/**
 * A date of birth as a form request takes it (docs/design.md AGE-1): `dateOfBirth`, a day in `Y-m-d`
 * that is not after today where the organization is, since an age is counted from it and a day still to
 * come would give a negative one; or null where it is not known.
 */
trait ReadsDateOfBirth
{
    /**
     * The rules of the field, with `present` for a request that always sends it or `sometimes` for one
     * that may leave it out.
     *
     * @param  string  $presence  `present` or `sometimes`.
     * @return list<string>
     */
    protected function dateOfBirthRules(string $presence): array
    {
        return [$presence, 'nullable', 'string', PlanFields::DAY_FORMAT];
    }

    /**
     * The check that the day is not after today in the organization's zone.
     *
     * @param  PersonAges  $ages  Today, as ages count it.
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(PersonAges $ages): array
    {
        return ['dateOfBirth' => function (Validator $validator) use ($ages): void {
            $day = $this->input('dateOfBirth');
            if ($validator->errors()->isEmpty() && is_string($day) && $day > $ages->today()->format('Y-m-d')) {
                $validator->errors()->add('dateOfBirth', 'A date of birth is not after today.');
            }
        }];
    }

    /**
     * The day of birth, as sent; null when sent as null or not sent.
     */
    protected function sentDateOfBirth(): ?\DateTimeImmutable
    {
        $day = $this->validated('dateOfBirth');

        return is_string($day) ? (\DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC')) ?: null) : null;
    }
}
