<?php

namespace Tests\Feature\DrillFlow;

use App\Filament\DrillFlow\Resources\ShiftReports\Pages\CreateShiftReport;
use App\Filament\DrillFlow\Resources\ShiftReports\Pages\EditShiftReport;
use App\Filament\DrillFlow\Resources\ShiftReports\Pages\ListShiftReports;
use App\Filament\DrillFlow\Resources\ShiftReports\Pages\ViewShiftReport;
use App\Filament\DrillFlow\Resources\ShiftReports\ShiftReportResource;
use App\Models\DrillFlow\Activity;
use App\Models\DrillFlow\Consumable;
use App\Models\DrillFlow\Contractor;
use App\Models\DrillFlow\DfDrillHole;
use App\Models\DrillFlow\Machine;
use App\Models\DrillFlow\ShiftDrillingRun;
use App\Models\DrillFlow\ShiftReport;
use App\Models\DrillHole;
use App\Models\Proyecto;
use App\Models\Sede;
use App\Models\User;
use Database\Seeders\DrillFlowCatalogsSeeder;
use Database\Seeders\DrillFlowRolesSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\TestCase;

class ShiftReportModuleTest extends TestCase
{
    use RefreshDatabase;

    private Sede $sede;

    private Proyecto $proyecto;

    private Contractor $contractorA;

    private Contractor $contractorB;

    private User $contractorUserA;

    private User $contractorUserB;

    private User $torexGeologo;

    private Machine $machineA1;

    private Machine $machineA2;

    private Activity $actDrilling;

    private Activity $actStandby;

    private Activity $actLunch;

    private Activity $actTravel;

    protected function setUp(): void
    {
        parent::setUp();

        config(['drillflow.enabled' => true]);

        $this->seed(DrillFlowRolesSeeder::class);
        $this->seed(DrillFlowCatalogsSeeder::class);

        $this->sede = Sede::create([
            'name' => 'Media Luna',
            'country' => 'MX',
            'state' => 'Guerrero',
            'city' => 'Cocula',
        ]);

        $this->proyecto = Proyecto::create([
            'nombre' => 'San Miguel',
            'code' => 'SM',
            'sede_id' => $this->sede->id,
        ]);

        $this->contractorA = Contractor::create([
            'name' => 'CANMEX Perforaciones',
            'code' => 'CMX',
            'is_active' => true,
        ]);

        $this->contractorB = Contractor::create([
            'name' => 'Major Drilling',
            'code' => 'MD',
            'is_active' => true,
        ]);

        $this->contractorUserA = User::factory()->create([
            'user' => 'CMX.captura',
            'name' => 'Capturista CANMEX',
            'contractor_id' => $this->contractorA->id,
            'can_access_drillflow' => true,
            'is_active' => true,
        ]);
        $this->contractorUserA->assignRole('DF Contratista');
        $this->contractorUserA->drillFlowProyectos()->sync([$this->proyecto->id]);

        $this->contractorUserB = User::factory()->create([
            'user' => 'MD.captura',
            'name' => 'Capturista Major',
            'contractor_id' => $this->contractorB->id,
            'can_access_drillflow' => true,
            'is_active' => true,
        ]);
        $this->contractorUserB->assignRole('DF Contratista');
        $this->contractorUserB->drillFlowProyectos()->sync([$this->proyecto->id]);

        $this->torexGeologo = User::factory()->create([
            'code' => 'GEO',
            'user' => 'geo.torex',
            'name' => 'Geólogo Torex',
            'sede_id' => $this->sede->id,
            'can_access_coreflow' => true,
            'can_access_drillflow' => true,
            'df_all_projects' => true,
            'is_active' => true,
        ]);
        $this->torexGeologo->assignRole('DF Geologo');

        $this->machineA1 = Machine::create([
            'contractor_id' => $this->contractorA->id,
            'identifier' => '712',
            'model' => 'LF90',
            'drilling_type' => 'DD',
        ]);

        $this->machineA2 = Machine::create([
            'contractor_id' => $this->contractorA->id,
            'identifier' => '718',
            'model' => 'LF90',
            'drilling_type' => 'DD',
        ]);

        $this->actDrilling = Activity::where('code', 'DRI')->firstOrFail();
        $this->actStandby = Activity::where('code', 'STB')->firstOrFail();
        $this->actLunch = Activity::where('code', 'NINGUNO')->firstOrFail();
        $this->actTravel = Activity::where('code', 'TRA')->firstOrFail();
    }

