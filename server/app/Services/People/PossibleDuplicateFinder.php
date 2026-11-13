<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\People\PossibleDuplicates;
use App\Enums\People\ContactPointKind;
use App\Enums\People\DuplicateReason;
use App\Models\People\ContactPoint;
use App\Models\People\Person;
use App\Support\People\PossibleDuplicate;
use Illuminate\Database\Eloquent\Builder;

/**
 * Likely duplicates (docs/design.md MEM-14): a read that answers candidates and decides nothing.
 *
 * Names compare trimmed and ignoring case, and only with a date of birth on both, since a shared name
 * alone is common. Email addresses compare ignoring case, but an address nobody confirmed never matches
 * another person's sign-in address, either way round, so nobody puts themselves among a person's likely
 * duplicates by typing that person's sign-in address as their own. Phone numbers compare by their digits alone,
 * the last ten of a number that has ten or more, so one written with its country code and one without
 * are the same phone; and only from seven digits, so a short extension matches nothing. The same key is
 * worked out in PHP for the person and in SQL for everyone else. Postal addresses compare by the first
 * line ignoring case and the postal code ignoring case and spaces. Only people who stand are
 * candidates.
 */
final readonly class PossibleDuplicateFinder implements PossibleDuplicates
{
    /** The fewest digits a phone number is compared on. */
    private const int PHONE_DIGITS = 7;

    /** The trailing digits a long phone number is compared on: a national number without its country code. */
    private const int PHONE_TRAILING_DIGITS = 10;

    /** A stored phone number's key in SQL, as {@see self::phoneKey()} works it out in PHP. */
    private const string PHONE_KEY_SQL = "CASE WHEN length(regexp_replace(value, '[^0-9]', '', 'g')) >= ".self::PHONE_TRAILING_DIGITS
        ." THEN right(regexp_replace(value, '[^0-9]', '', 'g'), ".self::PHONE_TRAILING_DIGITS.") ELSE regexp_replace(value, '[^0-9]', '', 'g') END";

    /** The most candidates one call answers. */
    private const int MOST = 200;

    /**
     * The people another looks like.
     *
     * @param  Person  $person  The person to compare.
     * @param  int  $limit  The most candidates.
     * @return list<PossibleDuplicate>
     *
     * @throws \InvalidArgumentException When the limit is out of range.
     */
    #[\Override]
    public function of(Person $person, int $limit = 50): array
    {
        if ($limit < 1 || $limit > self::MOST) {
            throw new \InvalidArgumentException('A list of possible duplicates holds 1 to 200.');
        }
        /** @var array<int, list<DuplicateReason>> $reasons */
        $reasons = [];
        $add = static function (iterable $ids, DuplicateReason $reason) use (&$reasons, $person): void {
            foreach ($ids as $id) {
                $id = (int) $id;
                if ($id !== $person->id && ! in_array($reason, $reasons[$id] ?? [], true)) {
                    $reasons[$id][] = $reason;
                }
            }
        };

        if ($person->date_of_birth !== null) {
            $add(Person::query()->whereRaw('lower(btrim(name)) = lower(btrim(?))', [$person->name])
                ->where('date_of_birth', $person->date_of_birth)->pluck('id'), DuplicateReason::NameAndDateOfBirth);
        }
        $points = ContactPoint::query()->where('person_id', $person->id)->get();
        foreach ($points as $point) {
            if ($point->kind === ContactPointKind::Email) {
                $same = ContactPoint::query()->where('kind', ContactPointKind::Email->value)->whereRaw('lower(value) = lower(?)', [$point->value]);
                if ($point->for_sign_in) {
                    $same->where(static fn (Builder $known): Builder => $known->where('for_sign_in', true)->orWhereNotNull('confirmed_at'));
                } elseif ($point->confirmed_at === null) {
                    $same->where('for_sign_in', false);
                }
                $add($same->pluck('person_id'), DuplicateReason::Email);

                continue;
            }
            $key = self::phoneKey($point->value);
            if ($key !== null) {
                $add(ContactPoint::query()->where('kind', ContactPointKind::Phone->value)
                    ->whereRaw(self::PHONE_KEY_SQL.' = ?', [$key])->pluck('person_id'), DuplicateReason::Phone);
            }
        }
        if ($person->postal_line_1 !== null && $person->postal_code !== null) {
            $add(Person::query()->whereRaw('lower(btrim(postal_line_1)) = lower(btrim(?))', [$person->postal_line_1])
                ->whereRaw("upper(replace(postal_code, ' ', '')) = upper(replace(?, ' ', ''))", [$person->postal_code])
                ->pluck('id'), DuplicateReason::PostalAddress);
        }
        if ($reasons === []) {
            return [];
        }

        $candidates = [];
        $people = Person::query()->whereKey(array_keys($reasons))->whereNull('merged_into_person_id')
            ->orderBy('name')->orderBy('id')->limit($limit)->get();
        foreach ($people as $candidate) {
            $candidates[] = new PossibleDuplicate($candidate, $reasons[$candidate->id]);
        }

        return $candidates;
    }

    /**
     * What a phone number is compared on: its digits, the last ten when it has ten or more; null when
     * it has too few to compare.
     *
     * @param  string  $phone  The number as it was written.
     */
    private static function phoneKey(string $phone): ?string
    {
        $digits = (string) preg_replace('/\D/', '', $phone);
        if (strlen($digits) < self::PHONE_DIGITS) {
            return null;
        }

        return strlen($digits) >= self::PHONE_TRAILING_DIGITS ? substr($digits, -self::PHONE_TRAILING_DIGITS) : $digits;
    }
}
