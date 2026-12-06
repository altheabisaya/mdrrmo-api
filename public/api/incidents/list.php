<?php
declare(strict_types=1);

/**
 * MDRRMO Emergency Response System
 * Command Center - Incident List API
 *
 * GET /api/incidents/list.php
 *
 * Optional query params: status, type, limit (1-500, default 100)
 * Set env APP_DEBUG=true on Render to see the real error in the JSON response.
 */

// Capture any stray output (warnings, echoes from included helpers) so it
// can't corrupt the JSON body or send headers early.
ob_start();

ini_set('display_errors', '0');
error_reporting(E_ALL);

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Authorization');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

function mdrrmoIsDebug(): bool
{
    $flag = getenv('APP_DEBUG');
    return $flag !== false && in_array(strtolower((string) $flag), ['1', 'true', 'yes', 'on'], true);
}

function mdrrmoIncidentListResponse(int $statusCode, array $payload): void
{
    // Discard anything that leaked into the buffer.
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    if (!headers_sent()) {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=utf-8');
    }

    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

// Turn fatal errors (that try/catch can't catch) into a JSON response + log entry.
register_shutdown_function(static function (): void {
    $err = error_get_last();
    if ($err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        $detail = sprintf('%s in %s:%d', $err['message'], $err['file'], $err['line']);
        error_log('MDRRMO Incident List Fatal: ' . $detail);

        $payload = ['success' => false, 'message' => 'Unable to retrieve incident reports.'];
        if (mdrrmoIsDebug()) {
            $payload['error'] = $detail;
        }
        mdrrmoIncidentListResponse(500, $payload);
    }
});

// Handle browser preflight.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

// Allow GET only.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    header('Allow: GET, OPTIONS');
    mdrrmoIncidentListResponse(405, [
        'success' => false,
        'message' => 'Method not allowed.',
    ]);
}

/**
 * Get a PDO connection: first via the project's db_connection.php helper,
 * then by falling back to Render's DATABASE_URL environment variable.
 */
function mdrrmoGetPdo(): PDO
{
    $candidates = array_unique(array_filter([
        dirname(__DIR__, 3) . '/src/db_connection.php',          // /var/www/src
        dirname(__DIR__, 2) . '/src/db_connection.php',          // /var/www/html/src
        dirname(__DIR__) . '/db_connection.php',                 // /var/www/html/api
        isset($_SERVER['DOCUMENT_ROOT']) && $_SERVER['DOCUMENT_ROOT'] !== ''
            ? dirname($_SERVER['DOCUMENT_ROOT']) . '/src/db_connection.php'
            : null,
    ]));

    $helperErrors = [];

    foreach ($candidates as $file) {
        if (!is_file($file) || !is_readable($file)) {
            continue;
        }

        require_once $file;

        if (function_exists('getDatabaseConnection')) {
            try {
                $pdo = getDatabaseConnection();
                if ($pdo instanceof PDO) {
                    return $pdo;
                }
                $helperErrors[] = 'getDatabaseConnection() did not return a PDO instance';
            } catch (Throwable $e) {
                $helperErrors[] = 'getDatabaseConnection() failed: ' . $e->getMessage();
            }
        } else {
            $helperErrors[] = "getDatabaseConnection() not defined in $file";
        }
        break;
    }

    if ($helperErrors === []) {
        $helperErrors[] = 'db_connection.php not found. Looked in: ' . implode(', ', $candidates);
    }

    // Fallback: DATABASE_URL (postgres://user:pass@host:port/dbname)
    $url = getenv('DATABASE_URL') ?: getenv('POSTGRES_URL') ?: '';
    if ($url === '') {
        throw new RuntimeException(implode(' | ', $helperErrors) . ' | DATABASE_URL is not set.');
    }

    $parts = parse_url($url);
    if ($parts === false || empty($parts['host'])) {
        throw new RuntimeException('DATABASE_URL is malformed.');
    }

    if (!in_array('pgsql', PDO::getAvailableDrivers(), true)) {
        throw new RuntimeException('PHP pdo_pgsql extension is not installed.');
    }

    // Render internal hostnames (no dot) don't need SSL; external ones do.
    $sslmode = getenv('PGSSLMODE') ?: (str_contains($parts['host'], '.') ? 'require' : 'prefer');

    $dsn = sprintf(
        'pgsql:host=%s;port=%d;dbname=%s;sslmode=%s',
        $parts['host'],
        $parts['port'] ?? 5432,
        ltrim($parts['path'] ?? '', '/'),
        $sslmode
    );

    error_log('MDRRMO Incident List: helper unavailable (' . implode(' | ', $helperErrors) . '), using DATABASE_URL.');

    return new PDO(
        $dsn,
        isset($parts['user']) ? urldecode($parts['user']) : null,
        isset($parts['pass']) ? urldecode($parts['pass']) : null,
        [PDO::ATTR_TIMEOUT => 10]
    );
}

