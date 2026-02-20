<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/bootstrap.php';
require_once __DIR__ . '/../src/GridService.php';

/**
 * Unified endpoint for BOTH grid metadata and grid rows.
 *
 * Examples:
 * 1) Config call (columns, key, defaults):
 *    /app/api/grid-data.php?op=config&id=customers
 *
 * 2) Data call (rows + totalCount + summary):
 *    /app/api/grid-data.php?op=load&id=customers&skip=0&take=50&sort=...&filter=...
 *
 * Where the row data comes from:
 * - This endpoint calls GridService::loadData().
 * - loadData() runs SQL SELECT against the configured table/view from grid_sources.
 * - The SELECT result is returned as `data` and consumed by DevExtreme CustomStore.
 */
try {
    $id = isset($_GET['id']) ? trim((string)$_GET['id']) : '';
    if ($id === '') {
        jsonResponse(['error' => ['code' => 'missing_id', 'message' => 'Missing required query parameter: id.']], 400);
    }

    $op = isset($_GET['op']) ? strtolower(trim((string)$_GET['op'])) : 'load';

    $service = new GridService(getDbx(), getConId());
    $config = $service->getGridConfig($id);

    if ($op === 'config') {
        jsonResponse([
            'id' => $config['id'],
            'keyField' => $config['keyField'],
            'columns' => $config['columns'],
            'pageSize' => $config['pageSize'],
            'defaultSort' => $config['defaultSort'],
        ]);
    }

    if ($op !== 'load') {
        jsonResponse(['error' => ['code' => 'invalid_op', 'message' => 'Unsupported op. Use op=config or op=load.']], 400);
    }

    $loadOptions = [
        'skip' => isset($_GET['skip']) ? (int)$_GET['skip'] : 0,
        'take' => isset($_GET['take']) ? (int)$_GET['take'] : null,
        'sort' => parseJsonQueryParam('sort', []),
        'filter' => parseJsonQueryParam('filter', null),
        'searchExpr' => parseJsonQueryParam('searchExpr', $_GET['searchExpr'] ?? null),
        'searchOperation' => $_GET['searchOperation'] ?? 'contains',
        'searchValue' => $_GET['searchValue'] ?? null,
        'totalSummary' => parseJsonQueryParam('totalSummary', []),
    ];

    jsonResponse($service->loadData($config, $loadOptions));
} catch (Throwable $e) {
    jsonResponse(['error' => ['code' => 'grid_error', 'message' => $e->getMessage()]], 500);
}
