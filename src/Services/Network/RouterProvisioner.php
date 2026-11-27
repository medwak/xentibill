<?php

declare(strict_types=1);

namespace Xentibill\Services\Network;

use InvalidArgumentException;
use RuntimeException;
use Xentibill\Core\Config;
use Xentibill\Core\Crypto;
use Xentibill\Core\Db;

/**
 * Registers MikroTik routers and generates the RouterOS v7 script that links them:
 * WireGuard tunnel to the hub, RADIUS client, CoA listener, API user, PPPoE server, hotspot.
 */
final class RouterProvisioner
{
    private Db $db;

    public function __construct(?Db $db = null)
    {
        $this->db = $db ?? Db::get();
    }

    /** @param array{name:string,site_id?:?int,services?:string,pppoe_interface?:string,hotspot_interface?:string,hotspot_network?:string,pppoe_network?:string} $data */
    public function create(int $tenantId, array $data): int
    {
        $name = trim($data['name']);
        if ($name === '') {
            throw new InvalidArgumentException('Router name is required');
        }
        $services = $data['services'] ?? 'pppoe,hotspot';
        if (!in_array($services, ['pppoe', 'hotspot', 'pppoe,hotspot'], true)) {
            throw new InvalidArgumentException('Invalid services');
        }
        foreach (['pppoe_interface', 'hotspot_interface'] as $k) {
            if (isset($data[$k]) && !preg_match('/^[\w.\-]{1,32}$/', $data[$k])) {
                throw new InvalidArgumentException('Interface names may only contain letters, digits, . _ -');
            }
        }
        foreach (['hotspot_network', 'pppoe_network'] as $k) {
            if (isset($data[$k]) && $data[$k] !== '' && self::parseCidr($data[$k]) === null) {
                throw new InvalidArgumentException(ucfirst(str_replace("_", " ", $k)) . " must be a network like 10.5.0.0/22");
            }
        }

        $keys = WireGuard::keypair();
        return $this->db->transaction(function (Db $db) use ($tenantId, $data, $name, $services, $keys) {
            $db->exec('LOCK TABLE routers IN SHARE ROW EXCLUSIVE MODE');
            $row = [
                'tenant_id' => $tenantId,
                'site_id' => $data['site_id'] ?? null,
                'name' => $name,
                'vpn_ip' => $this->nextVpnIp(),
                'radius_secret' => random_code(24, 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789'),
                'api_pass_enc' => Crypto::encrypt(random_code(20, 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789')),
                'wg_private_key_enc' => Crypto::encrypt($keys['private']),
                'wg_public_key' => $keys['public'],
                'services' => $services,
                'pppoe_interface' => $data['pppoe_interface'] ?? 'bridge',
                'hotspot_interface' => $data['hotspot_interface'] ?? 'bridge',
            ];
            if (!empty($data['hotspot_network'])) {
                $row['hotspot_network'] = $data['hotspot_network'];
            }
            if (!empty($data['pppoe_network'])) {
                $row['pppoe_network'] = $data['pppoe_network'];
            }
            return $db->insert('routers', $row);
        });
    }

    /** Next free address in WG_SUBNET after the hub. */
    public function nextVpnIp(): string
    {
        [$net, $prefix] = self::parseCidr((string) Config::get('WG_SUBNET', '10.100.0.0/16')) ?? throw new RuntimeException('Bad WG_SUBNET');
        $hub = ip2long((string) Config::get('WG_HUB_IP', long2ip($net + 1)));
        $used = array_map('ip2long', array_column($this->db->all('SELECT host(vpn_ip) AS ip FROM routers'), 'ip'));
        $used[] = $hub;
        $used = array_flip($used);
        $broadcast = $net + (2 ** (32 - $prefix)) - 1;
        for ($ip = $net + 2; $ip < $broadcast; $ip++) {
            if (!isset($used[$ip])) {
                return long2ip($ip);
            }
        }
        throw new RuntimeException('VPN subnet is full');
    }

    /** @return array{0:int,1:int}|null [network as int, prefix] */
    public static function parseCidr(string $cidr): ?array
    {
        if (!preg_match('#^(\d{1,3}(?:\.\d{1,3}){3})/(\d{1,2})$#', trim($cidr), $m)) {
            return null;
        }
        $ip = ip2long($m[1]);
        $prefix = (int) $m[2];
        if ($ip === false || $prefix < 8 || $prefix > 30) {
            return null;
        }
        $mask = $prefix === 0 ? 0 : (~0 << (32 - $prefix)) & 0xFFFFFFFF;
        return [$ip & $mask, $prefix];
    }

    /** @return array{gateway:string,first:string,last:string,network:string,prefix:int} */
    public static function poolFor(string $cidr): array
    {
        [$net, $prefix] = self::parseCidr($cidr) ?? throw new InvalidArgumentException("Bad network $cidr");
        $size = 2 ** (32 - $prefix);
        return [
            'network' => long2ip($net),
            'prefix' => $prefix,
            'gateway' => long2ip($net + 1),
            'first' => long2ip($net + 2),
            'last' => long2ip($net + $size - 2),
        ];
    }

    /** Signed token so a router can fetch its own script / login page without a session. */
    public static function routerToken(int $routerId): string
    {
        return substr(hash_hmac('sha256', 'router:' . $routerId, (string) Config::get('APP_KEY', '')), 0, 32);
    }

    /** @param array<string,mixed> $router */
    public function script(array $router, string $tenantSlug): string
    {
        $hubIp = (string) Config::get('WG_HUB_IP', '10.100.0.1');
        $radius = (string) Config::get('RADIUS_HOST', $hubIp);
        $hubKey = (string) Config::get('WG_HUB_PUBLIC_KEY', '');
        $endpoint = (string) Config::get('WG_ENDPOINT', 'vpn.example.com');
        $port = (string) Config::get('WG_PORT', '51820');
        $subnetPrefix = (self::parseCidr((string) Config::get('WG_SUBNET', '10.100.0.0/16')) ?? [0, 16])[1];
        $vpnIp = preg_replace('#/\d+$#', '', (string) $router['vpn_ip']);
        $private = (string) Crypto::decrypt((string) $router['wg_private_key_enc']);
        $apiPass = (string) Crypto::decrypt((string) $router['api_pass_enc']);
        $secret = (string) $router['radius_secret'];
        $services = explode(',', (string) $router['services']);
        $appUrl = rtrim((string) Config::get('APP_URL', ''), '/');
        $portalHost = (string) parse_url($appUrl, PHP_URL_HOST);
        $token = self::routerToken((int) $router['id']);
        $q = static fn (string $s): string => '"' . str_replace(['\\', '"', '$'], ['\\\\', '\\"', '\\$'], $s) . '"';

        $L = [];
        $L[] = '# XentiBill provisioning script';
        $L[] = sprintf('# Router: %s (id %d) - generated %s', $router['name'], $router['id'], date('Y-m-d H:i'));
        $L[] = '# Requires RouterOS v7. Paste into a terminal on a router with working internet.';
        $L[] = '';
        $L[] = '# 1. VPN tunnel to XentiBill';
        $L[] = ':if ([:len [/interface wireguard find name="xentibill-wg"]] = 0) do={ /interface wireguard add name=xentibill-wg listen-port=13231 private-key=' . $q($private) . ' comment="XentiBill" }';
        $L[] = '/interface wireguard peers remove [find interface=xentibill-wg]';
        $L[] = sprintf(
            '/interface wireguard peers add interface=xentibill-wg public-key=%s endpoint-address=%s endpoint-port=%s allowed-address=%s/32 persistent-keepalive=25s comment="XentiBill hub"',
            $q($hubKey),
            $endpoint,
            $port,
            $hubIp
        );
        $L[] = '/ip address remove [find interface=xentibill-wg]';
        $L[] = sprintf('/ip address add address=%s/%d interface=xentibill-wg comment="XentiBill"', $vpnIp, $subnetPrefix);
        $L[] = '';
        $L[] = '# 2. RADIUS (authentication, accounting, CoA/disconnect)';
        $L[] = '/radius remove [find comment="XentiBill"]';
        $L[] = sprintf('/radius add address=%s secret=%s service=ppp,hotspot src-address=%s timeout=3s comment="XentiBill"', $radius, $q($secret), $vpnIp);
        $L[] = '/radius incoming set accept=yes port=3799';
        $L[] = '/ppp aaa set use-radius=yes accounting=yes interim-update=5m';
        $L[] = '';
        $L[] = '# 3. API access for XentiBill (VPN only)';
        $L[] = ':if ([:len [/user group find name="xentibill"]] = 0) do={ /user group add name=xentibill policy=read,write,api,test,!local,!telnet,!ssh,!ftp,!reboot,!policy,!winbox,!password,!web,!sniff,!sensitive,!romon }';
        $L[] = '/user remove [find name="xentibill"]';
        $L[] = sprintf('/user add name=xentibill group=xentibill password=%s address=%s/32 comment="XentiBill"', $q($apiPass), $hubIp);
        $L[] = sprintf('/ip service set api disabled=no address=%s/32', $hubIp);
        $L[] = '/ip firewall filter remove [find comment="XentiBill"]';
        $L[] = '/ip firewall nat remove [find comment~"^XentiBill"]';
        $rule = sprintf('/ip firewall filter add chain=input in-interface=xentibill-wg src-address=%s/32 action=accept comment="XentiBill"', $hubIp);
        $L[] = sprintf(':if ([:len [/ip firewall filter find]] > 0) do={ %s place-before=0 } else={ %s }', $rule, $rule);

        if (in_array('pppoe', $services, true)) {
            $p = self::poolFor((string) $router['pppoe_network']);
            $L[] = '';
            $L[] = '# 4. PPPoE server';
            $L[] = '/ip pool remove [find name="xb-pppoe-pool"]';
            $L[] = sprintf('/ip pool add name=xb-pppoe-pool ranges=%s-%s', $p['first'], $p['last']);
            $L[] = '/ppp profile remove [find name="xentibill-pppoe"]';
            $L[] = sprintf('/ppp profile add name=xentibill-pppoe local-address=%s remote-address=xb-pppoe-pool dns-server=8.8.8.8,1.1.1.1 only-one=yes change-tcp-mss=yes', $p['gateway']);
            $L[] = '/interface pppoe-server server remove [find service-name="xentibill"]';
            $L[] = sprintf('/interface pppoe-server server add service-name=xentibill interface=%s default-profile=xentibill-pppoe authentication=pap,chap,mschap1,mschap2 one-session-per-host=yes disabled=no', $router['pppoe_interface']);
            $L[] = sprintf('/ip firewall nat add chain=srcnat src-address=%s/%d action=masquerade comment="XentiBill PPPoE"', $p['network'], $p['prefix']);
        }

        if (in_array('hotspot', $services, true)) {
            $h = self::poolFor((string) $router['hotspot_network']);
            $iface = (string) $router['hotspot_interface'];
            $L[] = '';
            $L[] = '# 5. Hotspot with XentiBill captive portal';
            $L[] = '/ip address remove [find comment="XentiBill hotspot"]';
            $L[] = '/ip dhcp-server network remove [find comment="XentiBill hotspot"]';
            $L[] = sprintf('/ip address add address=%s/%d interface=%s comment="XentiBill hotspot"', $h['gateway'], $h['prefix'], $iface);
            $L[] = '/ip pool remove [find name="xb-hs-pool"]';
            $L[] = sprintf('/ip pool add name=xb-hs-pool ranges=%s-%s', $h['first'], $h['last']);
            $L[] = sprintf('/ip dhcp-server network add address=%s/%d gateway=%s dns-server=%s comment="XentiBill hotspot"', $h['network'], $h['prefix'], $h['gateway'], $h['gateway']);
            $L[] = '/ip dhcp-server remove [find name="xb-hs-dhcp"]';
            $L[] = sprintf('/ip dhcp-server add name=xb-hs-dhcp interface=%s address-pool=xb-hs-pool lease-time=1h disabled=no', $iface);
            $L[] = '/ip dns set allow-remote-requests=yes';
            $L[] = sprintf('/tool fetch url=%s dst-path=xentibill/login.html', $q("$appUrl/mikrotik/{$router['id']}/$token/login.html"));
            $L[] = '/ip hotspot remove [find name="xentibill-hs"]';
            $L[] = '/ip hotspot profile remove [find name="xentibill-hs"]';
            $L[] = sprintf('/ip hotspot profile add name=xentibill-hs hotspot-address=%s dns-name=wifi.login html-directory=xentibill login-by=http-pap,http-chap,mac-cookie use-radius=yes radius-accounting=yes radius-interim-update=5m', $h['gateway']);
            $L[] = sprintf('/ip hotspot add name=xentibill-hs interface=%s address-pool=xb-hs-pool profile=xentibill-hs disabled=no', $iface);
            $L[] = '/ip hotspot walled-garden remove [find comment="XentiBill"]';
            if ($portalHost !== '') {
                $L[] = sprintf('/ip hotspot walled-garden add dst-host=%s comment="XentiBill"', $portalHost);
            }
            $L[] = '/ip hotspot walled-garden add dst-host=*.safaricom.co.ke comment="XentiBill"';
            $L[] = sprintf('/ip hotspot walled-garden ip add dst-address=%s action=accept comment="XentiBill"', $hubIp);
            $L[] = sprintf('/ip firewall nat add chain=srcnat src-address=%s/%d action=masquerade comment="XentiBill hotspot"', $h['network'], $h['prefix']);
        }

        $L[] = '';
        $L[] = sprintf(':log info "XentiBill provisioning complete for %s (tenant %s)"', addslashes((string) $router['name']), $tenantSlug);
        return implode("\n", $L) . "\n";
    }

    /** One-liner the operator pastes: downloads and imports the full script. */
    public function oneLiner(array $router): string
    {
        $appUrl = rtrim((string) Config::get('APP_URL', ''), '/');
        $url = sprintf('%s/mikrotik/%d/%s/provision.rsc', $appUrl, $router['id'], self::routerToken((int) $router['id']));
        return sprintf('/tool fetch url="%s" dst-path=xentibill.rsc; :delay 2s; /import file-name=xentibill.rsc', $url);
    }
}
