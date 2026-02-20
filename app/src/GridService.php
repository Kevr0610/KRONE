<?php

declare(strict_types=1);

final class GridService
{
    /**
     * Matches your app's typical DB usage pattern:
     *
     *   private \dp\Data $dbx;
     *   $rows = $this->dbx->select($sql, $params, $this->conid);
     */
    public function __construct(
        private readonly \dp\Data $dbx,
        private readonly string $conid
    ) {
    }

    /**
     * Loads metadata for a grid id from Postgres.
     */
    public function getGridConfig(string $gridId): array
    {
        $rows = $this->dbx->select(
            'SELECT id, source_schema, source_name, key_field, allowed_columns, default_sort, page_size
             FROM grid_sources
             WHERE id = :id AND is_active = true',
            ['id' => $gridId],
            $this->conid
        );

        $config = $rows[0] ?? null;
        if (!is_array($config)) {
            throw new RuntimeException('Unknown grid id.');
        }

        $schema = (string)($config['source_schema'] ?? 'public');
        $sourceName = (string)($config['source_name'] ?? '');
        $keyField = (string)($config['key_field'] ?? 'id');

        $this->assertSafeIdentifier($schema);
        $this->assertSafeIdentifier($sourceName);
        $this->assertSafeIdentifier($keyField);

        $allowedColumns = $this->decodeJsonValue($config['allowed_columns'] ?? null);
        if (!is_array($allowedColumns) || $allowedColumns === []) {
            $allowedColumns = $this->introspectColumns($schema, $sourceName);
        }

        foreach ($allowedColumns as $column) {
            if (!is_string($column)) {
                throw new RuntimeException('Invalid column metadata.');
            }
            $this->assertSafeIdentifier($column);
        }

        $columns = array_map(
            static fn(string $column): array => [
                'dataField' => $column,
                'allowSorting' => true,
                'allowFiltering' => true,
            ],
            $allowedColumns
        );

        $defaultSort = $this->decodeJsonValue($config['default_sort'] ?? null);

        return [
            'id' => $gridId,
            'schema' => $schema,
            'source' => $sourceName,
            'keyField' => $keyField,
            'allowedColumns' => $allowedColumns,
            'defaultSort' => is_array($defaultSort) ? $defaultSort : [],
            'pageSize' => (int)($config['page_size'] ?? 50),
            'columns' => $columns,
        ];
    }

    /**
     * Handles server-side operations for DevExtreme remoteOperations.
     */
    public function loadData(array $config, array $loadOptions): array
    {
        $skip = max(0, (int)($loadOptions['skip'] ?? 0));
        $take = max(1, min(500, (int)($loadOptions['take'] ?? $config['pageSize'])));

        $params = [];
        $whereSql = $this->buildWhereSql(
            $loadOptions['filter'] ?? null,
            $loadOptions['searchExpr'] ?? null,
            $loadOptions['searchOperation'] ?? 'contains',
            $loadOptions['searchValue'] ?? null,
            $config['allowedColumns'],
            $params
        );

        $orderSql = $this->buildOrderSql($loadOptions['sort'] ?? $config['defaultSort'], $config['allowedColumns']);

        $selectColumns = implode(', ', array_map([$this, 'quoteIdentifier'], $config['allowedColumns']));
        $from = $this->quoteIdentifier($config['schema']) . '.' . $this->quoteIdentifier($config['source']);

        $dataSql = "SELECT {$selectColumns} FROM {$from}{$whereSql}{$orderSql} LIMIT :take OFFSET :skip";
        $dataParams = $params + ['take' => $take, 'skip' => $skip];

        $started = microtime(true);
        $rows = $this->dbx->select($dataSql, $this->normalizeParams($dataParams), $this->conid);
        $durationMs = (int)((microtime(true) - $started) * 1000);

        $countRows = $this->dbx->select(
            "SELECT COUNT(*) AS total_count FROM {$from}{$whereSql}",
            $this->normalizeParams($params),
            $this->conid
        );
        $totalCount = (int)($countRows[0]['total_count'] ?? 0);

        $summary = $this->buildTotalSummary(
            $from,
            $whereSql,
            $params,
            is_array($loadOptions['totalSummary'] ?? null) ? $loadOptions['totalSummary'] : [],
            $config['allowedColumns']
        );

        $this->logDebug($config['id'], $dataSql, $dataParams, $durationMs, $totalCount);

        return [
            'data' => $rows,
            'totalCount' => $totalCount,
            'summary' => $summary,
        ];
    }

