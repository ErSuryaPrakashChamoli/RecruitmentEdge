{{-- One address: $name as posted ("address[present]"), $title. --}}
<div class="flex flex-col gap-4" data-address>
    <h3 class="font-semibold">{{ $title }}</h3>
    @include('portal.form.field', ['name' => $name.'[line]', 'label' => 'House number, street and area', 'type' => 'text', 'check' => 'address', 'case' => 'words'])
    @include('portal.form.field', ['name' => $name.'[city]', 'label' => 'City', 'type' => 'text', 'case' => 'person', 'list' => 'city-options'])
    @include('portal.form.field', ['name' => $name.'[state]', 'label' => 'State', 'type' => 'select', 'options' => array_combine($states, $states)])
    @include('portal.form.field', ['name' => $name.'[pin]', 'label' => 'PIN code', 'type' => 'pin', 'check' => 'pin', 'placeholder' => '6 digits'])
</div>
