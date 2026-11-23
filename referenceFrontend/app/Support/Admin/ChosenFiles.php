<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\Services\Admin\Reauthentications;
use Illuminate\Http\Request;

/**
 * The files a form had chosen when a call of its save asked the dialog that confirms it is you
 * ({@see Reauthentications}). The form waits for the dialog from its fields alone, never a file's bytes, and
 * is sent again after it with no file. So each file chosen is noted among the form's fields as it is read
 * ({@see note()}): the note waits with the other fields, and the form sent again after the dialog knows which
 * file it had and has no more. Its save then asks for that file again beside its field, and never says it
 * was saved. A note posted with a form that no dialog sent again is not read.
 */
final readonly class ChosenFiles
{
    /** The form's field that names the files chosen, by their fields. */
    public const string FIELD = 'filesChosen';

    /**
     * Note a file of the form as it is read, and say whether it was lost on the way through the dialog.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $field  The form's field of the file.
     * @param  bool  $chosen  Whether a file was chosen in it on this sending.
     * @return bool Whether a file was chosen in it before the dialog and did not come with the form sent again after it.
     */
    public static function note(Request $request, string $field, bool $chosen): bool
    {
        $noted = $request->request->all()[self::FIELD] ?? null;
        $noted = is_array($noted) ? array_values(array_filter($noted, is_string(...))) : [];
        if ($chosen) {
            if (! in_array($field, $noted, true)) {
                $request->request->set(self::FIELD, [...$noted, $field]);
            }

            return false;
        }

        return in_array($field, $noted, true) && Reauthentications::wasResumed($request);
    }
}
