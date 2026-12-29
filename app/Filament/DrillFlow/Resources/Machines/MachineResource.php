<?php

namespace App\Filament\DrillFlow\Resources\Machines;

use App\Filament\DrillFlow\Resources\Machines\Pages\CreateMachine;
use App\Filament\DrillFlow\Resources\Machines\Pages\EditMachine;
use App\Filament\DrillFlow\Resources\Machines\Pages\ListMachines;
use App\Filament\DrillFlow\Resources\Machines\Schemas\MachineForm;
use App\Filament\DrillFlow\Resources\Machines\Tables\MachinesTable;
use App\Models\DrillFlow\Machine;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class MachineResource extends Resource
{
    protected static ?string $model = Machine::class;

    protected static ?string $slug = 'machines';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|UnitEnum|null $navigationGroup = 'Catálogos Operativos';

    protected static ?string $navigationLabel = 'Máquinas';

    protected static ?string $modelLabel = 'Máquina';

    protected static ?string $pluralModelLabel = 'Máquinas de Barrenación';

    protected static ?string $recordTitleAttribute = 'identifier';

    protected static ?int $navigationSort = 1;

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with('contractor');
        $user = auth()->user();

        if ($user?->isContractor()) {
            $query->where('contractor_id', $user->contractor_id);
        }

        return $query;
    }

    public static function form(Schema $schema): Schema
    {
        return MachineForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return MachinesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListMachines::route('/'),
            'create' => CreateMachine::route('/create'),
            'edit' => EditMachine::route('/{record}/edit'),
        ];
    }
}
