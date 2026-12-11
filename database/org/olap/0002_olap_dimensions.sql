-- OLAP module, migration 0002: the conformed dimensions.
-- Dimensions are small tables (not views) so their integer surrogate keys survive refreshes.
-- olap.refresh_dimensions() adds new members and updates changed attributes. It never deletes.

-- ------------------------------------------------------------------ time (generated, 1 Jan 2020 to 31 Dec 2040)

CREATE TABLE IF NOT EXISTS olap.dim_time (
  date_key       integer PRIMARY KEY,
  full_date      date NOT NULL UNIQUE,
  year           integer NOT NULL,
  quarter_no     smallint NOT NULL,
  year_quarter   text NOT NULL,
  quarter_label  text NOT NULL,
  month_no       smallint NOT NULL,
  month_name     text NOT NULL,
  year_month     text NOT NULL,
  month_label    text NOT NULL,
  iso_year       integer NOT NULL,
  iso_week       smallint NOT NULL,
  year_week      text NOT NULL,
  week_label     text NOT NULL,
  week_start     date NOT NULL,
  day_of_month   smallint NOT NULL,
  weekday_no     smallint NOT NULL,   -- 1 = Monday ... 7 = Sunday
  weekday_name   text NOT NULL,
  is_weekend     boolean NOT NULL,
  is_month_end   boolean NOT NULL,
  is_payday      boolean NOT NULL,    -- the 15th and the last day of the month
  day_label      text NOT NULL        -- DD Mon YYYY
);

-- Month and weekday names are written out so the result never depends on the server's locale.
INSERT INTO olap.dim_time
SELECT to_char(g.d, 'YYYYMMDD')::integer,
       g.d,
       EXTRACT(year FROM g.d)::integer,
       EXTRACT(quarter FROM g.d)::smallint,
       EXTRACT(year FROM g.d)::integer || '-Q' || EXTRACT(quarter FROM g.d)::integer,
       'Q' || EXTRACT(quarter FROM g.d)::integer || ' ' || EXTRACT(year FROM g.d)::integer,
       EXTRACT(month FROM g.d)::smallint,
       (ARRAY['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'])[EXTRACT(month FROM g.d)::integer],
       to_char(g.d, 'YYYY-MM'),
       (ARRAY['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'])[EXTRACT(month FROM g.d)::integer]
         || ' ' || EXTRACT(year FROM g.d)::integer,
       EXTRACT(isoyear FROM g.d)::integer,
       EXTRACT(week FROM g.d)::smallint,
       EXTRACT(isoyear FROM g.d)::integer || '-W' || lpad(EXTRACT(week FROM g.d)::integer::text, 2, '0'),
       'W' || lpad(EXTRACT(week FROM g.d)::integer::text, 2, '0') || ' ' || EXTRACT(isoyear FROM g.d)::integer,
       g.d - (EXTRACT(isodow FROM g.d)::integer - 1),
       EXTRACT(day FROM g.d)::smallint,
       EXTRACT(isodow FROM g.d)::smallint,
       (ARRAY['Mon','Tue','Wed','Thu','Fri','Sat','Sun'])[EXTRACT(isodow FROM g.d)::integer],
       EXTRACT(isodow FROM g.d) IN (6, 7),
       EXTRACT(day FROM g.d + 1) = 1,
       EXTRACT(day FROM g.d) = 15 OR EXTRACT(day FROM g.d + 1) = 1,
       lpad(EXTRACT(day FROM g.d)::integer::text, 2, '0') || ' '
         || (ARRAY['Jan','Feb','Mar','Apr','May','Jun','Jul','Aug','Sep','Oct','Nov','Dec'])[EXTRACT(month FROM g.d)::integer]
         || ' ' || EXTRACT(year FROM g.d)::integer
FROM generate_series(timestamp '2020-01-01', timestamp '2040-12-31', interval '1 day') AS gs(ts)
CROSS JOIN LATERAL (SELECT gs.ts::date AS d) AS g
ON CONFLICT (date_key) DO NOTHING;

-- ------------------------------------------------------------------ time of day (generated)

CREATE TABLE IF NOT EXISTS olap.dim_time_of_day (
  hour_key      smallint PRIMARY KEY CHECK (hour_key BETWEEN 0 AND 23),
  hour_label    text NOT NULL,
  daypart       text NOT NULL,
  daypart_sort  smallint NOT NULL
);

