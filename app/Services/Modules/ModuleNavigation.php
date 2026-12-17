<?php
// Propósito: Orquesta reglas de negocio y operaciones de base de datos que mantienen la consistencia del dominio.

namespace App\Services\Modules;

use App\Models\Usuario;
use App\Services\Sedes\SedeContext;
use App\Support\Authorization\PermissionCatalog;
use Illuminate\Support\Collection;

class ModuleNavigation
{
    private const SITE_CONTEXT_REQUIRED_ROUTES = [
        'locations.create',
    ];

    public function __construct(private readonly SedeContext $sedeContext) {}

    private const ACTIVE_ROUTE_PATTERNS = [
        'pacientes' => ['patients.*'],
        'personal' => ['professionals.*'],
        'recetas' => ['recipes.*', 'treatments.*'],
        'programas' => ['programs.*'],
        'personas-autorizadas' => ['authorized-people.*'],
        'remesas' => ['supplies.*'],
        'inventario' => ['inventory.*', 'categories.*', 'locations.*', 'products.*'],
        'carros' => ['carts.*'],
        'dispensaciones' => ['dispensations.*', 'delivery-orders.*'],
        'reportes' => ['reports.*', 'alerts.history'],
        'libro-digital' => ['controlled-ledger.*'],
        'administracion' => ['modules.show', 'users.*', 'institutional-account-security.*', 'roles.*', 'permissions.*'],
        'sedes' => ['sedes.*', 'facilities.*'],
        'alertas' => ['alerts.*'],
    ];

