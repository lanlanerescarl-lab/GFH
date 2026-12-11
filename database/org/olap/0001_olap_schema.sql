-- OLAP module, migration 0001: the olap schema and its housekeeping tables.
-- Scope: olap. Runs in each organization database, after the organization migrations are at version 5 or higher.
-- Read-only toward the operational tables: the module creates and refreshes objects in the olap schema only.
-- Do not put BEGIN, COMMIT or CREATE INDEX CONCURRENTLY in this file (the runner wraps each file in a transaction).
-- Source tables are read through the search path (normally public).

CREATE SCHEMA IF NOT EXISTS olap;
COMMENT ON SCHEMA olap IS 'GFH OLAP warehouse: galaxy schema (shared dimensions, several facts). Rebuilt by olap.refresh_all(). Do not write here by hand.';

-- One row: the organization this database belongs to. Product Line in dim_product comes from here (change request CR-2).
CREATE TABLE IF NOT EXISTS olap.org_info (
  singleton  boolean PRIMARY KEY DEFAULT true CHECK (singleton),
  slug       text NOT NULL CHECK (slug ~ '^[a-z][a-z0-9_-]*$'),
  name       text NOT NULL CHECK (btrim(name) <> ''),
  updated_at timestamptz NOT NULL DEFAULT now()
);

-- Geography of each branch (change request CR-1). A branch with no row shows as Unassigned.
CREATE TABLE IF NOT EXISTS olap.branch_geo (
  branch_id  uuid PRIMARY KEY,
  region     text NOT NULL CHECK (btrim(region) <> ''),
  province   text,
  city       text NOT NULL CHECK (btrim(city) <> ''),
  updated_at timestamptz NOT NULL DEFAULT now()
);

-- One row per warehouse object, written by olap.refresh_all(). Interfaces show the oldest refreshed_at of the core facts as the as-of time.
CREATE TABLE IF NOT EXISTS olap.refresh_info (
  object_name  text PRIMARY KEY,
  kind         text NOT NULL CHECK (kind IN ('dimension', 'fact', 'run')),
  refreshed_at timestamptz NOT NULL,
  row_count    bigint,
  duration_ms  integer,
  status       text NOT NULL CHECK (status IN ('ok', 'failed')),
  message      text
);

-- Extra materialized views that organization extensions ask olap.refresh_all() to refresh (used from Stage O4).
CREATE TABLE IF NOT EXISTS olap.refresh_registry (
  object_name   text PRIMARY KEY CHECK (object_name ~ '^[a-z][a-z0-9_]*$'),
  registered_by text NOT NULL,
  registered_at timestamptz NOT NULL DEFAULT now()
);
