<?php

declare(strict_types=1);

namespace App\Http\Controllers\Kit;

use Illuminate\Http\Response;

/**
 * `GET /components/in-place/mark.js`: the script the kit's part with what would run a script names.
 *
 * Were it ever run, it would say so on the page, in the line that says nothing in the part ran; the script that
 * takes parts in (public/assets/parts.js) removes it from the part, so that line never changes. It is a plain file
 * of the frontend's own origin, which the content policy allows, so only the script that takes parts in stands
 * between it and running. It is served where the component page is, and nowhere else (routes/web/kit.php).
 */
final readonly class ShowInPlaceMark
{
    /** What the script does were it run: it says so in the page's line for it. */
    private const string SCRIPT = "'use strict';\ndocument.querySelectorAll('[data-testid=\"inPlaceRan\"]').forEach((line) => { line.textContent = 'A script in the part ran.'; });\n";

    /**
     * The script.
     */
    public function __invoke(): Response
    {
        return new Response(self::SCRIPT, 200, ['Content-Type' => 'text/javascript; charset=utf-8']);
    }
}
