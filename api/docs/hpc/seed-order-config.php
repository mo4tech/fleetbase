<?php
/**
 * Seeds the Botit order config on a fresh Fleetbase.
 *
 * A new install ships only Transport and Storefront. Without this the custom
 * statuses the webhook test is about (arrived_at_branch, order_picked_up,
 * arrived_at_customer, order_delivered) do not exist, and orders silently run
 * the stock Transport flow instead.
 *
 *   docker compose cp api/docs/hpc application:/tmp/hpc
 *   docker compose exec -T application php artisan tinker \
 *     --execute="require '/tmp/hpc/seed-order-config.php';"
 */

use Fleetbase\FleetOps\Models\OrderConfig;
use Illuminate\Support\Facades\DB;

$spec = json_decode(file_get_contents(__DIR__ . '/botit-order-config.json'), true);

if (!$spec) {
    echo "FAILED: cannot read botit-order-config.json\n";
    return;
}

$company = DB::table('companies')->whereNull('deleted_at')->orderBy('created_at')->first(['uuid', 'name']);
$author  = DB::table('users')->whereNull('deleted_at')->orderBy('created_at')->first(['uuid']);

if (!$company) {
    echo "FAILED: no company yet - finish console onboarding first\n";
    return;
}

$existing = OrderConfig::where(['company_uuid' => $company->uuid, 'key' => $spec['key']])->first();

if ($existing) {
    echo "already present: {$existing->public_id} key={$existing->key}\n";
    return;
}

$config = OrderConfig::create([
    'company_uuid' => $company->uuid,
    'author_uuid'  => $author->uuid ?? null,
    'name'         => $spec['name'],
    'description'  => $spec['description'] ?? null,
    'flow'         => $spec['flow'],
    'entities'     => $spec['entities'] ?? [],
    'tags'         => $spec['tags'] ?? null,
    'meta'         => $spec['meta'] ?? null,
]);

// The model's creating hook overwrites key with Str::slug(name) and forces
// version 0.0.1 / status private. It is creating-only, so fix them after.
$config->update([
    'key'       => $spec['key'],
    'namespace' => $spec['namespace'],
    'status'    => $spec['status'] ?? 'private',
    'version'   => $spec['version'] ?? '0.0.1',
]);

$config->refresh();

echo "created {$config->public_id} key={$config->key} stages=" . count((array) $config->flow) . "\n";
echo "company: {$company->name}\n";
