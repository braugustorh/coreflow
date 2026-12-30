<?php

declare(strict_types=1);

namespace App\Services\DrillFlow;

use App\Models\DrillFlow\ShiftBitUsage;
use App\Models\DrillFlow\ShiftCasing;
use App\Models\DrillFlow\ShiftCrewMember;
use App\Models\DrillFlow\ShiftDrillingRun;
use App\Models\DrillFlow\ShiftReport;
use Illuminate\Support\Str;

class ShiftReportTemplateDataBuilder
{
    /**
     * Normaliza la clave (categoría + nombre) de una actividad para emparejarla
     * de forma estable contra el mapa declarativo sin depender de acentos o mayúsculas.
     */
    public static function normalizeActivityKey(string $category, string $name): string
    {
        $normalizedCategory = strtolower(trim(Str::ascii($category)));
        $normalizedName = strtolower(preg_replace('/\s+/', ' ', trim(Str::ascii($name))) ?? trim($name));
        $normalizedName = str_replace(['´', '`', '’'], "'", $normalizedName);

        return "{$normalizedCategory}:{$normalizedName}";
    }

    /**
     * Extrae todos los datos de un ShiftReport en un arreglo canónico independiente del Excel.
     *
     * @return array<string, mixed>
     */
    public function build(ShiftReport $report): array
    {
        $report->loadMissing([
            'contractor',
            'sede',
            'proyecto',
            'machine',
            'validator',
            'drillingRuns.drillHole',
            'casings',
            'activities.activity',
            'consumables.consumable',
            'bitUsages.consumable',
            'crewMembers',
        ]);

        // 1. Corridas de perforación (excluye casing) y Casing instalado
        $drillingRuns = [];
        $casings = [];

        foreach ($report->drillingRuns as $run) {
            if ($run->run_type === ShiftDrillingRun::TYPE_CASING) {
                $casings[] = [
                    'diameter' => (string) ($run->diameter ?? ''),
                    'from_depth' => $run->from_depth !== null ? (float) $run->from_depth : null,
                    'to_depth' => $run->to_depth !== null ? (float) $run->to_depth : null,
                    'total_length' => $run->advance !== null ? (float) $run->advance : null,
                ];

                continue;
            }

            $conditionParts = array_filter([
                $run->hole_condition,
                $run->water_return_pct,
                $run->barrel_type,
            ], fn ($v): bool => filled($v));

            $drillingRuns[] = [
                'type' => ShiftDrillingRun::TYPE_LABELS[$run->run_type] ?? (string) $run->run_type,
                'diameter' => (string) ($run->diameter ?? ''),
                'from_depth' => $run->from_depth !== null ? (float) $run->from_depth : null,
                'to_depth' => $run->to_depth !== null ? (float) $run->to_depth : null,
                'advance' => $run->advance !== null ? (float) $run->advance : null,
                'hole_name' => (string) ($run->drillHole?->nombre_barreno ?? ''),
                'condition' => implode(' - ', $conditionParts),
            ];
        }

        foreach ($report->casings as $casing) {
            /** @var ShiftCasing $casing */
            $casings[] = [
                'diameter' => (string) ($casing->diameter ?? ''),
                'from_depth' => $casing->from_depth !== null ? (float) $casing->from_depth : null,
                'to_depth' => $casing->to_depth !== null ? (float) $casing->to_depth : null,
                'total_length' => $casing->total_length !== null ? (float) $casing->total_length : null,
            ];
        }

        // 2. Actividades agregadas por clave normalizada (category:name)
        $activitiesByKey = [];
        foreach ($report->activities as $shiftActivity) {
            $activity = $shiftActivity->activity;
            $hours = (float) ($shiftActivity->hours ?? 0);

            if (! $activity || $hours <= 0) {
                continue;
            }

            $key = self::normalizeActivityKey((string) $activity->category, (string) $activity->name);

            if (! isset($activitiesByKey[$key])) {
                $activitiesByKey[$key] = [
                    'key' => $key,
                    'label' => $activity->display_label,
                    'hours' => 0.0,
                    'notes' => [],
                ];
            }

            $activitiesByKey[$key]['hours'] = round($activitiesByKey[$key]['hours'] + $hours, 2);

            if (filled($shiftActivity->notes)) {
                $activitiesByKey[$key]['notes'][] = trim((string) $shiftActivity->notes);
            }
        }

        // 3. Cuadrilla (con fallback a supervisor_name / driller_name si no se capturó desglose)
        $crew = [
            'supervisor' => null,
            'perforista' => null,
            'ayudantes' => [],
            'extra' => [],
        ];

        foreach ($report->crewMembers as $member) {
            /** @var ShiftCrewMember $member */
            $entry = [
                'role' => $member->role,
                'name' => trim((string) $member->full_name),
                'hours' => $member->hours !== null ? (float) $member->hours : null,
            ];

            if ($member->role === 'supervisor' && $crew['supervisor'] === null) {
                $crew['supervisor'] = $entry;
            } elseif ($member->role === 'perforista' && $crew['perforista'] === null) {
                $crew['perforista'] = $entry;
            } elseif ($member->role === 'ayudante') {
                $crew['ayudantes'][] = $entry;
            } else {
                $crew['extra'][] = $entry;
            }
        }

        if ($crew['supervisor'] === null && filled($report->supervisor_name)) {
            $crew['supervisor'] = [
                'role' => 'supervisor',
                'name' => trim((string) $report->supervisor_name),
                'hours' => null,
            ];
        }

        if ($crew['perforista'] === null && filled($report->driller_name)) {
            $crew['perforista'] = [
                'role' => 'perforista',
                'name' => trim((string) $report->driller_name),
                'hours' => null,
            ];
        }

        // 4. Gyro Surveys y Gyro SPT (divididos en líneas limpias)
        $gyroSurveys = $this->splitLines($report->gyro_surveys);
        $gyroSpt = $this->splitLines($report->gyro_spt);

        // 5. Consumo de brocas / otra herramienta
        $bitUsages = [];
        foreach ($report->bitUsages as $bit) {
            /** @var ShiftBitUsage $bit */
            $serial = trim((string) ($bit->serial_number ?? ''));
            if ($serial === '' && $bit->consumable) {
                $serial = $bit->consumable->name;
            }

            $otherParts = [];
            if ($bit->consumable && $serial !== $bit->consumable->name) {
                $otherParts[] = $bit->consumable->name;
            }
            if (filled($bit->status)) {
                $otherParts[] = ShiftBitUsage::STATUS_LABELS[$bit->status] ?? (string) $bit->status;
            }
            if (filled($bit->other_tools)) {
                $otherParts[] = trim((string) $bit->other_tools);
            }

            $bitUsages[] = [
                'serial_number' => $serial,
                'diameter' => (string) ($bit->diameter ?? ''),
                'from_depth' => $bit->from_depth !== null ? (float) $bit->from_depth : null,
                'to_depth' => $bit->to_depth !== null ? (float) $bit->to_depth : null,
                'total_meters' => $bit->total_meters !== null ? (float) $bit->total_meters : null,
                'other_tools' => implode(' · ', $otherParts),
            ];
        }

        // 6. Aditivos / Consumibles
        $additives = [];
        foreach ($report->consumables as $item) {
            $productName = $item->consumable?->name ?? 'Consumible';
            if (filled($item->consumable?->presentation)) {
                $productName .= " ({$item->consumable->presentation})";
            }

            $additives[] = [
                'product' => $productName,
                'quantity' => $item->quantity !== null ? (float) $item->quantity : null,
            ];
        }

        $clientSignature = 'CLIENTE';
        if ($report->status === ShiftReport::STATUS_APPROVED && filled($report->validator?->name)) {
            $clientSignature = 'CLIENTE: '.trim((string) $report->validator->name);
        }

        return [
            'scalars' => [
                'company_title' => trim((string) ($report->contractor?->name ?? 'DrillFlow')),
                'client' => (string) config('drillflow_templates.client_name', 'TorexGold'),
                'report_date' => $report->report_date?->format('d/m/Y') ?? '',
                'proyecto' => (string) ($report->proyecto?->nombre ?? $report->sede?->name ?? ''),
                'planilla' => (string) ($report->planilla ?? ''),
                'machine' => (string) ($report->machine?->identifier ?? ''),
                'dip' => $report->dip !== null ? (float) $report->dip : null,
                'azimuth' => $report->azimuth !== null ? (float) $report->azimuth : null,
                'shift' => (string) ($report->shift ?? ShiftReport::SHIFT_DIA),
                'flowmeter_start_gal' => $report->flowmeter_start_gal !== null ? (float) $report->flowmeter_start_gal : null,
                'flowmeter_end_gal' => $report->flowmeter_end_gal !== null ? (float) $report->flowmeter_end_gal : null,
                'diesel_liters' => $report->diesel_liters !== null ? (float) $report->diesel_liters : 0.0,
                'signature_driller' => trim((string) ($report->driller_name ?? '')),
                'signature_supervisor' => trim((string) ($report->supervisor_name ?? '')),
                'signature_client' => $clientSignature,
            ],
            'drilling_runs' => $drillingRuns,
            'casings' => $casings,
            'activities' => array_values($activitiesByKey),
            'comments' => trim((string) ($report->shift_comments ?? '')),
            'lost_equipment_notes' => trim((string) ($report->lost_equipment_notes ?? '')),
            'crew' => $crew,
            'gyro' => [
                'surveys' => $gyroSurveys,
                'spt' => $gyroSpt,
            ],
            'bit_usages' => $bitUsages,
            'additives' => $additives,
        ];
    }

    /**
     * @return list<string>
     */
    private function splitLines(?string $text): array
    {
        if (! filled($text)) {
            return [];
        }

        $lines = preg_split('/\r\n|\r|\n/', trim((string) $text)) ?: [];

        return array_values(array_filter(array_map('trim', $lines), fn (string $line): bool => $line !== ''));
    }
}
