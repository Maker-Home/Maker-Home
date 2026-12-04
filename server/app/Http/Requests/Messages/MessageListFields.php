<?php

declare(strict_types=1);

namespace App\Http\Requests\Messages;

use App\Enums\Notifications\Channel;
use App\Enums\Notifications\MessageSource;
use App\Enums\Notifications\MessageState;
use App\Http\Requests\DayRangeFields;
use App\Http\Requests\Ledger\LedgerFields;
use App\Services\Lists\DayRanges;
use App\Support\Notifications\MessageFilter;
use Illuminate\Validation\Validator;

/**
 * The fields that say which messages a list of them keeps (docs/design.md MSG-8, ADM-1): sources, channels and
 * states, each one or more with a comma between, and when they were recorded, by two moments or by a preset of
 * days, each optional, as both lists of messages read them ({@see filter()}).
 */
trait MessageListFields
{
    use DayRangeFields;

    /**
     * The rules of the filters.
     *
     * @return array<string, list<mixed>>
     */
    protected function messageRules(): array
    {
        return [
            'source' => self::commaList(MessageSource::cases()),
            'channel' => self::commaList(Channel::cases()),
            'state' => self::commaList(MessageState::cases()),
            'createdFrom' => ['sometimes', 'string', LedgerFields::MOMENT_FORMATS],
            'createdBefore' => ['sometimes', 'string', LedgerFields::MOMENT_FORMATS],
            ...$this->presetRules(),
        ];
    }

    /**
     * The check the rules cannot state: a preset is not sent beside a moment.
     *
     * @return array<string, \Closure(Validator): void> The check, by the field it can fail.
     */
    public function after(): array
    {
        return $this->presetCheck();
    }

    /**
     * The messages asked for, a preset's span resolved now.
     *
     * @param  DayRanges  $ranges  Resolves a preset.
     * @param  list<string>  $words  Words each found in the recipient's name; none for no search.
     */
    public function filter(DayRanges $ranges, array $words = []): MessageFilter
    {
        [$from, $before] = $this->rangeMoments($ranges);

        return new MessageFilter(
            sources: $this->named('source', MessageSource::cases()),
            channels: $this->named('channel', Channel::cases()),
            states: $this->named('state', MessageState::cases()),
            from: $from,
            before: $before,
            words: $words,
        );
    }

    /**
     * The rule of one or more values of an enum, with a comma between.
     *
     * @param  list<\BackedEnum>  $cases  The enum's cases.
     * @return list<string>
     */
    private static function commaList(array $cases): array
    {
        $one = '(?:'.implode('|', array_map(static fn (\BackedEnum $case): string => preg_quote((string) $case->value, '/'), $cases)).')';

        return ['sometimes', 'string', 'max:200', 'regex:/^'.$one.'(?:,'.$one.')*$/'];
    }

    /**
     * The cases of an enum a field names, each once, in the enum's order; none where it was not sent.
     *
     * @template T of \BackedEnum
     *
     * @param  string  $field  The field.
     * @param  list<T>  $cases  The enum's cases.
     * @return list<T>
     */
    private function named(string $field, array $cases): array
    {
        $value = $this->validated($field);
        if (! is_string($value)) {
            return [];
        }
        $named = explode(',', $value);

        return array_values(array_filter($cases, static fn (\BackedEnum $case): bool => in_array((string) $case->value, $named, true)));
    }
}