try {
    $pdo = mdrrmoGetPdo();
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    // Make sure the table exists before querying it.
    $tableCheck = $pdo->query("SELECT to_regclass('public.emergency_incidents') AS t")->fetch();
    if (empty($tableCheck['t'])) {
        throw new RuntimeException('Table public.emergency_incidents does not exist in this database.');
    }

    // Only select columns that really exist (avoids "column does not exist" errors).
    $colStmt = $pdo->query("
        SELECT column_name
        FROM information_schema.columns
        WHERE table_schema = 'public' AND table_name = 'emergency_incidents'
    ");
    $existing = array_column($colStmt->fetchAll(), 'column_name');

    $wanted = [
        'incident_id', 'emergency_type', 'description', 'persons_affected',
        'latitude', 'longitude', 'gps_accuracy', 'status', 'reported_at',
    ];
    $columns = array_values(array_intersect($wanted, $existing));

    if ($columns === []) {
        throw new RuntimeException(
            'None of the expected columns exist. Found: ' . implode(', ', $existing)
        );
    }

    $missing = array_diff($wanted, $existing);
    if ($missing !== []) {
        error_log('MDRRMO Incident List: missing columns: ' . implode(', ', $missing));
    }

    $quote = static fn(string $c): string => '"' . str_replace('"', '""', $c) . '"';

    $sql = 'SELECT ' . implode(', ', array_map($quote, $columns))
         . ' FROM public.emergency_incidents WHERE 1 = 1';
    $params = [];

    // Filter by status (::text cast works even if status is an ENUM).
    $status = trim((string) ($_GET['status'] ?? ''));
    if ($status !== '' && in_array('status', $existing, true)) {
        $sql .= ' AND LOWER(status::text) = LOWER(:status)';
        $params[':status'] = $status;
    }

    // Filter by emergency type.
    $type = trim((string) ($_GET['type'] ?? ''));
    if ($type !== '' && in_array('emergency_type', $existing, true)) {
        $sql .= ' AND LOWER(emergency_type::text) = LOWER(:type)';
        $params[':type'] = $type;
    }

    // Order by whatever date / id columns exist.
    $order = [];
    if (in_array('reported_at', $existing, true)) {
        $order[] = 'reported_at DESC NULLS LAST';
    } elseif (in_array('created_at', $existing, true)) {
        $order[] = 'created_at DESC NULLS LAST';
    }
    if (in_array('incident_id', $existing, true)) {
        $order[] = 'incident_id DESC';
    }
    if ($order !== []) {
        $sql .= ' ORDER BY ' . implode(', ', $order);
    }

    // Validate limit.
    $requestedLimit = filter_var($_GET['limit'] ?? 100, FILTER_VALIDATE_INT);
    $limit = max(1, min(500, $requestedLimit === false ? 100 : $requestedLimit));
    $sql .= ' LIMIT ' . $limit;

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $incidents = $stmt->fetchAll();

    // Convert numeric fields.
    foreach ($incidents as &$incident) {
        if (isset($incident['incident_id']) && is_numeric($incident['incident_id'])) {
            $incident['incident_id'] = (int) $incident['incident_id'];
        }
        if (isset($incident['persons_affected']) && is_numeric($incident['persons_affected'])) {
            $incident['persons_affected'] = (int) $incident['persons_affected'];
        }
        foreach (['latitude', 'longitude', 'gps_accuracy'] as $field) {
            if (isset($incident[$field]) && is_numeric($incident[$field])) {
                $incident[$field] = (float) $incident[$field];
            }
        }
    }
    unset($incident);

    mdrrmoIncidentListResponse(200, [
        'success' => true,
        'message' => 'Emergency reports retrieved successfully.',
        'count'   => count($incidents),
        'data'    => $incidents,
    ]);

} catch (Throwable $e) {
    $detail = get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine();
    error_log('MDRRMO Incident List Error: ' . $detail);

    $payload = [
        'success' => false,
        'message' => 'Unable to retrieve incident reports. Check Render server logs.',
    ];
    if (mdrrmoIsDebug()) {
        $payload['error'] = $detail;
    }

    mdrrmoIncidentListResponse(500, $payload);
}
