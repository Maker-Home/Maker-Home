{{--
    The Age rules card of a tool's page or an area's (AGE-4, PRM-13), drawn by admin.places.show with one
    line: $place as read, whose age lines are a line for every band, each with the line in force there and
    the area above that sets it, as the API answered them. One row for each band, named as a course's rows
    name it, with its line in force in words; where an area above sets it, the row names that area, with a
    link to its page where the person may see areas. Where the API answered every line in force as alone,
    the card says so above the rows. It has no press of its own: the age rules are a group of the place's
    one Edit (admin.places.form). The card is inside the place's page's body (placeAgeRules), which Edit's
    save redraws in place. It is drawn empty where the read left the lines out.
--}}
@inject('access', 'App\Services\Admin\CurrentPerson')
@use('App\ApiClient\PermissionKey')
@use('App\Http\Controllers\Admin\Courses\CourseWords')
@use('App\Support\Admin\PlaceAgeWords')
@if ($place->ageLines !== null)
    @php
        $areaLinks = $access->holds(PermissionKey::AccessAreaView);
    @endphp
    <section id="placeAgeRules" data-mh-part class="card" aria-labelledby="placeAgeRulesTitle" data-testid="placeAgeRules">
        <div class="card-header">
            <h2 class="card-title" id="placeAgeRulesTitle">Age rules</h2>
        </div>
        @if (PlaceAgeWords::everyAgeAlone($place->ageLines))
            <div class="card-body pb-0" data-testid="everyAgeAlone">Every age is let in by themselves.</div>
        @endif
        <div class="card-body">
            <dl class="row mb-0">
                @foreach ($place->ageLines as $band)
                    <dt class="col-5">{{ CourseWords::band($band->fromAge, $band->untilAge) }}</dt>
                    <dd class="col-7" data-testid="ageRule">
                        {{ PlaceAgeWords::inForce($band->lineInForce) }}
                        @if ($band->lineInForceFrom !== null)
                            <div class="form-hint" data-testid="ageRuleFrom">Set by
                                @if ($areaLinks)
                                    <a href="{{ route('admin.areas.show', ['placeId' => $band->lineInForceFrom->id]) }}">{{ $band->lineInForceFrom->name }}</a>,
                                @else
                                    {{ $band->lineInForceFrom->name }},
                                @endif
                                which holds here.</div>
                        @endif
                    </dd>
                @endforeach
            </dl>
        </div>
    </section>
@else
    <div id="placeAgeRules" data-mh-part></div>
@endif
