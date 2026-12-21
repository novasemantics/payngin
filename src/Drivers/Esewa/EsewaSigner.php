<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Drivers\Esewa;

final class EsewaSigner
{
    public function signRequest(string $totalAmount, string $transactionUuid, string $productCode, string $secretKey): string
    {
        $message = "total_amount={$totalAmount},transaction_uuid={$transactionUuid},product_code={$productCode}";

        return base64_encode(hash_hmac('sha256', $message, $secretKey, true));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function verifyResponse(array $data, string $secretKey): bool
    {
        $signedFieldNames = $data['signed_field_names'] ?? null;
        $signature = $data['signature'] ?? null;

        if (! is_string($signedFieldNames) || ! is_string($signature) || $signedFieldNames === '' || $signature === '') {
            return false;
        }

        $names = array_map(static fn (string $name): string => trim($name), explode(',', $signedFieldNames));
        $parts = [];

        foreach ($names as $name) {
            if ($name === '' || ! array_key_exists($name, $data)) {
                return false;
            }

            $value = $data[$name];

            if (! is_scalar($value)) {
                return false;
            }

            $parts[] = $name.'='.(string) $value;
        }

        $expected = base64_encode(hash_hmac('sha256', implode(',', $parts), $secretKey, true));

        return hash_equals($expected, $signature);
    }
}
