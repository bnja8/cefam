<?php
// Propósito: Carga datos semilla de forma coherente con las reglas y dependencias del dominio.
// Carga datos iniciales de administrator seeder.


namespace Database\Seeders;

use App\Support\People\Rut;
use App\Services\People\PersonaService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class AdministratorSeeder extends Seeder
{
    private const PREVIOUS_RUT = '111111111';

    private const ADMIN_RUT = '12345674';

    private const USER_RUT_REFERENCES = [
        'usuario_rol' => ['usuario_rut'],
        'solicitudes_reposicion' => ['usuario_rut'],
        'remesas' => ['usuario_rut'],
        'movimientos_inventario' => ['usuario_rut'],
        'traspasos_inventario' => ['usuario_rut'],
        'entregas' => ['usuario_rut'],
        'preparaciones_unidosis' => ['usuario_prepara_rut', 'usuario_confirma_rut'],
        'movimientos_controlados' => ['usuario_responsable_rut', 'usuario_autoriza_rut'],
        'auditoria' => ['usuario_rut'],
        'alertas' => ['atendida_por_rut'],
    ];

    // Ejecuta la operación de run.
    public function run(): void
    {
        $adminRut = Rut::limpiarRut(self::ADMIN_RUT);
        $previousRut = Rut::limpiarRut(self::PREVIOUS_RUT);
        $previousAccountExists = DB::table('usuarios')->where('rut', $previousRut)->exists();
        $adminAccountExists = DB::table('usuarios')->where('rut', $adminRut)->exists();

        if ($previousAccountExists && $adminAccountExists) {
            throw new \RuntimeException('Existen ambas cuentas administradoras; resuelve la duplicidad antes de ejecutar el seeder.');
        }

        $initialPassword = config('app.administrator_initial_password');
        if (! $previousAccountExists && ! $adminAccountExists
            && (! is_string($initialPassword) || mb_strlen($initialPassword, 'UTF-8') < 16)) {
            throw new \RuntimeException(
                'Define ADMINISTRATOR_INITIAL_PASSWORD con al menos 16 caracteres antes de crear la cuenta administradora.',
            );
        }

        DB::transaction(/* Agrupa los cambios de datos en una transacción. */ function () use (
            $adminRut,
            $previousRut,
            $previousAccountExists,
            $adminAccountExists,
            $initialPassword,
        ) {
            DB::table('roles')->insertOrIgnore([
                'public_id' => (string) Str::uuid(),
                'nombre' => 'Gerencia',
                'slug' => 'gerencia',
                'descripcion' => 'Supervisa la red asistencial y consulta información institucional',
                'permissions_initialized' => false,
                'activo' => true,
            ]);

            if ($previousAccountExists) {
                $admin = (array) DB::table('usuarios')->where('rut', $previousRut)->first();
                $identity = DB::table('personas')->where('rut', $previousRut)->first();
                if ($identity === null || DB::table('personas')->where('rut', $adminRut)->exists()) {
                    throw new \RuntimeException('No se puede migrar la cuenta administradora: la identidad de origen o destino no es válida.');
                }
                foreach (['pacientes', 'personal_salud', 'personas_autorizadas'] as $profileTable) {
                    if (DB::table($profileTable)->where('rut', $previousRut)->exists()) {
                        throw new \RuntimeException(
                            'No se puede cambiar el RUT de la cuenta administradora porque la persona también tiene perfiles asociados.'
                        );
                    }
                }

                DB::table('personas')->insert([
                    'rut' => $adminRut,
                    'nombres' => $identity->nombres,
                    'apellido_paterno' => $identity->apellido_paterno,
                    'apellido_materno' => $identity->apellido_materno,
                    'fecha_nacimiento' => $identity->fecha_nacimiento,
                    'telefono' => $identity->telefono,
                ]);
                $personaId = (int) DB::table('personas')->where('rut', $adminRut)->value('persona_id');
                $admin['rut'] = $adminRut;
                $admin['persona_id'] = $personaId;
                $admin['public_id'] = (string) Str::uuid();
                DB::table('usuarios')->insert($admin);

                foreach (self::USER_RUT_REFERENCES as $table => $columns) {
                    foreach ($columns as $column) {
                        DB::table($table)->where($column, $previousRut)->update([$column => $adminRut]);
                    }
                }

                DB::table('usuarios')->where('rut', $previousRut)->delete();
                $previousPersonaId = DB::table('personas')->where('rut', $previousRut)->value('persona_id');
                DB::table('person_contact_claims')->where('persona_id', $previousPersonaId)->delete();
                DB::table('personas')->where('rut', $previousRut)->delete();
            } elseif (! $adminAccountExists) {
                $personaId = app(PersonaService::class)->createIfMissing([
                    'rut' => $adminRut,
                    'nombre' => 'Administración',
                    'apellidoPaterno' => 'CESFAM',
                    'apellidoMaterno' => 'Farmacia',
                    'fecha_nacimiento' => '1970-01-01',
                    'telefono' => null,
                ]);
                DB::table('usuarios')->insert([
                    'rut' => $adminRut,
                    'persona_id' => $personaId,
                    'public_id' => (string) Str::uuid(),
                    'password_hash' => Hash::make($initialPassword),
                    'activo' => true,
                ]);
            }
            app(PersonaService::class)->syncContactClaims($adminRut);

            $adminRoleId = DB::table('roles')->where('slug', 'gerencia')->value('rol_id');
            DB::table('usuario_rol')->insertOrIgnore([
                'usuario_rut' => $adminRut,
                'rol_id' => $adminRoleId,
            ]);
        });
    }
}
