{{--
    One date of an offer to teach a program, in Interested in teaching a program (portal.teaching.applyToTeach,
    drawn by <x-repeater>): a date and a time the person can teach. $place is the row's place, or
    App\Support\Kit\Repeater::PLACE in the template of an empty row; what was typed comes back after a
    refusal or a press of Add or Remove with script off. No row is required by the browser, since the form
    also applies to teach; Send asks the first date of an offer.
--}}
<x-field :form="$form" :faults="$faults" :field="'starts.'.$place" :name="'starts['.$place.']'" label="Date" type="datetime-local" width="medium" />
