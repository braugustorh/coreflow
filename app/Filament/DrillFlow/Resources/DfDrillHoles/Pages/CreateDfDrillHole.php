<?php

namespace App\Filament\DrillFlow\Resources\DfDrillHoles\Pages;

use App\Filament\DrillFlow\Resources\DfDrillHoles\DfDrillHoleResource;
use Filament\Resources\Pages\CreateRecord;

class CreateDfDrillHole extends CreateRecord
{
    protected static string $resource = DfDrillHoleResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $user = auth()->user();
        $data['created_by'] = $user?->id;

        if ($user?->isContractor()) {
            $data['contractor_id'] = $user->contractor_id;
            unset($data['coreflow_drill_hole_id']);
        }

        return $data;
    }
}
