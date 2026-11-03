<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Order metadata normalisation
    |--------------------------------------------------------------------------
    |
    | The integration owns `orders.meta` - it sends the whole object on
    | POST /v1/orders, and Fleetbase stores it untouched. The order status
    | webhook forwards it verbatim, so whatever the integration puts there
    | reaches the receiving system without any change on this side.
    |
    | App\Observers\OrderMetaObserver fills in ONE field the integration does
    | not always send, and only when it is missing. See that class for why.
    |
    */

    /*
    | Derive meta.ecom_type when the integration omits it.
    |
    | Set to false to leave meta exactly as it arrives. Nothing else in this
    | deployment reads ecom_type, so turning it off only affects what the
    | status webhook carries.
    */
    'derive_ecom_type' => env('ORDER_META_DERIVE_ECOM_TYPE', true),

    /*
    | The hub, as place public_ids or exact place names, comma-separated.
    |
    | Which side of the order the hub sits on is what makes an order inbound
    | or outbound, so this is the one thing the derivation needs to know.
    | Both forms are accepted so a renamed place does not silently stop
    | matching: the public_id keeps working, and the name keeps working if the
    | place is ever recreated.
    |
    | Leave unset to use the observer's defaults: place_fp59amk, Sorting Center
    */
    'hub_places' => env('ORDER_HUB_PLACES'),
];
