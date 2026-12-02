<?php
// CRM Equipo Invisible — funciones compartidas.
require_once __DIR__ . '/config.php';

date_default_timezone_set('America/Caracas');
mb_internal_encoding('UTF-8');

const ETAPAS  = ['Nuevo', 'Conversando', 'Interesado', 'Cliente', 'Perdido'];
const ORIGENES = ['WhatsApp', 'Web', 'Formulario', 'Manual'];
const MODELOS_GEMINI = ['gemini-3.6-flash', 'gemini-3.5-flash-lite', 'gemini-3.8-flash'];
const RESPUESTA_FALLA = '¡Gracias por escribir! En un momento te atiende una persona.';
const ESTADOS_CITA = ['Pendiente', 'Confirmada', 'Completada', 'Cancelada', 'No asistió'];
const ESTADOS_CITA_ACTIVOS = ['Pendiente', 'Confirmada']; // ocupan el horario
const DIAS_ES = [1 => 'lunes', 2 => 'martes', 3 => 'miércoles', 4 => 'jueves', 5 => 'viernes', 6 => 'sábado', 7 => 'domingo'];
const MESES_ES = [1 => 'enero', 2 => 'febrero', 3 => 'marzo', 4 => 'abril', 5 => 'mayo', 6 => 'junio', 7 => 'julio',
    8 => 'agosto', 9 => 'septiembre', 10 => 'octubre', 11 => 'noviembre', 12 => 'diciembre'];

const PLANTILLA_SABE = <<<TXT
NEGOCIO
Nombre del negocio:
A qué nos dedicamos (en 2 o 3 líneas):
Ciudad / zona donde atendemos:

QUÉ VENDEMOS Y PRECIOS
- Producto o servicio 1: precio
- Producto o servicio 2: precio
- ¿Hay delivery o envíos? ¿Cuánto cuesta?

HORARIO Y UBICACIÓN
Horario: lunes a viernes de 8:00 a 5:00, sábados de 9:00 a 1:00
Dirección:
Enlace de Google Maps:

FORMAS DE PAGO
- Pago móvil / transferencia (banco):
- Divisas en efectivo / Zelle / Binance:
- ¿Se puede pagar en cuotas?

PREGUNTAS FRECUENTES
P:
R:

P:
R:

CÓMO HABLAMOS
Cercanos y respetuosos, tuteamos al cliente, usamos pocos emojis.

QUÉ NO DEBE HACER
- No dar descuentos ni inventar promociones.
- No prometer productos, stock ni servicios que no estén aquí.
- No hablar de temas que no tengan que ver con el negocio.
TXT;

// ---------------------------------------------------------------- utilidades

function h($v): string
{
    return htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function ahora(): string
{
    return date('Y-m-d H:i:s');
}

function fallo_fatal(string $titulo, string $detalle, int $codigo = 500): void
{
    http_response_code($codigo);
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<div style="font-family:system-ui,sans-serif;max-width:560px;margin:60px auto;padding:24px;border:1px solid #f1c0c0;border-radius:12px;background:#fff6f6">'
        . '<h2 style="margin-top:0">⚠️ ' . h($titulo) . '</h2><p>' . h($detalle) . '</p></div>';
    exit;
}


function es_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off') return true;
    $proto = strtolower(trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))[0]));
    if ($proto === 'https') return true;
    if (str_contains((string)($_SERVER['HTTP_CF_VISITOR'] ?? ''), 'https')) return true;
    return false;
}

// Ruta de la carpeta del CRM en la URL, sin barra final. Ej: "/crm" o "".
function base_path(): string
{
    $dir = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/index.php')));
    $niveles = defined('CRM_NIVEL') ? (int)CRM_NIVEL : 0; // scripts dentro de subcarpetas (api/)
    for ($i = 0; $i < $niveles; $i++) {
        $dir = str_replace('\\', '/', dirname($dir));
    }
    return rtrim($dir, '/');
}

// Dirección completa del CRM calculada desde la petición. Ej: "https://xxxx.trycloudflare.com/crm".
function base_url(): string
{
    $host = (string)($_SERVER['HTTP_X_FORWARDED_HOST'] ?? $_SERVER['HTTP_HOST'] ?? 'localhost');
    $host = preg_replace('/[^A-Za-z0-9.\-:\[\]]/', '', trim(explode(',', $host)[0])) ?: 'localhost';
    return (es_https() ? 'https' : 'http') . '://' . $host . base_path();
}

function registrar(string $texto): void
{
    $dir = CRM_DATOS;
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    $archivo = $dir . '/registro.log';
    if (is_file($archivo) && filesize($archivo) > 1024 * 1024) {
        @rename($archivo, $dir . '/registro.anterior.log');
    }
    $texto = str_replace(["\r", "\n"], ' ', $texto);
    @file_put_contents($archivo, '[' . ahora() . '] ' . $texto . "\n", FILE_APPEND | LOCK_EX);
}

function enmascarar(string $v): string
{
    if ($v === '') return '';
    return '••••••••' . mb_substr($v, -4);
}

function solo_digitos(?string $tel): string
{
    return preg_replace('/\D+/', '', (string)$tel);
}

// Normaliza un teléfono: solo dígitos y, si es venezolano escrito como 0414..., lo pasa a 58414...
function normalizar_telefono(?string $tel): ?string
{
    $d = solo_digitos($tel);
    if ($d === '') return null;
    if (strlen($d) === 11 && $d[0] === '0') $d = '58' . substr($d, 1);
    $d = substr($d, 0, 20);
    return $d;
}

function ir(string $url): void
{
    header('Location: ' . $url);
    exit;
}

function json_salida($datos, int $codigo = 200): void
{
    http_response_code($codigo);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// ---------------------------------------------------------------- base de datos
// Por defecto: SQLite (archivo datos/crm.sqlite). Si existe datos/conexion.php con tipo "mysql", se usa MySQL.

const TABLAS = ['usuarios', 'contactos', 'mensajes', 'citas', 'ajustes'];

function archivo_conexion(): string
{
    return CRM_DATOS . '/conexion.php';
}

// Datos de conexión MySQL guardados, o null si se usa SQLite.
function conexion_mysql(): ?array
{
    $f = archivo_conexion();
    if (!is_file($f)) return null;
    $c = @include $f;
    if (!is_array($c) || ($c['tipo'] ?? '') !== 'mysql') return null;
    return $c + ['servidor' => 'localhost', 'puerto' => 3306, 'base' => 'crm', 'usuario' => 'root', 'clave' => ''];
}

function db_motor(): string
{
    return conexion_mysql() ? 'mysql' : 'sqlite';
}

// Conecta a MySQL. Si $crear_base, crea la base si no existe. Lanza PDOException si falla.
function conectar_mysql(array $c, bool $crear_base = false): PDO
{
    if (!extension_loaded('pdo_mysql')) {
        throw new PDOException('Falta activar la extensión pdo_mysql de PHP (Laragon → PHP → Extensions → pdo_mysql).');
    }
    $base = (string)$c['base'];
    if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $base)) {
        throw new PDOException('El nombre de la base solo puede tener letras, números y guion bajo.');
    }
    $op = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => 5,
    ];
    $dsn = 'mysql:host=' . $c['servidor'] . ';port=' . (int)$c['puerto'] . ';charset=utf8mb4';
    if ($crear_base) {
        $pdo = new PDO($dsn, (string)$c['usuario'], (string)$c['clave'], $op);
        try {
            $pdo->exec("CREATE DATABASE IF NOT EXISTS `$base` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        } catch (PDOException $e) {
            // Sin permiso para crear bases: seguimos por si ya existe.
        }
        $pdo->exec("USE `$base`");
    } else {
        $pdo = new PDO($dsn . ';dbname=' . $base, (string)$c['usuario'], (string)$c['clave'], $op);
    }
    $pdo->exec('SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci');
    return $pdo;
}

function conectar_sqlite(): PDO
{
    $pdo = new PDO('sqlite:' . CRM_DATOS . '/crm.sqlite', null, null, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_TIMEOUT => 10,
    ]);
    $pdo->exec('PRAGMA busy_timeout = 10000');
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec('PRAGMA foreign_keys = ON');
    return $pdo;
}

