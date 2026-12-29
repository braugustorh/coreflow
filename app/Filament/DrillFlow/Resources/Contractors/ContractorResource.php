<?php

namespace App\Filament\DrillFlow\Resources\Contractors;

use App\Filament\DrillFlow\Resources\Contractors\Pages\CreateContractor;
use App\Filament\DrillFlow\Resources\Contractors\Pages\EditContractor;
use App\Filament\DrillFlow\Resources\Contractors\Pages\ListContractors;
use App\Filament\DrillFlow\Resources\Contractors\Schemas\ContractorForm;
use App\Filament\DrillFlow\Resources\Contractors\Tables\ContractorsTable;
use App\Models\DrillFlow\Contractor;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class ContractorResource extends Resource
{
    protected static ?string $model = Contractor::class;

    protected static ?string $slug = 'contractors';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice2;

    protected static string|UnitEnum|null $navigationGroup = 'Administración y Seguridad';

    protected static ?string $navigationLabel = 'Contratistas';

    protected static ?string $modelLabel = 'Contratista';

    protected static ?string $pluralModelLabel = 'Contratistas';

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?int $navigationSort = 1;

    public static function getAuthorizationResponse(string|UnitEnum $action, ?Model $record = null): Response
    {
        $user = auth()->user();

        if (! $user || ! $user->hasAnyRole([config('filament-shield.super_admin.name', 'super_admin'), 'DF Admin'])) {
            return Response::deny();
        }

        return Response::allow();
    }

    public static function form(Schema $schema): Schema
    {
        return ContractorForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ContractorsTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListContractors::route('/'),
            'create' => CreateContractor::route('/create'),
            'edit' => EditContractor::route('/{record}/edit'),
        ];
    }
}
