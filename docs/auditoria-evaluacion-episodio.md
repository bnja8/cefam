# Auditoría de ingreso y evaluación del episodio

## Objetivo

Documentar la refactorización del ingreso, evaluación inicial, prioridad operativa, destino, preferencia y colas de atención.

## Cambios implementados

- Se retiraron «Sin clasificar» y «Evaluación clínica pendiente» del conjunto seleccionable de prioridad.
- Se separaron guardar avance, finalizar, derivar y reevaluar.
- Los borradores mantienen el episodio en evaluación sin crear consulta ni cierre.
- Las finalizaciones locales envían el episodio a consulta.
- Las derivaciones exigen sede receptora y fundamento.
- Las reevaluaciones conservan prioridad anterior y fundamento.
- Se agregó idempotencia por operación.
- Se agregó atención preferente a nivel de ingreso sin acreditación automática.
- Se eliminó la tabla «Evaluaciones en curso» y el enlace «Continuar evaluación».
- Después de iniciar, el episodio sale de «Pendientes de evaluación». Al finalizar o derivar, cambia de cola según el destino.
- Consulta médica redesign: resumen compacto del paciente, registro clínico principal, tarjeta lateral de resultado/destino y barra inferior de acciones.
- Las rutas alternativas de cambio directo de estado están restringidas.

## Persistencia

`database/migrations/2026_12_17_000001_expand_initial_assessments_and_intake_preference.php`

Agrega campos opcionales y evita borrar datos históricos.

## Pendiente clínico

Inmediata, Prioritaria y Habitual deben ser validados por el protocolo autorizado del establecimiento. No hay alerta externa demostrada en el repositorio.

## Evidencia ejecutada

- Migración incremental aplicada: `2026_12_17_000001_expand_initial_assessments_and_intake_preference`.
- Build Vite aprobado.
- Compilación Blade aprobada.
- Suite completa Laravel: 350 aprobadas, 26 omitidas, 4747 assertions.
- Prueba focalizada de avance y reevaluación aprobada.
- Pruebas JavaScript focalizadas: 3 aprobadas.
- Vista de evaluación reorganizada a dos columnas: observaciones y resultado a la izquierda; prioridad y destino a la derecha; acciones inferiores.
- Signos vitales integrados en un acordeón compacto.