// Crea las tablas si no existen. Las fechas se guardan como texto "AAAA-MM-DD HH:MM:SS" en ambos motores.
function crear_tablas(PDO $pdo, string $motor): void
{
    if ($motor === 'mysql') {
        $fin = ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
        $pdo->exec("CREATE TABLE IF NOT EXISTS usuarios (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            email VARCHAR(190) NOT NULL UNIQUE,
            clave_hash VARCHAR(255) NOT NULL,
            creado VARCHAR(19) NOT NULL
        )$fin");
        $pdo->exec("CREATE TABLE IF NOT EXISTS contactos (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            nombre VARCHAR(190) NULL,
            telefono VARCHAR(32) NULL UNIQUE,
            correo VARCHAR(255) NULL,
            origen VARCHAR(20) NOT NULL DEFAULT 'Manual',
            etapa VARCHAR(20) NOT NULL DEFAULT 'Nuevo',
            notas MEDIUMTEXT NULL,
            proxima_accion TEXT NULL,
            proxima_fecha VARCHAR(10) NULL,
            ia_activa TINYINT NOT NULL DEFAULT 1,
            necesita_humano TINYINT NOT NULL DEFAULT 0,
            sesion_web VARCHAR(64) NULL UNIQUE,
            ultimo_mensaje VARCHAR(19) NULL,
            creado VARCHAR(19) NOT NULL,
            actualizado VARCHAR(19) NOT NULL,
            INDEX idx_contactos_ultimo (ultimo_mensaje)
        )$fin");
        $pdo->exec("CREATE TABLE IF NOT EXISTS mensajes (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            contacto_id INT NOT NULL,
            de VARCHAR(10) NOT NULL,
            texto MEDIUMTEXT NOT NULL,
            canal VARCHAR(10) NOT NULL,
            wa_id VARCHAR(190) NULL UNIQUE,
            creado VARCHAR(19) NOT NULL,
            INDEX idx_mensajes_contacto (contacto_id, id),
            CONSTRAINT fk_mensajes_contacto FOREIGN KEY (contacto_id) REFERENCES contactos(id) ON DELETE CASCADE
        )$fin");
        $pdo->exec("CREATE TABLE IF NOT EXISTS citas (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            contacto_id INT NOT NULL,
            motivo VARCHAR(190) NOT NULL,
            inicio VARCHAR(19) NOT NULL,
            duracion INT NOT NULL DEFAULT 60,
            estado VARCHAR(20) NOT NULL DEFAULT 'Confirmada',
            notas TEXT NULL,
            origen VARCHAR(10) NOT NULL DEFAULT 'Manual',
            creado VARCHAR(19) NOT NULL,
            actualizado VARCHAR(19) NOT NULL,
            INDEX idx_citas_inicio (inicio),
            INDEX idx_citas_contacto (contacto_id, inicio),
            CONSTRAINT fk_citas_contacto FOREIGN KEY (contacto_id) REFERENCES contactos(id) ON DELETE CASCADE
        )$fin");
        $pdo->exec("CREATE TABLE IF NOT EXISTS ajustes (
            clave VARCHAR(100) NOT NULL PRIMARY KEY,
            valor MEDIUMTEXT NULL
        )$fin");
        return;
    }
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS usuarios (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            email TEXT NOT NULL UNIQUE,
            clave_hash TEXT NOT NULL,
            creado TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS contactos (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            nombre TEXT,
            telefono TEXT UNIQUE,
            correo TEXT,
            origen TEXT NOT NULL DEFAULT 'Manual',
            etapa TEXT NOT NULL DEFAULT 'Nuevo',
            notas TEXT,
            proxima_accion TEXT,
            proxima_fecha TEXT,
            ia_activa INTEGER NOT NULL DEFAULT 1,
            necesita_humano INTEGER NOT NULL DEFAULT 0,
            sesion_web TEXT UNIQUE,
            ultimo_mensaje TEXT,
            creado TEXT NOT NULL,
            actualizado TEXT NOT NULL
        );
        CREATE TABLE IF NOT EXISTS mensajes (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            contacto_id INTEGER NOT NULL REFERENCES contactos(id) ON DELETE CASCADE,
            de TEXT NOT NULL,
            texto TEXT NOT NULL,
            canal TEXT NOT NULL,
            wa_id TEXT UNIQUE,
            creado TEXT NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_mensajes_contacto ON mensajes(contacto_id, id);
        CREATE INDEX IF NOT EXISTS idx_contactos_ultimo ON contactos(ultimo_mensaje);
        CREATE TABLE IF NOT EXISTS citas (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            contacto_id INTEGER NOT NULL REFERENCES contactos(id) ON DELETE CASCADE,
            motivo TEXT NOT NULL,
            inicio TEXT NOT NULL,
            duracion INTEGER NOT NULL DEFAULT 60,
            estado TEXT NOT NULL DEFAULT 'Confirmada',
            notas TEXT,
            origen TEXT NOT NULL DEFAULT 'Manual',
            creado TEXT NOT NULL,
            actualizado TEXT NOT NULL
        );
        CREATE INDEX IF NOT EXISTS idx_citas_inicio ON citas(inicio);
        CREATE INDEX IF NOT EXISTS idx_citas_contacto ON citas(contacto_id, inicio);
        CREATE TABLE IF NOT EXISTS ajustes (
            clave TEXT PRIMARY KEY,
            valor TEXT
        );
    ");
}

// ¿La petición viene de esta misma PC (no del túnel ni de internet)?
function peticion_local(): bool
{
    $ip = (string)($_SERVER['REMOTE_ADDR'] ?? '');
    return in_array($ip, ['127.0.0.1', '::1'], true)
        && empty($_SERVER['HTTP_CF_CONNECTING_IP'])
        && empty($_SERVER['HTTP_X_FORWARDED_FOR']);
}

// Pantalla cuando MySQL no responde: explica qué hacer y deja volver a SQLite (solo desde esta PC).
function fallo_mysql(array $c, string $error): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && isset($_POST['crm_volver_sqlite']) && peticion_local()) {
        @unlink(archivo_conexion());
        registrar('Base de datos: volví a SQLite desde la pantalla de error de MySQL.');
        header('Location: ' . ($_SERVER['REQUEST_URI'] ?? 'index.php'));
        exit;
    }
    registrar('Base de datos: no pude conectar a MySQL: ' . $error);
    http_response_code(503);
    header('Content-Type: text/html; charset=utf-8');
    $donde = h($c['usuario'] . '@' . $c['servidor'] . ':' . $c['puerto'] . ', base «' . $c['base'] . '»');
    echo '<!doctype html><html lang="es"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>No pude conectar a MySQL</title>'
        . '<div style="font-family:system-ui,sans-serif;max-width:600px;margin:60px auto;padding:24px;border:1px solid #f1c0c0;border-radius:12px;background:#fff6f6;line-height:1.5">'
        . '<h2 style="margin-top:0">⚠️ No pude conectar a la base de datos MySQL</h2>'
        . '<p>Tu CRM está configurado para usar MySQL (' . $donde . '), pero no responde.</p>'
        . '<p><b>Lo más común:</b> MySQL está apagado. Abre Laragon, toca <b>Start All</b> y recarga esta página.</p>'
        . '<p style="font-size:13px;color:#7f1d1d">Error exacto: ' . h($error) . '</p>';
    if (peticion_local()) {
        echo '<form method="post" onsubmit="return confirm(&quot;¿Volver a SQLite? Lo que hiciste en MySQL se queda en MySQL.&quot;)">'
            . '<input type="hidden" name="crm_volver_sqlite" value="1">'
            . '<button style="font:inherit;padding:10px 16px;border-radius:10px;border:1px solid #ccc;background:#fff;cursor:pointer">Volver a SQLite</button></form>'
            . '<p style="font-size:13px;color:#555">Al volver a SQLite ves los datos que tenías antes de pasar a MySQL. Lo que se hizo en MySQL se queda allá.</p>';
    } else {
        echo '<p style="font-size:13px;color:#555">Para volver a SQLite, abre el CRM desde la PC donde está instalado (http://localhost/…) o borra el archivo <code>datos/conexion.php</code>.</p>';
    }
    echo '</div></html>';
    exit;
}

