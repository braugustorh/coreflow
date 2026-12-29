<?php

namespace App\Filament\DrillFlow\Resources\Users\Tables;

use App\Models\User;
use App\Services\DrillFlow\DrillFlowUserAccessService;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class DrillFlowUsersTable
{
    public static function configure(Table $table): Table
    {
        $superAdminRole = config('filament-shield.super_admin.name', 'super_admin');

        return $table
            ->columns([
                TextColumn::make('organization')
                    ->label('Organización')
                    ->state(fn (User $record): string => $record->isContractor()
                        ? ($record->contractor?->name ?? 'Contratista')
                        : 'Torex')
                    ->badge()
                    ->color(fn (User $record): string => $record->isContractor() ? 'warning' : 'info'),

                TextColumn::make('user')
                    ->label('Usuario')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('name')
                    ->label('Nombre')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('drillflow_roles')
                    ->label('Roles DrillFlow')
                    ->state(fn (User $record): array => $record->roles
                        ->filter(fn ($role): bool => str_starts_with((string) $role->ambito, 'drillflow_'))
                        ->pluck('name')
                        ->values()
                        ->all())
                    ->badge()
                    ->color('primary')
                    ->placeholder('Sin rol DrillFlow'),

                TextColumn::make('drillflow_projects')
                    ->label('Proyectos')
                    ->state(function (User $record) use ($superAdminRole): array|string {
                        if ($record->isInternalTorex() && ((bool) $record->df_all_projects || $record->hasRole($superAdminRole))) {
                            return 'Todos los proyectos';
                        }

                        $proyectos = $record->drillFlowProyectos->pluck('nombre')->values()->all();

                        return empty($proyectos) ? 'Sin proyectos' : $proyectos;
                    })
                    ->badge()
                    ->color(fn (User $record): string => (
                        $record->isInternalTorex() && ((bool) $record->df_all_projects || $record->hasRole($superAdminRole))
                    ) ? 'success' : 'gray'),

                IconColumn::make('is_active')
                    ->label('Activo')
                    ->boolean()
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('organization_type')
                    ->label('Organización')
                    ->options([
                        'torex' => 'Interno Torex',
                        'contractor' => 'Externo Contratista',
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return match ($data['value'] ?? null) {
                            'torex' => $query->whereNull('contractor_id'),
                            'contractor' => $query->whereNotNull('contractor_id'),
                            default => $query,
                        };
                    }),
            ])
            ->actions([
                EditAction::make(),
                Action::make('revokeDrillFlowAccess')
                    ->label('Retirar acceso a DrillFlow')
                    ->icon('heroicon-m-user-minus')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalHeading(fn (User $record): string => "Retirar acceso a DrillFlow: {$record->name}")
                    ->modalDescription(fn (User $record): string => ($record->isInternalTorex() && (bool) $record->can_access_coreflow)
                        ? 'Este colaborador es interno de Torex y también opera en CoreFlow. Se retirará únicamente su acceso y roles de DrillFlow; su cuenta y roles de CoreFlow permanecerán intactos.'
                        : 'Este usuario es exclusivo de DrillFlow (o contratista externo). Se desactivará su cuenta y se bloqueará su acceso a DrillFlow.')
                    ->hidden(fn (User $record): bool => $record->id === auth()->id() || $record->hasRole($superAdminRole))
                    ->action(function (User $record): void {
                        $isSharedTorex = $record->isInternalTorex() && (bool) $record->can_access_coreflow;

                        app(DrillFlowUserAccessService::class)->revokeDrillFlowAccess($record);

                        Notification::make()
                            ->title('Acceso a DrillFlow retirado')
                            ->body($isSharedTorex
                                ? "{$record->name} ya no tiene acceso a DrillFlow, pero conserva su acceso a CoreFlow."
                                : "La cuenta de {$record->name} ha sido desactivada en DrillFlow.")
                            ->success()
                            ->send();
                    }),
            ]);
    }
}
