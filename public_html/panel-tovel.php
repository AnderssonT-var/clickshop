<?php
declare(strict_types=1);

/*
 * Resumen de SOLO LECTURA para el Panel de Tovel (panel.tovelsoftware.com).
 * No cambia nada: solo hace consultas SELECT. No abre sesión ni carga el resto de la tienda.
 * Pide la clave del panel en la cabecera X-Panel-Clave; aquí solo vive su huella SHA-256
 * (panel-tovel.clave.php). Para cortar el acceso basta con borrar ese archivo.
 * Contrato: {ok, sistema, version, fecha, avisos, cifras[], listas[]}.
 */

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow');
header('X-Content-Type-Options: nosniff');

$huella = is_file(__DIR__ . '/panel-tovel.clave.php') ? (string) (include __DIR__ . '/panel-tovel.clave.php') : '';
$clave = (string) ($_SERVER['HTTP_X_PANEL_CLAVE'] ?? '');
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'GET' || strlen($huella) !== 64 || strlen($clave) < 32 || !hash_equals($huella, hash('sha256', $clave))) {
    http_response_code(403);
    exit('{"ok":false}');
}

try {
    $root = dirname(__DIR__);
    $env = [];
    foreach (is_file($root . '/.env') ? (file($root . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [] as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
            continue;
        }
        [$k, $v] = explode('=', $line, 2);
        $v = trim($v);
        if (($v[0] ?? '') === '"' && str_ends_with($v, '"')) {
            $v = substr($v, 1, -1);
        }
        $env[trim($k)] = $v;
    }
    $get = static fn(string $k, string $def = ''): string => (string) (getenv($k) !== false ? getenv($k) : ($env[$k] ?? $def));
    $opciones = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_TIMEOUT => 5];
    if (strtolower($get('DB_DRIVER', 'mysql')) === 'sqlite') {
        $ruta = $get('SQLITE_PATH', 'storage/local.sqlite');
        $pdo = new PDO('sqlite:' . (str_starts_with($ruta, '/') ? $ruta : $root . '/' . $ruta), null, null, $opciones);
    } else {
        $pdo = new PDO(sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $get('DB_HOST', 'localhost'), $get('DB_PORT', '3306'), $get('DB_NAME')), $get('DB_USER'), $get('DB_PASS'), $opciones);
    }

    // Cada consulta va protegida: si una tabla aún no existe, esa cifra simplemente no sale.
    $uno = static function (string $sql, array $p = []) use ($pdo) {
        try { $r = $pdo->prepare($sql); $r->execute($p); $v = $r->fetchColumn(); return $v === false ? null : $v; } catch (Throwable $e) { return null; }
    };
    $filas = static function (string $sql, array $p = []) use ($pdo): array {
        try { $r = $pdo->prepare($sql); $r->execute($p); return $r->fetchAll(); } catch (Throwable $e) { return []; }
    };
    $txt = static fn($v, int $n = 150): string => mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) $v)), 0, $n);
    $usd = static fn($v): string => '$' . number_format((float) $v, 2, ',', '.');
    // La tienda guarda las fechas en UTC; se muestran en hora de Ecuador.
    $hora = static function (?string $utc): string {
        if (!$utc) { return ''; }
        try { return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('America/Guayaquil'))->format('d/m/Y H:i'); } catch (Throwable $e) { return ''; }
    };
    $ahora = gmdate('Y-m-d H:i:s');
    $hace30 = gmdate('Y-m-d H:i:s', time() - 30 * 86400);
    $estados = ['whatsapp_pending' => 'Por confirmar', 'confirmed' => 'Confirmado', 'processing' => 'En preparación', 'completed' => 'Completado', 'cancelled' => 'Cancelado'];

    $pendientes = (int) $uno("SELECT COUNT(*) FROM orders WHERE status = 'whatsapp_pending'");
    $enCurso = (int) $uno("SELECT COUNT(*) FROM orders WHERE status IN ('confirmed', 'processing')");
    $pedidos30 = (int) $uno('SELECT COUNT(*) FROM orders WHERE created_at >= ?', [$hace30]);
    $vendido30 = (float) $uno("SELECT COALESCE(SUM(total), 0) FROM orders WHERE created_at >= ? AND status IN ('confirmed', 'processing', 'completed')", [$hace30]);
    $problemas = (int) $uno("SELECT COUNT(*) FROM orders WHERE shipment_status = 'issue' AND status NOT IN ('completed', 'cancelled')");
    $productos = (int) $uno("SELECT COUNT(*) FROM products WHERE status = 'active'");
    $pocoStock = (int) $uno("SELECT COUNT(*) FROM products WHERE status IN ('active', 'out_of_stock') AND (stock = 0 OR (low_stock_threshold > 0 AND stock <= low_stock_threshold))");
    $resenas = $uno("SELECT COUNT(*) FROM reviews WHERE status = 'pending'");
    $bloqueos = $uno('SELECT COUNT(*) FROM rate_limits WHERE blocked_until IS NOT NULL AND blocked_until > ?', [$ahora]);

    // Las cuatro primeras son las que el panel muestra en la tarjeta del sistema.
    $cifras = [
        ['t' => 'Pedidos por confirmar', 'v' => (string) $pendientes, 's' => 'llegaron por WhatsApp', 'tono' => $pendientes ? 'aviso' : ''],
        ['t' => 'Pedidos (30 días)', 'v' => (string) $pedidos30, 's' => $usd($vendido30) . ' confirmados', 'tono' => ''],
        ['t' => 'Productos activos', 'v' => (string) $productos, 's' => $pocoStock . ' con poco stock o agotados', 'tono' => $pocoStock ? 'aviso' : ''],
        ['t' => 'Envíos con problema', 'v' => (string) $problemas, 's' => 'pedidos abiertos', 'tono' => $problemas ? 'mal' : 'ok'],
        ['t' => 'Pedidos en curso', 'v' => (string) $enCurso, 's' => 'confirmados o en preparación', 'tono' => ''],
    ];
    if ($resenas !== null) { $cifras[] = ['t' => 'Reseñas por revisar', 'v' => (string) (int) $resenas, 's' => 'aprobar o rechazar', 'tono' => $resenas ? 'aviso' : '']; }
    if ($bloqueos !== null) { $cifras[] = ['t' => 'Accesos bloqueados', 'v' => (string) (int) $bloqueos, 's' => 'por demasiados intentos, ahora', 'tono' => $bloqueos ? 'aviso' : 'ok']; }

    $listas = [];
    $ult = [];
    foreach ($filas('SELECT reference_code, status, customer_name, total, created_at FROM orders ORDER BY id DESC LIMIT 8') as $o) {
        $ult[] = ['a' => $txt($o['reference_code'], 40) . ' · ' . $txt($o['customer_name'], 60), 'b' => ($estados[$o['status']] ?? $txt($o['status'], 30)) . ' · ' . $usd($o['total']), 'c' => $hora($o['created_at']),
            'tono' => $o['status'] === 'whatsapp_pending' ? 'aviso' : ''];
    }
    $listas[] = ['titulo' => 'Últimos pedidos', 'vacio' => 'Todavía no hay pedidos.', 'filas' => $ult];

    $stock = [];
    foreach ($filas("SELECT name, sku, stock FROM products WHERE status IN ('active', 'out_of_stock') AND (stock = 0 OR (low_stock_threshold > 0 AND stock <= low_stock_threshold)) ORDER BY stock, name LIMIT 8") as $p) {
        $stock[] = ['a' => $txt($p['name'], 100), 'b' => 'SKU ' . $txt($p['sku'], 40), 'c' => (int) $p['stock'] === 0 ? 'agotado' : 'quedan ' . (int) $p['stock'], 'tono' => (int) $p['stock'] === 0 ? 'mal' : 'aviso'];
    }
    $listas[] = ['titulo' => 'Productos con poco stock', 'vacio' => 'Todo el catálogo tiene stock suficiente.', 'filas' => $stock];

    $act = [];
    foreach ($filas('SELECT event_name, summary, created_at FROM activity_log ORDER BY id DESC LIMIT 8') as $x) {
        $act[] = ['a' => $txt($x['summary']), 'b' => $txt($x['event_name'], 40), 'c' => $hora($x['created_at']), 'tono' => ''];
    }
    $listas[] = ['titulo' => 'Actividad del panel de la tienda', 'vacio' => 'Sin actividad todavía.', 'filas' => $act];

    echo json_encode(['ok' => true, 'sistema' => 'clickse', 'version' => '', 'fecha' => date('c'),
        'avisos' => $pendientes + $problemas + (int) $resenas, 'cifras' => $cifras, 'listas' => $listas], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Throwable $e) {
    http_response_code(503);
    echo '{"ok":false,"error":"sin datos"}';
}