function db(): PDO
{
    static $pdo = null;
    if ($pdo) return $pdo;
    $dir = CRM_DATOS;
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    if (!is_dir($dir) || !is_writable($dir)) {
        fallo_fatal('No puedo escribir en la carpeta de datos', 'Revisa que la carpeta "' . $dir . '" exista y que se pueda escribir en ella.');
    }
    $c = conexion_mysql();
    if ($c) {
        try {
            $pdo = conectar_mysql($c);
            crear_tablas($pdo, 'mysql');
        } catch (PDOException $e) {
            $pdo = null;
            fallo_mysql($c, $e->getMessage());
        }
        return $pdo;
    }
    if (!extension_loaded('pdo_sqlite')) {
        fallo_fatal('Falta activar pdo_sqlite en PHP', 'En Laragon: clic derecho en la ventana de Laragon → PHP → Extensions → marca pdo_sqlite. Luego reinicia (Stop / Start All) y recarga esta página.');
    }
    try {
        $pdo = conectar_sqlite();
        crear_tablas($pdo, 'sqlite');
    } catch (PDOException $e) {
        fallo_fatal('No pude abrir la base de datos', $e->getMessage());
    }
    return $pdo;
}

// ¿El error es por un dato repetido (UNIQUE)? Igual en SQLite y MySQL: SQLSTATE 23000.
function es_duplicado(PDOException $e): bool
{
    return (string)$e->getCode() === '23000';
}

function contar_filas(PDO $pdo): array
{
    $n = [];
    foreach (TABLAS as $t) $n[$t] = (int)$pdo->query("SELECT COUNT(*) FROM $t")->fetchColumn();
    return $n;
}

// Copia todos los datos de una base a otra (mismos ids). Si algo falla no deja nada a medias.
function copiar_datos(PDO $origen, PDO $destino): array
{
    $cuenta = [];
    $es_mysql = $destino->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
    if ($es_mysql) $destino->exec('SET FOREIGN_KEY_CHECKS = 0');
    $destino->beginTransaction();
    try {
        foreach (TABLAS as $t) {
            $cuenta[$t] = 0;
            $st = $origen->query("SELECT * FROM $t ORDER BY 1");
            $ins = null;
            while ($f = $st->fetch(PDO::FETCH_ASSOC)) {
                if (!$ins) {
                    $cols = array_keys($f);
                    $ins = $destino->prepare("INSERT INTO $t (" . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')');
                }
                $ins->execute(array_values($f));
                $cuenta[$t]++;
            }
        }
        $destino->commit();
    } catch (Throwable $e) {
        if ($destino->inTransaction()) $destino->rollBack();
        if ($es_mysql) $destino->exec('SET FOREIGN_KEY_CHECKS = 1');
        throw $e;
    }
    if ($es_mysql) $destino->exec('SET FOREIGN_KEY_CHECKS = 1');
    return $cuenta;
}

// Guarda datos/conexion.php de forma segura (primero un temporal, luego se renombra).
function escribir_conexion(array $c): bool
{
    $datos = ['tipo' => 'mysql', 'servidor' => (string)$c['servidor'], 'puerto' => (int)$c['puerto'],
        'base' => (string)$c['base'], 'usuario' => (string)$c['usuario'], 'clave' => (string)$c['clave']];
    $php = "<?php\n// Conexión a MySQL del CRM. Si borras este archivo, el CRM vuelve a usar SQLite (datos/crm.sqlite).\nreturn "
        . var_export($datos, true) . ";\n";
    $destino = archivo_conexion();
    $tmp = $destino . '.tmp';
    if (@file_put_contents($tmp, $php, LOCK_EX) === false) return false;
    if (!@rename($tmp, $destino)) {
        @unlink($destino);
        if (!@rename($tmp, $destino)) return false;
    }
    if (function_exists('opcache_invalidate')) @opcache_invalidate($destino, true);
    return true;
}

function q(string $sql, array $params = []): PDOStatement
{
    $st = db()->prepare($sql);
    $st->execute($params);
    return $st;
}

function ajustes_todos(bool $recargar = false): array
{
    static $cache = null;
    if ($cache === null || $recargar) {
        $cache = [];
        foreach (q('SELECT clave, valor FROM ajustes')->fetchAll() as $f) {
            $cache[$f['clave']] = (string)$f['valor'];
        }
    }
    return $cache;
}

function ajuste(string $clave, string $def = ''): string
{
    $a = ajustes_todos();
    return array_key_exists($clave, $a) ? $a[$clave] : $def;
}

// Guardar un ajuste (sirve igual en SQLite y MySQL).
function guardar_ajuste(string $clave, string $valor): void
{
    $existe = q('SELECT COUNT(*) FROM ajustes WHERE clave = ?', [$clave])->fetchColumn();
    if ((int)$existe > 0) {
        q('UPDATE ajustes SET valor = ? WHERE clave = ?', [$valor, $clave]);
    } else {
        try {
            q('INSERT INTO ajustes (clave, valor) VALUES (?, ?)', [$clave, $valor]);
        } catch (PDOException $e) {
            if (!es_duplicado($e)) throw $e;
            q('UPDATE ajustes SET valor = ? WHERE clave = ?', [$valor, $clave]);
        }
    }
    ajustes_todos(true);
}

function nombre_agente(): string
{
    return ajuste('agente_nombre', 'Sofía') ?: 'Sofía';
}

function ia_general_activa(): bool
{
    return ajuste('ia_activa', '1') === '1';
}

function modelo_gemini(): string
{
    return ajuste('gemini_modelo', MODELOS_GEMINI[0]) ?: MODELOS_GEMINI[0];
}

function version_graph(): string
{
    $v = ajuste('wa_version', 'v23.0');
    return preg_match('/^v\d+\.\d+$/', $v) ? $v : 'v23.0';
}

function token_verificacion(): string
{
    $t = ajuste('wa_verify');
    if ($t === '') {
        $t = 'crm-' . bin2hex(random_bytes(8));
        guardar_ajuste('wa_verify', $t);
    }
    return $t;
}

// ---------------------------------------------------------------- contactos y mensajes

function contacto(int $id): ?array
{
    $c = q('SELECT * FROM contactos WHERE id = ?', [$id])->fetch();
    return $c ?: null;
}

function crear_contacto(array $d): int
{
    $t = ahora();
    q('INSERT INTO contactos (nombre, telefono, correo, origen, etapa, notas, proxima_accion, proxima_fecha, sesion_web, creado, actualizado)
       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)', [
        $d['nombre'] ?? null,
        $d['telefono'] ?? null,
        $d['correo'] ?? null,
        $d['origen'] ?? 'Manual',
        $d['etapa'] ?? 'Nuevo',
        $d['notas'] ?? null,
        $d['proxima_accion'] ?? null,
        $d['proxima_fecha'] ?? null,
        $d['sesion_web'] ?? null,
        $t, $t,
    ]);
    return (int)db()->lastInsertId();
}

// Canal por el que se le responde a un contacto.
function canal_contacto(array $c): string
{
    if (!empty($c['sesion_web'])) return 'web';
    if (!empty($c['telefono'])) return 'whatsapp';
    return 'web';
}

// Guarda un mensaje. Devuelve su id, o 0 si ya existía (mismo wa_id: Meta reintenta).
function guardar_mensaje(int $contacto_id, string $de, string $texto, string $canal, ?string $wa_id = null): int
{
    $t = ahora();
    try {
        q('INSERT INTO mensajes (contacto_id, de, texto, canal, wa_id, creado) VALUES (?, ?, ?, ?, ?, ?)',
            [$contacto_id, $de, $texto, $canal, $wa_id ?: null, $t]);
    } catch (PDOException $e) {
        if (es_duplicado($e)) return 0;
        throw $e;
    }
    $id = (int)db()->lastInsertId();
    q('UPDATE contactos SET ultimo_mensaje = ?, actualizado = ? WHERE id = ?', [$t, $t, $contacto_id]);
    return $id;
}

function marcar_humano(int $contacto_id): void
{
    q('UPDATE contactos SET necesita_humano = 1, actualizado = ? WHERE id = ?', [ahora(), $contacto_id]);
}

function ia_responde_a(array $c): bool
{
    return ia_general_activa() && (int)$c['ia_activa'] === 1;
}

function nombre_desconocido(?string $n): bool
{
    $n = trim((string)$n);
    return $n === '' || $n === 'Visitante web';
}

// ---------------------------------------------------------------- HTTP (curl)