    public function test_catalogs_are_seeded_from_access_reference_tables(): void
    {
        $this->assertDatabaseHas('df_consumables', ['code' => 'MSGP', 'name' => 'Star-Gel Premium', 'category' => 'additive']);
        $this->assertDatabaseHas('df_consumables', ['code' => 'MTSH', 'name' => 'Trol-Star HV', 'category' => 'additive']);
        $this->assertDatabaseHas('df_consumables', ['code' => 'DIES', 'category' => 'fuel']);
        $this->assertDatabaseHas('df_consumables', ['code' => 'PB', 'name' => 'PQ Bit', 'category' => 'steel']);
        $this->assertDatabaseHas('df_consumables', ['code' => 'APL16', 'name' => 'Enviro Plug #16']);

        $this->assertFalse($this->actLunch->counts_toward_shift_hours);
        $this->assertFalse($this->actTravel->counts_toward_shift_hours);
        $this->assertTrue($this->actDrilling->counts_toward_shift_hours);
    }

    public function test_hole_name_normalization_and_decoupling_from_coreflow(): void
    {
        $hole = DfDrillHole::create([
            'contractor_id' => $this->contractorA->id,
            'sede_id' => $this->sede->id,
            'proyecto_id' => null,
            'nombre_barreno' => '  ml25 - 1189 d ',
            'created_by' => $this->contractorUserA->id,
        ]);

        $this->assertSame('ML25-1189D', $hole->nombre_barreno);
        $this->assertNull($hole->proyecto_id);
        $this->assertEquals(0, DrillHole::count(), 'CoreFlow drill_holes table must remain untouched.');

        // Torex can later link a CoreFlow drill hole cleanly
        $coreFlowHole = DrillHole::create([
            'nombre_barreno' => 'ML25-1189D',
            'sede_id' => $this->sede->id,
            'proyecto_id' => $this->proyecto->id,
        ]);
        $hole->update(['coreflow_drill_hole_id' => $coreFlowHole->id]);

        $this->assertSame($coreFlowHole->id, $hole->fresh()->coreflow_drill_hole_id);
    }

