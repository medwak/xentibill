<?php

declare(strict_types=1);

namespace Xentibill\Core;

use RuntimeException;

/** Minimal cURL client. Tests can swap in a fake via HttpClient::fake(). */
class HttpClient
{
    /** @var null|callable(string,string,array,?string):array{status:int,body:string} */
    private static $fake = null;

    /** @param null|callable(string,string,array,?string):array{status:int,body:string} $handler */
    public static function fake(?callable $handler): void
    {
        self::$fake = $handler;
    }

    /**
     * @param array<string,string> $headers
     * @return array{status:int,body:string}
     */
    public static function request(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 30): array
    {
        if (self::$fake !== null) {
            return (self::$fake)($method, $url, $headers, $body);
        }
        $ch = curl_init($url);
        $hdrs = [];
        foreach ($headers as $k => $v) {
            $hdrs[] = "$k: $v";
        }
        curl_setopt_array($ch, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => $hdrs,
            CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 10,
        ]);
        if ($body !== null) {
            curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        }
        $resp = curl_exec($ch);
        if ($resp === false) {
            $err = curl_error($ch);
            curl_close($ch);
            throw new RuntimeException("HTTP request failed: $err");
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        return ['status' => $status, 'body' => (string) $resp];
    }

    /**
     * @param array<string,mixed> $payload
     * @param array<string,string> $headers
     * @return array{status:int,body:string,json:array<string,mixed>}
     */
    public static function postJson(string $url, array $payload, array $headers = []): array
    {
        $r = self::request('POST', $url, $headers + ['Content-Type' => 'application/json'], json_encode($payload));
        $r['json'] = (array) (json_decode($r['body'], true) ?? []);
        return $r;
    }
}