    private const MODULES = [
        'pacientes' => [
            'title' => 'Pacientes',
            'description' => 'Consulta y gestiona las fichas de pacientes.',
            'icon' => 'fa-hospital-user',
            'cards' => [
                ['title' => 'Paciente', 'description' => 'Busca fichas y revisa programas activos.', 'icon' => 'fa-user', 'route' => 'patients.index', 'tone' => 'blue'],
                ['title' => 'Cola de evaluación inicial', 'description' => 'Registra la evaluación inicial y prioriza los episodios ingresados.', 'icon' => 'fa-clipboard-check', 'route' => 'patients.queue.index', 'tone' => 'green'],
                ['title' => 'Cola de atención médica', 'description' => 'Gestiona episodios evaluados, asignados e iniciados.', 'icon' => 'fa-user-doctor', 'route' => 'patients.consultations.queue', 'tone' => 'violet'],
                ['title' => 'Seguimientos y controles', 'description' => 'Revisa controles vencidos y registra nuevos episodios vinculados.', 'icon' => 'fa-calendar-check', 'route' => 'patients.followups.index', 'tone' => 'teal'],
                ['title' => 'Ingreso', 'description' => 'Registra una atención con los datos del paciente cargados desde su ficha.', 'icon' => 'fa-clipboard-check', 'route' => 'patients.intakes.start', 'tone' => 'green'],
            ],
        ],
        'personal' => [
            'title' => 'Personal de Salud',
            'description' => 'Consulta y registra profesionales de salud del CESFAM.',
            'icon' => 'fa-user-doctor',
            'roles' => ['Administrador', 'Químico Farmacéutico', 'Técnico Farmacéutico'],
            'cards' => [
                ['title' => 'Personal', 'description' => 'Busca profesionales y revisa sus registros.', 'icon' => 'fa-user-doctor', 'route' => 'professionals.index', 'tone' => 'blue'],
                ['title' => 'Registrar personal', 'description' => 'Incorpora un profesional de salud al sistema.', 'icon' => 'fa-user-plus', 'route' => 'professionals.create', 'tone' => 'green', 'roles' => ['Administrador', 'Químico Farmacéutico']],
            ],
        ],
        'recetas' => [
            'title' => 'Prescripciones y tratamientos',
            'description' => 'Gestiona planes terapéuticos y recetas médicas.',
            'icon' => 'fa-file-prescription',
            'cards' => [
                ['title' => 'Recetas', 'description' => 'Revisa las prescripciones registradas.', 'icon' => 'fa-list-check', 'route' => 'recipes.index', 'tone' => 'blue'],
                ['title' => 'Registrar receta', 'description' => 'Ingresa una receta con sus medicamentos.', 'icon' => 'fa-file-circle-plus', 'route' => 'recipes.create', 'tone' => 'green'],
                ['title' => 'Planes de tratamiento', 'description' => 'Consulta los planes farmacológicos y no farmacológicos.', 'icon' => 'fa-notes-medical', 'route' => 'treatments.index', 'tone' => 'blue'],
            ],
        ],
        'programas' => [
            'title' => 'Programas de Salud',
            'description' => 'Consulta los programas de salud y su cobertura vigente.',
            'icon' => 'fa-heart-pulse',
            'cards' => [
                ['title' => 'Programas de Salud', 'description' => 'Revisa los programas de salud disponibles.', 'icon' => 'fa-list-check', 'route' => 'programs.index', 'tone' => 'blue'],
            ],
        ],
        'personas-autorizadas' => [
            'title' => 'Personas Autorizadas',
            'description' => 'Consulta y administra las autorizaciones de retiro.',
            'icon' => 'fa-users-gear',
            'cards' => [
                ['title' => 'Personas Autorizadas', 'description' => 'Revisa las personas autorizadas por paciente.', 'icon' => 'fa-user', 'route' => 'authorized-people.index', 'tone' => 'blue'],
            ],
        ],
        'remesas' => [
            'title' => 'Abastecimiento farmacéutico',
            'description' => 'Gestiona solicitudes de reposición y recepción de remesas.',
            'icon' => 'fa-truck-ramp-box',
            'cards' => [
                ['title' => 'Remesas', 'description' => 'Revisa las remesas recibidas.', 'icon' => 'fa-list-check', 'route' => 'supplies.index', 'tone' => 'blue'],
                ['title' => 'Consultar solicitudes', 'description' => 'Revisa el estado de las solicitudes de reposición.', 'icon' => 'fa-clipboard-list', 'route' => 'supplies.requests.index', 'tone' => 'violet'],
                ['title' => 'Crear solicitud de reposición', 'description' => 'Solicita productos para reponer las existencias de la sede.', 'icon' => 'fa-file-circle-plus', 'route' => 'supplies.requests.create', 'tone' => 'green'],
                ['title' => 'Registrar recepción de remesa', 'description' => 'Ingresa los productos y lotes recibidos en la sede.', 'icon' => 'fa-truck-ramp-box', 'route' => 'supplies.receive.form', 'tone' => 'amber'],
            ],
        ],
        'inventario' => [
            'title' => 'Gestión de existencias',
            'description' => 'Consulta existencias y accede a las operaciones de inventario.',
            'icon' => 'fa-boxes-stacked',
            'cards' => [
                ['title' => 'Existencias', 'description' => 'Busca productos y revisa stock por lote.', 'icon' => 'fa-boxes-stacked', 'route' => 'inventory.index', 'tone' => 'blue'],
                ['title' => 'Medicamentos e insumos', 'description' => 'Revisa los productos y sus datos de catálogo.', 'icon' => 'fa-capsules', 'route' => 'inventory.catalog', 'tone' => 'violet', 'roles' => ['Administrador']],
                ['title' => 'Categorías', 'description' => 'Revisa las categorías disponibles en el catálogo.', 'icon' => 'fa-list', 'route' => 'categories.index', 'tone' => 'blue', 'roles' => ['Administrador', 'Químico Farmacéutico']],
                ['title' => 'Crear categoría', 'description' => 'Agrega una categoría al catálogo de productos.', 'icon' => 'fa-folder-plus', 'route' => 'categories.create', 'tone' => 'green', 'roles' => ['Administrador', 'Químico Farmacéutico']],
                ['title' => 'Ubicaciones', 'description' => 'Revisa y administra bodegas, vitrinas y carros.', 'icon' => 'fa-location-dot', 'route' => 'locations.index', 'tone' => 'blue', 'roles' => ['Administrador', 'Químico Farmacéutico']],
                ['title' => 'Traspasar existencias', 'description' => 'Mueve stock entre ubicaciones y consulta su historial.', 'icon' => 'fa-right-left', 'route' => 'inventory.transfers.index', 'tone' => 'amber', 'roles' => ['Administrador', 'Químico Farmacéutico']],
                ['title' => 'Registrar traspaso', 'description' => 'Registra el traslado de existencias entre ubicaciones.', 'icon' => 'fa-arrow-right-arrow-left', 'route' => 'inventory.transfer.form', 'tone' => 'green', 'roles' => ['Administrador', 'Químico Farmacéutico']],
                ['title' => 'Solicitudes de ajuste', 'description' => 'Solicita correcciones o mermas y revisa sus autorizaciones.', 'icon' => 'fa-scale-balanced', 'route' => 'inventory.adjustments.index', 'tone' => 'red', 'roles' => ['Administrador', 'Químico Farmacéutico', 'Técnico Farmacéutico']],
            ],
        ],
        'carros' => [
            'title' => 'Carro de Paro y Unidosis',
            'description' => 'Consulta existencias y gestiona salidas y preparaciones.',
            'icon' => 'fa-truck-medical',
            'cards' => [
                ['title' => 'Consultar existencias', 'description' => 'Revisa lotes disponibles en los carros.', 'icon' => 'fa-boxes-stacked', 'route' => 'carts.index', 'tone' => 'blue'],
                ['title' => 'Consultar uso del Carro de Paro', 'description' => 'Revisa el historial de salidas de emergencia.', 'icon' => 'fa-clock-rotate-left', 'route' => 'carts.usage.index', 'tone' => 'blue'],
                ['title' => 'Registrar uso de Carro de Paro', 'description' => 'Registra una salida de emergencia trazable.', 'icon' => 'fa-kit-medical', 'route' => 'carts.paro.create', 'tone' => 'red'],
                ['title' => 'Preparar Unidosis', 'description' => 'Prepara medicamentos y dosis para un tratamiento.', 'icon' => 'fa-pills', 'route' => 'carts.unidosis.create', 'tone' => 'violet'],
                ['title' => 'Consultar preparaciones', 'description' => 'Revisa las preparaciones y sus rótulos.', 'icon' => 'fa-clipboard-check', 'route' => 'carts.unidosis.index', 'tone' => 'blue'],
                ['title' => 'Crear tratamiento', 'description' => 'Inicia un tratamiento farmacológico para un paciente.', 'icon' => 'fa-notes-medical', 'route' => 'carts.treatments.create', 'tone' => 'green'],
            ],
        ],
        'dispensaciones' => [
            'title' => 'Dispensación de medicamentos',
            'description' => 'Registra entregas y consulta su trazabilidad.',
            'icon' => 'fa-pills',
            'cards' => [
                ['title' => 'Registrar dispensación', 'description' => 'Valida receta, paciente y disponibilidad FEFO.', 'icon' => 'fa-prescription-bottle-medical', 'route' => 'dispensations.index', 'tone' => 'green'],
                ['title' => 'Historial de dispensaciones', 'description' => 'Revisa las entregas y sus órdenes imprimibles.', 'icon' => 'fa-clock-rotate-left', 'route' => 'dispensations.deliveries', 'tone' => 'blue'],
            ],
        ],
        'reportes' => [
            'title' => 'Reportes de farmacia e inventario',
            'description' => 'Consulta entregas, existencias, movimientos de inventario, lotes agotados y medicamentos controlados.',
            'icon' => 'fa-chart-line',
            'roles' => ['Administrador', 'Químico Farmacéutico'],
            'cards' => [
                ['title' => 'Entregas y dispensaciones confirmadas', 'description' => 'Revisa paciente, producto, lote, cantidad, fecha y responsable de cada entrega.', 'icon' => 'fa-prescription-bottle-medical', 'route' => 'reports.deliveries', 'tone' => 'teal'],
                ['title' => 'Resumen de existencias por categoría', 'description' => 'Compara productos con o sin existencias y filtra por estado y disponibilidad.', 'icon' => 'fa-chart-pie', 'route' => 'reports.stock', 'tone' => 'violet'],
                ['title' => 'Historial de movimientos de inventario', 'description' => 'Consulta recepciones, salidas, traspasos y ajustes por producto, lote y ubicación.', 'icon' => 'fa-clock-rotate-left', 'route' => 'reports.movements', 'tone' => 'amber'],
                ['title' => 'Historial de lotes agotados', 'description' => 'Revisa lotes archivados, su ubicación, documento de recepción y estado histórico.', 'icon' => 'fa-box-archive', 'route' => 'reports.kardex', 'tone' => 'teal'],
                ['title' => 'Libro de movimientos de medicamentos controlados', 'description' => 'Consulta producto, lote, cantidad, responsables, autorizaciones y firmas.', 'icon' => 'fa-shield-halved', 'route' => 'reports.controlled', 'tone' => 'red'],
            ],
        ],
        'libro-digital' => [
            'title' => 'Libro digital de controlados',
            'description' => 'Consulta movimientos y registra operaciones de medicamentos controlados.',
            'icon' => 'fa-book-bookmark',
            'roles' => ['Administrador de sede', 'Químico Farmacéutico'],
            'cards' => [
                ['title' => 'Consultar movimientos', 'description' => 'Revisa el historial cronológico del libro.', 'icon' => 'fa-clock-rotate-left', 'route' => 'controlled-ledger.index', 'tone' => 'blue'],
                ['title' => 'Registrar movimiento', 'description' => 'Registra ingresos o salidas con confirmación de identidad.', 'icon' => 'fa-file-signature', 'route' => 'controlled-ledger.create', 'tone' => 'green'],
                ['title' => 'Conciliar existencias', 'description' => 'Registra el conteo físico de productos controlados.', 'icon' => 'fa-scale-balanced', 'route' => 'controlled-ledger.reconcile.form', 'tone' => 'violet'],
            ],
        ],
        'administracion' => [
            'title' => 'Administración del sistema',
            'description' => 'Consulta y administra las cuentas del sistema.',
            'icon' => 'fa-user-shield',
            'roles' => ['Administrador', 'Químico Farmacéutico'],
            'cards' => [
                ['title' => 'Usuarios', 'description' => 'Revisa cuentas y estados de acceso.', 'icon' => 'fa-user', 'route' => 'users.index', 'tone' => 'blue'],
                ['title' => 'Seguridad de cuentas', 'description' => 'Consulta bloqueos de seguridad y restablece contraseñas.', 'icon' => 'fa-user-lock', 'route' => 'institutional-account-security.index', 'tone' => 'amber'],
                ['title' => 'Crear cuenta', 'description' => 'Registra una nueva cuenta de usuario.', 'icon' => 'fa-user-plus', 'route' => 'users.create', 'tone' => 'green', 'roles' => ['Administrador']],
                ['title' => 'Roles y permisos', 'description' => 'Configura los permisos y módulos disponibles para cada rol.', 'icon' => 'fa-shield-halved', 'route' => 'permissions.index', 'tone' => 'violet'],
            ],
        ],
        'alertas' => [
            'title' => 'Alertas operativas',
            'description' => 'Consulta alertas operativas y su historial.',
            'icon' => 'fa-bell',
            'cards' => [
                ['title' => 'Mapa operativo', 'description' => 'Busca alertas activas por tipo.', 'icon' => 'fa-map-location-dot', 'route' => 'alerts.map'],
                ['title' => 'Historial de Alertas', 'description' => 'Consulta responsables, acciones y fechas.', 'icon' => 'fa-clock-rotate-left', 'route' => 'alerts.history', 'roles' => ['Administrador', 'Químico Farmacéutico']],
            ],
        ],
        'sedes' => [
            'title' => 'Sedes e infraestructura',
            'description' => 'Administra sedes, edificios y boxes de atención.',
            'icon' => 'fa-hospital',
            'cards' => [
                ['title' => 'Sedes', 'description' => 'Registra sedes con región, ciudad y dirección.', 'icon' => 'fa-map-location-dot', 'route' => 'sedes.index', 'tone' => 'blue'],
                ['title' => 'Edificios y boxes', 'description' => 'Administra los edificios y boxes de tu sede.', 'icon' => 'fa-building', 'route' => 'facilities.mine', 'tone' => 'violet'],
            ],
        ],
    ];

