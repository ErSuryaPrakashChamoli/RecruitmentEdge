@include('portal.form.field', ['name' => $name.'[name]', 'label' => 'Name', 'type' => 'text', 'case' => 'person'])
@include('portal.form.field', ['name' => $name.'[relationship]', 'label' => 'How you know them', 'type' => 'select', 'options' => array_combine($relations, $relations)])
@include('portal.form.field', ['name' => $name.'[company]', 'label' => 'Company', 'type' => 'text', 'case' => 'words'])
@include('portal.form.field', ['name' => $name.'[mobile]', 'label' => 'Mobile number', 'type' => 'tel', 'check' => 'mobile'])
