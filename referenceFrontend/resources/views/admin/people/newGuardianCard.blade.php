{{--
    The Guardian group of a new person's page (admin.people.detailsSection with no person, ADM-2, AGE-8): the
    one field names an existing person as the new person's guardian, sent as guardianPersonId and tied after
    the person is made (App\Http\Controllers\Admin\People\CreatePerson). Its line says it is for a person under
    18 and that the guardian is an existing person, and a new guardian is added first. Find a person
    opens the search of the roll for it in a modal (App\Http\Controllers\Admin\People\FindNewGuardian); with
    script public/assets/newPerson.js puts the person picked there in the field, and with script off the
    person picked leads back to this page with them in it ($guardian, the person the address names, read for
    their name). The group is drawn always, so it stands with script off; with script newPerson.js shows it
    only while the date of birth typed makes the person under CreatePerson::ADULT_AGE, or a guardian is in
    it. Where the caller may not add a guardian ($guardianWhyOff, the kit's sentence) Find a person is drawn
    disabled with it.
--}}
@use('App\Http\Controllers\Admin\People\CreatePerson')
<div data-mh-minor-only data-mh-adult-age="{{ CreatePerson::ADULT_AGE }}" data-testid="guardianGroup">
    <x-card title="Guardian" id="guardianTitle" testid="guardian" :level="3">
        <p class="text-secondary" data-testid="guardianLine">For a person under 18. An existing person; for a new guardian, add them first, then come back.</p>
        <input type="hidden" name="{{ CreatePerson::GUARDIAN_FIELD }}" value="{{ $guardian?->id ?? '' }}" data-mh-guardian-id>
        <p @class(['mb-3', 'text-secondary' => $guardian === null]) data-mh-guardian-name data-mh-guardian-none="No guardian chosen." data-testid="guardianName">{{ $guardian?->name ?? 'No guardian chosen.' }}</p>
        @php($guardianFault = $faults->fieldFor(CreatePerson::FORM, CreatePerson::GUARDIAN_FIELD))
        @if ($guardianFault !== null)
            <div class="invalid-feedback d-block mb-3" data-testid="guardianError">{{ $guardianFault }}</div>
        @endif
        <x-button :href="route('admin.people.create.guardian')" modal data-mh-page icon="search" testid="findGuardian" operation="addGuardian" also="listPeople" :when="$guardianWhyOff === null">Find a person</x-button>
    </x-card>
</div>
