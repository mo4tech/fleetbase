#!/usr/bin/env bash
# Creates the places and the four test orders for the webhook test, through the
# same v1 API the Botit integration uses. Botit-app order shape: no meta.source,
# no meta.integration, Arabic notes.
#
#   FLEETBASE_API_URL=http://botit-hpc1:8000/v1 \
#   FLEETBASE_API_KEY=flb_live_xxx \
#   ./create-test-orders.sh
#
# Same two names backend/.env uses, so one pair of values serves both.
#
# Writes the created ids to ./test-orders.env so verify.sh can read them.

set -euo pipefail

: "${FLEETBASE_API_URL:?set FLEETBASE_API_URL, e.g. http://botit-hpc1:8000/v1}"
: "${FLEETBASE_API_KEY:?set FLEETBASE_API_KEY to an flb_live_… key from the HPC console}"

API="${FLEETBASE_API_URL%/}"
case "$API" in */v1) ;; *) API="$API/v1" ;; esac
AUTH="Authorization: Bearer ${FLEETBASE_API_KEY}"
JSON="Content-Type: application/json"
OUT="$(dirname "$0")/test-orders.env"

api() { # api METHOD PATH [BODY]
  local method="$1" path="$2" body="${3:-}"
  if [ -n "$body" ]; then
    curl -sS -X "$method" "${API}${path}" -H "$AUTH" -H "$JSON" -d "$body"
  else
    curl -sS -X "$method" "${API}${path}" -H "$AUTH"
  fi
}

jget() { python3 -I -c "import json,sys;print(json.load(sys.stdin).get('$1',''))"; }

mkplace() { # mkplace NAME LAT LNG CITY
  api POST /places "$(python3 -I -c "
import json,sys
print(json.dumps({'name':sys.argv[1],'street1':sys.argv[1],'city':sys.argv[4],
                  'country':'EG','latitude':float(sys.argv[2]),'longitude':float(sys.argv[3])}))
" "$1" "$2" "$3" "$4")" | jget id
}

echo "== places =="
HUB=$(mkplace      "Sorting Center" 30.0626 31.2497 "Cairo")
VENDOR=$(mkplace   "Test Vendor"    30.0444 31.2357 "Cairo")
CUSTOMER=$(mkplace "Test Customer"  30.0131 31.2089 "Giza")
printf 'hub=%s vendor=%s customer=%s\n' "$HUB" "$VENDOR" "$CUSTOMER"

for v in HUB VENDOR CUSTOMER; do
  [ -n "${!v}" ] || { echo "FAILED: $v place not created - check the API key"; exit 1; }
done

# The hub must be what OrderMetaObserver matches on. It looks places up by
# public_id OR name, and "Sorting Center" is in its built-in default list, so
# this one is matched without any config change. Confirm it anyway (step 7).

mkorder() { # mkorder LABEL PICKUP DROPOFF META_EXTRA_JSON ADHOC
  local label="$1" pickup="$2" dropoff="$3" extra="$4" adhoc="$5"
  local body
  body=$(python3 -I -c "
import json,sys,random,time
pickup,dropoff,extra,adhoc = sys.argv[1],sys.argv[2],sys.argv[3],sys.argv[4]
meta = {'cash':'312.2 EGP','paymentMethod':'Cash',
        'source_id':'%024x' % random.getrandbits(96)}
meta.update(json.loads(extra))
print(json.dumps({
  'payload': {'pickup':pickup,'dropoff':dropoff},
  'meta': meta,
  'internal_id': 'TEST%d' % (time.time()%100000),
  'notes': 'طريقة الدفع: كاش\nالمبلغ الإجمالي: 312.2 جنيه',
  'cash': '312.2 EGP',
  'paymentMethod': 'Cash',
  'type': 'botit',
  'adhoc': adhoc == '1',
  'adhoc_distance': 10000,
  'scheduled_at': __import__('datetime').datetime.now(__import__('datetime').timezone.utc).isoformat(),
}, ensure_ascii=False))
" "$pickup" "$dropoff" "$extra" "$adhoc")
  local id
  id=$(api POST /orders "$body" | jget id)
  printf '%-26s %s\n' "$label" "${id:-FAILED}"
  echo "$id"
}

echo
echo "== orders =="
# 1-3: the integration supplies ecom_type, as it does in production.
O_IN=$(mkorder  "botit inbound"   "$VENDOR" "$HUB"      '{"ecom_type":"inbound","area":"East Nasr City","sort_index":0}' 0 | tail -1)
O_OUT=$(mkorder "botit outbound"  "$HUB"    "$CUSTOMER" '{"ecom_type":"outbound","area":"Ad Dokki","sort_index":0}'      0 | tail -1)
O_OD=$(mkorder  "botit on_demand" "$VENDOR" "$CUSTOMER" '{}'                                                             1 | tail -1)
# 4: inbound SHAPE with no ecom_type sent - this is the one that proves the
# derivation rather than the integration's own label.
O_DERIVE=$(mkorder "derive (no ecom_type)" "$VENDOR" "$HUB" '{}' 0 | tail -1)

cat > "$OUT" <<VARS
HUB=$HUB
VENDOR=$VENDOR
CUSTOMER=$CUSTOMER
O_IN=$O_IN
O_OUT=$O_OUT
O_OD=$O_OD
O_DERIVE=$O_DERIVE
VARS
echo
echo "wrote $OUT"

echo
echo "== transitions (fires order.updated) =="
for id in "$O_IN" "$O_OUT" "$O_OD" "$O_DERIVE"; do
  [ -n "$id" ] || continue
  code=$(curl -sS -o /dev/null -w '%{http_code}' -X PATCH "${API}/orders/${id}/dispatch" -H "$AUTH")
  printf 'dispatch %-16s HTTP %s\n' "$id" "$code"
done
echo
echo "A driver must be assigned before start/update-activity will work."
echo "Do that from the console or the Navigator app, then run verify.sh."
