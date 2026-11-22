<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * A shared place a message transport can keep the members of (docs/design.md SLK-4, D288): a channel, by
 * its id, its name and whether it is private, as the outside system last gave them. A place a post may go
 * to also carries the most characters its persistent part holds, where the transport keeps an
 * announcement there ({@see PersistentPlaceKeeper}, MSG-12).
 */
final readonly class MessagePlace
{
    /** What an id at the outside system looks like, a place's or an account's: printable, with no space. */
    public const string ID = '/^[\x21-\x7E]{1,255}$/';

    /** The most characters of a name. */
    public const int NAME_MOST = 255;

    /**
     * @param  string  $place  Its id, as a message to it names it.
     * @param  string  $name  Its name.
     * @param  bool  $private  Whether only its members see it.
     * @param  ?int  $persistentMost  The most characters the place's persistent part holds in all; null where it has none.
     *
     * @throws PluginNonsense When the id is not one, the name is empty, too long or holds a control
     *                        character, or the most is not a whole number of 1 or more.
     */
    public function __construct(
        public string $place,
        public string $name,
        public bool $private,
        public ?int $persistentMost = null,
    ) {
        if (preg_match(self::ID, $place) !== 1) {
            throw new PluginNonsense('A place\'s id is 1 to 255 printable characters with no space.');
        }
        if (trim($name) === '' || mb_strlen($name) > self::NAME_MOST || preg_match('/\p{Cc}/u', $name) !== 0) {
            throw new PluginNonsense('A place\'s name is 1 to '.self::NAME_MOST.' characters of text.');
        }
        if ($persistentMost !== null && $persistentMost < 1) {
            throw new PluginNonsense('The most characters a place\'s persistent part holds is 1 or more.');
        }
    }

    /**
     * Whether a value a plugin answered is a list of ids, an account's or a place's.
     *
     * @param  array<array-key, mixed>  $values  The value.
     */
    public static function isIdList(array $values): bool
    {
        if (! array_is_list($values)) {
            return false;
        }
        foreach ($values as $value) {
            if (! is_string($value) || preg_match(self::ID, $value) !== 1) {
                return false;
            }
        }

        return true;
    }

    /**
     * Whether a cursor of a page is one: 1 to 1,000 printable characters with no space.
     *
     * @param  ?string  $cursor  The cursor; null on the last page.
     */
    public static function isCursor(?string $cursor): bool
    {
        return $cursor === null || preg_match('/^[\x21-\x7E]{1,1000}$/', $cursor) === 1;
    }
}
