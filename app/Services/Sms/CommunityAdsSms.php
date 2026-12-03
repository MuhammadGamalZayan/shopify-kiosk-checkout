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
     * @param  string  $receiver  the number as the old script sent it, e.g. 1012345678
     *
     * @throws RuntimeException when the gateway can't be reached or answers with an error
     */
    public function send(string $receiver, string $text): void
    {
        $config = config('services.sms');

        // Say clearly what is missing instead of failing with an obscure HTTP error.
        $missing = array_keys(array_filter([
            'SMS_SOAP_URL' => (string) $config['url'] === '',
            'SMS_SENDER' => (string) $config['sender'] === '',
        ]));
        if ($missing !== []) {
            throw new RuntimeException('SMS is not set up: '.implode(', ', $missing).' missing in .env.');
        }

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
            // The gateway's own words (e.g. a wrong password or sender name) go to the log.
            $reason = trim(strip_tags((string) preg_replace('/<\?xml[^>]*>/', '', $response->body())));
            throw new RuntimeException("SMS gateway answered HTTP {$response->status()}: ".mb_substr($reason, 0, 300));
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
