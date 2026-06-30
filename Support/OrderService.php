<?php

namespace Paymenter\Extensions\Servers\ReliableSite\Support;

use App\Helpers\ExtensionHelper;
use App\Models\Service;
use Exception;
use Illuminate\Support\Facades\Log;
use Paymenter\Extensions\Servers\ReliableSite\ReliableSite;

/**
 * Builds and submits ReliableSite Order API orders for a pending service.
 *
 * Ported from the WHMCS reference module (rspanel.php + helper.php
 * rs_buildCreateOrderRequest). The order is placed against the reseller's
 * ReliableSite account; the customer has already paid the reseller through
 * Paymenter, so this is admin-initiated from the Pending Orders page.
 *
 * The service stays in its pending-assignment state after ordering — the
 * provisioned server is still assigned later via the existing Assign Server
 * action ({@see ServerAssignment}). The order is recorded as service properties
 * so the row can show "Ordered" and re-ordering is blocked.
 */
class OrderService
{
    private const ENV_PREFIX = 'rs_opt_';

    /**
     * Paymenter plan billing_period/billing_unit → Order API billingCycle enum.
     * Keyed "period|unit". Order API spelling differs from inventory pricing keys.
     */
    private const CYCLE_MAP = [
        '1|month' => 'monthly',
        '3|month' => 'quarterly',
        '6|month' => 'semiannually',
        '1|year' => 'annually',
        '2|year' => 'biennially',
        '3|year' => 'triennially',
    ];

    public function __construct(private readonly ReliableSite $module) {}

    /**
     * Place an Order API order for a pending service.
     *
     * @param  array  $opts  ['hostname' => string, 'paymentMethod' => string, 'promoCode' => ?string]
     *
     * @throws Exception with a human-readable message on any failure (the caller
     *                   surfaces it as a Filament notification).
     */
    public function placeOrder(Service $service, array $opts): array
    {
        $this->guard($service);

        $request = $this->buildRequest($service, $opts);

        $idempotencyKey = $this->idempotencyKey($service);

        $response = $this->module->orderClient()->createOrder($request, $idempotencyKey);

        if (!($response['success'] ?? false)) {
            $error = $response['errors'][0] ?? 'The ReliableSite Order API rejected the request.';
            $this->setProperty($service, 'rs_order_status', 'Order Status', 'failed');
            $this->setProperty($service, 'rs_order_last_error', 'Last Order Error', $error);

            throw new Exception($error);
        }

        $data = is_array($response['data'] ?? null) ? $response['data'] : [];
        $orderId = $data['orderId'] ?? null;
        $invoiceId = $data['invoiceId'] ?? null;

        $this->setProperty($service, 'rs_order_placed', 'Order Placed', '1');
        $this->setProperty($service, 'rs_order_status', 'Order Status', 'submitted');
        if ($orderId !== null) {
            $this->setProperty($service, 'rs_order_id', 'ReliableSite Order ID', (string) $orderId);
        }
        if ($invoiceId !== null) {
            $this->setProperty($service, 'rs_order_invoice_id', 'ReliableSite Invoice ID', (string) $invoiceId);
        }
        // Clear any stale failure note from a previous attempt.
        $service->properties()->where('key', 'rs_order_last_error')->delete();

        Log::info('ReliableSite Order API order placed', [
            'service_id' => $service->id,
            'rs_order_id' => $orderId,
            'replayed' => $data['replayed'] ?? null,
        ]);

        return $data;
    }

    private function guard(Service $service): void
    {
        $props = $this->rawProperties($service);

        if (($props['rs_order_placed'] ?? null) === '1') {
            throw new Exception('An order has already been placed for this service.');
        }
        if (!empty($props['rs_server_id'])) {
            throw new Exception('This service already has a server assigned; an order is not needed.');
        }
    }

    private function buildRequest(Service $service, array $opts): array
    {
        // productId — the inventory id stored on the product at import time.
        $inventoryId = (int) $service->product?->settings()->where('key', 'rs_inventory_id')->value('value');
        if ($inventoryId <= 0) {
            throw new Exception('This product is not linked to ReliableSite inventory (missing rs_inventory_id); an Order API order cannot be created.');
        }
        $request = ['productId' => $inventoryId];

        // billingCycle — from the service plan.
        $plan = $service->plan;
        $cycleKey = $plan ? ((int) $plan->billing_period . '|' . $plan->billing_unit) : '';
        if (!isset(self::CYCLE_MAP[$cycleKey])) {
            throw new Exception('This service\'s billing cycle is not supported by the Order API.');
        }
        $request['billingCycle'] = self::CYCLE_MAP[$cycleKey];

        // hostname — modal override, else the checkout-provided service property.
        $hostname = trim((string) ($opts['hostname'] ?? ''));
        if ($hostname === '') {
            $hostname = trim((string) ($this->rawProperties($service)['hostname'] ?? ''));
        }
        if ($hostname === '') {
            throw new Exception('A hostname is required to place the order.');
        }
        $request['hostname'] = $hostname;

        // paymentMethod — modal selection, else configured default.
        $paymentMethod = trim((string) ($opts['paymentMethod'] ?? ''));
        if ($paymentMethod === '') {
            $paymentMethod = trim((string) ($this->module->config('order_default_payment_method') ?? ''));
        }
        if ($paymentMethod === '') {
            throw new Exception('No payment method selected and no default is configured in the ReliableSite settings.');
        }
        $request['paymentMethod'] = $paymentMethod;

        // configOptions — { (string) group_id : (int) addon_id } from the customer's
        // native config-option selections, namespaced by the rs_opt_ env prefix.
        $request['configOptions'] = (object) $this->collectConfigOptions($service);

        $promo = trim((string) ($opts['promoCode'] ?? ''));
        if ($promo !== '') {
            $request['promoCode'] = $promo;
        }

        return $request;
    }

    /**
     * @return array<string,int> map of group_id => addon_id
     */
    private function collectConfigOptions(Service $service): array
    {
        $configOptions = [];
        foreach (ExtensionHelper::getServiceProperties($service) as $key => $value) {
            if (!str_starts_with((string) $key, self::ENV_PREFIX)) {
                continue;
            }
            $groupId = substr((string) $key, strlen(self::ENV_PREFIX));
            if ($groupId === '' || !is_numeric($groupId) || !is_numeric($value)) {
                continue;
            }
            $configOptions[(string) (int) $groupId] = (int) $value;
        }

        return $configOptions;
    }

    private function idempotencyKey(Service $service): string
    {
        $existing = $service->properties()->where('key', 'rs_order_idempotency_key')->value('value');
        if (is_string($existing) && $existing !== '') {
            return $existing;
        }

        $key = 'reliablesite-' . $service->id . '-' . bin2hex(random_bytes(8));
        $this->setProperty($service, 'rs_order_idempotency_key', 'Order Idempotency Key', $key);

        return $key;
    }

    /**
     * Raw service properties (key => value) without the config-option expansion.
     *
     * @return array<string,mixed>
     */
    private function rawProperties(Service $service): array
    {
        return $service->properties()->pluck('value', 'key')->toArray();
    }

    private function setProperty(Service $service, string $key, string $name, string $value): void
    {
        $service->properties()->updateOrCreate(
            ['key' => $key],
            ['name' => $name, 'value' => $value]
        );
    }
}
