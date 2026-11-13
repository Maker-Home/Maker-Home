<?php

declare(strict_types=1);

namespace App\Http\Requests\Messages;

use App\Enums\Notifications\Channel;
use App\Support\Notifications\Wording;
use Illuminate\Validation\Rule;

/**
 * What a form request of the messages tag reads of a notification's wording (docs/design.md NTF-1): a
 * channel, a subject that may be null and a body.
 */
trait ReadsWording
{
    /**
     * The rules of one wording under a field.
     *
     * @param  string  $field  Where it is: `wording.*`, or `wording`.
     * @param  string  $presence  How each of its fields must be there: `required`, or `required_with:<field>`.
     * @return array<string, list<mixed>>
     */
    private static function wordingRules(string $field, string $presence): array
    {
        return [
            $field.'.channel' => [$presence, Rule::enum(Channel::class)],
            $field.'.subject' => [$presence === 'required' ? 'present' : 'present_with:'.substr($presence, strlen('required_with:')), 'nullable', 'string', 'max:200'],
            $field.'.body' => [$presence, 'string', 'min:1', 'max:20000'],
        ];
    }

    /**
     * A wording as checked.
     *
     * @param  array<array-key, mixed>  $wording  Its fields, checked by the rules.
     */
    private static function wordingOf(array $wording): Wording
    {
        $subject = $wording['subject'] ?? null;

        return new Wording(Channel::from((string) $wording['channel']), is_string($subject) ? $subject : null, (string) $wording['body']);
    }
}