    private function buildWhereSql(mixed $filter, mixed $searchExpr, mixed $searchOperation, mixed $searchValue, array $allowedColumns, array &$params): string
    {
        $clauses = [];

        if ($filter !== null) {
            $paramIndex = 0;
            $filterSql = $this->parseFilterExpression($filter, $allowedColumns, $params, $paramIndex);
            if ($filterSql !== '') {
                $clauses[] = "({$filterSql})";
            }
        }

        if ($searchValue !== null && $searchValue !== '') {
            $searchableColumns = [];
            if (is_string($searchExpr) && in_array($searchExpr, $allowedColumns, true)) {
                $searchableColumns[] = $searchExpr;
            } elseif (is_array($searchExpr)) {
                foreach ($searchExpr as $expr) {
                    if (is_string($expr) && in_array($expr, $allowedColumns, true)) {
                        $searchableColumns[] = $expr;
                    }
                }
            } else {
                $searchableColumns = $allowedColumns;
            }

            if ($searchableColumns !== []) {
                $searchParts = [];
                $paramName = 'search';
                $params[$paramName] = $this->applyLikeTransform((string)$searchOperation, (string)$searchValue);

                foreach (array_unique($searchableColumns) as $column) {
                    $searchParts[] = $this->quoteIdentifier($column) . '::text ILIKE :' . $paramName;
                }

                $clauses[] = '(' . implode(' OR ', $searchParts) . ')';
            }
        }

        return $clauses ? ' WHERE ' . implode(' AND ', $clauses) : '';
    }

    private function parseFilterExpression(mixed $expr, array $allowedColumns, array &$params, int &$paramIndex): string
    {
        if (!is_array($expr) || $expr === []) {
            return '';
        }

        if (($expr[0] ?? null) === '!' && isset($expr[1])) {
            $inner = $this->parseFilterExpression($expr[1], $allowedColumns, $params, $paramIndex);
            return $inner !== '' ? 'NOT (' . $inner . ')' : '';
        }

        if (count($expr) >= 3 && is_string($expr[0]) && is_string($expr[1])) {
            $field = $expr[0];
            $operator = strtolower($expr[1]);
            $value = $expr[2];

            if (!in_array($field, $allowedColumns, true)) {
                throw new RuntimeException('Unsupported filter field: ' . $field);
            }

            $column = $this->quoteIdentifier($field);
            $paramName = 'p' . $paramIndex++;

            return match ($operator) {
                '=' => $this->bindAndReturn($params, $paramName, $value, "{$column} = :{$paramName}"),
                '<>' => $this->bindAndReturn($params, $paramName, $value, "{$column} <> :{$paramName}"),
                '>' => $this->bindAndReturn($params, $paramName, $value, "{$column} > :{$paramName}"),
                '>=' => $this->bindAndReturn($params, $paramName, $value, "{$column} >= :{$paramName}"),
                '<' => $this->bindAndReturn($params, $paramName, $value, "{$column} < :{$paramName}"),
                '<=' => $this->bindAndReturn($params, $paramName, $value, "{$column} <= :{$paramName}"),
                'contains' => $this->bindAndReturn($params, $paramName, '%' . (string)$value . '%', "{$column}::text ILIKE :{$paramName}"),
                'notcontains' => $this->bindAndReturn($params, $paramName, '%' . (string)$value . '%', "{$column}::text NOT ILIKE :{$paramName}"),
                'startswith' => $this->bindAndReturn($params, $paramName, (string)$value . '%', "{$column}::text ILIKE :{$paramName}"),
                'endswith' => $this->bindAndReturn($params, $paramName, '%' . (string)$value, "{$column}::text ILIKE :{$paramName}"),
                default => throw new RuntimeException('Unsupported filter operator: ' . $operator),
            };
        }

        $segments = [];
        $logical = null;
        foreach ($expr as $part) {
            if (is_string($part) && in_array(strtolower($part), ['and', 'or'], true)) {
                $logical = strtoupper($part);
                continue;
            }

            $partSql = $this->parseFilterExpression($part, $allowedColumns, $params, $paramIndex);
            if ($partSql === '') {
                continue;
            }

            if ($segments !== []) {
                $segments[] = $logical ?? 'AND';
            }
            $segments[] = '(' . $partSql . ')';
            $logical = null;
        }

        return implode(' ', $segments);
    }

