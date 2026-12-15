{{--
    A session's card What it is, as its page and New session draw it (App\Http\Controllers\Admin\Sessions\SessionInput;
    docs/design.md EVT-1; section 3.5 of the shape), in parts, each drawn where `parts` names it:
    - `program`: the session's program. On a session's page ($session) and where New session is for a
      program known as it is drawn ($programFixed, from Schedule a session or Duplicate) it is words, the
      program's name, a link to its page, beside which Set on the program offers Open the program, sent in a hidden field on
      New session. Otherwise it is the field Program, the kit's combobox (<x-combobox>, `value`) over the
      programs (admin.picks.programs), each row with its type and its next session, and New program… its
      last row; $programChosen is what it holds as drawn, New program… where the page was opened for it.
    - `newProgram`: on New session where no program is fixed, the fields of a new program of type Event,
      shown while New program… is chosen (<x-fits>, `programId:new`, kept in step by assets/formFits.js as
      the combobox picks): its type, Event, as words; its name, description (Markdown, in the documents'
      editor) and picture (the kit's one picture field); its categories as a line of pills (<x-pills-field>,
      admin.picks.categories); who can attend and Override Agreements, ask for none
      (admin.sessions.whoCanAttend, $newWhoCanCome as it starts); its pricing levels and seats, the terms
      its sessions start with, and its Store items (admin.sessions.registrationAndPrices). None is sent for a
      program chosen.
    - `private` and `note`: for this session, whether it is a private use of an area, which only admins see,
      offered while it is not published ($privateOffered), and its note, shown beneath the program's
      description for this session alone. On New session with New program… they stand under the legend This
      session.
    $form is the form's name, which its refusal names; $values the value of each field as the page is drawn;
    $now the value a field stands at, as typed after a refusal; $program the program as readProgram answered
    it, or a ShownRefusal, or null; $fromLabel, where not null, says that a field left empty is the session's
    it starts from.
--}}
@use('App\ApiClient\Program')
@use('App\Http\Controllers\Admin\Sessions\CreateSession')
@use('App\Http\Controllers\Admin\Sessions\SessionInput')
@use('App\Support\Admin\Programs\ProgramPickWords')
@use('App\Support\Api\ShownRefusal')
@inject('factsPerson', 'App\Services\Admin\CurrentPerson')
@php
    $draws = static fn (string $part): bool => in_array($part, $parts, true);
    $fault = static fn (string $field): ?string => $faults->fieldFor($form, $field);
    $programName = $program instanceof Program ? $program->name : ($session?->program?->name ?? null);
    $programId = $program instanceof Program ? $program->id : ($session?->program?->id ?? $programFixed ?? null);
    $chosenNow = $now('programId');
    $chosenName = $chosenNow === SessionInput::NEW_PROGRAM ? ProgramPickWords::NEW_PROGRAM : (is_string(old(\App\Support\Search\TypedWords::FIELD)) ? old(\App\Support\Search\TypedWords::FIELD) : '');
@endphp
@if ($draws('program'))
    @if ($session !== null || $programFixed !== null)
        <div class="mb-3" data-testid="programWords">
            @if ($session === null)
                <input type="hidden" name="programId" value="{{ $programFixed }}">
                <input type="hidden" name="fixedProgram" value="{{ $programFixed }}">
            @endif
            <span class="form-label d-block">Program</span>
            @if ($program instanceof ShownRefusal && $programName === null)
                <x-refusal :refusal="$program" />
            @else
                <p class="mb-2"><a href="{{ route('admin.programs.show', ['programId' => $programId]) }}" data-testid="programLink">{{ $programName ?? 'Its program' }}</a></p>
            @endif
        </div>
    @else
        <div class="mb-3">
            <x-combobox :source="route('admin.picks.programs')" value="programId" :chosen="$chosenNow === '' ? null : ['id' => $chosenNow, 'name' => $chosenName]" label="Program" method="post" before="rows" :fewest="1" width="long"
                        hint="Type to search the programs. The last row of the list, New program…, makes one here." operation="listPrograms" :form="$form" field="programId" :faults="$faults" id="{{ $form }}-programId" testid="programChoice"
                        :redraws="\App\Http\Controllers\Admin\Sessions\ShowSession::PROGRAM_FACTS.' '.\App\Http\Controllers\Admin\Sessions\ShowSession::INSTRUCTOR_PICKS" :redraw-at="route('admin.sessions.new')" redraw-key="program" />
        </div>
    @endif
