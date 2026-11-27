<?php

declare(strict_types=1);

namespace Xentibill\Services\Network;

use RuntimeException;
use Xentibill\Core\Config;
use Xentibill\Core\Crypto;
use Xentibill\Core\Db;

/**
 * Kicks live sessions so routers re-authenticate against RADIUS (new speed, suspension, expiry).
 * Drivers: radclient (RFC 5176 Disconnect-Request over the VPN), api (RouterOS API), log.
 */
final class CoaService
{
    private Db $db;

    public function __construct(?Db $db = null)
    {
        $this->db = $db ?? Db::get();
    }

    /** @return list<array<string,mixed>> open sessions for this user on the tenant's routers */
    public function openSessions(int $tenantId, string $username): array
    {
        return $this->db->all(
            "SELECT a.radacctid, a.acctsessionid, a.username, a.framedipaddress, a.callingstationid,
                    host(r.vpn_ip) AS nas_ip, r.id AS router_id, r.radius_secret, r.api_user, r.api_pass_enc,
                    r.services
               FROM radacct a JOIN routers r ON r.vpn_ip = a.nasipaddress
              WHERE r.tenant_id = :t AND a.username = :u AND a.acctstoptime IS NULL",
            ['t' => $tenantId, 'u' => $username]
        );
    }

    /** Returns how many sessions were disconnected. */
    public function disconnect(int $tenantId, string $username): int
    {
        $driver = (string) Config::get('COA_DRIVER', 'radclient');
        $count = 0;
        foreach ($this->openSessions($tenantId, $username) as $s) {
            match ($driver) {
                'api' => $this->viaApi($s),
                'log' => $this->log($s),
                default => $this->viaRadclient($s),
            };
            $count++;
        }
        return $count;
    }

    /** @param array<string,mixed> $s */
    private function viaRadclient(array $s): void
    {
        $attrs = sprintf("User-Name = \"%s\"\nAcct-Session-Id = \"%s\"\n", addcslashes((string) $s['username'], '"\\'), addcslashes((string) $s['acctsessionid'], '"\\'));
        if (!empty($s['framedipaddress'])) {
            $attrs .= sprintf("Framed-IP-Address = %s\n", $s['framedipaddress']);
        }
        $cmd = sprintf(
            'radclient -r 2 -t 3 %s disconnect %s',
            escapeshellarg($s['nas_ip'] . ':3799'),
            escapeshellarg((string) $s['radius_secret'])
        );
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            throw new RuntimeException('Could not run radclient');
        }
        fwrite($pipes[0], $attrs);
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);
        if ($code !== 0 || !str_contains($out, 'Disconnect-ACK')) {
            // NAK usually means the session is already gone; fall back to the API anyway.
            $this->viaApi($s);
        }
    }

    /** @param array<string,mixed> $s */
    private function viaApi(array $s): void
    {
        $api = new RouterOsApi();
        $api->connect((string) $s['nas_ip'], (string) $s['api_user'], (string) Crypto::decrypt((string) $s['api_pass_enc']));
        try {
            foreach (['/ppp/active', '/ip/hotspot/active'] as $menu) {
                foreach ($api->command($menu . '/print', ['.proplist' => '.id'], ['user' => (string) $s['username']]) as $row) {
                    $api->command($menu . '/remove', ['.id' => $row['.id']]);
                }
                if ($menu === '/ppp/active') {
                    // PPPoE uses "name" rather than "user"
                    foreach ($api->command($menu . '/print', ['.proplist' => '.id'], ['name' => (string) $s['username']]) as $row) {
                        $api->command($menu . '/remove', ['.id' => $row['.id']]);
                    }
                }
            }
        } finally {
            $api->close();
        }
    }

    /** @param array<string,mixed> $s */
    private function log(array $s): void
    {
        $dir = XB_ROOT . '/storage/logs';
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($dir . '/coa.log', sprintf("[%s] disconnect %s on %s\n", date('c'), $s['username'], $s['nas_ip']), FILE_APPEND);
    }
}
