<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Drivers\Fonepay;

final class FonepaySigner
{
    public function requestDv(
        string $pid,
        string $prn,
        string $amount,
        string $currency,
        string $date,
        string $remarks1,
        string $remarks2,
        string $returnUrl,
        string $secret,
    ): string {
        return $this->hmacUpper(implode(',', [$pid, 'P', $prn, $amount, $currency, $date, $remarks1, $remarks2, $returnUrl]), $secret);
    }

    public function responseDv(
        string $prn,
        string $pid,
        string $ps,
        string $rc,
        string $uid,
        string $bc,
        string $ini,
        string $paidAmount,
        string $requestedAmount,
        string $secret,
    ): string {
        return $this->hmacUpper(implode(',', [$prn, $pid, $ps, $rc, $uid, $bc, $ini, $paidAmount, $requestedAmount]), $secret);
    }

    public function legacyVerificationDv(
        string $pid,
        string $amount,
        string $prn,
        string $bid,
        string $uid,
        string $secret,
    ): string {
        return $this->hmacUpper(implode(',', [$pid, $amount, $prn, $bid, $uid]), $secret);
    }

    public function txnVerificationAuth(
        string $username,
        string $password,
        string $path,
        string $body,
        string $secret,
    ): string {
        return hash_hmac(
            'sha512',
            implode(',', [$username, $password, 'POST', 'application/json', $path, $body]),
            $secret,
        );
    }

    /**
     * @param  list<string>  $values
     */
    public function dataValidation(array $values, string $secret): string
    {
        return hash_hmac('sha512', implode(',', $values), $secret);
    }

    private function hmacUpper(string $message, string $secret): string
    {
        return strtoupper(hash_hmac('sha512', $message, $secret));
    }
}
