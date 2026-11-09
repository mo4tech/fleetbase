# Running the order-status webhook test on HPC, from scratch

A clean Fleetbase on its own box with its own database, the Navigator driver app
pointed at it, and a local receiver capturing every webhook. Nothing touches
production.

Replace `botit-hpc1` throughout with the box's own hostname or IP (`hostname -I`).
It cannot be `localhost`: the phone has to resolve it too.

What you end up with:

```
Navigator app ─┐
               ├─► Fleetbase API :8000 ──► MySQL (test)
Script backend ┘            │
                            └─► queue worker ──► webhook-receiver :9999
```

| Service | Address |
|---|---|
| Fleetbase API | `http://botit-hpc1:8000` |
| Fleetbase console | `http://botit-hpc1:4200` |
| Socket (live tracking) | `botit-hpc1:38000` |
| Receiver | `http://webhook-receiver:9999` inside, `:5055` on the host |
| Script backend | `http://botit-hpc1:4000` |
| Script dashboard | `http://botit-hpc1:8080` |

---

## 1. Prerequisites

```bash
docker --version && docker compose version && git --version
```

If Docker is missing:

```bash
sudo apt-get update && sudo apt-get install -y docker.io docker-compose-plugin && sudo usermod -aG docker $USER
```

Log out and back in after the `usermod`, or the group doesn't apply.

Ports used: 8000, 4200, 38000, 3306, 5055 (Fleetbase) and 4000, 8080 (script).
Check they're free with `ss -ltnp`.

## 2. Get the code

```bash
git clone <fleetbase-repo> ~/fleetbase
cd ~/fleetbase && git checkout feature/fleetops-fixes
```

**Confirm the custom code is actually there** — the whole test depends on it:

```bash
ls api/app/Observers/OrderMetaObserver.php api/config/order-meta.php api/docs/order-webhook-samples.json
```

If any is missing, the branch hasn't been pushed. Get commit `0e3beeb` applied
first (`git am 0001-order-leg-marker.patch`) or nothing below will work — see the
note at the end.

## 3. Compose override

```bash
cp docker-compose.override.example.yml docker-compose.override.yml
```

Edit it and replace every `<set-this>` and `<your-server-ip>`:

- `<your-server-ip>` → `botit-hpc1` (in `APP_URL`, `CONSOLE_HOST`, `API_HOST`,
  `SOCKETCLUSTER_HOST`)
- `DATABASE_URL` → `mysql://fleetbase:<pw>@database:3306/fleetbase`, the same
  password in all three services
- the `database` service's `MYSQL_*` values → matching user/password/database

The volume mounts are already correct in the example. Leave them alone, and note
they appear in **three** services — `application`, `queue` and `scheduler`.
`EventServiceProvider` loads `OrderMetaObserver` at boot, so every container that
boots the app needs the file. A missing mount on `queue` breaks the worker, which
is where webhook delivery happens.

## 4. api/.env

```bash
cp api/.env.example api/.env
```

Set at minimum:

```
APP_ENV=production
APP_URL=http://botit-hpc1:8000
CONSOLE_HOST=http://botit-hpc1:4200
DATABASE_URL=mysql://fleetbase:<pw>@database:3306/fleetbase
REDIS_URL=redis://cache:6379
ORDER_STATUS_WEBHOOK_ENABLED=false
```

Leave `ORDER_STATUS_WEBHOOK_ENABLED` off. That's the old custom webhook; the
native one is the path under test and they're independent.

`APP_KEY` must be set — if the example leaves it blank, generate one after the
first start with `php artisan key:generate`.

## 5. Start and migrate

```bash
docker compose up -d
docker compose exec -T application php artisan migrate --force
docker compose exec -T application php artisan fleetbase:create-permissions
docker compose exec -T application php artisan fleetbase:seed
```

Then check all eight services are up:

```bash
docker compose ps
```

`scheduler` reporting `unhealthy` is cosmetic — its healthcheck probes Caddy's
admin port, which that container doesn't run. Confirm it works by watching for
jobs rather than by the status column.

## 6. Create the first account

Open `http://botit-hpc1:4200` and complete onboarding. That creates the company
and the admin user; everything below reads the *first* company, so don't create
several.

Then, in the console, **Developers → API Keys** → create a key and copy the
key value, which looks like `flb_live_…` (or `flb_test_…` in test mode). You
need it for the API calls and for the driver app.

Note whether the key is live or test. The webhook endpoint created in step 9 is
`mode=live`; a test key makes the listener filter it out and nothing is
delivered.

## 7. Seed the Botit order config