function http_json(string $url, array $cabeceras, ?array $cuerpo, int $timeout = 30): array
{
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'status' => 0, 'json' => null, 'raw' => '', 'error' => 'Falta activar la extensión curl de PHP (Laragon → PHP → Extensions → curl).'];
    }
    $intentar = function (bool $ca_windows) use ($url, $cabeceras, $cuerpo, $timeout) {
        $ch = curl_init($url);
        $op = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $cabeceras),
        ];
        if ($cuerpo !== null) {
            $op[CURLOPT_POST] = true;
            $op[CURLOPT_POSTFIELDS] = json_encode($cuerpo, JSON_UNESCAPED_UNICODE);
        }
        if ($ca_windows && defined('CURLSSLOPT_NATIVE_CA')) {
            $op[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
        }
        curl_setopt_array($ch, $op);
        $raw = curl_exec($ch);
        $errno = curl_errno($ch);
        $err = curl_error($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return [$raw, $errno, $err, $status];
    };
    [$raw, $errno, $err, $status] = $intentar(false);
    if (in_array($errno, [60, 77], true) && defined('CURLSSLOPT_NATIVE_CA')) {
        // Windows sin certificados configurados en PHP: usamos los del sistema.
        [$raw, $errno, $err, $status] = $intentar(true);
    }
    if ($errno) {
        return ['ok' => false, 'status' => 0, 'json' => null, 'raw' => '', 'error' => 'Sin conexión (' . $errno . '): ' . $err];
    }
    $json = json_decode((string)$raw, true);
    return ['ok' => true, 'status' => $status, 'json' => is_array($json) ? $json : null, 'raw' => (string)$raw, 'error' => ''];
}

// ---------------------------------------------------------------- Gemini

// Llama a Gemini. Devuelve ['ok'=>bool, 'texto'=>string, 'error'=>string].
function gemini_generar(string $instrucciones, array $contents, bool $estructurado = true): array
{
    $llave = trim(ajuste('gemini_llave'));
    if ($llave === '') {
        return ['ok' => false, 'texto' => '', 'error' => 'Falta la llave de Gemini (ve a Ajustes).'];
    }
    if ($llave === 'prueba') {
        $ultimo = '';
        foreach ($contents as $c) if ($c['role'] === 'user') $ultimo = $c['parts'][0]['text'];
        $humano = (bool)preg_match('/persona|humano|asesor/i', $ultimo);
        $cita = '';
        if (!$humano && agenda_config()['ia'] && preg_match('/cita|agend|reserv/i', $ultimo)) {
            foreach (agenda_huecos() as $f => $hs) { $cita = $f . ' ' . $hs[0]; break; }
        }
        $resp = $estructurado
            ? json_encode([
                'respuesta' => $cita !== ''
                    ? '¡Listo! Te agendé para el ' . fecha_larga(strtotime($cita)) . ' a las ' . hora_bonita(strtotime($cita)) . ' (respuesta simulada).'
                    : '¡Hola! Soy ' . nombre_agente() . ' (respuesta simulada). Me escribiste: «' . mb_substr($ultimo, 0, 80) . '»',
                'pasar_a_humano' => $humano,
                'interes' => $humano ? '' : 'Prueba del agente',
                'agendar_cita' => $cita,
                'motivo_cita' => $cita !== '' ? 'Prueba del agente' : '',
            ], JSON_UNESCAPED_UNICODE)
            : 'OK';
        return ['ok' => true, 'texto' => $resp, 'error' => ''];
    }
    $modelo = modelo_gemini();
    $cuerpo = [
        'contents' => $contents,
    ];
    if ($instrucciones !== '') {
        $cuerpo['systemInstruction'] = ['parts' => [['text' => $instrucciones]]];
    }
    if ($estructurado) {
        $cuerpo['generationConfig'] = [
            'responseMimeType' => 'application/json',
            'responseSchema' => [
                'type' => 'OBJECT',
                'properties' => [
                    'respuesta' => ['type' => 'STRING'],
                    'nombre' => ['type' => 'STRING'],
                    'correo' => ['type' => 'STRING'],
                    'telefono' => ['type' => 'STRING'],
                    'interes' => ['type' => 'STRING'],
                    'pasar_a_humano' => ['type' => 'BOOLEAN'],
                    'agendar_cita' => ['type' => 'STRING'],
                    'motivo_cita' => ['type' => 'STRING'],
                    'cancelar_cita' => ['type' => 'BOOLEAN'],
                ],
                'required' => ['respuesta', 'pasar_a_humano'],
            ],
        ];
    }
    $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($modelo) . ':generateContent';
    $r = http_json($url, ['x-goog-api-key: ' . $llave], $cuerpo, 30);
    if (!$r['ok']) return ['ok' => false, 'texto' => '', 'error' => $r['error']];
    $j = $r['json'];
    if ($r['status'] < 200 || $r['status'] >= 300) {
        $msg = $j['error']['message'] ?? mb_substr($r['raw'], 0, 300);
        $est = $j['error']['status'] ?? '';
        return ['ok' => false, 'texto' => '', 'error' => 'Google respondió (HTTP ' . $r['status'] . ($est ? ' ' . $est : '') . '): ' . $msg];
    }
    $texto = '';
    foreach (($j['candidates'][0]['content']['parts'] ?? []) as $p) {
        if (!empty($p['thought'])) continue;
        $texto .= (string)($p['text'] ?? '');
    }
    if (trim($texto) === '') {
        $motivo = $j['promptFeedback']['blockReason'] ?? ($j['candidates'][0]['finishReason'] ?? 'respuesta vacía');
        return ['ok' => false, 'texto' => '', 'error' => 'Gemini no devolvió texto (' . $motivo . ').'];
    }
    return ['ok' => true, 'texto' => $texto, 'error' => ''];
}

function gemini_probar(): array
{
    return gemini_generar('', [['role' => 'user', 'parts' => [['text' => 'Responde solo: OK']]]], false);
}

