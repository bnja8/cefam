<?php
// Propósito: Declara un endpoint HTTP y lo conecta con middleware y una acción controladora.

// Registra las rutas de web.

use App\Http\Controllers\Account\ProfileController;
use App\Http\Controllers\Alerts\AlertController;
use App\Http\Controllers\Audit\InstitutionalAccountSecurityController;
use App\Http\Controllers\Auth\AccountRecoveryController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\EmailVerificationController;
use App\Http\Controllers\AuthorizedPeople\AuthorizedPersonController;
use App\Http\Controllers\Carts\CartController;
use App\Http\Controllers\ControlledLedger\ControlledLedgerController;
use App\Http\Controllers\Dashboard\DashboardController;
use App\Http\Controllers\DeliveryOrders\DeliveryOrderController;
use App\Http\Controllers\Dispensations\DispensationController;
use App\Http\Controllers\Inventory\BarcodeLookupController;
use App\Http\Controllers\Inventory\CategoryController;
use App\Http\Controllers\Inventory\InstitutionalInventoryController;
use App\Http\Controllers\Inventory\InventoryAdjustmentRequestController;
use App\Http\Controllers\Inventory\InventoryController;
use App\Http\Controllers\Inventory\InventoryOperationController;
use App\Http\Controllers\Inventory\LocationController;
use App\Http\Controllers\Inventory\ProductController;
use App\Http\Controllers\Modules\ModuleController;
use App\Http\Controllers\Modules\ModuleHubController;
use App\Http\Controllers\Modules\RolePermissionController;
use App\Http\Controllers\Modules\UserManagementController;
use App\Http\Controllers\Notifications\NotificationController;
use App\Http\Controllers\Patients\PatientAssessmentController;
use App\Http\Controllers\Patients\PatientController;
use App\Http\Controllers\Patients\PatientEmailDocumentController;
use App\Http\Controllers\Patients\PatientFileController;
use App\Http\Controllers\Patients\PatientFollowUpController;
use App\Http\Controllers\Patients\PatientIntakeController;
use App\Http\Controllers\Patients\PatientIntakeDocumentController;
use App\Http\Controllers\Patients\PatientMedicalConsultationController;
use App\Http\Controllers\Patients\PatientMedicalConsultationQueueController;
use App\Http\Controllers\Patients\PatientQueueController;
use App\Http\Controllers\Prescriptions\PrescriptionController;
use App\Http\Controllers\Prescriptions\PrescriptionCreationController;
use App\Http\Controllers\Prescriptions\TreatmentController;
use App\Http\Controllers\Professionals\ProfessionalController;
use App\Http\Controllers\Programs\HealthProgramController;
use App\Http\Controllers\Programs\HealthProgramEnrollmentController;
use App\Http\Controllers\Reports\ReportController;
use App\Http\Controllers\Search\GlobalSearchController;
use App\Http\Controllers\Search\PersonLookupController;
use App\Http\Controllers\Sedes\SedeController;
use App\Http\Controllers\Sedes\SedeFacilityController;
use App\Http\Controllers\Supplies\SupplyController;
use Illuminate\Support\Facades\Route;

Route::middleware('guest')->group(/* Define la acción que atiende la ruta. */ function () {
    Route::get('/login', [AuthController::class, 'create'])->name('login');
    Route::post('/login', [AuthController::class, 'store'])
        ->middleware('throttle:login')
        ->name('login.store');
    Route::get('/recuperar-acceso', [AccountRecoveryController::class, 'requestForm'])
        ->name('account-recovery.request');
    Route::post('/recuperar-acceso', [AccountRecoveryController::class, 'sendTemporaryPassword'])
        ->middleware('throttle:5,1')->name('account-recovery.send');
});

Route::get('/correo/verificar/{token}', [EmailVerificationController::class, 'show'])
    ->middleware('throttle:10,1')->name('email-verification.show');
Route::post('/correo/verificar/{token}', [EmailVerificationController::class, 'verify'])
    ->middleware('throttle:5,1')->name('email-verification.confirm');
Route::get('/correo/documento-paciente/{token}', [PatientEmailDocumentController::class, 'show'])
    ->where('token', '[A-Za-z0-9]{64}')
    ->middleware('throttle:30,1')->name('patient.email-document.show');

