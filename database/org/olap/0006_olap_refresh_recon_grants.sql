-- OLAP module, migration 0006: olap.refresh_all(), status and reconciliation views, grants.

-- ------------------------------------------------------------------ refresh
-- Refreshes the table dimensions, then every fact (and every extension fact in olap.refresh_registry), and records
-- the as-of time in olap.refresh_info. A fact refreshes CONCURRENTLY once it has been filled, so readers are not blocked.
-- A fact that fails is recorded as failed and the others still refresh. The function is SECURITY DEFINER (owned by the
-- migration role) so the application role can run it without any DDL right. Two refreshes never overlap.

CREATE OR REPLACE FUNCTION olap.refresh_all() RETURNS jsonb
LANGUAGE plpgsql
SECURITY DEFINER
SET search_path = olap, public, pg_temp
AS $$
DECLARE
  started   timestamptz := clock_timestamp();
  t0        timestamptz;
  obj       record;
  n         bigint;
  populated boolean;
  objects   jsonb := '[]'::jsonb;
  failed    boolean := false;
  elapsed   integer;
BEGIN
  IF NOT pg_try_advisory_xact_lock(hashtext('olap.refresh_all')) THEN
    RAISE EXCEPTION 'A refresh is already running.' USING ERRCODE = '55P03';
  END IF;

  -- Dimensions. If these fail the whole refresh fails and nothing changes, because the facts depend on them.
  t0 := clock_timestamp();
  PERFORM olap.refresh_dimensions();
  elapsed := (EXTRACT(epoch FROM clock_timestamp() - t0) * 1000)::integer;
  FOR obj IN SELECT unnest(ARRAY['dim_product', 'dim_location', 'dim_customer', 'dim_supplier']) AS name LOOP
    EXECUTE format('SELECT count(*) FROM olap.%I', obj.name) INTO n;
    INSERT INTO olap.refresh_info (object_name, kind, refreshed_at, row_count, duration_ms, status, message)
    VALUES (obj.name, 'dimension', started, n, elapsed, 'ok', NULL)
    ON CONFLICT (object_name) DO UPDATE
      SET kind = EXCLUDED.kind, refreshed_at = EXCLUDED.refreshed_at, row_count = EXCLUDED.row_count,
          duration_ms = EXCLUDED.duration_ms, status = EXCLUDED.status, message = EXCLUDED.message;
    objects := objects || jsonb_build_object('name', obj.name, 'rows', n, 'status', 'ok');
  END LOOP;

  -- Facts: the built-in ones first, then the ones extensions registered.
  FOR obj IN
    SELECT q.name
    FROM (SELECT 1 AS ord, 'fact_sales' AS name
          UNION ALL SELECT 2, 'fact_inventory_daily'
          UNION ALL SELECT 3, 'fact_purchasing'
          UNION ALL SELECT 4, 'fact_payments'
          UNION ALL SELECT 10, r.object_name FROM olap.refresh_registry r) q
    ORDER BY q.ord, q.name
  LOOP
    t0 := clock_timestamp();
    BEGIN
      SELECT m.ispopulated INTO populated
      FROM pg_matviews m
      WHERE m.schemaname = 'olap' AND m.matviewname = obj.name;
      IF NOT FOUND THEN
        RAISE EXCEPTION 'Not a materialized view in the olap schema.';
      END IF;
      IF populated THEN
        EXECUTE format('REFRESH MATERIALIZED VIEW CONCURRENTLY olap.%I', obj.name);
      ELSE
        EXECUTE format('REFRESH MATERIALIZED VIEW olap.%I', obj.name);
      END IF;
      EXECUTE format('SELECT count(*) FROM olap.%I', obj.name) INTO n;
      elapsed := (EXTRACT(epoch FROM clock_timestamp() - t0) * 1000)::integer;
      INSERT INTO olap.refresh_info (object_name, kind, refreshed_at, row_count, duration_ms, status, message)
      VALUES (obj.name, 'fact', started, n, elapsed, 'ok', NULL)
      ON CONFLICT (object_name) DO UPDATE
        SET kind = EXCLUDED.kind, refreshed_at = EXCLUDED.refreshed_at, row_count = EXCLUDED.row_count,
            duration_ms = EXCLUDED.duration_ms, status = EXCLUDED.status, message = EXCLUDED.message;
      objects := objects || jsonb_build_object('name', obj.name, 'rows', n, 'status', 'ok');
    EXCEPTION WHEN OTHERS THEN
      failed := true;
      elapsed := (EXTRACT(epoch FROM clock_timestamp() - t0) * 1000)::integer;
      INSERT INTO olap.refresh_info (object_name, kind, refreshed_at, row_count, duration_ms, status, message)
      VALUES (obj.name, 'fact', started, NULL, elapsed, 'failed', SQLERRM)
      ON CONFLICT (object_name) DO UPDATE
        SET kind = EXCLUDED.kind, refreshed_at = refresh_info.refreshed_at, row_count = refresh_info.row_count,
            duration_ms = EXCLUDED.duration_ms, status = EXCLUDED.status, message = EXCLUDED.message;
      objects := objects || jsonb_build_object('name', obj.name, 'rows', NULL, 'status', 'failed');
    END;
  END LOOP;

  elapsed := (EXTRACT(epoch FROM clock_timestamp() - started) * 1000)::integer;
  INSERT INTO olap.refresh_info (object_name, kind, refreshed_at, row_count, duration_ms, status, message)
  VALUES ('_all', 'run', started, NULL, elapsed, CASE WHEN failed THEN 'failed' ELSE 'ok' END, NULL)
  ON CONFLICT (object_name) DO UPDATE
    SET refreshed_at = EXCLUDED.refreshed_at, duration_ms = EXCLUDED.duration_ms, status = EXCLUDED.status, message = EXCLUDED.message;

  RETURN jsonb_build_object(
    'refreshed_at', started,
    'duration_ms', elapsed,
    'status', CASE WHEN failed THEN 'failed' ELSE 'ok' END,
    'objects', objects
  );
