# Diagramas 4+1 · Farmacia Asistencial CESFAM

Cada vista y cada tipo de diagrama se entrega como PNG separado.

## Archivos

- 00_mapa_4mas1.png: mapa general de las vistas.
- 01_vista_logica/: clases, comunicación y secuencia.
- 02_vista_despliegue/: componentes, paquetes, módulos funcionales y dependencias del software.
- 03_vista_procesos/: actividad de dispensación en una ruta lineal.
- 04_vista_fisica/: topología AWS de referencia y UML de despliegue.
- 05_vista_escenarios/: casos de uso para Gerencia, Administrador de sede, Químico Farmacéutico y Técnico Farmacéutico.

## Alcance

Los paquetes y reglas se contrastaron con rutas, controladores, acciones, servicios, middleware, modelos, migraciones y config/permissions.php.
La actividad representa el recorrido exitoso de una dispensación con receta vigente y stock disponible.
La topología muestra el despliegue AWS reportado y MySQL/InnoDB; confirmar runtime, balanceador y redes con el entorno activo.
Los casos de uso resumen permisos predeterminados; los permisos pueden configurarse por rol y sede.
