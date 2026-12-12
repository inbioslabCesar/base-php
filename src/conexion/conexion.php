<?php
require_once __DIR__ . '/../config/config.php';

/**
 * Detecta si la peticion espera una respuesta JSON (AJAX / sincronizacion offline).
 */
if (!function_exists('conexion_peticion_espera_json')) {
    function conexion_peticion_espera_json(): bool
    {
        $accept = strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? ''));
        if (strpos($accept, 'application/json') !== false) {
            return true;
        }
        return isset($_POST['offline_sync']) && (string)$_POST['offline_sync'] === '1';
    }
}

// Reintentos solo ante fallos transitorios de conexion (SQLSTATE HY000 / codigo 2002 y similares).
$conexionMaxIntentos = 3;
$conexionEsperaMicros = 250000; // 250 ms, se duplica en cada reintento
$pdo = null;
$ultimoErrorConexion = null;

for ($intento = 1; $intento <= $conexionMaxIntentos; $intento++) {
    try {
        $pdo = new PDO("mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4", DB_USER, DB_PASS);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec("SET time_zone = '-05:00'");
        $ultimoErrorConexion = null;
        break;
    } catch (PDOException $e) {
        $pdo = null;
        $ultimoErrorConexion = $e;
        $codigo = (int)($e->errorInfo[1] ?? 0);
        // 2002 = no se pudo conectar al servidor/socket, 2006 = server gone away, 2013 = conexion perdida.
        $transitorio = in_array($codigo, [2002, 2006, 2013], true);
        error_log(
            'Error de conexión [' . (isset($empresa) ? (string)$empresa : 'desconocida') . '] intento '
            . $intento . '/' . $conexionMaxIntentos . ': ' . $e->getMessage()
            . ' | host=' . DB_HOST
            . ' | db=' . DB_NAME
            . ' | user=' . DB_USER
        );
        if (!$transitorio || $intento >= $conexionMaxIntentos) {
            break;
        }
        usleep($conexionEsperaMicros);
        $conexionEsperaMicros *= 2;
    }
}

if ($pdo === null) {
    if (PHP_SAPI !== 'cli' && !headers_sent()) {
        http_response_code(503);
        header('Retry-After: 30');
    }
    if (PHP_SAPI !== 'cli' && conexion_peticion_espera_json()) {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=UTF-8');
        }
        echo json_encode([
            'ok' => false,
            'retryable' => true,
            'message' => 'No se pudo conectar a la base de datos. Intenta más tarde.',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    die('No se pudo conectar a la base de datos. Intenta más tarde.');
}
