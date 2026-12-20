@include('portal.form.field', ['name' => $name.'[company]', 'label' => 'Company name', 'type' => 'text', 'case' => 'words'])
@include('portal.form.field', ['name' => $name.'[designation]', 'label' => 'Your designation', 'type' => 'text', 'case' => 'words', 'placeholder' => 'e.g. Sales Executive'])
@include('portal.form.field', ['name' => $name.'[from]', 'label' => 'Started in', 'type' => 'month', 'check' => 'past'])
<label data-tick class="flex min-h-11 items-center gap-2.5 text-base">
    <input type="checkbox" name="{{ $name }}[current]" value="1" class="size-5 accent-brand"> <span data-label>I still work here</span>
</label>
<fieldset data-show="{{ $name }}[current]!=1" class="min-w-0">
    @include('portal.form.field', ['name' => $name.'[to]', 'label' => 'Left in', 'type' => 'month', 'check' => 'after-start'])
</fieldset>
<p data-months class="rounded-lg bg-brand-soft px-3 py-2 text-sm font-medium text-brand" hidden></p>
@include('portal.form.field', ['name' => $name.'[reason]', 'label' => 'Reason for leaving', 'type' => 'select', 'options' => array_combine($reasons, $reasons)])
@include('portal.form.field', ['name' => $name.'[salary]', 'label' => 'Last gross salary per month', 'type' => 'rupees', 'check' => 'rupees', 'placeholder' => 'e.g. 25,000', 'help' => 'Before deductions.'])
