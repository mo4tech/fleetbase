# Order status webhook

How order status reaches the Botit backend, and what the receiving endpoint has
to handle.

## What sends it

Fleetbase's own webhook, not custom code. It is configured in the console under
**Developers → Webhooks**, and its payload carries the whole of `orders.meta`,
which is where the fields the backend needs live:

- `data.meta.ecom_type` — `inbound`, `outbound` or `on_demand`
- `data.meta.source_id` — the order's id in the Botit system
- `data.meta.vendor_id` — once the integration starts sending it; the webhook
  already carries it

Nothing under `api/vendor/fleetbase/` was modified. The only custom code in the
path is `App\Observers\OrderMetaObserver`, which fills in `ecom_type` for the
orders the integration leaves unlabelled.

## The endpoint

| | |
|---|---|
| `webhook_endpoints.uuid` | `4bf45c00-890f-4b59-a6c7-033716639665` |
| url | `http://webhook-flask:5000/webhook` (local test receiver) |
| mode | `live` |
| events | `order.updated` |
| status | `enabled` |

Point the url at the Botit backend from the console when its path is known.
There is no need to touch the server for that.

### Why only `order.updated`

The botit flow uses custom statuses (`arrived_at_branch`, `order_picked_up`,
`arrived_at_customer`, `order_delivered`). Fleetbase has named events for a few
transitions only — `order.dispatched`, `order.completed`, `order.canceled`,
`order.started`, `order.ready`, `order.failed`, `order.driver_assigned` — and
none for the custom ones. `order.updated` fires for *every* status, the custom
ones included, and also fires alongside each named event. Subscribing to
anything else therefore adds duplicates without adding coverage.

Traced end to end on a real order, `order.updated` delivered: `dispatched` →
`started` → `arrived_at_branch` → `order_picked_up` → `arrived_at_customer` →
`completed`.

## Payload

```json
{
  "id": "event_6ae9b0ee84eaa",
  "api_version": "2024-03-12",
  "event": "order.updated",
  "created_at": "2026-11-03 10:01:18",
  "data": {
    "id": "order_xnTuUc8",
    "internal_id": "39080",
    "status": "order_picked_up",
    "type": "botit",
    "adhoc": false,
    "notes": "Vendor: Aphrodite Accessories\nPayment: Prepaid",
    "customer": "contact_7JCG5WS",
    "payload": "payload_izEXdVS",
    "facilitator": null,
    "driver_assigned": "driver_0daSjk7",
    "tracking_number": "track_puBZObv",
    "purchase_rate": null,
    "meta": {
      "area": "cairo",
      "cash": "930 EGP",
      "source": "FourPL",
      "ecom_type": "outbound",
      "source_id": "6ae65e190262293e19c9bc99",
      "sort_index": 0,
      "integration": "shopify",
      "paymentMethod": "Card"
    },
    "scheduled_at": "2026-11-01 14:15:49",
    "dispatched_at": "2026-11-01 14:15:51",
    "started_at": "2026-11-01 16:33:50",
    "created_at": "2026-11-01 14:15:49",
    "updated_at": "2026-11-03 10:00:05"
  }
}
```

`type` is the order configuration, i.e. which status flow the order follows. It
is `botit` on every order here, so it cannot currently be used to tell the legs
apart — that is what `meta.ecom_type` is for. It would become usable if the
legs got their own configs; see `order-config-per-leg.md`.

Real payloads for all three order shapes, generated from live orders through
Fleetbase's own event code rather than written by hand, are in
`order-webhook-samples.json`.

## The metadata fields

`orders.meta` belongs to the integration. It arrives whole on
`POST /v1/orders`, Fleetbase stores it as sent, and the webhook forwards it
verbatim — so anything the integration puts in `meta` reaches the receiver with
no change on this side.

| field | who sets it | coverage |
|---|---|---|
| `source_id` | integration | 557 of 557 over the 7 days to 3 Nov 2026 |
| `ecom_type` | integration, plus `OrderMetaObserver` for the third shape | every new order |
| `vendor_id` | **nobody yet** | 0 |

`vendor_id` needs one line from the integration and no Fleetbase change. That
was tested rather than assumed: a `vendor_id` was added to one completed
order's `meta`, the event was fired, and the receiver got

```json
"meta": {
  "ecom_type": "outbound",
  "source_id": "6ae7931001cb0498b69fa567",
  "vendor_id": "6ae1f00dc0ffee1234567890",
  ...
}
```

after which the order's original `meta` was restored byte for byte.

There is no vendor identifier anywhere in Fleetbase to derive it from. The
`vendors` table is empty, `facilitator_uuid` is null on all 568 orders of the
last week, and the only trace of a vendor is its **name** — in `notes` as
`Vendor: X`, present on 854 of 1,207 non-adhoc orders (71%) and on 0 of 25
on-demand ones, and in `meta.area`, which holds the vendor name on inbound
orders but the customer's city on outbound ones. None of that is a stable id,
and deriving one from a name is how an order ends up attributed to the wrong
vendor. So this one is the integration's to send.

Worth noting it is not needed to join the records: `source_id` is the order's
id in the Botit system, and the backend created the order, so it already knows
the vendor. `vendor_id` is for convenience and debugging.

## Does any of this reach the driver app?

No. Adding keys to `meta` cannot change what a driver sees, which was checked
rather than taken on trust:

