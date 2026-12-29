<?php

namespace App\Filament\DrillFlow\Resources\Machines\Pages;

use App\Filament\DrillFlow\Resources\Machines\MachineResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListMachines extends ListRecords
{
    protected static string $resource = MachineResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Nueva Máquina'),
        ];
    }
}
