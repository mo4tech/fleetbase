# One order config per leg

Can inbound and outbound have separate order configurations, with stage names
renamed independently? **Yes.** Verified on this deployment, not just read off
the code. Two configs now exist, cloned from the live one, with nothing routed
to them.

| | key (`type`) | uuid |
|---|---|---|
| Botit (live, all 1,500 orders) | `botit` | `8d7eaf91-ba09-40e0-9cf4-890af55f11d1` |
| Botit Inbound | `botit-inbound` | `64d8b87e-1211-4f10-a30c-85680419246b` |
| Botit Outbound | `botit-outbound` | `0f962301-a315-43be-8f48-ab6fa603a02b` |

## How an order picks its config

`order_config_uuid` is a column on each order, so the choice is per order, not
global. `OrderController::create` resolves it from the request:

```php
$orderConfig = OrderConfig::resolveFromIdentifier($request->only(['type', 'order_config']));
$input['order_config_uuid'] = $orderConfig->uuid;
$input['type']              = $orderConfig->key;
```

The integration already sends `type: "Botit"` on every `POST /v1/orders`. To
split the legs it sends `botit-inbound` or `botit-outbound` instead. That is
the only integration change required.

It also means `type` in the webhook payload becomes a second leg indicator,
independent of `meta.ecom_type`.

## What was verified

Resolution, with the identifier passed exactly as the integration sends it:

```
type=Botit            -> Botit            PASS
type=botit            -> Botit            PASS
type=botit-inbound    -> Botit Inbound    PASS
type=botit-outbound   -> Botit Outbound   PASS
```

Independence — renamed one stage in `botit-inbound` only:

```
before: inbound=وصل إلى الفرع | outbound=وصل إلى الفرع | live=وصل إلى الفرع
after:  inbound=RENAME-TEST   | outbound=وصل إلى الفرع | live=وصل إلى الفرع
```

Renaming the config itself does not change the identifier the integration
sends. `key` is set only in the `creating` hook, so a rename in the console
leaves it alone:

```
before rename: name=Botit Inbound     key=botit-inbound
after rename:  name=Vendor Collection key=botit-inbound   (still resolves)
```

Status codes are identical across all three configs:
`arrived_at_branch, arrived_at_customer, created, dispatched, order_delivered,
order_picked_up, started`.

## Two things to get right

**An unknown `type` does not error — it silently falls back to Transport.**
`resolveFromIdentifier` ends with `return static::default($company)`, which is
`system:order-config:transport`, a stock Fleetbase flow with entirely different
stages. So if the integration starts sending `botit-inbound` before that config
exists, the orders are accepted with HTTP 200 and quietly run the wrong flow.
Verified:

```
type=botit-does-not-exist -> Transport   (falls back)
```

The configs must therefore exist before the integration switches, which is why
they have been created now rather than later.

**The `key` is `Str::slug($name)`, and only on create.**

```php
static::creating(function ($model) {
    $model->namespace = empty($model->namespace) ? static::createNamespace($model->name) : $model->namespace;
    $model->version   = '0.0.1';
    $model->status    = 'private';
    $model->key       = Str::slug($model->name);
});
```

Any `key` passed in is discarded. The first attempt here named them
"Botit Inbound (vendor to hub)" and got
`key = botit-inbound-vendor-to-hub`, which is what the integration would then
have had to send. They were renamed to "Botit Inbound" / "Botit Outbound" to
produce the short keys. If a new config is ever created, name it after the
`type` value you want.

## Renaming the stages

Only the labels differ between the two configs; the codes must not. Our
driver-navigation fix (`App\Observers\OrderDestinationObserver`) matches on
codes — `order_picked_up`, `arrived_at_customer`, `order_delivered`,
`completed` — so changing a code in one config would stop the destination
advancing for that leg. Labels are free.

This is where the real win is. The live flow uses one set of labels for both
legs, and they only make sense for one of them:

| code | label today | means on inbound | means on outbound |
|---|---|---|---|
| `arrived_at_branch` | وصل إلى الفرع | arrived at the vendor | arrived at the hub |
| `order_picked_up` | تم استلام الطلب | collected from the vendor | collected from the hub |
| `arrived_at_customer` | وصل إلى العميل | arrived at the **hub** | arrived at the customer |
| `order_delivered` | تم تسليم الطلب | handed over at the **hub** | delivered to the customer |

A driver on an inbound order is currently told "arrived at the customer" when
they reach the warehouse. Separate configs fix that, and the labels are
Alex's to choose — the configs are clones with the current labels untouched,
ready to be edited in the console under Fleet-Ops → Order Configs.

`completed` and `canceled` are not in the flow at all, so they keep falling
back to Fleetbase's built-in "Order completed" / "Order canceled". Those two
codes cannot be renamed; see `order-status-webhook.md`.
