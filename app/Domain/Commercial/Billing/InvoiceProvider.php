<?php

namespace App\Domain\Commercial\Billing;

/** Replace this boundary when the OKay billing service is available. */
interface InvoiceProvider
{
    /** @param list<object> $documents */
    public function pdf(array $documents): string;
}
