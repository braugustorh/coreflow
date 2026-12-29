<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\DrillFlow\Contractor;
use App\Models\DrillFlow\Machine;
use App\Models\Proyecto;
use App\Models\Sede;
use App\Models\User;
use Database\Seeders\DrillFlowCatalogsSeeder;
use Database\Seeders\DrillFlowRolesSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\PermissionRegistrar;

class DrillFlowSeedStagingCommand extends Command
{
    /**
     * Allowed application environments where this command may execute.
     *
     * @var list<string>
     */
    private const ALLOWED_ENVIRONMENTS = ['local', 'staging', 'testing', 'development'];

    /**
     * Test usernames managed exclusively by this command.
     *
     * @var list<string>
     */
    private const TEST_USERNAMES = [
        'df.superadmin',
        'df.admin',
        'torex.geo',
        'MD.contratista',
        'MD.capturista',
    ];

    private const TEST_CONTRACTOR_CODE = 'MD';

    private const TEST_MACHINE_IDENTIFIER = 'DD-712';

    /**
     * Distrito base y proyectos de Media Luna requeridos para pruebas.
     *
     * @var list<array{code: string, nombre: string}>
     */
    private const MEDIA_LUNA_PROYECTOS = [
        ['code' => 'MLE', 'nombre' => 'Media Luna East'],
        ['code' => 'MLW', 'nombre' => 'Media Luna West'],
        ['code' => 'TDS', 'nombre' => 'Todos Santos'],
        ['code' => 'NJO', 'nombre' => 'Naranjo'],
        ['code' => 'ATZ', 'nombre' => 'Atzcala'],
    ];

    protected $signature = 'drillflow:seed-staging
        {--password= : Contraseña para las cuentas de prueba (mín. 8 caracteres; si se omite se genera una aleatoria)}
        {--with-super-admin : Crea también una cuenta super_admin de pruebas (df.superadmin)}
        {--cleanup : Elimina únicamente los datos de prueba creados por este comando}';

    protected $description = 'Prepara roles, catálogos y datos de prueba de DrillFlow para entornos de staging (bloqueado en producción).';