END;
$$;

-- The as-of time shown by every interface: the oldest successful refresh of the core facts.
CREATE OR REPLACE VIEW olap.v_as_of AS
SELECT MIN(refreshed_at) AS as_of,
       COUNT(*) AS objects_counted
FROM olap.refresh_info
WHERE object_name IN ('fact_sales', 'fact_inventory_daily') AND status = 'ok';

CREATE OR REPLACE VIEW olap.v_refresh_status AS
SELECT object_name, kind, refreshed_at, row_count, duration_ms, status
FROM olap.refresh_info
WHERE object_name <> '_all'
ORDER BY kind DESC, object_name;

-- ------------------------------------------------------------------ reconciliation with org_contract.daily_sales
-- One row per date. Every difference column must be 0, and unexplained_net_revenue must be 0.00.
-- daily_sales.net_revenue is built from the order header, so it includes order fees (and any header without lines),
-- while fact_sales.net_sales follows the contract's line formula, which leaves fees out. The two extra terms are
-- computed here from the operational tables, not tuned to fit:
--   fees_net                  = (total - vat) * (total - (subtotal - discount_total)) / total, for orders that have lines
--   headers_without_lines_net = total - vat, for any sale that has no lines
-- The contract view rounds each day once, so the facts are rounded once too before the two are compared.
-- is_reconciled is only meaningful right after olap.refresh_all(): daily_sales is live and the facts are a snapshot.

