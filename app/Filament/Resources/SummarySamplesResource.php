<?php

namespace App\Filament\Resources;

use App\Filament\Resources\SummarySamplesResource\Pages\ListSummarySamples;
use App\Filament\Resources\SummarySamplesResource\Schemas\SummarySampleForm;
use App\Filament\Resources\SummarySamplesResource\Tables\SummarySamplesTable;
use App\Models\WorkOrder;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class SummarySamplesResource extends Resource
{
    protected static ?string $model = WorkOrder::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBarSquare;

    protected static string|\UnitEnum|null $navigationGroup = 'Control de Muestreo';

    protected static ?string $navigationLabel = 'Summary Samples';

    protected static ?string $modelLabel = 'Resumen de Muestra';

    protected static ?string $pluralModelLabel = 'Summary Samples';

    protected static ?int $navigationSort = 20;

    public static function getEloquentQuery(): Builder
    {
        // Enlistar únicamente las Work Orders que tienen muestras asignadas
        return SummarySamplesTable::applyOptimizedSummarySelects(
            parent::getEloquentQuery()->withSamples()
        );
    }

    public static function form(Schema $schema): Schema
    {
        return SummarySampleForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return SummarySamplesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSummarySamples::route('/'),
        ];
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canViewAny(): bool
    {
        $user = auth()->user();
        if (! $user) {
            return false;
        }

        return $user->hasRole(['super_admin', 'Admin CoreFlow', 'Supervisor CoreS']);
    }
}
