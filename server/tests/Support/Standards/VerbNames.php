<?php

declare(strict_types=1);

namespace Tests\Support\Standards;

/**
 * The rule of a verb's name (docs/codingStandards.md, API; Google's API design guide, AIP-136): an imperative verb
 * in lowerCamelCase, with its noun where the verb alone would not say what. It holds none of the prepositions as a
 * word of its own, and it does not begin with one of the guide's words for a standard method, nor with `batch`: a
 * change of several records is one call for each. Three keep a preposition, each by name with its reason.
 */
final class VerbNames
{
    /** The words a verb never holds as a word of its own. */
    public const array PREPOSITIONS = ['with', 'for', 'by', 'from', 'of', 'to', 'at'];

    /** The guide's words for a standard method, which a verb never begins with. */
    public const array STANDARD_METHODS = ['get', 'list', 'create', 'update', 'delete'];

    /** The word a verb never begins with, since a change of several records is one call for each. */
    public const string BATCH = 'batch';

    /** The verbs that keep a preposition, each with its reason. */
    public const array KEEP_A_PREPOSITION = [
        'takeOutOfService' => 'The organization\'s own words for the state hold one (ACC-12).',
        'returnToService' => 'The organization\'s own words for the state hold one (ACC-12).',
        'mergeWithSignIn' => 'merge is taken: merging two people where either has a sign-in is a second operation with a second permission.',
    ];

    /**
     * What is wrong with a verb's name; nothing where it keeps the rule.
     *
     * @param  string  $verb  The verb.
     * @return list<string>
     */
    public static function problems(string $verb): array
    {
        if (preg_match('/^[a-z][A-Za-z0-9]*$/', $verb) !== 1) {
            return ["the verb {$verb} is not in lowerCamelCase"];
        }
        $words = array_map(strtolower(...), preg_split('/(?=[A-Z])/', $verb) ?: []);
        $problems = [];
        if (in_array($words[0], self::STANDARD_METHODS, true)) {
            $problems[] = "the verb {$verb} begins with {$words[0]}, a standard method's word";
        }
        if ($words[0] === self::BATCH) {
            $problems[] = "the verb {$verb} begins with batch, and a change of several records is one call for each";
        }
        $held = array_values(array_intersect($words, self::PREPOSITIONS));
        if ($held !== [] && ! isset(self::KEEP_A_PREPOSITION[$verb])) {
            $problems[] = "the verb {$verb} holds the preposition ".implode(', ', $held);
        }

        return $problems;
    }
}
