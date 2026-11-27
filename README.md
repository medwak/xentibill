# XentiBill

ISP billing and network control for MikroTik **PPPoE** and **Hotspot** networks in Kenya:
M-Pesa payments in, internet access on, expiry out, access off. Nobody has to touch the router in between.

- **Subscribers and PPPoE accounts**: packages with speed, validity, price, device limit, data cap and FUP
- **Prepaid wallet**: payments credit a wallet, renewals debit it, and auto-renew runs at expiry
- **M-Pesa (Daraja)**: STK push, Paybill/Till C2B, unmatched-payment queue and reconciliation. A receipt can never be credited twice
- **Hotspot captive portal**: guests pay with M-Pesa or a voucher and are logged in automatically
- **Vouchers**: printable batches and CSV export for resellers. The clock starts at first login
- **FreeRADIUS**: PAP, CHAP and MS-CHAPv2 auth, speed via `Mikrotik-Rate-Limit`, `Session-Timeout` = time left, device limits, accounting
- **MikroTik onboarding**: one command links a router (WireGuard VPN, RADIUS, CoA, API user, PPPoE server, hotspot)
- **Disconnect/CoA** on suspend, expiry or package change; router health polling over the VPN
- **SMS** receipts, expiry notices and reminders (Africa's Talking, or a log driver for testing)
- **Multi-tenant**: many ISPs on one install, isolated down to RADIUS (two ISPs can both have a user called `john`)
- **Staff roles**: owner, admin, cashier, technician, support. Audit log on money and access changes

Plain PHP 8.2+ and PostgreSQL. There are no Composer dependencies to install.

## How it fits together

```
 M-Pesa Daraja ──callbacks──▶ PHP app (nginx + php-fpm) ──▶ PostgreSQL ◀── FreeRADIUS ◀── MikroTik routers
 Operators ──────dashboard──▶        │ queue jobs             ▲     radius_* views        (WireGuard VPN)
 Hotspot guests ──portal────▶        ▼                        │                              ▲
                              worker + scheduler ─────────────┘──── CoA / RouterOS API ──────┘
```

**One source of truth.** FreeRADIUS has no user table of its own. It reads the views `radius_check`,
`radius_reply` and `radius_nas` (`database/migrations/002_radius.sql`), which are computed live from
`service_accounts`, `vouchers` and `hotspot_purchases`. Paying, expiring or suspending changes what
RADIUS sees immediately, with no sync step that could drift. Every view row carries the router's VPN IP, and
the authorize queries match on it, so a router only authenticates its own ISP's users.

**One payment pipeline.** callback → `payments` row (unique receipt number) → `apply_payment` job →
wallet credit → renewal → SMS. Callbacks only insert and queue. `PaymentService::apply()` is idempotent:
it only acts on a payment in status `confirmed` and flips it to `applied` in the same transaction.

**Jobs** run from a PostgreSQL queue (`FOR UPDATE SKIP LOCKED`), so no Redis is needed.

## Quick start (Docker)

Requirements: a Linux VPS with a public IP and DNS name, Docker, and WireGuard (`apt install wireguard`).

```bash
git clone https://github.com/medwak/xentibill.git /opt/xentibill && cd /opt/xentibill
cp .env.example .env
docker run --rm -v "$PWD":/app -w /app php:8.3-cli php bin/xentibill key:generate   # paste into APP_KEY
# edit .env: APP_URL (public https URL), DB_PASS, WG_ENDPOINT, WG_HUB_PUBLIC_KEY (below)

docker compose up -d --build
docker compose exec php php bin/xentibill migrate
```

Put HTTPS in front of port 8080 (Caddy, or nginx + certbot). M-Pesa only calls HTTPS URLs.
Then open `APP_URL/register` to create the first ISP account.

### WireGuard hub (on the host)

```bash
wg genkey | tee /etc/wireguard/hub.key | wg pubkey     # the public key goes into WG_HUB_PUBLIC_KEY
cat > /etc/wireguard/wg0.interface <<EOF
[Interface]
Address = 10.100.0.1/16
ListenPort = 51820
PrivateKey = $(cat /etc/wireguard/hub.key)
EOF
cp /etc/wireguard/wg0.interface /etc/wireguard/wg0.conf
systemctl enable --now wg-quick@wg0
# keep router peers in sync with the app (every minute):
echo '* * * * * root /opt/xentibill/docker/wireguard/sync-peers.sh /opt/xentibill/storage/wireguard/peers.conf' > /etc/cron.d/xentibill-wg
```

Allow UDP 51820 in the firewall. Keep RADIUS (1812/1813) and 3799 closed on the public interface.
FreeRADIUS only accepts packets from the WireGuard subnet.

### Linking a MikroTik (RouterOS v7)

1. **Routers → Add router**: pick the services and the customer-facing interfaces.
2. Paste the one-line command shown into the router terminal. It downloads and imports a script that sets up
   the WireGuard tunnel, the RADIUS client (`ppp,hotspot`) and CoA listener (port 3799), an API user that only
   accepts connections from the hub, the PPPoE server and pool, and the hotspot with the XentiBill captive portal.
3. The router appears **online** after the first health check (every 2 minutes) or the first RADIUS accounting packet.

New routers work without restarting FreeRADIUS (`xentibill-dynamic-clients` looks them up on first contact).

### M-Pesa

Settings → M-Pesa: shortcode, passkey, consumer key and secret (Paybill, or Till with its store number).
Then click **Register C2B URLs**. Set `MPESA_ENV=production` in `.env` when you go live.

- **Paybill/Till payments** are matched by account number (`BillRefNumber`) or the PPPoE username, then by phone.
  Anything that doesn't match lands in **Payments → Unmatched**, ready to assign. Note that Safaricom now masks `MSISDN` in
  C2B confirmations, so phone matching mainly helps STK payments. Ask customers to use their account number.
- **STK push** is used by the hotspot portal, the customer self-service page (`/pay/<your-slug>`) and staff ("Send M-Pesa prompt").
- Callback URLs carry a per-ISP secret token. In production also restrict `/callbacks/` to Safaricom's IPs (see `docker/nginx.conf`).

## Running without Docker

```bash
# PHP 8.2+ with pdo_pgsql, sodium, curl, mbstring; PostgreSQL 14+
cp .env.example .env && php bin/xentibill key:generate   # put the key into .env
php bin/xentibill migrate
php -S 0.0.0.0:8080 -t public public/index.php            # dev server
php bin/xentibill worker                                  # keep running (systemd/supervisor)
* * * * * cd /path/to/xentibill && php bin/xentibill schedule   # crontab
```

FreeRADIUS 3.2: copy the files in `docker/freeradius/` as the Dockerfile does (sql module, queries, the
`xentibill` site, dynamic clients), and export `DB_*` and `WG_SUBNET` in its environment.

## CLI

```
php bin/xentibill migrate              apply database migrations
php bin/xentibill worker [--once]      process jobs (payments, SMS, disconnects)
php bin/xentibill schedule             run due periodic tasks (cron, every minute)
php bin/xentibill task <name>          expiry | fup | reminders | reconcile | stale_stk | router_health | wireguard | cleanup
php bin/xentibill tenant:create --name="ISP" --owner="Name" --email=a@b.c --password=secret123
php bin/xentibill wg:keypair | wg:peers | key:generate
```

| Task | Every | What it does |
| --- | --- | --- |
| `expiry` | 1 min | Auto-renews from the wallet, or expires the account, sends a disconnect and an SMS. Expires used vouchers |
| `fup` | 5 min | Accounts over their data cap drop to the FUP speed |
| `reminders` | 1 h | SMS at 3 days, 1 day and 2 hours before expiry (skipped if the wallet covers renewal) |
| `reconcile` | 15 min | Retries matching unmatched payments |
| `stale_stk` | 2 min | Queries Daraja for STK pushes with no callback, then fails them after 15 min |
| `router_health` | 2 min | CPU, memory, uptime and sessions via the RouterOS API |
| `wireguard` | 5 min | Writes hub peers for `sync-peers.sh` |

## Tests

```bash
createdb xentibill_test   # disposable: wiped on every run
TEST_DB_USER=... TEST_DB_PASS=... php tests/run.php
```

31 tests run against real PostgreSQL: renewals and expiry maths, tenant isolation in the RADIUS views,
callback replay, unmatched to assigned, the hotspot STK flow end to end (with a fake Daraja), voucher first-login
activation, FUP, reminders, provisioning script content and RouterOS API encoding. CI runs them on every push.

The FreeRADIUS config was also checked against FreeRADIUS 3.2.5 with `radtest`/`radclient`:
PAP, CHAP and MS-CHAPv2 accepts, rejects for wrong passwords and unpaid users, vouchers, accounting start, interim
and stop, the `Simultaneous-Use` device limit, and dynamic clients.

## Layout

```
bin/xentibill                CLI
database/migrations/         schema (001 core, 002 RADIUS views and triggers)
docker/                      nginx, FreeRADIUS image and config, WireGuard sync script
public/                      front controller and CSS
src/Core/                    router, DB, sessions, auth, CSRF, crypto, HTTP client
src/Services/                billing, payments (Daraja), network (provisioning, CoA, RouterOS API, WireGuard),
                             hotspot and vouchers, SMS, tenant settings
src/Jobs/                    queue, worker, scheduled tasks
src/Http/                    routes and controllers
views/                       admin UI, captive portal, MikroTik login.html
tests/                       test runner and suites
```

## Not built yet

RouterOS v6 (no WireGuard; needs an L2TP/SSTP hub), an expired-user walled garden for PPPoE (currently
rejected at login), USSD/WhatsApp, technician mobile app, OLT/TR-069, Airtel Money, platform invoicing of ISPs.