CREATE OR REPLACE VIEW olap.v_recon_daily AS
WITH f AS (
  SELECT t.full_date AS d,
         SUM(s.net_sales) AS net_lines,
         SUM(s.net_sales) FILTER (WHERE s.has_cost) AS costed_net,
         SUM(s.gross_profit) AS gp,
         SUM(s.cost_amount) AS cost,
         SUM(s.quantity) AS units,
         COUNT(DISTINCT s.order_id) AS orders_with_lines
  FROM olap.fact_sales s
  JOIN olap.dim_time t ON t.date_key = s.date_key
  GROUP BY t.full_date
), hdr AS (
  SELECT x.d,
         SUM(x.fees_net) AS fees_net,
         SUM(x.nol_net) AS nol_net,
         SUM(x.nol_count) AS nol_count
  FROM (
    SELECT (o.placed_at AT TIME ZONE 'Asia/Manila')::date AS d,
           CASE WHEN hl.has_lines AND o.total <> 0
                THEN (o.total - o.vat_amount) * (o.total - (o.subtotal - o.discount_total)) / o.total
                ELSE 0::numeric END AS fees_net,
           CASE WHEN hl.has_lines THEN 0::numeric ELSE o.total - o.vat_amount END AS nol_net,
           CASE WHEN hl.has_lines THEN 0 ELSE 1 END AS nol_count
    FROM orders o
    CROSS JOIN LATERAL (SELECT EXISTS (SELECT 1 FROM order_lines l WHERE l.order_id = o.id) AS has_lines) hl
    WHERE o.cancelled_at IS NULL
    UNION ALL
    SELECT (s.sold_at AT TIME ZONE 'Asia/Manila')::date,
           0::numeric,
           CASE WHEN hl.has_lines THEN 0::numeric ELSE s.total - s.vat_amount END,
           CASE WHEN hl.has_lines THEN 0 ELSE 1 END
    FROM pos_sales s
    CROSS JOIN LATERAL (SELECT EXISTS (SELECT 1 FROM pos_sale_lines l WHERE l.pos_sale_id = s.id) AS has_lines) hl
    WHERE s.status IN ('completed', 'needs_review')
  ) x
  GROUP BY x.d
), joined AS (
  SELECT COALESCE(c."date", f.d, hdr.d) AS d,
         c.net_revenue AS contract_net_revenue,
         c.gross_profit AS contract_gross_profit,
         c.cost AS contract_cost,
         c.units AS contract_units,
         c.orders AS contract_orders,
         c.cost_complete_pct AS contract_cost_complete_pct,
         COALESCE(f.net_lines, 0) AS net_lines,
         COALESCE(hdr.fees_net, 0) AS fees_net,
         COALESCE(hdr.nol_net, 0) AS nol_net,
         COALESCE(f.gp, 0) AS fact_gp,
         COALESCE(f.cost, 0) AS fact_cost,
         COALESCE(f.units, 0) AS fact_units,
         COALESCE(f.orders_with_lines, 0) + COALESCE(hdr.nol_count, 0) AS fact_orders,
         CASE WHEN COALESCE(f.net_lines, 0) = 0 THEN NULL
              ELSE ROUND(100 * COALESCE(f.costed_net, 0) / f.net_lines, 2) END AS fact_cost_complete_pct
  FROM org_contract.daily_sales c
  FULL JOIN f ON f.d = c."date"
  FULL JOIN hdr ON hdr.d = COALESCE(c."date", f.d)
)
SELECT j.d AS "date",
       COALESCE(j.contract_net_revenue, 0) AS contract_net_revenue,
       ROUND(j.net_lines, 2) AS net_sales_lines,
       ROUND(j.fees_net, 2) AS fees_net,
       ROUND(j.nol_net, 2) AS headers_without_lines_net,
       COALESCE(j.contract_net_revenue, 0) - ROUND(j.net_lines + j.fees_net + j.nol_net, 2) AS unexplained_net_revenue,
       COALESCE(j.contract_gross_profit, 0) AS contract_gross_profit,
       ROUND(j.fact_gp, 2) AS fact_gross_profit,
       COALESCE(j.contract_gross_profit, 0) - ROUND(j.fact_gp, 2) AS gross_profit_diff,
       COALESCE(j.contract_cost, 0) AS contract_cost,
       ROUND(j.fact_cost, 2) AS fact_cost,
       COALESCE(j.contract_cost, 0) - ROUND(j.fact_cost, 2) AS cost_diff,
       COALESCE(j.contract_units, 0) AS contract_units,
       j.fact_units,
       COALESCE(j.contract_units, 0) - j.fact_units AS units_diff,
       COALESCE(j.contract_orders, 0) AS contract_orders,
       j.fact_orders,
       COALESCE(j.contract_orders, 0) - j.fact_orders AS orders_diff,
       j.contract_cost_complete_pct,
       j.fact_cost_complete_pct,
       (COALESCE(j.contract_net_revenue, 0) - ROUND(j.net_lines + j.fees_net + j.nol_net, 2) = 0
        AND COALESCE(j.contract_gross_profit, 0) - ROUND(j.fact_gp, 2) = 0
        AND COALESCE(j.contract_cost, 0) - ROUND(j.fact_cost, 2) = 0
        AND COALESCE(j.contract_units, 0) = j.fact_units
        AND COALESCE(j.contract_orders, 0) = j.fact_orders
        AND j.contract_cost_complete_pct IS NOT DISTINCT FROM j.fact_cost_complete_pct) AS is_reconciled
FROM joined j
ORDER BY j.d;

-- ------------------------------------------------------------------ grants
-- Applied only to roles that exist. gfh_reader and gfh_app get SELECT on the olap schema and nothing else;
-- gfh_app may also run olap.refresh_all(). Call olap.apply_grants() again after the roles are created.

CREATE OR REPLACE FUNCTION olap.apply_grants() RETURNS void
LANGUAGE plpgsql
AS $$
DECLARE
  r text;
BEGIN
  REVOKE ALL ON FUNCTION olap.refresh_all() FROM PUBLIC;
  REVOKE ALL ON FUNCTION olap.refresh_dimensions() FROM PUBLIC;
  FOREACH r IN ARRAY ARRAY['gfh_reader', 'gfh_app'] LOOP
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = r) THEN
      EXECUTE format('GRANT USAGE ON SCHEMA olap TO %I', r);
      EXECUTE format('GRANT SELECT ON ALL TABLES IN SCHEMA olap TO %I', r);
      EXECUTE format('ALTER DEFAULT PRIVILEGES IN SCHEMA olap GRANT SELECT ON TABLES TO %I', r);
    END IF;
  END LOOP;
  IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'gfh_app') THEN
    GRANT EXECUTE ON FUNCTION olap.refresh_all() TO gfh_app;
  END IF;
END;
$$;

SELECT olap.apply_grants();

-- Fill the facts for the first time (an empty database gives empty facts).
SELECT olap.refresh_all();
