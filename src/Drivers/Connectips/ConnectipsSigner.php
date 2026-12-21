<?php

declare(strict_types=1);

namespace Novasemantics\Payngin\Drivers\Connectips;

final class ConnectipsSigner
{
    /**
     * @param  array{MERCHANTID: string, APPID: string, APPNAME: string, TXNID: string, TXNDATE: string, TXNCRNCY: string, TXNAMT: string, REFERENCEID: string, REMARKS: string, PARTICULARS: string}  $fields
     */
    public function initiationMessage(array $fields): string
    {
        return 'MERCHANTID='.$fields['MERCHANTID']
            .',APPID='.$fields['APPID']
            .',APPNAME='.$fields['APPNAME']
            .',TXNID='.$fields['TXNID']
            .',TXNDATE='.$fields['TXNDATE']
            .',TXNCRNCY='.$fields['TXNCRNCY']
            .',TXNAMT='.$fields['TXNAMT']
            .',REFERENCEID='.$fields['REFERENCEID']
            .',REMARKS='.$fields['REMARKS']
            .',PARTICULARS='.$fields['PARTICULARS']
            .',TOKEN=TOKEN';
    }

    public function validationMessage(string $merchantId, string $appId, string $referenceId, string $txnAmt): string
    {
        return 'MERCHANTID='.$merchantId.',APPID='.$appId.',REFERENCEID='.$referenceId.',TXNAMT='.$txnAmt;
    }

    public function sign(
        string $message,
        ?string $certificatePath,
        ?string $certificatePassword,
        ?string $privateKeyPath,
    ): string {
        $this->clearErrors();

        $privateKey = $this->loadPrivateKey($certificatePath, $certificatePassword, $privateKeyPath);

        $signature = '';

        if (! @openssl_sign($message, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
            $this->clearErrors();

            throw new ConnectipsSignerException('Unable to sign the ConnectIPS request.');
        }

        $this->clearErrors();

        return base64_encode($signature);
    }

    private function loadPrivateKey(?string $certificatePath, ?string $certificatePassword, ?string $privateKeyPath): \OpenSSLAsymmetricKey
    {
        if ($privateKeyPath !== null && $privateKeyPath !== '') {
            $contents = @file_get_contents($privateKeyPath);

            if ($contents === false) {
                throw new ConnectipsSignerException('Unable to read the ConnectIPS private key file.');
            }

            $key = @openssl_pkey_get_private($contents);

            if ($key === false) {
                $this->clearErrors();

                throw new ConnectipsSignerException('Unable to parse the ConnectIPS private key.');
            }

            return $key;
        }

        if ($certificatePath === null || $certificatePath === '' || $certificatePassword === null) {
            throw new ConnectipsSignerException('ConnectIPS certificate path and password are required.');
        }

        $pfx = @file_get_contents($certificatePath);

        if ($pfx === false) {
            throw new ConnectipsSignerException('Unable to read the ConnectIPS certificate file.');
        }

        $certificates = [];

        if (! @openssl_pkcs12_read($pfx, $certificates, $certificatePassword)) {
            $this->clearErrors();

            throw new ConnectipsSignerException('Unable to open the ConnectIPS certificate. Check the file and password, export an OpenSSL 3 AES PFX with legacy PBE options, or configure private_key_path.');
        }

        $keyString = $certificates['pkey'] ?? null;

        if (! is_string($keyString) || $keyString === '') {
            throw new ConnectipsSignerException('The ConnectIPS certificate does not contain a private key.');
        }

        $key = @openssl_pkey_get_private($keyString);

        if ($key === false) {
            $this->clearErrors();

            throw new ConnectipsSignerException('Unable to load the private key from the ConnectIPS certificate.');
        }

        return $key;
    }

    private function clearErrors(): void
    {
        while (openssl_error_string() !== false) {
            // Drain OpenSSL's error queue so stale errors never leak into later operations.
        }
    }
}
