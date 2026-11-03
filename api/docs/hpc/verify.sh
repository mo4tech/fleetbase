#!/usr/bin/env bash
# Verifies the webhook test, from the database rather than from logs.
#
#   ./verify.sh
#
# Run from the fleetbase compose project directory. Reads test-orders.env if
# present, but the checks do not depend on it.

set -uo pipefail
cd "$(dirname "$0")/../../.." || exit 1

sql() {
  docker compose exec -T database sh -s <<SH 2>&1 | grep -v '^mysql: \[Warning\]'
mysql --default-character-set=utf8mb4 -u root -p"\$MYSQL_ROOT_PASSWORD" fleetbase -t <<'SQL'
$1
SQL
SH
}

echo "=== 1. hub place matched by the observer ==="
sql "SELECT public_id, name FROM places
     WHERE deleted_at IS NULL AND (public_id='place_fp59amk' OR name='Sorting Center');"

echo "=== 2. order config in use (expect key=botit, 7 stages) ==="
sql "SELECT public_id, name, \`key\`, status, JSON_LENGTH(flow) AS stages
     FROM order_configs WHERE deleted_at IS NULL;"

echo "=== 3. sent vs stored - the derivation proof ==="
echo "    sent=(NULL) + stored=on_demand/inbound means OrderMetaObserver filled it in"
sql "SELECT o.public_id, o.status, o.adhoc,
            IFNULL(JSON_UNQUOTE(JSON_EXTRACT(l.request_body,'\$.meta.ecom_type')),'(NULL)') AS sent,
            IFNULL(JSON_UNQUOTE(JSON_EXTRACT(o.meta,'\$.ecom_type')),'(NULL)')              AS stored_leg,
            o.created_at
     FROM orders o
     LEFT JOIN api_request_logs l
       ON l.path='v1/orders' AND l.method='POST'
      AND JSON_UNQUOTE(JSON_EXTRACT(l.request_body,'\$.internal_id')) = o.internal_id
     WHERE o.deleted_at IS NULL AND o.internal_id LIKE 'TEST%'
     ORDER BY o.created_at DESC LIMIT 10;"

echo "=== 4. hub topology per order (what the rule reads) ==="
sql "SELECT o.public_id,
            (p.dropoff_uuid IN (SELECT uuid FROM places WHERE name='Sorting Center')) AS dropoff_is_hub,
            (p.pickup_uuid  IN (SELECT uuid FROM places WHERE name='Sorting Center')) AS pickup_is_hub,
            JSON_UNQUOTE(JSON_EXTRACT(o.meta,'\$.ecom_type')) AS leg
     FROM orders o JOIN payloads p ON p.uuid = o.payload_uuid
     WHERE o.deleted_at IS NULL AND o.internal_id LIKE 'TEST%'
     ORDER BY o.created_at DESC LIMIT 10;"

echo "=== 5. status history (driver-app transitions land here) ==="
sql "SELECT o.public_id, t.status, t.created_at
     FROM tracking_statuses t
     JOIN tracking_numbers n ON n.uuid = t.tracking_number_uuid
     JOIN orders o ON o.tracking_number_uuid = n.uuid
     WHERE o.internal_id LIKE 'TEST%'
     ORDER BY t.created_at DESC LIMIT 15;"

echo "=== 6. webhook deliveries ==="
sql "SELECT status_code, COUNT(*) AS n, MAX(created_at) AS latest
     FROM webhook_request_logs
     WHERE created_at > NOW() - INTERVAL 1 DAY
     GROUP BY status_code ORDER BY n DESC;"

echo "=== 7. api calls the driver app made ==="
sql "SELECT path, method, COUNT(*) AS n, MAX(created_at) AS latest
     FROM api_request_logs
     WHERE created_at > NOW() - INTERVAL 1 DAY
       AND (path LIKE '%update-activity%' OR path LIKE '%/start' OR path LIKE '%/dispatch')
     GROUP BY path, method ORDER BY latest DESC LIMIT 15;"

echo
echo "The receiver's own log holds the delivered bytes:"
echo "  docker logs webhook-receiver --tail 80"
