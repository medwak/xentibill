-- FreeRADIUS integration.
--
-- Design: FreeRADIUS does NOT have its own copy of users. It reads these views, which are computed
-- live from service_accounts / vouchers / hotspot_purchases. Paying, expiring or suspending an account
-- changes what RADIUS sees immediately: there is no sync step that can drift.
--
-- Every view row carries nas_ip, so the custom authorize queries (docker/freeradius/queries.conf)
-- only match users that belong to the tenant who owns the router asking. Two ISPs can both
-- have a user called "john".

-- Stock FreeRADIUS accounting tables -----------------------------------------------------------

CREATE TABLE radacct (
    radacctid           bigserial PRIMARY KEY,
    acctsessionid       text NOT NULL,
    acctuniqueid        text NOT NULL UNIQUE,
    username            text,
    realm               text,
    nasipaddress        inet NOT NULL,
    nasportid           text,
    nasporttype         text,
    acctstarttime       timestamptz,
    acctupdatetime      timestamptz,
    acctstoptime        timestamptz,
    acctinterval        bigint,
    acctsessiontime     bigint,
    acctauthentic       text,
    connectinfo_start   text,
    connectinfo_stop    text,
    acctinputoctets     bigint,
    acctoutputoctets    bigint,
    calledstationid     text,
    callingstationid    text,
    acctterminatecause  text,
    servicetype         text,
    framedprotocol      text,
    framedipaddress     inet,
    framedipv6address   inet,
    framedipv6prefix    inet,
    framedinterfaceid   text,
    delegatedipv6prefix inet,
    class               text
);
CREATE INDEX radacct_active_session_idx ON radacct (acctuniqueid) WHERE acctstoptime IS NULL;
CREATE INDEX radacct_bulk_close ON radacct (nasipaddress, acctstarttime) WHERE acctstoptime IS NULL;
CREATE INDEX radacct_start_user_idx ON radacct (acctstarttime, username);
CREATE INDEX radacct_user_open_idx ON radacct (username) WHERE acctstoptime IS NULL;

CREATE TABLE nasreload (
    nasipaddress        inet PRIMARY KEY,
    reloadtime          timestamptz NOT NULL
);

CREATE TABLE radpostauth (
    id                  bigserial PRIMARY KEY,
    username            text NOT NULL,
    pass                text,
    reply               text,
    calledstationid     text,
    callingstationid    text,
    authdate            timestamptz NOT NULL DEFAULT now(),
    class               text
);
CREATE INDEX radpostauth_user_idx ON radpostauth (username, authdate DESC);

-- Rate-limit helper: MikroTik "rx/tx" from the router's point of view = "upload/download" for the client.
CREATE FUNCTION xb_rate_limit(up_kbps integer, down_kbps integer) RETURNS text
LANGUAGE sql IMMUTABLE AS $$ SELECT up_kbps || 'k/' || down_kbps || 'k' $$;

CREATE FUNCTION xb_seconds_left(expires timestamptz) RETURNS integer
LANGUAGE sql STABLE AS $$ SELECT GREATEST(CEIL(EXTRACT(EPOCH FROM (expires - now()))), 0)::integer $$;

-- RADIUS clients (NAS) ---------------------------------------------------------------------------

CREATE VIEW radius_nas AS
SELECT r.id,
       host(r.vpn_ip)                       AS nasname,
       't' || r.tenant_id || '-r' || r.id   AS shortname,
       'other'::text                        AS type,
       r.radius_secret                      AS secret,
       NULL::text                           AS server
FROM routers r
JOIN tenants t ON t.id = r.tenant_id AND t.status = 'active';

-- Everyone allowed online right now, one row per (user, router that may authenticate them) --------

CREATE VIEW radius_users AS
-- PPPoE / hotspot service accounts that are paid up
SELECT 'sa'::text                AS source,
       sa.id                     AS source_id,
       sa.tenant_id,
       host(r.vpn_ip)            AS nas_ip,
       sa.username,
       sa.password,
       p.device_limit,
       CASE WHEN sa.fup_active AND p.fup_up_kbps IS NOT NULL
            THEN xb_rate_limit(p.fup_up_kbps, p.fup_down_kbps)
            ELSE xb_rate_limit(p.rate_up_kbps, p.rate_down_kbps) END AS rate_limit,
       xb_seconds_left(sa.expires_at) AS session_timeout,
       p.ip_pool,
       host(sa.static_ip)        AS static_ip,
       sa.mac::text              AS mac
