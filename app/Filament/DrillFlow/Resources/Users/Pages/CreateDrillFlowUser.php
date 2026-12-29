<?php

namespace App\Filament\DrillFlow\Resources\Users\Pages;

use App\Filament\DrillFlow\Resources\Users\DrillFlowUserResource;
use Filament\Resources\Pages\CreateRecord;
use Spatie\Permission\PermissionRegistrar;

class CreateDrillFlowUser extends CreateRecord
{
    protected static string $resource = DrillFlowUserResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data['can_access_drillflow'] = true;
        $data['can_access_coreflow'] = false;

        if (! empty($data['contractor_id'])) {
            $data['df_all_projects'] = false;
            $data['code'] = null;
            $data['sede_id'] = null;
        } else {
            $data['contractor_id'] = null;
        }

        return $data;
    }

    protected function afterCreate(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
}