    private function buildOrderSql(mixed $sort, array $allowedColumns): string
    {
        if (!is_array($sort) || $sort === []) {
            return '';
        }

        $parts = [];
        foreach ($sort as $item) {
            if (!is_array($item)) {
                continue;
            }

            $selector = $item['selector'] ?? null;
            if (!is_string($selector) || !in_array($selector, $allowedColumns, true)) {
                continue;
            }

            $parts[] = $this->quoteIdentifier($selector) . (!empty($item['desc']) ? ' DESC' : ' ASC');
        }

        return $parts ? ' ORDER BY ' . implode(', ', $parts) : '';
    }

    private function buildTotalSummary(string $from, string $whereSql, array $params, array $summaryDefs, array $allowedColumns): array
    {
        if ($summaryDefs === []) {
            return [];
        }

        $selects = [];
        foreach ($summaryDefs as $idx => $summaryDef) {
            if (!is_array($summaryDef)) {
                $selects[] = 'NULL AS s' . $idx;
                continue;
            }

            $type = strtolower((string)($summaryDef['summaryType'] ?? ''));
            $selector = (string)($summaryDef['selector'] ?? '');
            if (!in_array($selector, $allowedColumns, true)) {
                $selects[] = 'NULL AS s' . $idx;
                continue;
            }

            $column = $this->quoteIdentifier($selector);
            $selects[] = match ($type) {
                'sum' => "SUM({$column}) AS s{$idx}",
                'avg' => "AVG({$column}) AS s{$idx}",
                'min' => "MIN({$column}) AS s{$idx}",
                'max' => "MAX({$column}) AS s{$idx}",
                'count' => "COUNT({$column}) AS s{$idx}",
                default => "NULL AS s{$idx}",
            };
        }

        $summaryRows = $this->dbx->select(
            'SELECT ' . implode(', ', $selects) . " FROM {$from}{$whereSql}",
            $this->normalizeParams($params),
            $this->conid
        );

        $row = $summaryRows[0] ?? [];
        $results = [];
        foreach (array_keys($summaryDefs) as $idx) {
            $results[] = $row['s' . $idx] ?? null;
        }

        return $results;
    }

    private function introspectColumns(string $schema, string $sourceName): array
    {
        $rows = $this->dbx->select(
            'SELECT column_name
             FROM information_schema.columns
             WHERE table_schema = :schema AND table_name = :table
             ORDER BY ordinal_position',
            ['schema' => $schema, 'table' => $sourceName],
            $this->conid
        );

        $columns = array_map(static fn(array $row): string => (string)$row['column_name'], $rows);
        if ($columns === []) {
            throw new RuntimeException('No columns found for configured source.');
        }

        return $columns;
    }

    private function normalizeParams(array $params): array
    {
        // Keep placeholders as :name in SQL, pass associative array as name => value.
        // Example:
        //   SQL: ... WHERE id = :id
        //   Params: ['id' => 42]
        $normalized = [];
        foreach ($params as $key => $value) {
            $normalized[ltrim((string)$key, ':')] = $value;
        }
        return $normalized;
    }

    private function decodeJsonValue(mixed $value): mixed
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        $decoded = json_decode($value, true);
        return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
    }

    private function logDebug(string $gridId, string $sql, array $params, int $durationMs, int $totalCount): void
    {
        if (env('GRID_DEBUG_LOG', '1') !== '1') {
            return;
        }

        error_log(sprintf(
            '[grid:%s] duration=%dms total=%d sql=%s params=%s',
            $gridId,
            $durationMs,
            $totalCount,
            $sql,
            json_encode($this->normalizeParams($params), JSON_UNESCAPED_SLASHES)
        ));
    }

    private function applyLikeTransform(string $operation, string $value): string
    {
        return match (strtolower($operation)) {
            'startswith' => $value . '%',
            'endswith' => '%' . $value,
            default => '%' . $value . '%',
        };
    }

    private function bindAndReturn(array &$params, string $name, mixed $value, string $expression): string
    {
        $params[$name] = $value;
        return $expression;
    }

    private function quoteIdentifier(string $identifier): string
    {
        $this->assertSafeIdentifier($identifier);
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    private function assertSafeIdentifier(string $value): void
    {
        if (!preg_match('/^[a-zA-Z_][a-zA-Z0-9_]*$/', $value)) {
            throw new RuntimeException('Unsafe identifier encountered.');
        }
    }
}