    public function firstUrlForModule(string $module, Usuario $user): string
    {
        $configuration = self::MODULES[$module] ?? null;
        abort_unless($configuration !== null, 404);

        $card = $this->visibleCards($configuration, $user, $user->effectivePermissions())->first();
        abort_unless($card !== null, 403);

        return $card['url'];
    }

    public function defaultLandingUrlFor(Usuario $user): string
    {
        $navigation = $this->navigationFor($user);
        $firstItem = $this->navigationItems($navigation)->first();

        return is_string($firstItem['url'] ?? null)
            ? $firstItem['url']
            : route('profile.show');
    }

    public function navigationFor(Usuario $user, ?array $grantedPermissions = null): array
    {
        $grantedPermissions ??= $user->effectivePermissions();
        if ($user->isGerencia() && ! $this->sedeContext->isAuditingSite($user)) {
            return $this->institutionalNavigation($grantedPermissions);
        }

        $modules = collect(self::MODULES)
            ->map(function (array $module, string $slug) use ($user, $grantedPermissions): array {
                $module['items'] = $this->visibleCards($module, $user, $grantedPermissions)->all();
                $module['active_routes'] = self::ACTIVE_ROUTE_PATTERNS[$slug] ?? [];

                return $module;
            })
            ->all();

        $items = static function (string $module, array $routes) use ($modules): array {
            $availableItems = collect($modules[$module]['items']);

            return collect($routes)
                ->map(static fn (string $route) => $availableItems->firstWhere('route', $route))
                ->filter()
                ->values()
                ->all();
        };

        $group = static fn (
            string $key,
            string $title,
            array $groupItems,
            array $activeRoutes,
            array $subsections = []
        ): array => [
            'key' => $key,
            'title' => $title,
            'items' => $groupItems,
            'subsections' => $subsections,
            'active_routes' => $activeRoutes,
        ];

        $authorizedPeopleItems = $items('personas-autorizadas', [
            'authorized-people.index',
        ]);
        $cartItems = $items('carros', [
            'carts.index',
            'carts.usage.index',
            'carts.paro.create',
            'carts.unidosis.create',
            'carts.unidosis.index',
            'carts.treatments.create',
        ]);
        if ($cartItems !== []) {
            $cartItems[0]['title'] = 'Consultar existencias de Carro de Paro y Unidosis';
        }
        $inventoryAdjustmentItems = $items('inventario', ['inventory.adjustments.index']);
        if ($inventoryAdjustmentItems !== []) {
            $inventoryAdjustmentItems[0]['title'] = 'Ajuste de existencias';
        }
        $replenishmentItems = $items('remesas', [
            'supplies.requests.index',
        ]);
        if ($replenishmentItems !== []) {
            $replenishmentItems[0]['title'] = 'Reposición';
        }
        $isSiteScopedAdministrator = $user->isSiteAdmin()
            || ($this->sedeContext->isAuditingSite($user)
                && $user->hasAnyPermission(['users.manage', 'roles.manage', 'facilities.manage']));
        $administrationTitle = $isSiteScopedAdministrator
            ? 'Administración de sede'
            : $modules['administracion']['title'];

        $groups = [
            $group('atencion-pacientes', 'Atención de pacientes', array_merge(
                $items('pacientes', [
                    'patients.index',
                    'patients.queue.index',
                    'patients.consultations.queue',
                    'patients.followups.index',
                    'patients.intakes.start',
                ]),
                $items('programas', [
                    'programs.index',
                ])
            ), ['patients.*', 'programs.*', 'authorized-people.*'], $authorizedPeopleItems === [] ? [] : [[
                'key' => 'personas-autorizadas',
                'title' => 'Personas autorizadas',
                'items' => $authorizedPeopleItems,
            ]]),
            $group('farmacia', 'Farmacia y abastecimiento', [], [
                'dispensations.*',
                'delivery-orders.*',
                'recipes.*',
                'treatments.*',
                'carts.*',
                'inventory.*',
                'categories.*',
                'locations.*',
                'products.*',
                'supplies.*',
                'controlled-ledger.*',
            ], [
                [
                    'key' => 'prescripciones',
                    'title' => 'Prescripciones y tratamientos',
                    'items' => $items('recetas', ['recipes.index', 'treatments.index']),
                ],
                [
                    'key' => 'dispensaciones',
                    'title' => 'Dispensación',
                    'items' => $items('dispensaciones', ['dispensations.index', 'dispensations.deliveries']),
                ],
                [
                    'key' => 'carros-unidosis',
                    'title' => 'Carro de Paro y Unidosis',
                    'items' => $cartItems,
                ],
                [
                    'key' => 'existencias',
                    'title' => 'Existencias e inventario',
                    'items' => $items('inventario', [
                        'inventory.index',
                        'inventory.catalog',
                        'categories.index',
                        'locations.index',
                        'inventory.transfers.index',
                    ]),
                ],
                [
                    'key' => 'abastecimiento',
                    'title' => 'Abastecimiento y ajustes',
                    'items' => array_merge(
                        $inventoryAdjustmentItems,
                        $replenishmentItems,
                        $items('remesas', ['supplies.index'])
                    ),
                ],
                [
                    'key' => 'controlados',
                    'title' => 'Medicamentos controlados',
                    'items' => $items('libro-digital', [
                        'controlled-ledger.index',
                        'controlled-ledger.create',
                        'controlled-ledger.reconcile.form',
                    ]),
                ],
            ]),
            $group('administracion', $administrationTitle, [], [
                'professionals.*',
                'modules.show',
                'users.*',
                'roles.*',
                'permissions.*',
                'sedes.*',
                'facilities.*',
            ], [
                [
                    'key' => 'personal',
                    'title' => 'Personal de salud',
                    'items' => $items('personal', ['professionals.index']),
                ],
                [
                    'key' => 'usuarios-permisos',
                    'title' => 'Usuarios y permisos',
                    'items' => $items('administracion', [
                        'users.index',
                        'institutional-account-security.index',
                        'permissions.index',
                    ]),
                ],
                [
                    'key' => 'sedes-dependencias',
                    'title' => 'Sedes y dependencias',
                    'items' => $items('sedes', ['sedes.index', 'facilities.mine']),
                ],
            ]),
            $group('reportes', $modules['reportes']['title'], array_merge(
                $items('reportes', [
                    'reports.deliveries',
                    'reports.stock',
                    'reports.movements',
                    'reports.kardex',
                    'reports.controlled',
                ]),
                $items('alertas', ['alerts.history'])
            ), self::ACTIVE_ROUTE_PATTERNS['reportes']),
        ];

        return [
            'principal_items' => $items('alertas', ['alerts.map']),
            'groups' => collect($groups)
                ->filter(static fn (array $module): bool => $module['items'] !== []
                    || collect($module['subsections'])->contains(static fn (array $section): bool => $section['items'] !== []))
                ->values()
                ->all(),
        ];
    }

