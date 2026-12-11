<?php
/**
 * ==============================================================================
 * CONEXIÓN A BASE DE DATOS Y UTILIDADES (db.php)
 * Fit Tracker App - Web App / PWA de Entrenamiento Personalizado
 * ==============================================================================
 */

// Parámetros de conexión a MariaDB / MySQL (predeterminados para entorno XAMPP)
$rawDbHost = getenv('DB_HOST');
$defaultDbHost = (PHP_OS_FAMILY === 'Windows') ? '127.0.0.1' : 'localhost';
$resolvedDbHost = ($rawDbHost !== false && $rawDbHost !== '') ? $rawDbHost : $defaultDbHost;
if (PHP_OS_FAMILY === 'Windows' && strtolower($resolvedDbHost) === 'localhost') {
    // Evita la demora de resolución DNS IPv6 (::1) en Windows XAMPP
    $resolvedDbHost = '127.0.0.1';
}
define('DB_HOST', $resolvedDbHost);
define('DB_PORT', getenv('DB_PORT') ?: '3306');
define('DB_NAME', getenv('DB_NAME') ?: 'fit_tracker_db');
define('DB_USER', getenv('DB_USER') ?: 'root');
define('DB_PASS', getenv('DB_PASS') !== false ? getenv('DB_PASS') : '');
define('DB_CHARSET', getenv('DB_CHARSET') ?: 'utf8mb4');

/**
 * Obtiene la instancia singleton de la conexión PDO.
 * Si la base de datos o las tablas no existen, intenta inicializarlas automáticamente
 * a partir de schema.sql.
 * 
 * @return PDO
 */