// Genera la respuesta de la IA para un contacto y aplica los efectos (datos, etapa, pasar a humano).
// Devuelve el texto que se le envía al cliente.
function ia_responder(int $contacto_id): string
{
    $c = contacto($contacto_id);
    if (!$c) return RESPUESTA_FALLA;
    $canal = canal_contacto($c);
    $agente = nombre_agente();
    $sabe = trim(ajuste('agente_sabe', PLANTILLA_SABE));

    $agenda = agenda_config();
    $agenda_ia = $agenda['ia'];

    $datos = [];
    $datos[] = 'Nombre: ' . (nombre_desconocido($c['nombre']) ? '(aún no lo sabes)' : $c['nombre']);
    if (!empty($c['correo'])) $datos[] = 'Correo: ' . $c['correo'];
    if (!empty($c['telefono'])) $datos[] = 'Teléfono: ' . $c['telefono'];

    $instr = "Eres {$agente}, atiendes a los clientes de este negocio por " . ($canal === 'whatsapp' ? 'WhatsApp' : 'la web') . ".\n"
        . "Reglas:\n"
        . "- Respuestas cortas, estilo WhatsApp (máximo 3 o 4 líneas), en español, con tono cálido y cercano.\n"
        . "- Usa SOLO la información del negocio que aparece abajo. No inventes precios, datos, disponibilidad ni promesas.\n"
        . "- Si no sabes algo, dilo con honestidad y ofrece pasar con una persona del equipo.\n"
        . "- Si todavía no sabes el nombre del cliente, pídeselo de forma natural (sin presionar).\n"
        . "- Si el cliente te da su nombre, correo o teléfono, ponlos en los campos 'nombre', 'correo' y 'telefono'. En 'interes' resume en pocas palabras qué le interesa.\n"
        . ($agenda_ia
            ? "- 'pasar_a_humano' = true si pide hablar con una persona, quiere comprar o pagar, o está molesto. Agendar, cambiar o cancelar una cita NO es motivo para pasar a humano: eso lo haces tú. Si pasas a humano, dile en la respuesta que en breve lo atiende una persona del equipo.\n"
            : "- 'pasar_a_humano' = true si pide hablar con una persona, quiere comprar, pagar o agendar, o está molesto. En ese caso dile en la respuesta que en breve lo atiende una persona del equipo.\n")
        . "- Nunca menciones que eres un modelo de Google ni hables de cómo funcionas por dentro.\n\n"
        . "Datos que ya tienes del cliente:\n" . implode("\n", $datos) . "\n\n";

    $huecos = [];
    $mis_citas = [];
    if ($agenda_ia) {
        $huecos = agenda_huecos();
        $mis_citas = citas_futuras_de($contacto_id);
        $lista_mis = $mis_citas
            ? implode("\n", array_map(fn($x) => '- ' . fecha_larga(strtotime($x['inicio'])) . ' a las ' . hora_bonita(strtotime($x['inicio'])) . ' · ' . $x['motivo'] . ' (' . $x['estado'] . ')', $mis_citas))
            : '(ninguna)';
        $instr .= "=== AGENDA DE CITAS (esto manda sobre cualquier otra indicación sobre citas) ===\n"
            . 'Ahora es ' . fecha_larga(time()) . ' de ' . date('Y') . ', ' . hora_bonita(time()) . ".\n"
            . "Tú agendas las citas directamente. Cada cita dura {$agenda['duracion']} minutos.\n"
            . "Horarios libres (fecha AAAA-MM-DD: horas en formato 24 h):\n" . huecos_para_agente($huecos) . "\n"
            . "Citas que este cliente ya tiene:\n" . $lista_mis . "\n"
            . "Cómo agendar:\n"
            . "- Si el cliente quiere una cita, ofrécele 2 o 3 horarios de la lista en lenguaje natural (ej: «el martes 2 a las 10:00 am») y pregúntale cuál prefiere.\n"
            . "- Antes de agendar necesitas su nombre" . ($canal === 'web' && empty($c['telefono']) ? " y un teléfono de contacto" : '') . ".\n"
            . "- Solo cuando el cliente elija un horario concreto que esté en la lista, pon en 'agendar_cita' la fecha y hora EXACTAS en formato «AAAA-MM-DD HH:MM» y en 'motivo_cita' el motivo en pocas palabras. "
            . ($agenda['ia_estado'] === 'Confirmada'
                ? "En la respuesta confírmale el día y la hora.\n"
                : "En la respuesta dile que su cita quedó apartada para ese día y hora, y que el equipo se la confirmará.\n")
            . "- Nunca agendes un horario que no esté en la lista. Si pide uno que no está, dile que está ocupado o fuera de horario y ofrécele los más cercanos.\n"
            . "- Si quiere cancelar su cita, pon 'cancelar_cita' = true. Si quiere cambiarla, pon 'cancelar_cita' = true y en 'agendar_cita' el nuevo horario.\n"
            . "- Si no se está hablando de agendar, deja 'agendar_cita' vacío y 'cancelar_cita' = false.\n\n";
    }
    $instr .= "=== LO QUE SABES DEL NEGOCIO ===\n" . $sabe;

    $hist = q('SELECT de, texto FROM (SELECT id, de, texto FROM mensajes WHERE contacto_id = ? ORDER BY id DESC LIMIT 20) AS ultimos ORDER BY id ASC', [$contacto_id])->fetchAll();
    $contents = [];
    foreach ($hist as $m) {
        $rol = $m['de'] === 'cliente' ? 'user' : 'model';
        if (!$contents && $rol !== 'user') continue; // el primero debe ser del cliente
        $n = count($contents);
        if ($n && $contents[$n - 1]['role'] === $rol) {
            $contents[$n - 1]['parts'][0]['text'] .= "\n" . $m['texto'];
        } else {
            $contents[] = ['role' => $rol, 'parts' => [['text' => (string)$m['texto']]]];
        }
    }
    if (!$contents) return RESPUESTA_FALLA;

    $r = gemini_generar($instr, $contents, true);
    if (!$r['ok']) {
        registrar('Gemini falló (contacto #' . $contacto_id . '): ' . $r['error']);
        marcar_humano($contacto_id);
        return RESPUESTA_FALLA;
    }

    $d = json_decode(trim($r['texto']), true);
    if (!is_array($d) || !isset($d['respuesta'])) {
        $d = ['respuesta' => trim($r['texto']), 'pasar_a_humano' => false];
    }
    $respuesta = trim((string)$d['respuesta']);
    if ($respuesta === '') $respuesta = '¿Me lo repites, por favor? 🙏';
    $humano = !empty($d['pasar_a_humano']);

    // Efectos sobre el contacto
    $c = contacto($contacto_id);
    $cambios = [];
    $nombre = trim((string)($d['nombre'] ?? ''));
    if ($nombre !== '' && nombre_desconocido($c['nombre'])) $cambios['nombre'] = mb_substr($nombre, 0, 100);
    $correo = trim((string)($d['correo'] ?? ''));
    if ($correo !== '' && empty($c['correo']) && strlen($correo) <= 190 && filter_var($correo, FILTER_VALIDATE_EMAIL)) $cambios['correo'] = $correo;
    $interes = trim((string)($d['interes'] ?? ''));
    if ($interes !== '' && trim((string)$c['notas']) === '') $cambios['notas'] = 'Le interesa: ' . mb_substr($interes, 0, 300);
    $tel = normalizar_telefono((string)($d['telefono'] ?? ''));
    if ($tel && strlen($tel) >= 8 && empty($c['telefono'])
        && !q('SELECT id FROM contactos WHERE telefono = ? AND id <> ?', [$tel, $contacto_id])->fetchColumn()) {
        $cambios['telefono'] = $tel;
    }
    $etapa = $c['etapa'];
    if ($etapa === 'Nuevo') $etapa = 'Conversando';

    // Citas: el agente propone, aquí se valida contra los horarios libres reales.
    if ($agenda_ia) {
        $cancelar = !empty($d['cancelar_cita']);
        $pide = trim(str_replace('T', ' ', (string)($d['agendar_cita'] ?? '')));
        $mis_ids = array_map(fn($x) => (int)$x['id'], $mis_citas);
        if ($pide !== '') {
            $libres = agenda_huecos($cancelar ? $mis_ids : []);
            $ok = preg_match('/^(\d{4}-\d{2}-\d{2}) (\d{1,2}):(\d{2})/', $pide, $mm);
            $fecha = $ok ? $mm[1] : '';
            $hhmm = $ok ? sprintf('%02d:%s', (int)$mm[2], $mm[3]) : '';
            if ($ok && in_array($hhmm, $libres[$fecha] ?? [], true)) {
                if ($cancelar) foreach ($mis_ids as $cid_cancelar) cambiar_estado_cita($cid_cancelar, 'Cancelada');
                $nueva = crear_cita($contacto_id, "$fecha $hhmm:00", $agenda['duracion'], (string)($d['motivo_cita'] ?? ''), $agenda['ia_estado'], 'IA');
                registrar('Agenda: ' . $agente . ' agendó la cita #' . $nueva . ' (contacto #' . $contacto_id . ') para ' . "$fecha $hhmm" . ($cancelar ? ', reemplazando la anterior.' : '.'));
                if (in_array($etapa, ['Nuevo', 'Conversando'], true)) $etapa = 'Interesado';
            } else {
                // El horario no está libre: no agendamos y corregimos la respuesta.
                $opciones = proximos_huecos_texto(agenda_huecos($cancelar ? $mis_ids : []), 3);
                registrar('Agenda: el agente intentó agendar un horario no disponible («' . $pide . '», contacto #' . $contacto_id . ').');
                $respuesta = $opciones
                    ? "Uy, ese horario ya no está disponible 😕 Te puedo ofrecer:\n• " . implode("\n• ", $opciones) . "\n¿Cuál te queda mejor?"
                    : 'Uy, no tengo horarios libres en los próximos días 😕 Le pido a una persona del equipo que te ayude a buscar uno.';
                if (!$opciones) $humano = true;
            }
        } elseif ($cancelar && $mis_ids) {
            foreach ($mis_ids as $cid_cancelar) cambiar_estado_cita($cid_cancelar, 'Cancelada');
            registrar('Agenda: el cliente #' . $contacto_id . ' canceló su cita por chat.');
        }
    }

    if ($humano) {
        $cambios['ia_activa'] = 0;
        $cambios['necesita_humano'] = 1;
        if (in_array($etapa, ['Nuevo', 'Conversando'], true)) $etapa = 'Interesado';
        if (stripos($respuesta, 'persona') === false) {
            $respuesta .= "\n\nEn breve te atiende una persona del equipo 🙌";
        }
    }
    if ($etapa !== $c['etapa']) $cambios['etapa'] = $etapa;
    if ($cambios) {
        $cambios['actualizado'] = ahora();
        $sets = implode(', ', array_map(fn($k) => "$k = ?", array_keys($cambios)));
        q("UPDATE contactos SET $sets WHERE id = ?", array_merge(array_values($cambios), [$contacto_id]));
    }
    return $respuesta;
}

// ---------------------------------------------------------------- WhatsApp (Meta)

function wa_numero(string $telefono): string
{
    $d = solo_digitos($telefono);
    // México: Meta entrega 521XXXXXXXXXX pero hay que enviar a 52XXXXXXXXXX.
    if (strlen($d) === 13 && str_starts_with($d, '521')) $d = '52' . substr($d, 3);
    return $d;
}

