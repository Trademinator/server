<?php

namespace App\Domain\Commercial;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final class ClientCreditResponse
{
    public function __construct(private readonly CreditBalanceCache $balances) {}

    public function append(Request $request, Response $response): Response
    {
        if (! $request->attributes->has('client_api_key_id') || ! $response instanceof JsonResponse) {
            return $response;
        }
        try {
            $balance = $this->balances->balance($request->user());
        } catch (Throwable $error) {
            report($error);
            $balance = null;
        }
        $data = $response->getData(true);
        $data['meta']['credits'] = ['balance' => $balance];
        $response->setData($data);
        $response->headers->set('Cache-Control', 'private, no-store');
        $response->headers->set('X-Trademinator-API-Version', '1');

        return $response;
    }
}
