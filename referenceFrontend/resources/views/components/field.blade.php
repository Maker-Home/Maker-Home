{{--
    The kit's field (docs/codingStandards.md, Pages): a view writes it, never the markup. Its label is
    tied to its input; a hint stands under it; where the API's refusal of its form names it, the error
    stands under it in the server's words, and the input carries aria-invalid and names its hint and its
    error by aria-describedby (WCAG 2.1 SC 3.3.1, 4.1.3).

    `form` is the form's name on its page and `field` the field as the operation names it
    (postalAddress.city); `name` is the input's name, postalAddress[city] unless given; `apiField` the
    operation's field where it is not the one typed (a grace period typed in days and sent in seconds).
    The input's id is the form's name and the field's, unless `id` is given. `faults` is what the last
    form left for the page (App\Support\Admin\FormFaults), read from the session unless given; `error`,
    the words of a refusal of this field, stands in place of what the faults say.

    `type` is a case of App\Enums\FieldType or its value: a line (text, email, number, date,
    datetime-local, time, tel, url, search, password), a textarea of `rows` lines, a select of
    `options` (each value sent by what it says, a list of them under a group's words, or the slot's own
    options where there is none), a checkbox or a switch, sent with `value` where `checked`, or a file;
    `mixed` draws a checkbox or a switch half ticked, for one that stands for several things that disagree,
    which public/assets/parts.js sets as the page loads (data-mh-mixed); it is drawn clear without script,
    so its hint says it is mixed, and a press ticks it;
    `picture`, a case of App\Enums\PictureField, makes a file field a picture field, the kit's one field
    for a picture: public/assets/camera.js, which every page loads, makes a picture chosen in it smaller
    before it is sent where it is larger than the API takes. Under it stands Take a picture, drawn hidden
    and named for the tests by `cameraTestid` (the input's `testid` and Camera, unless given), which the
    same script shows wherever the browser has a camera: on a phone it opens the phone's own camera, and on
    a computer it shows what the webcam sees, with Capture and Cancel; the picture taken is drawn, the
    preview, with Retake, and is put into the field above, so the form sends it as it sends a chosen file
    and shrinks it the same way. `camera` is the camera it opens, `user` (the screen's side) or
    `environment` (the back), the picture's own where not given (PictureField::camera()). With script off,
    where there is no camera or where it is refused, the file field alone stands. A field drawn disabled
    draws no Take a picture.
    `most`, above one, makes a picture field one that takes several pictures, up to that many: a group
    headed by `label`, with its hint and a refusal of the whole under the heading, whose rows the kit's
    list of rows draws (<x-repeater>, "+ Add a picture", Remove beside each), the field giving it one row
    where none was kept. Each row is a picture field (components/field/pictureRow.blade.php) sent as
    `<name>[<place>][picture]` beside `<name>[<place>][row]`, which keeps the rows' count where the form is
    drawn again, since a file is never drawn back. A refusal of one picture is named
    `<field>.<place>.picture`. `required` makes the first row required. The field's `field` is then one
    name, never a dotted path.

    `value` is what the record holds now. A form drawn again after a refusal of it shows what was typed
    in its place, and a checkbox as it was ticked; a password is never drawn back. `required` is marked
    on the label and said to a screen reader. `disabled` draws it and does not send it, as a field
    another system is in charge of; `noPermission` too, for a person who lacks the permission to change
    it, with the kit's one sentence as its hint in place of any hint given, never left out. `hideLabel`
    keeps the label for a screen reader alone, where a row's heading says it. `testid` names the input
    for the tests. Any other attribute (autocomplete, maxlength, min, placeholder) is written on the
    input, a class given is added to its own, and an `aria-describedby` given (words shown only while
    the field is disabled) stands before its hint's and its error's ids. A `prefix` or a `suffix` slot
    stands beside a line's input in one input group: a unit as <span class="input-group-text">minutes</span>,
    or a button.

    `width` is a case of App\Enums\FieldWidth or its value, how wide the control is drawn: as wide as what
    goes in it, short, medium or long, or the form's whole width, the default (docs/codingStandards.md,
    Pages). Its hint and its error wrap under it. Below the kit's small breakpoint every width is the whole.

        <x-field :form="SavePlace::FORM" :faults="$faults" field="name" label="Name" required autocomplete="off" :value="$place?->name" />
--}}
@props(['form' => null, 'field', 'name' => null, 'label', 'type' => \App\Enums\FieldType::Text, 'value' => null, 'options' => null, 'hint' => null, 'required' => false, 'disabled' => false, 'noPermission' => false, 'apiField' => null, 'testid' => null, 'faults' => null, 'error' => null, 'id' => null, 'checked' => false, 'rows' => 3, 'picture' => null, 'camera' => null, 'cameraTestid' => null, 'most' => 1, 'hideLabel' => false, 'width' => \App\Enums\FieldWidth::Full, 'mixed' => false])
@php
    $widthClass = ($width instanceof \App\Enums\FieldWidth ? $width : \App\Enums\FieldWidth::from($width))->className();
    $fieldType = $type instanceof \App\Enums\FieldType ? $type : \App\Enums\FieldType::from($type);
    $faults ??= \App\Support\Admin\FormFaults::fromSession(app(\Illuminate\Contracts\Session\Session::class));
    $name ??= preg_replace('/\.([^.]+)/', '[$1]', $field);
    $inputId = $id ?? ($form !== null ? $form.'-' : '').str_replace(['.', '[', ']'], '-', $field);
    $fault = is_string($error) && $error !== '' ? $error : ($form !== null ? $faults->fieldFor($form, $apiField ?? $field) : null);
    $redrawn = $form !== null && $faults->form === $form;
    $off = $noPermission || $disabled;
    $hintText = $noPermission ? \App\Support\Kit\NoPermission::WORDS : $hint;
    $describedBy = trim(trim((string) $attributes->get('aria-describedby', '')).' '.($hintText !== null ? $inputId.'-hint ' : '').($fault !== null ? $inputId.'-error' : ''));
    if ($fieldType->ticked()) {
        $sent = is_scalar($value) && $value !== '' ? (string) $value : '1';
        $ticked = $redrawn ? (is_scalar(old($field)) && (string) old($field) === $sent) : (bool) $checked;
    } else {
        $entered = $redrawn && $fieldType !== \App\Enums\FieldType::Password ? old($field, $value ?? '') : ($value ?? '');
        $entered = $fieldType === \App\Enums\FieldType::Password ? '' : (is_scalar($entered) ? (string) $entered : '');
    }
    $given = array_values(array_filter(explode(' ', (string) $attributes->get('class', '')), static fn (string $class): bool => $class !== '' && $class !== 'is-invalid'));
    $look = static fn (string $own): string => \Illuminate\Support\Arr::toCssClasses([$own, ...$given, 'is-invalid' => $fault !== null || str_contains(' '.$attributes->get('class', '').' ', ' is-invalid ')]);
    $rest = $attributes->except(['class', 'aria-describedby']);
    $states = ($testid !== null ? ' data-testid="'.e($testid).'"' : '').($required ? ' required' : '').($off ? ' disabled' : '').($mixed && $fieldType->ticked() ? ' data-mh-mixed' : '')
        .($fault !== null ? ' aria-invalid="true"' : '').($describedBy !== '' ? ' aria-describedby="'.e($describedBy).'"' : '');
    $grouped = isset($prefix) || isset($suffix);
    $isPicture = $fieldType === \App\Enums\FieldType::File && $picture instanceof \App\Enums\PictureField;
    $severalPictures = $isPicture && (int) $most > 1;
    $cameraShown = $isPicture && ! $off;
    $cameraTestid ??= $testid !== null ? $testid.'Camera' : null;
    if ($severalPictures) {
        $pictureRows = [];
        $keptRows = $redrawn ? old($field) : null;
        foreach (is_array($keptRows) ? $keptRows : [] as $place => $kept) {
            if (is_int($place) || ctype_digit((string) $place)) {
                $pictureRows[(int) $place] = [];
            }
        }
        // The first row is the field itself, so it stands where none was kept.
        $pictureRows = $pictureRows === [] ? [0 => []] : $pictureRows;
        $pictureWith = [
            'pictureForm' => $form, 'pictureFaults' => $faults, 'pictureField' => $field, 'pictureId' => $inputId, 'picture' => $picture,
            'pictureCamera' => $camera, 'pictureAccept' => $attributes->get('accept') ?? 'image/png,image/jpeg,image/gif,image/webp', 'pictureRequired' => $required,
            'pictureFirst' => (string) array_key_first($pictureRows), 'pictureTestid' => $testid, 'pictureCameraTestid' => $cameraTestid,
            'pictureDescribedBy' => $describedBy, 'pictureOff' => $off,
        ];
    }
@endphp
@if ($severalPictures)
<fieldset @class(['mb-3', $widthClass => $widthClass !== null]) @if ($testid !== null) data-testid="{{ $testid }}" @endif>
    <legend @class(['form-label', 'required' => $required, 'visually-hidden' => $hideLabel])>{{ $label }}</legend>
    @if ($hintText !== null)
        <div class="form-hint mb-2" id="{{ $inputId }}-hint">{{ $hintText }}</div>
    @endif
    @if ($fault !== null)
        <div class="invalid-feedback d-block mb-2" id="{{ $inputId }}-error">{{ $fault }}</div>
    @endif
    <x-repeater :name="$name" thing="a picture" :rows="$pictureRows" :blank="[]" row="components.field.pictureRow" :with="$pictureWith" :most="(int) $most"
                :most-words="'Up to '.(int) $most.' pictures.'" :testid="$testid !== null ? $testid.'Row' : null" :disabled="$off && $hintText !== null ? $inputId.'-hint' : null" />
</fieldset>
@else
<div @class(['mb-3' => ! $fieldType->ticked(), $widthClass => $widthClass !== null])>
    @if ($fieldType->ticked())
        <label @class(['form-check', 'form-switch' => $fieldType === \App\Enums\FieldType::Switch]) for="{{ $inputId }}">
            <input type="checkbox" class="{{ $look('form-check-input') }}" id="{{ $inputId }}" name="{{ $name }}" value="{{ $sent }}" @checked($ticked) {{ $rest }}{!! $states !!}>
            <span @class(['form-check-label', 'required' => $required, 'visually-hidden' => $hideLabel])>{{ $label }}</span>
        </label>
    @else
        <label @class(['form-label', 'required' => $required, 'visually-hidden' => $hideLabel]) for="{{ $inputId }}">{{ $label }}</label>
        @if ($fieldType === \App\Enums\FieldType::Textarea)
            <textarea class="{{ $look('form-control') }}" id="{{ $inputId }}" name="{{ $name }}" rows="{{ (int) $rows }}" {{ $rest }}{!! $states !!}>{{ $entered }}</textarea>
        @elseif ($fieldType === \App\Enums\FieldType::Select)
            <select class="{{ $look('form-select') }}" id="{{ $inputId }}" name="{{ $name }}" {{ $rest }}{!! $states !!}>
                @if ($options === null)
                    {{ $slot }}
                @else
                    @foreach ($options as $optionValue => $optionWords)
                        @if (is_array($optionWords))
                            <optgroup label="{{ $optionValue }}">
                                @foreach ($optionWords as $groupValue => $groupWords)
                                    <option value="{{ $groupValue }}" @selected((string) $groupValue === $entered)>{{ $groupWords }}</option>
                                @endforeach
                            </optgroup>
                        @else
                            <option value="{{ $optionValue }}" @selected((string) $optionValue === $entered)>{{ $optionWords }}</option>
                        @endif
                    @endforeach
                @endif
            </select>
        @elseif ($fieldType === \App\Enums\FieldType::File)
            <input type="file" class="{{ $look('form-control') }}" id="{{ $inputId }}" name="{{ $name }}" {{ $rest }}@if ($picture instanceof \App\Enums\PictureField)@unless ($attributes->has('accept')) accept="image/png,image/jpeg,image/gif,image/webp"@endunless data-mh-picture data-mh-picture-bytes="{{ $picture->mostBytes() }}" data-mh-picture-side="{{ $picture->longestSide() }}"{!! $picture->reencodes() ? ' data-mh-picture-reencode' : '' !!}@endif{!! $states !!}>
        @elseif ($grouped)
            <div class="input-group">
                {{ $prefix ?? '' }}
                <input type="{{ $fieldType->value }}" class="{{ $look('form-control') }}" id="{{ $inputId }}" name="{{ $name }}" value="{{ $entered }}" {{ $rest }}{!! $states !!}>
                {{ $suffix ?? '' }}
            </div>
        @else
            <input type="{{ $fieldType->value }}" class="{{ $look('form-control') }}" id="{{ $inputId }}" name="{{ $name }}" value="{{ $entered }}" {{ $rest }}{!! $states !!}>
        @endif
    @endif
    @if ($hintText !== null)
        <div class="form-hint" id="{{ $inputId }}-hint">{{ $hintText }}</div>
    @endif
    @if ($fault !== null)
        <div @class(['invalid-feedback', 'd-block' => $fieldType->ticked() || $grouped]) id="{{ $inputId }}-error">{{ $fault }}</div>
    @endif
    @if ($cameraShown)
        <div class="mt-2" data-mh-camera="{{ $inputId }}" @if ($cameraTestid !== null) data-testid="{{ $cameraTestid }}" @endif hidden>
            <input type="file" accept="image/*" capture="{{ ($camera ?? $picture->camera()) === 'user' ? 'user' : 'environment' }}" data-mh-camera-shot tabindex="-1" aria-hidden="true" hidden>
            <x-button small type="button" data-mh-camera-start>Take a picture</x-button>
            <div data-mh-camera-live hidden>
                <video class="img-fluid rounded mb-2" data-mh-camera-video aria-label="What your camera sees" muted playsinline></video>
                <div>
                    <x-button variant="primary" small type="button" data-mh-camera-capture>Capture</x-button>
                    <x-button small type="button" data-mh-camera-cancel>Cancel</x-button>
                </div>
            </div>
            <div data-mh-camera-taken hidden>
                <canvas class="img-fluid rounded mb-2" data-mh-camera-picture role="img" aria-label="The picture you took"></canvas>
                <div>
                    <x-button small type="button" data-mh-camera-retake>Retake</x-button>
                </div>
            </div>
            <p class="form-hint mb-0" data-mh-camera-status role="status"></p>
        </div>
    @endif
</div>
@endif
