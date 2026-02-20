-- Metadata table used by the generic grid endpoints.
CREATE TABLE IF NOT EXISTS grid_sources (
    id TEXT PRIMARY KEY,
    source_schema TEXT NOT NULL DEFAULT 'public',
    source_name TEXT NOT NULL,
    key_field TEXT NOT NULL DEFAULT 'id',
    allowed_columns JSONB,
    default_sort JSONB,
    page_size INTEGER NOT NULL DEFAULT 50,
    is_active BOOLEAN NOT NULL DEFAULT true,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

-- Optional example data source.
CREATE TABLE IF NOT EXISTS customers (
    id BIGSERIAL PRIMARY KEY,
    customer_code TEXT NOT NULL,
    full_name TEXT NOT NULL,
    city TEXT,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

INSERT INTO customers (customer_code, full_name, city)
VALUES
    ('C001', 'Ada Lovelace', 'London'),
    ('C002', 'Grace Hopper', 'New York'),
    ('C003', 'Katherine Johnson', 'White Sulphur Springs')
ON CONFLICT DO NOTHING;

INSERT INTO grid_sources (id, source_schema, source_name, key_field, allowed_columns, default_sort, page_size, is_active)
VALUES (
    'customers',
    'public',
    'customers',
    'id',
    '["id", "customer_code", "full_name", "city", "created_at"]'::jsonb,
    '[{"selector":"id","desc":false}]'::jsonb,
    50,
    true
)
ON CONFLICT (id) DO UPDATE
SET
    source_schema = EXCLUDED.source_schema,
    source_name = EXCLUDED.source_name,
    key_field = EXCLUDED.key_field,
    allowed_columns = EXCLUDED.allowed_columns,
    default_sort = EXCLUDED.default_sort,
    page_size = EXCLUDED.page_size,
    is_active = EXCLUDED.is_active,
    updated_at = NOW();
