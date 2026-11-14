{{--
    One queue's settings (App\Http\Controllers\Admin\Queues\ShowQueueSettings, QUE-3, QUE-4, SLK-6): the
    roles that work it and where it posts, with the form that changes them. $queue is readQueue's answer;
    $roles the roles to choose from, a refusal, or null where the person may not list roles; $transports
    the message transports a shared place can be at, the same. A role or a transport the queue names and
    the lists do not is shown by its id and kept. The form also carries the values it was drawn with.
--}}
@use('App\ApiClient\PostingMode')
@use('App\Http\Controllers\Admin\Queues\ChangeQueue')
@use('App\Http\Controllers\Admin\Queues\ShowQueueSettings')
@use('App\Support\Admin\Words')
@use('App\Support\Api\ShownRefusal')
@php
    $key = $queue->key instanceof \BackedEnum ? (string) $queue->key->value : $queue->key;
    $form = ChangeQueue::FORM;
    $typed = $faults->form === $form;
    $roleList = is_array($roles) ? $roles : [];
    $knownRoles = array_map(static fn ($role): string => $role->id, $roleList);
    $otherRoles = array_values(array_diff($queue->roleIds, $knownRoles));
    $ticked = $typed ? array_values(array_filter((array) old('roleIds', []), 'is_string')) : $queue->roleIds;
    $drawnMode = $queue->posting->mode instanceof PostingMode ? $queue->posting->mode->value : $queue->posting->mode;
    $mode = $typed ? (string) old('mode', '') : $drawnMode;
    $transportList = is_array($transports) ? $transports : [];
    $transportNames = [];
    foreach ($transportList as $transport) {
        $transportNames[$transport->id] = $transport->name;
    }
    foreach ($queue->posting->sharedPlaces as $place) {
        $transportNames[$place->providerId] ??= 'Transport '.$place->providerId;
    }
    $rows = [];
    foreach ($queue->posting->sharedPlaces as $place) {
        $rows[] = ['providerId' => $place->providerId, 'place' => $place->place];
    }
    for ($extra = 0; $extra < ShowQueueSettings::NEW_PLACES && count($rows) < ShowQueueSettings::MOST_PLACES; $extra++) {
        $rows[] = ['providerId' => '', 'place' => ''];
    }
    if ($typed) {
        $oldRows = old('places', []);
        foreach ($rows as $index => $row) {
            $oldRow = is_array($oldRows) && is_array($oldRows[$index] ?? null) ? $oldRows[$index] : [];
            $rows[$index] = ['providerId' => is_string($oldRow['providerId'] ?? null) ? $oldRow['providerId'] : '', 'place' => is_string($oldRow['place'] ?? null) ? $oldRow['place'] : ''];
        }
    }
