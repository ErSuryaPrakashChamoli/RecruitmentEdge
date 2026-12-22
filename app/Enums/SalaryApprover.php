<?php

namespace App\Enums;

/**
 * Who approves the salary at one level (SalaryApprovalLevel). See SalaryApprovalLevels::approversOf().
 */
enum SalaryApprover: string
{
    case People = 'people';
    case Role = 'role';
    case Manager = 'manager';
    case SecondManager = 'second_manager';
    case FinalRoundInterviewer = 'final_round_interviewer';

    public function label(): string
    {
        return match ($this) {
            self::People => 'People I choose',
            self::Role => 'Everybody with a role',
            self::Manager => 'The recruiter\'s manager',
            self::SecondManager => 'The manager above the recruiter\'s manager',
            self::FinalRoundInterviewer => 'The interviewer of the final round',
        };
    }

    /**
     * @return array<string, string>
     */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $approver): array => [$approver->value => $approver->label()])->all();
    }
}