// Devuelve ['ok'=>bool, 'wa_id'=>?string, 'error'=>string, 'respuesta'=>string]
function wa_llamar(string $telefono, array $mensaje): array
{
    $token = trim(ajuste('wa_token'));
    $pid = solo_digitos(ajuste('wa_phone_id'));
    if ($token === '' || $pid === '') {
        $e = 'Falta configurar WhatsApp (token de acceso y Phone number ID) en Ajustes.';
        registrar('WhatsApp: ' . $e);
        return ['ok' => false, 'wa_id' => null, 'error' => $e, 'respuesta' => ''];
    }
    $to = wa_numero($telefono);
    if ($to === '') return ['ok' => false, 'wa_id' => null, 'error' => 'El número está vacío.', 'respuesta' => ''];
    $cuerpo = array_merge(['messaging_product' => 'whatsapp', 'to' => $to], $mensaje);
    $url = 'https://graph.facebook.com/' . version_graph() . '/' . $pid . '/messages';
    $r = http_json($url, ['Authorization: Bearer ' . $token], $cuerpo, 20);
    if (!$r['ok']) {
        registrar('WhatsApp: no pude conectar con Meta: ' . $r['error']);
        return ['ok' => false, 'wa_id' => null, 'error' => $r['error'], 'respuesta' => ''];
    }
    $j = $r['json'] ?? [];
    if ($r['status'] >= 200 && $r['status'] < 300 && !empty($j['messages'][0]['id'])) {
        return ['ok' => true, 'wa_id' => (string)$j['messages'][0]['id'], 'error' => '', 'respuesta' => $r['raw']];
    }
    $cod = (int)($j['error']['code'] ?? 0);
    $msg = (string)($j['error']['message'] ?? mb_substr($r['raw'], 0, 300));
    $det = (string)($j['error']['error_data']['details'] ?? '');
    $error = 'Meta respondió (HTTP ' . $r['status'] . ', código ' . $cod . '): ' . $msg . ($det ? ' — ' . $det : '');
    if ($cod === 190) $error .= ' 👉 Tu token de Meta venció o está mal copiado (el temporal dura 24 h). Genera otro en API Setup y pégalo en Ajustes.';
    if ($cod === 131030) $error .= ' 👉 Agrega este número como destinatario en tu app de Meta (API Setup → To).';
    if ($cod === 131047) $error .= ' 👉 Pasaron más de 24 h desde el último mensaje del cliente: WhatsApp solo deja escribirle con una plantilla aprobada.';
    registrar('WhatsApp: error al enviar a ' . $to . ': ' . $error);
    return ['ok' => false, 'wa_id' => null, 'error' => $error, 'respuesta' => $r['raw']];
}

// Comprueba token + Phone number ID y, si hay WhatsApp Business Account ID, suscribe la app a esa cuenta
// (sin esa suscripción, con números reales los mensajes no llegan al webhook).
// Devuelve una lista de [ok(bool), texto].
function wa_verificar(): array
{
    $token = trim(ajuste('wa_token'));
    $pid = solo_digitos(ajuste('wa_phone_id'));
    $waba = solo_digitos(ajuste('wa_waba_id'));
    $base = 'https://graph.facebook.com/' . version_graph() . '/';
    $aut = ['Authorization: Bearer ' . $token];
    $res = [];
    if ($token === '' || $pid === '') return [[false, 'Primero guarda el token de acceso y el Phone number ID.']];

    $r = http_json($base . $pid . '?fields=display_phone_number,verified_name', $aut, null, 20);
    $j = $r['json'] ?? [];
    if ($r['ok'] && $r['status'] === 200 && !empty($j['display_phone_number'])) {
        $res[] = [true, 'Token y Phone number ID correctos. Número: ' . $j['display_phone_number'] . ' (' . ($j['verified_name'] ?? '') . ').'];
    } else {
        $cod = (int)($j['error']['code'] ?? 0);
        $msg = $r['ok'] ? (string)($j['error']['message'] ?? $r['raw']) : $r['error'];
        $pista = $cod === 190 ? ' 👉 El token venció o está mal copiado.' : ($cod === 100 ? ' 👉 Revisa el Phone number ID: es el número largo de "Phone number ID", no tu teléfono.' : '');
        $res[] = [false, 'Meta no aceptó tus datos: ' . $msg . $pista];
        return $res;
    }

    if ($waba === '') {
        $res[] = [false, 'Falta el WhatsApp Business Account ID: pégalo y guarda para conectar tu app a tu cuenta.'];
        return $res;
    }
    // POST sin cuerpo a /{waba}/subscribed_apps
    $ch = curl_init($base . $waba . '/subscribed_apps');
    $op = [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => '', CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => $aut];
    if (defined('CURLSSLOPT_NATIVE_CA')) $op[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
    curl_setopt_array($ch, $op);
    $raw = (string)curl_exec($ch);
    $err = curl_error($ch);
    curl_close($ch);
    $j = json_decode($raw, true) ?: [];
    if (!empty($j['success'])) {
        $res[] = [true, 'Tu app quedó conectada a tu cuenta de WhatsApp Business. Los mensajes van a llegar a tu webhook.'];
    } else {
        $msg = $err ?: (string)($j['error']['message'] ?? $raw);
        $res[] = [false, 'No pude conectar tu app con la cuenta de WhatsApp Business: ' . $msg . ' 👉 Revisa el WhatsApp Business Account ID (está en API Setup, debajo del Phone number ID).'];
    }
    registrar('WhatsApp: verificación → ' . implode(' | ', array_map(fn($x) => ($x[0] ? 'OK ' : 'ERROR ') . $x[1], $res)));
    return $res;
}

function wa_enviar(string $telefono, string $texto): array
{
    return wa_llamar($telefono, ['type' => 'text', 'text' => ['preview_url' => false, 'body' => $texto]]);
}

function wa_plantilla_hola(string $telefono): array
{
    return wa_llamar($telefono, ['type' => 'template', 'template' => ['name' => 'hello_world', 'language' => ['code' => 'en_US']]]);
}

// ---------------------------------------------------------------- chat web (widget y prueba)

function sesion_valida(string $s): bool
{
    return (bool)preg_match('/^[A-Za-z0-9]{8,64}$/', $s);
}

function mensaje_publico(array $m): array
{
    return ['id' => (int)$m['id'], 'de' => $m['de'], 'texto' => $m['texto'], 'hora' => substr((string)$m['creado'], 11, 5)];
}

function mensajes_web(int $contacto_id, int $desde): array
{
    $f = q('SELECT id, de, texto, creado FROM mensajes WHERE contacto_id = ? AND id > ? ORDER BY id ASC LIMIT 200', [$contacto_id, $desde])->fetchAll();
    return array_map('mensaje_publico', $f);
}

// Procesa un mensaje que llega por la web. Devuelve ['codigo'=>int, 'datos'=>array]
function chat_web_procesar(string $sesion, string $texto, bool $prueba = false): array
{
    $texto = trim(str_replace("\0", '', $texto));
    if (!sesion_valida($sesion)) return ['codigo' => 400, 'datos' => ['error' => 'Sesión no válida.']];
    if ($texto === '') return ['codigo' => 400, 'datos' => ['error' => 'Escribe un mensaje.']];
    $texto = mb_substr($texto, 0, 1000);

    $c = q('SELECT * FROM contactos WHERE sesion_web = ?', [$sesion])->fetch();
    if (!$c) {
        $id = crear_contacto(['nombre' => 'Visitante web', 'origen' => 'Web', 'sesion_web' => $sesion, 'notas' => $prueba ? 'Prueba' : null]);
        $c = contacto($id);
    }
    $cid = (int)$c['id'];
    $hace_un_minuto = date('Y-m-d H:i:s', time() - 60);
    $recientes = (int)q("SELECT COUNT(*) FROM mensajes WHERE contacto_id = ? AND de = 'cliente' AND creado >= ?", [$cid, $hace_un_minuto])->fetchColumn();
    if ($recientes >= 12) {
        return ['codigo' => 429, 'datos' => ['error' => 'Vas muy rápido 😅 Espera un minuto y vuelve a escribir.']];
    }
    $mid = guardar_mensaje($cid, 'cliente', $texto, 'web');
    $humano = false;
    if (ia_responde_a($c)) {
        $resp = ia_responder($cid);
        guardar_mensaje($cid, 'ia', $resp, 'web');
        $c2 = contacto($cid);
        $humano = (int)$c2['ia_activa'] === 0 || (int)$c2['necesita_humano'] === 1;
    } else {
        marcar_humano($cid);
        $humano = true;
    }
    $mensajes = mensajes_web($cid, $mid - 1);
    $ultimo = $mensajes ? end($mensajes)['id'] : $mid;
    return ['codigo' => 200, 'datos' => ['mensajes' => $mensajes, 'ultimo_id' => $ultimo, 'humano' => $humano]];
}

// ---------------------------------------------------------------- citas y agenda

// Horario de atención y reglas de la agenda (se cambian en Citas → Horario).
function agenda_config(): array
{
    $hora = function (string $k, string $def): string {
        $v = ajuste($k, $def);
        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v) ? $v : $def;
    };
    $dias = array_values(array_unique(array_filter(array_map('intval', explode(',', ajuste('agenda_dias', '1,2,3,4,5'))),
        fn($d) => $d >= 1 && $d <= 7)));
    $desde = $hora('agenda_desde', '09:00');
    $hasta = $hora('agenda_hasta', '17:00');
    if (minutos($hasta) <= minutos($desde)) $hasta = '17:00';
    $d_desde = $hora('agenda_descanso_desde', '');
    $d_hasta = $hora('agenda_descanso_hasta', '');
    if ($d_desde === '' || $d_hasta === '' || minutos($d_hasta) <= minutos($d_desde)) $d_desde = $d_hasta = '';
    $estado_ia = ajuste('agenda_ia_estado', 'Confirmada');
    return [
        'dias' => $dias,
        'desde' => $desde,
        'hasta' => $hasta,
        'descanso_desde' => $d_desde,
        'descanso_hasta' => $d_hasta,
        'duracion' => max(10, min(480, (int)ajuste('agenda_duracion', '60'))),
        'adelante' => max(1, min(60, (int)ajuste('agenda_adelante', '14'))),
        'anticipacion' => max(0, min(72, (int)ajuste('agenda_anticipacion', '2'))),
        'ia' => ajuste('agenda_ia', '0') === '1',
        'ia_estado' => in_array($estado_ia, ['Pendiente', 'Confirmada'], true) ? $estado_ia : 'Confirmada',
    ];
}

