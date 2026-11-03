<?php
/**
 * Creates the native webhook endpoint pointing at the local receiver.
 *
 *   docker compose cp api/docs/hpc application:/tmp/hpc
 *   docker compose exec -T application php artisan tinker \
 *     --execute="\$url='http://webhook-receiver:9999/webhook'; require '/tmp/hpc/create-endpoint.php';"
 *
 * $url may be set beforehand; it defaults to the receiver on Fleetbase's own
 * compose network. Subscribes to order.updated ONLY - see
 * api/docs/order-status-webhook.md for why.
 */

use Fleetbase\Models\WebhookEndpoint;
use Illuminate\Support\Facades\DB;

$url = $url ?? 'http://webhook-receiver:9999/webhook';

$company = DB::table('companies')->whereNull('deleted_at')->orderBy('created_at')->first(['uuid', 'name']);
$author  = DB::table('users')->whereNull('deleted_at')->orderBy('created_at')->first(['uuid']);

if (!$company) {
    echo "FAILED: no company yet - finish console onboarding first\n";
    return;
}

// A soft-deleted endpoint still blocks nothing, but it is the classic reason
// "the webhook never fires" - list them so they are not a surprise.
$trashed = WebhookEndpoint::onlyTrashed()->where('company_uuid', $company->uuid)->count();
if ($trashed) {
    echo "note: {$trashed} soft-deleted endpoint(s) exist on this company\n";
}

$existing = WebhookEndpoint::where(['company_uuid' => $company->uuid, 'url' => $url])->first();
if ($existing) {
    echo "already present: {$existing->uuid} status={$existing->status}\n";
    return;
}

$e = WebhookEndpoint::create([
    'company_uuid'    => $company->uuid,
    'created_by_uuid' => $author->uuid ?? null,
    'url'             => $url,
    'mode'            => 'live',
    'version'         => 'v1',
    'description'     => 'Order status -> local test receiver (carries meta.ecom_type + meta.source_id)',
    'events'          => ['order.updated'],
    'status'          => 'enabled',
]);

echo json_encode([
    'uuid'   => $e->uuid,
    'url'    => $e->url,
    'mode'   => $e->mode,
    'events' => $e->events,
    'status' => $e->status,
], JSON_PRETTY_PRINT) . PHP_EOL;
echo "\nIMPORTANT: mode is 'live'. If your API key is a test/sandbox key the\n";
echo "listener filters this endpoint out and nothing is delivered.\n";
