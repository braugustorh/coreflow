<?php

namespace App\Filament\DrillFlow\Resources\Consumables;

use App\Filament\DrillFlow\Resources\Consumables\Pages\CreateConsumable;
use App\Filament\DrillFlow\Resources\Consumables\Pages\EditConsumable;
use App\Filament\DrillFlow\Resources\Consumables\Pages\ListConsumables;
use App\Filament\DrillFlow\Resources\Consumables\Schemas\ConsumableForm;
use App\Filament\DrillFlow\Resources\Consumables\Tables\ConsumablesTable;
use App\Models\DrillFlow\Consumable;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Model;
use UnitEnum;

class ConsumableResource extends Resource
{
    protected static ?string $model = Consumable::class;

    protected static ?string $slug = 'consumables';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBeaker;

    protected static string|UnitEnum|null $navigationGroup = 'Catálogos Operativos';

    protected static ?string $navigationLabel = 'Consumibles';

    protected static ?string $modelLabel = 'Consumible';

    protected static ?string $pluralModelLabel = 'Catálogo de Consumibles';

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?int $navigationSort = 3;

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
        return ConsumableForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ConsumablesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListConsumables::route('/'),
            'create' => CreateConsumable::route('/create'),
            'edit' => EditConsumable::route('/{record}/edit'),
        ];
    }
}