function minutos(string $hhmm): int
{
    [$h, $m] = array_map('intval', explode(':', $hhmm . ':0'));
    return $h * 60 + $m;
}

function fecha_larga(int $ts): string
{
    return DIAS_ES[(int)date('N', $ts)] . ' ' . date('j', $ts) . ' de ' . MESES_ES[(int)date('n', $ts)];
}

function hora_bonita(int $ts): string
{
    return date('g:i a', $ts);
}

// "Hoy, 3:00 pm" / "Mañana, 10:00 am" / "Jueves 4 de diciembre, 9:00 am"
function cuando_cita(string $inicio): string
{
    $ts = strtotime($inicio);
    if (!$ts) return $inicio;
    $d = date('Y-m-d', $ts);
    if ($d === date('Y-m-d')) $dia = 'Hoy';
    elseif ($d === date('Y-m-d', strtotime('+1 day'))) $dia = 'Mañana';
    else $dia = ucfirst(fecha_larga($ts)) . (date('Y', $ts) !== date('Y') ? ' de ' . date('Y', $ts) : '');
    return $dia . ', ' . hora_bonita($ts);
}

function clase_estado(string $estado): string
{
    return ['Pendiente' => 'pendiente', 'Confirmada' => 'confirmada', 'Completada' => 'completada',
        'Cancelada' => 'cancelada', 'No asistió' => 'noasistio'][$estado] ?? 'pendiente';
}

function etiqueta_estado(string $estado): string
{
    return '<span class="etiqueta estado-' . clase_estado($estado) . '">' . h($estado) . '</span>';
}

function cita(int $id): ?array
{
    $c = q('SELECT ci.*, co.nombre, co.telefono FROM citas ci JOIN contactos co ON co.id = ci.contacto_id WHERE ci.id = ?', [$id])->fetch();
    return $c ?: null;
}

// Citas que ocupan horario (Pendiente / Confirmada) entre dos fechas, para revisar choques.
function citas_ocupadas(string $desde, string $hasta, array $excluir = []): array
{
    $desde_amplio = date('Y-m-d H:i:s', strtotime($desde) - 86400); // una cita larga de ayer puede seguir hoy
    $f = q("SELECT id, contacto_id, inicio, duracion FROM citas WHERE estado IN ('Pendiente', 'Confirmada') AND inicio >= ? AND inicio < ? ORDER BY inicio",
        [$desde_amplio, $hasta])->fetchAll();
    return array_values(array_filter($f, fn($c) => !in_array((int)$c['id'], $excluir, true)));
}

// ¿Este bloque [inicio, inicio+duracion) se cruza con alguna cita ocupada? Devuelve la cita que choca o null.
function choque_cita(int $ini, int $duracion, array $ocupadas): ?array
{
    $fin = $ini + $duracion * 60;
    foreach ($ocupadas as $o) {
        $oi = strtotime($o['inicio']);
        $of = $oi + (int)$o['duracion'] * 60;
        if ($ini < $of && $oi < $fin) return $o;
    }
    return null;
}

// Horarios libres según el horario de atención y las citas ya tomadas.
// Devuelve ['AAAA-MM-DD' => ['09:00', '10:00', ...], ...]
function agenda_huecos(array $excluir = [], ?int $dias = null): array
{
    $cfg = agenda_config();
    $dias = $dias ?? $cfg['adelante'];
    $dur = $cfg['duracion'];
    $minimo = time() + $cfg['anticipacion'] * 3600;
    $hoy = strtotime('today');
    $ocupadas = citas_ocupadas(date('Y-m-d 00:00:00', $hoy), date('Y-m-d 00:00:00', strtotime("+$dias day", $hoy)), $excluir);
    $res = [];
    for ($i = 0; $i < $dias; $i++) {
        $dia_ts = strtotime("+$i day", $hoy);
        if (!in_array((int)date('N', $dia_ts), $cfg['dias'], true)) continue;
        $fecha = date('Y-m-d', $dia_ts);
        for ($m = minutos($cfg['desde']); $m + $dur <= minutos($cfg['hasta']); $m += $dur) {
            if ($cfg['descanso_desde'] !== '' && $m < minutos($cfg['descanso_hasta']) && minutos($cfg['descanso_desde']) < $m + $dur) continue;
            $hhmm = sprintf('%02d:%02d', intdiv($m, 60), $m % 60);
            $ts = strtotime("$fecha $hhmm");
            if ($ts < $minimo || choque_cita($ts, $dur, $ocupadas)) continue;
            $res[$fecha][] = $hhmm;
        }
    }
    return $res;
}

// Crea una cita y, si es la más cercana, la pone como próxima acción del contacto.
function crear_cita(int $contacto_id, string $inicio, int $duracion, string $motivo, string $estado = 'Confirmada', string $origen = 'Manual', ?string $notas = null): int
{
    $t = ahora();
    $motivo = mb_substr(trim($motivo) ?: 'Cita', 0, 150);
    q('INSERT INTO citas (contacto_id, motivo, inicio, duracion, estado, notas, origen, creado, actualizado) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)',
        [$contacto_id, $motivo, $inicio, $duracion, in_array($estado, ESTADOS_CITA, true) ? $estado : 'Confirmada', $notas ?: null, $origen, $t, $t]);
    $id = (int)db()->lastInsertId();
    $c = contacto($contacto_id);
    $ts = strtotime($inicio);
    $fecha = date('Y-m-d', $ts);
    if ($c && $ts >= time() && in_array($estado, ESTADOS_CITA_ACTIVOS, true)
        && (empty($c['proxima_fecha']) || $c['proxima_fecha'] < date('Y-m-d') || $c['proxima_fecha'] >= $fecha)) {
        q('UPDATE contactos SET proxima_accion = ?, proxima_fecha = ?, actualizado = ? WHERE id = ?',
            ['Cita: ' . $motivo . ' (' . hora_bonita($ts) . ')', $fecha, $t, $contacto_id]);
    }
    return $id;
}

// Cambia el estado de una cita. Si se cancela, deja al contacto con la tarea de reagendar (regla de oro).
function cambiar_estado_cita(int $id, string $estado): void
{
    if (!in_array($estado, ESTADOS_CITA, true)) return;
    $ci = cita($id);
    if (!$ci) return;
    q('UPDATE citas SET estado = ?, actualizado = ? WHERE id = ?', [$estado, ahora(), $id]);
    if ($estado === 'Cancelada') {
        $c = contacto((int)$ci['contacto_id']);
        if ($c && str_starts_with((string)$c['proxima_accion'], 'Cita: ') && $c['proxima_fecha'] === substr($ci['inicio'], 0, 10)) {
            q('UPDATE contactos SET proxima_accion = ?, proxima_fecha = ?, actualizado = ? WHERE id = ?',
                ['Reagendar la cita cancelada', date('Y-m-d'), ahora(), (int)$c['id']]);
        }
    }
}

