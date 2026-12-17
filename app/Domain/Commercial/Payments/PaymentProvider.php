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

    /** Read-only monetary authority. Includes completed/pending refunds, fees and disputes. */
    public function inspectFinance(object $purchase, string $environment, string $reference, string $type): array;

    /** Refunds always use a durable, provider-scoped idempotency key. */
    public function refund(object $state, object $request): array;

    public function inspectRefund(object $state, string $reference): array;

    /** @return array{items:array,next:?string} */
    public function transactions(string $environment, string $from, string $to, ?string $cursor): array;
}
