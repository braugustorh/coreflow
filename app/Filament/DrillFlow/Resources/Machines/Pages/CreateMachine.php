<?php

namespace App\Filament\DrillFlow\Resources\Machines\Pages;

use App\Filament\DrillFlow\Resources\Machines\MachineResource;
use Filament\Resources\Pages\CreateRecord;

class CreateMachine extends CreateRecord
{
    protected static string $resource = MachineResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $user = auth()->user();

        if ($user?->isContractor()) {
            $data['contractor_id'] = $user->contractor_id;
        }

        return $data;
    }
}