@endif
@if ($draws('newProgram') && $session === null && $programFixed === null)
    <x-fits as="fieldset" class="mb-3" :when="'programId:'.SessionInput::NEW_PROGRAM" :current="$chosenNow" data-testid="newProgramFields">
        <legend class="form-label">New program</legend>
        <p class="form-hint mt-0">Made with this session, which is its first. From then on these are changed on the program's page.</p>
        <input type="hidden" name="{{ CreateSession::PROGRAM_KEY }}" value="{{ $programKey }}">
        <div class="mb-3" data-testid="newProgramType">
            <span class="form-label d-block">Type</span>
            <p class="mb-0">Event</p>
            <div class="form-hint">A class is made from the Programs page.</div>
        </div>
        <x-field :form="$form" :faults="$faults" field="name" label="Name" width="medium" :value="$values['name'] ?? ''" hint="How it is named on the calendar and in every session of it." testid="newProgramName" />
        <x-field :form="$form" :faults="$faults" field="description" label="Description" type="textarea" :value="$values['description'] ?? ''" hint="What a person reads about it before they come." data-mh-document-editor testid="newProgramDescription" />
        <x-field :form="$form" :faults="$faults" :field="\App\Http\Controllers\Admin\Programs\PictureInput::FILE_FIELD" label="Picture" type="file" :picture="\App\Enums\PictureField::ProgramPicture" camera-testid="newProgramPictureCamera" hint="A PNG, JPEG, GIF or WebP picture." testid="newProgramPicture" />
        <x-pills-field :form="$form" :faults="$faults" field="categoryIds" name="categoryIds" label="Categories" :chosen="[]"
                       :search="route('admin.picks.categories')" add-label="+ Add a category" hint="One or more, up to eight."
                       :add-why-off="$factsPerson->mayCall('listCategories') ? null : \App\Support\Kit\NoPermission::WORDS" testid="newProgramCategories" />
        <fieldset class="mb-3" data-testid="newProgramWho">
            <legend class="form-label visually-hidden">Who can attend</legend>
            @include('admin.sessions.whoCanAttend', ['form' => $form, 'faults' => $faults, 'now' => $now, 'fault' => $fault, 'programFacts' => null, 'programFactsId' => null, 'group' => $newWhoCanCome, 'fromLabel' => null])
        </fieldset>
        @include('admin.sessions.registrationAndPrices', ['parts' => ['programPrices', 'programTerms', 'items'], 'form' => $form, 'faults' => $faults, 'now' => $now, 'values' => $values, 'fromLabel' => null, 'currency' => $currency ?? '', 'itemRows' => $itemRows, 'itemsWhyOff' => $itemsWhyOff])
    </x-fits>
@endif
@if ($draws('private') || $draws('note'))
    @php($apart = $session === null && $programFixed === null)
    <fieldset class="mb-0" data-testid="thisSession">
        <legend @class(['form-label', 'visually-hidden' => ! $apart])>This session</legend>
        @if ($privateOffered && $draws('private'))
            <input type="hidden" name="private" value="0">
            <x-field :form="$form" :faults="$faults" field="private" label="Private" type="checkbox" value="1" :checked="$now('private') === '1'"
                     hint="Only admins see it. The public calendar shows a block that says Private event, with its area and its times." testid="private" />
        @endif
        @if ($draws('note'))
            <x-field :form="$form" :faults="$faults" field="note" label="Note" type="textarea" :value="$values['note'] ?? ''" hint="Shown beneath the program's description, for this session alone." testid="note" />
        @endif
    </fieldset>
@endif
