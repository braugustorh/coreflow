<?php

namespace App\Filament\DrillFlow\Pages;

use App\Filament\DrillFlow\Widgets\ActivityHoursDistributionChart;
use App\Filament\DrillFlow\Widgets\DailyDrillingProgressChart;
use App\Filament\DrillFlow\Widgets\DrillFlowOverviewWidget;
use App\Filament\DrillFlow\Widgets\PendingValidationReportsWidget;
use App\Models\DrillFlow\Contractor;
use App\Models\Proyecto;
use App\Models\Sede;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Widgets\AccountWidget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class Dashboard extends BaseDashboard
{
    use HasFiltersForm;

    public function getColumns(): int|array
    {
        return [
            'default' => 1,
            'lg' => 2,
        ];
    }

    public function getWidgets(): array
    {
        return [
            DrillFlowOverviewWidget::class,
            DailyDrillingProgressChart::class,
            ActivityHoursDistributionChart::class,
            PendingValidationReportsWidget::class,
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                // 1. Widget superior de bienvenida / cuenta
                Grid::make(1)
                    ->schema(fn (): array => $this->getWidgetsSchemaComponents([
                        AccountWidget::class,
                    ])),

                // 2. Card de filtros globales del Dashboard
                $this->getFiltersFormContentComponent(),

                // 3. Estadísticas (KPIs), gráficas y bandeja operativa
                $this->getWidgetsContentComponent(),
            ]);
    }

    public function filtersForm(Schema $schema): Schema
    {
        $user = Auth::user();
        $hasGlobal = $user
            && $user->isInternalTorex()
            && ((bool) $user->df_all_projects || $user->hasRole(config('filament-shield.super_admin.name', 'super_admin')));
        $proyectoIds = $user ? $user->accessibleDrillFlowProyectoIds() : collect();
        $isInternalTorex = $user?->isInternalTorex() ?? false;

        return $schema
            ->components([
                Section::make('Filtros de Seguimiento')
                    ->description('Filtra los indicadores, gráficas y reportes pendientes por rango de fechas, distrito, proyecto o contratista.')
                    ->icon('heroicon-o-funnel')
                    ->collapsible()
                    ->compact()
                    ->headerActions([
                        Action::make('resetDashboardFilters')
                            ->label('Restablecer')
                            ->icon('heroicon-m-arrow-path')
                            ->size('sm')
                            ->color('gray')
                            ->outlined()
                            ->action(function (): void {
                                $this->filters = [
                                    'date_from' => now()->subDays(30)->toDateString(),
                                    'date_to' => now()->toDateString(),
                                    'sede_id' => null,
                                    'proyecto_id' => null,
                                    'contractor_id' => null,
                                    'only_approved' => false,
                                ];
                            }),
                    ])
                    ->columns([
                        'default' => 1,
                        'sm' => 2,
                        'lg' => 3,
                    ])
                    ->schema([
                        DatePicker::make('date_from')
                            ->label('Fecha Desde')
                            ->native(false)
                            ->displayFormat('d/m/Y')
                            ->default(now()->subDays(30)->toDateString())
                            ->live(),

                        DatePicker::make('date_to')
                            ->label('Fecha Hasta')
                            ->native(false)
                            ->displayFormat('d/m/Y')
                            ->default(now()->toDateString())
                            ->live(),

                        Select::make('sede_id')
                            ->label('Distrito (Sede)')
                            ->options(function () use ($hasGlobal, $proyectoIds): array {
                                return Sede::query()
                                    ->when(
                                        ! $hasGlobal,
                                        fn (Builder $query) => $query->whereHas(
                                            'proyectos',
                                            fn (Builder $sub) => $sub->whereIn('proyectos.id', $proyectoIds),
                                        ),
                                    )
                                    ->orderBy('name')
                                    ->pluck('name', 'id')
                                    ->all();
                            })
                            ->placeholder('Todos los distritos')
                            ->live()
                            ->afterStateUpdated(fn (Set $set) => $set('proyecto_id', null)),

                        Select::make('proyecto_id')
                            ->label('Proyecto')
                            ->options(function (Get $get) use ($hasGlobal, $proyectoIds): array {
                                return Proyecto::query()
                                    ->when(! $hasGlobal, fn (Builder $query) => $query->whereIn('id', $proyectoIds))
                                    ->when($get('sede_id'), fn (Builder $query, $sedeId) => $query->where('sede_id', $sedeId))
                                    ->orderBy('nombre')
                                    ->pluck('nombre', 'id')
                                    ->all();
                            })
                            ->placeholder('Todos los proyectos')
                            ->live(),

                        Select::make('contractor_id')
                            ->label('Contratista')
                            ->options(fn (): array => Contractor::query()
                                ->where('is_active', true)
                                ->orderBy('name')
                                ->pluck('name', 'id')
                                ->all())
                            ->placeholder('Todos los contratistas')
                            ->searchable()
                            ->preload()
                            ->live()
                            ->visible($isInternalTorex),

                        Toggle::make('only_approved')
                            ->label('Solo reportes validados')
                            ->helperText('Excluye turnos pendientes de revisión.')
                            ->inline(false)
                            ->default(false)
                            ->live(),
                    ])
                    ->columnSpanFull(),
            ]);
    }
}
