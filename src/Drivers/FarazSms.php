<?php

namespace Extenbox\Notify\Drivers;

use Extenbox\Notify\Contracts\SmsResponse;

/**
 * درایور فراز اس‌ام‌اس
 * https://api.iranpayamak.com
 * https://docs.farazsms.com
 */
class FarazSms extends BaseDriver
{
    public function getName(): string
    {
        return 'farazsms';
    }

    protected function defaultHeaders(): array
    {
        return [
            'Accept'       => 'application/json',
            'Content-Type' => 'application/json',
            'Api-Key'      => $this->config['api_key'] ?? '',
        ];
    }

    public function sendNormal(string|array $to, string $message): SmsResponse
    {
        $response = $this->post('ws/v1/sms/simple', [
            'text'          => $message,
            'recipients'    => $this->formatRecipients($to),
            'line_number'   => $this->getSender(),
            'number_format' => $this->numberFormat(),
        ], $this->defaultHeaders());

        return $this->toSmsResponse($response);
    }

    public function sendPattern(string|array $to, string $patternCode, array $variables): SmsResponse
    {
        $recipients = $this->formatRecipients($to);

        $response = $this->post('ws/v1/sms/pattern', [
            'code'          => $patternCode,
            'recipient'     => $recipients[0] ?? '',
            'attributes'    => $this->formatAttributes($variables),
            'line_number'   => $this->getSender(),
            'number_format' => $this->numberFormat(),
        ], $this->defaultHeaders());

        return $this->toSmsResponse($response);
    }

    /**
     * دریافت موجودی حساب
     */
    public function credit(): array
    {
        return $this->get('ws/v1/account/balance', [], $this->defaultHeaders());
    }

    public function getCredit(): array
    {
        return $this->credit();
    }

    protected function formatAttributes(array $variables): array|\stdClass
    {
        if ($variables === []) {
            return new \stdClass();
        }

        $attributes = [];
        foreach ($variables as $key => $value) {
            $attributes[(string) $key] = is_scalar($value) || $value === null
                ? (string) $value
                : $value;
        }

        return $attributes;
    }

    protected function numberFormat(): string
    {
        $format = strtolower((string) ($this->config['number_format'] ?? 'english'));

        return in_array($format, ['english', 'persian'], true) ? $format : 'english';
    }

    protected function formatRecipients(string|array $to): array
    {
        $phones = is_array($to) ? $to : [$to];

        return array_map(fn($phone) => $this->formatRecipient((string) $phone), $phones);
    }

    /**
     * فراز اس‌ام‌اس شماره را به شکل 09XXXXXXXXX می‌پذیرد.
     */
    protected function formatRecipient(string $phone): string
    {
        $digits = preg_replace('/\D/', '', $phone) ?? '';

        if (str_starts_with($digits, '0098')) {
            $digits = substr($digits, 4);
        } elseif (str_starts_with($digits, '98')) {
            $digits = substr($digits, 2);
        }

        if (str_starts_with($digits, '9') && strlen($digits) === 10) {
            $digits = '0' . $digits;
        }

        return $digits;
    }

    protected function toSmsResponse(array $response): SmsResponse
    {
        if (isset($response['error'])) {
            return SmsResponse::failure(
                (string) $response['error'],
                isset($response['code']) && is_numeric($response['code']) ? (int) $response['code'] : null,
                $response
            );
        }

        if (($response['status'] ?? null) === 'success') {
            return SmsResponse::success($response['data'] ?? $response);
        }

        return SmsResponse::failure(
            $this->responseMessage($response),
            null,
            $response
        );
    }

    protected function responseMessage(array $response): string
    {
        $message = $response['message'] ?? $response['messages'] ?? null;

        if (is_array($message)) {
            $flattened = [];
            array_walk_recursive($message, function ($value) use (&$flattened) {
                if (is_scalar($value) && (string) $value !== '') {
                    $flattened[] = (string) $value;
                }
            });

            $message = $flattened !== [] ? implode(' ', $flattened) : null;
        }

        if (is_string($message) && $message !== '') {
            return $message;
        }

        return 'خطای ناشناخته';
    }
}
