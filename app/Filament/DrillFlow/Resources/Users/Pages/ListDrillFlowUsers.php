<?php

namespace App\Filament\DrillFlow\Resources\Users\Pages;

use App\Filament\DrillFlow\Resources\Users\DrillFlowUserResource;
use App\Models\Proyecto;
use App\Models\User;
use App\Services\DrillFlow\DrillFlowUserAccessService;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Builder;
use Spatie\Permission\Models\Role;

class ListDrillFlowUsers extends ListRecords
{
    protected static string $resource = DrillFlowUserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('incorporateTorexUser')
                ->label('Incorporar Colaborador Torex Existente')
                ->icon('heroicon-m-user-plus')
                ->color('info')
                ->modalHeading('Incorporar Colaborador Torex a DrillFlow')
                ->modalDescription('Habilita el acceso a DrillFlow para un usuario existente de CoreFlow sin modificar su contraseña ni sus roles de CoreFlow.')
                ->form([
                    Select::make('user_id')
                        ->label('Colaborador Torex')
                        ->options(fn (): array => User::query()
                            ->whereNull('contractor_id')
                            ->where('can_access_drillflow', false)
                            ->orderBy('name')
                            ->get()
                            ->mapWithKeys(fn (User $user): array => [
                                $user->id => "{$user->name} ({$user->user})",
                            ])
                            ->all())
                        ->searchable()
                        ->preload()
                        ->required(),

                    Select::make('role_ids')
                        ->label('Roles en DrillFlow')
                        ->options(fn (): array => Role::query()
                            ->where('ambito', 'drillflow_torex')
                            ->orderBy('name')
                            ->pluck('name', 'id')
                            ->all())
                        ->multiple()
                        ->preload()
                        ->searchable()
                        ->required(),

                    Toggle::make('df_all_projects')
                        ->label('Acceso a todos los distritos y proyectos')
                        ->default(false)
                        ->live(),

                    Select::make('proyecto_ids')
                        ->label('Proyectos Asignados')
                        ->options(fn (): array => Proyecto::query()
                            ->with('sede')
                            ->orderBy('nombre')
                            ->get()
                            ->mapWithKeys(fn (Proyecto $proyecto): array => [
                                $proyecto->id => $proyecto->sede
                                    ? "{$proyecto->sede->name} — {$proyecto->nombre}"
                                    : $proyecto->nombre,
                            ])
                            ->all())
                        ->multiple()
                        ->preload()
                        ->searchable()
                        ->visible(fn (Get $get): bool => ! (bool) $get('df_all_projects'))
                        ->required(fn (Get $get): bool => ! (bool) $get('df_all_projects')),
                ])
                ->action(function (array $data): void {
                    $user = User::query()
                        ->whereNull('contractor_id')
                        ->findOrFail($data['user_id']);

                    app(DrillFlowUserAccessService::class)->incorporateExistingTorexUser(
                        user: $user,
                        roleIds: $data['role_ids'] ?? [],
                        allProjects: (bool) ($data['df_all_projects'] ?? false),
                        proyectoIds: $data['proyecto_ids'] ?? [],
                    );

                    Notification::make()
                        ->title('Colaborador incorporado a DrillFlow')
                        ->body("{$user->name} ahora puede acceder a DrillFlow conservando su cuenta y roles de CoreFlow.")
                        ->success()
                        ->send();
                }),

            CreateAction::make()
                ->label('Nuevo Usuario DrillFlow'),
        ];
    }
}