    public function test_hybrid_shift_hours_scheme_accepts_14h_with_lunch_travel_and_counts_only_operational_hours(): void
    {
        $hole = DfDrillHole::create([
            'contractor_id' => $this->contractorA->id,
            'sede_id' => $this->sede->id,
            'proyecto_id' => $this->proyecto->id,
            'nombre_barreno' => 'ML25-1189D',
        ]);

        $service = app(\App\Services\DrillFlow\ShiftReportValidationService::class);

        // 1. Caso CANMEX real: 11h operativas (6+5) + 1h Lunch + 2h Viaje = 14.00 h totales (esquema flexible_12_14) -> PASA
        $report = $this->createBaseDraftReport($this->machineA1, '2025-10-02', ShiftReport::SHIFT_DIA);
        $report->drillingRuns()->create([
            'df_drill_hole_id' => $hole->id,
            'run_type' => ShiftDrillingRun::TYPE_DIAMANTE,
            'diameter' => 'PQ',
            'from_depth' => 0,
            'to_depth' => 15.85,
        ]);
        $report->activities()->create(['activity_id' => $this->actDrilling->id, 'hours' => 6]);
        $report->activities()->create(['activity_id' => $this->actStandby->id, 'hours' => 5]);
        $report->activities()->create(['activity_id' => $this->actLunch->id, 'hours' => 1]);
        $report->activities()->create(['activity_id' => $this->actTravel->id, 'hours' => 2]);

        $this->assertSame([], $service->validateForSubmission($report));
        $this->assertEquals(14.0, $report->total_reported_hours);
        $this->assertEquals(11.0, $report->effective_shift_hours);
        $this->assertEquals(3.0, $report->informative_hours);

        // 2. Candado interno: 14h puras operativas (sin Viaje/Lunch) -> BLOQUEADO (operativas > 12h)
        $report->activities()->delete();
        $report->activities()->create(['activity_id' => $this->actDrilling->id, 'hours' => 10]);
        $report->activities()->create(['activity_id' => $this->actStandby->id, 'hours' => 4]);
        $report->unsetRelation('activities');

        $errorsOver12Op = $service->validateForSubmission($report);
        $this->assertStringContainsString('no pueden superar 12.00 h', implode(' ', $errorsOver12Op));

        // 3. Reporte incompleto (10h totales) -> BLOQUEADO
        $report->activities()->where('activity_id', $this->actStandby->id)->delete();
        $report->unsetRelation('activities');
        $errorsIncomplete = $service->validateForSubmission($report);
        $this->assertStringContainsString('12.00 h o 14.00 h', implode(' ', $errorsIncomplete));

        // 4. Contratista con esquema exact_12 bloquea boleta de 14h (11+1+2), pero acepta 12h (11+1)
        $this->contractorA->update(['shift_hours_scheme' => Contractor::SHIFT_HOURS_EXACT_12]);
        $report->activities()->delete();
        $report->activities()->create(['activity_id' => $this->actDrilling->id, 'hours' => 6]);
        $report->activities()->create(['activity_id' => $this->actStandby->id, 'hours' => 5]);
        $report->activities()->create(['activity_id' => $this->actLunch->id, 'hours' => 1]);
        $report->activities()->create(['activity_id' => $this->actTravel->id, 'hours' => 2]);
        $report->unsetRelation('contractor')->unsetRelation('activities');

        $errorsExact12 = $service->validateForSubmission($report);
        $this->assertStringContainsString('exactamente 12.00 h', implode(' ', $errorsExact12));

        $report->activities()->where('activity_id', $this->actTravel->id)->delete();
        $report->unsetRelation('activities');
        $this->assertSame([], $service->validateForSubmission($report));
        $this->assertEquals(12.0, $report->total_reported_hours);
        $this->assertEquals(11.0, $report->effective_shift_hours);

        // Verificar conversión automática de flujo de agua igual al Excel (750 gal -> 2.839 m3)
        $this->assertEquals(750.0, (float) $report->flowmeter_total_gal);
        $this->assertEquals(2.839, (float) $report->flowmeter_total_m3);
    }

    public function test_depth_continuity_dia_to_noche_casing_and_invalid_jumps(): void
    {
        $service = app(\App\Services\DrillFlow\ShiftReportValidationService::class);

        $hole = DfDrillHole::create([
            'contractor_id' => $this->contractorA->id,
            'sede_id' => $this->sede->id,
            'proyecto_id' => $this->proyecto->id,
            'nombre_barreno' => 'ML25-1189D',
        ]);

        // 1. Barreno nuevo intentando iniciar en 5.0m (no en 0) -> BLOQUEADO
        $badStart = $this->createBaseDraftReport($this->machineA1, '2025-10-02', ShiftReport::SHIFT_DIA);
        $badStart->drillingRuns()->create([
            'df_drill_hole_id' => $hole->id,
            'run_type' => ShiftDrillingRun::TYPE_DIAMANTE,
            'diameter' => 'PQ',
            'from_depth' => 5.0,
            'to_depth' => 15.85,
        ]);
        $badStart->activities()->create(['activity_id' => $this->actDrilling->id, 'hours' => 12]);

        $errors = $service->validateForSubmission($badStart);
        $this->assertStringContainsString('debe iniciar en 0 m', implode(' ', $errors));

        // Corregir a 0.00 -> 15.85 y enviar turno DIA
        $badStart->drillingRuns()->first()->update(['from_depth' => 0, 'to_depth' => 15.85]);
        $badStart->unsetRelation('drillingRuns');
        $service->submit($badStart);

        $this->assertEquals(15.85, (float) $hole->fresh()->current_depth);

        // 2. Turno NOCHE con traslape (14.0 -> 26.35) -> BLOQUEADO
        $night = $this->createBaseDraftReport($this->machineA1, '2025-10-02', ShiftReport::SHIFT_NOCHE);
        $nightRun = $night->drillingRuns()->create([
            'df_drill_hole_id' => $hole->id,
            'run_type' => ShiftDrillingRun::TYPE_DIAMANTE,
            'diameter' => 'PQ',
            'from_depth' => 14.0,
            'to_depth' => 26.35,
        ]);
        $night->activities()->create(['activity_id' => $this->actDrilling->id, 'hours' => 12]);

        $overlapErrors = $service->validateForSubmission($night);
        $this->assertStringContainsString('traslape', implode(' ', $overlapErrors));

        // 3. Turno NOCHE con hueco/salto (20.0 -> 26.35) -> BLOQUEADO
        $nightRun->update(['from_depth' => 20.0, 'to_depth' => 26.35]);
        $night->unsetRelation('drillingRuns');

        $gapErrors = $service->validateForSubmission($night);
        $this->assertStringContainsString('no continúa desde el último', implode(' ', $gapErrors));

        // 4. Turno NOCHE continuo (15.85 -> 26.35) + corrida de CASING (0 -> 15) -> ACEPTADO
        $nightRun->update(['from_depth' => 15.85, 'to_depth' => 26.35]);
        $night->drillingRuns()->create([
            'df_drill_hole_id' => $hole->id,
            'run_type' => ShiftDrillingRun::TYPE_CASING,
            'diameter' => 'PW',
            'from_depth' => 0,
            'to_depth' => 15,
        ]);
        $night->unsetRelation('drillingRuns');

        $service->submit($night);
        $this->assertEquals(26.35, (float) $hole->fresh()->current_depth);
    }

