<?php

namespace App\Filament\DrillFlow\Resources\Users\Pages;

use App\Filament\DrillFlow\Resources\Users\DrillFlowUserResource;
use App\Models\User;
use App\Services\DrillFlow\DrillFlowUserAccessService;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Spatie\Permission\PermissionRegistrar;

class EditDrillFlowUser extends EditRecord
{
    protected static string $resource = DrillFlowUserResource::class;

    protected function getHeaderActions(): array
    {
        $superAdminRole = config('filament-shield.super_admin.name', 'super_admin');

        return [
            Action::make('revokeDrillFlowAccess')
                ->label('Retirar acceso a DrillFlow')
                ->icon('heroicon-m-user-minus')
                ->color('danger')
                ->requiresConfirmation()
                ->modalHeading(fn (): string => "Retirar acceso a DrillFlow: {$this->record->name}")
                ->modalDescription(fn (): string => ($this->record->isInternalTorex() && (bool) $this->record->can_access_coreflow)
                    ? 'Este colaborador es interno de Torex y también opera en CoreFlow. Se retirará únicamente su acceso y roles de DrillFlow; su cuenta y roles de CoreFlow permanecerán intactos.'
                    : 'Este usuario es exclusivo de DrillFlow (o contratista externo). Se desactivará su cuenta y se bloqueará su acceso a DrillFlow.')
                ->hidden(fn (): bool => $this->record->id === auth()->id() || $this->record->hasRole($superAdminRole))
                ->action(function (): void {
                    /** @var User $record */
                    $record = $this->record;
                    $isSharedTorex = $record->isInternalTorex() && (bool) $record->can_access_coreflow;

                    app(DrillFlowUserAccessService::class)->revokeDrillFlowAccess($record);

                    Notification::make()
                        ->title('Acceso a DrillFlow retirado')
                        ->body($isSharedTorex
                            ? "{$record->name} ya no tiene acceso a DrillFlow, pero conserva su acceso a CoreFlow."
                            : "La cuenta de {$record->name} ha sido desactivada en DrillFlow.")
                        ->success()
                        ->send();

                    $this->redirect(DrillFlowUserResource::getUrl('index'));
                }),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        /** @var User $record */
        $record = $this->record;

        $data['contractor_id'] = $record->contractor_id;
        $data['can_access_coreflow'] = $record->can_access_coreflow;
        $data['can_access_drillflow'] = true;

        if ($record->isContractor()) {
            $data['df_all_projects'] = false;
            $data['code'] = null;
            $data['sede_id'] = null;
        }

        return $data;
    }

    protected function afterSave(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
