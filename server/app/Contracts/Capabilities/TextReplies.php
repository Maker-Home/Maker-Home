<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

use App\Support\Refusal;

/**
 * Where a text transport hands the replies of STOP and HELP it hears of (docs/design.md MSG-9, section
 * 14.1). The core implements it and decides what a reply means: a STOP withdraws every consent to texts
 * at the number it came from, before the next message is sent, and a HELP is answered. The transport
 * only reports, and sends back the words the core answers with, as its outside system replies. A
 * transport that carries texts takes it by its constructor.
 */
interface TextReplies
{
    /**
     * Take a reply that said stop. Taking it twice has no further effect.
     *
     * @param  string  $from  The number it came from, in the outside system's own form.
     * @return string|Refusal The words to reply with, which confirm that no more texts are sent; a
     *                        refusal with code `unavailable` when the core cannot take it now.
     */
    public function stop(string $from): string|Refusal;

    /**
     * Take a reply that asked for help.
     *
     * @param  string  $from  The number it came from, in the outside system's own form.
     * @return string|Refusal The words to reply with; a refusal with code `unavailable` when the core
     *                        cannot take it now.
     */
    public function help(string $from): string|Refusal;
}
