<?php

namespace App\Filament\DrillFlow\Resources\ShiftReports\Pages;

use App\Filament\DrillFlow\Resources\ShiftReports\ShiftReportResource;
use App\Models\DrillFlow\ShiftReport;
use App\Services\DrillFlow\ShiftReportValidationService;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;

class CreateShiftReport extends CreateRecord
{
    protected static string $resource = ShiftReportResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $user = auth()->user();

        if ($user?->isContractor()) {
            $data['contractor_id'] = $user->contractor_id;
        }

        $data['status'] = ShiftReport::STATUS_DRAFT;
        $data['created_by'] = $user?->id;

        return $data;
    }

    protected function beforeCreate(): void
    {
        $state = $this->form->getRawState();
        $holeIds = collect($state['drillingRuns'] ?? [])
            ->pluck('df_drill_hole_id')
            ->filter()
            ->all();

        $errors = app(ShiftReportValidationService::class)->validateUniqueness(
            machineId: isset($state['machine_id']) ? (int) $state['machine_id'] : null,
            reportDate: $state['report_date'] ?? null,
            shift: $state['shift'] ?? null,
            drillHoleIds: $holeIds,
        );

        if (! empty($errors)) {
            Notification::make()
                ->title('Reporte duplicado detectado')
                ->body('• '.implode("\n• ", $errors))
                ->danger()
                ->persistent()
                ->send();

            $this->halt();
        }
    }

    protected function getRedirectUrl(): string
    {
        return ShiftReportResource::getUrl('edit', ['record' => $this->record]);
    }
}
