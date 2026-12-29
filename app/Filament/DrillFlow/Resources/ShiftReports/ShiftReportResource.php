<?php

namespace App\Filament\DrillFlow\Resources\ShiftReports;

use App\Filament\DrillFlow\Resources\ShiftReports\Pages\CreateShiftReport;
use App\Filament\DrillFlow\Resources\ShiftReports\Pages\EditShiftReport;
use App\Filament\DrillFlow\Resources\ShiftReports\Pages\ListShiftReports;
use App\Filament\DrillFlow\Resources\ShiftReports\Pages\ViewShiftReport;
use App\Filament\DrillFlow\Resources\ShiftReports\Schemas\ShiftReportForm;
use App\Filament\DrillFlow\Resources\ShiftReports\Schemas\ShiftReportInfolist;
use App\Filament\DrillFlow\Resources\ShiftReports\Tables\ShiftReportsTable;
use App\Models\DrillFlow\ShiftReport;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use UnitEnum;

class ShiftReportResource extends Resource
{
    protected static ?string $model = ShiftReport::class;

    protected static ?string $slug = 'shift-reports';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentCheck;

    protected static string|UnitEnum|null $navigationGroup = 'Operación Diaria';

    protected static ?string $navigationLabel = 'Reportes de Turno';

    protected static ?string $modelLabel = 'Reporte de Turno';

    protected static ?string $pluralModelLabel = 'Reportes de Turno';

    protected static ?int $navigationSort = 1;

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()
            ->with([
                'contractor',
                'sede',
                'proyecto',
                'machine',
                'validator',
                'drillingRuns.drillHole',
                'activities.activity',
            ]);

        $user = auth()->user();

        if ($user?->isContractor()) {
            $query->where('contractor_id', $user->contractor_id);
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
        return ShiftReportForm::configure($schema);
    }

    public static function infolist(Schema $schema): Schema
    {
        return ShiftReportInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return ShiftReportsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListShiftReports::route('/'),
            'create' => CreateShiftReport::route('/create'),
            'view' => ViewShiftReport::route('/{record}'),
            'edit' => EditShiftReport::route('/{record}/edit'),
        ];
    }
}
