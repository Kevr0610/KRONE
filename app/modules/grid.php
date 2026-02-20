<?php

declare(strict_types=1);

// Example URL:
// /app/modules/grid.php?id=customers
// This page is generic. It does NOT hardcode table names or columns.
// Backend metadata (for `id`) defines both grid shape and row source.
$id = isset($_GET['id']) ? trim((string)$_GET['id']) : '';
?>
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Generic Grid</title>

    <link rel="stylesheet" href="https://cdn3.devexpress.com/jslib/23.2.5/css/dx.light.css">
    <script src="https://code.jquery.com/jquery-3.7.1.min.js"></script>
    <script src="https://cdn3.devexpress.com/jslib/23.2.5/js/dx.all.js"></script>

    <style>
        html, body { margin: 0; font-family: Arial, sans-serif; background: #f5f5f5; }
        .grid-shell { height: 100vh; padding: 12px; box-sizing: border-box; }
        #grid { background: #fff; border-radius: 8px; box-shadow: 0 1px 4px rgba(0, 0, 0, 0.08); height: 100%; }
    </style>
</head>
<body>
<div class="grid-shell"><div id="grid"></div></div>

<script>
(function () {
    const gridId = <?= json_encode($id, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;

    if (!gridId) {
        DevExpress.ui.notify('Missing required query parameter: id', 'error', 4000);
        return;
    }

    function buildGrid(config) {
        const store = new DevExpress.data.CustomStore({
            key: config.keyField,
            load: function (loadOptions) {
                // THIS is where row-data requests happen.
                // DevExtreme calls this function whenever the grid needs rows.
                // We pass op=load so the same endpoint returns data rows.
                const request = {
                    op: 'load',
                    id: gridId,
                    skip: loadOptions.skip || 0,
                    take: loadOptions.take || config.pageSize || 50
                };

                ['sort', 'filter', 'searchExpr', 'searchOperation', 'searchValue', 'totalSummary']
                    .forEach(function (name) {
                        if (loadOptions[name] !== undefined && loadOptions[name] !== null && loadOptions[name] !== '') {
                            request[name] = typeof loadOptions[name] === 'object'
                                ? JSON.stringify(loadOptions[name])
                                : loadOptions[name];
                        }
                    });

                return $.getJSON('/app/api/grid-data.php', request).then(function (result) {
                    if (result.error) {
                        return $.Deferred().reject(result.error.message).promise();
                    }

                    // DevExtreme expects: { data: [...rows], totalCount: number, summary?: [] }
                    return {
                        data: result.data,
                        totalCount: result.totalCount,
                        summary: result.summary || []
                    };
                });
            }
        });

        $('#grid').dxDataGrid({
            dataSource: store,
            columns: config.columns,
            remoteOperations: { filtering: true, sorting: true, paging: true, summary: true },
            keyExpr: config.keyField,
            columnChooser: { enabled: true },
            allowColumnReordering: true,
            allowColumnResizing: true,
            showBorders: true,
            rowAlternationEnabled: true,
            filterRow: { visible: true },
            searchPanel: { visible: true },
            paging: { pageSize: config.pageSize || 50 },
            pager: { showPageSizeSelector: true, allowedPageSizes: [25, 50, 100, 200], showInfo: true },
            sorting: { mode: 'multiple' },
            summary: { totalItems: [] },
            loadPanel: { enabled: true, text: 'Loading grid data...' }
        });
    }

    // First request: op=config to get metadata.
    // Later requests: op=load from CustomStore.load() to fetch rows.
    $.getJSON('/app/api/grid-data.php', { op: 'config', id: gridId })
        .done(function (config) {
            if (config.error) {
                DevExpress.ui.notify(config.error.message, 'error', 6000);
                return;
            }
            buildGrid(config);
        })
        .fail(function (xhr) {
            let message = 'Failed to load grid configuration.';
            if (xhr.responseJSON && xhr.responseJSON.error && xhr.responseJSON.error.message) {
                message = xhr.responseJSON.error.message;
            }
            DevExpress.ui.notify(message, 'error', 6000);
        });
})();
</script>
</body>
</html>