    public function test_prevents_duplicate_report_for_same_hole_same_day_and_shift(): void
    {
        $service = app(\App\Services\DrillFlow\ShiftReportValidationService::class);

        $hole = DfDrillHole::create([
            'contractor_id' => $this->contractorA->id,
            'sede_id' => $this->sede->id,
            'proyecto_id' => $this->proyecto->id,
            'nombre_barreno' => 'ML25-2000',
        ]);

        // Primer reporte con Máquina 712
        $report1 = $this->createBaseDraftReport($this->machineA1, '2025-10-05', ShiftReport::SHIFT_DIA);
        $report1->drillingRuns()->create([
            'df_drill_hole_id' => $hole->id,
            'run_type' => ShiftDrillingRun::TYPE_DIAMANTE,
            'diameter' => 'HQ',
            'from_depth' => 0,
            'to_depth' => 10,
        ]);
        $report1->activities()->create(['activity_id' => $this->actDrilling->id, 'hours' => 12]);
        $service->submit($report1);

        // Segundo reporte el mismo día y mismo turno para el MISMO barreno (aunque con otra máquina 718) -> BLOQUEADO
        $report2 = $this->createBaseDraftReport($this->machineA2, '2025-10-05', ShiftReport::SHIFT_DIA);
        $report2->drillingRuns()->create([
            'df_drill_hole_id' => $hole->id,
            'run_type' => ShiftDrillingRun::TYPE_DIAMANTE,
            'diameter' => 'HQ',
            'from_depth' => 10,
            'to_depth' => 20,
        ]);
        $report2->activities()->create(['activity_id' => $this->actDrilling->id, 'hours' => 12]);

        $this->expectException(ValidationException::class);
        $service->submit($report2);
    }

