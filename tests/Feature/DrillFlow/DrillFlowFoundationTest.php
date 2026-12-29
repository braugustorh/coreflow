<?php

namespace Tests\Feature\DrillFlow;

use App\Filament\DrillFlow\Pages\Dashboard as DrillFlowDashboard;
use App\Filament\DrillFlow\Resources\Contractors\ContractorResource;
use App\Filament\DrillFlow\Resources\Users\DrillFlowUserResource;
use App\Filament\DrillFlow\Resources\Users\Pages\EditDrillFlowUser;
use App\Filament\DrillFlow\Resources\Users\Pages\ListDrillFlowUsers;
use App\Filament\DrillFlow\Widgets\DrillFlowOverviewWidget;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\UserResource;
use App\Models\DrillFlow\Contractor;
use App\Models\DrillHole;
use App\Models\Proyecto;
use App\Models\Sede;
use App\Models\User;
use Database\Seeders\DrillFlowRolesSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DrillFlowFoundationTest extends TestCase
{
    use RefreshDatabase;

    private Sede $sede;

    private Proyecto $proyectoA;

    private Proyecto $proyectoB;

    private Contractor $contractor;

    protected function setUp(): void
    {
        parent::setUp();

        config(['drillflow.enabled' => true]);

        // CoreFlow base roles & permissions used in cross-panel tests
        foreach (['ViewAny:User', 'View:User', 'Update:User', 'ViewAny:Role', 'View:Role'] as $perm) {
            Permission::firstOrCreate(['name' => $perm, 'guard_name' => 'web']);
        }

        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        Role::firstOrCreate(['name' => 'Geologo', 'guard_name' => 'web']);

        $visor = Role::firstOrCreate(['name' => 'Visor', 'guard_name' => 'web']);
        $visor->syncPermissions(['ViewAny:User', 'ViewAny:Role']);

        $adminCoreFlow = Role::firstOrCreate(['name' => 'Admin CoreFlow', 'guard_name' => 'web']);
        $adminCoreFlow->syncPermissions(['ViewAny:User', 'View:User', 'Update:User', 'ViewAny:Role', 'View:Role']);

        $this->seed(DrillFlowRolesSeeder::class);

        $this->sede = Sede::create([
            'name' => 'Media Luna',
            'country' => 'Mexico',
            'state' => 'Guerrero',
            'city' => 'Cocula',
        ]);

        $this->proyectoA = Proyecto::create([
            'nombre' => 'Morelos Norte',
            'code' => 'MN',
            'sede_id' => $this->sede->id,
        ]);

        $this->proyectoB = Proyecto::create([
            'nombre' => 'El Limón Sur',
            'code' => 'ELS',
            'sede_id' => $this->sede->id,
        ]);

        $this->contractor = Contractor::create([
            'name' => 'Major Drilling',
            'code' => 'md',
            'contact_name' => 'Juan Pérez',
            'contact_email' => 'juan@majordrilling.test',
            'is_active' => true,
        ]);

        DrillHole::create([
            'nombre_barreno' => 'DF-TEST-01',
            'sede_id' => $this->sede->id,
            'proyecto_id' => $this->proyectoA->id,
            'is_historical' => false,
        ]);
    }

    public function test_contractor_cannot_access_coreflow_and_is_isolated_to_drillflow(): void
    {
        $contractorUser = User::factory()->create([
            'user' => 'MD.jperez',
            'name' => 'Juan Pérez Contratista',
            'contractor_id' => $this->contractor->id,
            'can_access_coreflow' => true,
            'can_access_drillflow' => true,
            'df_all_projects' => true,
            'is_active' => true,
        ]);
        $contractorUser->assignRole('DF Contratista');
        $contractorUser->drillFlowProyectos()->sync([$this->proyectoA->id]);

        $contractorUser->refresh();

        // Hook saving enforces isolation flags
        $this->assertFalse($contractorUser->can_access_coreflow);
        $this->assertFalse($contractorUser->df_all_projects);
        $this->assertTrue($contractorUser->isContractor());
        $this->assertSame('MD', $this->contractor->code);
        $this->assertEquals([$this->proyectoA->id], $contractorUser->accessibleDrillFlowProyectoIds()->all());

        // Cannot access CoreFlow (/admin)
        $this->actingAs($contractorUser)
            ->get('/admin')
            ->assertForbidden();

        // Can access DrillFlow (/drillflow) without seeing "Ir a CoreFlow"
        $this->actingAs($contractorUser)
            ->get('/drillflow')
            ->assertOk()
            ->assertDontSee('Ir a CoreFlow');
    }

    public function test_coreflow_only_user_can_access_admin_and_cannot_access_drillflow(): void
    {
        $coreFlowUser = User::factory()->create([
            'code' => 'GEO',
            'user' => 'geo.core',
            'name' => 'Geólogo CoreFlow',
            'sede_id' => $this->sede->id,
            'can_access_coreflow' => true,
            'can_access_drillflow' => false,
            'is_active' => true,
        ]);
        $coreFlowUser->assignRole('Geologo');

        $this->actingAs($coreFlowUser)
            ->get('/admin')
            ->assertOk()
            ->assertDontSee('Ir a DrillFlow');

        $this->actingAs($coreFlowUser)
            ->get('/drillflow')
            ->assertForbidden();
    }

    public function test_shared_torex_user_can_incorporate_and_preserve_cross_panel_roles(): void
    {
        $superAdmin = User::factory()->create([
            'code' => 'ADM',
            'user' => 'super.admin',
            'name' => 'Super Admin',
            'sede_id' => $this->sede->id,
            'can_access_coreflow' => true,
            'can_access_drillflow' => true,
            'df_all_projects' => true,
        ]);
        $superAdmin->assignRole('super_admin');

        $dfAdmin = User::factory()->create([
            'code' => 'DFA',
            'user' => 'df.admin',
            'name' => 'DrillFlow Admin',
            'sede_id' => $this->sede->id,
            'can_access_coreflow' => false,
            'can_access_drillflow' => true,
            'df_all_projects' => true,
        ]);
        $dfAdmin->assignRole('DF Admin');

        $originalHash = Hash::make('TorexPass123');
        $sharedUser = User::factory()->create([
            'code' => 'TOR',
            'user' => 'torex.shared',
            'name' => 'Colaborador Torex Compartido',
            'password' => $originalHash,
            'sede_id' => $this->sede->id,
            'can_access_coreflow' => true,
            'can_access_drillflow' => false,
            'is_active' => true,
        ]);
        $sharedUser->assignRole('Geologo');

        $dfGeologoRole = Role::where('name', 'DF Geologo')->firstOrFail();
        $dfConsultaRole = Role::where('name', 'DF Consulta')->firstOrFail();
        $visorRole = Role::where('name', 'Visor')->firstOrFail();

        // 1. Incorporar colaborador Torex existente desde ListDrillFlowUsers sin alterar contraseña ni rol CoreFlow
        Filament::setCurrentPanel(Filament::getPanel('drillflow'));
        $this->actingAs($dfAdmin);

        Livewire::test(ListDrillFlowUsers::class)
            ->callAction('incorporateTorexUser', data: [
                'user_id' => $sharedUser->id,
                'role_ids' => [$dfGeologoRole->id],
                'df_all_projects' => false,
                'proyecto_ids' => [$this->proyectoA->id],
            ])
            ->assertHasNoActionErrors();

        $sharedUser->refresh();
        $this->assertTrue($sharedUser->can_access_drillflow);
        $this->assertTrue($sharedUser->can_access_coreflow);
        $this->assertSame($originalHash, $sharedUser->password);
        $this->assertTrue($sharedUser->hasRole('Geologo'));
        $this->assertTrue($sharedUser->hasRole('DF Geologo'));
        $this->assertEquals([$this->proyectoA->id], $sharedUser->accessibleDrillFlowProyectoIds()->all());

        // Puede entrar a ambos paneles y ve ambos switchers (simulando boot limpio de cada panel por request HTTP)
        $this->actingAs($sharedUser)
            ->get('/admin')
            ->assertOk()
            ->assertSee('Ir a DrillFlow');

        Filament::setCurrentPanel(Filament::getPanel('drillflow'));
        Filament::getPanel('drillflow')->boot();

        $this->actingAs($sharedUser)
            ->get('/drillflow')
            ->assertOk()
            ->assertSee('Ir a CoreFlow');

        // 2. Editar roles en CoreFlow (EditUser): cambia Geologo -> Visor y conserva DF Geologo intacto
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        $this->actingAs($superAdmin);

        Livewire::test(EditUser::class, ['record' => $sharedUser->getRouteKey()])
            ->fillForm([
                'roles' => [$visorRole->id],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $sharedUser->refresh();
        $this->assertTrue($sharedUser->hasRole('Visor'));
        $this->assertFalse($sharedUser->hasRole('Geologo'));
        $this->assertTrue($sharedUser->hasRole('DF Geologo'));

        // 3. Editar roles en DrillFlow (EditDrillFlowUser): cambia DF Geologo -> DF Consulta y conserva Visor intacto
        Filament::setCurrentPanel(Filament::getPanel('drillflow'));
        $this->actingAs($dfAdmin);

        Livewire::test(EditDrillFlowUser::class, ['record' => $sharedUser->getRouteKey()])
            ->fillForm([
                'roles' => [$dfConsultaRole->id],
            ])
            ->call('save')
            ->assertHasNoFormErrors();

        $sharedUser->refresh();
        $this->assertTrue($sharedUser->hasRole('Visor'));
        $this->assertTrue($sharedUser->hasRole('DF Consulta'));
        $this->assertFalse($sharedUser->hasRole('DF Geologo'));
    }

    public function test_revoking_drillflow_access_keeps_shared_torex_in_coreflow_and_deactivates_contractor(): void
    {
        $dfAdmin = User::factory()->create([
            'code' => 'DFA',
            'user' => 'df.admin2',
            'name' => 'DrillFlow Admin',
            'sede_id' => $this->sede->id,
            'can_access_coreflow' => false,
            'can_access_drillflow' => true,
            'df_all_projects' => true,
        ]);
        $dfAdmin->assignRole('DF Admin');

        $sharedTorex = User::factory()->create([
            'code' => 'SHD',
            'user' => 'torex.revoke',
            'name' => 'Torex Compartido',
            'sede_id' => $this->sede->id,
            'can_access_coreflow' => true,
            'can_access_drillflow' => true,
            'df_all_projects' => true,
            'is_active' => true,
        ]);
        $sharedTorex->assignRole(['Visor', 'DF Geologo']);

        $contractorUser = User::factory()->create([
            'user' => 'MD.operador',
            'name' => 'Operador Contratista',
            'contractor_id' => $this->contractor->id,
            'can_access_drillflow' => true,
            'is_active' => true,
        ]);
        $contractorUser->assignRole('DF Capturista');

        Filament::setCurrentPanel(Filament::getPanel('drillflow'));
        $this->actingAs($dfAdmin);

        // Retirar acceso a usuario Torex compartido
        Livewire::test(ListDrillFlowUsers::class)
            ->callTableAction('revokeDrillFlowAccess', $sharedTorex)
            ->assertHasNoTableActionErrors();

        $sharedTorex->refresh();
        $this->assertFalse($sharedTorex->can_access_drillflow);
        $this->assertFalse($sharedTorex->df_all_projects);
        $this->assertTrue($sharedTorex->is_active);
        $this->assertTrue($sharedTorex->can_access_coreflow);
        $this->assertFalse($sharedTorex->hasRole('DF Geologo'));
        $this->assertTrue($sharedTorex->hasRole('Visor'));

        $this->actingAs($sharedTorex)
            ->get('/drillflow')
            ->assertForbidden();

        $this->actingAs($sharedTorex)
            ->get('/admin')
            ->assertOk();

        // Retirar acceso a usuario contratista exclusivo -> desactiva la cuenta
        Filament::setCurrentPanel(Filament::getPanel('drillflow'));
        $this->actingAs($dfAdmin);

        Livewire::test(ListDrillFlowUsers::class)
            ->callTableAction('revokeDrillFlowAccess', $contractorUser)
            ->assertHasNoTableActionErrors();

        $contractorUser->refresh();
        $this->assertFalse($contractorUser->can_access_drillflow);
        $this->assertFalse($contractorUser->is_active);

        $this->actingAs($contractorUser)
            ->get('/drillflow')
            ->assertForbidden();
    }

    public function test_drillflow_returns_404_when_disabled(): void
    {
        config(['drillflow.enabled' => false]);

        $superAdmin = User::factory()->create([
            'code' => 'SUP',
            'user' => 'super.disabled',
            'name' => 'Super Admin',
            'can_access_coreflow' => true,
            'can_access_drillflow' => true,
        ]);
        $superAdmin->assignRole('super_admin');

        $this->get('/drillflow')->assertNotFound();
        $this->get('/drillflow/login')->assertNotFound();

        $this->actingAs($superAdmin)
            ->get('/drillflow')
            ->assertNotFound();

        $this->actingAs($superAdmin)
            ->get('/admin')
            ->assertOk()
            ->assertDontSee('Ir a DrillFlow');
    }

    public function test_drillflow_admin_resources_shield_restrictions_and_coreflow_user_filter(): void
    {
        $superAdmin = User::factory()->create([
            'code' => 'SAD',
            'user' => 'super.panel',
            'name' => 'Super Panel',
            'can_access_coreflow' => true,
            'can_access_drillflow' => true,
        ]);
        $superAdmin->assignRole('super_admin');

        $dfAdmin = User::factory()->create([
            'code' => 'DFA',
            'user' => 'df.admin.gov',
            'name' => 'DF Admin',
            'can_access_coreflow' => false,
            'can_access_drillflow' => true,
        ]);
        $dfAdmin->assignRole('DF Admin');

        $sharedAdminCoreFlow = User::factory()->create([
            'code' => 'SAC',
            'user' => 'shared.core.admin',
            'name' => 'Shared Core Admin',
            'can_access_coreflow' => true,
            'can_access_drillflow' => true,
        ]);
        $sharedAdminCoreFlow->assignRole(['Admin CoreFlow', 'DF Consulta']);

        $contractorUser = User::factory()->create([
            'user' => 'MD.gov',
            'name' => 'Contractor Gov',
            'contractor_id' => $this->contractor->id,
            'can_access_drillflow' => true,
        ]);
        $contractorUser->assignRole('DF Contratista');
        $contractorUser->drillFlowProyectos()->sync([$this->proyectoA->id]);

        // CoreFlow UserResource query excludes contractors and non-CoreFlow users
        $coreFlowIds = UserResource::getEloquentQuery()->pluck('id')->all();
        $this->assertContains($superAdmin->id, $coreFlowIds);
        $this->assertContains($sharedAdminCoreFlow->id, $coreFlowIds);
        $this->assertNotContains($contractorUser->id, $coreFlowIds);
        $this->assertNotContains($dfAdmin->id, $coreFlowIds);

        // DF Admin accesses Contractors and DrillFlow Users, but NOT Shield Roles
        $this->actingAs($dfAdmin)
            ->get('/drillflow/contractors')
            ->assertOk();

        $this->actingAs($dfAdmin)
            ->get('/drillflow/users')
            ->assertOk();

        $this->actingAs($dfAdmin)
            ->get('/drillflow/shield/roles')
            ->assertForbidden();

        // Even a shared Admin CoreFlow + DF Consulta user cannot access Contractors, DrillFlow Users, or Shield inside DrillFlow
        $this->actingAs($sharedAdminCoreFlow)
            ->get('/drillflow/contractors')
            ->assertForbidden();

        $this->actingAs($sharedAdminCoreFlow)
            ->get('/drillflow/users')
            ->assertForbidden();

        $this->actingAs($sharedAdminCoreFlow)
            ->get('/drillflow/shield/roles')
            ->assertForbidden();

        // Contractor cannot access admin resources inside DrillFlow
        $this->actingAs($contractorUser)
            ->get('/drillflow/contractors')
            ->assertForbidden();

        $this->actingAs($contractorUser)
            ->get('/drillflow/users')
            ->assertForbidden();

        // Only super_admin accesses Shield inside DrillFlow
        $this->actingAs($superAdmin)
            ->get('/drillflow/shield/roles')
            ->assertOk();

        // Dashboard & overview widget render for both Torex and Contractor
        Filament::setCurrentPanel(Filament::getPanel('drillflow'));
        $this->actingAs($contractorUser);
        Livewire::test(DrillFlowDashboard::class)->assertSuccessful();
        Livewire::test(DrillFlowOverviewWidget::class)
            ->assertSuccessful()
            ->assertSee('Major Drilling');
        $this->assertFalse(ContractorResource::canViewAny());
        $this->assertFalse(DrillFlowUserResource::canViewAny());
    }
}
