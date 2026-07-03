<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Talks to the (simulated) external shipping provider when an order is
 * confirmed. Every request/response, success and failure is logged, and the
 * outcome is persisted on the order as `shipping_status`.
 */
class ShippingService
{
    public const STATUS_SHIPPED = 'shipped';

    public const STATUS_FAILED = 'failed';

    /**
     * Request a shipment for a confirmed order. Never throws - any failure
     * (HTTP error, timeout, connection failure) is caught, logged and
     * reflected in the returned/stored status so it never blocks the order
     * confirmation that triggered it.
     */
    public function requestShipment(Order $order): string
    {
        $payload = [
            'order_number' => $order->order_number,
            'tenant_id' => $order->tenant_id,
            'total' => $order->total,
        ];

        Log::info('Shipping requested', [
            'action' => 'Shipping Requested',
            'order_id' => $order->id,
            'tenant_id' => $order->tenant_id,
            'user_id' => auth()->id(),
            'payload' => $payload,
        ]);

        try {
            $response = Http::timeout((int) config('services.shipping.timeout'))
                ->retry(
                    (int) config('services.shipping.retry_times'),
                    (int) config('services.shipping.retry_delay_ms'),
                    throw: false // never throw on a bad HTTP status - we branch on successful() below instead
                )
                ->post(config('services.shipping.url'), $payload);

            if ($response->successful()) {
                Log::info('Shipping success', [
                    'action' => 'Shipping Success',
                    'order_id' => $order->id,
                    'tenant_id' => $order->tenant_id,
                    'user_id' => auth()->id(),
                    'status_code' => $response->status(),
                    'response' => $response->json(),
                ]);

                $status = self::STATUS_SHIPPED;
            } else {
                Log::warning('Shipping failure', [
                    'action' => 'Shipping Failure',
                    'order_id' => $order->id,
                    'tenant_id' => $order->tenant_id,
                    'user_id' => auth()->id(),
                    'status_code' => $response->status(),
                    'response' => $response->body(),
                ]);

                $status = self::STATUS_FAILED;
            }
        } catch (ConnectionException|RequestException $e) {
            Log::error('Shipping failure', [
                'action' => 'Shipping Failure',
                'order_id' => $order->id,
                'tenant_id' => $order->tenant_id,
                'user_id' => auth()->id(),
                'error' => $e->getMessage(),
            ]);

            $status = self::STATUS_FAILED;
        }

        $order->shipping_status = $status;
        $order->save();

        return $status;
    }
}