- **Driver-facing text comes from `order_configs.flow[*].status` and
  `.details`.** Those strings are run through
  `HasTrackingNumber::resolveActivityTemplateString()`, which reaches `meta`
  only through a `{placeholder}` — `Order::resolveDynamicProperty()` falls
  through to `hasMeta()`/`getMeta()` as its last resort. **No label in any live
  config contains a `{`**, so the resolver takes its fast path and never looks
  at `meta` at all.
- **Nothing was interpolated historically either.** Of every row in
  `tracking_statuses`, zero contain a brace. The nine distinct labels stored in
  the last 7 days are exactly the config's own, plus Fleetbase's built-in
  "Order completed" and "Order canceled".
- **No driver notification class references `meta`.** Nothing under
  `fleetops-api/server/src/Notifications/` reads it.

The one caveat: `meta` *is* in the API response, because `Order::toArray()`
includes it, so whatever the driver app fetches does receive it. Fleetbase does
not render it anywhere driver-facing, but a client could choose to display it.

The thing that would change this is editing a flow label to contain a
placeholder such as `{meta.vendor_id}` — then that value starts appearing in
the driver app and in customer-facing tracking. Worth knowing before anyone
renames stages.

## What the receiver must handle

**1. Duplicates and no-ops.** `order.updated` fires on any change to the order
row, not only a status change, and fires more than once for the same status.
One real order produced four deliveries all reading `dispatched` within the same
second of being created. Keep the last status you applied per order and ignore a
delivery that does not change it.

**2. No `previous_status`.** The payload carries only the new status. If the
backend needs the transition rather than the state, it has to remember the
previous value itself.

**3. `ecom_type` now has three values, and may still be absent.** Orders are
one of three shapes, decided by which side of the order the hub
(`place_fp59amk`, "Sorting Center") sits on:

| `meta.ecom_type` | route | hub is the |
|---|---|---|
| `inbound` | vendor → hub | dropoff |
| `outbound` | hub → customer | pickup |
| `on_demand` | vendor → customer, direct | neither end |

The integration sends `inbound` and `outbound` but nothing for the third shape.
`App\Observers\OrderMetaObserver` fills those in as `on_demand` at order
creation, so every new order carries a leg. It never overwrites a value the
integration sends.

Still treat an absent `ecom_type` as unknown and do not notify the customer,
rather than assuming the customer leg — the observer deliberately returns
without setting anything when it cannot be sure (no payload, a missing pickup
or dropoff, or the hub somehow at both ends), and orders created before
3 Nov 2026 11:00 UTC were never backfilled.

Note that `on_demand` goes straight to the customer, so for those orders
`completed` *does* mean the customer has their order — the same as `outbound`.
It is only `inbound` that must never trigger a customer notification.

**4. `completed` is ambiguous on its own.** All three shapes end in `completed`
with identical status codes; `meta.ecom_type` is the only thing that
distinguishes "arrived at our hub" from "arrived at the customer". One source
order can produce three legs.

If the integration moves to one order config per leg, `data.type` becomes a
second, independent leg indicator — see `order-config-per-leg.md`.

**5. Order by the payload, not by arrival.** Each delivery is an independent
queued job. Use `data.updated_at` or the top-level `created_at` to decide which
of two deliveries is newer.

## Signature

Each delivery carries a `Signature` header:
`hash_hmac('sha256', <raw request body>, <secret>)`.

The secret is **not** configurable per endpoint, and it is not stable. Fleetbase
signs with `session('api_secret')`, falling back to the literal string
`internal` (`Listeners/SendResourceLifecycleWebhook.php`). Two things make that
value unpredictable:

- Which value exists depends on how the change was made. A request through the
  `v1` API — the driver app and the integration both — ends up with the
  company's first API credential secret, because `authenticateSanctumToken`
  resolves one and calls `Auth::setApiKey`. A change made in the console, from
  the scheduler, or from the CLI has no `api_secret` at all, so it falls back
  to `internal`.
- The listener runs on the queue, and `queue:work` does not reset the session
  between jobs. `setSessionFromEvent` only writes a value that is not already
  there, so whichever value the worker sees first is reused by every delivery
  until the worker restarts.

Every delivery observed on this deployment verified against `internal`,
including ones triggered from the driver app — the worker had latched
`internal` first. That is luck, not design: restart the queue container in a
different order of traffic and the same endpoint starts signing with a
different secret.

Do not treat the header as authentication. `internal` is a constant in
Fleetbase's source, so when that is the latched value anyone can produce a
valid signature. Protect the receiving endpoint another way — restrict it to
this server's address, or give it its own auth and have the backend ignore the
header.

The custom observer, by contrast, signs with a secret we choose
(`ORDER_STATUS_WEBHOOK_SECRET`, sent as `X-Signature`).

## Retries

Three attempts, 10s then 100s apart. After the third, `CallWebhookJob` calls
`delete()` rather than `fail()` — so the delivery never reaches `failed_jobs`
and **cannot be replayed**. Attempts are visible in the console under
Developers → Webhooks → Attempts, and in `webhook_request_logs`.

`php artisan webhooks:retry-failed --report-native` lists native failures. It
cannot resend them.

## The custom webhook

`api/app/Observers/OrderStatusWebhookObserver.php` and
`api/app/Jobs/SendOrderStatusWebhook.php` still exist, switched off with
`ORDER_STATUS_WEBHOOK_ENABLED=false` in `api/.env`. They send a flat
`{order_id, internal_id, previous_status, new_status, changed_at}` and are the
only path that provides `previous_status` and that can be replayed after a long
receiver outage. Set the flag back to `true` and recreate the containers to run
both at once; they are independent.
