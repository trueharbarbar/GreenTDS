# Management API

> Affiliate postbacks do not go to the Management API but to the tracker itself (`/api/postback.php`). Per-campaign guide: `GET /campaigns/{id}/postback-guide`; plain-language guide: [Connecting an affiliate network](postback-guide.md).

The Management API is a separate module (`code/api/v1/`) for controlling the tracker remotely: everything the admin panel does is available over HTTP. Campaigns, statistics with arbitrary filters, click logs, settings, landing files, backups and database maintenance.

The module does not duplicate tracker logic: campaign settings go through the same normalisers and validators as the admin panel editor, and reports are built by the same code as the statistics page.

The full list of calls with request and response examples is in the [endpoint reference](api-reference.md); the same reference with your installation's address opens from the **API** link in the admin panel. The machine-readable description of every call is [`code/api/v1/openapi.json`](../../code/api/v1/openapi.json) (OpenAPI 3.1; the API also serves it at `GET /api/v1/openapi.json`).

## Contents

- [Enabling the API](#enabling-the-api)
- [Tokens and scopes](#tokens-and-scopes)
- [Requests and responses](#requests-and-responses)
- [Campaigns](#campaigns)
- [Statistics](#statistics)
- [Click logs](#click-logs)
- [Settings](#settings)
- [Landing and Safe Page files](#landing-and-safe-page-files)
- [System: status, logs, backups, database cleanup](#system-status-logs-backups-database-cleanup)
- [Security](#security)
- [Module configuration](#module-configuration)
- [What the API does not do](#what-the-api-does-not-do)
- [For developers: coupling with the admin panel](#for-developers-coupling-with-the-admin-panel)

## Enabling the API

Until the first token is issued the API is off: any request to `/api/v1/` gets a plain `404 Not Found`. Issuing a token (see below) turns it on.

### Web server routing

The whole API is served by one file, `api/v1/index.php`. The web server must send everything under `/api/v1/` to it.

**nginx** (`install.sh` and the Docker configuration add this rule for you):

```nginx
location ^~ /api/v1/ {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root/api/v1/index.php;
    fastcgi_pass unix:/var/run/php/php8.4-fpm.sock;   # your PHP-FPM address
}
```

**Apache** — the rule ships in `api/v1/.htaccess`; `mod_rewrite` must be enabled.

**Without touching the configuration** a fallback URL form works, with the route passed as a parameter:

```
/api/v1/index.php?route=/campaigns/5
```

## Tokens and scopes

Tokens are issued **from the server's shell only**. There is deliberately no HTTP call that creates a token or widens its permissions.

```bash
# from the code/ directory (in Docker: docker exec -u www-data greentds-php ...)
php api/v1/bin/token.php scopes                     # list of scopes
php api/v1/bin/token.php create --name="Reports" --scopes=stats:read,campaigns:read
php api/v1/bin/token.php create --name="Full access" --scopes='*' --ips=203.0.113.7 --expires-days=90
php api/v1/bin/token.php list                       # tokens, scopes, when and from where they were used
php api/v1/bin/token.php revoke --id=1d895e95f68b   # revoke
```

A token is shown once, when created. Only its SHA-256 is stored; a lost token cannot be recovered, only replaced.

`create` options:

| Option | Purpose |
|---|---|
| `--name` | label for listings and the audit trail |
| `--scopes` | comma-separated permissions |
| `--ips` | optional list of addresses or CIDR blocks (`203.0.113.7,10.0.0.0/8`) the token is accepted from |
| `--expires-days` | optional lifetime in days |

### Scopes

| Scope | Allows |
|---|---|
| `campaigns:read` | list campaigns and read their full settings (including the campaign API key and postback keys) |
| `campaigns:write` | create, edit, rename, clone, delete campaigns; saved statistics tables |
| `stats:read` | statistics, dashboard, click logs |
| `settings:read` | common settings: trafficback, timezone, table layouts |
| `settings:write` | change common settings |
| `files:read` | list and read landing and Safe Page files |
| `files:write` | upload, edit and delete files. **Uploaded PHP is executed by the tracker — this scope equals server access** |
| `system:read` | system status, logs, backup list, database summary, API audit trail |
| `system:write` | system settings, create/restore/delete backups, delete statistics, compact the database |
| `*` | all of the above |

A write scope includes read access to the same area. Grant the minimum: a reporting bot only needs `stats:read`.

## Requests and responses

- Base URL: `https://<tracker domain>/api/v1`.
- Authentication header: `Authorization: Bearer gtds_...` (or `X-Api-Key: gtds_...`). Tokens are never accepted in the URL.
- Request bodies are JSON with `Content-Type: application/json`.
- Success: `{"data": ..., "meta": {...}}`. Error: `{"error": {"code", "message", "details"}, "requestId": "..."}`.
- `requestId` is also returned as `X-Request-Id` and written to the server log.

| Status | When |
|---|---|
| `200`, `201`, `204` | success (204 has no body) |
| `400` | malformed JSON or URL |
| `401` | token missing, wrong, revoked or expired |
| `403` | the token lacks the scope (`insufficient_scope`), the address is not allowed (`ip_not_allowed`) or the request is not HTTPS (`https_required`) |
| `404` | no such object or endpoint |
| `409` | conflict: name taken, stale settings revision, operation already running |
| `413` | body or file over the limit |
| `422` | invalid data; `details.field` names the field |
| `429` | rate limit exceeded or too many failed authentications; see `Retry-After` |

All reports take `from`, `to` (inclusive) and an optional `timezone`. A bound is a date `2026-11-30` (the whole day in that timezone), an ISO 8601 date-time, or a Unix timestamp. With no bounds the period is today in the campaign's timezone.

Quick check:

```bash
export GTDS=https://tracker.example.com/api/v1
export TOKEN=gtds_...
curl -H "Authorization: Bearer $TOKEN" $GTDS/ping
curl -H "Authorization: Bearer $TOKEN" $GTDS/auth/token      # which token this is and what it may do
```

## Campaigns

| Call | Action |
|---|---|
| `GET /campaigns` | list: id, name, alias, domains |
| `POST /campaigns` | create (`name`, optional `settings`) |
| `GET /campaigns/{id}` | campaign with full settings |
| `PATCH /campaigns/{id}` | rename and/or change settings |
| `DELETE /campaigns/{id}` | delete together with its clicks and conversions |
| `POST /campaigns/{id}/clone` | clone (`name`); the clone gets a new alias and a new API key, domains are not copied |
| `GET /campaigns/{id}/conversion-statuses` | conversion status catalog: aliases, `per_click`, repeat rule |
| `POST /campaigns/{id}/conversion-statuses` | add a status (`name`, `aliases`, `per_click`, `repeat`) |
| `PATCH /campaigns/{id}/conversion-statuses/{status}` | change `aliases`, `per_click`, `repeat` (the name is immutable) |
| `DELETE /campaigns/{id}/conversion-statuses/{status}` | delete a custom status |
| `GET /campaigns/{id}/conversion-statuses/{status}/usage` | where a conversion status is used |

### How settings updates work

Send **only what changes** in `settings`. The merge rule is the one the admin panel editor uses:

- objects are merged key by key — fields you omit keep their value;
- **arrays are replaced as a whole** — send `domains`, `black.flows`, `postback.s2s`, `conversions.statuses` in full.

The easiest way to learn the structure is `GET /campaigns/{id}`. Sections: `domains`, `alias`, `apikey`, `saveuserflow`, `uniqueness`, `white` (Safe Page and filters), `black` (flows, steps, JS checks), `scripts`, `events`, `conversions`, `postback`, `statistics`.

```bash
# domains and uniqueness
curl -X PATCH $GTDS/campaigns/5 -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -d '{
  "name": "Summer 2026",
  "settings": {
    "domains": ["shop.example.com", "*.promo.example.com"],
    "uniqueness": {"enabled": true, "ttl_hours": 48}
  }
}'

# a funnel: one step, two offers split 75/25
curl -X PATCH $GTDS/campaigns/5 -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -d '{
  "settings": {"black": {"flows": [{
    "name": "Main", "filters": [], "distribution": "weighted",
    "steps": [{"action": "redirect", "redirect": {"type": 302, "urls": [
      {"url": "https://offer.example/a?click={clickid}", "weight": 3},
      {"url": "https://offer.example/b?click={clickid}", "weight": 1}
    ]}}]
  }]}}
}'
```

What is checked on save:

- unknown settings sections are rejected;
- domains and alias — format and overlap with other campaigns (`domain_rejected`);
- uniqueness, events, conversion statuses, postbacks, funnel steps and MVT tests — by the admin panel's own rules (for example, a built-in status cannot be removed and a postback cannot reference a missing status);
- landing folders used in flow steps and Safe Page folders must already be uploaded — otherwise a flow would lead nowhere;
- finally the settings are trial-loaded by the tracker's model: if the tracker could not read them, nothing is saved.

A rejected request changes nothing. If `POST /campaigns` with `settings` fails validation, no campaign is created.

Within `statistics`, `PATCH` changes only `timezone`. Saved tables and column layouts have their own calls, below.

## Statistics

| Call | Action |
|---|---|
| `POST /campaigns/{id}/statistics/query` | ad-hoc report: any metrics, grouping, filters |
| `GET /campaigns/{id}/report-fields` | metrics and dimensions available for this campaign |
| `GET /statistics/campaigns` | dashboard: totals per campaign for a period |
| `GET /campaigns/{id}/statistics/tables` | saved report tables |
| `POST /campaigns/{id}/statistics/tables` | save a new table |
| `PUT /campaigns/{id}/statistics/tables/{name}` | replace (and optionally rename) a table |
| `DELETE /campaigns/{id}/statistics/tables/{name}` | delete a table |
| `GET /campaigns/{id}/statistics/tables/{name}/data` | run a saved table for a period |
| `POST /campaigns/{id}/statistics/tables/{name}/share` | copy a table to other campaigns (`targetCampaignIds`) |
| `GET /meta/report-fields` | reference of fields, filters and operators |

### Ad-hoc report

```bash
curl -X POST $GTDS/campaigns/5/statistics/query -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -d '{
  "from": "2026-11-01", "to": "2026-11-30", "timezone": "Europe/Moscow",
  "columns": ["clicks", "uniques", "conversion", "revenue", "costs", "profit", "roi",
    {"field": "custom.rpc", "custom": true, "title": "Revenue per click", "formula": "revenue/clicks", "decimals": 3},
    {"field": "status.deps", "status_metric": true, "title": "Deposits", "status": "Purchase", "calculation": "count"}],
  "groupBy": ["date", "country"],
  "filters": {"condition": "AND", "rules": [
    {"field": "country", "operator": "in", "value": ["US", "DE"]},
    {"field": "param.utm_source", "operator": "=", "value": "fb"},
    {"field": "os", "operator": "!=", "value": "Windows"}]},
  "orderBy": [{"field": "clicks", "dir": "desc"}]
}'
```

The response is a tree following the grouping levels, plus grand totals:

```json
{"data": {
  "rows": [
    {"group": "2026-11-28", "clicks": 97, "revenue": 50.0, "children": [
      {"group": "US", "clicks": 60, "revenue": 50.0},
      {"group": "DE", "clicks": 37, "revenue": 0.0}]}],
  "totals": {"clicks": 400, "revenue": 500.0}},
 "meta": {"from": 1795824000, "to": 1796169599, "timezone": "Europe/Moscow", "groupBy": ["date", "country"]}}
```

- **Metrics** (`columns`): built-in — `clicks`, `uniques`, `flow_uniques`, `uniques_ratio`, `conversion`, `cra`, `purchase`, `hold`, `reject`, `trash`, `revenue`, `costs`, `profit`, `roi`, `epc`, `uepc`, `cpc`, `ucpc`, `cpa`, `ec`; the campaign's event metrics (`event.scroll_50.count`, `performance.lcp.p75`, ...); your own formulas (`custom: true`) and status counters (`status_metric: true`).
- **Grouping** (`groupBy`, up to 6 levels): `date`, `country`, `isp`, `lang`, `os`, `osver`, `device`, `brand`, `model`, `client`, `clientver`, `flow`, `step`, `landing`, any click parameter as `param.<name>`, and `mvt` together with an `mvt` object (flow, step, landing, tests).
- **Filters** (`filters`): a list of conditions joined by one `AND` or `OR`. Operators: `=`, `!=`, `in`, `not_in`, `is_null`, `is_not_null`. Fields are click columns or `param.<name>`.

An unknown metric, dimension, filter field or operator is a `422`, not "ignored": you never silently get a report with a filter left out.

## Click logs

| Call | Action |
|---|---|
| `GET /campaigns/{id}/clicks` | campaign clicks; `view` = `allowed` (default), `blocked`, `leads` |
| `GET /trafficback/clicks` | requests that matched no campaign |
| `GET /clicks/{clickId}` | one click by its click id |
| `GET /campaigns/{id}/click-layouts` | column layouts and default filters the admin panel uses |
| `PUT /campaigns/{id}/click-layouts/{view}` | set a layout (`columns`, `filters`) |

List parameters: `from`, `to`, `timezone`, `page`, `size` (up to 5000, default 100), `sort` (a column or `param.<name>`), `dir` (`asc`/`desc`), `search` (substring of userid or clickid; `allowed` and `leads` only), `filters` (the same filters object, JSON in the query parameter).

```bash
curl -G $GTDS/campaigns/5/clicks -H "Authorization: Bearer $TOKEN" \
  --data-urlencode 'view=leads' --data-urlencode 'from=2026-11-01' --data-urlencode 'to=2026-11-30' \
  --data-urlencode 'size=500' --data-urlencode 'sort=time' --data-urlencode 'dir=asc' \
  --data-urlencode 'filters={"rules":[{"field":"status","operator":"=","value":"Purchase"}]}'
```

`meta` carries `page`, `size` and `lastPage`. URL parameters captured with the click are in each row's `params`.

## Settings

| Call | Action |
|---|---|
| `GET /settings/common` | trafficback URL, statistics timezone, dashboard and trafficback table layouts |
| `PATCH /settings/common` | change `trafficBackUrl`, `timezone`, `layouts.dashboard`, `layouts.trafficback` |
| `GET /settings/system` | system settings and their `revision` |
| `PUT /settings/system` | change system settings |

System settings are protected against concurrent edits: send the `revision` from your last `GET`; if the settings changed meanwhile you get `409 revision_conflict` with the current revision.

```bash
curl -X PUT $GTDS/settings/system -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"revision": 7, "settings": {"debug": false, "logRetentionDays": 14}}'
```

The admin password (`adminPassword`) is write-only: responses always return it empty, and an empty value on save keeps the current password.

## Landing and Safe Page files

`{type}` is `landings` (landings and prelandings) or `whites` (Safe Pages).

| Call | Action |
|---|---|
| `GET /files/{type}` | list folders |
| `POST /files/{type}` | upload a ZIP as a new folder (`multipart/form-data`: `folder`, `archive`) |
| `GET /files/{type}/{folder}` | file tree |
| `DELETE /files/{type}/{folder}` | delete a folder |
| `GET /files/{type}/{folder}/file?path=...` | read a file |
| `PUT /files/{type}/{folder}/file?path=...` | create or replace a file (`content`, `encoding`: `utf-8` or `base64`) |
| `DELETE /files/{type}/{folder}/file?path=...` | delete a file or directory |
| `POST /files/{type}/{folder}/move` | rename or move (`from`, `to`) |
| `POST /files/{type}/{folder}/directories` | create a directory (`path`) |

```bash
curl -X POST $GTDS/files/landings -H "Authorization: Bearer $TOKEN" -F folder=promo1 -F archive=@promo1.zip
```

Archive requirements match the admin panel: `index.php` or `index.html` at the root or inside a single top-level directory. In addition the API rejects archives with `../` paths, with symbolic links, or that unpack beyond the limit; hidden files and `__MACOSX` are skipped. An archive is unpacked into a temporary directory and appears in place only when complete.

`path` values are relative and use `/`. `..`, absolute paths and names starting with a dot (`.htaccess`, `.user.ini`) are refused. Symbolic links leading outside the folder are not followed.

## System: status, logs, backups, database cleanup

| Call | Action |
|---|---|
| `GET /system/status` | versions, free disk space, database, cache and log sizes |
| `GET /system/logs` | server log or postback log (`view=postbacks`); filters `levels`, `sources`, `search`; paged with `cursor` |
| `GET /system/audit` | API audit trail: every write call and every rejected authentication |
| `GET /system/domain-check?domain=...` | whether a domain points at this server |
| `GET /system/backups` | list backups |
| `POST /system/backups` | create a backup (`mode`: `full` or `quick` — without the click database) |
| `DELETE /system/backups/{backupId}` | delete a backup |
| `POST /system/backups/{backupId}/restore` | restore the system from a backup (requires `"confirmation": "RESTORE"`) |
| `GET /system/backups/operations/{operationId}` | operation progress |
| `GET /system/database` | stored statistics per campaign, database size |
| `POST /system/database/cleanup/preview` | step 1 of deleting statistics: what would be removed |
| `POST /system/database/cleanup` | step 2: start the deletion |
| `POST /system/database/jobs/{jobId}/batch` | delete the next batch |
| `POST /system/database/jobs/{jobId}/cancel` | stop |
| `POST /system/database/compact` | compact the database file |
| `GET /system/database/jobs/current` | this token's current job |

### Deleting statistics

Deletion is irreversible, so it takes two steps, as in the admin panel:

```bash
SEL='"campaignIds":[5],"includeTrafficback":false,"from":"2026-01-01","to":"2026-06-30"'

# 1. preview: how many rows match, plus a single-use previewToken valid for 10 minutes
curl -X POST $GTDS/system/database/cleanup/preview -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -d "{$SEL}"

# 2. start — same selection, the preview token and a confirmation
curl -X POST $GTDS/system/database/cleanup -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d "{$SEL,\"previewToken\":\"...\",\"confirmation\":\"DELETE\"}"

# 3. repeat while status = "deleting"
curl -X POST $GTDS/system/database/jobs/<jobId>/batch -H "Authorization: Bearer $TOKEN"

# 4. when status = "ready_to_compact" — reclaim the disk space
curl -X POST $GTDS/system/database/compact -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -d '{"jobId":"<jobId>"}'
```

The preview token is bound to the exact campaigns and dates: change anything between the steps and the start is refused (`409 preview_mismatch`).

## Security

- **Off by default.** With no tokens issued the module answers `404`.
- **Tokens** carry 256 bits of randomness; only a hash is stored. Issuing and revoking happen in the server shell only. A token can be limited by scopes, source addresses and lifetime.
- **Tracker code is not loaded before the token is verified.** An unauthenticated request touches the module only.
- **HTTPS only.** Plain HTTP is accepted from loopback and private addresses only. Tokens in the URL are not accepted (they would end up in logs).
- **Limits.** 300 requests per minute per token; 10 failed authentications from one address within 5 minutes lock out further *failed* attempts (`429`). A request with a valid token is never locked out — otherwise anyone behind the same NAT or proxy could switch your API off.
- **Audit trail.** Every write call (including those refused for missing scope) and every failed authentication is recorded: time, token, address, method, path, status. Request bodies and tokens are never recorded. Retention is 90 days.
- **Strict input.** Extra fields, unknown filters and columns are errors. Filter values reach SQL as bound parameters only.
- **Files.** Leaving a landing folder is impossible: path segments are validated and the final path is checked after resolving symbolic links.
- **Errors.** The client sees a code and a readable message; details of internal failures go to the server log only, tagged with the `requestId`.
- **Token storage** is the file `tmp/mgmtapi.db`. The `tmp/` directory is not served over HTTP and is excluded from backups and updates, so restoring an old backup can never revive a revoked token. When moving to another server, issue the tokens again.
- **CORS** is not enabled: the API cannot be called from a browser on another site. It is meant for server-side clients.

Recommendations: one token per integration, minimal scopes, `--ips` and `--expires-days` for tokens holding `files:write`, `system:write` or `*`.

## Module configuration

Defaults live in `api/v1/config.php`. To change them create `config.local.php` next to it (untracked by Git, never overwritten by updates) and return only the keys you need:

```php
<?php
return [
    'allowedHosts' => ['tracker.example.com'],      // answer on this domain only
    'trustedProxies' => ['172.18.0.1'],             // proxies whose client-address headers are trusted
    'rateLimit' => ['requestsPerMinute' => 600],
];
```

| Key | Default | Purpose |
|---|---|---|
| `enabled` | `true` | master switch; `false` always answers `404` |
| `requireHttps` | `true` | accept only HTTPS from public addresses |
| `allowedHosts` | `[]` | domains the API answers on; empty means any tracker domain |
| `trustedProxies` | `[]` | addresses or CIDR blocks of reverse proxies (Cloudflare Tunnel, load balancer). `CF-Connecting-IP` and `X-Forwarded-For` are honoured from these only |
| `rateLimit.requestsPerMinute` | `300` | per-token limit |
| `rateLimit.authFailures` / `authFailureWindow` | `10` / `300` | threshold and window for locking out failed authentications |
| `maxBodyBytes` | 2 MB | JSON request body limit |
| `upload.maxArchiveBytes` / `maxExtractedBytes` / `maxEntries` | 100 MB / 500 MB / 20000 | uploaded archive limits |
| `maxFileBytes` | 5 MB | single file limit for read and write |
| `auditRetentionDays` | `90` | audit trail retention |

**If the tracker sits behind a proxy** (Cloudflare Tunnel, Docker with a published port), list its address in `trustedProxies`. Otherwise every client looks like the proxy's address and binding tokens to IPs will not work.

## What the API does not do

- **Issue tokens** — shell only (see [Tokens and scopes](#tokens-and-scopes)).
- **Receive traffic and conversions** — those are separate public endpoints, see [API and Endpoints](api-and-endpoints.md).

## For developers: coupling with the admin panel

The module calls functions from two admin panel files, `campeditor.php` and `clmnseditor.php`. So that they can be included as a library, the request handler in each is wrapped in a function (`campeditor_handle_request`, `clmnseditor_handle_request`) that runs only when the file is requested directly.

If admin panel work moves the handler code back to the top level of the file, the API will not execute it blindly: every request gets a `503` naming the incompatible file. The rest of the tracker and the admin panel keep working.