    public function test_full_workflow_locks_submitted_and_approved_allows_edit_on_rejected_and_isolates_contractors(): void
    {
        $hole = DfDrillHole::create([
            'contractor_id' => $this->contractorA->id,
            'sede_id' => $this->sede->id,
            'proyecto_id' => $this->proyecto->id,
            'nombre_barreno' => 'ML25-3000',
        ]);

        $consumable = Consumable::where('code', 'MSGP')->firstOrFail();

        $report = $this->createBaseDraftReport($this->machineA1, '2025-10-10', ShiftReport::SHIFT_DIA);
        $report->drillingRuns()->create([
            'df_drill_hole_id' => $hole->id,
            'run_type' => ShiftDrillingRun::TYPE_DIAMANTE,
            'diameter' => 'PQ',
            'from_depth' => 0,
            'to_depth' => 12.5,
        ]);
        $report->activities()->create(['activity_id' => $this->actDrilling->id, 'hours' => 12]);
        $report->consumables()->create(['consumable_id' => $consumable->id, 'quantity' => 10]);

        // En borrador, el contratista A puede editar y NO ve el selector de empresa (se asigna automático)
        $this->actingAs($this->contractorUserA)
            ->get("/drillflow/shift-reports/{$report->id}/edit")
            ->assertOk()
            ->assertDontSee('Empresa Contratista');

        // Aislamiento: contratista B NO puede ver ni editar reporte del contratista A
        $this->actingAs($this->contractorUserB)
            ->get("/drillflow/shift-reports/{$report->id}")
            ->assertNotFound();

        // Enviar desde EditShiftReport Livewire action
        Filament::setCurrentPanel(Filament::getPanel('drillflow'));
        $this->actingAs($this->contractorUserA);

        Livewire::test(EditShiftReport::class, ['record' => $report->getRouteKey()])
            ->callAction('submitReport')
            ->assertHasNoActionErrors();

        $report->refresh();
        $this->assertSame(ShiftReport::STATUS_SUBMITTED, $report->status);

        // Una vez enviado, contratista YA NO puede editar (403), pero puede previsualizar rápido en modal
        $this->actingAs($this->contractorUserA)
            ->get("/drillflow/shift-reports/{$report->id}/edit")
            ->assertForbidden();

        $previewModal = Livewire::test(ListShiftReports::class)
            ->mountAction(TestAction::make('previewReport')->table($report))
            ->assertActionMounted(TestAction::make('previewReport')->table($report));

        $modalHtml = (string) ($previewModal->effects['partials']['action-modals'] ?? $previewModal->html());
        $this->assertStringContainsString('Datos Generales del Turno', $modalHtml);
        $this->assertStringContainsString('ML25-3000', $modalHtml);
        $this->assertStringContainsString('Star-Gel Premium', $modalHtml);

        // Torex rechaza con motivo desde ViewShiftReport
        Filament::setCurrentPanel(Filament::getPanel('drillflow'));
        $this->actingAs($this->torexGeologo);

        Livewire::test(ViewShiftReport::class, ['record' => $report->getRouteKey()])
            ->callAction('rejectReport', data: [
                'validation_notes' => 'Verificar lectura final del medidor de flujo de agua.',
            ])
            ->assertHasNoActionErrors();

        $report->refresh();
        $this->assertSame(ShiftReport::STATUS_REJECTED, $report->status);
        $this->assertSame('Verificar lectura final del medidor de flujo de agua.', $report->validation_notes);
        $this->assertEquals(0.0, (float) $hole->fresh()->current_depth);

        // Contratista A vuelve a poder editar y ve el motivo del rechazo
        $this->actingAs($this->contractorUserA)
            ->get("/drillflow/shift-reports/{$report->id}/edit")
            ->assertOk()
            ->assertSee('Verificar lectura final del medidor de flujo de agua.');

        // Contratista A reenvía y Torex valida
        Filament::setCurrentPanel(Filament::getPanel('drillflow'));
        $this->actingAs($this->contractorUserA);

        Livewire::test(EditShiftReport::class, ['record' => $report->getRouteKey()])
            ->callAction('submitReport')
            ->assertHasNoActionErrors();

        $this->actingAs($this->torexGeologo);

        Livewire::test(ViewShiftReport::class, ['record' => $report->getRouteKey()])
            ->callAction('approveReport', data: [
                'validation_notes' => 'Datos conformes.',
            ])
            ->assertHasNoActionErrors();

        $report->refresh();
        $this->assertSame(ShiftReport::STATUS_APPROVED, $report->status);
        $this->assertEquals(12.5, (float) $hole->fresh()->current_depth);

        // Una vez validado, el contratista queda bloqueado definitivamente para editar
        $this->actingAs($this->contractorUserA)
            ->get("/drillflow/shift-reports/{$report->id}/edit")
            ->assertForbidden();

        $this->assertFalse($this->contractorUserA->can('update', $report));
        $this->assertContains($report->id, ShiftReportResource::getEloquentQuery()->pluck('id')->all());
    }

