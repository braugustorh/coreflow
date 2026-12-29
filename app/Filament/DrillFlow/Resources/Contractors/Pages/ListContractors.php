<?php

namespace App\Filament\DrillFlow\Resources\Contractors\Pages;

use App\Filament\DrillFlow\Resources\Contractors\ContractorResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListContractors extends ListRecords
{
    protected static string $resource = ContractorResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->label('Nuevo Contratista'),
        ];
    }
}