INSERT INTO olap.dim_time_of_day
SELECT h,
       lpad(h::text, 2, '0') || ':00',
       CASE WHEN h BETWEEN 5 AND 11 THEN 'Morning'
            WHEN h BETWEEN 12 AND 17 THEN 'Afternoon'
            WHEN h BETWEEN 18 AND 21 THEN 'Evening'
            ELSE 'Night' END,
       CASE WHEN h BETWEEN 5 AND 11 THEN 1
            WHEN h BETWEEN 12 AND 17 THEN 2
            WHEN h BETWEEN 18 AND 21 THEN 3
            ELSE 4 END
FROM generate_series(0, 23) AS g(h)
ON CONFLICT (hour_key) DO NOTHING;

-- ------------------------------------------------------------------ channel and payment method (static)

CREATE TABLE IF NOT EXISTS olap.dim_channel (
  channel_key   smallint PRIMARY KEY,
  channel       text NOT NULL UNIQUE,
  channel_label text NOT NULL
);
INSERT INTO olap.dim_channel (channel_key, channel, channel_label) VALUES
  (1, 'online', 'Online'),
  (2, 'pos', 'POS'),
  (3, 'staff', 'Staff-entered')
ON CONFLICT (channel_key) DO NOTHING;

CREATE TABLE IF NOT EXISTS olap.dim_payment_method (
  payment_method_key smallint PRIMARY KEY,
  method             text NOT NULL UNIQUE,
  method_label       text NOT NULL
);
INSERT INTO olap.dim_payment_method (payment_method_key, method, method_label) VALUES
  (1, 'cash', 'Cash'),
  (2, 'gcash', 'GCash'),
  (3, 'maya', 'Maya'),
  (4, 'card', 'Card'),
  (5, 'bank_transfer', 'Bank transfer'),
  (6, 'cod', 'Cash on delivery')
ON CONFLICT (payment_method_key) DO NOTHING;

-- ------------------------------------------------------------------ product (one row per variant)

CREATE TABLE IF NOT EXISTS olap.dim_product (
  product_key      integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  variant_id       uuid NOT NULL UNIQUE,
  product_id       uuid NOT NULL,
  product_line_key text NOT NULL,
  product_line     text NOT NULL,
  department_key   text NOT NULL,
  department       text NOT NULL,
  category_key     text NOT NULL,
  category         text NOT NULL,
  product          text NOT NULL,
  variant          text NOT NULL,
  variant_label    text NOT NULL,
  sku              text NOT NULL,
  brand_key        text NOT NULL,
  brand            text NOT NULL,
  product_status   text NOT NULL,
  variant_status   text NOT NULL
);

-- ------------------------------------------------------------------ location (one row per branch)

CREATE TABLE IF NOT EXISTS olap.dim_location (
  location_key  integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  branch_id     uuid NOT NULL UNIQUE,
  branch_code   text NOT NULL,
  branch        text NOT NULL,
  branch_kind   text NOT NULL,
  region_key    text NOT NULL,
  region        text NOT NULL,
  city_key      text NOT NULL,
  city          text NOT NULL,
  province      text,
  branch_status text NOT NULL
);

-- ------------------------------------------------------------------ customer (one row per customer, plus Walk-in at key 0)

CREATE TABLE IF NOT EXISTS olap.dim_customer (
  customer_key    integer PRIMARY KEY GENERATED BY DEFAULT AS IDENTITY (START WITH 1),
  customer_id     uuid UNIQUE,
  customer        text NOT NULL,
  customer_type   text NOT NULL,
  tier            text NOT NULL,
  segment         text NOT NULL,
  customer_status text NOT NULL
);
INSERT INTO olap.dim_customer (customer_key, customer_id, customer, customer_type, tier, segment, customer_status)
OVERRIDING SYSTEM VALUE
VALUES (0, NULL, 'Walk-in member', 'Walk-in', 'Walk-in', 'Walk-in', 'active')
ON CONFLICT (customer_key) DO NOTHING;

-- ------------------------------------------------------------------ supplier

CREATE TABLE IF NOT EXISTS olap.dim_supplier (
  supplier_key    integer GENERATED BY DEFAULT AS IDENTITY PRIMARY KEY,
  supplier_id     uuid NOT NULL UNIQUE,
  supplier        text NOT NULL,
  supplier_status text NOT NULL
);

-- ------------------------------------------------------------------ refresh of the table dimensions

