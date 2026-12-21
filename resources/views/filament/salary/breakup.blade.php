@use('App\Services\Salary\SalaryBreakupLines')
{{-- A worked-out salary on a screen: what the figures follow from, the table, and what to look at before it is offered.
     $breakup (SalaryBreakup|null), $message (why there is none), $changed (worked out from what is on the form now). --}}
<div class="text-sm text-gray-950 dark:text-white">
    @if ($breakup === null)
        <p class="text-gray-500 dark:text-gray-400">{{ $message ?? 'Enter the CTC to see the salary breakup.' }}</p>
    @else
        <p class="mb-3 text-gray-500 dark:text-gray-400">
            {{ collect([$breakup->structure, collect([$breakup->location, $stateName ?? null])->filter()->unique()->implode(', '), 'rules on '.\Illuminate\Support\Carbon::parse($breakup->on)->format('d M Y')])->filter()->implode(' · ') }}
        </p>

        @if ($breakup->warnings !== [])
            <ul class="mb-3 space-y-1 rounded-lg bg-amber-50 px-3 py-2 text-amber-900 dark:bg-amber-500/10 dark:text-amber-200">
                @foreach ($breakup->warnings as $warning)
                    <li>{{ $warning }}</li>
                @endforeach
            </ul>
        @endif

        <div class="overflow-x-auto rounded-lg ring-1 ring-gray-950/10 dark:ring-white/10">
            <table class="w-full" style="border-collapse: collapse;">
                <caption class="sr-only">Salary breakup</caption>
                <thead class="bg-gray-50 dark:bg-white/5">
                    <tr>
                        <th scope="col" class="px-3 py-2 text-left font-medium">Component</th>
                        <th scope="col" class="px-3 py-2 text-right font-medium whitespace-nowrap">Per month</th>
                        <th scope="col" class="px-3 py-2 text-right font-medium whitespace-nowrap">Per year</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach (SalaryBreakupLines::of($breakup) as $line)
                        @if ($line['kind'] === SalaryBreakupLines::HEADING)
                            <tr class="border-t border-gray-200 dark:border-white/10">
                                <th scope="colgroup" colspan="3" class="px-3 pt-3 pb-1 text-left text-xs font-medium text-gray-500 dark:text-gray-400">{{ $line['label'] }}</th>
                            </tr>
                        @else
                            <tr @class([
                                'border-t border-gray-200 dark:border-white/10' => $line['kind'] !== SalaryBreakupLines::AMOUNT,
                                'bg-gray-50 dark:bg-white/5' => $line['kind'] === SalaryBreakupLines::RESULT,
                                'font-semibold' => $line['kind'] !== SalaryBreakupLines::AMOUNT,
                            ])>
                                <td class="px-3 py-2">
                                    {{ $line['label'] }}
                                    @if ($line['note'])
                                        <span class="block text-xs font-normal text-gray-500 dark:text-gray-400">{{ $line['note'] }}</span>
                                    @endif
                                </td>
                                <td class="px-3 py-2 text-right whitespace-nowrap tabular-nums">{{ $line['monthly'] }}</td>
                                <td class="px-3 py-2 text-right whitespace-nowrap tabular-nums">{{ $line['yearly'] }}</td>
                            </tr>
                        @endif
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
