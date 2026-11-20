<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * What an import source answers a write of its roll (docs/design.md MIG-42, P3): the source's id for the
 * record of the person it wrote or found, so the core links the person to it without naming the source,
 * and whether anything was changed there.
 */
final readonly class RollWritten
{
    /** The most characters the source's id has. */
    public const int ID_MAX_LENGTH = 200;

    /**
     * @param  string  $sourcePersonId  The source's id for the record of the person.
     * @param  bool  $changed  Whether the record was changed or made; false where it already showed what
     *                         was asked, or was found and adopted.
     *
     * @throws PluginNonsense When the id is empty or longer than {@see ID_MAX_LENGTH}.
     */
    public function __construct(
        public string $sourcePersonId,
        public bool $changed,
    ) {
        if (trim($sourcePersonId) === '' || mb_strlen($sourcePersonId) > self::ID_MAX_LENGTH) {
            throw new PluginNonsense('A record written names the source\'s id for it.');
        }
    }
}
