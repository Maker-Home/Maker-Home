{{--
    One row of a picture field that takes several pictures (<x-field type="file" :picture=... :most=...>),
    drawn by the kit's list of rows (<x-repeater>) at its `place`: the hidden `<name>[<place>][row]`, which
    keeps the rows' count where the form is drawn again, and the row's picture field, with Take a picture,
    sent as `<name>[<place>][picture]`, its label read by a screen reader alone under the group's heading.
    The first row drawn is required where the field is ($pictureRequired, $pictureFirst). The rest is the
    group's, given by <x-field> under names of its own, so none reaches a field of the row.
--}}
<input type="hidden" name="{{ $pictureField }}[{{ $place }}][row]" value="1">
<x-field :form="$pictureForm" :faults="$pictureFaults" :field="$pictureField.'.'.$place.'.picture'" :id="$pictureId.'-'.$place" label="Picture" hide-label type="file"
         :picture="$picture" :camera="$pictureCamera" :accept="$pictureAccept" :required="$pictureRequired && $place === $pictureFirst" :disabled="$pictureOff"
         :testid="$pictureTestid !== null ? $pictureTestid.'Picture' : null" :camera-testid="$pictureCameraTestid" :aria-describedby="$pictureDescribedBy !== '' ? $pictureDescribedBy : null" />
