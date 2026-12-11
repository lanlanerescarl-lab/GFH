-- OLAP module, migration 0003: fact_sales (Core).
-- Grain: one sold line (POS completed and needs_review, plus non-cancelled online and staff orders).
-- Built on the foundation's sales_line_facts view, so line date, channel, quantity, net amount, cost and
-- has_cost are exactly the values org_contract.daily_sales uses. Nothing about net or cost is recomputed here.
--
-- Decomposition of a line (VAT-inclusive amounts), with sh = line_total / header subtotal:
--   gross_amount    = qty * unit_price
--   discount_amount = line discount + header discount_total * sh
--   net_sales       = sales_line_facts.line_net            (excluding VAT, fees excluded, not rounded)
--   vat_amount      = gross_amount - discount_amount - net_sales
-- This assumes subtotal = SUM(line_total) and discount_total is the order-level discount (change request CR-7).
-- The materialized view starts empty; olap.refresh_all() fills it.

CREATE MATERIALIZED VIEW IF NOT EXISTS olap.fact_sales AS
WITH lines AS (
  SELECT f.channel,
         CASE WHEN f.channel = 'pos' THEN 'pos' ELSE 'order' END AS sale_source,
         f.line_id,
         f.sale_id,
         f.sale_date,
         f.variant_id,
         f.qty,
         f.line_net,
         f.line_cost,
         f.has_cost,
         COALESCE(ps.receipt_number, o.order_number) AS document_no,
         COALESCE(ps.sold_at, o.placed_at) AS happened_at,
         COALESCE(ps.branch_id, o.pickup_branch_id, o.ship_from_branch_id) AS branch_id,
         COALESCE(ps.customer_id, o.customer_id) AS customer_id,
         COALESCE(pl.unit_price, ol.unit_price) AS unit_price,
         COALESCE(pl.discount, ol.discount) AS line_discount,
         COALESCE(pl.line_total, ol.line_total) AS line_total,
         COALESCE(ps.subtotal, o.subtotal) AS header_subtotal,
         COALESCE(ps.discount_total, o.discount_total) AS header_discount,
         COALESCE(ps.status = 'needs_review', false) AS is_needs_review
  FROM sales_line_facts f
  LEFT JOIN pos_sale_lines pl ON f.channel = 'pos' AND pl.id = f.line_id
  LEFT JOIN pos_sales ps ON ps.id = pl.pos_sale_id
  LEFT JOIN order_lines ol ON f.channel <> 'pos' AND ol.id = f.line_id
  LEFT JOIN orders o ON o.id = ol.order_id
)
SELECT x.sale_source,
       x.line_id,
       x.sale_id AS order_id,
       x.document_no,
       to_char(x.sale_date, 'YYYYMMDD')::integer AS date_key,
       EXTRACT(hour FROM x.happened_at AT TIME ZONE 'Asia/Manila')::smallint AS hour_key,
       dp.product_key,
       dl.location_key,
       COALESCE(dc.customer_key, 0) AS customer_key,
       dch.channel_key,
       x.qty AS quantity,
       x.qty * x.unit_price AS gross_amount,
       x.line_discount
         + CASE WHEN x.header_subtotal = 0 THEN 0::numeric
                ELSE x.header_discount * x.line_total / x.header_subtotal END AS discount_amount,
       (x.qty * x.unit_price)
         - (x.line_discount
            + CASE WHEN x.header_subtotal = 0 THEN 0::numeric
                   ELSE x.header_discount * x.line_total / x.header_subtotal END)
         - x.line_net AS vat_amount,
       x.line_net AS net_sales,
       CASE WHEN x.has_cost THEN x.line_cost END AS cost_amount,
       CASE WHEN x.has_cost THEN x.line_net - x.line_cost END AS gross_profit,
       x.has_cost,
       x.is_needs_review
FROM lines x
JOIN olap.dim_product dp ON dp.variant_id = x.variant_id
JOIN olap.dim_location dl ON dl.branch_id = x.branch_id
JOIN olap.dim_channel dch ON dch.channel = x.channel
LEFT JOIN olap.dim_customer dc ON dc.customer_id = x.customer_id
WITH NO DATA;

-- Unique index: lets the view be refreshed concurrently. Then one index per key column.
CREATE UNIQUE INDEX IF NOT EXISTS fact_sales_grain ON olap.fact_sales (sale_source, line_id);
CREATE INDEX IF NOT EXISTS fact_sales_date ON olap.fact_sales (date_key);
CREATE INDEX IF NOT EXISTS fact_sales_hour ON olap.fact_sales (hour_key);
CREATE INDEX IF NOT EXISTS fact_sales_product ON olap.fact_sales (product_key);
CREATE INDEX IF NOT EXISTS fact_sales_location ON olap.fact_sales (location_key);
CREATE INDEX IF NOT EXISTS fact_sales_customer ON olap.fact_sales (customer_key);
CREATE INDEX IF NOT EXISTS fact_sales_channel ON olap.fact_sales (channel_key);
CREATE INDEX IF NOT EXISTS fact_sales_order ON olap.fact_sales (order_id);