    public function handle(): int
    {
        if (! app()->environment(self::ALLOWED_ENVIRONMENTS)) {
            $this->error(sprintf(
                'Comando bloqueado por seguridad en el entorno "%s". Solo puede ejecutarse en: %s.',
                app()->environment(),
                implode(', ', self::ALLOWED_ENVIRONMENTS),
            ));
            $this->line('En Laravel Cloud, asegúrate de que tu entorno de pruebas tenga APP_ENV=staging.');

            return self::FAILURE;
        }

        if ($this->option('cleanup')) {
            return $this->handleCleanup();
        }

        $password = $this->resolvePassword();
        if ($password === null) {
            return self::FAILURE;
        }

        $this->info('1/4 Ejecutando seeders de roles y catálogos de DrillFlow...');
        $this->call(DrillFlowRolesSeeder::class);
        $this->call(DrillFlowCatalogsSeeder::class);

        $this->info('2/4 Asegurando distrito Media Luna y sus proyectos...');

        $summaryRows = [];
        $seededProjectCodes = [];

        DB::transaction(function () use ($password, &$summaryRows, &$seededProjectCodes): void {
            $mediaLuna = Sede::query()->updateOrCreate(
                ['name' => 'Media Luna'],
                [
                    'country' => 'MX',
                    'state' => 'Guerrero',
                    'city' => 'Cocúla',
                ],
            );

            foreach (self::MEDIA_LUNA_PROYECTOS as $proyectoData) {
                $proyecto = Proyecto::query()->updateOrCreate(
                    ['code' => $proyectoData['code']],
                    [
                        'nombre' => $proyectoData['nombre'],
                        'sede_id' => $mediaLuna->id,
                    ],
                );
                $seededProjectCodes[] = "{$proyecto->code} ({$proyecto->nombre})";
            }

            $sedeId = $mediaLuna->id;
            $proyectoIds = Proyecto::query()->pluck('id')->all();

            $this->info('3/4 Creando/actualizando contratista, máquina y usuarios de prueba...');

            if ($this->option('with-super-admin')) {
                $superAdmin = User::query()->updateOrCreate(
                    ['user' => 'df.superadmin'],
                    [
                        'name' => 'Super Admin DrillFlow (Pruebas)',
                        'email' => 'df.superadmin@pruebas.local',
                        'password' => $password,
                        'email_verified_at' => now(),
                        'sede_id' => $sedeId,
                        'contractor_id' => null,
                        'is_active' => true,
                        'can_access_coreflow' => true,
                        'can_access_drillflow' => true,
                        'df_all_projects' => true,
                    ],
                );
                $superAdmin->syncRoles([config('filament-shield.super_admin.name', 'super_admin')]);
                $summaryRows[] = ['Super Admin', $superAdmin->user, $superAdmin->email, 'super_admin', 'Torex (Todos)'];
            }

            $dfAdmin = User::query()->updateOrCreate(
                ['user' => 'df.admin'],
                [
                    'name' => 'Admin DrillFlow (Pruebas)',
                    'email' => 'df.admin@pruebas.local',
                    'password' => $password,
                    'email_verified_at' => now(),
                    'sede_id' => $sedeId,
                    'contractor_id' => null,
                    'is_active' => true,
                    'can_access_coreflow' => false,
                    'can_access_drillflow' => true,
                    'df_all_projects' => true,
                ],
            );
            $dfAdmin->syncRoles(['DF Admin']);
            $summaryRows[] = ['Admin DrillFlow', $dfAdmin->user, $dfAdmin->email, 'DF Admin', 'Torex (Todos)'];

            $torexUser = User::query()->updateOrCreate(
                ['user' => 'torex.geo'],
                [
                    'name' => 'Geólogo Torex (Pruebas)',
                    'email' => 'torex.geo@pruebas.local',
                    'password' => $password,
                    'email_verified_at' => now(),
                    'sede_id' => $sedeId,
                    'contractor_id' => null,
                    'is_active' => true,
                    'can_access_coreflow' => true,
                    'can_access_drillflow' => true,
                    'df_all_projects' => true,
                ],
            );
            $torexUser->syncRoles(['DF Geologo']);
            $summaryRows[] = ['Torex (Geólogo)', $torexUser->user, $torexUser->email, 'DF Geologo', 'Torex (Todos)'];

            $contractor = Contractor::query()->updateOrCreate(
                ['code' => self::TEST_CONTRACTOR_CODE],
                [
                    'name' => 'Major Drilling (Pruebas)',
                    'contact_name' => 'Supervisor Pruebas',
                    'contact_email' => 'contacto.md@pruebas.local',
                    'shift_hours_scheme' => Contractor::SHIFT_HOURS_FLEXIBLE,
                    'is_active' => true,
                ],
            );

            Machine::query()->updateOrCreate(
                [
                    'contractor_id' => $contractor->id,
                    'identifier' => self::TEST_MACHINE_IDENTIFIER,
                ],
                [
                    'model' => 'Boart Longyear LF90',
                    'drilling_type' => 'DD',
                    'is_active' => true,
                ],
            );

            $contractorUser = User::query()->updateOrCreate(
                ['user' => 'MD.contratista'],
                [
                    'name' => 'Contratista MD (Pruebas)',
                    'email' => 'md.contratista@pruebas.local',
                    'password' => $password,
                    'email_verified_at' => now(),
                    'sede_id' => null,
                    'contractor_id' => $contractor->id,
                    'is_active' => true,
                    'can_access_drillflow' => true,
                ],
            );
            $contractorUser->syncRoles(['DF Contratista']);
            $contractorUser->drillFlowProyectos()->sync($proyectoIds);
            $summaryRows[] = [
                'Contratista',
                $contractorUser->user,
                $contractorUser->email,
                'DF Contratista',
                sprintf('MD (%d proyectos)', count($proyectoIds)),
            ];

            $capturistaUser = User::query()->updateOrCreate(
                ['user' => 'MD.capturista'],
                [
                    'name' => 'Capturista MD (Pruebas)',
                    'email' => 'md.capturista@pruebas.local',
                    'password' => $password,
                    'email_verified_at' => now(),
                    'sede_id' => null,
                    'contractor_id' => $contractor->id,
                    'is_active' => true,
                    'can_access_drillflow' => true,
                ],
            );
            $capturistaUser->syncRoles(['DF Capturista']);
            $capturistaUser->drillFlowProyectos()->sync($proyectoIds);
            $summaryRows[] = [
                'Capturista',
                $capturistaUser->user,
                $capturistaUser->email,
                'DF Capturista',
                sprintf('MD (%d proyectos)', count($proyectoIds)),
            ];
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->info('4/4 Entorno de pruebas de DrillFlow listo.');
        $this->newLine();
        $this->table(['Perfil', 'Usuario', 'Correo', 'Rol', 'Alcance'], $summaryRows);
        $this->line('Distrito:    Media Luna (Cocúla, Guerrero, MX)');
        $this->line('Proyectos:   '.implode(', ', $seededProjectCodes));
        $this->line(sprintf('Contratista: %s — Major Drilling (Pruebas)', self::TEST_CONTRACTOR_CODE));
        $this->line(sprintf('Máquina:     %s (Boart Longyear LF90 / DD)', self::TEST_MACHINE_IDENTIFIER));
        $this->line(sprintf('Contraseña:  %s', $password));

        if (! config('drillflow.enabled')) {
            $this->newLine();
            $this->warn('AVISO: DRILLFLOW_ENABLED está en false. Activa DRILLFLOW_ENABLED=true en las variables del entorno de staging para acceder a /drillflow.');
        }

        return self::SUCCESS;
    }

    private function resolvePassword(): ?string
    {
        $provided = $this->option('password');

        if ($provided === null || $provided === '') {
            return 'Df'.Str::random(10).'9!';
        }

        $password = (string) $provided;

        if (mb_strlen($password) < 8) {
            $this->error('La contraseña debe tener al menos 8 caracteres.');

            return null;
        }

        return $password;
    }

    private function handleCleanup(): int
    {
        $this->info('Limpiando datos de prueba de DrillFlow...');

        $deletedUsers = 0;

        foreach (self::TEST_USERNAMES as $username) {
            $user = User::query()->where('user', $username)->first();
            if (! $user) {
                continue;
            }

            $user->drillFlowProyectos()->detach();
            $user->syncRoles([]);
            $user->delete();
            $deletedUsers++;
        }

        $contractor = Contractor::query()->where('code', self::TEST_CONTRACTOR_CODE)->first();
        if ($contractor) {
            $machine = Machine::query()
                ->where('contractor_id', $contractor->id)
                ->where('identifier', self::TEST_MACHINE_IDENTIFIER)
                ->first();

            if ($machine) {
                if ($machine->shiftReports()->exists()) {
                    $this->warn(sprintf('Se conservó la máquina %s porque tiene boletas de turno asociadas.', $machine->identifier));
                } else {
                    $machine->delete();
                    $this->line(sprintf('Máquina %s eliminada.', self::TEST_MACHINE_IDENTIFIER));
                }
            }

            if ($contractor->machines()->exists() || $contractor->users()->exists() || $contractor->shiftReports()->exists()) {
                $this->warn(sprintf('Se conservó el contratista %s porque aún tiene máquinas, usuarios o boletas asociadas.', $contractor->code));
            } else {
                $contractor->delete();
                $this->line(sprintf('Contratista %s eliminado.', self::TEST_CONTRACTOR_CODE));
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->info(sprintf('Limpieza completada. Usuarios de prueba eliminados: %d.', $deletedUsers));

        return self::SUCCESS;
    }
}
