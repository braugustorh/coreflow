<?php

namespace App\Filament\DrillFlow\Resources\DfDrillHoles;

use App\Filament\DrillFlow\Resources\DfDrillHoles\Pages\CreateDfDrillHole;
use App\Filament\DrillFlow\Resources\DfDrillHoles\Pages\EditDfDrillHole;
use App\Filament\DrillFlow\Resources\DfDrillHoles\Pages\ListDfDrillHoles;
use App\Filament\DrillFlow\Resources\DfDrillHoles\Pages\ViewDfDrillHole;
use App\Filament\DrillFlow\Resources\DfDrillHoles\RelationManagers\DrillingRunsRelationManager;
use App\Filament\DrillFlow\Resources\DfDrillHoles\Schemas\DfDrillHoleForm;
use App\Filament\DrillFlow\Resources\DfDrillHoles\Schemas\DfDrillHoleInfolist;
use App\Filament\DrillFlow\Resources\DfDrillHoles\Tables\DfDrillHolesTable;
use App\Models\DrillFlow\DfDrillHole;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class DfDrillHoleResource extends Resource
{
    protected static ?string $model = DfDrillHole::class;

    protected static ?string $slug = 'drill-holes';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMapPin;

    protected static string|UnitEnum|null $navigationGroup = 'Catálogos Operativos';

    protected static ?string $navigationLabel = 'Barrenos (Avance)';

    protected static ?string $modelLabel = 'Barreno DrillFlow';

    protected static ?string $pluralModelLabel = 'Barrenos DrillFlow';

    protected static ?string $recordTitleAttribute = 'nombre_barreno';

    protected static ?int $navigationSort = 2;

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with(['sede', 'proyecto', 'contractor', 'coreflowDrillHole']);
        $user = auth()->user();

        if ($user?->isContractor()) {
            $proyectoIds = $user->accessibleDrillFlowProyectoIds();
            $query->where(function (Builder $q) use ($user, $proyectoIds): void {
                $q->where('contractor_id', $user->contractor_id)
                    ->orWhere(function (Builder $sub) use ($proyectoIds): void {
                        $sub->whereNull('contractor_id')
                            ->where(function (Builder $p) use ($proyectoIds): void {
                                $p->whereNull('proyecto_id')
                                    ->orWhereIn('proyecto_id', $proyectoIds);
                            });
                    });
            });
        } elseif ($user && ! $user->df_all_projects && ! $user->hasRole(config('filament-shield.super_admin.name', 'super_admin'))) {
            $proyectoIds = $user->accessibleDrillFlowProyectoIds();
            $query->where(function (Builder $q) use ($proyectoIds): void {
                $q->whereNull('proyecto_id')
                    ->orWhereIn('proyecto_id', $proyectoIds);
            });
        }

        return $query;
    }

    public static function form(Schema $schema): Schema
    {
        return DfDrillHoleForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return DfDrillHoleInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return DfDrillHolesTable::configure($table);
    }

    public static function getRelations(): array
    {
        return [
            DrillingRunsRelationManager::class,
        ];
    }

    public static function getPages(): array
    {
        return [
            'index' => ListDfDrillHoles::route('/'),
            'create' => CreateDfDrillHole::route('/create'),
            'view' => ViewDfDrillHole::route('/{record}'),
            'edit' => EditDfDrillHole::route('/{record}/edit'),
        ];
    }
}
