# Auditoría frontend global

## 1. Objetivo

Auditar y corregir las interfaces institucionales de Farmacia Asistencial CESFAM conservando seguridad, permisos, reglas clínicas y datos existentes.

## 2. Arquitectura

- Laravel Blade.
- Vite y CSS institucional centralizado.
- JavaScript ESM modular.
- Formularios Laravel con CSRF.
- Navegación parcial propia.
- Permisos y contexto de sede resueltos en backend.

## 3. Cobertura principal

Se inventariaron vistas Blade, componentes, formularios, tablas, rutas, botones, modales, solicitudes dinámicas y módulos clínicos. También se verificaron ingreso, evaluación inicial, cola, consultas, dispensación, administración y inventario.

## 4. Correcciones registradas

- Protección contra envíos POST dobles.
- Precarga controlada de fuentes críticas.
- Eliminación de precargas agresivas de módulos.
- Consulta central por RUT en altas de personas.
- Bloqueo visual y operativo de identidades existentes.
- Corrección de colisiones entre nombre de sede y nombre de administrador.
- Evaluación inicial con observaciones obligatorias y signo vital opcional.
- Refactorización separada de avance, finalización, derivación y reevaluación.

## 5. Verificaciones

- Blade compila.
- Vite compila.
- PHP lint válido en controladores modificados.
- Pruebas focalizadas aprobadas.
- `git diff --check` aprobado.
- Suite Laravel completa: 350 pruebas aprobadas, 26 omitidas, 4747 assertions.
- Migración incremental de evaluación y preferencia aplicada.

## 6. Estado

La auditoría visual completa requiere sesiones autenticadas y navegador real con datos sintéticos. Las correcciones clínicas nuevas permanecen sujetas a validación del protocolo autorizado del establecimiento.