    public function activeRouteFor(array $navigation, ?string $currentRoute): ?string
    {
        if ($currentRoute === null) {
            return null;
        }

        $parentRoutes = [
            'professionals.create' => 'professionals.index',
            'users.create' => 'users.index',
            'supplies.requests.create' => 'supplies.requests.index',
            'supplies.receive.form' => 'supplies.index',
            'recipes.create' => 'recipes.index',
            'categories.create' => 'categories.index',
            'inventory.transfer.form' => 'inventory.transfers.index',
        ];
        $items = $this->navigationItems($navigation);
        $exact = $items->firstWhere('route', $parentRoutes[$currentRoute] ?? $currentRoute);
        if ($exact !== null) {
            return $exact['route'];
        }

        $currentParts = explode('.', $currentRoute);
        $action = end($currentParts);
        $preferredAction = match ($action) {
            'store' => 'create',
            'edit', 'update', 'toggle', 'show', 'print' => 'index',
            default => $action,
        };

        return $items->map(static function (array $item) use ($currentParts, $preferredAction): array {
            $parts = explode('.', $item['route']);
            $sharedPrefix = 0;
            foreach ($parts as $index => $part) {
                if (($currentParts[$index] ?? null) !== $part) {
                    break;
                }
                $sharedPrefix++;
            }

            return [
                'route' => $item['route'],
                'score' => ($sharedPrefix * 100) + (end($parts) === $preferredAction ? 1 : 0),
            ];
        })->filter(static fn (array $item): bool => $item['score'] > 0)->sortByDesc('score')->value('route');
    }

