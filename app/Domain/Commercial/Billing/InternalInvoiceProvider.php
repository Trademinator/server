<?php

namespace App\Domain\Commercial\Billing;

use App\Domain\Commercial\CreditPackages;

/** Self-contained, paginated PDF output; no remote assets or executable HTML. */
final class InternalInvoiceProvider implements InvoiceProvider
{
    public function pdf(array $documents): string
    {
        $pages = [];
        foreach ($documents as $document) {
            $snapshot = json_decode($document->snapshot, true, flags: JSON_THROW_ON_ERROR);
            $lines = [$document->environment === 'sandbox' ? 'TEST DOCUMENT - NO REAL PAYMENT' : 'OKay Inc.',
                strtoupper(str_replace('_', ' ', $document->kind)).' '.$document->number,
                'Issued: '.$document->created_at.' UTC', ''];
            foreach (['issuer' => 'From', 'buyer' => 'Bill to'] as $key => $label) {
                $lines[] = $label.':';
                foreach ($snapshot[$key] ?? [] as $field => $value) {
                    if (is_scalar($value) && $value !== '' && $value !== false) {
                        $lines[] = str_replace('_', ' ', $field).': '.$value;
                    }
                }
                $lines[] = '';
            }
            $lines[] = ($snapshot['package'] ?? 'Credit purchase').' - '.($snapshot['credits'] ?? 0).' credits';
            $lines[] = 'Subtotal: '.$document->currency.' '.CreditPackages::money($document->subtotal_minor);
            foreach ($snapshot['taxes'] ?? [] as $tax) {
                $lines[] = $tax['name'].': '.$document->currency.' '.CreditPackages::money($tax['amount_minor']);
            }
            $lines[] = 'Tax: '.$document->currency.' '.CreditPackages::money($document->tax_minor);
            $lines[] = 'Total: '.$document->currency.' '.CreditPackages::money($document->total_minor);
            $lines[] = 'Provider: '.($snapshot['receipt']['provider'] ?? '').' / '.($snapshot['receipt']['reference'] ?? '');
            $lines[] = 'Paid at: '.($snapshot['receipt']['occurred_at'] ?? '');
            $lines[] = 'Credit balance at issue: '.($snapshot['balance'] ?? '');
            if ($document->original_id) {
                $lines[] = 'Original document: '.($snapshot['original_number'] ?? $document->original_id);
            }
            if (! empty($snapshot['reason'])) {
                $lines[] = 'Reason: '.$snapshot['reason'];
            }
            $wrapped = [];
            foreach ($lines as $line) {
                foreach (explode("\n", wordwrap(str_replace(["\r", "\t"], ' ', $line), 90, "\n", true)) as $part) {
                    $wrapped[] = $part;
                }
            }
            foreach (array_chunk($wrapped, 46) as $chunk) {
                $pages[] = $chunk;
            }
        }
        return $this->renderPages($pages);
    }

    public function renderPages(array $pages): string
    {
        $objects = [1 => '<< /Type /Catalog /Pages 2 0 R >>', 2 => '',
            3 => '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>'];
        $kids = [];
        foreach ($pages as $index => $lines) {
            $page = 4 + $index * 2;
            $stream = "BT /F1 10 Tf 48 790 Td 15 TL\n";
            foreach ($lines as $line) {
                $text = iconv('UTF-8', 'Windows-1252//TRANSLIT', $line);
                $text = preg_replace('/[\x00-\x1f\x7f]/', '', $text === false ? '' : $text);
                $stream .= '('.str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $text).") Tj T*\n";
            }
            $stream .= 'ET';
            $kids[] = "$page 0 R";
            $objects[$page] = '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 595 842] /Resources << /Font << /F1 3 0 R >> >> /Contents '.($page + 1).' 0 R >>';
            $objects[$page + 1] = '<< /Length '.strlen($stream).">>\nstream\n".$stream."\nendstream";
        }
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids).'] /Count '.count($kids).' >>';
        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($pdf);
            $pdf .= "$id 0 obj\n$body\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= 'xref'."\n0 ".count($offsets)."\n0000000000 65535 f \n";
        foreach (array_slice($offsets, 1) as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }

        return $pdf.'trailer << /Size '.count($offsets)." /Root 1 0 R >>\nstartxref\n$xref\n%%EOF\n";
    }
}
