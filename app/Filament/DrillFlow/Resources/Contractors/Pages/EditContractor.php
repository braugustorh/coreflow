<?php

namespace App\Filament\DrillFlow\Resources\Contractors\Pages;

use App\Filament\DrillFlow\Resources\Contractors\ContractorResource;
use App\Models\DrillFlow\Contractor;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditContractor extends EditRecord
{
    protected static string $resource = ContractorResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->visible(fn (Contractor $record): bool => $record->users()->count() === 0),
        ];
    }
}