Route::middleware('auth')->group(/* Define la acción que atiende la ruta. */ function () {
    Route::post('/logout', [AuthController::class, 'destroy'])->name('logout');
    Route::get('/perfil', [ProfileController::class, 'show'])->name('profile.show');
    Route::get('/administracion-institucional/seguridad-cuentas', [InstitutionalAccountSecurityController::class, 'index'])
        ->name('institutional-account-security.index');
    Route::patch('/administracion-institucional/seguridad-cuentas/{userPublicId}/activar', [InstitutionalAccountSecurityController::class, 'activate'])
        ->whereUuid('userPublicId')->name('institutional-account-security.activate');
    Route::put('/administracion-institucional/seguridad-cuentas/{userPublicId}/contrasena', [InstitutionalAccountSecurityController::class, 'updatePassword'])
        ->whereUuid('userPublicId')->name('institutional-account-security.password');
    Route::get('/contrasena-temporal', [AccountRecoveryController::class, 'temporaryPasswordForm'])
        ->name('temporary-password.form');
    Route::put('/contrasena-temporal', [AccountRecoveryController::class, 'updateTemporaryPassword'])
        ->middleware('throttle:5,1')->name('temporary-password.update');
    Route::patch('/perfil/contrasena', [ProfileController::class, 'updatePassword'])
        ->middleware('throttle:5,1')->name('profile.password.update');
    Route::get('/sedes', [SedeController::class, 'index'])->name('sedes.index');
    Route::get('/sedes/{sitePublicId}', [SedeController::class, 'show'])
        ->whereUuid('sitePublicId')->middleware('record.context:sedes,sitePublicId')->name('sedes.show');
    Route::get('/sedes/crear', [SedeController::class, 'create'])->name('sedes.create');
    Route::post('/sedes', [SedeController::class, 'store'])->name('sedes.store');
    Route::post('/sedes/activa', [SedeController::class, 'setActive'])->name('sedes.active');
    Route::post('/sedes/{sitePublicId}/auditar', [SedeController::class, 'enterAudit'])
        ->whereUuid('sitePublicId')->middleware('record.context:sedes,sitePublicId')->name('sedes.audit.enter');
    Route::post('/sedes/auditoria/rol', [SedeController::class, 'switchAuditRole'])
        ->middleware('throttle:30,1')->name('sedes.audit.role');
    Route::post('/sedes/auditoria/salir', [SedeController::class, 'exitAudit'])->name('sedes.audit.exit');
    Route::get('/mi-sede/edificios', [SedeFacilityController::class, 'facilitiesForUser'])->name('facilities.mine');
    Route::get('/sedes/{sitePublicId}/edificios', [SedeFacilityController::class, 'facilities'])
        ->whereUuid('sitePublicId')->middleware('record.context:sedes,sitePublicId')->name('facilities.show');
    Route::get('/sedes/{sitePublicId}/edificios/crear', [SedeFacilityController::class, 'createBuilding'])
        ->whereUuid('sitePublicId')->middleware('record.context:sedes,sitePublicId')->name('facilities.buildings.create');
    Route::get('/sedes/{sitePublicId}/edificios/{buildingPublicId}/boxes', [SedeFacilityController::class, 'buildingBoxes'])
        ->whereUuid('sitePublicId')->whereUuid('buildingPublicId')
        ->middleware('record.context:edificios,buildingPublicId')->name('facilities.buildings.boxes');
    Route::post('/sedes/{sitePublicId}/edificios', [SedeFacilityController::class, 'storeBuilding'])
        ->whereUuid('sitePublicId')->middleware('record.context:sedes,sitePublicId,create')->name('facilities.buildings.store');
    Route::post('/sedes/{sitePublicId}/edificios/{buildingPublicId}/boxes', [SedeFacilityController::class, 'storeBox'])
        ->whereUuid('sitePublicId')->whereUuid('buildingPublicId')
        ->middleware('record.context:edificios,buildingPublicId,create')->name('facilities.boxes.store');
    Route::get('/api/regiones/{regionId}/ciudades', [SedeController::class, 'cities'])->whereNumber('regionId')->name('facilities.cities');
    Route::post('/notificaciones/leer-todas', [NotificationController::class, 'markAllRead'])->name('notifications.read-all');
    Route::get('/notificaciones/{notificationPublicId}/abrir', [NotificationController::class, 'open'])
        ->middleware('record.context:notificaciones,notificationPublicId,update')->name('notifications.open');
    Route::get('/', DashboardController::class)->name('dashboard');
    Route::get('/buscar', GlobalSearchController::class)->name('search');
    Route::get('/api/personas/buscar-rut', PersonLookupController::class)
        ->middleware(['throttle:60,1', 'record.site-scope:roles,view,rut,tipo'])->name('people.lookup');
    Route::get('/panel/{module}', [ModuleHubController::class, 'show'])
        ->whereIn('module', ['pacientes', 'personal', 'recetas', 'programas', 'personas-autorizadas', 'remesas', 'inventario', 'carros', 'dispensaciones', 'alertas', 'reportes', 'libro-digital', 'administracion', 'sedes'])
        ->name('module-hubs.show');

    Route::get('/pacientes', [PatientController::class, 'index'])->defaults('screen', 'list')->name('patients.index');
    Route::get('/pacientes/crear', [PatientController::class, 'index'])->defaults('screen', 'create')->name('patients.create');
    Route::get('/api/pacientes/buscar', [PatientController::class, 'search'])
        ->middleware('throttle:60,1')
        ->name('patients.api.search');
    Route::post('/pacientes', [PatientController::class, 'store'])->name('patients.store');
    Route::get('/pacientes/ingresos/crear', [PatientIntakeController::class, 'start'])->name('patients.intakes.start');
    Route::get('/api/pacientes/ingresos/buscar-por-rut', [PatientIntakeController::class, 'lookupByRut'])
        ->middleware('throttle:30,1')->name('patients.intakes.lookup-rut');
    Route::post('/pacientes/ingresos', [PatientIntakeController::class, 'storeNew'])
        ->name('patients.intakes.store-new');
    Route::get('/pacientes/{patientPublicId}/ingresos/crear', [PatientIntakeController::class, 'create'])
        ->middleware('record.context:pacientes,patientPublicId,create')->name('patients.intakes.create');
    Route::get('/pacientes/{patientPublicId}/ingresos/datos', [PatientIntakeController::class, 'prefill'])
        ->middleware('record.context:pacientes,patientPublicId,create')->name('patients.intakes.prefill');
    Route::get('/evaluacion-inicial/cola', [PatientQueueController::class, 'index'])->name('patients.queue.index');
    Route::get('/pacientes/cola-atencion', fn () => redirect()->route('patients.queue.index'))->name('patients.queue.legacy');
    Route::post('/evaluacion-inicial/episodios/{intakePublicId}/iniciar', [PatientQueueController::class, 'select'])
        ->middleware('record.context:ingresos_pacientes,intakePublicId,update')->name('patients.queue.select');
    Route::get('/atencion-medica/cola', [PatientMedicalConsultationQueueController::class, 'index'])
        ->name('patients.consultations.queue');
    Route::get('/pacientes/cola-medica', fn () => redirect()->route('patients.consultations.queue'))->name('patients.consultations.queue.legacy');
    Route::post('/atencion-medica/episodios/{intakePublicId}/tomar', [PatientMedicalConsultationQueueController::class, 'select'])
        ->middleware('record.context:ingresos_pacientes,intakePublicId,update')->name('patients.consultations.select');
    Route::post('/atencion-medica/episodios/{intakePublicId}/iniciar-consulta', [PatientMedicalConsultationQueueController::class, 'start'])
        ->middleware('record.context:ingresos_pacientes,intakePublicId,update')->name('patients.consultations.start');
    Route::get('/atencion-medica/episodios/{intakePublicId}', [PatientMedicalConsultationQueueController::class, 'openEpisode'])
        ->middleware('record.context:ingresos_pacientes,intakePublicId,update')->name('patients.consultations.episode');
    Route::get('/seguimientos', [PatientFollowUpController::class, 'index'])->name('patients.followups.index');
    Route::get('/seguimientos/{intakePublicId}/{consultationPublicId}/crear-episodio', [PatientFollowUpController::class, 'create'])
        ->middleware('record.context:ingresos_pacientes,intakePublicId,update')->name('patients.followups.create');
    Route::post('/seguimientos/{intakePublicId}/{consultationPublicId}/crear-episodio', [PatientFollowUpController::class, 'store'])
        ->middleware('record.context:ingresos_pacientes,intakePublicId,update')->name('patients.followups.store');
    Route::get('/pacientes/{patientPublicId}/ingresos/{intakePublicId}/consultas/{consultationPublicId}', [PatientMedicalConsultationController::class, 'show'])
        ->middleware('record.context:ingresos_pacientes,intakePublicId,update')->name('patients.consultations.show');
    Route::post('/pacientes/{patientPublicId}/ingresos/{intakePublicId}/consultas/{consultationPublicId}', [PatientMedicalConsultationController::class, 'store'])
        ->middleware('record.context:ingresos_pacientes,intakePublicId,update')->name('patients.consultations.store');
    Route::post('/pacientes/{patientPublicId}/ingresos/{intakePublicId}/consultas/{consultationPublicId}/programas', [HealthProgramEnrollmentController::class, 'enrollFromConsultation'])
        ->middleware('record.context:ingresos_pacientes,intakePublicId,update')->name('patients.consultations.programs.enroll');
    Route::get('/pacientes/{patientPublicId}/ingresos/{intakePublicId}/evaluacion', [PatientAssessmentController::class, 'create'])
        ->middleware('record.context:ingresos_pacientes,intakePublicId,update')->name('patients.assessments.create');
    Route::post('/pacientes/{patientPublicId}/ingresos/{intakePublicId}/evaluaciones', [PatientAssessmentController::class, 'store'])
        ->middleware('record.context:ingresos_pacientes,intakePublicId,update')->name('patients.assessments.store');
    Route::post('/pacientes/{patientPublicId}/ingresos', [PatientIntakeController::class, 'store'])
        ->middleware('record.context:pacientes,patientPublicId,create')->name('patients.intakes.store');
    Route::get('/pacientes/{patientPublicId}/ingresos/{intakePublicId}/documento', [PatientIntakeDocumentController::class, 'show'])
        ->middleware('record.context:ingresos_pacientes,intakePublicId')->name('patients.intakes.document');
    Route::patch('/pacientes/{patientPublicId}/ingresos/{intakePublicId}/estado', [PatientIntakeController::class, 'updateState'])
        ->middleware('record.context:ingresos_pacientes,intakePublicId,update')
        ->name('patients.intakes.state');
    Route::get('/fichas/{fichaPublicId}', [PatientFileController::class, 'show'])
        ->middleware('record.context:fichas,fichaPublicId,view,sede_id,tipo_registro')->name('patients.file');
    Route::get('/pacientes/{patientPublicId}/editar', [PatientController::class, 'edit'])
        ->middleware('record.context:pacientes,patientPublicId')->name('patients.edit');
    Route::put('/pacientes/{patientPublicId}', [PatientController::class, 'update'])
        ->middleware('record.context:pacientes,patientPublicId')->name('patients.update');

    Route::get('/personal', [ProfessionalController::class, 'index'])->defaults('screen', 'list')->name('professionals.index');
    Route::get('/personal/crear', [ProfessionalController::class, 'index'])->defaults('screen', 'create')->name('professionals.create');
    Route::post('/personal', [ProfessionalController::class, 'store'])->name('professionals.store');
    Route::get('/personal/{professionalPublicId}/editar', [ProfessionalController::class, 'edit'])
        ->middleware('record.context:personal,professionalPublicId')->name('professionals.edit');
    Route::put('/personal/{professionalPublicId}', [ProfessionalController::class, 'update'])
        ->middleware('record.context:personal,professionalPublicId')->name('professionals.update');
    Route::patch('/personal/{professionalPublicId}/estado', [ProfessionalController::class, 'toggle'])
        ->middleware('record.context:personal,professionalPublicId')->name('professionals.toggle');

    Route::get('/recetas', [PrescriptionController::class, 'index'])->defaults('screen', 'list')->name('recipes.index');
    Route::get('/recetas/crear', [PrescriptionController::class, 'index'])->defaults('screen', 'create')->name('recipes.create');
    Route::get('/recetas/consulta/{patientPublicId}/{intakePublicId}/{consultationPublicId}/crear', [PrescriptionCreationController::class, 'createFromConsultation'])
        ->middleware('record.context:ingresos_pacientes,intakePublicId,update')->name('recipes.consultation.create');
    Route::post('/recetas/consulta/{patientPublicId}/{intakePublicId}/{consultationPublicId}', [PrescriptionCreationController::class, 'storeFromConsultation'])
        ->middleware('record.context:ingresos_pacientes,intakePublicId,update')->name('recipes.consultation.store');
    Route::get('/api/recetas/productos', [PrescriptionController::class, 'searchProducts'])
        ->middleware('throttle:60,1')->name('recipes.products.search');
    Route::post('/recetas/paciente/{patientPublicId}', [PrescriptionCreationController::class, 'store'])
        ->middleware('record.context:pacientes,patientPublicId,create')->name('recipes.store');
    Route::get('/recetas/{prescriptionPublicId}/imprimir', [PrescriptionController::class, 'print'])
        ->middleware('record.context:recetas,prescriptionPublicId')->name('recipes.print');
    Route::get('/tratamientos', [TreatmentController::class, 'index'])->name('treatments.index');
    Route::get('/tratamientos/crear', [TreatmentController::class, 'create'])->name('treatments.create');
    Route::post('/tratamientos', [TreatmentController::class, 'store'])->name('treatments.store');
    Route::get('/api/tratamientos/opciones-paciente', [TreatmentController::class, 'patientOptions'])
        ->middleware('throttle:60,1')->name('treatments.patient-options');
    Route::get('/tratamientos/{treatmentPublicId}', [TreatmentController::class, 'show'])
        ->middleware('record.context:tratamientos,treatmentPublicId')->name('treatments.show');
    Route::get('/tratamientos/{treatmentPublicId}/editar', [TreatmentController::class, 'edit'])
        ->middleware('record.context:tratamientos,treatmentPublicId')->name('treatments.edit');
    Route::put('/tratamientos/{treatmentPublicId}', [TreatmentController::class, 'update'])
        ->middleware('record.context:tratamientos,treatmentPublicId,update')->name('treatments.update');

    Route::get('/programas', [HealthProgramController::class, 'index'])->defaults('screen', 'programs')->name('programs.index');
    Route::get('/programas/afiliaciones', [HealthProgramController::class, 'index'])->defaults('screen', 'affiliations')->name('programs.affiliations.index');
    Route::get('/programas/crear', [HealthProgramController::class, 'index'])->defaults('screen', 'create')->name('programs.create');
    Route::get('/programas/{programPublicId}/editar', [HealthProgramController::class, 'index'])->middleware('record.context:programas,programPublicId')->defaults('screen', 'edit')->name('programs.edit');
    Route::post('/programas', [HealthProgramController::class, 'store'])->name('programs.store');
    Route::put('/programas/{programPublicId}', [HealthProgramController::class, 'update'])->middleware('record.context:programas,programPublicId,update')->name('programs.update');
    Route::patch('/programas/{programPublicId}/estado', [HealthProgramController::class, 'toggle'])->middleware('record.context:programas,programPublicId,update')->name('programs.toggle');

    Route::get('/personas-autorizadas', [AuthorizedPersonController::class, 'index'])->defaults('screen', 'list')->name('authorized-people.index');
    Route::get('/personas-autorizadas/crear', [AuthorizedPersonController::class, 'index'])->defaults('screen', 'create')->name('authorized-people.create');
    Route::post('/personas-autorizadas', [AuthorizedPersonController::class, 'store'])->name('authorized-people.store');
    Route::get('/personas-autorizadas/{authorizedPersonPublicId}/editar', [AuthorizedPersonController::class, 'edit'])->middleware('record.context:personas_autorizadas,authorizedPersonPublicId')->name('authorized-people.edit');
    Route::put('/personas-autorizadas/{authorizedPersonPublicId}', [AuthorizedPersonController::class, 'update'])->middleware('record.context:personas_autorizadas,authorizedPersonPublicId,update')->name('authorized-people.update');
    Route::patch('/personas-autorizadas/{authorizedPersonPublicId}/estado', [AuthorizedPersonController::class, 'toggle'])->middleware('record.context:personas_autorizadas,authorizedPersonPublicId,update')->name('authorized-people.toggle');

    Route::get('/remesas', [SupplyController::class, 'index'])->defaults('screen', 'shipments')->name('supplies.index');
    Route::get('/remesas/solicitudes', [SupplyController::class, 'index'])->defaults('screen', 'requests')->name('supplies.requests.index');
    Route::get('/remesas/solicitudes/crear', [SupplyController::class, 'index'])->defaults('screen', 'request-create')->name('supplies.requests.create');
    Route::get('/remesas/solicitudes/{requestPublicId}/detalle', [SupplyController::class, 'showRequest'])
        ->middleware('record.context:reposiciones,requestPublicId')->name('supplies.requests.show');
    Route::get('/api/remesas/solicitudes/productos', [SupplyController::class, 'searchRequestProducts'])
        ->middleware('throttle:60,1')->name('supplies.requests.products.search');
    Route::get('/api/remesas/productos', [SupplyController::class, 'searchReceiptProducts'])
        ->middleware('throttle:60,1')->name('supplies.receive.products.search');
    Route::get('/remesas/recepcion', [SupplyController::class, 'index'])->defaults('screen', 'receive')->name('supplies.receive.form');
    Route::get('/remesas/{shipmentPublicId}/detalle', [SupplyController::class, 'showShipment'])
        ->middleware('record.context:remesas,shipmentPublicId')->name('supplies.shipments.show');
    Route::get('/remesas/{shipmentPublicId}/documentos/{documentId}', [SupplyController::class, 'downloadShipmentDocument'])
        ->whereNumber('documentId')->middleware('record.context:remesas,shipmentPublicId')->name('supplies.shipments.documents.show');
    Route::post('/remesas/{shipmentPublicId}/detalle/{detailId}/resolver', [SupplyController::class, 'resolveReceipt'])
        ->whereNumber('detailId')->middleware('record.context:remesas,shipmentPublicId,update')->name('supplies.shipments.resolve');
    Route::post('/remesas/solicitudes', [SupplyController::class, 'storeRequest'])->name('supplies.requests.store');
    Route::post('/remesas/solicitudes/{requestPublicId}/resolver', [SupplyController::class, 'resolveRequest'])
        ->whereUuid('requestPublicId')->middleware('record.context:reposiciones,requestPublicId,update')->name('supplies.requests.resolve');
    Route::post('/remesas/recepcion', [SupplyController::class, 'receive'])->name('supplies.receive');

    Route::get('/alertas', [AlertController::class, 'home'])->name('alerts.index');
    Route::get('/alertas/mapa', [AlertController::class, 'index'])->name('alerts.map');
    Route::get('/alertas/historial', [AlertController::class, 'history'])->name('alerts.history');
    Route::get('/alertas/historial/excel', [AlertController::class, 'exportHistory'])->name('alerts.history.export');
    Route::get('/alertas/{alertPublicId}', [AlertController::class, 'show'])->middleware('record.context:alertas,alertPublicId')->name('alerts.show');
    Route::get('/alertas/{alertPublicId}/solicitar-retiro', [AlertController::class, 'requestExpiryWithdrawal'])
        ->middleware('record.context:alertas,alertPublicId,update')->name('alerts.expiry-withdrawal');
    Route::post('/alertas/{alertPublicId}/solicitar-reposicion', [AlertController::class, 'replenish'])->middleware('record.context:alertas,alertPublicId,update')->name('alerts.replenish');
    Route::patch('/alertas/{alertPublicId}/asignar', [AlertController::class, 'assign'])->middleware('record.context:alertas,alertPublicId,update')->name('alerts.assign');
    Route::patch('/alertas/{alertPublicId}/reconocer', [AlertController::class, 'acknowledge'])->middleware('record.context:alertas,alertPublicId,update')->name('alerts.acknowledge');
    Route::post('/alertas/{alertPublicId}/seguimiento', [AlertController::class, 'follow'])->middleware('record.context:alertas,alertPublicId,update')->name('alerts.follow');

    Route::get('/reportes/entregas', [ReportController::class, 'index'])->defaults('screen', 'deliveries')->name('reports.deliveries');
    Route::get('/reportes/existencias', [ReportController::class, 'index'])->defaults('screen', 'stock')->name('reports.stock');
    Route::get('/reportes/movimientos', [ReportController::class, 'index'])->defaults('screen', 'movements')->name('reports.movements');
    Route::get('/reportes/kardex', [ReportController::class, 'index'])->defaults('screen', 'kardex')->name('reports.kardex');
    Route::get('/reportes/controlados', [ReportController::class, 'index'])->defaults('screen', 'controlled')->name('reports.controlled');
    Route::get('/reportes/exportar', [ReportController::class, 'export'])->name('reports.export');
    Route::get('/libro-digital', [ControlledLedgerController::class, 'index'])->defaults('screen', 'movements')->name('controlled-ledger.index');
    Route::get('/libro-digital/registrar', [ControlledLedgerController::class, 'index'])->defaults('screen', 'create')->name('controlled-ledger.create');
    Route::get('/libro-digital/conciliar', [ControlledLedgerController::class, 'index'])->defaults('screen', 'reconcile')->name('controlled-ledger.reconcile.form');
    Route::post('/libro-digital', [ControlledLedgerController::class, 'store'])->name('controlled-ledger.store');
    Route::post('/libro-digital/conciliar', [ControlledLedgerController::class, 'reconcile'])->name('controlled-ledger.reconcile');

    Route::get('/inventario', [InventoryController::class, 'index'])->defaults('screen', 'stock')->name('inventory.index');
    Route::get('/inventario/institucional', InstitutionalInventoryController::class)->name('inventory.institutional');
    Route::get('/inventario/institucional/productos/{productId}/sedes', [InstitutionalInventoryController::class, 'productSites'])
        ->whereNumber('productId')->name('inventory.institutional.product-sites');
    Route::get('/inventario/catalogo', [ProductController::class, 'index'])->name('inventory.catalog');
    Route::get('/inventario/ubicaciones', [LocationController::class, 'index'])->name('locations.index');
    Route::get('/inventario/ubicaciones/crear', [LocationController::class, 'create'])->name('locations.create');
    Route::post('/inventario/ubicaciones', [LocationController::class, 'store'])->name('locations.store');
    Route::get('/inventario/ubicaciones/{locationPublicId}/editar', [LocationController::class, 'edit'])->middleware('record.context:catalogo,locationPublicId')->name('locations.edit');
    Route::put('/inventario/ubicaciones/{locationPublicId}', [LocationController::class, 'update'])->middleware('record.context:catalogo,locationPublicId,update')->name('locations.update');
    Route::get('/categorias-producto', [CategoryController::class, 'index'])->name('categories.index');
    Route::get('/categorias-producto/crear', [CategoryController::class, 'create'])->name('categories.create');
    Route::get('/productos/crear', [ProductController::class, 'create'])->name('products.create');
    Route::get('/inventario/recepcion', /* Define la acción que atiende la ruta. */ fn () => redirect()->route('supplies.receive.form'))->name('inventory.receive.form');
    Route::get('/inventario/traspasos', [InventoryOperationController::class, 'transferRequests'])->name('inventory.transfers.index');
    Route::get('/inventario/traspasos/crear', [InventoryOperationController::class, 'createTransfer'])->name('inventory.transfer.form');
    Route::get('/inventario/opciones/traspaso', [InventoryOperationController::class, 'transferLotOptions'])->middleware('throttle:60,1')->name('inventory.transfer.options');
    Route::get('/inventario/opciones/ajuste', [InventoryOperationController::class, 'adjustmentLotOptions'])->middleware('throttle:60,1')->name('inventory.adjust.options');
    Route::get('/inventario/ajustes', [InventoryAdjustmentRequestController::class, 'index'])->name('inventory.adjustments.index');
    Route::get('/inventario/ajustes/crear', [InventoryOperationController::class, 'createAdjustment'])->name('inventory.adjust.form');
    Route::get('/inventario/ajustes/{adjustmentGroupPublicId}', [InventoryAdjustmentRequestController::class, 'show'])
        ->middleware('record.context:ajustes,adjustmentGroupPublicId')
        ->name('inventory.adjustments.show');
    Route::get('/api/inventario', [InventoryController::class, 'apiIndex'])->name('inventory.api.index');
    Route::get('/api/medicamentos/{productPublicId}/lotes', [InventoryController::class, 'apiProductLots'])
        ->middleware('record.context:productos,productPublicId')
        ->name('products.api.lots');
    Route::get('/api/productos/{productPublicId}/fefo', [InventoryController::class, 'apiFefoLots'])
        ->middleware('record.context:productos,productPublicId')
        ->name('products.api.fefo');
    Route::get('/api/dispensaciones/productos/{productPublicId}/fefo', [InventoryController::class, 'apiFefoLots'])
        ->middleware('throttle:120,1')
        ->name('dispensations.products.fefo');
    Route::get('/productos/buscar-codigo-barra', BarcodeLookupController::class)->name('products.barcode.lookup');
    Route::post('/categorias-producto', [CategoryController::class, 'store'])->name('categories.store');
    Route::get('/categorias-producto/{categoryPublicId}/editar', [CategoryController::class, 'edit'])->middleware('record.context:catalogo,categoryPublicId')->name('categories.edit');
    Route::put('/categorias-producto/{categoryPublicId}', [CategoryController::class, 'update'])->middleware('record.context:catalogo,categoryPublicId,update')->name('categories.update');
    Route::post('/productos', [ProductController::class, 'store'])->name('products.store');
    Route::get('/productos/{productPublicId}/existencias', [InventoryController::class, 'productStock'])
        ->middleware('record.context:productos,productPublicId,view,page,per_page')
        ->name('products.stock');
    Route::put('/productos/{productPublicId}/limites-stock', [InventoryOperationController::class, 'updateStockLimits'])->middleware('record.context:productos,productPublicId,update')->name('products.stock-limits.update');
    Route::get('/productos/{productPublicId}/editar', [ProductController::class, 'edit'])->middleware('record.context:productos,productPublicId')->name('products.edit');
    Route::put('/productos/{productPublicId}', [ProductController::class, 'update'])->middleware('record.context:productos,productPublicId,update')->name('products.update');
    Route::post('/inventario/recepciones', [InventoryOperationController::class, 'receive'])->name('inventory.receive');
    Route::post('/inventario/ajustes', [InventoryOperationController::class, 'adjust'])->name('inventory.adjust');
    Route::patch('/inventario/ajustes/{adjustmentPublicId}/resolver', [InventoryOperationController::class, 'resolveAdjustment'])->middleware('record.context:ajustes,adjustmentPublicId,update')->name('inventory.adjustments.resolve');
    Route::post('/inventario/traspasos', [InventoryOperationController::class, 'transfer'])->name('inventory.transfer');

    Route::get('/carros', [CartController::class, 'index'])->defaults('screen', 'stock')->name('carts.index');
    Route::get('/carros/paro/uso', [CartController::class, 'index'])->defaults('screen', 'usage')->name('carts.usage.index');
    Route::get('/carros/paro/salidas/crear', [CartController::class, 'index'])->defaults('screen', 'paro-create')->name('carts.paro.create');
    Route::get('/carros/tratamientos/crear', fn () => redirect()->route('treatments.create'))->name('carts.treatments.create');
    Route::get('/carros/unidosis', [CartController::class, 'index'])->defaults('screen', 'preparations')->name('carts.unidosis.index');
    Route::get('/carros/unidosis/preparar', [CartController::class, 'index'])->defaults('screen', 'unidosis-create')->name('carts.unidosis.create');
    Route::get('/carros/unidosis/{preparationPublicId}/imprimir', [CartController::class, 'printUnidosis'])
        ->middleware('record.context:unidosis,preparationPublicId')->name('carts.unidosis.print');
    Route::post('/carros/tratamientos', [CartController::class, 'storeTreatment'])->name('carts.treatments.store');
    Route::post('/carros/unidosis', [CartController::class, 'prepare'])->name('carts.unidosis.prepare');
    Route::patch('/carros/unidosis/{preparationPublicId}/confirmar', [CartController::class, 'confirm'])
        ->middleware('record.context:unidosis,preparationPublicId')->name('carts.unidosis.confirm');
    Route::post('/carros/paro/salidas', [CartController::class, 'dispenseFromParo'])->name('carts.paro.dispense');

    Route::get('/dispensaciones', [DispensationController::class, 'index'])->defaults('screen', 'create')->name('dispensations.index');
    Route::get('/dispensaciones/entregas', [DispensationController::class, 'index'])->defaults('screen', 'deliveries')->name('dispensations.deliveries');
    Route::get('/api/pacientes/{patientPublicId}/dispensacion-opciones', [DispensationController::class, 'patientOptions'])
        ->middleware('record.context:pacientes,patientPublicId')->name('dispensations.patient-options');
    Route::get('/dispensaciones/paciente/{patientPublicId}', [DispensationController::class, 'selectPatient'])
        ->middleware('record.context:pacientes,patientPublicId')->name('dispensations.select-patient');
    Route::get('/api/dispensaciones/productos', [DispensationController::class, 'searchProducts'])
        ->middleware('throttle:60,1')->name('dispensations.products.search');
    Route::post('/dispensaciones/paciente/{patientPublicId}', [DispensationController::class, 'store'])
        ->middleware('record.context:pacientes,patientPublicId,create')->name('dispensations.store');
    Route::get('/ordenes-entrega/{orderPublicId}', [DeliveryOrderController::class, 'show'])
        ->middleware('record.context:entregas,orderPublicId')->name('delivery-orders.show');
    Route::get('/ordenes-entrega/{orderPublicId}/imprimir', [DeliveryOrderController::class, 'receipt'])
        ->middleware('record.context:entregas,orderPublicId')->name('delivery-orders.receipt');
    Route::get('/ordenes-entrega/{orderPublicId}/etiquetas', [DeliveryOrderController::class, 'labels'])
        ->middleware('record.context:entregas,orderPublicId')->name('delivery-orders.labels');
    Route::get('/ordenes-entrega/{orderPublicId}/detalle/{detailPublicId}/etiqueta', [DeliveryOrderController::class, 'label'])
        ->middleware('record.context:entregas,orderPublicId')->name('delivery-orders.label');

    Route::get('/modulos/{module}', [ModuleController::class, 'show'])
        ->whereIn('module', ['administracion'])
        ->name('modules.show');
    Route::get('/modulos/{module}/pagina/{page}', [ModuleController::class, 'show'])
        ->whereIn('module', ['administracion'])->whereNumber('page')
        ->name('modules.show.page');
    Route::get('/usuarios', [ModuleController::class, 'show'])
        ->defaults('module', 'administracion')
        ->defaults('screen', 'list')
        ->middleware('record.site-scope:usuarios,view,buscar,estado,rol_id,page,per_page')
        ->name('users.index');
    Route::get('/modulos/administracion/usuarios/crear', [ModuleController::class, 'show'])
        ->defaults('module', 'administracion')
        ->defaults('screen', 'create-user')
        ->middleware('record.site-scope:usuarios,create')
        ->name('users.create');
    Route::post('/usuarios', [UserManagementController::class, 'storeUser'])
        ->middleware('record.site-scope:usuarios,create')->name('users.store');
    Route::get('/usuarios/{userPublicId}/editar', [UserManagementController::class, 'editUser'])->middleware('record.context:usuarios,userPublicId')->name('users.edit');
    Route::put('/usuarios/{userPublicId}', [UserManagementController::class, 'updateUser'])->middleware('record.context:usuarios,userPublicId,update')->name('users.update');
    Route::patch('/usuarios/{userPublicId}/estado', [UserManagementController::class, 'toggleUser'])->middleware('record.context:usuarios,userPublicId,update')->name('users.toggle');
    Route::get('/roles', [RolePermissionController::class, 'index'])
        ->middleware('record.site-scope:roles,view')->name('roles.index');
    Route::get('/roles/crear', [RolePermissionController::class, 'create'])
        ->middleware('record.site-scope:roles,create')->name('roles.create');
    Route::post('/roles', [RolePermissionController::class, 'store'])
        ->middleware('record.site-scope:roles,create')->name('roles.store');
    Route::get('/roles/{rolePublicId}/permisos', [RolePermissionController::class, 'showPermissions'])
        ->middleware('record.context:roles,rolePublicId')->name('roles.permissions.show');
    Route::get('/permisos', [RolePermissionController::class, 'index'])
        ->middleware('record.site-scope:roles,view')->name('permissions.index');
    Route::put('/roles/{rolePublicId}/permisos', [RolePermissionController::class, 'updatePermissions'])
        ->middleware('record.context:roles,rolePublicId,update')->name('roles.permissions.update');
    Route::patch('/roles/{rolePublicId}/estado', [RolePermissionController::class, 'toggleStatus'])
        ->middleware('record.context:roles,rolePublicId,update')->name('roles.toggle');

    Route::post('/pacientes/buscar', [PatientController::class, 'index'])->name('patients.pagination.search');
    Route::get('/pacientes/pagina/{page}', [PatientController::class, 'index'])
        ->whereNumber('page')->defaults('screen', 'list')->name('patients.index.page');
    Route::get('/seguimientos/pagina/{page}', [PatientFollowUpController::class, 'index'])
        ->whereNumber('page')->name('patients.followups.index.page');
    Route::post('/seguimientos/buscar', [PatientFollowUpController::class, 'index'])->name('patients.followups.pagination.search');
    Route::get('/evaluacion-inicial/cola/pendientes/pagina/{page}', [PatientQueueController::class, 'index'])
        ->whereNumber('page')->name('patients.queue.waiting.page');
    Route::get('/evaluacion-inicial/cola/en-evaluacion/pagina/{page}', [PatientQueueController::class, 'index'])
        ->whereNumber('page')->name('patients.queue.progress.page');
    Route::get('/atencion-medica/cola/disponibles/pagina/{page}', [PatientMedicalConsultationQueueController::class, 'index'])
        ->whereNumber('page')->name('patients.consultations.available.page');
    Route::get('/atencion-medica/cola/asignados/pagina/{page}', [PatientMedicalConsultationQueueController::class, 'index'])
        ->whereNumber('page')->name('patients.consultations.assigned.page');
    Route::get('/atencion-medica/cola/en-consulta/pagina/{page}', [PatientMedicalConsultationQueueController::class, 'index'])
        ->whereNumber('page')->name('patients.consultations.in-progress.page');
    Route::post('/personal/buscar', [ProfessionalController::class, 'index'])->name('professionals.pagination.search');
    Route::get('/personal/pagina/{page}', [ProfessionalController::class, 'index'])
        ->whereNumber('page')->defaults('screen', 'list')->name('professionals.index.page');
    Route::post('/recetas/buscar', [PrescriptionController::class, 'index'])->name('recipes.pagination.search');
    Route::get('/recetas/pagina/{page}', [PrescriptionController::class, 'index'])
        ->whereNumber('page')->defaults('screen', 'list')->name('recipes.index.page');
    Route::post('/tratamientos/buscar', [TreatmentController::class, 'index'])->name('treatments.pagination.search');
    Route::get('/tratamientos/pagina/{page}', [TreatmentController::class, 'index'])
        ->whereNumber('page')->name('treatments.index.page');
    Route::post('/personas-autorizadas/buscar', [AuthorizedPersonController::class, 'index'])->name('authorized-people.pagination.search');
    Route::get('/personas-autorizadas/pagina/{page}', [AuthorizedPersonController::class, 'index'])
        ->whereNumber('page')->defaults('screen', 'list')->name('authorized-people.index.page');
    Route::get('/programas/afiliaciones/pagina/{page}', [HealthProgramController::class, 'index'])
        ->whereNumber('page')->defaults('screen', 'affiliations')->name('programs.affiliations.index.page');
    Route::post('/programas/afiliaciones/buscar', [HealthProgramController::class, 'index'])
        ->defaults('screen', 'affiliations')->name('programs.affiliations.pagination.search');
    Route::get('/alertas/mapa/pagina/{page}', [AlertController::class, 'index'])
        ->whereNumber('page')->name('alerts.map.page');
    Route::post('/alertas/mapa/buscar', [AlertController::class, 'index'])->name('alerts.map.pagination.search');
    Route::get('/alertas/historial/pagina/{page}', [AlertController::class, 'history'])
        ->whereNumber('page')->name('alerts.history.page');
    Route::post('/alertas/historial/buscar', [AlertController::class, 'history'])->name('alerts.history.pagination.search');
    Route::get('/reportes/entregas/pagina/{page}', [ReportController::class, 'index'])
        ->whereNumber('page')->defaults('screen', 'deliveries')->name('reports.deliveries.page');
    Route::post('/reportes/entregas/buscar', [ReportController::class, 'index'])
        ->defaults('screen', 'deliveries')->name('reports.deliveries.pagination.search');
    Route::get('/reportes/movimientos/pagina/{page}', [ReportController::class, 'index'])
        ->whereNumber('page')->defaults('screen', 'movements')->name('reports.movements.page');
    Route::post('/reportes/movimientos/buscar', [ReportController::class, 'index'])
        ->defaults('screen', 'movements')->name('reports.movements.pagination.search');
    Route::get('/reportes/controlados/pagina/{page}', [ReportController::class, 'index'])
        ->whereNumber('page')->defaults('screen', 'controlled')->name('reports.controlled.page');
    Route::get('/reportes/kardex/pagina/{page}', [ReportController::class, 'index'])
        ->whereNumber('page')->defaults('screen', 'kardex')->name('reports.kardex.page');
    Route::post('/reportes/kardex/buscar', [ReportController::class, 'index'])
        ->defaults('screen', 'kardex')->name('reports.kardex.pagination.search');
    Route::get('/reportes/kardex/historial-pagina/{page}', [ReportController::class, 'index'])
        ->whereNumber('page')->defaults('screen', 'kardex')->name('reports.kardex.archived.page');
    Route::get('/reportes/kardex/conciliacion-pagina/{page}', [ReportController::class, 'index'])
        ->whereNumber('page')->defaults('screen', 'kardex')->name('reports.kardex.reconciliation.page');
    Route::get('/libro-digital/pagina/{page}', [ControlledLedgerController::class, 'index'])
        ->whereNumber('page')->defaults('screen', 'movements')->name('controlled-ledger.index.page');
    Route::get('/dispensaciones/entregas/pagina/{page}', [DispensationController::class, 'index'])
        ->whereNumber('page')->defaults('screen', 'deliveries')->name('dispensations.deliveries.page');
    Route::post('/dispensaciones/entregas/buscar', [DispensationController::class, 'index'])
        ->defaults('screen', 'deliveries')->name('dispensations.deliveries.pagination.search');
    Route::post('/remesas/buscar', [SupplyController::class, 'index'])
        ->defaults('screen', 'shipments')->name('supplies.pagination.search');
    Route::get('/remesas/pagina/{page}', [SupplyController::class, 'index'])
        ->whereNumber('page')->defaults('screen', 'shipments')->name('supplies.index.page');
    Route::post('/remesas/solicitudes/buscar', [SupplyController::class, 'index'])
        ->defaults('screen', 'requests')->name('supplies.requests.pagination.search');
    Route::get('/remesas/solicitudes/pagina/{page}', [SupplyController::class, 'index'])
        ->whereNumber('page')->defaults('screen', 'requests')->name('supplies.requests.index.page');
    Route::get('/carros/paro/uso/pagina/{page}', [CartController::class, 'index'])
        ->whereNumber('page')->defaults('screen', 'usage')->name('carts.usage.index.page');
    Route::post('/carros/paro/uso/buscar', [CartController::class, 'index'])
        ->defaults('screen', 'usage')->name('carts.usage.pagination.search');
    Route::get('/carros/unidosis/pagina/{page}', [CartController::class, 'index'])
        ->whereNumber('page')->defaults('screen', 'preparations')->name('carts.unidosis.index.page');
    Route::post('/carros/unidosis/buscar', [CartController::class, 'index'])
        ->defaults('screen', 'preparations')->name('carts.unidosis.pagination.search');
    Route::get('/inventario/pagina/{page}', [InventoryController::class, 'index'])
        ->whereNumber('page')->defaults('screen', 'stock')->name('inventory.index.page');
    Route::get('/administracion-institucional/seguridad-cuentas/pagina/{page}', [InstitutionalAccountSecurityController::class, 'index'])
        ->whereNumber('page')->name('institutional-account-security.index.page');

    Route::get('/pagina/{page}', DashboardController::class)
        ->whereNumber('page')->name('dashboard.page');
    Route::get('/inventario/catalogo/pagina/{page}', [ProductController::class, 'index'])
        ->whereNumber('page')->name('inventory.catalog.page');
    Route::get('/inventario/ubicaciones/pagina/{page}', [LocationController::class, 'index'])
        ->whereNumber('page')->name('locations.index.page');
    Route::get('/categorias-producto/pagina/{page}', [CategoryController::class, 'index'])
        ->whereNumber('page')->name('categories.index.page');
    Route::get('/inventario/institucional/pagina/{page}', InstitutionalInventoryController::class)
        ->whereNumber('page')->name('inventory.institutional.page');
    Route::get('/inventario/traspasos/pagina/{page}', [InventoryOperationController::class, 'transferRequests'])
        ->whereNumber('page')->name('inventory.transfers.index.page');
    Route::get('/inventario/ajustes/pagina/{page}', [InventoryAdjustmentRequestController::class, 'index'])
        ->whereNumber('page')->name('inventory.adjustments.index.page');
    Route::get('/reportes/existencias/pagina/{page}', [ReportController::class, 'index'])
        ->whereNumber('page')->defaults('screen', 'stock')->name('reports.stock.page');
    Route::get('/carros/pagina/{page}', [CartController::class, 'index'])
        ->whereNumber('page')->defaults('screen', 'stock')->name('carts.index.page');
    Route::get('/programas/pagina/{page}', [HealthProgramController::class, 'index'])
        ->whereNumber('page')->defaults('screen', 'programs')->name('programs.index.page');
});

Route::fallback(/* Define la acción que atiende la ruta. */ fn () => response()->view('errors.404', [], 404));
