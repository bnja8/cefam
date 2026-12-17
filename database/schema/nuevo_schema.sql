-- Schema snapshot generated from the local MySQL database.
-- The 2027_01_02 receipt and prescription constraints below reflect their migrations;
-- they were validated on SQLite, not against a live MySQL instance in this run.
SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS=0;

CREATE TABLE `alertas` (
  `alerta_id` bigint NOT NULL AUTO_INCREMENT,
  `tipo_alerta` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `prioridad` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `producto_id` bigint DEFAULT NULL,
  `lote_id` bigint DEFAULT NULL,
  `ubicacion_id` bigint DEFAULT NULL,
  `responsable_rut` varchar(12) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `estado` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `clave_deduplicacion` varchar(180) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `reconocida_por_rut` varchar(12) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `fecha_generacion` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `nivel_actual` decimal(12,2) DEFAULT NULL,
  `mensaje` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `atendida` tinyint(1) NOT NULL DEFAULT '0',
  `atendida_por_rut` varchar(12) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `atendida_at` timestamp NULL DEFAULT NULL,
  `resuelta_at` timestamp NULL DEFAULT NULL,
  `reconocida_en` timestamp NULL DEFAULT NULL,
  `detectada_en` timestamp NULL DEFAULT NULL,
  `ultima_evaluacion_en` timestamp NULL DEFAULT NULL,
  `public_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sede_id` bigint DEFAULT NULL,
  PRIMARY KEY (`alerta_id`),
  UNIQUE KEY `alertas_public_id_unique` (`public_id`),
  KEY `fk_alertas_producto_id` (`producto_id`),
  KEY `fk_alertas_lote_id` (`lote_id`),
  KEY `fk_alertas_ubicacion_id` (`ubicacion_id`),
  KEY `fk_alertas_atendida_por_rut` (`atendida_por_rut`),
  KEY `idx_alertas_producto_ubicacion_estado` (`tipo_alerta`,`producto_id`,`ubicacion_id`,`atendida`),
  KEY `idx_alertas_resuelta_fecha` (`resuelta_at`,`fecha_generacion`),
  KEY `idx_alertas_resuelta_responsable_fecha` (`resuelta_at`,`responsable_rut`,`fecha_generacion`),
  KEY `idx_alertas_tipo_resuelta_atendida` (`tipo_alerta`,`resuelta_at`,`atendida`),
  KEY `alertas_sede_id_index` (`sede_id`),
  KEY `alertas_responsable_fk` (`responsable_rut`),
  KEY `alertas_reconocida_por_fk` (`reconocida_por_rut`),
  KEY `alertas_lot_product_fk` (`lote_id`,`producto_id`),
  KEY `alertas_location_site_fk` (`ubicacion_id`,`sede_id`),
  CONSTRAINT `alertas_reconocida_por_fk` FOREIGN KEY (`reconocida_por_rut`) REFERENCES `usuarios` (`rut`),
  CONSTRAINT `alertas_responsable_fk` FOREIGN KEY (`responsable_rut`) REFERENCES `usuarios` (`rut`),
  CONSTRAINT `alertas_sede_fk` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`sede_id`),
  CONSTRAINT `fk_alertas_atendida_por_rut` FOREIGN KEY (`atendida_por_rut`) REFERENCES `usuarios` (`rut`),
  CONSTRAINT `fk_alertas_lote_id` FOREIGN KEY (`lote_id`) REFERENCES `lotes` (`lote_id`),
  CONSTRAINT `fk_alertas_producto_id` FOREIGN KEY (`producto_id`) REFERENCES `productos` (`producto_id`),
  CONSTRAINT `fk_alertas_ubicacion_id` FOREIGN KEY (`ubicacion_id`) REFERENCES `ubicaciones` (`ubicacion_id`),
  CONSTRAINT `alertas_lot_product_fk` FOREIGN KEY (`lote_id`, `producto_id`) REFERENCES `lotes` (`lote_id`, `producto_id`),
  CONSTRAINT `alertas_location_site_fk` FOREIGN KEY (`ubicacion_id`, `sede_id`) REFERENCES `ubicaciones` (`ubicacion_id`, `sede_id`),
  CONSTRAINT `alertas_tipo_alerta_check` CHECK ((`tipo_alerta` in (_utf8mb4'STOCK_CRITICO',_utf8mb4'VENCIMIENTO',_utf8mb4'DESCUADRE_CONTROLADO',_utf8mb4'SIN_EXISTENCIAS',_utf8mb4'STOCK_BAJO',_utf8mb4'VENCIDO'))),
  CONSTRAINT `alertas_attendance_check` CHECK ((`atendida` = 0 AND `atendida_por_rut` IS NULL AND `atendida_at` IS NULL) OR (`atendida` = 1 AND `atendida_at` IS NOT NULL))
) ENGINE=InnoDB AUTO_INCREMENT=29077 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `antecedentes_pacientes` (
  `antecedente_id` bigint NOT NULL AUTO_INCREMENT,
  `ingreso_id` bigint NOT NULL,
  `enfermedades_cronicas` text COLLATE utf8mb4_unicode_ci,
  `alergias` text COLLATE utf8mb4_unicode_ci,
  `medicamentos_habituales` text COLLATE utf8mb4_unicode_ci,
  `antecedentes_quirurgicos` text COLLATE utf8mb4_unicode_ci,
  `discapacidad_dependencia` text COLLATE utf8mb4_unicode_ci,
  `medicamentos_ges` text COLLATE utf8mb4_unicode_ci,
  `programas_salud_snapshot` json DEFAULT NULL,
  `registrado_por_rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `enfermedades_cronicas_presentes` tinyint(1) DEFAULT NULL,
  `alergias_presentes` tinyint(1) DEFAULT NULL,
  `medicamentos_habituales_presentes` tinyint(1) DEFAULT NULL,
  `antecedentes_quirurgicos_presentes` tinyint(1) DEFAULT NULL,
  `discapacidad_dependencia_presente` tinyint(1) DEFAULT NULL,
  `medicamentos_ges_presentes` tinyint(1) DEFAULT NULL,
  `programas_salud_presentes` tinyint(1) DEFAULT NULL,
  `programas_salud_detalle` text COLLATE utf8mb4_unicode_ci,
  PRIMARY KEY (`antecedente_id`),
  KEY `antecedentes_pacientes_usuario_fk` (`registrado_por_rut`),
  KEY `antecedentes_ingreso_idx` (`ingreso_id`,`antecedente_id`),
  CONSTRAINT `antecedentes_pacientes_ingreso_fk` FOREIGN KEY (`ingreso_id`) REFERENCES `ingresos_pacientes` (`ingreso_id`),
  CONSTRAINT `antecedentes_pacientes_usuario_fk` FOREIGN KEY (`registrado_por_rut`) REFERENCES `usuarios` (`rut`)
) ENGINE=InnoDB AUTO_INCREMENT=10902 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `auditoria` (
  `auditoria_id` bigint NOT NULL AUTO_INCREMENT,
  `usuario_rut` varchar(12) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `fecha_hora` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `accion` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `entidad` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `registro_id` bigint DEFAULT NULL,
  `resultado` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `detalle` json DEFAULT NULL,
  `ip_origen` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `navegador` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`auditoria_id`),
  KEY `fk_auditoria_usuario_rut` (`usuario_rut`),
  KEY `idx_auditoria_fecha` (`fecha_hora`),
  KEY `auditoria_accion_fecha_idx` (`accion`,`fecha_hora`),
  CONSTRAINT `fk_auditoria_usuario_rut` FOREIGN KEY (`usuario_rut`) REFERENCES `usuarios` (`rut`)
) ENGINE=InnoDB AUTO_INCREMENT=32618 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `boxes` (
  `box_id` bigint NOT NULL AUTO_INCREMENT,
  `edificio_id` bigint NOT NULL,
  `nombre` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descripcion` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `activo` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `public_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`box_id`),
  UNIQUE KEY `boxes_edificio_nombre_unique` (`edificio_id`,`nombre`),
  UNIQUE KEY `boxes_public_id_unique` (`public_id`),
  CONSTRAINT `boxes_edificio_fk` FOREIGN KEY (`edificio_id`) REFERENCES `edificios` (`edificio_id`)
) ENGINE=InnoDB AUTO_INCREMENT=1010 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `cache` (
  `key` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `value` mediumtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `expiration` int NOT NULL,
  PRIMARY KEY (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `cache_locks` (
  `key` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `owner` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `expiration` int NOT NULL,
  PRIMARY KEY (`key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `carros` (
  `carro_id` bigint NOT NULL AUTO_INCREMENT,
  `ubicacion_id` bigint NOT NULL,
  `tipo_carro` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nombre` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `sede_id` bigint DEFAULT NULL,
  PRIMARY KEY (`carro_id`),
  UNIQUE KEY `ubicacion_id` (`ubicacion_id`),
  UNIQUE KEY `carros_sede_name_null_unique` ((coalesce(`sede_id`,0)),`nombre`),
  UNIQUE KEY `carros_sede_nombre_unique` (`sede_id`,`nombre`),
  KEY `carros_sede_id_index` (`sede_id`),
  CONSTRAINT `carros_sede_fk` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`sede_id`),
  CONSTRAINT `fk_carros_ubicacion_id` FOREIGN KEY (`ubicacion_id`) REFERENCES `ubicaciones` (`ubicacion_id`),
  CONSTRAINT `carros_chk_1` CHECK ((`tipo_carro` in (_utf8mb4'PARO',_utf8mb4'UNIDOSIS')))
) ENGINE=InnoDB AUTO_INCREMENT=13103 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `categorias_producto` (
  `categoria_id` bigint NOT NULL AUTO_INCREMENT,
  `nombre` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descripcion` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `activo` tinyint(1) NOT NULL DEFAULT '1',
  `public_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sede_id` bigint DEFAULT NULL,
  PRIMARY KEY (`categoria_id`),
  UNIQUE KEY `categorias_producto_nombre_global_unique` (`nombre`),
  UNIQUE KEY `categorias_producto_public_id_unique` (`public_id`),
  KEY `categorias_producto_sede_id_index` (`sede_id`),
  CONSTRAINT `categorias_producto_sede_fk` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`sede_id`)
) ENGINE=InnoDB AUTO_INCREMENT=1056 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `ciudades` (
  `ciudad_id` bigint NOT NULL AUTO_INCREMENT,
  `region_id` bigint NOT NULL,
  `nombre` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  PRIMARY KEY (`ciudad_id`),
  UNIQUE KEY `ciudades_region_nombre_unique` (`region_id`,`nombre`),
  UNIQUE KEY `ciudades_id_region_unique` (`ciudad_id`,`region_id`),
  CONSTRAINT `ciudades_region_fk` FOREIGN KEY (`region_id`) REFERENCES `regiones` (`region_id`)
) ENGINE=InnoDB AUTO_INCREMENT=1002 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `consultas_medicas` (
  `consulta_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `public_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `ingreso_id` bigint NOT NULL,
  `profesional_rut` varchar(12) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `usuario_rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `estado` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'BORRADOR',
  `anamnesis` text COLLATE utf8mb4_unicode_ci,
  `examen_fisico` text COLLATE utf8mb4_unicode_ci,
  `diagnostico` text COLLATE utf8mb4_unicode_ci,
  `plan` text COLLATE utf8mb4_unicode_ci,
  `resultado` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `fecha_seguimiento` date DEFAULT NULL,
  `sede_derivacion_id` bigint DEFAULT NULL,
  `establecimiento_derivacion` varchar(160) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `fecha_hora_inicio` timestamp NULL DEFAULT NULL,
  `finalizada_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`consulta_id`),
  UNIQUE KEY `consultas_medicas_public_id_unique` (`public_id`),
  UNIQUE KEY `consultas_medicas_ingreso_unique` (`ingreso_id`,`consulta_id`),
  KEY `consultas_medicas_usuario_fk` (`usuario_rut`),
  KEY `consultas_medicas_derivacion_fk` (`sede_derivacion_id`),
  KEY `consultas_medicas_profesional_fk` (`profesional_rut`),
  KEY `consultas_seguimiento_estado_fecha_idx` (`estado`,`resultado`,`fecha_seguimiento`,`ingreso_id`),
  CONSTRAINT `consultas_medicas_derivacion_fk` FOREIGN KEY (`sede_derivacion_id`) REFERENCES `sedes` (`sede_id`),
  CONSTRAINT `consultas_medicas_ingreso_fk` FOREIGN KEY (`ingreso_id`) REFERENCES `ingresos_pacientes` (`ingreso_id`),
  CONSTRAINT `consultas_medicas_profesional_fk` FOREIGN KEY (`profesional_rut`) REFERENCES `personal_salud` (`rut`),
  CONSTRAINT `consultas_medicas_usuario_fk` FOREIGN KEY (`usuario_rut`) REFERENCES `usuarios` (`rut`)
) ENGINE=InnoDB AUTO_INCREMENT=9456 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `cuotas_paciente` (
  `cuota_id` bigint NOT NULL AUTO_INCREMENT,
  `paciente_programa_id` bigint NOT NULL,
  `producto_id` bigint NOT NULL,
  `periodo_inicio` date NOT NULL,
  `periodo_termino` date NOT NULL,
  `cantidad_autorizada` decimal(12,2) NOT NULL,
  `cantidad_utilizada` decimal(12,2) NOT NULL DEFAULT '0.00',
  PRIMARY KEY (`cuota_id`),
  UNIQUE KEY `cuotas_affiliation_product_period_unique` (`paciente_programa_id`,`producto_id`,`periodo_inicio`,`periodo_termino`),
  KEY `fk_cuotas_paciente_paciente_programa_id` (`paciente_programa_id`),
  KEY `fk_cuotas_paciente_producto_id` (`producto_id`),
  CONSTRAINT `fk_cuotas_paciente_paciente_programa_id` FOREIGN KEY (`paciente_programa_id`) REFERENCES `paciente_programa` (`paciente_programa_id`),
  CONSTRAINT `fk_cuotas_paciente_producto_id` FOREIGN KEY (`producto_id`) REFERENCES `productos` (`producto_id`),
  CONSTRAINT `cuotas_paciente_chk_1` CHECK ((`periodo_termino` >= `periodo_inicio`)),
  CONSTRAINT `cuotas_paciente_chk_2` CHECK ((`cantidad_autorizada` >= 0)),
  CONSTRAINT `cuotas_paciente_chk_3` CHECK ((`cantidad_utilizada` >= 0)),
  CONSTRAINT `cuotas_paciente_chk_4` CHECK ((`cantidad_utilizada` <= `cantidad_autorizada`))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `documentos_remesa` (
  `documento_remesa_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `remesa_id` bigint NOT NULL,
  `nombre_original` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `ruta` varchar(500) COLLATE utf8mb4_unicode_ci NOT NULL,
  `mime` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `bytes` bigint unsigned NOT NULL,
  `usuario_rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`documento_remesa_id`),
  KEY `documentos_remesa_remesa_idx` (`remesa_id`),
  KEY `documentos_remesa_usuario_fk` (`usuario_rut`),
  CONSTRAINT `documentos_remesa_remesa_fk` FOREIGN KEY (`remesa_id`) REFERENCES `remesas` (`remesa_id`),
  CONSTRAINT `documentos_remesa_usuario_fk` FOREIGN KEY (`usuario_rut`) REFERENCES `usuarios` (`rut`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `edificios` (
  `edificio_id` bigint NOT NULL AUTO_INCREMENT,
  `sede_id` bigint NOT NULL,
  `nombre` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descripcion` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `activo` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `public_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`edificio_id`),
  UNIQUE KEY `edificios_sede_nombre_unique` (`sede_id`,`nombre`),
  UNIQUE KEY `edificios_public_id_unique` (`public_id`),
  CONSTRAINT `edificios_sede_fk` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`sede_id`)
) ENGINE=InnoDB AUTO_INCREMENT=1002 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `email_verification_tokens` (
  `email_verification_token_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `subject_type` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL,
  `subject_rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `email` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `token_hash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `expires_at` timestamp NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`email_verification_token_id`),
  UNIQUE KEY `email_verification_subject_unique` (`subject_type`,`subject_rut`),
  UNIQUE KEY `email_verification_tokens_token_hash_unique` (`token_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `entrega_detalle` (
  `entrega_detalle_id` bigint NOT NULL AUTO_INCREMENT,
  `entrega_id` bigint NOT NULL,
  `lote_id` bigint NOT NULL,
  `cantidad` decimal(12,2) NOT NULL,
  `cuota_id` bigint DEFAULT NULL,
  `dosis` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `horario` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `indicaciones` text COLLATE utf8mb4_unicode_ci,
  `cantidad_indicada_snapshot` decimal(12,2) DEFAULT NULL,
  `duracion_dias_snapshot` smallint unsigned DEFAULT NULL,
  `public_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `producto_nombre_snapshot` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `unidad_base_codigo_snapshot` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `numero_lote_snapshot` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `fecha_vencimiento_lote_snapshot` date DEFAULT NULL,
  PRIMARY KEY (`entrega_detalle_id`),
  UNIQUE KEY `entrega_detalle_public_id_unique` (`public_id`),
  KEY `fk_entrega_detalle_entrega_id` (`entrega_id`),
  KEY `fk_entrega_detalle_lote_id` (`lote_id`),
  KEY `fk_entrega_detalle_cuota_id` (`cuota_id`),
  CONSTRAINT `fk_entrega_detalle_cuota_id` FOREIGN KEY (`cuota_id`) REFERENCES `cuotas_paciente` (`cuota_id`),
  CONSTRAINT `fk_entrega_detalle_entrega_id` FOREIGN KEY (`entrega_id`) REFERENCES `entregas` (`entrega_id`),
  CONSTRAINT `fk_entrega_detalle_lote_id` FOREIGN KEY (`lote_id`) REFERENCES `lotes` (`lote_id`),
  CONSTRAINT `entrega_detalle_chk_1` CHECK ((`cantidad` > 0))
) ENGINE=InnoDB AUTO_INCREMENT=21805 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `entregas` (
  `entrega_id` bigint NOT NULL AUTO_INCREMENT,
  `paciente_rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `persona_autorizada_id` bigint DEFAULT NULL,
  `receta_id` bigint DEFAULT NULL,
  `usuario_rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fecha_hora` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `estado` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'CONFIRMADA',
  `observacion` text COLLATE utf8mb4_unicode_ci,
  `receptor_tipo` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'PACIENTE',
  `receptor_eventual_rut` varchar(12) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `receptor_eventual_nombre` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `receptor_eventual_apellido_paterno` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `receptor_eventual_apellido_materno` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `receptor_eventual_vinculo` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `es_sos` tinyint(1) NOT NULL DEFAULT '0',
  `ficha_id` bigint unsigned DEFAULT NULL,
  `estado_ficha` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'RECIENTE',
  `public_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `paciente_nombre_snapshot` varchar(160) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `persona_autorizada_nombre_snapshot` varchar(160) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `persona_autorizada_rut_snapshot` varchar(12) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sede_id` bigint DEFAULT NULL,
  `idempotency_key` varchar(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `request_hash` char(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`entrega_id`),
  UNIQUE KEY `entregas_public_id_unique` (`public_id`),
  UNIQUE KEY `entregas_usuario_idempotency_unique` (`usuario_rut`,`idempotency_key`),
  KEY `fk_entregas_persona_autorizada_id` (`persona_autorizada_id`),
  KEY `fk_entregas_receta_id` (`receta_id`),
  KEY `fk_entregas_usuario_rut` (`usuario_rut`),
  KEY `idx_entregas_paciente_fecha` (`paciente_rut`,`fecha_hora`),
  KEY `idx_entregas_estado_fecha` (`estado`,`fecha_hora`),
  KEY `entregas_estado_ficha_fecha_idx` (`estado_ficha`,`fecha_hora`),
  KEY `entregas_sede_id_index` (`sede_id`),
  KEY `entregas_ficha_patient_fk` (`ficha_id`,`paciente_rut`),
  KEY `entregas_receta_patient_site_fk` (`receta_id`,`paciente_rut`,`sede_id`),
  KEY `entregas_authorized_patient_fk` (`persona_autorizada_id`,`paciente_rut`),
  CONSTRAINT `entregas_authorized_patient_fk` FOREIGN KEY (`persona_autorizada_id`, `paciente_rut`) REFERENCES `personas_autorizadas` (`persona_autorizada_id`, `paciente_rut`),
  CONSTRAINT `entregas_ficha_id_foreign` FOREIGN KEY (`ficha_id`) REFERENCES `fichas_pacientes` (`ficha_id`),
  CONSTRAINT `entregas_ficha_patient_fk` FOREIGN KEY (`ficha_id`, `paciente_rut`) REFERENCES `fichas_pacientes` (`ficha_id`, `paciente_rut`),
  CONSTRAINT `entregas_receta_patient_site_fk` FOREIGN KEY (`receta_id`, `paciente_rut`, `sede_id`) REFERENCES `recetas` (`receta_id`, `paciente_rut`, `sede_id`),
  CONSTRAINT `entregas_sede_fk` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`sede_id`),
  CONSTRAINT `fk_entregas_paciente_rut` FOREIGN KEY (`paciente_rut`) REFERENCES `pacientes` (`rut`),
  CONSTRAINT `fk_entregas_persona_autorizada_id` FOREIGN KEY (`persona_autorizada_id`) REFERENCES `personas_autorizadas` (`persona_autorizada_id`),
  CONSTRAINT `fk_entregas_receta_id` FOREIGN KEY (`receta_id`) REFERENCES `recetas` (`receta_id`),
  CONSTRAINT `fk_entregas_usuario_rut` FOREIGN KEY (`usuario_rut`) REFERENCES `usuarios` (`rut`),
  CONSTRAINT `entregas_chk_1` CHECK ((`estado` in (_utf8mb4'PENDIENTE',_utf8mb4'CONFIRMADA',_utf8mb4'RECHAZADA',_utf8mb4'ANULADA'))),
  CONSTRAINT `entregas_recipe_requires_site_check` CHECK (((`receta_id` is null) or (`sede_id` is not null)))
) ENGINE=InnoDB AUTO_INCREMENT=20406 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `evaluaciones_iniciales` (
  `evaluacion_id` bigint NOT NULL AUTO_INCREMENT,
  `ingreso_id` bigint NOT NULL,
  `estado_conciencia` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `estado_movilidad` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `estado_respiratorio` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `estado_general` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `dolor` tinyint(1) DEFAULT NULL,
  `intensidad_dolor` tinyint unsigned DEFAULT NULL,
  `sangrado` tinyint(1) DEFAULT NULL,
  `observaciones` text COLLATE utf8mb4_unicode_ci,
  `presion_sistolica` smallint unsigned DEFAULT NULL,
  `presion_diastolica` smallint unsigned DEFAULT NULL,
  `frecuencia_cardiaca` smallint unsigned DEFAULT NULL,
  `frecuencia_respiratoria` smallint unsigned DEFAULT NULL,
  `temperatura_celsius` decimal(4,1) DEFAULT NULL,
  `saturacion_oxigeno` decimal(4,1) DEFAULT NULL,
  `glicemia_capilar` decimal(6,1) DEFAULT NULL,
  `resultado_evaluacion` text COLLATE utf8mb4_unicode_ci,
  `prioridad_atencion` varchar(24) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `destino` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `observaciones_clinicas` text COLLATE utf8mb4_unicode_ci,
  `derivacion_externa` tinyint(1) NOT NULL DEFAULT '0',
  `sede_derivacion_id` bigint DEFAULT NULL,
  `establecimiento_derivacion` varchar(160) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `profesional_evaluador_rut` varchar(12) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `registrado_por_rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fecha_hora_evaluacion` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`evaluacion_id`),
  KEY `evaluaciones_profesional_fk` (`profesional_evaluador_rut`),
  KEY `evaluaciones_usuario_fk` (`registrado_por_rut`),
  KEY `evaluaciones_sede_derivacion_fk` (`sede_derivacion_id`),
  KEY `evaluaciones_ingreso_evaluacion_idx` (`ingreso_id`,`evaluacion_id`),
  CONSTRAINT `evaluaciones_ingreso_fk` FOREIGN KEY (`ingreso_id`) REFERENCES `ingresos_pacientes` (`ingreso_id`),
  CONSTRAINT `evaluaciones_profesional_fk` FOREIGN KEY (`profesional_evaluador_rut`) REFERENCES `personal_salud` (`rut`),
  CONSTRAINT `evaluaciones_sede_derivacion_fk` FOREIGN KEY (`sede_derivacion_id`) REFERENCES `sedes` (`sede_id`) ON DELETE SET NULL,
  CONSTRAINT `evaluaciones_usuario_fk` FOREIGN KEY (`registrado_por_rut`) REFERENCES `usuarios` (`rut`)
) ENGINE=InnoDB AUTO_INCREMENT=9756 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `failed_jobs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `uuid` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `connection` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `queue` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `payload` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `exception` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `failed_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `failed_jobs_uuid_unique` (`uuid`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `farmacia_migration_ownership` (
  `migration` varchar(191) COLLATE utf8mb4_unicode_ci NOT NULL,
  PRIMARY KEY (`migration`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `fichas_pacientes` (
  `ficha_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `paciente_rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  `public_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`ficha_id`),
  UNIQUE KEY `fichas_pacientes_paciente_rut_unique` (`paciente_rut`),
  UNIQUE KEY `ficha_identity_patient_unique` (`ficha_id`,`paciente_rut`),
  UNIQUE KEY `fichas_pacientes_public_id_unique` (`public_id`),
  CONSTRAINT `fichas_pacientes_paciente_rut_foreign` FOREIGN KEY (`paciente_rut`) REFERENCES `pacientes` (`rut`)
) ENGINE=InnoDB AUTO_INCREMENT=6502 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `formas_farmaceuticas` (
  `forma_farmaceutica_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `nombre` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `activo` tinyint(1) NOT NULL DEFAULT '1',
  PRIMARY KEY (`forma_farmaceutica_id`),
  UNIQUE KEY `formas_farmaceuticas_nombre_unique` (`nombre`)
) ENGINE=InnoDB AUTO_INCREMENT=1046 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `historial_alertas` (
  `historial_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `alerta_id` bigint NOT NULL,
  `usuario_rut` varchar(12) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `tipo_evento` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `estado_anterior` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `estado_nuevo` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `responsable_anterior_rut` varchar(12) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `responsable_nuevo_rut` varchar(12) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `movimiento_id` bigint DEFAULT NULL,
  `descripcion` text COLLATE utf8mb4_unicode_ci,
  `datos` json DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`historial_id`),
  KEY `historial_alertas_alerta_id_created_at_index` (`alerta_id`,`created_at`),
  KEY `historial_alertas_usuario_rut_foreign` (`usuario_rut`),
  KEY `historial_alertas_responsable_anterior_rut_foreign` (`responsable_anterior_rut`),
  KEY `historial_alertas_responsable_nuevo_rut_foreign` (`responsable_nuevo_rut`),
  KEY `historial_alertas_movimiento_fk` (`movimiento_id`),
  CONSTRAINT `historial_alertas_alerta_id_foreign` FOREIGN KEY (`alerta_id`) REFERENCES `alertas` (`alerta_id`) ON DELETE CASCADE,
  CONSTRAINT `historial_alertas_movimiento_fk` FOREIGN KEY (`movimiento_id`) REFERENCES `movimientos_inventario` (`movimiento_id`),
  CONSTRAINT `historial_alertas_responsable_anterior_rut_foreign` FOREIGN KEY (`responsable_anterior_rut`) REFERENCES `usuarios` (`rut`),
  CONSTRAINT `historial_alertas_responsable_nuevo_rut_foreign` FOREIGN KEY (`responsable_nuevo_rut`) REFERENCES `usuarios` (`rut`),
  CONSTRAINT `historial_alertas_usuario_rut_foreign` FOREIGN KEY (`usuario_rut`) REFERENCES `usuarios` (`rut`)
) ENGINE=InnoDB AUTO_INCREMENT=30175 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `historial_solicitudes` (
  `historial_solicitud_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `tipo_solicitud` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `solicitud_id` bigint unsigned NOT NULL,
  `estado_anterior` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `estado_nuevo` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `usuario_rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `motivo` text COLLATE utf8mb4_unicode_ci,
  `fecha_hora` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`historial_solicitud_id`),
  KEY `historial_solicitudes_tipo_solicitud_fecha_idx` (`tipo_solicitud`,`solicitud_id`,`fecha_hora`),
  KEY `historial_solicitudes_usuario_fecha_idx` (`usuario_rut`,`fecha_hora`),
  CONSTRAINT `historial_solicitudes_usuario_fk` FOREIGN KEY (`usuario_rut`) REFERENCES `usuarios` (`rut`)
) ENGINE=InnoDB AUTO_INCREMENT=33065 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `ingresos_pacientes` (
  `ingreso_id` bigint NOT NULL AUTO_INCREMENT,
  `public_id` char(36) COLLATE utf8mb4_unicode_ci NOT NULL,
  `numero_ingreso` varchar(32) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sede_id` bigint NOT NULL,
  `paciente_rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo_atencion` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `motivo_consulta` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `sintomas_principales` text COLLATE utf8mb4_unicode_ci,
  `inicio_sintomas` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `acompanante` tinyint(1) NOT NULL DEFAULT '0',
  `responsable_nombre` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `responsable_parentesco` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `estado` varchar(24) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'REGISTRADO',
  `consulta_origen_id` bigint unsigned DEFAULT NULL,
  `registrado_por_rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `atendido_por_rut` varchar(12) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `fecha_hora_ingreso` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `inicio_atencion_en` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`ingreso_id`),
  UNIQUE KEY `ingresos_pacientes_public_id_unique` (`public_id`),
  UNIQUE KEY `intake_patient_site_unique` (`ingreso_id`,`paciente_rut`,`sede_id`),
  UNIQUE KEY `intake_site_unique` (`ingreso_id`,`sede_id`),
  UNIQUE KEY `ingresos_pacientes_numero_unique` (`numero_ingreso`),
  UNIQUE KEY `ingresos_consulta_origen_unique` (`consulta_origen_id`),
  KEY `ingresos_paciente_fecha_idx` (`paciente_rut`,`fecha_hora_ingreso`),
  KEY `ingresos_pacientes_usuario_fk` (`registrado_por_rut`),
  KEY `ingresos_pacientes_atendedor_fk` (`atendido_por_rut`),
  KEY `ingresos_sede_estado_atendedor_fecha_idx` (`sede_id`,`estado`,`atendido_por_rut`,`fecha_hora_ingreso`),
  CONSTRAINT `ingresos_consulta_origen_fk` FOREIGN KEY (`consulta_origen_id`) REFERENCES `consultas_medicas` (`consulta_id`),
  CONSTRAINT `ingresos_pacientes_atendedor_fk` FOREIGN KEY (`atendido_por_rut`) REFERENCES `usuarios` (`rut`) ON DELETE SET NULL,
  CONSTRAINT `ingresos_pacientes_paciente_fk` FOREIGN KEY (`paciente_rut`) REFERENCES `pacientes` (`rut`),
  CONSTRAINT `ingresos_pacientes_sede_fk` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`sede_id`),
  CONSTRAINT `ingresos_pacientes_usuario_fk` FOREIGN KEY (`registrado_por_rut`) REFERENCES `usuarios` (`rut`)
) ENGINE=InnoDB AUTO_INCREMENT=9202 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `inventario` (
  `inventario_id` bigint NOT NULL AUTO_INCREMENT,
  `lote_id` bigint NOT NULL,
  `ubicacion_id` bigint NOT NULL,
  `cantidad` decimal(12,2) NOT NULL DEFAULT '0.00',
  `cantidad_recepcion` decimal(12,2) NOT NULL DEFAULT '0.00',
  PRIMARY KEY (`inventario_id`),
  UNIQUE KEY `lote_id` (`lote_id`,`ubicacion_id`),
  KEY `idx_inventario_ubicacion` (`ubicacion_id`),
  CONSTRAINT `fk_inventario_lote_id` FOREIGN KEY (`lote_id`) REFERENCES `lotes` (`lote_id`),
  CONSTRAINT `fk_inventario_ubicacion_id` FOREIGN KEY (`ubicacion_id`) REFERENCES `ubicaciones` (`ubicacion_id`),
  CONSTRAINT `inventario_chk_1` CHECK ((`cantidad` >= 0))
) ENGINE=InnoDB AUTO_INCREMENT=16257 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `job_batches` (
  `id` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `total_jobs` int NOT NULL,
  `pending_jobs` int NOT NULL,
  `failed_jobs` int NOT NULL,
  `failed_job_ids` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `options` mediumtext COLLATE utf8mb4_unicode_ci,
  `cancelled_at` int DEFAULT NULL,
  `created_at` int NOT NULL,
  `finished_at` int DEFAULT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `jobs` (
  `id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `queue` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `payload` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `attempts` tinyint unsigned NOT NULL,
  `reserved_at` int unsigned DEFAULT NULL,
  `available_at` int unsigned NOT NULL,
  `created_at` int unsigned NOT NULL,
  PRIMARY KEY (`id`),
  KEY `jobs_queue_index` (`queue`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `kardex_inventario` (
  `kardex_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `inventario_id_origen` bigint NOT NULL,
  `lote_id` bigint NOT NULL,
  `ubicacion_id` bigint NOT NULL,
  `cantidad_final` decimal(12,2) NOT NULL DEFAULT '0.00',
  `motivo` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `referencia_tipo` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `referencia_id` bigint DEFAULT NULL,
  `documento_recepcion` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `observacion` text COLLATE utf8mb4_unicode_ci,
  `usuario_rut` varchar(12) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `fecha_hora` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `sede_id` bigint DEFAULT NULL,
  PRIMARY KEY (`kardex_id`),
  UNIQUE KEY `kardex_inventario_origen_unique` (`inventario_id_origen`),
  KEY `kardex_lote_ubicacion_fecha_idx` (`lote_id`,`ubicacion_id`,`fecha_hora`),
  KEY `kardex_fecha_idx` (`fecha_hora`),
  KEY `fk_kardex_ubicacion` (`ubicacion_id`),
  KEY `fk_kardex_usuario` (`usuario_rut`),
  KEY `kardex_inventario_sede_id_index` (`sede_id`),
  CONSTRAINT `fk_kardex_lote` FOREIGN KEY (`lote_id`) REFERENCES `lotes` (`lote_id`),
  CONSTRAINT `fk_kardex_ubicacion` FOREIGN KEY (`ubicacion_id`) REFERENCES `ubicaciones` (`ubicacion_id`),
  CONSTRAINT `fk_kardex_usuario` FOREIGN KEY (`usuario_rut`) REFERENCES `usuarios` (`rut`),
  CONSTRAINT `kardex_inventario_sede_fk` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`sede_id`)
) ENGINE=InnoDB AUTO_INCREMENT=28253 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `lotes` (
  `lote_id` bigint NOT NULL AUTO_INCREMENT,
  `producto_id` bigint NOT NULL,
  `numero_lote` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fecha_fabricacion` date DEFAULT NULL,
  `fecha_vencimiento` date NOT NULL,
  `fecha_recepcion` timestamp NULL DEFAULT NULL,
  `estado` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ACTIVO',
  `public_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`lote_id`),
  UNIQUE KEY `lotes_producto_id_unique` (`producto_id`,`numero_lote`),
  UNIQUE KEY `lotes_receipt_lot_product_unique` (`lote_id`,`producto_id`),
  UNIQUE KEY `lotes_public_id_unique` (`public_id`),
  KEY `idx_lotes_producto_vencimiento` (`producto_id`,`fecha_vencimiento`),
  KEY `idx_lotes_estado_vencimiento` (`estado`,`fecha_vencimiento`),
  CONSTRAINT `fk_lotes_producto_id` FOREIGN KEY (`producto_id`) REFERENCES `productos` (`producto_id`),
  CONSTRAINT `chk_lotes_estado` CHECK ((`estado` in (_utf8mb4'ACTIVO',_utf8mb4'INACTIVO')))
) ENGINE=InnoDB AUTO_INCREMENT=15255 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `migrations` (
  `id` int unsigned NOT NULL AUTO_INCREMENT,
  `migration` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `batch` int NOT NULL,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=145 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `movimientos_controlados` (
  `movimiento_controlado_id` bigint NOT NULL AUTO_INCREMENT,
  `lote_id` bigint NOT NULL,
  `tipo_movimiento` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `cantidad` decimal(12,2) NOT NULL,
  `fecha_hora` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `usuario_responsable_rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `usuario_autoriza_rut` varchar(12) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `firma_autorizacion` text COLLATE utf8mb4_unicode_ci,
  `referencia_tipo` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `referencia_id` bigint DEFAULT NULL,
  `observacion` text COLLATE utf8mb4_unicode_ci,
  `firmado` tinyint(1) NOT NULL DEFAULT '0',
  `sede_id` bigint DEFAULT NULL,
  PRIMARY KEY (`movimiento_controlado_id`),
  KEY `fk_movimientos_controlados_lote_id` (`lote_id`),
  KEY `fk_movimientos_controlados_usuario_responsable_rut` (`usuario_responsable_rut`),
  KEY `fk_movimientos_controlados_usuario_autoriza_rut` (`usuario_autoriza_rut`),
  KEY `idx_movimientos_controlados_fecha` (`fecha_hora`),
  KEY `movimientos_controlados_sede_id_index` (`sede_id`),
  CONSTRAINT `fk_movimientos_controlados_lote_id` FOREIGN KEY (`lote_id`) REFERENCES `lotes` (`lote_id`),
  CONSTRAINT `fk_movimientos_controlados_usuario_autoriza_rut` FOREIGN KEY (`usuario_autoriza_rut`) REFERENCES `usuarios` (`rut`),
  CONSTRAINT `fk_movimientos_controlados_usuario_responsable_rut` FOREIGN KEY (`usuario_responsable_rut`) REFERENCES `usuarios` (`rut`),
  CONSTRAINT `movimientos_controlados_sede_fk` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`sede_id`),
  CONSTRAINT `movimientos_controlados_chk_1` CHECK ((`tipo_movimiento` in (_utf8mb4'INGRESO',_utf8mb4'SALIDA',_utf8mb4'AJUSTE'))),
  CONSTRAINT `movimientos_controlados_chk_2` CHECK ((`cantidad` > 0)),
  CONSTRAINT `movimientos_controlados_chk_3` CHECK (((`firmado` = false) or ((`usuario_autoriza_rut` is not null) and (`firma_autorizacion` is not null))))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `movimientos_inventario` (
  `movimiento_id` bigint NOT NULL AUTO_INCREMENT,
  `lote_id` bigint NOT NULL,
  `ubicacion_id` bigint NOT NULL,
  `tipo_movimiento` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `cantidad` decimal(12,2) NOT NULL,
  `fecha_hora` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `usuario_rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `referencia_tipo` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `referencia_id` bigint DEFAULT NULL,
  `observacion` text COLLATE utf8mb4_unicode_ci,
  `cantidad_original` decimal(12,2) DEFAULT NULL,
  `unidad_ingresada` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `factor_conversion` decimal(12,4) DEFAULT NULL,
  `cantidad_envases` decimal(12,2) DEFAULT NULL,
  `unidades_sueltas` decimal(12,2) DEFAULT NULL,
  `presentacion_nombre` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `unidad_base_codigo` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sede_id` bigint DEFAULT NULL,
  PRIMARY KEY (`movimiento_id`),
  KEY `fk_movimientos_inventario_lote_id` (`lote_id`),
  KEY `fk_movimientos_inventario_ubicacion_id` (`ubicacion_id`),
  KEY `fk_movimientos_inventario_usuario_rut` (`usuario_rut`),
  KEY `idx_movimientos_inventario_fecha` (`fecha_hora`),
  KEY `movimientos_inventario_sede_id_index` (`sede_id`),
  CONSTRAINT `fk_movimientos_inventario_lote_id` FOREIGN KEY (`lote_id`) REFERENCES `lotes` (`lote_id`),
  CONSTRAINT `fk_movimientos_inventario_ubicacion_id` FOREIGN KEY (`ubicacion_id`) REFERENCES `ubicaciones` (`ubicacion_id`),
  CONSTRAINT `fk_movimientos_inventario_usuario_rut` FOREIGN KEY (`usuario_rut`) REFERENCES `usuarios` (`rut`),
  CONSTRAINT `movimientos_inventario_sede_fk` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`sede_id`),
  CONSTRAINT `movimientos_inventario_chk_1` CHECK ((`tipo_movimiento` in (_utf8mb4'RECEPCION',_utf8mb4'SALIDA',_utf8mb4'TRASPASO_ENTRADA',_utf8mb4'TRASPASO_SALIDA',_utf8mb4'AJUSTE_ENTRADA',_utf8mb4'AJUSTE_SALIDA'))),
  CONSTRAINT `movimientos_inventario_chk_2` CHECK ((`cantidad` > 0))
) ENGINE=InnoDB AUTO_INCREMENT=28001 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `notificaciones` (
  `notificacion_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `usuario_rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo` varchar(40) COLLATE utf8mb4_unicode_ci NOT NULL,
  `titulo` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `mensaje` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `accion_texto` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `accion_url` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `leida_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `public_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`notificacion_id`),
  UNIQUE KEY `notificaciones_public_id_unique` (`public_id`),
  KEY `notificaciones_usuario_lectura_fecha_idx` (`usuario_rut`,`leida_at`,`created_at`),
  CONSTRAINT `notificaciones_usuario_rut_foreign` FOREIGN KEY (`usuario_rut`) REFERENCES `usuarios` (`rut`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=31185 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `ordenes_entrega` (
  `orden_entrega_id` bigint NOT NULL AUTO_INCREMENT,
  `entrega_id` bigint NOT NULL,
  `numero_orden` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fecha_generacion` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `plantilla` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `public_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`orden_entrega_id`),
  UNIQUE KEY `entrega_id` (`entrega_id`),
  UNIQUE KEY `numero_orden` (`numero_orden`),
  UNIQUE KEY `ordenes_entrega_public_id_unique` (`public_id`),
  CONSTRAINT `fk_ordenes_entrega_entrega_id` FOREIGN KEY (`entrega_id`) REFERENCES `entregas` (`entrega_id`)
) ENGINE=InnoDB AUTO_INCREMENT=22404 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `paciente_programa` (
  `paciente_programa_id` bigint NOT NULL AUTO_INCREMENT,
  `paciente_rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `programa_id` bigint NOT NULL,
  `fecha_inicio` date NOT NULL,
  `fecha_termino` date DEFAULT NULL,
  `cobertura` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `activo` tinyint(1) NOT NULL DEFAULT '1',
  PRIMARY KEY (`paciente_programa_id`),
  UNIQUE KEY `paciente_programa_paciente_rut_unique` (`paciente_rut`,`programa_id`,`fecha_inicio`),
  KEY `fk_paciente_programa_programa_id` (`programa_id`),
  CONSTRAINT `fk_paciente_programa_paciente_rut` FOREIGN KEY (`paciente_rut`) REFERENCES `pacientes` (`rut`),
  CONSTRAINT `fk_paciente_programa_programa_id` FOREIGN KEY (`programa_id`) REFERENCES `programas_salud` (`programa_id`),
  CONSTRAINT `paciente_programa_chk_1` CHECK (((`fecha_termino` is null) or (`fecha_termino` >= `fecha_inicio`)))
) ENGINE=InnoDB AUTO_INCREMENT=7801 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `pacientes` (
  `rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `activo` tinyint(1) NOT NULL DEFAULT '1',
  `public_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `direccion` varchar(180) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `comuna` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sexo_registral` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `prevision` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `contacto_emergencia_nombre` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `contacto_emergencia_telefono` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `email` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `email_verified_at` timestamp NULL DEFAULT NULL,
  `email_consent_at` timestamp NULL DEFAULT NULL,
  `persona_id` bigint unsigned NOT NULL,
  PRIMARY KEY (`persona_id`),
  UNIQUE KEY `pacientes_rut_unique` (`rut`),
  UNIQUE KEY `pacientes_public_id_unique` (`public_id`),
  KEY `pacientes_rut_persona_fk` (`rut`,`persona_id`),
  CONSTRAINT `pacientes_persona_id_fk` FOREIGN KEY (`persona_id`) REFERENCES `personas` (`persona_id`),
  CONSTRAINT `pacientes_rut_persona_fk` FOREIGN KEY (`rut`, `persona_id`) REFERENCES `personas` (`rut`, `persona_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `password_recovery_tokens` (
  `usuario_rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `token_hash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `expires_at` timestamp NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`usuario_rut`),
  UNIQUE KEY `password_recovery_tokens_token_hash_unique` (`token_hash`),
  CONSTRAINT `password_recovery_user_fk` FOREIGN KEY (`usuario_rut`) REFERENCES `usuarios` (`rut`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `password_reset_tokens` (
  `email` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `token` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`email`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `patient_email_document_links` (
  `token_hash` char(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `paciente_rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `email` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `document_type` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL,
  `document_id` bigint unsigned NOT NULL,
  `expires_at` timestamp NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`token_hash`),
  KEY `patient_email_document_idx` (`paciente_rut`,`document_type`,`document_id`),
  CONSTRAINT `patient_email_document_patient_fk` FOREIGN KEY (`paciente_rut`) REFERENCES `pacientes` (`rut`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `permission_role` (
  `rol_id` bigint NOT NULL,
  `permission_id` bigint unsigned NOT NULL,
  PRIMARY KEY (`rol_id`,`permission_id`),
  KEY `permission_role_permission_id_foreign` (`permission_id`),
  CONSTRAINT `permission_role_permission_id_foreign` FOREIGN KEY (`permission_id`) REFERENCES `permissions` (`permission_id`) ON DELETE CASCADE,
  CONSTRAINT `permission_role_rol_id_foreign` FOREIGN KEY (`rol_id`) REFERENCES `roles` (`rol_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `modulos_permisos` (
  `modulo_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `codigo` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nombre` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  PRIMARY KEY (`modulo_id`),
  UNIQUE KEY `modulos_permisos_codigo_unique` (`codigo`)
) ENGINE=InnoDB AUTO_INCREMENT=73 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `permissions` (
  `permission_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `slug` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `name` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `module` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL,
  `action` varchar(60) COLLATE utf8mb4_unicode_ci NOT NULL,
  `locked` tinyint(1) NOT NULL DEFAULT '0',
  PRIMARY KEY (`permission_id`),
  UNIQUE KEY `permissions_slug_unique` (`slug`),
  KEY `permissions_module_fk` (`module`),
  CONSTRAINT `permissions_module_fk` FOREIGN KEY (`module`) REFERENCES `modulos_permisos` (`codigo`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `person_contact_claims` (
  `contact_type` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL,
  `normalized_value` varchar(254) COLLATE utf8mb4_unicode_ci NOT NULL,
  `persona_id` bigint unsigned NOT NULL,
  PRIMARY KEY (`contact_type`,`normalized_value`,`persona_id`),
  KEY `person_contact_claims_persona_id_index` (`persona_id`),
  CONSTRAINT `person_contact_claims_persona_id_fk` FOREIGN KEY (`persona_id`) REFERENCES `personas` (`persona_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `personal_salud` (
  `rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo_profesional` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `activo` tinyint(1) NOT NULL DEFAULT '1',
  `public_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `especialidad` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `usuario_rut` varchar(12) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `creado_at` timestamp NULL DEFAULT NULL,
  `sede_id` bigint DEFAULT NULL,
  `persona_id` bigint unsigned NOT NULL,
  PRIMARY KEY (`persona_id`),
  UNIQUE KEY `personal_salud_rut_unique` (`rut`),
  UNIQUE KEY `profesionales_salud_public_id_unique` (`public_id`),
  UNIQUE KEY `personal_salud_usuario_rut_unique` (`usuario_rut`),
  KEY `personal_salud_creado_at_idx` (`creado_at`),
  KEY `personal_salud_sede_id_index` (`sede_id`),
  KEY `personal_salud_rut_persona_fk` (`rut`,`persona_id`),
  KEY `personal_salud_account_persona_fk` (`usuario_rut`,`persona_id`),
  CONSTRAINT `personal_salud_account_persona_fk` FOREIGN KEY (`usuario_rut`, `persona_id`) REFERENCES `usuarios` (`rut`, `persona_id`),
  CONSTRAINT `personal_salud_persona_id_fk` FOREIGN KEY (`persona_id`) REFERENCES `personas` (`persona_id`),
  CONSTRAINT `personal_salud_rut_persona_fk` FOREIGN KEY (`rut`, `persona_id`) REFERENCES `personas` (`rut`, `persona_id`),
  CONSTRAINT `personal_salud_sede_fk` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`sede_id`),
  CONSTRAINT `personal_salud_usuario_rut_foreign` FOREIGN KEY (`usuario_rut`) REFERENCES `usuarios` (`rut`) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `personas` (
  `rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nombres` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `apellido_paterno` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `apellido_materno` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fecha_nacimiento` date DEFAULT NULL,
  `telefono` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `persona_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  PRIMARY KEY (`persona_id`),
  UNIQUE KEY `personas_rut_unique` (`rut`),
  UNIQUE KEY `personas_rut_persona_unique` (`rut`,`persona_id`)
) ENGINE=InnoDB AUTO_INCREMENT=1808 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `personas_autorizadas` (
  `persona_autorizada_id` bigint NOT NULL AUTO_INCREMENT,
  `paciente_rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `vinculo` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `activo` tinyint(1) NOT NULL DEFAULT '1',
  `public_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `persona_id` bigint unsigned NOT NULL,
  PRIMARY KEY (`persona_autorizada_id`),
  UNIQUE KEY `personas_autorizadas_paciente_rut_unique` (`paciente_rut`,`rut`),
  UNIQUE KEY `pa_identity_owner_unique` (`persona_autorizada_id`,`paciente_rut`),
  UNIQUE KEY `personas_autorizadas_public_id_unique` (`public_id`),
  KEY `personas_autorizadas_persona_id_index` (`persona_id`),
  KEY `personas_autorizadas_rut_persona_fk` (`rut`,`persona_id`),
  CONSTRAINT `fk_personas_autorizadas_paciente_rut` FOREIGN KEY (`paciente_rut`) REFERENCES `pacientes` (`rut`),
  CONSTRAINT `personas_autorizadas_persona_id_fk` FOREIGN KEY (`persona_id`) REFERENCES `personas` (`persona_id`),
  CONSTRAINT `personas_autorizadas_rut_persona_fk` FOREIGN KEY (`rut`, `persona_id`) REFERENCES `personas` (`rut`, `persona_id`)
) ENGINE=InnoDB AUTO_INCREMENT=7302 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `preparacion_unidosis_detalle` (
  `preparacion_detalle_id` bigint NOT NULL AUTO_INCREMENT,
  `preparacion_id` bigint NOT NULL,
  `lote_id` bigint NOT NULL,
  `cantidad` decimal(12,2) NOT NULL,
  `horario` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `receta_detalle_id` bigint DEFAULT NULL,
  PRIMARY KEY (`preparacion_detalle_id`),
  KEY `fk_preparacion_unidosis_detalle_preparacion_id` (`preparacion_id`),
  KEY `fk_preparacion_unidosis_detalle_lote_id` (`lote_id`),
  KEY `preparacion_unidosis_receta_detalle_idx` (`receta_detalle_id`),
  CONSTRAINT `fk_preparacion_unidosis_detalle_lote_id` FOREIGN KEY (`lote_id`) REFERENCES `lotes` (`lote_id`),
  CONSTRAINT `fk_preparacion_unidosis_detalle_preparacion_id` FOREIGN KEY (`preparacion_id`) REFERENCES `preparaciones_unidosis` (`preparacion_id`),
  CONSTRAINT `preparacion_unidosis_receta_detalle_fk` FOREIGN KEY (`receta_detalle_id`) REFERENCES `receta_detalle` (`receta_detalle_id`) ON DELETE SET NULL,
  CONSTRAINT `preparacion_unidosis_detalle_chk_1` CHECK ((`cantidad` > 0))
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `preparaciones_unidosis` (
  `preparacion_id` bigint NOT NULL AUTO_INCREMENT,
  `tratamiento_id` bigint NOT NULL,
  `carro_id` bigint NOT NULL,
  `fecha_preparacion` date NOT NULL,
  `periodo` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `usuario_prepara_rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `usuario_confirma_rut` varchar(12) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `fecha_confirmacion` timestamp NULL DEFAULT NULL,
  `estado` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'PREPARANDO',
  `public_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sede_id` bigint DEFAULT NULL,
  `receta_id` bigint DEFAULT NULL,
  PRIMARY KEY (`preparacion_id`),
  UNIQUE KEY `tratamiento_id` (`tratamiento_id`,`fecha_preparacion`,`periodo`),
  UNIQUE KEY `preparaciones_unidosis_public_id_unique` (`public_id`),
  KEY `fk_preparaciones_unidosis_carro_id` (`carro_id`),
  KEY `fk_preparaciones_unidosis_usuario_prepara_rut` (`usuario_prepara_rut`),
  KEY `fk_preparaciones_unidosis_usuario_confirma_rut` (`usuario_confirma_rut`),
  KEY `idx_preparaciones_unidosis_fecha_estado` (`fecha_preparacion`,`estado`),
  KEY `preparaciones_unidosis_sede_id_index` (`sede_id`),
  KEY `preparaciones_unidosis_receta_idx` (`receta_id`),
  CONSTRAINT `fk_preparaciones_unidosis_carro_id` FOREIGN KEY (`carro_id`) REFERENCES `carros` (`carro_id`),
  CONSTRAINT `fk_preparaciones_unidosis_tratamiento_id` FOREIGN KEY (`tratamiento_id`) REFERENCES `tratamientos` (`tratamiento_id`),
  CONSTRAINT `fk_preparaciones_unidosis_usuario_confirma_rut` FOREIGN KEY (`usuario_confirma_rut`) REFERENCES `usuarios` (`rut`),
  CONSTRAINT `fk_preparaciones_unidosis_usuario_prepara_rut` FOREIGN KEY (`usuario_prepara_rut`) REFERENCES `usuarios` (`rut`),
  CONSTRAINT `preparaciones_unidosis_receta_fk` FOREIGN KEY (`receta_id`) REFERENCES `recetas` (`receta_id`) ON DELETE SET NULL,
  CONSTRAINT `preparaciones_unidosis_sede_fk` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`sede_id`),
  CONSTRAINT `preparaciones_unidosis_chk_1` CHECK ((`estado` in (_utf8mb4'PREPARANDO',_utf8mb4'CONFIRMADA',_utf8mb4'ANULADA'))),
  CONSTRAINT `preparaciones_confirmation_check` CHECK ((`estado` = 'CONFIRMADA' AND `usuario_confirma_rut` IS NOT NULL AND `fecha_confirmacion` IS NOT NULL) OR (`estado` <> 'CONFIRMADA' AND `usuario_confirma_rut` IS NULL AND `fecha_confirmacion` IS NULL)),
  CONSTRAINT `preparaciones_tratamiento_receta_fk` FOREIGN KEY (`tratamiento_id`, `receta_id`) REFERENCES `recetas` (`tratamiento_id`, `receta_id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `presentaciones_producto` (
  `presentacion_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `producto_id` bigint NOT NULL,
  `nombre` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `factor_conversion` decimal(12,4) NOT NULL,
  `activo` tinyint(1) NOT NULL DEFAULT '1',
  PRIMARY KEY (`presentacion_id`),
  UNIQUE KEY `presentaciones_producto_producto_id_nombre_unique` (`producto_id`,`nombre`),
  KEY `presentaciones_producto_producto_id_activo_index` (`producto_id`,`activo`),
  CONSTRAINT `presentaciones_producto_producto_id_foreign` FOREIGN KEY (`producto_id`) REFERENCES `productos` (`producto_id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=14065 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `principios_activos` (
  `principio_activo_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `nombre` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nombre_normalizado` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  PRIMARY KEY (`principio_activo_id`),
  UNIQUE KEY `principios_activos_nombre_normalizado_unique` (`nombre_normalizado`)
) ENGINE=InnoDB AUTO_INCREMENT=1116 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `productos` (
  `producto_id` bigint NOT NULL AUTO_INCREMENT,
  `numero_serie` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nombre` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descripcion` text COLLATE utf8mb4_unicode_ci,
  `categoria_id` bigint NOT NULL,
  `activo` tinyint(1) NOT NULL DEFAULT '1',
  `forma_farmaceutica_id` bigint unsigned DEFAULT NULL,
  `via_administracion` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `contenido_envase_cantidad` decimal(10,3) DEFAULT NULL,
  `contenido_envase_unidad_id` bigint unsigned DEFAULT NULL,
  `tipo_presentacion` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `bioequivalencia_estado` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'PENDIENTE',
  `tipo_control_legal` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `registro_sanitario_isp` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `estado_registro_sanitario` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'PENDIENTE',
  `unidad_base_inventario_id` bigint unsigned DEFAULT NULL,
  `tipo_producto` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'INSUMO_CLINICO',
  `public_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sede_id` bigint DEFAULT NULL,
  `imagen_producto` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `es_medicamento` tinyint(1) GENERATED ALWAYS AS ((`tipo_producto` = _utf8mb4'MEDICAMENTO')) VIRTUAL,
  `es_controlado` tinyint(1) GENERATED ALWAYS AS ((`tipo_control_legal` is not null)) VIRTUAL,
  PRIMARY KEY (`producto_id`),
  UNIQUE KEY `productos_numero_serie_global_unique` (`numero_serie`),
  UNIQUE KEY `productos_public_id_unique` (`public_id`),
  KEY `idx_productos_categoria` (`categoria_id`),
  KEY `productos_registro_sanitario_isp_index` (`registro_sanitario_isp`),
  KEY `productos_forma_farmaceutica_fk` (`forma_farmaceutica_id`),
  KEY `productos_contenido_unidad_fk` (`contenido_envase_unidad_id`),
  KEY `productos_sede_id_index` (`sede_id`),
  KEY `productos_unidad_base_fk` (`unidad_base_inventario_id`),
  CONSTRAINT `fk_productos_categoria_id` FOREIGN KEY (`categoria_id`) REFERENCES `categorias_producto` (`categoria_id`),
  CONSTRAINT `productos_contenido_unidad_fk` FOREIGN KEY (`contenido_envase_unidad_id`) REFERENCES `unidades_medida` (`unidad_medida_id`),
  CONSTRAINT `productos_forma_farmaceutica_fk` FOREIGN KEY (`forma_farmaceutica_id`) REFERENCES `formas_farmaceuticas` (`forma_farmaceutica_id`),
  CONSTRAINT `productos_sede_fk` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`sede_id`),
  CONSTRAINT `productos_unidad_base_fk` FOREIGN KEY (`unidad_base_inventario_id`) REFERENCES `unidades_medida` (`unidad_medida_id`)
) ENGINE=InnoDB AUTO_INCREMENT=2064 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `productos_codigo_barra` (
  `codigo_barra_id` bigint NOT NULL AUTO_INCREMENT,
  `producto_id` bigint NOT NULL,
  `codigo_barra` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `activo` tinyint(1) NOT NULL DEFAULT '1',
  `sede_id` bigint DEFAULT NULL,
  PRIMARY KEY (`codigo_barra_id`),
  UNIQUE KEY `productos_codigo_barra_global_unique` (`codigo_barra`),
  KEY `fk_productos_codigo_barra_producto_id` (`producto_id`),
  KEY `productos_codigo_barra_sede_id_index` (`sede_id`),
  CONSTRAINT `fk_productos_codigo_barra_producto_id` FOREIGN KEY (`producto_id`) REFERENCES `productos` (`producto_id`),
  CONSTRAINT `productos_codigo_barra_sede_fk` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`sede_id`)
) ENGINE=InnoDB AUTO_INCREMENT=15064 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `productos_nombres_comerciales` (
  `nombre_comercial_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `producto_id` bigint NOT NULL,
  `nombre` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nombre_normalizado` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  PRIMARY KEY (`nombre_comercial_id`),
  UNIQUE KEY `productos_nombre_comercial_unique` (`producto_id`,`nombre_normalizado`),
  CONSTRAINT `productos_nombre_comercial_producto_fk` FOREIGN KEY (`producto_id`) REFERENCES `productos` (`producto_id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=64 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `productos_principios_activos` (
  `producto_id` bigint NOT NULL,
  `principio_activo_id` bigint unsigned NOT NULL,
  `concentracion_cantidad` decimal(10,4) NOT NULL,
  `concentracion_unidad_id` bigint unsigned NOT NULL,
  `concentracion_base_cantidad` decimal(10,4) DEFAULT NULL,
  `concentracion_base_unidad_id` bigint unsigned DEFAULT NULL,
  PRIMARY KEY (`producto_id`,`principio_activo_id`),
  KEY `producto_principios_principio_fk` (`principio_activo_id`),
  KEY `producto_principios_unidad_fk` (`concentracion_unidad_id`),
  KEY `producto_principios_unidad_base_fk` (`concentracion_base_unidad_id`),
  CONSTRAINT `producto_principios_principio_fk` FOREIGN KEY (`principio_activo_id`) REFERENCES `principios_activos` (`principio_activo_id`),
  CONSTRAINT `producto_principios_producto_fk` FOREIGN KEY (`producto_id`) REFERENCES `productos` (`producto_id`) ON DELETE CASCADE,
  CONSTRAINT `producto_principios_unidad_base_fk` FOREIGN KEY (`concentracion_base_unidad_id`) REFERENCES `unidades_medida` (`unidad_medida_id`),
  CONSTRAINT `producto_principios_unidad_fk` FOREIGN KEY (`concentracion_unidad_id`) REFERENCES `unidades_medida` (`unidad_medida_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `programa_productos` (
  `programa_producto_id` bigint NOT NULL AUTO_INCREMENT,
  `programa_id` bigint NOT NULL,
  `producto_id` bigint NOT NULL,
  `cantidad_maxima` decimal(12,2) NOT NULL,
  PRIMARY KEY (`programa_producto_id`),
  UNIQUE KEY `programa_productos_programa_producto_unique` (`programa_id`,`producto_id`),
  KEY `programa_productos_producto_index` (`producto_id`),
  CONSTRAINT `programa_productos_producto_fk` FOREIGN KEY (`producto_id`) REFERENCES `productos` (`producto_id`),
  CONSTRAINT `programa_productos_programa_fk` FOREIGN KEY (`programa_id`) REFERENCES `programas_salud` (`programa_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `programas_salud` (
  `programa_id` bigint NOT NULL AUTO_INCREMENT,
  `nombre` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descripcion` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `activo` tinyint(1) NOT NULL DEFAULT '1',
  `public_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sede_id` bigint DEFAULT NULL,
  `fecha_inicio` date DEFAULT NULL,
  `fecha_termino` date DEFAULT NULL,
  PRIMARY KEY (`programa_id`),
  UNIQUE KEY `programas_sede_name_null_unique` ((coalesce(`sede_id`,0)),`nombre`),
  UNIQUE KEY `programas_salud_public_id_unique` (`public_id`),
  UNIQUE KEY `programas_salud_sede_nombre_unique` (`sede_id`,`nombre`),
  KEY `programas_salud_sede_id_index` (`sede_id`),
  CONSTRAINT `programas_salud_sede_fk` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`sede_id`)
) ENGINE=InnoDB AUTO_INCREMENT=1067 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `receta_detalle` (
  `receta_detalle_id` bigint NOT NULL AUTO_INCREMENT,
  `receta_id` bigint NOT NULL,
  `producto_id` bigint NOT NULL,
  `dosis` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `frecuencia` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `cantidad_indicada` decimal(12,2) NOT NULL,
  `indicaciones` text COLLATE utf8mb4_unicode_ci,
  `via_administracion` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `unidades_por_toma` decimal(12,2) DEFAULT NULL,
  `duracion_dias` smallint unsigned DEFAULT NULL,
  `es_sos` tinyint(1) NOT NULL DEFAULT '0',
  `horario` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `producto_nombre_snapshot` varchar(180) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `producto_concentracion_snapshot` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `producto_forma_snapshot` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`receta_detalle_id`),
  UNIQUE KEY `receta_detail_id_recipe_unique` (`receta_detalle_id`,`receta_id`),
  KEY `fk_receta_detalle_receta_id` (`receta_id`),
  KEY `fk_receta_detalle_producto_id` (`producto_id`),
  CONSTRAINT `fk_receta_detalle_producto_id` FOREIGN KEY (`producto_id`) REFERENCES `productos` (`producto_id`),
  CONSTRAINT `fk_receta_detalle_receta_id` FOREIGN KEY (`receta_id`) REFERENCES `recetas` (`receta_id`),
  CONSTRAINT `receta_detalle_chk_1` CHECK ((`cantidad_indicada` > 0))
) ENGINE=InnoDB AUTO_INCREMENT=20405 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `recetas` (
  `receta_id` bigint NOT NULL AUTO_INCREMENT,
  `paciente_rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `profesional_rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `numero_receta` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fecha_emision` date NOT NULL,
  `fecha_vencimiento` date NOT NULL,
  `tipo_receta` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `estado` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'VIGENTE',
  `observacion` text COLLATE utf8mb4_unicode_ci,
  `ficha_id` bigint unsigned DEFAULT NULL,
  `ingreso_id` bigint DEFAULT NULL,
  `consulta_id` bigint unsigned DEFAULT NULL,
  `fecha_registro` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `estado_ficha` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'RECIENTE',
  `public_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sede_id` bigint DEFAULT NULL,
  `tratamiento_id` bigint DEFAULT NULL,
  `creado_por_rut` varchar(12) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`receta_id`),
  UNIQUE KEY `recetas_public_id_unique` (`public_id`),
  UNIQUE KEY `recetas_id_treatment_unique` (`receta_id`,`tratamiento_id`),
  UNIQUE KEY `recetas_treatment_id_unique` (`tratamiento_id`,`receta_id`),
  UNIQUE KEY `recetas_sede_number_null_unique` ((coalesce(`sede_id`,0)),`numero_receta`),
  UNIQUE KEY `recetas_sede_numero_receta_unique` (`sede_id`,`numero_receta`),
  UNIQUE KEY `prescription_patient_site_unique` (`receta_id`,`paciente_rut`,`sede_id`),
  KEY `fk_recetas_profesional_rut` (`profesional_rut`),
  KEY `idx_recetas_paciente` (`paciente_rut`),
  KEY `idx_recetas_fecha_emision` (`fecha_emision`),
  KEY `recetas_estado_ficha_registro_idx` (`estado_ficha`,`fecha_registro`),
  KEY `recetas_sede_id_index` (`sede_id`),
  KEY `recetas_tratamiento_idx` (`tratamiento_id`),
  KEY `recetas_creado_por_rut_foreign` (`creado_por_rut`),
  KEY `recetas_ficha_patient_fk` (`ficha_id`,`paciente_rut`),
  KEY `recetas_consulta_ingreso_site_fk` (`consulta_id`,`ingreso_id`,`sede_id`),
  KEY `recetas_consulta_ingreso_fk` (`ingreso_id`,`consulta_id`),
  KEY `recetas_ingreso_patient_site_fk` (`ingreso_id`,`paciente_rut`,`sede_id`),
  KEY `recetas_treatment_patient_fk` (`tratamiento_id`,`paciente_rut`),
  CONSTRAINT `fk_recetas_paciente_rut` FOREIGN KEY (`paciente_rut`) REFERENCES `pacientes` (`rut`),
  CONSTRAINT `fk_recetas_profesional_rut` FOREIGN KEY (`profesional_rut`) REFERENCES `personal_salud` (`rut`),
  CONSTRAINT `recetas_consulta_ingreso_fk` FOREIGN KEY (`ingreso_id`, `consulta_id`) REFERENCES `consultas_medicas` (`ingreso_id`, `consulta_id`),
  CONSTRAINT `recetas_creado_por_rut_foreign` FOREIGN KEY (`creado_por_rut`) REFERENCES `usuarios` (`rut`) ON DELETE SET NULL,
  CONSTRAINT `recetas_ficha_id_foreign` FOREIGN KEY (`ficha_id`) REFERENCES `fichas_pacientes` (`ficha_id`),
  CONSTRAINT `recetas_ficha_patient_fk` FOREIGN KEY (`ficha_id`, `paciente_rut`) REFERENCES `fichas_pacientes` (`ficha_id`, `paciente_rut`),
  CONSTRAINT `recetas_ingreso_patient_site_fk` FOREIGN KEY (`ingreso_id`, `paciente_rut`, `sede_id`) REFERENCES `ingresos_pacientes` (`ingreso_id`, `paciente_rut`, `sede_id`),
  CONSTRAINT `recetas_sede_fk` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`sede_id`),
  CONSTRAINT `recetas_tratamiento_fk` FOREIGN KEY (`tratamiento_id`) REFERENCES `tratamientos` (`tratamiento_id`) ON DELETE SET NULL,
  CONSTRAINT `recetas_treatment_patient_fk` FOREIGN KEY (`tratamiento_id`, `paciente_rut`) REFERENCES `tratamientos` (`tratamiento_id`, `paciente_rut`),
  CONSTRAINT `recetas_chk_1` CHECK ((`tipo_receta` in (_utf8mb4'ESTANDAR',_utf8mb4'RETENIDA'))),
  CONSTRAINT `recetas_chk_2` CHECK ((`estado` in (_utf8mb4'VIGENTE',_utf8mb4'VENCIDA',_utf8mb4'ANULADA',_utf8mb4'UTILIZADA'))),
  CONSTRAINT `recetas_chk_3` CHECK ((`fecha_vencimiento` >= `fecha_emision`)),
  CONSTRAINT `recetas_consulta_requires_ingreso_check` CHECK ((`consulta_id` is null) or (`ingreso_id` is not null)),
  CONSTRAINT `recetas_ingreso_requires_site_check` CHECK ((`ingreso_id` is null) or (`sede_id` is not null))
) ENGINE=InnoDB AUTO_INCREMENT=18705 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `regiones` (
  `region_id` bigint NOT NULL AUTO_INCREMENT,
  `nombre` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  PRIMARY KEY (`region_id`),
  UNIQUE KEY `regiones_nombre_unique` (`nombre`)
) ENGINE=InnoDB AUTO_INCREMENT=1002 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `remesa_detalle` (
  `remesa_detalle_id` bigint NOT NULL AUTO_INCREMENT,
  `remesa_id` bigint NOT NULL,
  `producto_id` bigint NOT NULL,
  `numero_lote` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fecha_fabricacion` date DEFAULT NULL,
  `fecha_vencimiento` date NOT NULL,
  `cantidad` decimal(12,2) NOT NULL,
  `cantidad_aceptada` decimal(12,2) DEFAULT NULL,
  `cantidad_rechazada` decimal(12,2) NOT NULL DEFAULT '0.00',
  `motivo_rechazo` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `cantidad_envases` decimal(12,2) NOT NULL DEFAULT '0.00',
  `unidades_sueltas` decimal(12,2) NOT NULL DEFAULT '0.00',
  `presentacion_nombre` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `factor_conversion` decimal(12,4) DEFAULT NULL,
  `unidad_base_codigo` varchar(30) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `cantidad_despachada_documento` decimal(12,2) DEFAULT NULL,
  `cantidad_cuarentena` decimal(12,2) NOT NULL DEFAULT '0.00',
  `cantidad_excedente` decimal(12,2) NOT NULL DEFAULT '0.00',
  `ubicacion_destino_id` bigint DEFAULT NULL,
  `resultado_revision` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ACEPTADO',
  `motivo_cuarentena` varchar(500) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `lote_id` bigint DEFAULT NULL,
  `tipo_incidencia` varchar(40) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `incidencia_resolucion` text COLLATE utf8mb4_unicode_ci,
  PRIMARY KEY (`remesa_detalle_id`),
  UNIQUE KEY `remesa_id` (`remesa_id`,`producto_id`,`numero_lote`),
  KEY `fk_remesa_detalle_producto_id` (`producto_id`),
  KEY `remesa_detalle_lote_fk` (`lote_id`),
  KEY `remesa_detalle_ubicacion_destino_fk` (`ubicacion_destino_id`),
  CONSTRAINT `fk_remesa_detalle_producto_id` FOREIGN KEY (`producto_id`) REFERENCES `productos` (`producto_id`),
  CONSTRAINT `fk_remesa_detalle_remesa_id` FOREIGN KEY (`remesa_id`) REFERENCES `remesas` (`remesa_id`),
  CONSTRAINT `remesa_detalle_lote_fk` FOREIGN KEY (`lote_id`) REFERENCES `lotes` (`lote_id`),
  CONSTRAINT `remesa_detalle_lot_product_fk` FOREIGN KEY (`lote_id`,`producto_id`) REFERENCES `lotes` (`lote_id`,`producto_id`),
  CONSTRAINT `remesa_detalle_ubicacion_destino_fk` FOREIGN KEY (`ubicacion_destino_id`) REFERENCES `ubicaciones` (`ubicacion_id`),
  CONSTRAINT `remesa_detalle_chk_1` CHECK ((`cantidad` > 0))
) ENGINE=InnoDB AUTO_INCREMENT=26123 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `remesas` (
  `remesa_id` bigint NOT NULL AUTO_INCREMENT,
  `codigo_remesa` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `origen` varchar(150) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fecha_recepcion` timestamp NOT NULL,
  `solicitud_id` bigint DEFAULT NULL,
  `usuario_rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `public_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sede_id` bigint DEFAULT NULL,
  `estado_recepcion` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'FINALIZADA',
  `orden_compra` varchar(100) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `documento_factura_guia` varchar(150) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `observaciones` text COLLATE utf8mb4_unicode_ci,
  `justificacion_sin_solicitud` text COLLATE utf8mb4_unicode_ci,
  `usuario_autoriza_sin_solicitud_rut` varchar(12) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `fecha_autorizacion_sin_solicitud` timestamp NULL DEFAULT NULL,
  `usuario_verifica_rut` varchar(12) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `revision_tecnica` json DEFAULT NULL,
  PRIMARY KEY (`remesa_id`),
  UNIQUE KEY `codigo_remesa` (`codigo_remesa`),
  UNIQUE KEY `remesas_public_id_unique` (`public_id`),
  KEY `fk_remesas_solicitud_id` (`solicitud_id`),
  KEY `fk_remesas_usuario_rut` (`usuario_rut`),
  KEY `idx_remesas_fecha` (`fecha_recepcion`),
  KEY `remesas_sede_id_index` (`sede_id`),
  KEY `remesas_verificador_fk` (`usuario_verifica_rut`),
  KEY `remesas_autorizador_sin_solicitud_fk` (`usuario_autoriza_sin_solicitud_rut`),
  CONSTRAINT `fk_remesas_solicitud_id` FOREIGN KEY (`solicitud_id`) REFERENCES `solicitudes_reposicion` (`solicitud_id`),
  CONSTRAINT `fk_remesas_usuario_rut` FOREIGN KEY (`usuario_rut`) REFERENCES `usuarios` (`rut`),
  CONSTRAINT `remesas_autorizador_sin_solicitud_fk` FOREIGN KEY (`usuario_autoriza_sin_solicitud_rut`) REFERENCES `usuarios` (`rut`),
  CONSTRAINT `remesas_sede_fk` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`sede_id`),
  CONSTRAINT `remesas_verificador_fk` FOREIGN KEY (`usuario_verifica_rut`) REFERENCES `usuarios` (`rut`)
) ENGINE=InnoDB AUTO_INCREMENT=25042 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `resoluciones_recepcion` (
  `resolucion_recepcion_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `remesa_detalle_id` bigint NOT NULL,
  `decision` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL,
  `cantidad` decimal(12,2) NOT NULL,
  `motivo` varchar(1000) COLLATE utf8mb4_unicode_ci NOT NULL,
  `usuario_rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `fecha_hora` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `movimiento_id` bigint DEFAULT NULL,
  PRIMARY KEY (`resolucion_recepcion_id`),
  KEY `resoluciones_recepcion_usuario_fk` (`usuario_rut`),
  KEY `resoluciones_recepcion_movimiento_fk` (`movimiento_id`),
  KEY `resoluciones_recepcion_detail_fk_idx` (`remesa_detalle_id`),
  CONSTRAINT `resoluciones_recepcion_detail_fk` FOREIGN KEY (`remesa_detalle_id`) REFERENCES `remesa_detalle` (`remesa_detalle_id`),
  CONSTRAINT `resoluciones_recepcion_movimiento_fk` FOREIGN KEY (`movimiento_id`) REFERENCES `movimientos_inventario` (`movimiento_id`),
  CONSTRAINT `resoluciones_recepcion_usuario_fk` FOREIGN KEY (`usuario_rut`) REFERENCES `usuarios` (`rut`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `roles` (
  `rol_id` bigint NOT NULL AUTO_INCREMENT,
  `sede_id` bigint DEFAULT NULL,
  `nombre` varchar(50) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descripcion` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `public_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `slug` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `permissions_initialized` tinyint(1) NOT NULL DEFAULT '0',
  `activo` tinyint(1) NOT NULL DEFAULT '1',
  PRIMARY KEY (`rol_id`),
  UNIQUE KEY `roles_sede_name_null_unique` ((coalesce(`sede_id`,0)),`nombre`),
  UNIQUE KEY `roles_public_id_unique` (`public_id`),
  UNIQUE KEY `roles_slug_unique` (`slug`),
  UNIQUE KEY `roles_sede_nombre_unique` (`sede_id`,`nombre`),
  CONSTRAINT `roles_sede_fk` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`sede_id`) ON DELETE SET NULL
) ENGINE=InnoDB AUTO_INCREMENT=1026 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `rotulos_unidosis` (
  `rotulo_id` bigint NOT NULL AUTO_INCREMENT,
  `preparacion_detalle_id` bigint NOT NULL,
  `identificador` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `contenido_generado` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `fecha_generacion` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`rotulo_id`),
  UNIQUE KEY `preparacion_detalle_id` (`preparacion_detalle_id`),
  UNIQUE KEY `identificador` (`identificador`),
  CONSTRAINT `fk_rotulos_unidosis_preparacion_detalle_id` FOREIGN KEY (`preparacion_detalle_id`) REFERENCES `preparacion_unidosis_detalle` (`preparacion_detalle_id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `sedes` (
  `sede_id` bigint NOT NULL AUTO_INCREMENT,
  `public_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `nombre` varchar(120) COLLATE utf8mb4_unicode_ci NOT NULL,
  `region_id` bigint DEFAULT NULL,
  `ciudad_id` bigint DEFAULT NULL,
  `calle` varchar(180) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `activa` tinyint(1) NOT NULL DEFAULT '1',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`sede_id`),
  UNIQUE KEY `sedes_nombre_unique` (`nombre`),
  UNIQUE KEY `sedes_public_id_unique` (`public_id`),
  KEY `sedes_region_fk` (`region_id`),
  KEY `sedes_ciudad_region_fk` (`ciudad_id`,`region_id`),
  CONSTRAINT `sedes_ciudad_region_fk` FOREIGN KEY (`ciudad_id`, `region_id`) REFERENCES `ciudades` (`ciudad_id`, `region_id`),
  CONSTRAINT `sedes_region_fk` FOREIGN KEY (`region_id`) REFERENCES `regiones` (`region_id`),
  CONSTRAINT `sedes_city_region_pair_check` CHECK ((((`ciudad_id` is null) and (`region_id` is null)) or ((`ciudad_id` is not null) and (`region_id` is not null))))
) ENGINE=InnoDB AUTO_INCREMENT=1002 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `sessions` (
  `id` varchar(255) COLLATE utf8mb4_unicode_ci NOT NULL,
  `user_id` bigint unsigned DEFAULT NULL,
  `ip_address` varchar(45) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `user_agent` text COLLATE utf8mb4_unicode_ci,
  `payload` longtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `last_activity` int NOT NULL,
  PRIMARY KEY (`id`),
  KEY `sessions_user_id_index` (`user_id`),
  KEY `sessions_last_activity_index` (`last_activity`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `solicitud_reposicion_detalle` (
  `solicitud_detalle_id` bigint NOT NULL AUTO_INCREMENT,
  `solicitud_id` bigint NOT NULL,
  `producto_id` bigint NOT NULL,
  `cantidad_solicitada` decimal(12,2) NOT NULL,
  `cantidad_aprobada` decimal(12,2) DEFAULT NULL,
  `stock_actual` decimal(12,2) DEFAULT NULL,
  `stock_minimo` decimal(12,2) DEFAULT NULL,
  `cantidad_objetivo` decimal(12,2) DEFAULT NULL,
  `ubicacion_destino_id` bigint DEFAULT NULL,
  `vida_util_minima_dias` smallint unsigned DEFAULT NULL,
  PRIMARY KEY (`solicitud_detalle_id`),
  UNIQUE KEY `solicitud_id` (`solicitud_id`,`producto_id`),
  KEY `fk_solicitud_reposicion_detalle_producto_id` (`producto_id`),
  KEY `solicitud_reposicion_ubicacion_destino_fk` (`ubicacion_destino_id`),
  CONSTRAINT `fk_solicitud_reposicion_detalle_producto_id` FOREIGN KEY (`producto_id`) REFERENCES `productos` (`producto_id`),
  CONSTRAINT `fk_solicitud_reposicion_detalle_solicitud_id` FOREIGN KEY (`solicitud_id`) REFERENCES `solicitudes_reposicion` (`solicitud_id`),
  CONSTRAINT `solicitud_reposicion_ubicacion_destino_fk` FOREIGN KEY (`ubicacion_destino_id`) REFERENCES `ubicaciones` (`ubicacion_id`),
  CONSTRAINT `solicitud_reposicion_detalle_chk_1` CHECK ((`cantidad_solicitada` > 0))
) ENGINE=InnoDB AUTO_INCREMENT=24063 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `solicitudes_ajuste_grupos` (
  `grupo_ajuste_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `estado` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'PENDIENTE',
  `usuario_solicita_rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `solicitante_es_qf` tinyint(1) NOT NULL DEFAULT '0',
  `usuario_autoriza_rut` varchar(12) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `motivo_resolucion` text COLLATE utf8mb4_unicode_ci,
  `fecha_solicitud` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `fecha_resolucion` timestamp NULL DEFAULT NULL,
  `public_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sede_id` bigint DEFAULT NULL,
  PRIMARY KEY (`grupo_ajuste_id`),
  UNIQUE KEY `solicitudes_ajuste_grupos_public_id_unique` (`public_id`),
  UNIQUE KEY `adjustment_group_site_unique` (`grupo_ajuste_id`,`sede_id`),
  KEY `solicitudes_ajuste_grupos_estado_fecha_idx` (`estado`,`fecha_solicitud`),
  KEY `solicitudes_ajuste_grupos_solicitante_fecha_idx` (`usuario_solicita_rut`,`fecha_solicitud`),
  KEY `solicitudes_ajuste_grupos_autorizador_fk` (`usuario_autoriza_rut`),
  KEY `solicitudes_ajuste_grupos_sede_id_index` (`sede_id`),
  CONSTRAINT `solicitudes_ajuste_grupos_autorizador_fk` FOREIGN KEY (`usuario_autoriza_rut`) REFERENCES `usuarios` (`rut`),
  CONSTRAINT `solicitudes_ajuste_grupos_sede_fk` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`sede_id`),
  CONSTRAINT `solicitudes_ajuste_grupos_solicitante_fk` FOREIGN KEY (`usuario_solicita_rut`) REFERENCES `usuarios` (`rut`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `solicitudes_ajuste_inventario` (
  `solicitud_ajuste_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `lote_id` bigint NOT NULL,
  `ubicacion_id` bigint NOT NULL,
  `tipo_ajuste` varchar(10) COLLATE utf8mb4_unicode_ci NOT NULL,
  `cantidad` decimal(12,2) NOT NULL,
  `motivo` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `movimiento_id` bigint DEFAULT NULL,
  `grupo_ajuste_id` bigint unsigned DEFAULT NULL,
  `public_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sede_id` bigint DEFAULT NULL,
  PRIMARY KEY (`solicitud_ajuste_id`),
  UNIQUE KEY `solicitudes_ajuste_inventario_public_id_unique` (`public_id`),
  KEY `solicitudes_ajuste_lote_fk` (`lote_id`),
  KEY `solicitudes_ajuste_ubicacion_fk` (`ubicacion_id`),
  KEY `solicitudes_ajuste_movimiento_fk` (`movimiento_id`),
  KEY `solicitudes_ajuste_grupo_idx` (`grupo_ajuste_id`),
  KEY `solicitudes_ajuste_inventario_sede_id_index` (`sede_id`),
  KEY `adjustment_detail_group_site_fk` (`grupo_ajuste_id`,`sede_id`),
  CONSTRAINT `adjustment_detail_group_site_fk` FOREIGN KEY (`grupo_ajuste_id`, `sede_id`) REFERENCES `solicitudes_ajuste_grupos` (`grupo_ajuste_id`, `sede_id`),
  CONSTRAINT `solicitudes_ajuste_grupo_fk` FOREIGN KEY (`grupo_ajuste_id`) REFERENCES `solicitudes_ajuste_grupos` (`grupo_ajuste_id`),
  CONSTRAINT `solicitudes_ajuste_inventario_sede_fk` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`sede_id`),
  CONSTRAINT `solicitudes_ajuste_lote_fk` FOREIGN KEY (`lote_id`) REFERENCES `lotes` (`lote_id`),
  CONSTRAINT `solicitudes_ajuste_movimiento_fk` FOREIGN KEY (`movimiento_id`) REFERENCES `movimientos_inventario` (`movimiento_id`),
  CONSTRAINT `solicitudes_ajuste_ubicacion_fk` FOREIGN KEY (`ubicacion_id`) REFERENCES `ubicaciones` (`ubicacion_id`),
  CONSTRAINT `adjustment_group_requires_site_check` CHECK (((`grupo_ajuste_id` is null) or (`sede_id` is not null)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `solicitudes_reposicion` (
  `solicitud_id` bigint NOT NULL AUTO_INCREMENT,
  `fecha_solicitud` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `estado` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'PENDIENTE',
  `origen_solicitud` varchar(16) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'MANUAL',
  `usuario_rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `public_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sede_id` bigint DEFAULT NULL,
  `unidad_solicitante` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `prioridad` varchar(20) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `motivo` text COLLATE utf8mb4_unicode_ci,
  `fecha_requerida` date DEFAULT NULL,
  `observaciones` text COLLATE utf8mb4_unicode_ci,
  `usuario_autoriza_rut` varchar(12) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `fecha_autorizacion` timestamp NULL DEFAULT NULL,
  `motivo_resolucion` text COLLATE utf8mb4_unicode_ci,
  PRIMARY KEY (`solicitud_id`),
  UNIQUE KEY `solicitudes_reposicion_public_id_unique` (`public_id`),
  KEY `fk_solicitudes_reposicion_usuario_rut` (`usuario_rut`),
  KEY `idx_solicitudes_reposicion_fecha_estado` (`fecha_solicitud`,`estado`),
  KEY `solicitudes_reposicion_sede_id_index` (`sede_id`),
  KEY `solicitudes_reposicion_autorizador_fk` (`usuario_autoriza_rut`),
  CONSTRAINT `fk_solicitudes_reposicion_usuario_rut` FOREIGN KEY (`usuario_rut`) REFERENCES `usuarios` (`rut`),
  CONSTRAINT `solicitudes_reposicion_autorizador_fk` FOREIGN KEY (`usuario_autoriza_rut`) REFERENCES `usuarios` (`rut`),
  CONSTRAINT `solicitudes_reposicion_sede_fk` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`sede_id`),
  CONSTRAINT `solicitudes_reposicion_chk_1` CHECK ((`estado` in (_utf8mb4'BORRADOR',_utf8mb4'SOLICITADA',_utf8mb4'AUTORIZADA',_utf8mb4'RECHAZADA',_utf8mb4'PARCIALMENTE_ATENDIDA',_utf8mb4'ATENDIDA',_utf8mb4'CANCELADA')))
) ENGINE=InnoDB AUTO_INCREMENT=23062 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `stock_minimos_ubicacion` (
  `stock_minimo_id` bigint NOT NULL AUTO_INCREMENT,
  `producto_id` bigint NOT NULL,
  `ubicacion_id` bigint NOT NULL,
  `stock_minimo` decimal(12,2) NOT NULL DEFAULT '0.00',
  `stock_maximo` decimal(12,2) DEFAULT NULL,
  PRIMARY KEY (`stock_minimo_id`),
  UNIQUE KEY `stock_minimos_ubicacion_producto_id_unique` (`producto_id`,`ubicacion_id`),
  KEY `fk_stock_minimo_ubicacion_id` (`ubicacion_id`),
  CONSTRAINT `fk_stock_minimo_producto_id` FOREIGN KEY (`producto_id`) REFERENCES `productos` (`producto_id`),
  CONSTRAINT `fk_stock_minimo_ubicacion_id` FOREIGN KEY (`ubicacion_id`) REFERENCES `ubicaciones` (`ubicacion_id`),
  CONSTRAINT `stock_minimos_ubicacion_chk_1` CHECK ((`stock_minimo` >= 0))
) ENGINE=InnoDB AUTO_INCREMENT=17064 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `traspaso_detalle` (
  `traspaso_detalle_id` bigint NOT NULL AUTO_INCREMENT,
  `traspaso_id` bigint NOT NULL,
  `lote_id` bigint NOT NULL,
  `cantidad` decimal(12,2) NOT NULL,
  PRIMARY KEY (`traspaso_detalle_id`),
  KEY `fk_traspaso_detalle_traspaso_id` (`traspaso_id`),
  KEY `fk_traspaso_detalle_lote_id` (`lote_id`),
  CONSTRAINT `fk_traspaso_detalle_lote_id` FOREIGN KEY (`lote_id`) REFERENCES `lotes` (`lote_id`),
  CONSTRAINT `fk_traspaso_detalle_traspaso_id` FOREIGN KEY (`traspaso_id`) REFERENCES `traspasos_inventario` (`traspaso_id`),
  CONSTRAINT `traspaso_detalle_chk_1` CHECK ((`cantidad` > 0))
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `traspasos_inventario` (
  `traspaso_id` bigint NOT NULL AUTO_INCREMENT,
  `fecha_hora` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `origen_id` bigint NOT NULL,
  `destino_id` bigint NOT NULL,
  `usuario_rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `observacion` text COLLATE utf8mb4_unicode_ci,
  `sede_id` bigint DEFAULT NULL,
  PRIMARY KEY (`traspaso_id`),
  KEY `fk_traspasos_inventario_origen_id` (`origen_id`),
  KEY `fk_traspasos_inventario_destino_id` (`destino_id`),
  KEY `fk_traspasos_inventario_usuario_rut` (`usuario_rut`),
  KEY `traspasos_inventario_sede_id_index` (`sede_id`),
  CONSTRAINT `fk_traspasos_inventario_destino_id` FOREIGN KEY (`destino_id`) REFERENCES `ubicaciones` (`ubicacion_id`),
  CONSTRAINT `fk_traspasos_inventario_origen_id` FOREIGN KEY (`origen_id`) REFERENCES `ubicaciones` (`ubicacion_id`),
  CONSTRAINT `fk_traspasos_inventario_usuario_rut` FOREIGN KEY (`usuario_rut`) REFERENCES `usuarios` (`rut`),
  CONSTRAINT `traspasos_inventario_sede_fk` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`sede_id`),
  CONSTRAINT `traspasos_inventario_chk_1` CHECK ((`origen_id` <> `destino_id`))
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `tratamiento_indicaciones` (
  `tratamiento_indicacion_id` bigint NOT NULL AUTO_INCREMENT,
  `tratamiento_id` bigint NOT NULL,
  `indicacion` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `orden` smallint unsigned NOT NULL DEFAULT '0',
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`tratamiento_indicacion_id`),
  UNIQUE KEY `tratamiento_indicaciones_treatment_order_unique` (`tratamiento_id`,`orden`),
  KEY `tratamiento_indicaciones_plan_idx` (`tratamiento_id`),
  CONSTRAINT `tratamiento_indicaciones_plan_fk` FOREIGN KEY (`tratamiento_id`) REFERENCES `tratamientos` (`tratamiento_id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=13451 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `tratamiento_medicamentos` (
  `tratamiento_medicamento_id` bigint NOT NULL AUTO_INCREMENT,
  `tratamiento_id` bigint NOT NULL,
  `producto_id` bigint NOT NULL,
  `unidades_por_toma` decimal(12,2) NOT NULL,
  `via_administracion` varchar(80) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `frecuencia` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `horario` varchar(50) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `fecha_inicio` date DEFAULT NULL,
  `fecha_termino` date DEFAULT NULL,
  `indicaciones` text COLLATE utf8mb4_unicode_ci,
  `created_at` timestamp NULL DEFAULT NULL,
  `updated_at` timestamp NULL DEFAULT NULL,
  PRIMARY KEY (`tratamiento_medicamento_id`),
  KEY `tratamiento_medicamentos_plan_idx` (`tratamiento_id`),
  KEY `tratamiento_medicamentos_producto_fk` (`producto_id`),
  CONSTRAINT `tratamiento_medicamentos_plan_fk` FOREIGN KEY (`tratamiento_id`) REFERENCES `tratamientos` (`tratamiento_id`) ON DELETE CASCADE,
  CONSTRAINT `tratamiento_medicamentos_producto_fk` FOREIGN KEY (`producto_id`) REFERENCES `productos` (`producto_id`)
) ENGINE=InnoDB AUTO_INCREMENT=12453 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `tratamiento_seguimientos` (
  `tratamiento_seguimiento_id` bigint NOT NULL AUTO_INCREMENT,
  `tratamiento_id` bigint NOT NULL,
  `frecuencia` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `proximo_control` date DEFAULT NULL,
  `observaciones` text COLLATE utf8mb4_unicode_ci,
  `registrado_por_rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`tratamiento_seguimiento_id`),
  KEY `tratamiento_seguimientos_plan_idx` (`tratamiento_id`,`created_at`),
  KEY `tratamiento_seguimientos_usuario_fk` (`registrado_por_rut`),
  CONSTRAINT `tratamiento_seguimientos_plan_fk` FOREIGN KEY (`tratamiento_id`) REFERENCES `tratamientos` (`tratamiento_id`) ON DELETE CASCADE,
  CONSTRAINT `tratamiento_seguimientos_usuario_fk` FOREIGN KEY (`registrado_por_rut`) REFERENCES `usuarios` (`rut`)
) ENGINE=InnoDB AUTO_INCREMENT=14452 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `tratamientos` (
  `tratamiento_id` bigint NOT NULL AUTO_INCREMENT,
  `paciente_rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descripcion` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `fecha_inicio` date NOT NULL,
  `fecha_termino` date DEFAULT NULL,
  `activo` tinyint(1) NOT NULL DEFAULT '1',
  `sede_id` bigint DEFAULT NULL,
  `nombre` text COLLATE utf8mb4_unicode_ci,
  `tipo_tratamiento` varchar(24) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'SEGUIMIENTO',
  `objetivo` text COLLATE utf8mb4_unicode_ci,
  `ingreso_id` bigint DEFAULT NULL,
  `tratamiento_origen_id` bigint DEFAULT NULL,
  `responsable_rut` varchar(12) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `profesional_rut` varchar(12) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `frecuencia_seguimiento` varchar(120) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `proximo_control` date DEFAULT NULL,
  `observaciones` text COLLATE utf8mb4_unicode_ci,
  `estado` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT 'ACTIVO',
  `public_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  PRIMARY KEY (`tratamiento_id`),
  UNIQUE KEY `treatment_patient_unique` (`tratamiento_id`,`paciente_rut`),
  UNIQUE KEY `tratamientos_origin_patient_unique` (`tratamiento_origen_id`,`paciente_rut`),
  UNIQUE KEY `tratamientos_public_id_unique` (`public_id`),
  KEY `fk_tratamientos_paciente_rut` (`paciente_rut`),
  KEY `tratamientos_sede_id_index` (`sede_id`),
  KEY `tratamientos_ingreso_idx` (`ingreso_id`),
  KEY `tratamientos_responsable_fk` (`responsable_rut`),
  KEY `tratamientos_profesional_fk` (`profesional_rut`),
  KEY `tratamientos_origen_idx` (`tratamiento_origen_id`),
  CONSTRAINT `fk_tratamientos_paciente_rut` FOREIGN KEY (`paciente_rut`) REFERENCES `pacientes` (`rut`),
  CONSTRAINT `tratamientos_ingreso_patient_site_fk` FOREIGN KEY (`ingreso_id`, `paciente_rut`, `sede_id`) REFERENCES `ingresos_pacientes` (`ingreso_id`, `paciente_rut`, `sede_id`) ON DELETE RESTRICT,
  CONSTRAINT `tratamientos_origin_patient_fk` FOREIGN KEY (`tratamiento_origen_id`, `paciente_rut`) REFERENCES `tratamientos` (`tratamiento_id`, `paciente_rut`) ON DELETE RESTRICT,
  CONSTRAINT `tratamientos_profesional_fk` FOREIGN KEY (`profesional_rut`) REFERENCES `personal_salud` (`rut`) ON DELETE SET NULL,
  CONSTRAINT `tratamientos_responsable_fk` FOREIGN KEY (`responsable_rut`) REFERENCES `usuarios` (`rut`) ON DELETE SET NULL,
  CONSTRAINT `tratamientos_sede_fk` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`sede_id`),
  CONSTRAINT `tratamientos_chk_1` CHECK (((`fecha_termino` is null) or (`fecha_termino` >= `fecha_inicio`))),
  CONSTRAINT `tratamientos_ingreso_requires_site_check` CHECK (`ingreso_id` IS NULL OR `sede_id` IS NOT NULL)
) ENGINE=InnoDB AUTO_INCREMENT=11453 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `ubicaciones` (
  `ubicacion_id` bigint NOT NULL AUTO_INCREMENT,
  `nombre` varchar(100) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `descripcion` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `public_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sede_id` bigint DEFAULT NULL,
  PRIMARY KEY (`ubicacion_id`),
  UNIQUE KEY `ubicaciones_sede_name_null_unique` ((coalesce(`sede_id`,0)),`nombre`),
  UNIQUE KEY `ubicaciones_public_id_unique` (`public_id`),
  UNIQUE KEY `ubicaciones_sede_nombre_unique` (`sede_id`,`nombre`),
  KEY `ubicaciones_sede_id_index` (`sede_id`),
  CONSTRAINT `ubicaciones_sede_fk` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`sede_id`),
  CONSTRAINT `ubicaciones_chk_1` CHECK ((`tipo` in (_utf8mb4'BODEGA',_utf8mb4'VITRINA',_utf8mb4'CARRO_PARO',_utf8mb4'CARRO_UNIDOSIS')))
) ENGINE=InnoDB AUTO_INCREMENT=13007 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `unidades_medida` (
  `unidad_medida_id` bigint unsigned NOT NULL AUTO_INCREMENT,
  `codigo` varchar(30) COLLATE utf8mb4_unicode_ci NOT NULL,
  `nombre` varchar(80) COLLATE utf8mb4_unicode_ci NOT NULL,
  `tipo` varchar(20) COLLATE utf8mb4_unicode_ci NOT NULL,
  `activo` tinyint(1) NOT NULL DEFAULT '1',
  PRIMARY KEY (`unidad_medida_id`),
  UNIQUE KEY `unidades_medida_codigo_unique` (`codigo`),
  KEY `unidades_medida_tipo_index` (`tipo`)
) ENGINE=InnoDB AUTO_INCREMENT=1033 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `usuario_rol` (
  `usuario_rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `rol_id` bigint NOT NULL,
  `asignado_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`usuario_rut`,`rol_id`),
  KEY `fk_usuario_rol_rol_id` (`rol_id`),
  CONSTRAINT `fk_usuario_rol_rol_id` FOREIGN KEY (`rol_id`) REFERENCES `roles` (`rol_id`),
  CONSTRAINT `fk_usuario_rol_usuario_rut` FOREIGN KEY (`usuario_rut`) REFERENCES `usuarios` (`rut`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `usuarios` (
  `rut` varchar(12) COLLATE utf8mb4_unicode_ci NOT NULL,
  `password_hash` text COLLATE utf8mb4_unicode_ci NOT NULL,
  `activo` tinyint(1) NOT NULL DEFAULT '1',
  `creado_at` timestamp NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `public_id` char(36) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `sede_id` bigint DEFAULT NULL,
  `intentos_fallidos` tinyint unsigned NOT NULL DEFAULT '0',
  `bloqueada_at` timestamp NULL DEFAULT NULL,
  `email` varchar(255) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `email_verified_at` timestamp NULL DEFAULT NULL,
  `password_change_required` tinyint(1) NOT NULL DEFAULT '0',
  `temporary_password_expires_at` timestamp NULL DEFAULT NULL,
  `persona_id` bigint unsigned NOT NULL,
  `auth_session_version` bigint unsigned NOT NULL DEFAULT '0',
  PRIMARY KEY (`rut`),
  UNIQUE KEY `usuarios_persona_id_unique` (`persona_id`),
  UNIQUE KEY `usuarios_rut_persona_unique` (`rut`,`persona_id`),
  UNIQUE KEY `usuarios_public_id_unique` (`public_id`),
  UNIQUE KEY `usuarios_email_unique` (`email`),
  KEY `usuarios_sede_id_index` (`sede_id`),
  KEY `usuarios_bloqueada_at_idx` (`bloqueada_at`),
  CONSTRAINT `usuarios_persona_id_fk` FOREIGN KEY (`persona_id`) REFERENCES `personas` (`persona_id`),
  CONSTRAINT `usuarios_rut_persona_fk` FOREIGN KEY (`rut`, `persona_id`) REFERENCES `personas` (`rut`, `persona_id`),
  CONSTRAINT `usuarios_sede_fk` FOREIGN KEY (`sede_id`) REFERENCES `sedes` (`sede_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE ALGORITHM=UNDEFINED SQL SECURITY DEFINER VIEW `vw_stock_producto_ubicacion` AS select `p`.`producto_id` AS `producto_id`,`p`.`nombre` AS `producto`,`u`.`sede_id` AS `sede_id`,`u`.`ubicacion_id` AS `ubicacion_id`,`u`.`nombre` AS `ubicacion`,coalesce(sum((case when ((`l`.`estado` = 'ACTIVO') and (`l`.`fecha_vencimiento` >= curdate())) then coalesce(`i`.`cantidad`,0) else 0 end)),0) AS `stock_disponible`,`sm`.`stock_minimo` AS `stock_minimo`,(case when (coalesce(sum((case when ((`l`.`estado` = 'ACTIVO') and (`l`.`fecha_vencimiento` >= curdate())) then coalesce(`i`.`cantidad`,0) else 0 end)),0) <= `sm`.`stock_minimo`) then 1 else 0 end) AS `es_stock_critico` from ((((`stock_minimos_ubicacion` `sm` join `productos` `p` on((`p`.`producto_id` = `sm`.`producto_id`))) join `ubicaciones` `u` on((`u`.`ubicacion_id` = `sm`.`ubicacion_id`))) left join `lotes` `l` on((`l`.`producto_id` = `sm`.`producto_id`))) left join `inventario` `i` on(((`i`.`lote_id` = `l`.`lote_id`) and (`i`.`ubicacion_id` = `sm`.`ubicacion_id`)))) where (`p`.`activo` = 1) group by `p`.`producto_id`,`p`.`nombre`,`u`.`sede_id`,`u`.`ubicacion_id`,`u`.`nombre`,`sm`.`stock_minimo`;

SET FOREIGN_KEY_CHECKS=1;
