begin;

-- Dedicated, PRIVATE schema. It is deliberately not added to Supabase's exposed API schemas.
create schema if not exists thugil_private;
revoke all on schema thugil_private from public, anon, authenticated, service_role;

-- Group role only. Provision a unique login credential separately; never commit it.
do $$
begin
  if not exists (select 1 from pg_roles where rolname = 'thugil_backend') then
    create role thugil_backend nologin;
  end if;
end $$;

create table thugil_private.store_settings (
  id smallint primary key check (id = 1),
  payload jsonb not null check (jsonb_typeof(payload) = 'object'),
  updated_at timestamptz not null default now()
);

-- One row per order, instead of a browser-local list. Generated fields make admin
-- queries and reports convenient in the Supabase SQL editor. Full immutable price snapshots
-- and delivery/contact information are in payload; they are never exposed to anon/authenticated.
create table thugil_private.orders (
  order_no text primary key,
  placed_at timestamptz not null,
  payload jsonb not null check (jsonb_typeof(payload) = 'object'),
  request_id text generated always as (payload->>'requestId') stored not null unique,
  status text generated always as (payload->>'status') stored not null,
  total numeric(14,2) generated always as ((payload->>'total')::numeric) stored not null,
  check (payload->>'no' = order_no),
  check (total >= 0),
  check (status in ('Placed','Confirmed','Packed','Dispatched','Delivered','Cancelled'))
);
create index thugil_orders_placed_idx on thugil_private.orders (placed_at desc, order_no);
create index thugil_orders_status_idx on thugil_private.orders (status);

alter table thugil_private.store_settings enable row level security;
alter table thugil_private.orders enable row level security;
revoke all on all tables in schema thugil_private from public, anon, authenticated, service_role;
grant usage on schema thugil_private to thugil_backend;
grant select, insert, update, delete on thugil_private.store_settings, thugil_private.orders to thugil_backend;
create policy backend_settings on thugil_private.store_settings
  for all to thugil_backend using (true) with check (true);
create policy backend_orders on thugil_private.orders
  for all to thugil_backend using (true) with check (true);

comment on schema thugil_private is 'Private Thugil Designs website database. Do not expose via the Supabase Data API.';
comment on table thugil_private.orders is 'One row per placed order; contains customer PII and notification delivery state.';

commit;
