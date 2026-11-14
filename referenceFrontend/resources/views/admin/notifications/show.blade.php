{{--
    One notification (App\Http\Controllers\Admin\Notifications\ShowNotification): what it is, its long and
    its short version, each with the channels that carry it and a preview, its shared places, and a test
    of each version sent to the person alone.
--}}
@php
    use App\ApiClient\WordingVersion;
    use App\Support\Admin\IntegrationWords;
    use App\Support\Admin\NotificationVersions;
    // Each version the notification has: its wording as saved, the subject only in the long one.
    $versions = [];
    if ($notification->longVersion !== null) {
        $versions[] = ['version' => WordingVersion::Long, 'subject' => $notification->longVersion->subject, 'body' => $notification->longVersion->body, 'channels' => $notification->longVersion->channels];
    }
    if ($notification->shortVersion !== null) {
        $versions[] = ['version' => WordingVersion::Short, 'subject' => null, 'body' => $notification->shortVersion->body, 'channels' => $notification->shortVersion->channels];
    }
    $places = $notification->sharedPlaces;
@endphp
<x-layouts.admin :title="$notification->key">
    <div class="page-header d-print-none">
        <div class="page-pretitle"><a href="{{ route('admin.notifications') }}">Notifications</a></div>
        <h1 class="page-title">{{ $notification->key }}</h1>
    </div>

    <x-admin.feedback :refusal="$refusal" :notice="$notice" />

    <div class="row row-cards">
        <div class="col-12 col-lg-5">
            <section class="card" aria-labelledby="definitionTitle">
                <div class="card-header"><h2 class="card-title" id="definitionTitle">What it is</h2></div>
                <div class="card-body">
                    <dl class="row mb-0" data-testid="definition">
                        <dt class="col-sm-5">Triggered by</dt>
                        <dd class="col-sm-7">{{ $notification->hook === null ? 'Not a hook' : (is_string($notification->hook) ? $notification->hook : $notification->hook->value) }}</dd>
                        <dt class="col-sm-5">Who is told</dt>
                        <dd class="col-sm-7">{{ IntegrationWords::audience($notification->audience) }}</dd>
                        <dt class="col-sm-5">Channels</dt>
                        <dd class="col-sm-7">{{ implode(', ', array_map(IntegrationWords::channel(...), $notification->channels)) }}</dd>
                        <dt class="col-sm-5">When it goes</dt>
                        <dd class="col-sm-7">{{ IntegrationWords::timing($notification->timing) }}</dd>
                        <dt class="col-sm-5">Can be turned off</dt>
                        <dd class="col-sm-7">{{ $notification->canBeTurnedOff ? 'Yes' : 'No' }}</dd>
                    </dl>
                </div>
            </section>

            @if ($mayManage && $versions !== [])
                <section class="card mt-3" aria-labelledby="testTitle">
                    <div class="card-header"><h2 class="card-title" id="testTitle">Send yourself a test</h2></div>
                    <div class="card-body">
                        <p class="text-secondary">It goes to you alone, with the saved wording, by a channel that carries the version, and is marked as a test.</p>
                        <div class="btn-list">
                            @foreach ($versions as $shown)
                                <form method="post" action="{{ route('admin.notifications.test', ['notificationKey' => $notification->key]) }}" data-testid="testForm">
                                    @csrf
                                    <input type="hidden" name="version" value="{{ $shown['version']->value }}">
                                    <input type="hidden" name="idempotencyKey" value="{{ $testKey }}{{ $loop->index }}">
                                    <button type="submit" class="btn btn-outline-secondary">Send a test of the {{ mb_strtolower(NotificationVersions::name($shown['version'])) }}</button>
                                </form>
                            @endforeach
                        </div>
                    </div>
                </section>
            @endif
        </div>

        <div class="col-12 col-lg-7">
            <section class="card" aria-labelledby="wordingTitle">
                <div class="card-header"><h2 class="card-title" id="wordingTitle">Wording</h2></div>
                <div class="card-body">
                    @if ($mayManage)
                        <form method="post" action="{{ route('admin.notifications.change', ['notificationKey' => $notification->key]) }}" data-testid="wordingForm" novalidate>
                            @csrf
                            @foreach ($versions as $shown)
                                @php
                                    $field = NotificationVersions::field($shown['version']);
                                    $hasSubject = $shown['version'] === WordingVersion::Long;
                                    $subjectField = $field.'.subject';
                                    $bodyField = $field.'.body';
                                    $subjectAtFault = $refusal !== null && $refusal->concerns($subjectField);
                                    $bodyAtFault = $refusal !== null && ($refusal->concerns($bodyField) || $refusal->concerns($field));
                                    $bodyMessage = $refusal?->fields[$bodyField] ?? $refusal?->fields[$field] ?? null;
                                @endphp
                                <fieldset class="mb-4" data-testid="version">
                                    <legend class="h4">{{ NotificationVersions::name($shown['version']) }}</legend>
                                    <p class="form-hint" id="carriedBy{{ $loop->index }}">{{ NotificationVersions::carriedBy($shown['channels']) }}</p>
                                    @if ($hasSubject)
                                        <input type="hidden" name="drawn[{{ $field }}][subject]" value="{{ $shown['subject'] ?? '' }}">
                                    @endif
                                    <input type="hidden" name="drawn[{{ $field }}][body]" value="{{ $shown['body'] }}">
                                    @if ($hasSubject)
                                        <div class="mb-2">
                                            <label class="form-label" for="subject{{ $loop->index }}">Subject</label>
                                            <input type="text" @class(['form-control', 'is-invalid' => $subjectAtFault]) id="subject{{ $loop->index }}" name="{{ $field }}[subject]" value="{{ old($subjectField, $shown['subject'] ?? '') }}" @if ($subjectAtFault) aria-invalid="true" aria-describedby="subject{{ $loop->index }}Error" @endif>
                                            @if ($subjectAtFault)
                                                <div class="invalid-feedback" id="subject{{ $loop->index }}Error">{{ $refusal->fields[$subjectField] }}</div>
                                            @endif
                                        </div>
                                    @endif
                                    <div class="mb-2">
                                        <label class="form-label" for="body{{ $loop->index }}">Body</label>
                                        <textarea @class(['form-control', 'is-invalid' => $bodyAtFault]) id="body{{ $loop->index }}" name="{{ $field }}[body]" rows="6" aria-describedby="carriedBy{{ $loop->index }}{{ $bodyAtFault ? ' body'.$loop->index.'Error' : '' }}" @if ($bodyAtFault) aria-invalid="true" @endif>{{ old($bodyField, $shown['body']) }}</textarea>
                                        @if ($bodyAtFault)
                                            <div class="invalid-feedback" id="body{{ $loop->index }}Error">{{ $bodyMessage }}</div>
                                        @endif
                                    </div>
                                    <button type="submit" class="btn btn-outline-primary" formaction="{{ route('admin.notifications.preview', ['notificationKey' => $notification->key]) }}" name="previewVersion" value="{{ $shown['version']->value }}">Preview the {{ mb_strtolower(NotificationVersions::name($shown['version'])) }}</button>
                                </fieldset>
                            @endforeach

                            @if ($showPlaces)
                                <fieldset class="mb-4" data-testid="sharedPlaces">
                                    <legend class="h4">Shared places it is posted to</legend>
                                    <p class="form-hint">Nothing personal can be addressed to a shared place. Leave a row empty to remove it.</p>
                                    <input type="hidden" name="drawn[placeCount]" value="{{ count($places) }}">
                                    @foreach ($places as $drawnRow => $drawnPlace)
                                        <input type="hidden" name="drawn[places][{{ $drawnRow }}][providerId]" value="{{ $drawnPlace->providerId }}">
                                        <input type="hidden" name="drawn[places][{{ $drawnRow }}][place]" value="{{ $drawnPlace->place }}">
                                    @endforeach
                                    @php
                                        // One row for each place saved and each row the form sent back, and one empty row.
                                        $sentRows = old('places');
                                        $rowCount = count($places) + 1;
                                        if (is_array($sentRows) && $sentRows !== []) {
                                            $rowCount = max($rowCount, max(array_map('intval', array_keys($sentRows))) + 1);
                                        }
                                    @endphp
                                    @foreach (range(0, $rowCount - 1) as $row)
                                        @php
                                            $place = $places[$row] ?? null;
                                            $providerField = 'places.'.$row.'.providerId';
                                            $placeField = 'places.'.$row.'.place';
                                            $providerAtFault = $refusal !== null && $refusal->concerns($providerField);
                                            $placeAtFault = $refusal !== null && $refusal->concerns($placeField);
                                            $chosen = old($providerField, $place?->providerId ?? '');
                                        @endphp
                                        <div class="row g-2 mb-2" data-testid="sharedPlace">
                                            <div class="col-12 col-md-6">
                                                <label class="form-label" for="placeProvider{{ $row }}">Message provider</label>
                                                @if ($transports !== null)
                                                    <select @class(['form-select', 'is-invalid' => $providerAtFault]) id="placeProvider{{ $row }}" name="places[{{ $row }}][providerId]" @if ($providerAtFault) aria-invalid="true" aria-describedby="placeProvider{{ $row }}Error" @endif>
                                                        <option value="">None</option>
                                                        @foreach ($transports as $transport)
                                                            <option value="{{ $transport->id }}" @selected($chosen === $transport->id)>{{ $transport->name }}</option>
                                                        @endforeach
                                                        @if ($chosen !== '' && ! in_array($chosen, array_map(static fn (\App\ApiClient\Provider $transport): string => $transport->id, $transports), true))
                                                            <option value="{{ $chosen }}" selected>{{ $chosen }}</option>
                                                        @endif
                                                    </select>
                                                @else
                                                    <input type="text" @class(['form-control', 'is-invalid' => $providerAtFault]) id="placeProvider{{ $row }}" name="places[{{ $row }}][providerId]" value="{{ $chosen }}" autocomplete="off" aria-describedby="placeProvider{{ $row }}Hint{{ $providerAtFault ? ' placeProvider'.$row.'Error' : '' }}" @if ($providerAtFault) aria-invalid="true" @endif>
                                                    <div class="form-hint" id="placeProvider{{ $row }}Hint">The message provider's id, shown on its page.</div>
                                                @endif
                                                @if ($providerAtFault)
                                                    <div class="invalid-feedback" id="placeProvider{{ $row }}Error">{{ $refusal->fields[$providerField] }}</div>
                                                @endif
                                            </div>
                                            <div class="col-12 col-md-6">
                                                <label class="form-label" for="placeName{{ $row }}">Place</label>
                                                <input type="text" @class(['form-control', 'is-invalid' => $placeAtFault]) id="placeName{{ $row }}" name="places[{{ $row }}][place]" value="{{ old($placeField, $place?->place ?? '') }}" autocomplete="off" @if ($placeAtFault) aria-invalid="true" aria-describedby="placeName{{ $row }}Error" @endif>
                                                @if ($placeAtFault)
                                                    <div class="invalid-feedback" id="placeName{{ $row }}Error">{{ $refusal->fields[$placeField] }}</div>
                                                @endif
                                            </div>
                                        </div>
                                    @endforeach
                                </fieldset>
                            @endif

                            <p class="text-secondary">Saving may ask you to prove it is you again.</p>
                            <button type="submit" class="btn btn-primary">Save the wording</button>
                        </form>
                    @else
                        @foreach ($versions as $shown)
                            <h3 class="h4">{{ NotificationVersions::name($shown['version']) }}</h3>
                            <p class="text-secondary">{{ NotificationVersions::carriedBy($shown['channels']) }}</p>
                            @if ($shown['subject'] !== null)
                                <p><strong>{{ $shown['subject'] }}</strong></p>
                            @endif
                            <pre class="mb-3" tabindex="0">{{ $shown['body'] }}</pre>
                        @endforeach
                    @endif
                </div>
            </section>

            @if ($preview !== null)
                <section class="card mt-3" id="preview" aria-labelledby="previewTitle" data-testid="preview">
                    <div class="card-header"><h2 class="card-title" id="previewTitle">Preview of the {{ mb_strtolower($preview['version'] ?? '') }}</h2></div>
                    <div class="card-body">
                        <p class="text-secondary">As it would be sent. Nothing was sent and nothing was saved.</p>
                        @if (($preview['subject'] ?? null) !== null)
                            <p><strong>{{ $preview['subject'] }}</strong></p>
                        @endif
                        <pre class="mb-0" tabindex="0">{{ $preview['body'] ?? '' }}</pre>
                    </div>
                </section>
            @endif
        </div>
    </div>
</x-layouts.admin>
