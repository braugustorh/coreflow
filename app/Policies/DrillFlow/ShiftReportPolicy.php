<?php

declare(strict_types=1);

namespace App\Policies\DrillFlow;

use App\Models\DrillFlow\ShiftReport;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class ShiftReportPolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->canAccessDrillFlow();
    }

    public function view(User $user, ShiftReport $report): bool
    {
        if ($user->isContractor()) {
            return $user->contractor_id === $report->contractor_id;
        }

        if ($report->proyecto_id === null) {
            return $user->canAccessDrillFlow();
        }

        return $user->accessibleDrillFlowProyectoIds()->contains($report->proyecto_id);
    }

    public function create(User $user): bool
    {
        return $user->hasAnyRole([
            config('filament-shield.super_admin.name', 'super_admin'),
            'DF Admin',
            'DF Contratista',
            'DF Capturista',
        ]);
    }

    public function update(User $user, ShiftReport $report): bool
    {
        if ($user->hasAnyRole([config('filament-shield.super_admin.name', 'super_admin'), 'DF Admin'])) {
            return true;
        }

        // Contratistas solo pueden editar reportes de su empresa en estado Borrador o Rechazado
        if ($user->isContractor()) {
            return $user->contractor_id === $report->contractor_id
                && $user->hasAnyRole(['DF Contratista', 'DF Capturista'])
                && $report->isEditableByContractor();
        }

        return false;
    }

    public function delete(User $user, ShiftReport $report): bool
    {
        if ($user->hasAnyRole([config('filament-shield.super_admin.name', 'super_admin'), 'DF Admin'])) {
            return true;
        }

        return $user->isContractor()
            && $user->contractor_id === $report->contractor_id
            && $user->hasAnyRole(['DF Contratista', 'DF Capturista'])
            && $report->status === ShiftReport::STATUS_DRAFT;
    }

    public function validateReport(User $user, ShiftReport $report): bool
    {
        if ($user->isContractor()) {
            return false;
        }

        return $user->hasAnyRole([
            config('filament-shield.super_admin.name', 'super_admin'),
            'DF Admin',
            'DF Geologo',
        ]);
    }
}