A fresh install ships only **Transport** and **Storefront**. The Botit flow —
`arrived_at_branch`, `order_picked_up`, `arrived_at_customer`,
`order_delivered` — does not exist, and without it orders silently run the stock
Transport flow and none of the statuses the test is about will appear.

```bash
docker compose cp api/docs/hpc application:/tmp/hpc
docker compose exec -T application php artisan tinker --execute="require '/tmp/hpc/seed-order-config.php';"
```

Expect `created order_config_… key=botit stages=7`.

The `key` has to be exactly `botit`, because that's what the orders send as
`type`. The model's creating hook overwrites `key` with `Str::slug(name)`, so the
script sets it again afterwards — that hook is creating-only.

An unknown `type` on an order does **not** error. It falls back to the stock
Transport config and returns HTTP 200 with the wrong flow attached.

## 8. The receiver

`api/docs/hpc/receiver.py` is stdlib-only — no Flask, no pip install. It logs
every request with its headers and pretty-printed body, and answers 200.

```bash
mkdir -p ~/webhook-data
docker run -d --name webhook-receiver \
  --network fleetbase_default \
  -p 5055:9999 \
  -v ~/fleetbase/api/docs/hpc/receiver.py:/app/receiver.py:ro \
  -v ~/webhook-data:/data \
  -w /app python:3.12-slim python receiver.py
```

`--network fleetbase_default` is what lets the queue worker reach it by name.
Check the network's real name with `docker network ls` — it's the compose
project directory plus `_default`.

Keep it local. These payloads carry customer names, phones and addresses if the
database was restored from a dump; don't point them at webhook.site or any
public inspection service.

Verify from inside the queue container, which is the one that actually delivers:

```bash
docker compose exec -T queue curl -sS -o /dev/null -w '%{http_code}\n' \
  -X POST http://webhook-receiver:9999/webhook -d '{}'
```

`200` means the endpoint URL in the next step will work. Anything else and fix it
now, because a failed delivery cannot be replayed.

## 9. The webhook endpoint

```bash
docker compose exec -T application php artisan tinker --execute="require '/tmp/hpc/create-endpoint.php';"
```

It prints the endpoint UUID. Subscribed to `order.updated` only — that event
fires for every status including the custom ones, and also alongside each named
event, so adding more only produces duplicates.

If it reports soft-deleted endpoints, that's worth knowing: two soft-deleted rows
were the reason the production webhook appeared never to fire.

## 10. Test orders

```bash
export FLEETBASE_API_URL=http://botit-hpc1:8000/v1
export FLEETBASE_API_KEY=flb_live_…
./api/docs/hpc/create-test-orders.sh
```

This creates three places and four orders in the **Botit app shape** — no
`meta.source`, no `meta.integration`, Arabic notes:

| order | pickup → dropoff | sends `ecom_type` | expected |
|---|---|---|---|
| inbound | vendor → hub | `inbound` | observer stands aside |
| outbound | hub → customer | `outbound` | observer stands aside |
| on_demand | vendor → customer | nothing | observer sets `on_demand` |
| derive | vendor → hub | nothing | observer sets `inbound` |

The fourth is the important one. The first three would pass identically with no
observer installed at all, because the integration supplies the label. Only cases
3 and 4 test the derivation, and case 4 tests it against a shape the integration
normally labels itself.

The script names the hub place `Sorting Center`, which `OrderMetaObserver`
matches out of the box via its built-in defaults. If you name it anything else,
set `ORDER_HUB_PLACES=<public_id or name>` in `api/.env` and recreate the
containers — see step 12. With no hub matched the observer labels nothing and
every order comes out with no `ecom_type`, which looks exactly like the
implementation being broken.

## 11. Drive the statuses from the Navigator app

Assign a driver to the orders (console → Fleet-Ops → the order → assign), then
log in on the app.

The app needs:

| | |
|---|---|
| Host / instance | `http://botit-hpc1:8000` |
| API key | the `flb_live_…` key from step 6 |
| Driver login | phone or email + password |

**SMS login will not work.** `TWILIO_SID`, `TWILIO_TOKEN` and `TWILIO_FROM` are
empty, so `login-with-sms` and `verify-code` fail. Use `POST /v1/drivers/login`
with `{identity, password}`, which returns a Sanctum token — so the driver's
*user* record needs a password set. Set one from the console.

A wrong identity gives a **500, not a 401**: `DriverController@login` calls
`Hash::check()` on a null user. Don't read that as a broken server.

Each status change the driver makes is a `POST /v1/orders/{id}/update-activity`,
and each fires `order.updated`.

