<?php

namespace App\Filament\DrillFlow\Resources\Consumables\Pages;

use App\Filament\DrillFlow\Resources\Consumables\ConsumableResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListConsumables extends ListRecords
{
    protected static string $resource = ConsumableResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Nuevo Consumible'),
        ];
    }
}
