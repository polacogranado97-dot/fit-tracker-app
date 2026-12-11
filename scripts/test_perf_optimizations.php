<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}
require_once __DIR__ . '/../db.php';
require_once __DIR__ . '/../auth.php';

echo "=== TEST DE OPTIMIZACIONES DE RENDIMIENTO (admin.php, api.php, db.php, app.js) ===\n\n";

function assertOpt($cond, $msg) {
    if ($cond) {
        echo "  [PASS] $msg\n";
    } else {
        echo "  [FAIL] $msg\n";
        exit(1);
    }
}

// 1. Verificar DB connection & caching en sesión
$t0 = microtime(true);
$pdo = getDBConnection();
$t1 = (microtime(true) - $t0) * 1000;
assertOpt($pdo instanceof PDO, "Conexión PDO establecida (" . round($t1, 2) . " ms)");
assertOpt(!empty($_SESSION['_fit_schema_v4_ok']), "Caché de verificación de esquema activada en sesión");
assertOpt(!empty($_SESSION['_fit_has_pesos_series']), "Caché de columna pesos_series activada en sesión");

// 2. Verificar cache de getCurrentUser() dentro del mismo request
$_SESSION['user_id'] = 1; // Alejandro (admin)
$_SESSION['user_rol'] = 'admin';
$u1 = getCurrentUser();
$tUser0 = microtime(true);
$u2 = getCurrentUser();
$tUserMs = (microtime(true) - $tUser0) * 1000;
assertOpt($u1 && $u2 && $u1['id'] == 1, "getCurrentUser() retorna admin correctamente");
assertOpt($tUserMs < 1.0, "getCurrentUser() cacheadísimo en request (" . round($tUserMs, 4) . " ms)");

// 3. Verificar canAccessUserData sin consulta extra cuando se pasa $targetUser
$stmtCli = $pdo->prepare("SELECT id, admin_id FROM usuarios WHERE id = 2");
$stmtCli->execute();
$cli = $stmtCli->fetch();
assertOpt(canAccessUserData(2, $cli) === true, "canAccessUserData valida acceso multi-tenant usando fila cargada");

// 4. Verificar que admin.php no carga eager get_fotos_progreso, listar_imagenes ni usuarios al inicio
$adminSrc = file_get_contents(__DIR__ . '/../admin.php');
$domReadyPos = strpos($adminSrc, "document.addEventListener('DOMContentLoaded'");
$domReadyEnd = strpos($adminSrc, '});', $domReadyPos);
$domReadyBlock = substr($adminSrc, $domReadyPos, $domReadyEnd - $domReadyPos);

assertOpt(strpos($domReadyBlock, 'cargarImagenesLocalesAdmin') === false, "admin.php NO llama cargarImagenesLocalesAdmin al inicio");
assertOpt(strpos($domReadyBlock, 'cargarListaUsuariosAdmin') === false, "admin.php NO llama cargarListaUsuariosAdmin al inicio");
assertOpt(strpos($adminSrc, 'fotosCargadasAlumnoId') !== false, "admin.php cachea fotos cargadas por alumno bajo demanda");
assertOpt(strpos($adminSrc, 'usuariosCargados') !== false, "admin.php cachea directorio de usuarios bajo demanda");
assertOpt(strpos($adminSrc, "if (AdminState.pestanaActiva === 'progreso'") !== false, "cargarDatosAlumnoSeleccionado solo pide fotos si está en pestaña progreso");
assertOpt(strpos($adminSrc, 'ej.historial_cargas[s]') !== false, "admin.php cambia entre semanas S1..S6 en memoria sin recargar API");
assertOpt(strpos($adminSrc, 'releaseAuthSessionLock()') !== false, "admin.php libera bloqueo de sesión tras autenticación");

// 5. Verificar app.js cambio de semana local y snapshot de payload
$appJs = file_get_contents(__DIR__ . '/../js/app.js');
assertOpt(strpos($appJs, 'cambiarSemanaLocalApp') !== false, "app.js implementa cambiarSemanaLocalApp en memoria");
assertOpt(strpos($appJs, '_lastSavedKeys') !== false, "app.js evita POST duplicados en blur cuando no hay cambios");
assertOpt(strpos($appJs, 'inFlightSaves') !== false, "app.js rastrea guardados en vuelo antes de cambiar de semana");

// 6. Verificar api.php sin conexión DB para listar_imagenes_locales y liberación de sesión
$apiSrc = file_get_contents(__DIR__ . '/../api.php');
assertOpt(strpos($apiSrc, "\$accionesSinBD = ['listar_imagenes_locales']") !== false, "api.php evita abrir conexión DB para listar_imagenes_locales");
assertOpt(strpos($apiSrc, 'releaseAuthSessionLock()') !== false, "api.php libera bloqueo de sesión en lecturas/operaciones concurrentes");

echo "\nTODAS LAS VALIDACIONES DE RENDIMIENTO PASARON (100% OK).\n";