function citas_futuras_de(int $contacto_id): array
{
    return q("SELECT * FROM citas WHERE contacto_id = ? AND estado IN ('Pendiente', 'Confirmada') AND inicio >= ? ORDER BY inicio",
        [$contacto_id, date('Y-m-d H:i:s', time() - 3600)])->fetchAll();
}

// Lista de horarios libres en texto, para el agente: "- 2026-12-02 (martes 2 de diciembre): 09:00, 10:00"
function huecos_para_agente(array $huecos, int $max = 150): string
{
    $lineas = [];
    $n = 0;
    foreach ($huecos as $fecha => $horas) {
        if ($n >= $max) break;
        $horas = array_slice($horas, 0, $max - $n);
        $n += count($horas);
        $lineas[] = '- ' . $fecha . ' (' . fecha_larga(strtotime($fecha)) . '): ' . implode(', ', $horas);
    }
    return $lineas ? implode("\n", $lineas) : '(no hay horarios libres en los próximos días)';
}

// Los próximos N horarios libres en texto amigable: "martes 2 de diciembre a las 9:00 am"
function proximos_huecos_texto(array $huecos, int $n = 3): array
{
    $out = [];
    foreach ($huecos as $fecha => $horas) {
        foreach ($horas as $hh) {
            $ts = strtotime("$fecha $hh");
            $out[] = fecha_larga($ts) . ' a las ' . hora_bonita($ts);
            if (count($out) >= $n) return $out;
        }
    }
    return $out;
}

// Opciones <option> con los horarios libres agrupados por día (para formularios de agendar).
function opciones_huecos(array $huecos, int $max_dias = 10): string
{
    $html = '';
    foreach (array_slice($huecos, 0, $max_dias, true) as $fecha => $horas) {
        $ts = strtotime($fecha);
        $html .= '<optgroup label="' . h(ucfirst(fecha_larga($ts))) . '">';
        foreach ($horas as $hh) {
            $html .= '<option value="' . h("$fecha $hh") . '">' . h(ucfirst(DIAS_ES[(int)date('N', $ts)]) . ' ' . date('j', $ts) . ' · ' . hora_bonita(strtotime("$fecha $hh"))) . '</option>';
        }
        $html .= '</optgroup>';
    }
    return $html;
}

// ---------------------------------------------------------------- sesión, login y CSRF

function iniciar_sesion(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $dir = CRM_DATOS . '/sesiones';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    if (is_dir($dir) && is_writable($dir)) session_save_path($dir);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.gc_maxlifetime', '2592000');
    session_name('crm_ei');
    session_set_cookie_params([
        'lifetime' => 2592000,
        'path' => base_path() . '/',
        'secure' => es_https(),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function csrf_token(): string
{
    iniciar_sesion();
    if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32));
    return $_SESSION['csrf'];
}

function csrf_campo(): string
{
    return '<input type="hidden" name="csrf" value="' . h(csrf_token()) . '">';
}

function verificar_csrf(): void
{
    $t = (string)($_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF'] ?? '');
    if (!hash_equals(csrf_token(), $t)) {
        if (es_ajax()) json_salida(['error' => 'La página expiró. Recárgala.'], 400);
        http_response_code(400);
        fallo_fatal('La página expiró', 'Vuelve atrás, recarga la página (F5) e inténtalo de nuevo.', 400);
    }
}

function es_ajax(): bool
{
    return isset($_GET['parcial']) || ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';
}

function hay_usuarios(): bool
{
    return (int)q('SELECT COUNT(*) FROM usuarios')->fetchColumn() > 0;
}

function usuario_actual(): ?array
{
    iniciar_sesion();
    if (empty($_SESSION['usuario_id'])) return null;
    $u = q('SELECT id, email FROM usuarios WHERE id = ?', [(int)$_SESSION['usuario_id']])->fetch();
    return $u ?: null;
}

function requiere_login(): array
{
    $u = usuario_actual();
    if (!$u) {
        if (es_ajax()) json_salida(['error' => 'Tu sesión terminó. Vuelve a entrar.'], 401);
        ir(hay_usuarios() ? 'entrar.php' : 'index.php');
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST') verificar_csrf();
    return $u;
}

function entrar_como(int $usuario_id): void
{
    iniciar_sesion();
    session_regenerate_id(true);
    $_SESSION['usuario_id'] = $usuario_id;
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

function flash(string $tipo, string $texto, string $detalle = ''): void
{
    iniciar_sesion();
    $_SESSION['flash'][] = ['tipo' => $tipo, 'texto' => $texto, 'detalle' => $detalle];
}

function mostrar_flash(): string
{
    iniciar_sesion();
    $html = '';
    foreach ($_SESSION['flash'] ?? [] as $f) {
        $html .= '<div class="aviso aviso-' . h($f['tipo']) . '">' . h($f['texto'])
            . ($f['detalle'] !== '' ? '<pre>' . h($f['detalle']) . '</pre>' : '') . '</div>';
    }
    unset($_SESSION['flash']);
    return $html;
}

// ---------------------------------------------------------------- diseño

function cabecera(string $titulo, string $activo = '', bool $menu = true): void
{
    header('Content-Type: text/html; charset=utf-8');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: same-origin');
    $pendientes = $citas_hoy = 0;
    if ($menu) {
        $pendientes = (int)q('SELECT COUNT(*) FROM contactos WHERE necesita_humano = 1')->fetchColumn();
        $citas_hoy = (int)q("SELECT COUNT(*) FROM citas WHERE estado IN ('Pendiente', 'Confirmada') AND inicio >= ? AND inicio < ?",
            [date('Y-m-d H:i:s'), date('Y-m-d 00:00:00', strtotime('tomorrow'))])->fetchColumn();
    }
    $items = [
        'conversaciones' => ['index.php', 'Conversaciones'],
        'citas' => ['citas.php', 'Citas'],
        'contactos' => ['contactos.php', 'Contactos'],
        'agente' => ['agente.php', 'Mi agente'],
        'ajustes' => ['ajustes.php', 'Ajustes'],
    ];
    echo '<!doctype html><html lang="es"><head><meta charset="utf-8">'
        . '<meta name="viewport" content="width=device-width, initial-scale=1">'
        . '<title>' . h($titulo) . ' · Super CRM Mifer</title>'
        . '<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 viewBox=%220 0 100 100%22%3E%3Ctext y=%22.9em%22 font-size=%2290%22%3E%F0%9F%92%AC%3C/text%3E%3C/svg%3E">'
        . '<link rel="stylesheet" href="assets/estilo.css?v=2">'
        . '</head><body' . ($menu ? '' : ' class="pantalla-simple"') . '>';
    if ($menu) {
        echo '<header class="barra"><div class="barra-in">'
            . '<a class="marca" href="index.php"><span class="marca-logo">💪</span><span>Super CRM <b>Mifer</b></span></a>'
            . '<nav class="menu">';
        foreach ($items as $k => [$url, $txt]) {
            echo '<a href="' . $url . '"' . ($k === $activo ? ' class="activo"' : '') . '>' . h($txt)
                . ($k === 'conversaciones' && $pendientes ? ' <span class="contador">' . $pendientes . '</span>' : '')
                . ($k === 'citas' && $citas_hoy ? ' <span class="contador contador-azul" title="Citas que quedan hoy">' . $citas_hoy . '</span>' : '') . '</a>';
        }
        echo '<a href="salir.php" class="salir">Salir</a></nav></div></header>';
    }
    echo '<main class="contenedor">' . mostrar_flash();
}

function pie(): void
{
    echo '</main></body></html>';
}

function etiqueta_canal(string $canal): string
{
    return $canal === 'whatsapp'
        ? '<span class="canal canal-wa">WhatsApp</span>'
        : '<span class="canal canal-web">Web</span>';
}

function fecha_corta(?string $f): string
{
    if (!$f) return '';
    $ts = strtotime($f);
    if (!$ts) return '';
    if (date('Y-m-d', $ts) === date('Y-m-d')) return date('g:i a', $ts);
    if (date('Y-m-d', $ts) === date('Y-m-d', strtotime('-1 day'))) return 'ayer';
    return date('d/m/Y', $ts);
}