    private function navigationItems(array $navigation): Collection
    {
        return collect($navigation['principal_items'] ?? [])->concat(
            collect($navigation['groups'] ?? [])->flatMap(static function (array $group): Collection {
                return collect($group['items'] ?? [])->concat(
                    collect($group['subsections'] ?? [])->flatMap(
                        static fn (array $section): array => $section['items'] ?? []
                    )
                );
            })
        );
    }

    private function institutionalNavigation(array $grantedPermissions): array
    {
        $item = static function (string $title, string $description, string $icon, string $route): array {
            return [
                'title' => $title,
                'description' => $description,
                'icon' => $icon,
                'route' => $route,
                'url' => route($route),
            ];
        };
        $groups = [
            [
                'key' => 'red-establecimientos',
                'title' => 'Red de establecimientos',
                'items' => in_array('sites.view', $grantedPermissions, true)
                    ? [$item('Sedes', 'Estado de establecimientos, edificios y boxes.', 'fa-hospital', 'sedes.index')]
                    : [],
                'subsections' => [],
                'active_routes' => ['sedes.*', 'facilities.*'],
            ],
            [
                'key' => 'programas-salud',
                'title' => 'Programas de Salud',
                'items' => in_array('programs.view', $grantedPermissions, true)
                    ? [$item('Programas', 'Consulta y administra los programas de salud.', 'fa-heart-pulse', 'programs.index')]
                    : [],
                'subsections' => [],
                'active_routes' => ['programs.*'],
            ],
            [
                'key' => 'usuarios-personal',
                'title' => 'Usuarios y personal',
                'items' => array_values(array_filter([
                    in_array('users.view', $grantedPermissions, true)
                        ? $item('Usuarios y asignaciones', 'Consulta usuarios, roles y sedes asignadas.', 'fa-user', 'users.index')
                        : null,
                    in_array('users.security.manage', $grantedPermissions, true)
                        ? $item('Seguridad de cuentas', 'Consulta bloqueos y restablece contraseñas.', 'fa-user-lock', 'institutional-account-security.index')
                        : null,
                    in_array('personal.view', $grantedPermissions, true)
                        ? $item('Personal por sede', 'Consulta personal y su establecimiento.', 'fa-user-doctor', 'professionals.index')
                        : null,
                ])),
                'subsections' => [],
                'active_routes' => ['users.*', 'institutional-account-security.*', 'professionals.*'],
            ],
            [
                'key' => 'inventario-institucional',
                'title' => 'Inventario institucional',
                'items' => in_array('inventory.view_consolidated', $grantedPermissions, true)
                    ? [$item('Existencias consolidadas', 'Consulta unidades base por producto y sede.', 'fa-boxes-stacked', 'inventory.institutional')]
                    : [],
                'subsections' => [],
                'active_routes' => ['inventory.institutional'],
            ],
            [
                'key' => 'informes-indicadores',
                'title' => 'Reportes de farmacia e inventario',
                'items' => in_array('reports.view', $grantedPermissions, true)
                    ? array_values(array_filter([
                        $item('Entregas y dispensaciones confirmadas', 'Paciente, producto, lote, cantidad y responsable.', 'fa-prescription-bottle-medical', 'reports.deliveries'),
                        $item('Resumen de existencias por categoría', 'Productos con o sin existencias, agrupados por categoría.', 'fa-chart-pie', 'reports.stock'),
                        $item('Historial de movimientos de inventario', 'Recepciones, salidas, traspasos y ajustes.', 'fa-clock-rotate-left', 'reports.movements'),
                        in_array('controlled-ledger.view', $grantedPermissions, true)
                            ? $item('Libro de movimientos de medicamentos controlados', 'Movimientos con responsables, autorizaciones y firmas.', 'fa-shield-halved', 'reports.controlled')
                            : null,
                    ]))
                    : [],
                'subsections' => [],
                'active_routes' => ['reports.*'],
            ],
        ];

        return [
            'principal_items' => [],
            'groups' => collect($groups)->filter(static fn (array $group): bool => $group['items'] !== [])->values()->all(),
        ];
    }

