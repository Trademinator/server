<?php

namespace App\Domain\Commercial\Payments;

interface PaymentProvider
{
    /** @return array{id:string,url:?string} */
    public function checkout(object $checkout): array;

    /** @return array{status:string,receipt?:array,method?:array,country?:string} */
    public function inspectCheckout(object $checkout, bool $mayCapture): array;

    /** @return array{id:string,status:string,receipt?:array} */
    public function charge(object $attempt, object $purchase, array $method): array;

    /** @return array{status:string,receipt?:array} */
    public function inspectCharge(object $attempt, object $purchase): array;

    /** Resolve an earlier failure and prevent its later capture before starting another attempt. */
    public function prepareRetry(object $attempt, object $purchase): array;

    /** Authenticate the raw payload; never trust browser-supplied payment evidence. */
    public function verifyWebhook(string $environment, string $body, array $headers): array;
}
