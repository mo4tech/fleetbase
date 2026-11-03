<?php

namespace App\Observers;

use Fleetbase\FleetOps\Models\Order;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Makes sure every order carries a leg marker in `meta.ecom_type`.
 *
 * The receiving system cannot act on a status change without knowing which leg
 * the order is: both legs run the same flow and end on the same `completed`
 * code, so "completed" on its own means either "arrived at our hub" or
 * "arrived at the customer". `meta.ecom_type` is the only thing that tells
 * them apart, and the integration omits it on the orders that have no hub leg
 * at all - 95 of 1,262 over the 60 days to 3 Nov 2026.
 *
 * Those orders are not unlabelled by accident. They go straight from the
 * vendor to the customer and touch the hub at neither end, so neither
 * `inbound` nor `outbound` describes them; they are the on-demand shape and
 * had no name until now.
 *
 * Which side the hub sits on is therefore the whole rule:
 *
 *   dropoff is the hub  -> inbound     (vendor -> hub)
 *   pickup is the hub   -> outbound    (hub -> customer)
 *   neither             -> on_demand   (vendor -> customer, direct)
 *
 * That rule was checked against every order of the last 60 days before being
 * written: all 674 the integration calls `inbound` have the hub as their
 * dropoff, all 493 it calls `outbound` have it as their pickup, and no order
 * disagrees or has the hub at both ends. So this does not invent a
 * classification - it applies the one the integration already uses to the
 * orders it leaves out.
 *
 * Nothing already present is ever overwritten. If the integration sends an
 * ecom_type, that value stands, even if the topology would suggest otherwise:
 * the integration knows things about an order that Fleetbase does not, and a
 * disagreement is worth seeing in the data rather than silently correcting.
 */
class OrderMetaObserver
{
    /**
     * Default hub identifiers, used when `order-meta.hub_places` is unset.
     * Matched against a place's public_id and its name.
     */
    protected const DEFAULT_HUB_PLACES = ['place_fp59amk', 'Sorting Center'];

    /**
     * Handle the Order "creating" event.
     *
     * Deliberately `creating` rather than `created`: the value is written as
     * part of the insert, so it is there before anything can read the order.
     * Doing it afterwards would need a second write, and that write would
     * either fire another lifecycle event or have to be made quietly - which
     * would hide a real change from the console's activity log.
     */
    public function creating(Order $order): void
    {
        if (!config('order-meta.derive_ecom_type', true)) {
            return;
        }

        // The integration's value always wins.
        if (filled($order->getMeta('ecom_type'))) {
            return;
        }

        $leg = $this->deriveLeg($order);

        if ($leg === null) {
            return;
        }

        $order->setMeta('ecom_type', $leg);

        Log::info('Derived order leg from hub position', [
            'internal_id' => $order->internal_id,
            'source_id'   => $order->getMeta('source_id'),
            'ecom_type'   => $leg,
        ]);
    }

    /**
     * Work out the leg from where the hub sits, or null if it cannot be known.
     *
     * Returns null rather than guessing when the order has no payload, when
     * either end is missing, or when the hub is somehow at both ends. An
     * absent ecom_type is a problem the receiver already has to handle; a
     * wrong one would have it tell a customer their order arrived when it is
     * still in the warehouse.
     */
    protected function deriveLeg(Order $order): ?string
    {
        if (!$order->payload_uuid) {
            return null;
        }

        $payload = DB::table('payloads')
            ->where('uuid', $order->payload_uuid)
            ->first(['pickup_uuid', 'dropoff_uuid']);

        if (!$payload || !$payload->pickup_uuid || !$payload->dropoff_uuid) {
            return null;
        }

        $hubs = $this->hubPlaceUuids();

        if (empty($hubs)) {
            Log::warning('Cannot derive order leg: no hub place matched', [
                'configured' => $this->hubIdentifiers(),
            ]);

            return null;
        }

        $pickupIsHub  = in_array($payload->pickup_uuid, $hubs, true);
        $dropoffIsHub = in_array($payload->dropoff_uuid, $hubs, true);

        if ($pickupIsHub && $dropoffIsHub) {
            Log::warning('Cannot derive order leg: hub is both pickup and dropoff', [
                'internal_id' => $order->internal_id,
                'payload'     => $order->payload_uuid,
            ]);

            return null;
        }

        if ($dropoffIsHub) {
            return 'inbound';
        }

        if ($pickupIsHub) {
            return 'outbound';
        }

        return 'on_demand';
    }

    /**
     * Resolve the configured hub identifiers to place uuids.
     *
     * Looked up per order rather than cached: order creation runs a few dozen
     * times a day, and a cache here would mean a newly created hub place is
     * not recognised until the worker restarts.
     */
    protected function hubPlaceUuids(): array
    {
        $identifiers = $this->hubIdentifiers();

        if (empty($identifiers)) {
            return [];
        }

        return DB::table('places')
            ->whereNull('deleted_at')
            ->where(function ($query) use ($identifiers) {
                $query->whereIn('public_id', $identifiers)
                      ->orWhereIn('name', $identifiers);
            })
            ->pluck('uuid')
            ->all();
    }

    protected function hubIdentifiers(): array
    {
        $configured = config('order-meta.hub_places');

        if (is_string($configured) && trim($configured) !== '') {
            return array_values(array_filter(array_map('trim', explode(',', $configured))));
        }

        return self::DEFAULT_HUB_PLACES;
    }
}
