-- ==============================================================================
-- FIT TRACKER PRO - MIGRACIÓN SQL V4 (PESOS POR SERIE Y SEMANA 6)
-- Compatible con: MySQL 8.0+ y MariaDB 10.2+
-- Archivo: migracion_v4_series_s6.sql
--
-- CÓMO EJECUTAR (SIN USAR EL FORMULARIO VISUAL DE ESTRUCTURA DE PHPMYADMIN):
-- 1. En phpMyAdmin:
--    a) Haz clic en el nombre de tu base de datos en el panel izquierdo (ej. fit_tracker_db).
--    b) Abre la pestaña "SQL" o "Importar" en el menú superior.
--    c) Pega este script o selecciona este archivo y pulsa "Continuar".
-- 2. Desde consola (CLI):
--    mysql -u root -p nombre_de_tu_bd < migracion_v4_series_s6.sql
-- ==============================================================================

-- 1. Agregar columna `pesos_series` en `registro_cargas` solo si aún no existe
SET @col_exists := (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'registro_cargas'
      AND COLUMN_NAME = 'pesos_series'
);

SET @sql_add_col := IF(
    @col_exists = 0,
    "ALTER TABLE `registro_cargas` ADD COLUMN `pesos_series` TEXT NULL DEFAULT NULL COMMENT 'JSON array con pesos por serie ej [30, 35, 35, 45]' AFTER `peso_kg`",
    'SELECT "OK: La columna pesos_series ya existe en registro_cargas" AS estado'
);
PREPARE stmt_col FROM @sql_add_col;
EXECUTE stmt_col;
DEALLOCATE PREPARE stmt_col;

-- 2. Actualizar restricción de semanas válidas para permitir S1..S6
SET @old_chk := (
    SELECT COUNT(*)
    FROM information_schema.TABLE_CONSTRAINTS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'registro_cargas'
      AND CONSTRAINT_NAME = 'chk_semana_valida'
);

SET @sql_drop_chk := IF(
    @old_chk > 0,
    'ALTER TABLE `registro_cargas` DROP CONSTRAINT `chk_semana_valida`',
    'SELECT "OK: Sin restriccion previa chk_semana_valida" AS estado'
);
PREPARE stmt_drop_chk FROM @sql_drop_chk;
EXECUTE stmt_drop_chk;
DEALLOCATE PREPARE stmt_drop_chk;

ALTER TABLE `registro_cargas`
ADD CONSTRAINT `chk_semana_valida` CHECK (`semana` BETWEEN 1 AND 6);

ALTER TABLE `registro_cargas`
MODIFY COLUMN `semana` INT NOT NULL COMMENT 'Semana del microciclo (1 al 6)';
