<?php

namespace App\Filament\Support;

use App\Services\Salary\IndianStates;
use App\Services\Salary\SalaryBreakup;
use Closure;
use DomainException;
use Filament\Schemas\Components\View;
use Illuminate\Contracts\View\View as ViewContract;

/**
 * The table of a worked-out salary, on a form and in a window. A CTC that cannot be split shows the reason instead.
 */
class SalaryBreakupPanel
{
    /**
     * @param  Closure  $breakup  gives a SalaryBreakup or null; its parameters are injected as for any Filament closure
     * @param  string  $empty  shown while there is nothing to break up
     */
    public static function make(Closure $breakup, string $empty = 'Enter the CTC to see the salary breakup.'): View
    {
        return View::make('filament.salary.breakup')
            ->columnSpanFull()
            ->viewData(function (View $component) use ($breakup, $empty): array {
                try {
                    return self::data($component->evaluate($breakup), $empty);
                } catch (DomainException $e) {
                    return self::data(null, $e->getMessage());
                }
            });
    }

    public static function render(?SalaryBreakup $breakup, string $empty = 'This offer has no salary breakup.'): ViewContract
    {
        return view('filament.salary.breakup', self::data($breakup, $empty));
    }

    /**
     * @return array{breakup: SalaryBreakup|null, message: string, stateName: string|null}
     */
    private static function data(?SalaryBreakup $breakup, string $message): array
    {
        return ['breakup' => $breakup, 'message' => $message, 'stateName' => IndianStates::name($breakup?->state)];
    }
}
