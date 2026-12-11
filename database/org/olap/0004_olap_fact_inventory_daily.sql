-- OLAP module, migration 0004: fact_inventory_daily (Core).
-- Grain: one variant, branch and calendar day (Asia/Manila), from the pair's first stock movement up to today.
-- on_hand_qty is the running sum of the append-only ledger at the end of the day, across batches. It can be
-- negative (an oversell); negative values are kept.
-- stock_value = on_hand_qty * the variant's CURRENT average cost. This is a documented limitation: the cost that
-- applied on each past day is not stored anywhere.
-- Today's row reflects the moment of the last refresh.

CREATE MATERIALIZED VIEW IF NOT EXISTS olap.fact_inventory_daily AS
WITH pairs AS (
  SELECT m.variant_id,
         m.branch_id,
         MIN((m.occurred_at AT TIME ZONE 'Asia/Manila')::date) AS first_day
  FROM stock_movements m
  GROUP BY m.variant_id, m.branch_id
), daily AS (
  SELECT m.variant_id,
         m.branch_id,
         (m.occurred_at AT TIME ZONE 'Asia/Manila')::date AS d,
         SUM(m.quantity_delta) AS delta
  FROM stock_movements m
  GROUP BY m.variant_id, m.branch_id, (m.occurred_at AT TIME ZONE 'Asia/Manila')::date
), grid AS (
  SELECT p.variant_id, p.branch_id, g.d
  FROM pairs p
  CROSS JOIN LATERAL (
    SELECT gs.ts::date AS d
    FROM generate_series(p.first_day::timestamp,
                         (now() AT TIME ZONE 'Asia/Manila')::date::timestamp,
                         interval '1 day') AS gs(ts)
  ) g
), running AS (
  SELECT g.variant_id,
         g.branch_id,
         g.d,
         SUM(COALESCE(dl.delta, 0)) OVER (PARTITION BY g.variant_id, g.branch_id ORDER BY g.d) AS on_hand
  FROM grid g
  LEFT JOIN daily dl ON dl.variant_id = g.variant_id AND dl.branch_id = g.branch_id AND dl.d = g.d
)
SELECT to_char(r.d, 'YYYYMMDD')::integer AS date_key,
       dp.product_key,
       dl.location_key,
       r.on_hand::numeric(14,3) AS on_hand_qty,
       r.on_hand * v.avg_cost AS stock_value
FROM running r
JOIN product_variants v ON v.id = r.variant_id
JOIN olap.dim_product dp ON dp.variant_id = r.variant_id
JOIN olap.dim_location dl ON dl.branch_id = r.branch_id
WITH NO DATA;

CREATE UNIQUE INDEX IF NOT EXISTS fact_inventory_daily_grain ON olap.fact_inventory_daily (date_key, product_key, location_key);
CREATE INDEX IF NOT EXISTS fact_inventory_daily_date ON olap.fact_inventory_daily (date_key);
CREATE INDEX IF NOT EXISTS fact_inventory_daily_product ON olap.fact_inventory_daily (product_key);
CREATE INDEX IF NOT EXISTS fact_inventory_daily_location ON olap.fact_inventory_daily (location_key);
