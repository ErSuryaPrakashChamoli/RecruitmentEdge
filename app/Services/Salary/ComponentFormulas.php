<?php

namespace App\Services\Salary;

use App\Enums\SalaryCalculation;
use App\Enums\SalaryComponentType;
use App\Enums\StatutoryItem;

/**
 * The formula each component of a salary structure runs, for the amount of a month, written as HumIQ's structure builder
 * writes it (hcms StructureRules::formula, StructureFormulas::balancingFormula). Both systems then work a structure out
 * from the same text, with the same engine, and come to the same amounts.
 */
final class ComponentFormulas
{
    /**
     * @param  array<string, mixed>  $component
     * @param  array<string, array<string, mixed>>  $parts  what the CTC is made of, by key: the monthly components and the benefits
     * @param  array<string, array<string, mixed>>  $statutory  SalaryStructure::$statutory
     * @return string|null null where the amount is typed for each person
     */
    public static function for(array $component, array $parts, array $statutory): ?string
    {
        $calculation = SalaryCalculation::from($component['calculation']);
        $value = self::number($component['value'] ?? 0);

        $formula = match ($calculation) {
            SalaryCalculation::PercentOfCtc => "ctc_monthly * {$value} / 100",
            SalaryCalculation::PercentOfFixedCtc => "round((ctc_annual - variable_target_annual) / 12, 2) * {$value} / 100",
            SalaryCalculation::PercentOfGross => "gross_monthly * {$value} / 100",
            SalaryCalculation::PercentOfBasic, SalaryCalculation::PercentOfComponents => self::sum(SalaryStructureDefinition::takenFrom($component, self::earnings($parts)))." * {$value} / 100",
            SalaryCalculation::Fixed => $value,
            SalaryCalculation::Formula => trim((string) $component['formula']),
            SalaryCalculation::PerOffer => null,
            SalaryCalculation::Balance => self::rest($component, $parts, $statutory),
        };

        return $calculation->isPercent() ? self::within($formula, $component) : $formula;
    }

    /**
     * What is left of the CTC after every other part of it and the company's shares. The gratuity comes off this amount
     * afterwards (SalaryMonth), as in HumIQ. Only the welfare fund is RMS's own: HumIQ pays it on top of the CTC.
     *
     * @param  array<string, mixed>  $component
     * @param  array<string, array<string, mixed>>  $parts
     * @param  array<string, array<string, mixed>>  $statutory
     */
    private static function rest(array $component, array $parts, array $statutory): string
    {
        $earnings = self::earnings($parts);

        return 'max(0, '.implode(' - ', [
            'ctc_monthly',
            ...array_values(array_diff(array_keys($parts), [$component['key']])),
            ...(array_any($earnings, SalaryStructureDefinition::countsForPf(...)) ? ['pf_employer'] : []),
            ...(array_any($earnings, SalaryStructureDefinition::countsForEsi(...)) ? ['esi_employer'] : []),
            ...(($statutory[StatutoryItem::LabourWelfareFund->value]['on'] ?? false) ? [SalaryMonth::WELFARE_FUND] : []),
            ...(SalaryStructureDefinition::variableIsInsideCtc($statutory) ? ['variable_target_annual / 12'] : []),
        ]).')';
    }

    /**
     * @param  array<string, array<string, mixed>>  $parts
     * @return array<string, array<string, mixed>>
     */
    private static function earnings(array $parts): array
    {
        return array_filter($parts, fn (array $part): bool => $part['type'] === SalaryComponentType::Earning->value);
    }

    /**
     * @param  array<int, string>  $keys
     */
    private static function sum(array $keys): string
    {
        return count($keys) === 1 ? $keys[0] : '('.implode(' + ', $keys).')';
    }

    /**
     * @param  array<string, mixed>  $component
     */
    private static function within(string $formula, array $component): string
    {
        $limit = fn (string $name): ?string => (float) ($component[$name] ?? 0) > 0 ? self::number($component[$name]) : null;
        [$least, $most] = [$limit('minimum'), $limit('maximum')];

        return match (true) {
            $least !== null && $most !== null => "clamp({$formula}, {$least}, {$most})",
            $least !== null => "max({$formula}, {$least})",
            $most !== null => "min({$formula}, {$most})",
            default => $formula,
        };
    }

    /**
     * 50.0 as "50", 8.33 as "8.33".
     */
    private static function number(mixed $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 4, '.', ''), '0'), '.');
    }
}