CREATE OR REPLACE FUNCTION olap.refresh_dimensions() RETURNS void
LANGUAGE plpgsql
SET search_path = olap, public, pg_temp
AS $$
BEGIN
  -- Product: Department is the top-level category, Category the second level.
  -- A product in a top-level category gets the Category '(No sub-category)'; a product with no category gets '(Uncategorized)'.
  INSERT INTO olap.dim_product
    (variant_id, product_id, product_line_key, product_line, department_key, department, category_key, category,
     product, variant, variant_label, sku, brand_key, brand, product_status, variant_status)
  SELECT v.id,
         p.id,
         COALESCE(oi.slug, 'unknown'),
         COALESCE(oi.name, 'Unnamed organization'),
         COALESCE(dept.id::text, 'none'),
         COALESCE(dept.name, '(Uncategorized)'),
         CASE WHEN c.id IS NULL THEN 'none'
              WHEN c.parent_id IS NOT NULL THEN c.id::text
              ELSE c.id::text || ':general' END,
         CASE WHEN c.id IS NULL THEN '(Uncategorized)'
              WHEN c.parent_id IS NOT NULL THEN c.name
              ELSE '(No sub-category)' END,
         p.name,
         v.name,
         p.name || ' (' || v.name || ')',
         v.sku,
         COALESCE(b.id::text, 'none'),
         COALESCE(b.name, '(No brand)'),
         p.status,
         v.status
  FROM product_variants v
  JOIN products p ON p.id = v.product_id
  LEFT JOIN categories c ON c.id = p.category_id
  LEFT JOIN categories dept ON dept.id = COALESCE(c.parent_id, c.id)
  LEFT JOIN brands b ON b.id = p.brand_id
  LEFT JOIN olap.org_info oi ON true
  ON CONFLICT (variant_id) DO UPDATE SET
    product_id = EXCLUDED.product_id,
    product_line_key = EXCLUDED.product_line_key,
    product_line = EXCLUDED.product_line,
    department_key = EXCLUDED.department_key,
    department = EXCLUDED.department,
    category_key = EXCLUDED.category_key,
    category = EXCLUDED.category,
    product = EXCLUDED.product,
    variant = EXCLUDED.variant,
    variant_label = EXCLUDED.variant_label,
    sku = EXCLUDED.sku,
    brand_key = EXCLUDED.brand_key,
    brand = EXCLUDED.brand,
    product_status = EXCLUDED.product_status,
    variant_status = EXCLUDED.variant_status;

  -- Location: geography comes from columns on branches when they exist (change request CR-1), otherwise from olap.branch_geo.
  INSERT INTO olap.dim_location
    (branch_id, branch_code, branch, branch_kind, region_key, region, city_key, city, province, branch_status)
  SELECT br.id,
         br.code,
         br.name,
         br.kind,
         COALESCE(NULLIF(to_jsonb(br) ->> 'region', ''), g.region, 'Unassigned'),
         COALESCE(NULLIF(to_jsonb(br) ->> 'region', ''), g.region, 'Unassigned'),
         COALESCE(NULLIF(to_jsonb(br) ->> 'region', ''), g.region, 'Unassigned') || ' / '
           || COALESCE(NULLIF(to_jsonb(br) ->> 'city', ''), g.city, 'Unassigned'),
         COALESCE(NULLIF(to_jsonb(br) ->> 'city', ''), g.city, 'Unassigned'),
         COALESCE(NULLIF(to_jsonb(br) ->> 'province', ''), g.province),
         br.status
  FROM branches br
  LEFT JOIN olap.branch_geo g ON g.branch_id = br.id
  ON CONFLICT (branch_id) DO UPDATE SET
    branch_code = EXCLUDED.branch_code,
    branch = EXCLUDED.branch,
    branch_kind = EXCLUDED.branch_kind,
    region_key = EXCLUDED.region_key,
    region = EXCLUDED.region,
    city_key = EXCLUDED.city_key,
    city = EXCLUDED.city,
    province = EXCLUDED.province,
    branch_status = EXCLUDED.branch_status;

  -- Customer: segment reads a segment column when the foundation adds one (CR-3); until then it equals the tier.
  INSERT INTO olap.dim_customer (customer_id, customer, customer_type, tier, segment, customer_status)
  SELECT c.id,
         c.full_name,
         COALESCE(NULLIF(c.customer_type, ''), 'Unspecified'),
         COALESCE(NULLIF(c.tier, ''), 'Unspecified'),
         COALESCE(NULLIF(to_jsonb(c) ->> 'segment', ''), NULLIF(c.tier, ''), 'Unspecified'),
         c.status
  FROM customers c
  ON CONFLICT (customer_id) DO UPDATE SET
    customer = EXCLUDED.customer,
    customer_type = EXCLUDED.customer_type,
    tier = EXCLUDED.tier,
    segment = EXCLUDED.segment,
    customer_status = EXCLUDED.customer_status;

  INSERT INTO olap.dim_supplier (supplier_id, supplier, supplier_status)
  SELECT s.id, s.name, s.status
  FROM suppliers s
  ON CONFLICT (supplier_id) DO UPDATE SET
    supplier = EXCLUDED.supplier,
    supplier_status = EXCLUDED.supplier_status;
END;
$$;
