<?php

namespace App\Policies;

use App\Models\SalaryStructure;
use App\Models\User;

/**
 * Salary structures decide what people are paid and are made by administrators only (`settings.manage`). An offer uses
 * one without this permission: the form lists them by name.
 */
class SalaryStructurePolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can('settings.manage');
    }

    public function view(User $user, SalaryStructure $salaryStructure): bool
    {
        return $user->can('settings.manage');
    }

    public function create(User $user): bool
    {
        return $user->can('settings.manage');
    }

    public function update(User $user, SalaryStructure $salaryStructure): bool
    {
        return $user->can('settings.manage');
    }

    public function delete(User $user, SalaryStructure $salaryStructure): bool
    {
        return $user->can('settings.manage') && ! $salaryStructure->isReferenced();
    }

    /**
     * No bulk delete: each one needs its own check.
     */
    public function deleteAny(User $user): bool
    {
        return false;
    }
}
