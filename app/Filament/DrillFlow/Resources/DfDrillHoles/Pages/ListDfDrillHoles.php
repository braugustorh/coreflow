<?php

namespace App\Filament\DrillFlow\Resources\DfDrillHoles\Pages;

use App\Filament\DrillFlow\Resources\DfDrillHoles\DfDrillHoleResource;
use App\Models\DrillFlow\Contractor;
use App\Models\Proyecto;
use App\Services\DrillFlow\DrillFlowExportService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;

class ListDfDrillHoles extends ListRecords
{
    protected static string $resource = DfDrillHoleResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportDrillHoles')
                ->label('Exportar Excel')
                ->icon('heroicon-m-arrow-down-tray')
                ->color('success')
                ->modalHeading('Exportar Seguimiento de Barrenos (.xlsx)')
                ->modalDescription('Genera un libro Excel con el consolidado de avance, agua, diésel, horas y detalle turno a turno según los filtros elegidos.')
                ->form([
                    DatePicker::make('date_from')
                        ->label('Fecha Desde')
                        ->native(false)
                        ->displayFormat('d/m/Y')
                        ->nullable(),

                    DatePicker::make('date_to')
                        ->label('Fecha Hasta')
                        ->native(false)
                        ->displayFormat('d/m/Y')
                        ->nullable(),

                    Select::make('contractor_id')
                        ->label('Contratista')
                        ->options(fn (): array => Contractor::query()->orderBy('name')->pluck('name', 'id')->all())
                        ->searchable()
                        ->preload()
                        ->nullable()
                        ->visible(fn (): bool => ! (auth()->user()?->isContractor() ?? false)),

                    Select::make('proyecto_id')
                        ->label('Proyecto')
                        ->options(function (): array {
                            $user = auth()->user();
                            $hasGlobal = $user
                                && $user->isInternalTorex()
                                && ((bool) $user->df_all_projects || $user->hasRole(config('filament-shield.super_admin.name', 'super_admin')));
                            $proyectoIds = $user ? $user->accessibleDrillFlowProyectoIds() : collect();

                            return Proyecto::query()
                                ->when(! $hasGlobal, fn (Builder $q) => $q->whereIn('id', $proyectoIds))
                                ->orderBy('nombre')
                                ->pluck('nombre', 'id')
                                ->all();
                        })
                        ->searchable()
                        ->preload()
                        ->nullable(),

                    Toggle::make('only_approved')
                        ->label('Incluir solo reportes validados')
                        ->default(false),
                ])
                ->action(function (array $data) {
                    return app(DrillFlowExportService::class)->downloadDrillHolesSummary(
                        user: auth()->user(),
                        filters: $data,
                    );
                }),

            CreateAction::make()
                ->label('Nuevo Barreno'),
        ];
    }
}