    private function visibleCards(
        array $configuration,
        ?Usuario $user,
        array $grantedPermissions
    ): Collection
    {
        $hasActiveSede = $user instanceof Usuario && $this->sedeContext->currentSedeId($user) !== null;

        return collect($configuration['cards'])
            ->filter(function (array $card) use ($user, $grantedPermissions, $hasActiveSede): bool {
                if (! $user instanceof Usuario) {
                    return false;
                }

                if ($card['route'] === 'sedes.index'
                    && (! $user->isGerencia() || $this->sedeContext->isAuditingSite($user))) {
                    return false;
                }

                if (in_array($card['route'], self::SITE_CONTEXT_REQUIRED_ROUTES, true) && ! $hasActiveSede) {
                    return false;
                }

                if (in_array($card['route'], ['users.index', 'users.create'], true)
                    && ! ($user->isSystemAdmin() || $user->isGerencia() || $user->isSiteAdmin())) {
                    return false;
                }

                $permissions = PermissionCatalog::permissionsForRoute($card['route']);
                if ($card['route'] === 'inventory.adjustments.index'
                    && array_intersect(['inventory.adjust.request', 'inventory.adjust.resolve'], $grantedPermissions) === []) {
                    return false;
                }
                if ($card['route'] === 'alerts.history'
                    && ! in_array('alerts.manage', $grantedPermissions, true)) {
                    return false;
                }
                if ($permissions === []) {
                    return false;
                }

                foreach ($permissions as $permission) {
                    if (! in_array($permission, $grantedPermissions, true)) {
                        return false;
                    }
                }

                return $card['route'] !== 'patients.consultations.queue' || $user->can('view-medical-queue');
            })
            ->map(static function (array $card): array {
                $card['url'] = route($card['route'], $card['params'] ?? []);

                return $card;
            })
            ->values();
    }
}