    public function test_prefills_continuity_fields_scoped_by_machine_without_confusing_concurrent_holes(): void
    {
        $service = app(\App\Services\DrillFlow\ShiftReportValidationService::class);

        $hole1 = DfDrillHole::create([
            'contractor_id' => $this->contractorA->id,
            'sede_id' => $this->sede->id,
            'proyecto_id' => $this->proyecto->id,
            'nombre_barreno' => 'ML25-1189D',
        ]);

        $hole2 = DfDrillHole::create([
            'contractor_id' => $this->contractorA->id,
            'sede_id' => $this->sede->id,
            'proyecto_id' => $this->proyecto->id,
            'nombre_barreno' => 'ML25-9999',
        ]);

        // Mismo contratista perforando 2 barrenos simultáneamente con 2 máquinas distintas el 2025-10-02 (DIA)
        $dayRig712 = $this->createBaseDraftReport($this->machineA1, '2025-10-02', ShiftReport::SHIFT_DIA);
        $dayRig712->update([
            'planilla' => 'EPO1',
            'dip' => -64,
            'azimuth' => 91,
            'flowmeter_start_gal' => 256853,
            'flowmeter_end_gal' => 257603,
            'driller_name' => 'Perforista Día',
            'shift_comments' => 'Comentario Día 712',
        ]);
        $dayRig712->drillingRuns()->create([
            'df_drill_hole_id' => $hole1->id,
            'run_type' => ShiftDrillingRun::TYPE_DIAMANTE,
            'diameter' => 'PQ',
            'from_depth' => 0,
            'to_depth' => 15.85,
        ]);
        $dayRig712->activities()->create(['activity_id' => $this->actDrilling->id, 'hours' => 12]);
        $service->submit($dayRig712);

        $dayRig718 = $this->createBaseDraftReport($this->machineA2, '2025-10-02', ShiftReport::SHIFT_DIA);
        $dayRig718->update([
            'planilla' => 'EPO9',
            'dip' => -75,
            'azimuth' => 180,
            'flowmeter_start_gal' => 10000,
            'flowmeter_end_gal' => 10500,
        ]);
        $dayRig718->drillingRuns()->create([
            'df_drill_hole_id' => $hole2->id,
            'run_type' => ShiftDrillingRun::TYPE_DIAMANTE,
            'diameter' => 'HQ',
            'from_depth' => 0,
            'to_depth' => 40.00,
        ]);
        $dayRig718->activities()->create(['activity_id' => $this->actDrilling->id, 'hours' => 12]);
        $service->submit($dayRig718);

        // Un borrador o rechazado posterior NO debe contaminar la precarga
        $rejectedRig712 = $this->createBaseDraftReport($this->machineA1, '2025-10-02', ShiftReport::SHIFT_NOCHE);
        $rejectedRig712->update([
            'planilla' => 'BAD_PLANILLA',
            'flowmeter_start_gal' => 999000,
            'flowmeter_end_gal' => 999999,
            'status' => ShiftReport::STATUS_REJECTED,
        ]);

        Filament::setCurrentPanel(Filament::getPanel('drillflow'));
        $this->actingAs($this->contractorUserA);

        // 1. Al seleccionar Máquina 712 en NOCHE del 2025-10-02 -> precarga SOLO datos de ML25-1189D
        $component = Livewire::test(CreateShiftReport::class)
            ->fillForm([
                'report_date' => '2025-10-02',
                'shift' => ShiftReport::SHIFT_NOCHE,
                'machine_id' => $this->machineA1->id,
            ]);

        $component->assertFormSet([
            'sede_id' => $this->sede->id,
            'proyecto_id' => $this->proyecto->id,
            'planilla' => 'EPO1',
            'dip' => -64.0,
            'azimuth' => 91.0,
            'flowmeter_start_gal' => 257603.0,
            'flowmeter_end_gal' => null,
            'driller_name' => null,
            'shift_comments' => null,
        ]);

        $runs712 = array_values($component->get('data.drillingRuns'));
        $this->assertCount(1, $runs712);
        $this->assertEquals($hole1->id, $runs712[0]['df_drill_hole_id']);
        $this->assertSame('PQ', $runs712[0]['diameter']);
        $this->assertEquals(15.85, (float) $runs712[0]['from_depth']);
        $this->assertNull($runs712[0]['to_depth']);

        // 2. Al cambiar a Máquina 718 en el mismo formulario -> precarga SOLO datos de ML25-9999 (sin confusión)
        $component->fillForm([
            'machine_id' => $this->machineA2->id,
        ]);

        $component->assertFormSet([
            'planilla' => 'EPO9',
            'dip' => -75.0,
            'azimuth' => 180.0,
            'flowmeter_start_gal' => 10500.0,
        ]);

        $runs718 = array_values($component->get('data.drillingRuns'));
        $this->assertCount(1, $runs718);
        $this->assertEquals($hole2->id, $runs718[0]['df_drill_hole_id']);
        $this->assertSame('HQ', $runs718[0]['diameter']);
        $this->assertEquals(40.0, (float) $runs718[0]['from_depth']);

        // 3. Encadenamiento al día siguiente: NOCHE (2025-10-02, con CASING 0->15 + DIAMANTE 15.85->26.35) -> DIA (2025-10-03)
        $rejectedRig712->delete();

        $nightRig712 = $this->createBaseDraftReport($this->machineA1, '2025-10-02', ShiftReport::SHIFT_NOCHE);
        $nightRig712->update([
            'planilla' => 'EPO1',
            'dip' => -64,
            'azimuth' => 91,
            'flowmeter_start_gal' => 257603,
            'flowmeter_end_gal' => 258588,
        ]);
        $nightRig712->drillingRuns()->create([
            'df_drill_hole_id' => $hole1->id,
            'run_type' => ShiftDrillingRun::TYPE_DIAMANTE,
            'diameter' => 'PQ',
            'from_depth' => 15.85,
            'to_depth' => 26.35,
        ]);
        $nightRig712->drillingRuns()->create([
            'df_drill_hole_id' => $hole1->id,
            'run_type' => ShiftDrillingRun::TYPE_CASING,
            'diameter' => 'PW',
            'from_depth' => 0,
            'to_depth' => 15,
        ]);
        $nightRig712->activities()->create(['activity_id' => $this->actDrilling->id, 'hours' => 12]);
        $service->submit($nightRig712);

        // 4. Turno DIA 2025-10-03 de puro Standby (sin corridas) -> NOCHE 2025-10-03 debe conservar barreno 26.35m y flujo 258610
        $standbyDay = $this->createBaseDraftReport($this->machineA1, '2025-10-03', ShiftReport::SHIFT_DIA);
        $standbyDay->update([
            'planilla' => 'EPO1',
            'dip' => -64,
            'azimuth' => 91,
            'flowmeter_start_gal' => 258588,
            'flowmeter_end_gal' => 258610,
        ]);
        $standbyDay->activities()->create(['activity_id' => $this->actStandby->id, 'hours' => 12]);
        $service->submit($standbyDay);

        $nextNightComponent = Livewire::test(CreateShiftReport::class)
            ->fillForm([
                'report_date' => '2025-10-03',
                'shift' => ShiftReport::SHIFT_NOCHE,
                'machine_id' => $this->machineA1->id,
            ]);

        $nextNightComponent->assertFormSet([
            'flowmeter_start_gal' => 258610.0,
            'planilla' => 'EPO1',
        ]);

        $nextRuns = array_values($nextNightComponent->get('data.drillingRuns'));
        $this->assertEquals($hole1->id, $nextRuns[0]['df_drill_hole_id']);
        $this->assertEquals(26.35, (float) $nextRuns[0]['from_depth']);
    }

    protected function createBaseDraftReport(Machine $machine, string $date, string $shift): ShiftReport
    {
        return ShiftReport::create([
            'contractor_id' => $machine->contractor_id,
            'sede_id' => $this->sede->id,
            'proyecto_id' => $this->proyecto->id,
            'machine_id' => $machine->id,
            'report_date' => $date,
            'shift' => $shift,
            'planilla' => 'EPO1',
            'dip' => -64,
            'azimuth' => 91,
            'flowmeter_start_gal' => 256853,
            'flowmeter_end_gal' => 257603,
            'diesel_liters' => 240,
            'status' => ShiftReport::STATUS_DRAFT,
            'created_by' => $this->contractorUserA->id,
        ]);
    }
}
