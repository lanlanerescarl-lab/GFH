-- OLAP module, migration 0005: fact_purchasing and fact_payments (Stretch).

-- ------------------------------------------------------------------ fact_purchasing
-- Grain: one stock receipt of a purchase line (a 'receipt' movement that belongs to a purchase order).
-- convert_in, adjustments and receipts with no purchase reference are not purchases and are left out.
-- The movement is tied to its purchase line (change request CR-6):
--   preferred: reference_type = 'purchase_order_line' and reference_id = the line id
--   fallback:  reference_type = 'purchase_order' and reference_id = the order id, used only when the order has
--              exactly one line for that variant
-- Receipts that cannot be tied to a line are not in the fact and are listed in olap.v_purchasing_unmatched.
-- qty_received is the accepted quantity that went into stock (the movement). The line's rejected total is placed on
-- its LATEST receipt (0 on earlier ones), because rejections have no date of their own.

CREATE MATERIALIZED VIEW IF NOT EXISTS olap.fact_purchasing AS
WITH r AS (
  SELECT m.id AS receipt_id,
         m.occurred_at,
         m.branch_id,
         m.variant_id,
         m.quantity_delta,
         m.unit_cost,
         COALESCE(d.id, f.id) AS line_id
  FROM stock_movements m
  LEFT JOIN purchase_order_lines d
         ON m.reference_type = 'purchase_order_line' AND d.id = m.reference_id
  LEFT JOIN LATERAL (
         SELECT (array_agg(pol.id))[1] AS id
         FROM purchase_order_lines pol
         WHERE m.reference_type = 'purchase_order'
           AND pol.purchase_order_id = m.reference_id
           AND pol.variant_id = m.variant_id
         HAVING count(*) = 1
       ) f ON true
  WHERE m.movement_type = 'receipt'
    AND m.reference_type IN ('purchase_order_line', 'purchase_order')
), matched AS (
  SELECT r.*,
         pol.purchase_order_id,
         pol.qty_rejected AS line_rejected,
         pol.unit_cost AS line_unit_cost,
         row_number() OVER (PARTITION BY r.line_id ORDER BY r.occurred_at DESC, r.receipt_id DESC) AS recency
  FROM r
  JOIN purchase_order_lines pol ON pol.id = r.line_id
)
SELECT x.receipt_id,
       po.po_number,
       to_char((x.occurred_at AT TIME ZONE 'Asia/Manila')::date, 'YYYYMMDD')::integer AS date_key,
       dp.product_key,
       dl.location_key,
       ds.supplier_key,
       x.quantity_delta AS qty_received,
       (CASE WHEN x.recency = 1 THEN x.line_rejected ELSE 0 END)::numeric(12,3) AS qty_rejected,
       x.quantity_delta * COALESCE(x.unit_cost, x.line_unit_cost) AS purchase_cost
FROM matched x
JOIN purchase_orders po ON po.id = x.purchase_order_id
JOIN olap.dim_product dp ON dp.variant_id = x.variant_id
JOIN olap.dim_location dl ON dl.branch_id = x.branch_id
JOIN olap.dim_supplier ds ON ds.supplier_id = po.supplier_id
WITH NO DATA;

CREATE UNIQUE INDEX IF NOT EXISTS fact_purchasing_grain ON olap.fact_purchasing (receipt_id);
CREATE INDEX IF NOT EXISTS fact_purchasing_date ON olap.fact_purchasing (date_key);
CREATE INDEX IF NOT EXISTS fact_purchasing_product ON olap.fact_purchasing (product_key);
CREATE INDEX IF NOT EXISTS fact_purchasing_location ON olap.fact_purchasing (location_key);
CREATE INDEX IF NOT EXISTS fact_purchasing_supplier ON olap.fact_purchasing (supplier_key);

-- Receipts that look like purchases but could not be tied to exactly one purchase line (a data-quality list).
CREATE OR REPLACE VIEW olap.v_purchasing_unmatched AS
SELECT m.id AS movement_id,
       m.occurred_at,
       m.branch_id,
       m.variant_id,
       m.quantity_delta,
       m.reference_type,
       m.reference_id
FROM stock_movements m
WHERE m.movement_type = 'receipt'
  AND m.reference_type IN ('purchase_order_line', 'purchase_order')
  AND NOT EXISTS (SELECT 1 FROM olap.fact_purchasing f WHERE f.receipt_id = m.id);

-- ------------------------------------------------------------------ fact_payments
-- Grain: one recorded payment (status 'recorded'). Dated by the payment, not by the sale (cash basis).
-- is_on_cancelled_sale marks money held against a cancelled order or a voided POS sale.
-- Payments are not expected to equal net sales: they are VAT-inclusive, include deposits and cash on delivery.

CREATE MATERIALIZED VIEW IF NOT EXISTS olap.fact_payments AS
SELECT p.id AS payment_id,
       to_char((p.paid_at AT TIME ZONE 'Asia/Manila')::date, 'YYYYMMDD')::integer AS date_key,
       EXTRACT(hour FROM p.paid_at AT TIME ZONE 'Asia/Manila')::smallint AS hour_key,
       dl.location_key,
       dch.channel_key,
       dpm.payment_method_key,
       p.amount,
       (o.cancelled_at IS NOT NULL OR s.status = 'voided') AS is_on_cancelled_sale
FROM payments p
LEFT JOIN orders o ON o.id = p.order_id
LEFT JOIN pos_sales s ON s.id = p.pos_sale_id
JOIN olap.dim_location dl ON dl.branch_id = COALESCE(s.branch_id, o.pickup_branch_id, o.ship_from_branch_id)
JOIN olap.dim_channel dch ON dch.channel = CASE WHEN p.pos_sale_id IS NOT NULL THEN 'pos' ELSE o.channel END
JOIN olap.dim_payment_method dpm ON dpm.method = p.method
WHERE p.status = 'recorded'
WITH NO DATA;

CREATE UNIQUE INDEX IF NOT EXISTS fact_payments_grain ON olap.fact_payments (payment_id);
CREATE INDEX IF NOT EXISTS fact_payments_date ON olap.fact_payments (date_key);
CREATE INDEX IF NOT EXISTS fact_payments_hour ON olap.fact_payments (hour_key);
CREATE INDEX IF NOT EXISTS fact_payments_location ON olap.fact_payments (location_key);
CREATE INDEX IF NOT EXISTS fact_payments_channel ON olap.fact_payments (channel_key);
CREATE INDEX IF NOT EXISTS fact_payments_method ON olap.fact_payments (payment_method_key);