@endphp
<x-layouts.admin :title="Words::of($key).': settings'">
    <div class="page-header d-print-none">
        <div class="page-pretitle"><a href="{{ route('admin.queues.index') }}">Queues</a></div>
        <h1 class="page-title">{{ Words::of($key) }}: settings</h1>
    </div>
    @include('admin.shared.done')
    @if ($queue->roleIds === [])
        <div class="alert alert-warning" role="status" data-testid="givenToNoRole">{{ Words::of($key) }} is given to no role, so nobody is shown its items. Tick a role below to give it one.</div>
    @endif
    <section class="card" aria-labelledby="settingsTitle">
        <div class="card-header">
            <h2 class="card-title" id="settingsTitle">Who works it, and where it posts</h2>
            <div class="card-actions"><a class="btn btn-outline-secondary" href="{{ route('admin.queues.show', ['queueKey' => $key]) }}">The queue's items</a></div>
        </div>
        <div class="card-body">
            @include('admin.shared.formRefusal', ['form' => $form])
            <form method="post" action="{{ route('admin.queues.change', ['queueKey' => $key]) }}" data-testid="queueSettingsForm">
                @csrf
                @foreach ($queue->roleIds as $roleId)
                    <input type="hidden" name="{{ ChangeQueue::DRAWN }}[roleIds][]" value="{{ $roleId }}">
                @endforeach
                <input type="hidden" name="{{ ChangeQueue::DRAWN }}[mode]" value="{{ $drawnMode }}">
                @foreach ($queue->posting->sharedPlaces as $index => $place)
                    <input type="hidden" name="{{ ChangeQueue::DRAWN }}[places][{{ $index }}][providerId]" value="{{ $place->providerId }}">
                    <input type="hidden" name="{{ ChangeQueue::DRAWN }}[places][{{ $index }}][place]" value="{{ $place->place }}">
                @endforeach
                <fieldset class="mb-3">
                    <legend class="form-label">The roles that work it</legend>
                    @if ($roles instanceof ShownRefusal)
                        <x-refusal :refusal="$roles" />
                    @elseif ($roles === null)
                        <p class="text-secondary">Only a person who may see the roles can choose them by name.</p>
                    @endif
                    @foreach ($roleList as $role)
                        <label class="form-check">
                            <input class="form-check-input" type="checkbox" name="roleIds[]" value="{{ $role->id }}" @checked(in_array($role->id, $ticked, true))>
                            <span class="form-check-label">{{ $role->name }}</span>
                        </label>
                    @endforeach
                    @foreach ($otherRoles as $roleId)
                        <label class="form-check">
                            <input class="form-check-input" type="checkbox" name="roleIds[]" value="{{ $roleId }}" @checked(in_array($roleId, $ticked, true))>
                            <span class="form-check-label">The role <code>{{ $roleId }}</code></span>
                        </label>
                    @endforeach
                    @if ($roleList === [] && $otherRoles === [])
                        <p class="mb-0">No role is there to give it to.</p>
                    @endif
                </fieldset>
                <fieldset class="mb-3">
                    <legend class="form-label required">Posting</legend>
                    @if (PostingMode::tryFrom($drawnMode) === null)
                        <p data-testid="unknownMode">It posts as <code>{{ $drawnMode }}</code>, which this screen does not know. Saving sends the posting chosen here.</p>
                    @endif
                    @foreach (PostingMode::cases() as $case)
                        <label class="form-check">
                            <input @class(['form-check-input', 'is-invalid' => $faults->fieldFor($form, 'posting.mode') !== null]) type="radio" name="mode" value="{{ $case->value }}" required @checked($mode === $case->value)>
                            <span class="form-check-label">{{ match ($case) { PostingMode::None => 'Posts nothing', PostingMode::DailySummary => 'Posts a daily summary', PostingMode::EachItem => 'Posts each new item', PostingMode::AlertPlace => 'Posts each new item to the alert place' } }}</span>
                        </label>
                    @endforeach
                    @if ($faults->fieldFor($form, 'posting.mode') !== null)
                        <div class="invalid-feedback d-block">{{ $faults->fieldFor($form, 'posting.mode') }}</div>
                    @endif
                    <div class="form-hint">Nothing personal is posted to a place that is not a private admin channel.</div>
                </fieldset>
                <fieldset class="mb-3">
                    <legend class="form-label">Where it posts</legend>
                    @if ($transports instanceof ShownRefusal)
                        <x-refusal :refusal="$transports" />
                    @elseif ($transports === null)
                        <p class="text-secondary">Only a person who may see the providers can choose a transport by name.</p>
                    @endif
                    @foreach ($rows as $index => $row)
                        @php($placeFault = $faults->fieldFor($form, 'posting.sharedPlaces.'.$index.'.place') ?? $faults->fieldFor($form, 'posting.sharedPlaces.'.$index.'.providerId'))
                        <div class="row g-2 mb-2" data-testid="sharedPlace">
                            <div class="col-12 col-md-5">
                                <label class="form-label" for="place-{{ $index }}-providerId">Transport {{ $index + 1 }}</label>
                                <select @class(['form-select', 'is-invalid' => $placeFault !== null]) id="place-{{ $index }}-providerId" name="places[{{ $index }}][providerId]">
                                    <option value="">None</option>
                                    @foreach ($transportNames as $providerId => $name)
                                        <option value="{{ $providerId }}" @selected($row['providerId'] === $providerId)>{{ $name }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-12 col-md-7">
                                <label class="form-label" for="place-{{ $index }}-place">Place {{ $index + 1 }} there</label>
                                <input type="text" @class(['form-control', 'is-invalid' => $placeFault !== null]) id="place-{{ $index }}-place" name="places[{{ $index }}][place]" value="{{ $row['place'] }}" maxlength="200" autocomplete="off"
                                       @if ($placeFault !== null) aria-invalid="true" aria-describedby="place-{{ $index }}-error" @endif>
                                @if ($placeFault !== null)
                                    <div class="invalid-feedback" id="place-{{ $index }}-error">{{ $placeFault }}</div>
                                @endif
                            </div>
                        </div>
                    @endforeach
                    <div class="form-hint">The transport's own name or id for the place, such as a channel. A row left empty is no place.</div>
                </fieldset>
                <button type="submit" class="btn btn-primary">Save the settings</button>
            </form>
        </div>
    </section>
</x-layouts.admin>