FROM service_accounts sa
JOIN packages p ON p.id = sa.package_id
JOIN routers r  ON r.tenant_id = sa.tenant_id AND (sa.router_id IS NULL OR sa.router_id = r.id)
JOIN tenants t  ON t.id = sa.tenant_id AND t.status = 'active'
WHERE sa.status = 'active' AND sa.expires_at > now()

UNION ALL
-- Vouchers: unused ones get the full validity; the clock starts at first login (see trigger below)
SELECT 'voucher', v.id, v.tenant_id, host(r.vpn_ip), v.code, v.code, p.device_limit,
       xb_rate_limit(p.rate_up_kbps, p.rate_down_kbps),
       CASE WHEN v.status = 'unused' THEN p.validity_minutes * 60 ELSE xb_seconds_left(v.expires_at) END,
       p.ip_pool, NULL, NULL
FROM vouchers v
JOIN packages p ON p.id = v.package_id
JOIN routers r  ON r.tenant_id = v.tenant_id
JOIN tenants t  ON t.id = v.tenant_id AND t.status = 'active'
WHERE v.status = 'unused' OR (v.status = 'active' AND v.expires_at > now())

UNION ALL
-- Hotspot sessions bought with M-Pesa on the captive portal
SELECT 'hotspot', h.id, h.tenant_id, host(r.vpn_ip), h.username, h.password, p.device_limit,
       xb_rate_limit(p.rate_up_kbps, p.rate_down_kbps),
       xb_seconds_left(h.expires_at), p.ip_pool, NULL, h.mac
FROM hotspot_purchases h
JOIN packages p ON p.id = h.package_id
JOIN routers r  ON r.tenant_id = h.tenant_id AND (h.router_id IS NULL OR h.router_id = r.id)
JOIN tenants t  ON t.id = h.tenant_id AND t.status = 'active'
WHERE h.status = 'paid' AND h.expires_at > now();

-- rlm_sql check items: (id, username, attribute, value, op) + nas_ip for scoping
CREATE VIEW radius_check AS
SELECT row_number() OVER ()::bigint AS id, username, attribute, value, op, nas_ip FROM (
    SELECT username, 'Cleartext-Password' AS attribute, password AS value, ':=' AS op, nas_ip FROM radius_users
    UNION ALL
    SELECT username, 'Simultaneous-Use', device_limit::text, ':=', nas_ip FROM radius_users
) c;

-- rlm_sql reply items
CREATE VIEW radius_reply AS
SELECT row_number() OVER ()::bigint AS id, username, attribute, value, op, nas_ip FROM (
    SELECT username, 'Mikrotik-Rate-Limit' AS attribute, rate_limit AS value, ':=' AS op, nas_ip FROM radius_users
    UNION ALL
    SELECT username, 'Session-Timeout', session_timeout::text, ':=', nas_ip FROM radius_users
    UNION ALL
    SELECT username, 'Acct-Interim-Interval', '300', ':=', nas_ip FROM radius_users
    UNION ALL
    SELECT username, 'Framed-Pool', ip_pool, ':=', nas_ip FROM radius_users WHERE ip_pool IS NOT NULL AND static_ip IS NULL
    UNION ALL
    SELECT username, 'Framed-IP-Address', static_ip, ':=', nas_ip FROM radius_users WHERE static_ip IS NOT NULL
) r;

-- First login starts the clock for vouchers and marks hotspot purchases as used ---------------------

CREATE FUNCTION xb_on_radacct_insert() RETURNS trigger LANGUAGE plpgsql AS $$
DECLARE
    v_tenant bigint;
BEGIN
    SELECT tenant_id INTO v_tenant FROM routers WHERE vpn_ip = NEW.nasipaddress;
    IF v_tenant IS NULL OR NEW.username IS NULL THEN
        RETURN NEW;
    END IF;

    UPDATE vouchers v
       SET status = 'active',
           first_used_at = COALESCE(NEW.acctstarttime, now()),
           expires_at = COALESCE(NEW.acctstarttime, now()) + make_interval(mins => p.validity_minutes)
      FROM packages p
     WHERE p.id = v.package_id
       AND v.tenant_id = v_tenant
       AND v.code = NEW.username
       AND v.status = 'unused';

    UPDATE hotspot_purchases
       SET first_login_at = COALESCE(first_login_at, NEW.acctstarttime, now())
     WHERE tenant_id = v_tenant AND username = NEW.username AND first_login_at IS NULL;

    UPDATE routers SET last_seen_at = now(), status = 'online' WHERE vpn_ip = NEW.nasipaddress;
    RETURN NEW;
END $$;

CREATE TRIGGER radacct_first_login AFTER INSERT ON radacct
FOR EACH ROW EXECUTE FUNCTION xb_on_radacct_insert();
