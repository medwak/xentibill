<?php

declare(strict_types=1);

namespace Xentibill\Services\Network;

use RuntimeException;

/**
 * Minimal MikroTik RouterOS API client (plain API, port 8728, RouterOS >= 6.43 login).
 * Used over the WireGuard tunnel for health checks and as a fallback to kick sessions.
 */
final class RouterOsApi
{
    /** @var resource|null */
    private $socket = null;

    public function connect(string $host, string $user, string $password, int $port = 8728, int $timeout = 5): void
    {
        $sock = @stream_socket_client("tcp://$host:$port", $errno, $errstr, $timeout);
        if ($sock === false) {
            throw new RuntimeException("RouterOS API connect to $host failed: $errstr");
        }
        stream_set_timeout($sock, $timeout);
        $this->socket = $sock;
        $this->command('/login', ['name' => $user, 'password' => $password]);
    }

    public function close(): void
    {
        if (is_resource($this->socket)) {
            fclose($this->socket);
        }
        $this->socket = null;
    }

    /**
     * Run a command and return the !re replies as associative arrays.
     * @param array<string,string> $args   =key=value attribute words
     * @param array<string,string> $query  ?key=value query words
     * @return list<array<string,string>>
     */
    public function command(string $path, array $args = [], array $query = []): array
    {
        $words = [$path];
        foreach ($args as $k => $v) {
            $words[] = '=' . $k . '=' . $v;
        }
        foreach ($query as $k => $v) {
            $words[] = '?' . $k . '=' . $v;
        }
        $this->writeSentence($words);

        $replies = [];
        while (true) {
            $sentence = $this->readSentence();
            $type = array_shift($sentence);
            $attrs = self::parseAttributes($sentence);
            if ($type === '!re') {
                $replies[] = $attrs;
            } elseif ($type === '!trap' || $type === '!fatal') {
                throw new RuntimeException('RouterOS: ' . ($attrs['message'] ?? 'error'));
            } elseif ($type === '!done') {
                return $replies;
            }
        }
    }

    /** @param list<string> $words */
    private function writeSentence(array $words): void
    {
        $data = '';
        foreach ($words as $w) {
            $data .= self::encodeLength(strlen($w)) . $w;
        }
        $data .= "\0";
        if (!is_resource($this->socket) || fwrite($this->socket, $data) === false) {
            throw new RuntimeException('RouterOS API write failed');
        }
    }

    /** @return list<string> */
    private function readSentence(): array
    {
        $words = [];
        while (true) {
            $len = $this->readLength();
            if ($len === 0) {
                return $words;
            }
            $words[] = $this->readBytes($len);
        }
    }

    private function readLength(): int
    {
        $b = ord($this->readBytes(1));
        if (($b & 0x80) === 0x00) {
            return $b;
        }
        if (($b & 0xC0) === 0x80) {
            return (($b & ~0xC0) << 8) + ord($this->readBytes(1));
        }
        if (($b & 0xE0) === 0xC0) {
            $r = $this->readBytes(2);
            return (($b & ~0xE0) << 16) + (ord($r[0]) << 8) + ord($r[1]);
        }
        if (($b & 0xF0) === 0xE0) {
            $r = $this->readBytes(3);
            return (($b & ~0xF0) << 24) + (ord($r[0]) << 16) + (ord($r[1]) << 8) + ord($r[2]);
        }
        $r = $this->readBytes(4);
        return (ord($r[0]) << 24) + (ord($r[1]) << 16) + (ord($r[2]) << 8) + ord($r[3]);
    }

    private function readBytes(int $n): string
    {
        $buf = '';
        while (strlen($buf) < $n) {
            $chunk = is_resource($this->socket) ? fread($this->socket, $n - strlen($buf)) : false;
            if ($chunk === false || $chunk === '') {
                throw new RuntimeException('RouterOS API read failed or timed out');
            }
            $buf .= $chunk;
        }
        return $buf;
    }

    public static function encodeLength(int $len): string
    {
        if ($len < 0x80) {
            return chr($len);
        }
        if ($len < 0x4000) {
            $len |= 0x8000;
            return chr(($len >> 8) & 0xFF) . chr($len & 0xFF);
        }
        if ($len < 0x200000) {
            $len |= 0xC00000;
            return chr(($len >> 16) & 0xFF) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF);
        }
        if ($len < 0x10000000) {
            $len |= 0xE0000000;
            return chr(($len >> 24) & 0xFF) . chr(($len >> 16) & 0xFF) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF);
        }
        return chr(0xF0) . chr(($len >> 24) & 0xFF) . chr(($len >> 16) & 0xFF) . chr(($len >> 8) & 0xFF) . chr($len & 0xFF);
    }

    /**
     * @param list<string> $words
     * @return array<string,string>
     */
    public static function parseAttributes(array $words): array
    {
        $out = [];
        foreach ($words as $w) {
            if ($w !== '' && $w[0] === '=') {
                $pos = strpos($w, '=', 1);
                if ($pos !== false) {
                    $out[substr($w, 1, $pos - 1)] = substr($w, $pos + 1);
                }
            }
        }
        return $out;
    }
}
