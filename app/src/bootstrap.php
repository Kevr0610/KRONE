<?php

declare(strict_types=1);

/**
 * Basic env helper so endpoints can read optional runtime settings.
 */
function env(string $name, ?string $default = null): ?string
{
    $value = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);
    if ($value === false || $value === null || $value === '') {
        return $default;
    }

    return $value;
}

/**
 * Standard JSON response helper for API handlers.
 */
function jsonResponse(array $payload, int $statusCode = 200): never
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Parse JSON query params used by DevExtreme (sort/filter/summary/etc).
 */
function parseJsonQueryParam(string $key, mixed $default = null): mixed
{
    if (!isset($_GET[$key]) || !is_string($_GET[$key])) {
        return $default;
    }

    $decoded = json_decode($_GET[$key], true);
    return json_last_error() === JSON_ERROR_NONE ? $decoded : $default;
}

/**
 * Access the shared app DB object in your preferred format:
 *
 *   private \dp\Data $dbx;
 *   $this->dbx->select($sql, $params, $this->conid)
 *
 * Expected bootstrap pattern:
 * - Either set $GLOBALS['dbx'] to a \dp\Data instance before endpoint execution, OR
 * - Register a factory in $GLOBALS['dbx_factory'] that returns \dp\Data.
 */
function getDbx(): \dp\Data
{
    if (($GLOBALS['dbx'] ?? null) instanceof \dp\Data) {
        /** @var \dp\Data $dbx */
        $dbx = $GLOBALS['dbx'];
        return $dbx;
    }

    if (is_callable($GLOBALS['dbx_factory'] ?? null)) {
        $dbx = ($GLOBALS['dbx_factory'])();
        if ($dbx instanceof \dp\Data) {
            return $dbx;
        }
    }

    throw new RuntimeException('No \\dp\\Data instance available. Set $GLOBALS["dbx"] or $GLOBALS["dbx_factory"].');
}

/**
 * Connection id passed to \dp\Data methods.
 */
function getConId(): string
{
    return (string) env('DB_CONID', 'default');
}
