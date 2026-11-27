<?php

declare(strict_types=1);

namespace Xentibill\Services\Payments;

use RuntimeException;
use Xentibill\Core\Config;
use Xentibill\Core\HttpClient;

/**
 * Safaricom Daraja API client (STK push, STK query, C2B URL registration).
 *
 * @phpstan-type MpesaConfig array{mpesa_type?:string,mpesa_shortcode?:string,mpesa_till?:string,mpesa_passkey?:string,mpesa_consumer_key?:string,mpesa_consumer_secret?:string}
 */
final class Daraja
{
    /** @var array<string,array{token:string,expires:int}> */
    private static array $tokens = [];

    /** @param array<string,mixed> $cfg tenant settings */
    public function __construct(private array $cfg)
    {
        foreach (['mpesa_shortcode', 'mpesa_consumer_key', 'mpesa_consumer_secret'] as $k) {
            if (empty($cfg[$k])) {
                throw new RuntimeException('M-Pesa is not configured. Add your Daraja credentials in Settings.');
            }
        }
    }

    public static function baseUrl(): string
    {
        return Config::get('MPESA_ENV', 'sandbox') === 'production'
            ? 'https://api.safaricom.co.ke'
            : 'https://sandbox.safaricom.co.ke';
    }

    public function token(): string
    {
        $key = (string) $this->cfg['mpesa_consumer_key'];
        if (isset(self::$tokens[$key]) && self::$tokens[$key]['expires'] > time() + 60) {
            return self::$tokens[$key]['token'];
        }
        $r = HttpClient::request('GET', self::baseUrl() . '/oauth/v1/generate?grant_type=client_credentials', [
            'Authorization' => 'Basic ' . base64_encode($key . ':' . $this->cfg['mpesa_consumer_secret']),
        ]);
        $json = json_decode($r['body'], true);
        if ($r['status'] !== 200 || empty($json['access_token'])) {
            throw new RuntimeException('Daraja auth failed (' . $r['status'] . ')');
        }
        self::$tokens[$key] = ['token' => $json['access_token'], 'expires' => time() + (int) ($json['expires_in'] ?? 3599)];
        return $json['access_token'];
    }

    public static function password(string $shortcode, string $passkey, string $timestamp): string
    {
        return base64_encode($shortcode . $passkey . $timestamp);
    }

    /**
     * Send an STK push. Returns the CheckoutRequestID.
     */
    public function stkPush(string $phone, int $amount, string $accountRef, string $description, string $callbackUrl): string
    {
        $timestamp = date('YmdHis');
        $shortcode = (string) $this->cfg['mpesa_shortcode'];
        $isTill = ($this->cfg['mpesa_type'] ?? 'paybill') === 'till';
        $payload = [
            'BusinessShortCode' => $shortcode,
            'Password' => self::password($shortcode, (string) ($this->cfg['mpesa_passkey'] ?? ''), $timestamp),
            'Timestamp' => $timestamp,
            'TransactionType' => $isTill ? 'CustomerBuyGoodsOnline' : 'CustomerPayBillOnline',
            'Amount' => max(1, $amount),
            'PartyA' => $phone,
            'PartyB' => $isTill ? (string) ($this->cfg['mpesa_till'] ?? $shortcode) : $shortcode,
            'PhoneNumber' => $phone,
            'CallBackURL' => $callbackUrl,
            'AccountReference' => substr($accountRef, 0, 12),
            'TransactionDesc' => substr($description, 0, 13),
        ];
        $r = HttpClient::postJson(self::baseUrl() . '/mpesa/stkpush/v1/processrequest', $payload, [
            'Authorization' => 'Bearer ' . $this->token(),
        ]);
        if ($r['status'] !== 200 || ($r['json']['ResponseCode'] ?? '') !== '0') {
            $msg = $r['json']['errorMessage'] ?? $r['json']['ResponseDescription'] ?? ('HTTP ' . $r['status']);
            throw new RuntimeException('STK push failed: ' . $msg);
        }
        return (string) $r['json']['CheckoutRequestID'];
    }

    /** @return array<string,mixed> Daraja STK query response */
    public function stkQuery(string $checkoutRequestId): array
    {
        $timestamp = date('YmdHis');
        $shortcode = (string) $this->cfg['mpesa_shortcode'];
        $r = HttpClient::postJson(self::baseUrl() . '/mpesa/stkpushquery/v1/query', [
            'BusinessShortCode' => $shortcode,
            'Password' => self::password($shortcode, (string) ($this->cfg['mpesa_passkey'] ?? ''), $timestamp),
            'Timestamp' => $timestamp,
            'CheckoutRequestID' => $checkoutRequestId,
        ], ['Authorization' => 'Bearer ' . $this->token()]);
        return $r['json'];
    }

    /** @return array<string,mixed> */
    public function registerC2bUrls(string $confirmationUrl, string $validationUrl): array
    {
        $r = HttpClient::postJson(self::baseUrl() . '/mpesa/c2b/v1/registerurl', [
            'ShortCode' => (string) $this->cfg['mpesa_shortcode'],
            'ResponseType' => 'Completed',
            'ConfirmationURL' => $confirmationUrl,
            'ValidationURL' => $validationUrl,
        ], ['Authorization' => 'Bearer ' . $this->token()]);
        if ($r['status'] !== 200) {
            throw new RuntimeException('C2B registration failed: ' . ($r['json']['errorMessage'] ?? $r['body']));
        }
        return $r['json'];
    }
}
