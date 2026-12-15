{{--
    A program's picture on its forms (App\Http\Controllers\Admin\Programs\ProgramPictureInput), after the
    fields: the picture it has, drawn small by <x-picture>, the kit's one picture field
    (<x-field :picture=...>, with Take a picture), and, where it has one, the tick
    Remove the picture. $program is the program as readProgram answered it, or null for a new one; $form the
    form's name, whose refusal of the picture alone is drawn beside the field. The admin's forms and the member's
    side page of a program's description and picture draw this one part.
--}}
@use('App\Http\Controllers\Admin\Programs\PictureInput')
@use('App\Support\Admin\Sessions\SessionWords')
<div class="mb-3" data-testid="programPictureFields">
    <x-picture class="mh-session-picture mh-session-picture--thumb mb-2" :picture="$program?->picture" :alt="$program?->name ?? ''" testid="programPictureNow" />
    <x-field :id="$form.'-picture'" :field="PictureInput::FILE_FIELD" label="Picture" type="file" :picture="\App\Enums\PictureField::ProgramPicture" camera-testid="programPictureCamera" hint="A PNG, JPEG, GIF or WebP picture."
             :error="$faults->fieldFor($form, PictureInput::FILE_FIELD)" />
    <div class="form-hint">Every class of the program shows this picture.</div>
    @if ($program?->picture !== null)
        <div class="mt-3">
            <x-field field="removePicture" :name="PictureInput::REMOVE_FIELD" :id="$form.'-removePicture'" :label="SessionWords::REMOVE_PICTURE" type="checkbox" value="1" :checked="old(PictureInput::REMOVE_FIELD) === '1'" testid="removeProgramPicture" />
        </div>
    @endif
</div>
