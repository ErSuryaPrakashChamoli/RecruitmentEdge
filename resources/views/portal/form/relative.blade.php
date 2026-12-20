{{-- A relative's name and occupation: $name as posted ("family[father]"), $title. --}}
<div class="flex flex-col gap-4" data-relative>
    <h3 class="font-semibold">{{ $title }}</h3>
    @include('portal.form.field', ['name' => $name.'[name]', 'label' => 'Name', 'type' => 'text', 'case' => 'person'])
    @include('portal.form.field', ['name' => $name.'[occupation]', 'label' => 'Occupation', 'type' => 'select', 'options' => array_combine($occupations, $occupations)])
</div>
