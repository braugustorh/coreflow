<?php

namespace Tests\Feature\DrillFlow;

use App\Filament\DrillFlow\Pages\Dashboard as DrillFlowDashboard;
use App\Filament\DrillFlow\Resources\DfDrillHoles\Pages\ViewDfDrillHole;
use App\Filament\DrillFlow\Resources\DfDrillHoles\RelationManagers\DrillingRunsRelationManager;
use App\Filament\DrillFlow\Resources\DfDrillHoles\Widgets\DfDrillHoleStatsWidget;
use App\Filament\DrillFlow\Widgets\ActivityHoursDistributionChart;
use App\Filament\DrillFlow\Widgets\DailyDrillingProgressChart;
use App\Filament\DrillFlow\Widgets\DrillFlowOverviewWidget;
use App\Filament\DrillFlow\Widgets\PendingValidationReportsWidget;
use App\Models\DrillFlow\Activity;
use App\Models\DrillFlow\Consumable;
use App\Models\DrillFlow\Contractor;
use App\Models\DrillFlow\DfDrillHole;
use App\Models\DrillFlow\Machine;
use App\Models\DrillFlow\ShiftDrillingRun;
use App\Models\DrillFlow\ShiftReport;
use App\Models\Proyecto;
use App\Models\Sede;
use App\Models\User;
use App\Services\DrillFlow\DrillFlowExportService;
use App\Services\DrillFlow\DrillFlowMetricsService;
use App\Services\DrillFlow\ShiftReportValidationService;
use Database\Seeders\DrillFlowCatalogsSeeder;
use Database\Seeders\DrillFlowRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

class DrillFlowTrackingAndKpisTest extends TestCase
{
    use RefreshDatabase;

    private Sede $sede;

    private Proyecto $proyectoA;

    private Proyecto $proyectoB;

    private Contractor $contractorA;

    private Contractor $contractorB;

    private User $geologo;

    private User $contractorUserA;

    private Machine $machineA;

    private Machine $machineB;

    private Activity $actDrilling;

    private Activity $actStandby;

    private Activity $actTravel;

    private Consumable $starGel;

    private Consumable $amcGel;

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

        $this->proyectoA = Proyecto::create([
            'nombre' => 'San Miguel',
            'code' => 'SM',
            'sede_id' => $this->sede->id,
        ]);

        $this->proyectoB = Proyecto::create([
            'nombre' => 'El Limón',
            'code' => 'ELM',
            'sede_id' => $this->sede->id,
        ]);

        $this->contractorA = Contractor::create(['name' => 'CANMEX', 'code' => 'CMX']);
        $this->contractorB = Contractor::create(['name' => 'Major Drilling', 'code' => 'MD']);

        $this->geologo = User::factory()->create([
            'code' => 'GEO',
            'user' => 'geologo.df',
            'name' => 'Geólogo Seguimiento',
            'sede_id' => $this->sede->id,
            'can_access_coreflow' => true,
            'can_access_drillflow' => true,
            'df_all_projects' => true,
        ]);
        $this->geologo->assignRole('DF Geologo');

        $this->contractorUserA = User::factory()->create([
            'user' => 'CMX.ops',
            'name' => 'Operador CANMEX',
            'contractor_id' => $this->contractorA->id,
            'can_access_drillflow' => true,
        ]);
        $this->contractorUserA->assignRole('DF Contratista');
        $this->contractorUserA->drillFlowProyectos()->sync([$this->proyectoA->id]);

        $this->machineA = Machine::create([
            'contractor_id' => $this->contractorA->id,
            'identifier' => '712',
            'model' => 'LF90',
        ]);

        $this->machineB = Machine::create([
            'contractor_id' => $this->contractorB->id,
            'identifier' => 'MD-01',
            'model' => 'CS14',
        ]);

