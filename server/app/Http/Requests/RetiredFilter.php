<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\Contract\Filter;
use App\Support\Contract\QueryBoolean;
use Illuminate\Foundation\Http\FormRequest;

/**
 * The one filter by which every list of a record that retires keeps its retired records apart (docs/design.md
 * ADM-1, API-5): `retired`, a yes or no that is false where it is left out, so a list gives the records not
 * retired unless `retired=true` is asked, which gives the retired ones alone. A list's form request adds
 * {@see rules()} to its own and declares, beside them, `#[Describes(RetiredFilter::WORDS, field: 'retired')]`,
 * `#[InputDefault('retired', false)]` and the {@see Filter} that reads the row's
 * `retiredAt`, so the name, the words and the default are the same on every list; its query reads
 * {@see of()}. A rule test holds every list of such a record to it.
 */
final readonly class RetiredFilter
{
    /** The query field. */
    public const string FIELD = 'retired';

    /** What the field asks, as the contract says it on every list. */
    public const string WORDS = '`true` for only the retired ones. Left out or `false`, only those not retired.';

    /**
     * The field's rule.
     *
     * @return array<string, list<mixed>>
     */
    public static function rules(): array
    {
        return [self::FIELD => ['sometimes', new QueryBoolean]];
    }

    /**
     * Whether a request asks for the retired records alone; false where it leaves the field out.
     *
     * @param  FormRequest  $request  The list's request, validated.
     */
    public static function of(FormRequest $request): bool
    {
        $value = $request->validated(self::FIELD);

        return $value === true || $value === 'true';
    }
}
