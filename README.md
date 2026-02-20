KRONE
=====

Generic DevExtreme Grid (jQuery) + PHP + Postgres
--------------------------------------------------

### What is included
- `app/modules/grid.php`: generic page that only renders a DevExtreme DataGrid.
- `app/api/grid-data.php`: **single endpoint** for both:
  - `op=config` => metadata (columns, key field, page size)
  - `op=load` => rows + server-side operations (paging, sorting, filtering, search, total summary)
- `app/src/GridService.php`: safe query generation using metadata from Postgres.
- `app/src/bootstrap.php`: JSON/env helpers + shared `\dp\Data`/`conid` accessors.
- `app/sql/schema.sql`: metadata + sample source table.

### DB usage pattern (aligned with your format)
Grid code uses your style:

```php
private \dp\Data $dbx;

$rows = $this->dbx->select(
    'SELECT ... WHERE id = :id',
    ['id' => $id],
    $this->conid
);
```

### Where grid rows come from
1. Frontend calls `grid-data.php?op=config&id=...` once to get columns and defaults.
2. DevExtreme then calls `CustomStore.load()` whenever it needs rows.
3. `CustomStore.load()` calls `grid-data.php?op=load&id=...&skip=...&take=...`.
4. `GridService::loadData()` runs SQL SELECT against the configured table/view and returns:
   - `data` (array of row objects)
   - `totalCount`
   - `summary` (if requested)

### Run locally (built-in PHP server)
1. Ensure your app bootstrap provides one of these before endpoint execution:
   - `$GLOBALS['dbx'] = <\dp\Data instance>;`
   - **or** `$GLOBALS['dbx_factory'] = fn() => <\dp\Data instance>;`
2. Optional environment variables:
   - `DB_CONID` (default `default`)
   - `GRID_DEBUG_LOG=1`
3. Execute `app/sql/schema.sql` against Postgres.
4. Start server from repo root:
   ```bash
   php -S 127.0.0.1:8000
   ```
5. Open:
   - `http://127.0.0.1:8000/app/modules/grid.php?id=customers`

### Notes
- Table/view name comes from `grid_sources`, never directly from user input.
- Columns are whitelisted through `allowed_columns` (or introspected if null).
- Filtering/sorting only allow configured columns.
- Current version is read-only.