## 12. Verify

```bash
./api/docs/hpc/verify.sh
docker logs webhook-receiver --tail 80
```

`verify.sh` checks, from the database rather than from logs: the hub place is
matched, the order config has 7 stages, **what the integration sent vs what got
stored** for each test order, the hub topology the rule reads, the status
history, the delivery status codes, and which API endpoints the driver app hit.

The derivation is proven by `sent=(NULL)` with `stored_leg=on_demand` (or
`inbound` for case 4). That's a database-level comparison, which matters because
**the observer's `Log::info` lines are not a reliable signal** — a CLI or tinker
process writes to its own stdout, not the container's, so they never reach
`docker compose logs`.

Compare the captured bytes against `api/docs/order-webhook-samples.json`, which
holds five verbatim payloads from live traffic — three Botit, two FourPL.

---

## The script backend (optional)

Only needed to test the integration creating orders, rather than creating them
with the script in step 10. Follow `fleetbase-script/TEST-ENVIRONMENT.md`. Four
values, under the names the code actually reads — two of them the same names
step 10 uses, so one pair of values serves both:

| Name | File | Value on HPC |
|---|---|---|
| `FLEETBASE_API_URL` | `backend/.env` | `http://botit-hpc1:8000/v1` |
| `FLEETBASE_API_KEY` | `backend/.env` | the `flb_live_…` key from step 6 |
| `API_KEY` | `backend/.env` | any fresh value: `openssl rand -hex 24` |
| `VITE_API_BASE_URL` | project-root `.env` | `http://botit-hpc1:4000` |

`FLEETBASE_API_URL` carries the `/v1` — it's part of the value, not added by the
code, which appends `/orders` and `/places` to it directly. `API_KEY` is the
script's *own* key, which the dashboard presents back to its backend as
`x-api-key` or `Authorization: Bearer`; it only has to match between the two, and
it is not a Fleetbase key. `VITE_API_BASE_URL` is baked in at build time, so
changing it means rebuilding the frontend, not restarting it.

**Do not copy `backend/.env` from the production box**: it points at the live
Fleetbase, and an HPC copy with that value drives production. Start from
`backend/.env.test.example`.

Leave `READ_ONLY=true` and `INBOUND_WATCHER=off` until `FLEETBASE_API_URL` is
confirmed to be the HPC instance. A second watcher against the live Fleetbase
has taken the real dashboard down before.

Cross-project calls go over the host address, not docker service names: the two
compose projects are on different networks. The receiver is the only exception,
because step 8 attaches it to Fleetbase's own network.

## Troubleshooting

| Symptom | Cause |
|---|---|
| Every order has no `ecom_type` | No hub place matched. Check step 10's note and `ORDER_HUB_PLACES`. |
| Orders created but statuses are `Transport`-ish | Order config missing or its `key` isn't `botit`. Step 7. |
| No webhook deliveries at all | Endpoint `mode` doesn't match the key's environment, or the URL isn't reachable from the `queue` container. Steps 8–9. |
| Class not found at boot | A volume mount missing from `queue` or `scheduler`. Step 3. |
| `.env` edit had no effect | Needs `docker compose up -d --force-recreate application queue scheduler`. A plain `up -d` or `restart` does not re-read it. |
| Arabic notes read as `?????` | MySQL client charset. Use `--default-character-set=utf8mb4`. |
| `tinker` hangs | Don't pass a file path. Use `--execute="require '…';"`. |
| `grep` of Fleetbase source finds nothing | `api/vendor/` only exists inside the container. Use `docker compose exec -T application`. |

## If the custom code is missing

Commit `0e3beeb` on `feature/fleetops-fixes` adds `OrderMetaObserver.php`,
`config/order-meta.php`, the `EventServiceProvider` registration,
`docs/order-config-per-leg.md`, `docs/order-webhook-samples.json` and the compose
mounts. If the branch on the remote predates it, apply the patch exported from
the production box:

```bash
git am 0001-order-leg-marker.patch
```

`OrderMetaObserver.php` should hash to
`49a2e90a045e859f21cda2308cf209a31119f84cc6bb9bb8ff0737c9657fba0b` and
`config/order-meta.php` to
`64d2734b8669792a9327c0616ae7fd4aab17e00d16a38db4b8e8ccc7450274ed`.

Don't reimplement it from a description. It hooks `creating` rather than
`created` specifically so the value is written as part of the insert — doing it
afterwards needs a second write, which either fires another lifecycle event or
has to be made quietly and hide a real change from the activity log.
