-- XentiBill core schema (PostgreSQL 14+)
-- Money is stored as integer KES. Timestamps are timestamptz.

CREATE TABLE tenants (
    id              bigserial PRIMARY KEY,
    name            text NOT NULL,
    slug            text NOT NULL UNIQUE,
    phone           text,
    email           text,
    status          text NOT NULL DEFAULT 'active' CHECK (status IN ('active','suspended')),
    -- Encrypted JSON blob with M-Pesa / SMS credentials (see Settings)
    settings_enc    text,
    created_at      timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE users (
    id              bigserial PRIMARY KEY,
    tenant_id       bigint NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    name            text NOT NULL,
    email           text NOT NULL UNIQUE,
    phone           text,
    password_hash   text NOT NULL,
    role            text NOT NULL DEFAULT 'admin' CHECK (role IN ('owner','admin','cashier','technician','support')),
    last_login_at   timestamptz,
    created_at      timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE sites (
    id              bigserial PRIMARY KEY,
    tenant_id       bigint NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    name            text NOT NULL,
    location        text
);

CREATE TABLE routers (
    id                  bigserial PRIMARY KEY,
    tenant_id           bigint NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    site_id             bigint REFERENCES sites(id) ON DELETE SET NULL,
    name                text NOT NULL,
    vpn_ip              inet NOT NULL UNIQUE,
    radius_secret       text NOT NULL,
    api_user            text NOT NULL DEFAULT 'xentibill',
    api_pass_enc        text NOT NULL,
    wg_private_key_enc  text NOT NULL,
    wg_public_key       text NOT NULL,
    routeros_version    text NOT NULL DEFAULT 'v7' CHECK (routeros_version IN ('v6','v7')),
    services            text NOT NULL DEFAULT 'pppoe,hotspot',
    pppoe_interface     text NOT NULL DEFAULT 'bridge',
    hotspot_interface   text NOT NULL DEFAULT 'bridge',
    hotspot_network     cidr NOT NULL DEFAULT '10.5.0.0/22',
    pppoe_network       cidr NOT NULL DEFAULT '10.10.0.0/20',
    status              text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','online','offline')),
    health              jsonb,
    last_seen_at        timestamptz,
    created_at          timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX routers_tenant_idx ON routers (tenant_id);

CREATE TABLE packages (
    id                  bigserial PRIMARY KEY,
    tenant_id           bigint NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    name                text NOT NULL,
    service_type        text NOT NULL CHECK (service_type IN ('pppoe','hotspot')),
    price_kes           integer NOT NULL CHECK (price_kes >= 0),
    validity_minutes    integer NOT NULL CHECK (validity_minutes > 0),
    rate_up_kbps        integer NOT NULL CHECK (rate_up_kbps > 0),
    rate_down_kbps      integer NOT NULL CHECK (rate_down_kbps > 0),
    data_cap_mb         integer,
    fup_up_kbps         integer,
    fup_down_kbps       integer,
    device_limit        integer NOT NULL DEFAULT 1 CHECK (device_limit > 0),
    ip_pool             text,
    active              boolean NOT NULL DEFAULT true,
    sort                integer NOT NULL DEFAULT 0,
    created_at          timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX packages_tenant_idx ON packages (tenant_id, service_type);

CREATE TABLE subscribers (
    id              bigserial PRIMARY KEY,
    tenant_id       bigint NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    account_no      text NOT NULL,
    name            text NOT NULL,
    phone           text,
    email           text,
    location        text,
    status          text NOT NULL DEFAULT 'active' CHECK (status IN ('active','inactive')),
    created_at      timestamptz NOT NULL DEFAULT now(),
    UNIQUE (tenant_id, account_no)
);
CREATE INDEX subscribers_phone_idx ON subscribers (tenant_id, phone);

CREATE TABLE service_accounts (
    id                  bigserial PRIMARY KEY,
    tenant_id           bigint NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    subscriber_id       bigint NOT NULL REFERENCES subscribers(id) ON DELETE CASCADE,
    package_id          bigint NOT NULL REFERENCES packages(id),
    router_id           bigint REFERENCES routers(id) ON DELETE SET NULL,  -- NULL = any router of the tenant
    service_type        text NOT NULL CHECK (service_type IN ('pppoe','hotspot')),
    username            text NOT NULL,
    -- RADIUS needs the cleartext secret for CHAP/MS-CHAP (PPPoE). This is a network credential,
    -- never a portal login password.
    password            text NOT NULL,
    mac                 macaddr,
    static_ip           inet,
    status              text NOT NULL DEFAULT 'expired' CHECK (status IN ('active','expired','suspended')),
    expires_at          timestamptz,
    auto_renew          boolean NOT NULL DEFAULT true,
    fup_active          boolean NOT NULL DEFAULT false,
    period_started_at   timestamptz,
    reminders_sent      jsonb NOT NULL DEFAULT '[]',
    created_at          timestamptz NOT NULL DEFAULT now(),
    UNIQUE (tenant_id, username)
);
CREATE INDEX service_accounts_username_idx ON service_accounts (username);
CREATE INDEX service_accounts_expiry_idx ON service_accounts (status, expires_at);

CREATE TABLE wallets (
    subscriber_id   bigint PRIMARY KEY REFERENCES subscribers(id) ON DELETE CASCADE,
    tenant_id       bigint NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    balance_kes     integer NOT NULL DEFAULT 0 CHECK (balance_kes >= 0)
);

CREATE TABLE payments (
    id                  bigserial PRIMARY KEY,
    tenant_id           bigint NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    provider            text NOT NULL CHECK (provider IN ('mpesa_stk','mpesa_c2b','cash','adjustment')),
    provider_ref        text,              -- M-Pesa receipt number, unique per provider
    checkout_request_id text UNIQUE,       -- STK push CheckoutRequestID
    phone               text,
    amount_kes          integer NOT NULL CHECK (amount_kes >= 0),
    account_ref         text,
    subscriber_id       bigint REFERENCES subscribers(id) ON DELETE SET NULL,
    service_account_id  bigint REFERENCES service_accounts(id) ON DELETE SET NULL,
    hotspot_purchase_id bigint,
    status              text NOT NULL DEFAULT 'pending'
                        CHECK (status IN ('pending','confirmed','failed','unmatched','applied')),
    failure_reason      text,
    raw                 jsonb,
    recorded_by         bigint REFERENCES users(id) ON DELETE SET NULL,
    created_at          timestamptz NOT NULL DEFAULT now(),
    confirmed_at        timestamptz,
    applied_at          timestamptz
);
-- The core defence against double-crediting: a receipt can only exist once.
CREATE UNIQUE INDEX payments_provider_ref_uq ON payments (provider_ref) WHERE provider_ref IS NOT NULL;
CREATE INDEX payments_tenant_idx ON payments (tenant_id, created_at DESC);
CREATE INDEX payments_status_idx ON payments (status);

CREATE TABLE wallet_ledger (
    id              bigserial PRIMARY KEY,
    tenant_id       bigint NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    subscriber_id   bigint NOT NULL REFERENCES subscribers(id) ON DELETE CASCADE,
    amount_kes      integer NOT NULL,      -- + credit, - debit
    kind            text NOT NULL CHECK (kind IN ('topup','renewal','refund','adjustment')),
    payment_id      bigint REFERENCES payments(id) ON DELETE SET NULL,
    service_account_id bigint REFERENCES service_accounts(id) ON DELETE SET NULL,
    balance_after   integer NOT NULL,
    note            text,
    created_at      timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX wallet_ledger_sub_idx ON wallet_ledger (subscriber_id, created_at DESC);

CREATE TABLE invoices (
    id                  bigserial PRIMARY KEY,
    tenant_id           bigint NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    subscriber_id       bigint NOT NULL REFERENCES subscribers(id) ON DELETE CASCADE,
    service_account_id  bigint REFERENCES service_accounts(id) ON DELETE SET NULL,
    package_id          bigint REFERENCES packages(id),
    amount_kes          integer NOT NULL,
    period_start        timestamptz NOT NULL,
    period_end          timestamptz NOT NULL,
    status              text NOT NULL DEFAULT 'paid' CHECK (status IN ('unpaid','paid','void')),
    created_at          timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE voucher_batches (
    id              bigserial PRIMARY KEY,
    tenant_id       bigint NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    package_id      bigint NOT NULL REFERENCES packages(id),
    quantity        integer NOT NULL,
    prefix          text NOT NULL DEFAULT '',
    note            text,
    created_by      bigint REFERENCES users(id) ON DELETE SET NULL,
    created_at      timestamptz NOT NULL DEFAULT now()
);

CREATE TABLE vouchers (
    id              bigserial PRIMARY KEY,
    tenant_id       bigint NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    batch_id        bigint NOT NULL REFERENCES voucher_batches(id) ON DELETE CASCADE,
    package_id      bigint NOT NULL REFERENCES packages(id),
    code            text NOT NULL,
    status          text NOT NULL DEFAULT 'unused' CHECK (status IN ('unused','active','expired','disabled')),
    first_used_at   timestamptz,
    expires_at      timestamptz,
    created_at      timestamptz NOT NULL DEFAULT now(),
    UNIQUE (tenant_id, code)
);
CREATE INDEX vouchers_code_idx ON vouchers (code);

CREATE TABLE hotspot_purchases (
    id              bigserial PRIMARY KEY,
    tenant_id       bigint NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    router_id       bigint REFERENCES routers(id) ON DELETE SET NULL,
    package_id      bigint NOT NULL REFERENCES packages(id),
    phone           text NOT NULL,
    mac             text,
    ip              text,
    username        text NOT NULL,
    password        text NOT NULL,
    status          text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','paid','failed')),
    payment_id      bigint REFERENCES payments(id) ON DELETE SET NULL,
    expires_at      timestamptz,
    first_login_at  timestamptz,
    created_at      timestamptz NOT NULL DEFAULT now(),
    UNIQUE (tenant_id, username)
);
CREATE INDEX hotspot_purchases_username_idx ON hotspot_purchases (username);

ALTER TABLE payments ADD CONSTRAINT payments_hotspot_fk
    FOREIGN KEY (hotspot_purchase_id) REFERENCES hotspot_purchases(id) ON DELETE SET NULL;

CREATE TABLE messages (
    id              bigserial PRIMARY KEY,
    tenant_id       bigint NOT NULL REFERENCES tenants(id) ON DELETE CASCADE,
    to_phone        text NOT NULL,
    body            text NOT NULL,
    status          text NOT NULL DEFAULT 'queued' CHECK (status IN ('queued','sent','failed')),
    provider_ref    text,
    error           text,
    created_at      timestamptz NOT NULL DEFAULT now(),
    sent_at         timestamptz
);

CREATE TABLE audit_log (
    id              bigserial PRIMARY KEY,
    tenant_id       bigint REFERENCES tenants(id) ON DELETE CASCADE,
    user_id         bigint REFERENCES users(id) ON DELETE SET NULL,
    action          text NOT NULL,
    entity          text,
    entity_id       bigint,
    data            jsonb,
    created_at      timestamptz NOT NULL DEFAULT now()
);

-- Simple durable job queue (SELECT ... FOR UPDATE SKIP LOCKED); no Redis needed.
CREATE TABLE jobs (
    id              bigserial PRIMARY KEY,
    queue           text NOT NULL DEFAULT 'default',
    type            text NOT NULL,
    payload         jsonb NOT NULL DEFAULT '{}',
    attempts        integer NOT NULL DEFAULT 0,
    max_attempts    integer NOT NULL DEFAULT 5,
    available_at    timestamptz NOT NULL DEFAULT now(),
    reserved_at     timestamptz,
    failed_at       timestamptz,
    last_error      text,
    created_at      timestamptz NOT NULL DEFAULT now()
);
CREATE INDEX jobs_ready_idx ON jobs (queue, available_at) WHERE reserved_at IS NULL AND failed_at IS NULL;

CREATE TABLE schedule_runs (
    name            text PRIMARY KEY,
    last_run_at     timestamptz NOT NULL
);
