@include('portal.form.field', ['name' => $name.'[relation]', 'label' => 'Relation', 'type' => 'select', 'options' => array_combine($otherRelations, $otherRelations)])
@include('portal.form.field', ['name' => $name.'[name]', 'label' => 'Name', 'type' => 'text'])
@include('portal.form.field', ['name' => $name.'[occupation]', 'label' => 'Occupation', 'type' => 'select', 'options' => array_combine($occupations, $occupations)])
