{{-- One address: $name as posted ("address[present]"), $title. --}}
@use('App\Services\ClientRegion')
<div class="flex flex-col gap-4" data-address>
    <h3 class="font-semibold">{{ $title }}</h3>
    @include('portal.form.field', ['name' => $name.'[line]', 'label' => 'House number, street and area', 'type' => 'lines', 'check' => 'address', 'case' => 'words'])
    @include('portal.form.field', ['name' => $name.'[city]', 'label' => 'City', 'type' => 'text', 'case' => 'person', 'list' => 'city-options'])
    @if ($india)
        @include('portal.form.field', ['name' => $name.'[state]', 'label' => 'State', 'type' => 'select', 'options' => array_combine($states, $states)])
        @include('portal.form.field', ['name' => $name.'[pin]', 'label' => 'PIN code', 'type' => 'pin', 'check' => 'pin', 'placeholder' => '6 digits'])
    @else
        @include('portal.form.field', ['name' => $name.'[state]', 'label' => 'State, province or region', 'type' => 'text', 'case' => 'words', 'check' => 'any', 'required' => false])
        @include('portal.form.field', ['name' => $name.'[pin]', 'label' => 'Postal code', 'type' => 'text', 'check' => 'postal', 'required' => false])
        @include('portal.form.field', ['name' => $name.'[country]', 'label' => 'Country', 'type' => 'select', 'options' => ClientRegion::countries(), 'value' => ClientRegion::country()])
    @endif
</div>