function getDBConnection(): PDO {
    static $pdo = null;

    if ($pdo !== null) {
        return $pdo;
    }

    $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=%s', DB_HOST, DB_PORT, DB_NAME, DB_CHARSET);
    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
        PDO::ATTR_TIMEOUT            => 5,
        PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES " . DB_CHARSET
    ];

    try {
        $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
    } catch (PDOException $e) {
        // Si el error es 1049 (Unknown database), intentamos crearla y ejecutar schema.sql
        if ($e->getCode() == 1049 || strpos($e->getMessage(), 'Unknown database') !== false) {
            try {
                $serverDsn = sprintf('mysql:host=%s;port=%s;charset=%s', DB_HOST, DB_PORT, DB_CHARSET);
                $serverPdo = new PDO($serverDsn, DB_USER, DB_PASS, $options);
                $serverPdo->exec("CREATE DATABASE IF NOT EXISTS `" . DB_NAME . "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;");

                // Conectar a la nueva BD
                $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);

                // Importar schema_v2.sql si existe (o schema.sql)
                $schemaFile = __DIR__ . DIRECTORY_SEPARATOR . 'schema_v2.sql';
                if (!file_exists($schemaFile)) {
                    $schemaFile = __DIR__ . DIRECTORY_SEPARATOR . 'schema.sql';
                }
                if (file_exists($schemaFile)) {
                    $sql = file_get_contents($schemaFile);
                    $pdo->exec($sql);
                }
            } catch (Exception $initException) {
                http_response_code(500);
                echo json_encode([
                    'success' => false,
                    'error'   => 'Error al auto-inicializar la base de datos: ' . $initException->getMessage()
                ], JSON_UNESCAPED_UNICODE);
                exit;
            }
        } else {
            http_response_code(500);
            echo json_encode([
                'success' => false,
                'error'   => 'Error de conexión a la base de datos: ' . $e->getMessage()
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    // Asegurar que la tabla registro_cargas tenga la columna pesos_series y soporte S1..S6
    ensureRegistroCargasSchema($pdo);

    return $pdo;
}

/**
 * Verifica y aplica de forma segura e idempotente la migración de `registro_cargas`
 * (columna `pesos_series` y restricción `chk_semana_valida` para semanas 1..6)
 * sobre la base de datos actualmente conectada (MySQL 5.7/8.0 y MariaDB 10+).
 */
function ensureRegistroCargasSchema(PDO $pdo): void {
    static $checked = false;
    if ($checked) {
        return;
    }
    if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['_fit_schema_v4_ok'])) {
        $checked = true;
        return;
    }
    $checked = true;

    try {
        $stmtTable = $pdo->query("SHOW TABLES LIKE 'registro_cargas'");
        if (!$stmtTable || !$stmtTable->fetch()) {
            return;
        }

        // 1. Verificar existencia de `pesos_series`
        $stmtCol = $pdo->query("SHOW COLUMNS FROM `registro_cargas` LIKE 'pesos_series'");
        $hasCol = (bool)($stmtCol && $stmtCol->fetch());
        if (!$hasCol) {
            $pdo->exec("ALTER TABLE `registro_cargas` ADD COLUMN `pesos_series` TEXT NULL DEFAULT NULL COMMENT 'JSON array con pesos por serie ej [30, 35, 35, 45]' AFTER `peso_kg`");
            $hasCol = true;
        }

        // 2. Verificar restricción `chk_semana_valida` (debe permitir 1..6)
        $stmtCreate = $pdo->query("SHOW CREATE TABLE `registro_cargas`");
        $createRow = $stmtCreate ? $stmtCreate->fetch(PDO::FETCH_ASSOC) : null;
        $createSql = $createRow['Create Table'] ?? '';

        if ($createSql !== '' && stripos($createSql, 'chk_semana_valida') !== false) {
            if (preg_match('/chk_semana_valida.*?between\s+1\s+and\s+5/i', $createSql)) {
                try {
                    $pdo->exec("ALTER TABLE `registro_cargas` DROP CHECK `chk_semana_valida`");
                } catch (PDOException $eDropCheck) {
                    try {
                        $pdo->exec("ALTER TABLE `registro_cargas` DROP CONSTRAINT `chk_semana_valida`");
                    } catch (PDOException $eDropConstraint) {
                        // Continuar si el motor no soporta DROP CONSTRAINT
                    }
                }
                try {
                    $pdo->exec("ALTER TABLE `registro_cargas` ADD CONSTRAINT `chk_semana_valida` CHECK (`semana` BETWEEN 1 AND 6)");
                } catch (PDOException $eAddCheck) {
                    // Ignorar si ya existe o no está soportado
                }
            }
        }

        if (session_status() === PHP_SESSION_ACTIVE && $hasCol) {
            $_SESSION['_fit_schema_v4_ok'] = true;
            $_SESSION['_fit_has_pesos_series'] = true;
        }
    } catch (PDOException $e) {
        // No bloquear la conexión si el usuario DB no tiene permisos de ALTER
    }
}

/**
 * Indica si la columna `pesos_series` existe actualmente en `registro_cargas`.
 */
function hasRegistroCargasPesosSeries(PDO $pdo): bool {
    if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['_fit_has_pesos_series'])) {
        return true;
    }
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `registro_cargas` LIKE 'pesos_series'");
        $exists = (bool)($stmt && $stmt->fetch());
        if ($exists && session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['_fit_has_pesos_series'] = true;
        }
        return $exists;
    } catch (PDOException $e) {
        return false;
    }
}

/**
 * Función auxiliar para emitir respuestas JSON estandarizadas
 * 
 * @param bool $success
 * @param mixed $data
 * @param string|null $message
 * @param int $statusCode
 */
function sendJsonResponse(bool $success, $data = null, ?string $message = null, int $statusCode = 200): void {
    if (!headers_sent()) {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-cache, no-store, must-revalidate');
    }

    $response = ['success' => $success];

    if ($message !== null) {
        $response['message'] = $message;
    }

    if ($data !== null) {
        $response['data'] = $data;
    }

    echo json_encode($response, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

/**
 * Lee y decodifica la carga útil JSON enviada en el cuerpo de la solicitud POST/PUT
 * 
 * @return array
 */
function getJsonInput(): array {
    $raw = file_get_contents('php://input');
    if (empty($raw)) {
        return !empty($_POST) ? $_POST : [];
    }
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
        return $decoded;
    }
    if (!empty($_POST)) {
        return $_POST;
    }
    return [];
}
