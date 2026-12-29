<?php

namespace App\Filament\DrillFlow\Resources\ShiftReports\Schemas;

use App\Models\DrillFlow\ShiftBitUsage;
use App\Models\DrillFlow\ShiftCrewMember;
use App\Models\DrillFlow\ShiftDrillingRun;
use App\Models\DrillFlow\ShiftReport;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class ShiftReportInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components(self::components());
    }

    /**
     * Reusable infolist components for both modal previews and ViewShiftReport page.
     *
     * @return array<int, mixed>
     */
    public static function components(): array
    {
        return [
            Section::make('Motivo del Rechazo')
                ->icon('heroicon-o-exclamation-triangle')
                ->visible(fn (ShiftReport $record): bool => $record->status === ShiftReport::STATUS_REJECTED && filled($record->validation_notes))
                ->schema([
                    TextEntry::make('validation_notes')
                        ->hiddenLabel()
                        ->color('danger'),
                ])
                ->columnSpanFull(),

            Section::make('Datos Generales del Turno')
                ->icon('heroicon-o-clipboard-document-list')
                ->compact()
                ->columns(4)
                ->schema([
                    TextEntry::make('report_date')
                        ->label('Fecha')
                        ->date('d/m/Y'),

                    TextEntry::make('shift')
                        ->label('Turno')
                        ->formatStateUsing(fn (?string $state): string => ShiftReport::SHIFT_LABELS[$state] ?? ($state ?? '—'))
                        ->badge()
                        ->color(fn (?string $state): string => $state === ShiftReport::SHIFT_DIA ? 'warning' : 'info'),

                    TextEntry::make('status')
                        ->label('Estado')
                        ->formatStateUsing(fn (?string $state): string => ShiftReport::STATUS_LABELS[$state] ?? ($state ?? '—'))
                        ->badge()
                        ->color(fn (?string $state): string => match ($state) {
                            ShiftReport::STATUS_DRAFT => 'gray',
                            ShiftReport::STATUS_SUBMITTED => 'info',
                            ShiftReport::STATUS_APPROVED => 'success',
                            ShiftReport::STATUS_REJECTED => 'danger',
                            default => 'gray',
                        }),

                    TextEntry::make('contractor.name')
                        ->label('Contratista')
                        ->badge()
                        ->color('warning'),

                    TextEntry::make('machine.identifier')
                        ->label('Máquina')
                        ->formatStateUsing(fn (ShiftReport $record): string => $record->machine?->display_label ?? '—')
                        ->badge()
                        ->color('primary'),

                    TextEntry::make('sede.name')
                        ->label('Distrito'),

                    TextEntry::make('proyecto.nombre')
                        ->label('Proyecto')
                        ->placeholder('Sin proyecto'),

                    TextEntry::make('planilla')
                        ->label('Planilla')
                        ->placeholder('—'),

                    TextEntry::make('dip')
                        ->label('Ángulo (Dip)')
                        ->suffix('°')
                        ->placeholder('—'),

                    TextEntry::make('azimuth')
                        ->label('Azimut')
                        ->suffix('°')
                        ->placeholder('—'),

                    TextEntry::make('driller_name')
                        ->label('Perforista')
                        ->placeholder('—'),

                    TextEntry::make('supervisor_name')
                        ->label('Supervisor')
                        ->placeholder('—'),
                ])
                ->columnSpanFull(),

            Section::make('Perforación, Avance y Casing')
                ->icon('heroicon-o-arrow-trending-down')
                ->compact()
                ->schema([
                    TextEntry::make('drilling_runs_preview')
                        ->label('Corridas Registradas')
                        ->state(function (ShiftReport $record): array {
                            $record->loadMissing('drillingRuns.drillHole');

                            if ($record->drillingRuns->isEmpty()) {
                                return ['Sin corridas de perforación registradas en este turno.'];
                            }

                            return $record->drillingRuns->map(function (ShiftDrillingRun $run): string {
                                $type = ShiftDrillingRun::TYPE_LABELS[$run->run_type] ?? $run->run_type;
                                $hole = $run->drillHole?->nombre_barreno ?? '—';
                                $extra = collect([
                                    $run->hole_condition,
                                    $run->water_return_pct,
                                    $run->barrel_type,
                                ])->filter()->implode(' · ');

                                $line = sprintf(
                                    '[%s] %s (%s): %.2f m → %.2f m (Avance: %.2f m)',
                                    $type,
                                    $hole,
                                    $run->diameter,
                                    (float) $run->from_depth,
                                    (float) $run->to_depth,
                                    (float) $run->advance,
                                );

                                return $extra !== '' ? "{$line} — {$extra}" : $line;
                            })->all();
                        })
                        ->listWithLineBreaks()
                        ->bulleted(),

                    TextEntry::make('casings_preview')
                        ->label('Casing Instalado')
                        ->visible(fn (ShiftReport $record): bool => $record->casings()->exists())
                        ->state(function (ShiftReport $record): array {
                            return $record->casings()->get()->map(fn ($c): string => sprintf(
                                '%s: %.2f m → %.2f m (Total: %.2f m)',
                                $c->diameter,
                                (float) $c->from_depth,
                                (float) $c->to_depth,
                                (float) $c->total_length,
                            ))->all();
                        })
                        ->listWithLineBreaks()
                        ->bulleted(),

                    TextEntry::make('lost_equipment_notes')
                        ->label('Equipo Perdido en Barreno')
                        ->visible(fn (ShiftReport $record): bool => filled($record->lost_equipment_notes)),
                ])
                ->columnSpanFull(),

            Section::make('Agua y Diésel')
                ->icon('heroicon-o-beaker')
                ->compact()
                ->columns(4)
                ->schema([
                    TextEntry::make('flowmeter_start_gal')
                        ->label('Flujo Desde')
                        ->numeric(decimalPlaces: 2)
                        ->suffix(' gal')
                        ->placeholder('—'),

                    TextEntry::make('flowmeter_end_gal')
                        ->label('Flujo Hasta')
                        ->numeric(decimalPlaces: 2)
                        ->suffix(' gal')
                        ->placeholder('—'),

                    TextEntry::make('flowmeter_total_m3')
                        ->label('Agua Total')
                        ->formatStateUsing(fn (ShiftReport $record): string => $record->flowmeter_total_m3 !== null
                            ? number_format((float) $record->flowmeter_total_m3, 3).' m³ ('.number_format((float) $record->flowmeter_total_gal, 0).' gal)'
                            : '—'),

                    TextEntry::make('diesel_liters')
                        ->label('Diésel')
                        ->numeric(decimalPlaces: 1)
                        ->suffix(' L'),
                ])
                ->columnSpanFull(),

            Section::make('Horas de Actividad y Consumibles')
                ->icon('heroicon-o-clock')
                ->compact()
                ->columns(2)
                ->schema([
                    TextEntry::make('activities_preview')
                        ->label(function (ShiftReport $record): string {
                            $total = number_format($record->total_reported_hours, 2);
                            if (auth()->user()?->isInternalTorex()) {
                                $op = number_format($record->effective_shift_hours, 2);

                                return "Actividades (Boleta: {$total} h · Operativas: {$op} h)";
                            }

                            return "Actividades (Total: {$total} h)";
                        })
                        ->state(function (ShiftReport $record): array {
                            $record->loadMissing('activities.activity');

                            if ($record->activities->isEmpty()) {
                                return ['Sin actividades registradas.'];
                            }

                            return $record->activities->map(function ($item): string {
                                $code = $item->activity?->code ?? '—';
                                $name = $item->activity?->name ?? 'Actividad';
                                $note = filled($item->notes) ? " — {$item->notes}" : '';

                                return "[{$code}] {$name}: ".number_format((float) $item->hours, 2)." h{$note}";
                            })->all();
                        })
                        ->listWithLineBreaks()
                        ->bulleted(),

                    TextEntry::make('consumables_preview')
                        ->label('Aditivos y Consumibles')
                        ->state(function (ShiftReport $record): array {
                            $record->loadMissing('consumables.consumable');

                            if ($record->consumables->isEmpty()) {
                                return ['Sin aditivos / consumibles registrados.'];
                            }

                            return $record->consumables->map(function ($item): string {
                                $label = $item->consumable?->display_label ?? 'Producto';
                                $note = filled($item->notes) ? " ({$item->notes})" : '';

                                return "{$label}: ".number_format((float) $item->quantity, 2).$note;
                            })->all();
                        })
                        ->listWithLineBreaks()
                        ->bulleted(),
                ])
                ->columnSpanFull(),

            Section::make('Comentarios y Detalles Opcionales')
                ->icon('heroicon-o-chat-bubble-left-ellipsis')
                ->compact()
                ->visible(fn (ShiftReport $record): bool => filled($record->shift_comments)
                    || filled($record->gyro_surveys)
                    || filled($record->gyro_spt)
                    || $record->crewMembers()->exists()
                    || $record->bitUsages()->exists())
                ->schema([
                    TextEntry::make('shift_comments')
                        ->label('Comentarios del Turno')
                        ->visible(fn (ShiftReport $record): bool => filled($record->shift_comments)),

                    TextEntry::make('crew_preview')
                        ->label('Cuadrilla / Equipo de Perforación')
                        ->visible(fn (ShiftReport $record): bool => $record->crewMembers()->exists())
                        ->state(function (ShiftReport $record): array {
                            return $record->crewMembers()->get()->map(function (ShiftCrewMember $member): string {
                                $role = ShiftCrewMember::ROLE_LABELS[$member->role] ?? $member->role;
                                $hours = $member->hours !== null ? " ({$member->hours} h)" : '';

                                return "{$role}: {$member->full_name}{$hours}";
                            })->all();
                        })
                        ->listWithLineBreaks()
                        ->bulleted(),

                    TextEntry::make('bits_preview')
                        ->label('Brocas, Rimas y Otra Herramienta')
                        ->visible(fn (ShiftReport $record): bool => $record->bitUsages()->exists())
                        ->state(function (ShiftReport $record): array {
                            return $record->bitUsages()->with('consumable')->get()->map(function (ShiftBitUsage $bit): string {
                                $parts = array_filter([
                                    $bit->consumable?->name,
                                    $bit->serial_number ? "Serie: {$bit->serial_number}" : null,
                                    $bit->diameter ? "Medida: {$bit->diameter}" : null,
                                    ($bit->from_depth !== null || $bit->to_depth !== null) ? "{$bit->from_depth}→{$bit->to_depth} m" : null,
                                    $bit->status ? (ShiftBitUsage::STATUS_LABELS[$bit->status] ?? $bit->status) : null,
                                    $bit->other_tools,
                                ]);

                                return implode(' · ', $parts) ?: 'Herramienta registrada';
                            })->all();
                        })
                        ->listWithLineBreaks()
                        ->bulleted(),

                    TextEntry::make('gyro_surveys')
                        ->label('Gyro Surveys')
                        ->visible(fn (ShiftReport $record): bool => filled($record->gyro_surveys)),

                    TextEntry::make('gyro_spt')
                        ->label('Gyro SPT')
                        ->visible(fn (ShiftReport $record): bool => filled($record->gyro_spt)),
                ])
                ->columnSpanFull(),
        ];
    }
}