        $this->actDrilling = Activity::where('code', 'DRI')->firstOrFail();
        $this->actStandby = Activity::where('code', 'STB')->firstOrFail();
        $this->actTravel = Activity::where('code', 'TRA')->firstOrFail();
        $this->starGel = Consumable::where('code', 'MSGP')->firstOrFail();
        $this->amcGel = Consumable::where('code', 'AGEL')->firstOrFail();
    }

    public function test_hole_metrics_do_not_double_count_multi_run_shifts_and_ignore_draft_or_rejected(): void
    {
        $validation = app(ShiftReportValidationService::class);
        $metrics = app(DrillFlowMetricsService::class);

        $hole = DfDrillHole::create([
            'contractor_id' => $this->contractorA->id,
            'sede_id' => $this->sede->id,
            'proyecto_id' => $this->proyectoA->id,
            'nombre_barreno' => 'ML25-1189D',
            'planned_depth' => 100.00,
        ]);

        // Turno 1 (DIA - Validado): 0 -> 15.85 m, 750 gal (2.839 m3), 240 L diesel, 8h DRI + 4h STB + 2h TRA, 15 StarGel
        $day = ShiftReport::create([
            'contractor_id' => $this->contractorA->id,
            'sede_id' => $this->sede->id,
            'proyecto_id' => $this->proyectoA->id,
            'machine_id' => $this->machineA->id,
            'report_date' => '2025-10-02',
            'shift' => ShiftReport::SHIFT_DIA,
            'dip' => -64,
            'azimuth' => 91,
            'flowmeter_start_gal' => 256853,
            'flowmeter_end_gal' => 257603,
            'diesel_liters' => 240,
            'created_by' => $this->contractorUserA->id,
        ]);
        $day->drillingRuns()->create([
            'df_drill_hole_id' => $hole->id,
            'run_type' => ShiftDrillingRun::TYPE_DIAMANTE,
            'diameter' => 'PQ',
            'from_depth' => 0,
            'to_depth' => 15.85,
        ]);
        $day->activities()->create(['activity_id' => $this->actDrilling->id, 'hours' => 8]);
        $day->activities()->create(['activity_id' => $this->actStandby->id, 'hours' => 4]);
        $day->activities()->create(['activity_id' => $this->actTravel->id, 'hours' => 2]);
        $day->consumables()->create(['consumable_id' => $this->starGel->id, 'quantity' => 15]);
        $validation->submit($day);
        $validation->approve($day, $this->geologo);

        // Turno 2 (NOCHE - Enviado): DOS corridas (DIAMANTE 15.85->26.35 + CASING 0->15) sobre el MISMO barreno
        // Agua 985 gal (3.729 m3), 100 L diesel, 9h DRI + 3h STB, 24 AMC GEL -> NO debe duplicar nada!
        $night = ShiftReport::create([
            'contractor_id' => $this->contractorA->id,
            'sede_id' => $this->sede->id,
            'proyecto_id' => $this->proyectoA->id,
            'machine_id' => $this->machineA->id,
            'report_date' => '2025-10-02',
            'shift' => ShiftReport::SHIFT_NOCHE,
            'dip' => -64,
            'azimuth' => 91,
            'flowmeter_start_gal' => 257603,
            'flowmeter_end_gal' => 258588,
            'diesel_liters' => 100,
            'created_by' => $this->contractorUserA->id,
        ]);
        $night->drillingRuns()->create([
            'df_drill_hole_id' => $hole->id,
            'run_type' => ShiftDrillingRun::TYPE_DIAMANTE,
            'diameter' => 'PQ',
            'from_depth' => 15.85,
            'to_depth' => 26.35,
        ]);
        $night->drillingRuns()->create([
            'df_drill_hole_id' => $hole->id,
            'run_type' => ShiftDrillingRun::TYPE_CASING,
            'diameter' => 'PW',
            'from_depth' => 0,
            'to_depth' => 15.0,
        ]);
        $night->activities()->create(['activity_id' => $this->actDrilling->id, 'hours' => 9]);
        $night->activities()->create(['activity_id' => $this->actStandby->id, 'hours' => 3]);
        $night->consumables()->create(['consumable_id' => $this->amcGel->id, 'quantity' => 24]);
        $validation->submit($night);

        // Turno 3 (BORRADOR): NO debe contaminar ningún acumulado
        $draft = ShiftReport::create([
            'contractor_id' => $this->contractorA->id,
            'sede_id' => $this->sede->id,
            'proyecto_id' => $this->proyectoA->id,
            'machine_id' => $this->machineA->id,
            'report_date' => '2025-10-03',
            'shift' => ShiftReport::SHIFT_DIA,
            'dip' => -64,
            'azimuth' => 91,
            'flowmeter_start_gal' => 258588,
            'flowmeter_end_gal' => 260000,
            'diesel_liters' => 999,
            'status' => ShiftReport::STATUS_DRAFT,
            'created_by' => $this->contractorUserA->id,
        ]);
        $draft->drillingRuns()->create([
            'df_drill_hole_id' => $hole->id,
            'run_type' => ShiftDrillingRun::TYPE_DIAMANTE,
            'diameter' => 'PQ',
            'from_depth' => 26.35,
            'to_depth' => 50.0,
        ]);

        $hole->refresh();
        $summary = $metrics->getDrillHoleSummary($hole);

        $this->assertSame(2, $summary['shifts_count']);
        $this->assertSame(1, $summary['approved_shifts']);
        $this->assertSame(1, $summary['pending_shifts']);
        $this->assertEquals(26.35, $summary['total_meters']);
        $this->assertEquals(15.85, $summary['approved_meters']);
        $this->assertEquals(10.50, $summary['pending_meters']);
        $this->assertEquals(26.4, $summary['progress_pct']);
        // 750 + 985 = 1735 gal (NOT 750 + 985*2)
        $this->assertEquals(1735.0, $summary['water_gal']);
        $this->assertEquals(6.568, $summary['water_m3']);
        // 240 + 100 = 340 L (NOT 240 + 200 and NOT +999 draft)
        $this->assertEquals(340.0, $summary['diesel_liters']);
        $this->assertEquals(17.0, $summary['productive_hours']);
        $this->assertEquals(7.0, $summary['non_productive_hours']);
        $this->assertEquals(2.0, $summary['informative_hours']);

        $consumables = $metrics->getDrillHoleConsumablesSummary($hole);
        $this->assertCount(2, $consumables);
        $this->assertEquals(24.0, $consumables->firstWhere('code', 'AGEL')['total_quantity']);
        $this->assertEquals(15.0, $consumables->firstWhere('code', 'MSGP')['total_quantity']);
    }

    public function test_dashboard_filters_widgets_hole_dossier_and_excel_exports(): void
    {
        $validation = app(ShiftReportValidationService::class);
        $metrics = app(DrillFlowMetricsService::class);
        $exporter = app(DrillFlowExportService::class);

        $holeA = DfDrillHole::create([
            'contractor_id' => $this->contractorA->id,
            'sede_id' => $this->sede->id,
            'proyecto_id' => $this->proyectoA->id,
            'nombre_barreno' => 'ML25-A01',
            'planned_depth' => 200,
        ]);

        $holeB = DfDrillHole::create([
            'contractor_id' => $this->contractorB->id,
            'sede_id' => $this->sede->id,
            'proyecto_id' => $this->proyectoB->id,
            'nombre_barreno' => 'ML25-B01',
            'planned_depth' => 150,
        ]);

        // Reporte A (Contratista A, Proyecto A, 2025-10-05): 20 m, 200 L diésel
        $repA = ShiftReport::create([
            'contractor_id' => $this->contractorA->id,
            'sede_id' => $this->sede->id,
            'proyecto_id' => $this->proyectoA->id,
            'machine_id' => $this->machineA->id,
            'report_date' => '2025-10-05',
            'shift' => ShiftReport::SHIFT_DIA,
            'dip' => -60,
            'azimuth' => 100,
            'flowmeter_start_gal' => 1000,
            'flowmeter_end_gal' => 2000,
            'diesel_liters' => 200,
            'created_by' => $this->contractorUserA->id,
        ]);
        $repA->drillingRuns()->create([
            'df_drill_hole_id' => $holeA->id,
            'run_type' => ShiftDrillingRun::TYPE_DIAMANTE,
            'diameter' => 'HQ',
            'from_depth' => 0,
            'to_depth' => 20,
        ]);
        $repA->activities()->create(['activity_id' => $this->actDrilling->id, 'hours' => 12]);
        $repA->consumables()->create(['consumable_id' => $this->starGel->id, 'quantity' => 8]);
        $validation->submit($repA);

        // Reporte B (Contratista B, Proyecto B, 2025-10-20): 35 m, 350 L diésel
        $repB = ShiftReport::create([
            'contractor_id' => $this->contractorB->id,
            'sede_id' => $this->sede->id,
            'proyecto_id' => $this->proyectoB->id,
            'machine_id' => $this->machineB->id,
            'report_date' => '2025-10-20',
            'shift' => ShiftReport::SHIFT_DIA,
            'dip' => -70,
            'azimuth' => 120,
            'flowmeter_start_gal' => 500,
            'flowmeter_end_gal' => 1000,
            'diesel_liters' => 350,
        ]);
        $repB->drillingRuns()->create([
            'df_drill_hole_id' => $holeB->id,
            'run_type' => ShiftDrillingRun::TYPE_DIAMANTE,
            'diameter' => 'NQ',
            'from_depth' => 0,
            'to_depth' => 35,
        ]);
        $repB->activities()->create(['activity_id' => $this->actDrilling->id, 'hours' => 12]);
        $validation->submit($repB);
        $validation->approve($repB, $this->geologo);

        // 1. Filtro entre dos fechas (solo octubre 1-10 -> incluye repA, excluye repB)
        $mDate = $metrics->getPeriodDashboardMetrics($this->geologo, [
            'date_from' => '2025-10-01',
            'date_to' => '2025-10-10',
        ]);
        $this->assertEquals(20.0, $mDate['total_meters']);
        $this->assertEquals(200.0, $mDate['diesel_liters']);

        // 2. Filtro por Contratista B y Proyecto B
        $mContractorB = $metrics->getPeriodDashboardMetrics($this->geologo, [
            'contractor_id' => $this->contractorB->id,
            'proyecto_id' => $this->proyectoB->id,
        ]);
        $this->assertEquals(35.0, $mContractorB['total_meters']);
        $this->assertEquals(350.0, $mContractorB['diesel_liters']);

        // 3. Aislamiento del contratista A (aunque intente pasar contractor_id = B en filtros, solo ve lo suyo)
        $mIsolated = $metrics->getPeriodDashboardMetrics($this->contractorUserA, [
            'contractor_id' => $this->contractorB->id,
        ]);
        $this->assertEquals(20.0, $mIsolated['total_meters']);
        $this->assertEquals(200.0, $mIsolated['diesel_liters']);

        // 4. Renderizado de ViewDfDrillHole + Widgets + RelationManager para Geólogo
        Filament::setCurrentPanel(Filament::getPanel('drillflow'));
        $this->actingAs($this->geologo);

        $this->get("/drillflow/drill-holes/{$holeA->id}")
            ->assertOk()
            ->assertSee('ML25-A01')
            ->assertSee('Star-Gel Premium');

        Livewire::test(DfDrillHoleStatsWidget::class, ['record' => $holeA->fresh()])
            ->assertSuccessful()
            ->assertSee('20.00 / 200.00 m')
            ->assertSee('200.0 L');

        Livewire::test(DrillingRunsRelationManager::class, [
            'ownerRecord' => $holeA->fresh(),
            'pageClass' => ViewDfDrillHole::class,
        ])->assertSuccessful();

        // Dashboard y sus 4 widgets (orden: AccountWidget -> Card Filtros -> Estadísticas/KPIs)
        $this->get('/drillflow')
            ->assertOk()
            ->assertSeeInOrder([
                $this->geologo->name,
                'Filtros de Seguimiento',
                'Metros Perforados',
            ]);

        Livewire::test(DrillFlowDashboard::class)->assertSuccessful();
        Livewire::test(DrillFlowOverviewWidget::class)->assertSuccessful();
        Livewire::test(DailyDrillingProgressChart::class)->assertSuccessful();
        Livewire::test(ActivityHoursDistributionChart::class)->assertSuccessful();
        $this->assertTrue(PendingValidationReportsWidget::canView());
        Livewire::test(PendingValidationReportsWidget::class)
            ->assertSuccessful()
            ->assertSee('ML25-A01');

        // Contratista no ve tabla de pendientes de validación Torex
        $this->actingAs($this->contractorUserA);
        $this->assertFalse(PendingValidationReportsWidget::canView());

        // 5. Verificar generación de Excel (.xlsx) con filtros de fechas, contratista y proyecto
        $dossierSheet = $exporter->buildDrillHoleDossierSpreadsheet($holeA->fresh());
        $this->assertSame('ML25-A01', $dossierSheet->getSheetByName('Resumen Barreno')->getCell('B2')->getValue());
        $this->assertEquals(20.0, $dossierSheet->getSheetByName('Resumen Barreno')->getCell('B10')->getValue());

        $summarySheet = $exporter->buildDrillHolesSummarySpreadsheet($this->geologo, [
            'date_from' => '2025-10-15',
            'date_to' => '2025-10-25',
            'contractor_id' => $this->contractorB->id,
            'proyecto_id' => $this->proyectoB->id,
        ]);
        $this->assertSame('ML25-B01', $summarySheet->getActiveSheet()->getCell('A2')->getValue());
        $this->assertNull($summarySheet->getActiveSheet()->getCell('A3')->getValue());

        $reportsSheet = $exporter->buildShiftReportsSpreadsheet($this->geologo, [
            'date_from' => '2025-10-01',
            'date_to' => '2025-10-10',
            'contractor_id' => $this->contractorA->id,
        ]);
        $this->assertSame('ML25-A01', $reportsSheet->getActiveSheet()->getCell('G2')->getValue());
        $this->assertNull($reportsSheet->getActiveSheet()->getCell('G3')->getValue());
    }
}
