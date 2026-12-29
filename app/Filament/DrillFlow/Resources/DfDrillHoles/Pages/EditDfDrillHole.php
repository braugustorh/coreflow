<?php

namespace App\Filament\DrillFlow\Resources\DfDrillHoles\Pages;

use App\Filament\DrillFlow\Resources\DfDrillHoles\DfDrillHoleResource;
use Filament\Resources\Pages\EditRecord;

class EditDfDrillHole extends EditRecord
{
    protected static string $resource = DfDrillHoleResource::class;

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $user = auth()->user();

        if ($user?->isContractor()) {
            $data['contractor_id'] = $user->contractor_id;
            unset($data['coreflow_drill_hole_id']);
        }

        return $data;
    }
}
