<?php

namespace App\Services\Sms;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Community Ads SMS gateway (SOAP 1.2 "SendSMS"), the same call the old PHP script made.
 * Credentials come from config/services.php → sms (.env only).
 */
class CommunityAdsSms
{
    public function isEnabled(): bool
    {
        return (string) config('services.sms.username') !== '' && (string) config('services.sms.password') !== '';
    }

    /**
     * @param  string  $receiver  international format without "+", e.g. 201012345678
     *
     * @throws RuntimeException when the gateway can't be reached or answers with an error
     */
    public function send(string $receiver, string $text): void
    {
        $config = config('services.sms');
        $xml = $this->envelope([
            'UserName' => (string) $config['username'],
            'Password' => (string) $config['password'],
            'SMSText' => $text,
            'SMSLang' => (string) $config['language'],
            'SMSSender' => (string) $config['sender'],
            'SMSReceiver' => $receiver,
            'SMSID' => (string) Str::uuid(),
        ]);

        try {
            $response = Http::withBody($xml, 'application/soap+xml; charset=utf-8')
                ->connectTimeout(5)
                ->timeout(15)
                ->post((string) $config['url']);
        } catch (ConnectionException $exception) {
            throw new RuntimeException('SMS gateway unreachable: '.$exception->getMessage(), previous: $exception);
        }

        if ($response->failed() || str_contains($response->body(), 'soap:Fault')) {
            throw new RuntimeException("SMS gateway answered HTTP {$response->status()}.");
        }
    }

    /**
     * @param  array<string, string>  $fields
     */
    private function envelope(array $fields): string
    {
        $body = '';
        foreach ($fields as $name => $value) {
            $body .= "<{$name}>".htmlspecialchars($value, ENT_XML1 | ENT_COMPAT, 'UTF-8')."</{$name}>";
        }

        return '<?xml version="1.0" encoding="utf-8"?>'
            .'<soap12:Envelope xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance" '
            .'xmlns:xsd="http://www.w3.org/2001/XMLSchema" '
            .'xmlns:soap12="http://www.w3.org/2003/05/soap-envelope">'
            .'<soap12:Body><SendSMS xmlns="http://tempuri.org/">'.$body.'</SendSMS></soap12:Body>'
            .'</soap12:Envelope>';
    }
}
