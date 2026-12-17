<?php
// Propósito: Carga datos semilla de forma coherente con las reglas y dependencias del dominio.

// Carga datos iniciales de database seeder.

namespace Database\Seeders;

use App\Services\Patients\PatientFileService;
use App\Services\People\PersonaService;
use App\Services\Sedes\SiteRoleTemplateService;
use App\Support\People\Rut;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $defaultSedeId = DB::table('sedes')->where('nombre', 'Sede Principal')->value('sede_id');
        if (! $defaultSedeId) {
            throw new \RuntimeException('La migración multi-sede debe crear Sede Principal antes de ejecutar los seeders.');
        }

        foreach ([
            ['gerencia', 'Gerencia', 'Supervisa la red asistencial y consulta información institucional'],
            ['admin_sede', 'Administrador', 'Administra usuarios, edificios, boxes y operaciones de su sede'],
            ['tecnico-farmaceutico', 'Técnico Farmacéutico', 'Operación de farmacia e inventario'],
            ['quimico-farmaceutico', 'Químico Farmacéutico', 'Supervisa tratamientos farmacológicos e inventario'],
            ['personal-administrativo', 'Personal Administrativo', 'Registro de datos personales e ingresos de pacientes'],
            ['enfermeria', 'Enfermería', 'Evaluación inicial y antecedentes de pacientes'],
            ['profesional-de-salud', 'Profesional de Salud', 'Evaluación inicial y antecedentes de pacientes'],
        ] as [$slug, $name, $description]) {
            DB::table('roles')->insertOrIgnore([
                'public_id' => (string) Str::uuid(),
                'nombre' => $name,
                'descripcion' => $description,
                'slug' => $slug,
                'permissions_initialized' => false,
            ]);
        }

        $this->call(PharmaceuticalCatalogSeeder::class);
        $this->call(AdministratorSeeder::class);
        $this->call(PermissionSeeder::class);
        app(SiteRoleTemplateService::class)->provisionForSite((int) $defaultSedeId);

        foreach ([
            'Medicamentos',
            'Insumos clínicos',
            'Carro de Paro',
        ] as $category) {
            DB::table('categorias_producto')->insertOrIgnore([
                'sede_id' => $defaultSedeId,
                'public_id' => (string) Str::uuid(),
                'nombre' => $category,
                'descripcion' => $category,
            ]);
        }

        foreach ([
            ['Bodega Central', 'BODEGA'],
            ['Vitrina Farmacia', 'VITRINA'],
            ['Carro de Paro', 'CARRO_PARO'],
            ['Carro Unidosis', 'CARRO_UNIDOSIS'],
        ] as [$name, $type]) {
            DB::table('ubicaciones')->insertOrIgnore([
                'sede_id' => $defaultSedeId,
                'public_id' => (string) Str::uuid(),
                'nombre' => $name,
                'tipo' => $type,
            ]);
        }
        foreach ([
            ['Carro de Paro', 'CARRO_PARO', 'PARO'],
            ['Carro Unidosis', 'CARRO_UNIDOSIS', 'UNIDOSIS'],
        ] as [$name, $locationType, $cartType]) {
            $locationId = DB::table('ubicaciones')->where('sede_id', $defaultSedeId)->where('tipo', $locationType)->value('ubicacion_id');
            DB::table('carros')->insertOrIgnore([
                'sede_id' => $defaultSedeId,
                'ubicacion_id' => $locationId,
                'tipo_carro' => $cartType,
                'nombre' => $name,
            ]);
        }

        foreach (['Salud Cardiovascular (PSCV)', 'Programa Respiratorio (ERA)', 'PACAM'] as $program) {
            DB::table('programas_salud')->insertOrIgnore([
                'sede_id' => $defaultSedeId,
                'public_id' => (string) Str::uuid(),
                'nombre' => $program,
                'descripcion' => $program,
                'activo' => true,
            ]);
        }

        $staffRut = Rut::limpiarRut('12.345.678-5');
        $identity = [
            'rut' => $staffRut,
            'nombre' => 'María',
            'apellidoPaterno' => 'González',
            'apellidoMaterno' => 'López',
            'fecha_nacimiento' => '1958-03-12',
            'telefono' => '912345678',
        ];
        $staffPersonaId = app(PersonaService::class)->createIfMissing($identity);
        DB::table('personal_salud')->insertOrIgnore([
            'sede_id' => $defaultSedeId,
            'creado_at' => now(),
            'public_id' => (string) Str::uuid(),
            'rut' => $staffRut,
            'persona_id' => $staffPersonaId,
            'tipo_profesional' => 'Médico Cirujano',
        ]);
        app(PersonaService::class)->syncContactClaims($staffRut);

        $samplePatients = [
            ['rut' => '12.345.678-5', 'nombre' => 'María', 'apellidoPaterno' => 'González', 'apellidoMaterno' => 'López', 'fecha_nacimiento' => '1958-03-12', 'telefono' => '912345678'],
            ['rut' => '15.876.543-8', 'nombre' => 'Juan', 'apellidoPaterno' => 'Pérez', 'apellidoMaterno' => 'Morales', 'fecha_nacimiento' => '1981-07-24', 'telefono' => '923456789'],
            ['rut' => '9.876.543-3', 'nombre' => 'Ana', 'apellidoPaterno' => 'Torres', 'apellidoMaterno' => 'Rojas', 'fecha_nacimiento' => '1952-11-02', 'telefono' => '934567890'],
        ];
        $patientFiles = app(PatientFileService::class);
        foreach ($samplePatients as $patient) {
            $patient['rut'] = Rut::limpiarRut($patient['rut']);
            $personaId = app(PersonaService::class)->createIfMissing($patient);
            $patientData = $patient;
            unset($patientData['nombre'], $patientData['apellidoPaterno'], $patientData['apellidoMaterno'], $patientData['fecha_nacimiento'], $patientData['telefono']);
            DB::table('pacientes')->insertOrIgnore($patientData + [
                'persona_id' => $personaId,
                'public_id' => (string) Str::uuid(),
                'activo' => true,
            ]);
            app(PersonaService::class)->syncContactClaims($patient['rut']);
            $patientFiles->ensureForPatient($patient['rut']);
        }

        $categoryId = DB::table('categorias_producto')->where('nombre', 'Medicamentos')->value('categoria_id');
        if (! $categoryId) {
            throw new \RuntimeException('No se pudo resolver la categoría institucional Medicamentos.');
        }
        $baseUnitId = DB::table('unidades_medida')->where('codigo', 'unidad')->value('unidad_medida_id');
        if (! $baseUnitId) {
            throw new \RuntimeException('Ejecuta primero las migraciones farmacéuticas para crear las unidades de medida.');
        }
        $products = [
            ['MED-001', 'Paracetamol 500 mg'],
            ['MED-002', 'Amoxicilina 500 mg'],
            ['MED-003', 'Losartán 50 mg'],
            ['MED-004', 'Metformina 850 mg'],
        ];
        foreach ($products as [$code, $name]) {
            DB::table('productos')->insertOrIgnore([
                'sede_id' => $defaultSedeId,
                'public_id' => (string) Str::uuid(),
                'numero_serie' => $code,
                'nombre' => $name,
                'descripcion' => $name,
                'categoria_id' => $categoryId,
                'unidad_base_inventario_id' => $baseUnitId,
                'tipo_producto' => 'MEDICAMENTO',
                'via_administracion' => 'ORAL',
                'activo' => true,
            ]);
            $productId = DB::table('productos')->where('numero_serie', $code)->value('producto_id');
            if (! $productId) {
                throw new \RuntimeException("No se pudo resolver el producto institucional {$code}.");
            }
            DB::table('productos')->where('producto_id', $productId)->whereNull('unidad_base_inventario_id')
                ->update(['unidad_base_inventario_id' => $baseUnitId]);
            DB::table('presentaciones_producto')->insertOrIgnore([
                'producto_id' => $productId,
                'nombre' => 'Unidad base',
                'factor_conversion' => 1,
                'activo' => true,
            ]);
        }

        $locationIds = [
            'BODEGA' => DB::table('ubicaciones')->where('sede_id', $defaultSedeId)->where('tipo', 'BODEGA')->value('ubicacion_id'),
            'VITRINA' => DB::table('ubicaciones')->where('sede_id', $defaultSedeId)->where('tipo', 'VITRINA')->value('ubicacion_id'),
        ];
        foreach ([
            ['MED-001', 'L250821', 1200, 180, 10],
            ['MED-002', 'L260201', 400, 20, 25],
            ['MED-003', 'L260102', 2500, 300, 20],
            ['MED-004', 'L260115', 1800, 250, 20],
        ] as [$code, $lotNumber, $warehouseStock, $displayStock, $minimum]) {
            $productId = DB::table('productos')->where('numero_serie', $code)->value('producto_id');
            if (! $productId) {
                throw new \RuntimeException("No se pudo resolver el producto institucional {$code}.");
            }
            DB::table('lotes')->insertOrIgnore([
                'public_id' => (string) Str::uuid(),
                'producto_id' => $productId,
                'numero_lote' => $lotNumber,
                'fecha_vencimiento' => now()->addMonths(18)->toDateString(),
                'fecha_recepcion' => now(),
                'estado' => 'ACTIVO',
            ]);
            $lotId = DB::table('lotes')->where('producto_id', $productId)->where('numero_lote', $lotNumber)->value('lote_id');
            foreach ([$locationIds['BODEGA'] => $warehouseStock, $locationIds['VITRINA'] => $displayStock] as $locationId => $amount) {
                DB::table('inventario')->insertOrIgnore([
                    'lote_id' => $lotId,
                    'ubicacion_id' => $locationId,
                    'cantidad' => $amount,
                ]);
                DB::table('stock_minimos_ubicacion')->insertOrIgnore([
                    'producto_id' => $productId,
                    'ubicacion_id' => $locationId,
                    'stock_minimo' => $minimum,
                ]);
            }
        }
    }
}
