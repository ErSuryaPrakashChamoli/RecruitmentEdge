@use('App\Services\Salary\SalaryFormula')
{{-- What a formula in a salary structure can use. $components (array<string, string>) key => name of the
     others, $pay (SalaryFormula::PAY) the pay figures known for this component. --}}
<div class="space-y-6 text-sm text-gray-950 dark:text-white">
    <p class="text-gray-500 dark:text-gray-400">
        A formula gives the amount of a month, for variable pay the amount of a year. Use numbers, + − * / and brackets, the names below and the functions. Write text in quotes, as in "MH". For a percentage multiply and divide: basic * 40 / 100.
    </p>

    @foreach (array_filter([
        'Your components' => array_map(fn (string $name): array => [$name, null], $components),
        'Pay' => $pay,
        'About the position' => SalaryFormula::POSITION,
        'About the month and the service' => SalaryFormula::MONTH,
        'Functions' => collect(SalaryFormula::FUNCTIONS)->mapWithKeys(fn (array $function): array => [$function[0] => [$function[1], $function[2]]])->all(),
    ]) as $heading => $entries)
        <section>
            <h3 class="mb-2 font-semibold">{{ $heading }}</h3>
            <div class="overflow-x-auto rounded-lg ring-1 ring-gray-950/10 dark:ring-white/10">
                <table class="w-full" style="border-collapse: collapse;">
                    <caption class="sr-only">{{ $heading }}</caption>
                    <thead class="sr-only">
                        <tr><th scope="col">Write</th><th scope="col">What it is</th><th scope="col">Example</th></tr>
                    </thead>
                    <tbody>
                        @foreach ($entries as $name => [$meaning, $example])
                            <tr @class(['align-top', 'border-t border-gray-200 dark:border-white/10' => ! $loop->first])>
                                <td class="px-3 py-2 font-mono text-xs" style="width: 32%; overflow-wrap: anywhere;">{{ $name }}</td>
                                <td class="px-3 py-2">
                                    {{ $meaning }}
                                    @if ($example)
                                        <span class="block font-mono text-xs text-gray-500 dark:text-gray-400" style="overflow-wrap: anywhere;">{{ $example }}</span>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endforeach
</div>
