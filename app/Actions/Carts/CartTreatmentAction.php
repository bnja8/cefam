<?php
// Propósito: Implementa un caso de uso concreto y reutilizable sobre el dominio de la aplicación.

namespace App\Actions\Carts;

use App\Rules\FourDigitDate;
use App\Services\Audit\AuditLogger;
use App\Services\Sedes\SedeContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CartTreatmentAction
{
    public function storeTreatment(Request $request, AuditLogger $audit): RedirectResponse|JsonResponse
    {
        $sedeId = app(SedeContext::class)->writeSedeId();
        $data = $request->validate([
            'paciente_rut' => ['required', 'string', 'max:12', 'exists:pacientes,rut'],
            'descripcion' => ['required', 'string', 'max:2000'],
            'fecha_inicio' => ['required', 'bail', new FourDigitDate()],
            'fecha_termino' => ['nullable', 'bail', new FourDigitDate(), 'after_or_equal:fecha_inicio'],
        ]);

        $treatmentId = DB::transaction(function () use ($data, $audit, $sedeId) {
            $patientIsActive = DB::table('pacientes')->where('rut', $data['paciente_rut'])
                ->where('activo', true)->lockForUpdate()->first(['rut']);
            if (! $patientIsActive) {
                throw ValidationException::withMessages(['paciente_rut' => 'No se puede crear un tratamiento para un paciente inactivo.']);
            }
            $treatmentId = DB::table('tratamientos')->insertGetId([
                'public_id' => (string) Str::uuid(),
                'paciente_rut' => $data['paciente_rut'],
                'descripcion' => $data['descripcion'],
                'nombre' => mb_substr($data['descripcion'], 0, 500),
                'tipo_tratamiento' => 'SEGUIMIENTO',
                'objetivo' => $data['descripcion'],
                'fecha_inicio' => $data['fecha_inicio'],
                'fecha_termino' => $data['fecha_termino'] ?? null,
                'responsable_rut' => Auth::id(),
                'estado' => 'ACTIVO',
                'activo' => true,
                'sede_id' => $sedeId,
            ]);
            $audit->record('CREACION', 'tratamientos', $treatmentId, 'EXITOSO', ['paciente_rut' => $data['paciente_rut']]);

            return $treatmentId;
        });

        return ($request->routeIs('api.v1.*') || $request->expectsJson())
            ? response()->json(['data' => ['tratamiento_id' => $treatmentId, 'message' => 'Tratamiento registrado para preparación de unidosis.']], 201)
            : redirect()->route('treatments.index')->with('status', 'Plan de seguimiento registrado.');
    }
}
