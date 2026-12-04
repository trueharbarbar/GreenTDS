# Management API — endpoint reference

> Generated from `code/api/v1/openapi.json` by `php tests/tools/build_api_reference.php`. Do not edit by hand.

Every call of the GreenTDS Management API with a runnable example and a sample response. For setup, tokens, scopes and the rules of settings updates see the [Management API guide](management-api.md).

**Conventions**

- Base URL: `https://<tracker domain>/api/v1`. Without URL rewriting use `https://<tracker domain>/api/v1/index.php?route=<path>`.
- Authentication: header `Authorization: Bearer gtds_...` on every request. Tokens are created on the server: `php api/v1/bin/token.php create --name=... --scopes=...`.
- Request bodies are JSON (`Content-Type: application/json`), except the archive upload, which is `multipart/form-data`.
- Success: `{"data": ..., "meta": {...}}`. Error: `{"error": {"code": "...", "message": "...", "details": {...}}, "requestId": "..."}`.
- Statuses: `200`/`201` success, `204` success without a body, `400` malformed request, `401` no valid token, `403` missing scope / address not allowed / not HTTPS, `404` not found, `409` conflict, `413` too large, `422` invalid data (`details.field` names the field), `429` rate limited (see `Retry-After`).
- Periods: `from` and `to` (inclusive) accept `YYYY-MM-DD`, an ISO 8601 date-time or a Unix timestamp; `timezone` is an IANA name. Without them the period is today.
- Filters: `{"condition": "AND"|"OR", "rules": [{"field", "operator", "value"}]}` with operators `=`, `!=`, `in`, `not_in`, `is_null`, `is_not_null`. Any URL parameter captured with a click is addressable as `param.<name>`. In `GET` calls the object is passed JSON-encoded in the `filters` query parameter.
- **Affiliate postbacks are not sent to this API** but to the tracker itself: `https://<tracker domain>/api/postback.php?clickid=...&status=...`. `GET /campaigns/{id}/postback-guide` returns ready URLs for every status of a campaign, the parameters and the meaning of every response code; the plain-language version is the [postback guide](postback-guide.md).
- Campaign settings (`PATCH /campaigns/{id}`): objects are merged key by key, arrays are replaced as a whole.
- Flow and Safe Page filters inside campaign settings use the campaign editor's rule format: `{"condition": "AND"|"OR", "rules": [{"id", "field", "type": "string", "input": "text", "operator", "value"}], "valid": true}`. Rule ids: `os`, `osver`, `device`, `bot`, `brand`, `model`, `client`, `clientver`, `country`, `lang`, `useragent`, `isp`, `referer`, `domain`, `host`, `vpntor`, `ipbase`, `urlparam`, `uniqueness`. Operators: `in`, `not_in`, `contains`, `not_contains`, `equal`, `not_equal`, `less_or_equal`, `greater_or_equal`; for `urlparam` — `param_in`, `param_not_in`, `param_exists`, `param_not_exists` with `"value": ["<parameter>", "<values, comma-separated>"]`. Flows are tried top to bottom: the first whose filters match gets the visitor, and a flow without filters matches everyone. A request matching the Safe Page filters is shown the Safe Page.

The examples below assume:

```bash
export BASE=https://tracker.example.com/api/v1
export TOKEN=gtds_...
```

## Contents

### General

| Call | What it does | Scope |
|---|---|---|
| [`GET /ping`](#get-ping) | Health check | any valid token |
| [`GET /auth/token`](#get-auth-token) | Describe the calling token | any valid token |
| [`GET /auth/scopes`](#get-auth-scopes) | List all scopes with descriptions | any valid token |
| [`GET /meta/report-fields`](#get-meta-report-fields) | Columns, dimensions, filter fields and operators accepted by reports and click logs | any valid token |

### Campaigns

| Call | What it does | Scope |
|---|---|---|
| [`GET /campaigns`](#get-campaigns) | List campaigns | `campaigns:read` |
| [`POST /campaigns`](#post-campaigns) | Create a campaign | `campaigns:write` |
| [`GET /campaigns/{id}`](#get-campaigns-id) | Get a campaign with its full settings | `campaigns:read` |
| [`PATCH /campaigns/{id}`](#patch-campaigns-id) | Rename a campaign and/or change its settings | `campaigns:write` |
| [`DELETE /campaigns/{id}`](#delete-campaigns-id) | Delete a campaign together with its clicks and conversions | `campaigns:write` |
| [`POST /campaigns/{id}/clone`](#post-campaigns-id-clone) | Clone a campaign | `campaigns:write` |
| [`GET /campaigns/{id}/postback-guide`](#get-campaigns-id-postback-guide) | How to send postbacks to this campaign: URLs, parameters, statuses, response codes | `campaigns:read` |
| [`GET /campaigns/{id}/conversion-statuses`](#get-campaigns-id-conversion-statuses) | Conversion status catalog of a campaign | `campaigns:read` |
| [`POST /campaigns/{id}/conversion-statuses`](#post-campaigns-id-conversion-statuses) | Add a custom conversion status | `campaigns:write` |
| [`PATCH /campaigns/{id}/conversion-statuses/{status}`](#patch-campaigns-id-conversion-statuses-status) | Change aliases and/or the repeat rule of a status | `campaigns:write` |
| [`DELETE /campaigns/{id}/conversion-statuses/{status}`](#delete-campaigns-id-conversion-statuses-status) | Delete a custom conversion status | `campaigns:write` |
| [`GET /campaigns/{id}/conversion-statuses/{status}/usage`](#get-campaigns-id-conversion-statuses-status-usage) | Where a conversion status is used | `campaigns:read` |
| [`GET /campaigns/{id}/report-fields`](#get-campaigns-id-report-fields) | Statistics columns available for this campaign | `stats:read` |

### Statistics

| Call | What it does | Scope |
|---|---|---|
| [`GET /statistics/campaigns`](#get-statistics-campaigns) | Dashboard: totals per campaign for a period | `stats:read` |
| [`POST /campaigns/{id}/statistics/query`](#post-campaigns-id-statistics-query) | Run an ad-hoc report | `stats:read` |
| [`GET /campaigns/{id}/statistics/tables`](#get-campaigns-id-statistics-tables) | List saved report tables | `campaigns:read` |
| [`POST /campaigns/{id}/statistics/tables`](#post-campaigns-id-statistics-tables) | Save a new report table | `campaigns:write` |
| [`PUT /campaigns/{id}/statistics/tables/{name}`](#put-campaigns-id-statistics-tables-name) | Replace (and optionally rename) a saved table | `campaigns:write` |
| [`DELETE /campaigns/{id}/statistics/tables/{name}`](#delete-campaigns-id-statistics-tables-name) | Delete a saved table | `campaigns:write` |
| [`GET /campaigns/{id}/statistics/tables/{name}/data`](#get-campaigns-id-statistics-tables-name-data) | Run a saved table for a period | `stats:read` |
| [`POST /campaigns/{id}/statistics/tables/{name}/share`](#post-campaigns-id-statistics-tables-name-share) | Copy a saved table to other campaigns | `campaigns:write` |

### Click logs

| Call | What it does | Scope |
|---|---|---|
| [`GET /campaigns/{id}/clicks`](#get-campaigns-id-clicks) | Click log of a campaign | `stats:read` |
| [`GET /trafficback/clicks`](#get-trafficback-clicks) | Trafficback log (requests that matched no campaign) | `stats:read` |
| [`GET /clicks/{clickId}`](#get-clicks-clickid) | Get one click by its click id | `stats:read` |
| [`GET /campaigns/{id}/click-layouts`](#get-campaigns-id-click-layouts) | Column layouts and default filters the admin panel uses for click tables | `campaigns:read` |
| [`PUT /campaigns/{id}/click-layouts/{view}`](#put-campaigns-id-click-layouts-view) | Set the admin panel layout of one click table | `campaigns:write` |

### Settings

| Call | What it does | Scope |
|---|---|---|
| [`GET /settings/common`](#get-settings-common) | Common settings: trafficback URL, timezone, shared layouts | `settings:read` |
| [`PATCH /settings/common`](#patch-settings-common) | Change common settings | `settings:write` |
| [`GET /settings/system`](#get-settings-system) | System settings with their revision | `system:read` |
| [`PUT /settings/system`](#put-settings-system) | Change system settings | `system:write` |

### Landing and Safe Page files

| Call | What it does | Scope |
|---|---|---|
| [`GET /files/{type}`](#get-files-type) | List folders | `files:read` |
| [`POST /files/{type}`](#post-files-type) | Upload a ZIP archive as a new folder | `files:write` |
| [`GET /files/{type}/{folder}`](#get-files-type-folder) | File tree of a folder | `files:read` |
| [`DELETE /files/{type}/{folder}`](#delete-files-type-folder) | Delete a folder | `files:write` |
| [`GET /files/{type}/{folder}/file`](#get-files-type-folder-file) | Read a file | `files:read` |
| [`PUT /files/{type}/{folder}/file`](#put-files-type-folder-file) | Create or replace a file | `files:write` |
| [`DELETE /files/{type}/{folder}/file`](#delete-files-type-folder-file) | Delete a file or directory | `files:write` |
| [`POST /files/{type}/{folder}/move`](#post-files-type-folder-move) | Rename or move a file or directory inside the folder | `files:write` |
| [`POST /files/{type}/{folder}/directories`](#post-files-type-folder-directories) | Create a directory | `files:write` |

### System

| Call | What it does | Scope |
|---|---|---|
| [`GET /system/status`](#get-system-status) | Versions, disk, database, cache and log sizes | `system:read` |
| [`GET /system/logs`](#get-system-logs) | Server or postback log, newest first | `system:read` |
| [`GET /system/audit`](#get-system-audit) | API audit trail: write calls and rejected authentications | `system:read` |
| [`GET /system/domain-check`](#get-system-domain-check) | Check whether a domain points at this server | `system:read` |
| [`GET /system/backups`](#get-system-backups) | List backups and the latest backup operation | `system:read` |
| [`POST /system/backups`](#post-system-backups) | Create a backup | `system:write` |
| [`GET /system/backups/operations/{operationId}`](#get-system-backups-operations-operationid) | Progress of a backup or restore operation | `system:read` |
| [`DELETE /system/backups/{backupId}`](#delete-system-backups-backupid) | Delete a backup | `system:write` |
| [`POST /system/backups/{backupId}/restore`](#post-system-backups-backupid-restore) | Restore the whole system from a backup | `system:write` |
| [`GET /system/database`](#get-system-database) | Stored statistics per campaign and database size | `system:read` |
| [`POST /system/database/cleanup/preview`](#post-system-database-cleanup-preview) | Step 1 of deleting statistics: preview the selection | `system:write` |
| [`POST /system/database/cleanup`](#post-system-database-cleanup) | Step 2: start the irreversible cleanup job | `system:write` |
| [`GET /system/database/jobs/current`](#get-system-database-jobs-current) | The cleanup or compaction job owned by this token | `system:read` |
| [`POST /system/database/jobs/{jobId}/batch`](#post-system-database-jobs-jobid-batch) | Delete the next batch of a cleanup job | `system:write` |
| [`POST /system/database/jobs/{jobId}/cancel`](#post-system-database-jobs-jobid-cancel) | Stop a cleanup job | `system:write` |
| [`POST /system/database/compact`](#post-system-database-compact) | Compact the database file | `system:write` |

## General

<a id="get-ping"></a>

### `GET /ping`

Health check.

**Scope:** any valid token

**Request**

```bash
curl "$BASE/ping" \
  -H "Authorization: Bearer $TOKEN"
```

**Response `200`**

```json
{
    "data": {
        "status": "ok",
        "version": "1.0.0",
        "time": 1796235332
    }
}
```

<a id="get-auth-token"></a>

### `GET /auth/token`

Describe the calling token.

**Scope:** any valid token

**Request**

```bash
curl "$BASE/auth/token" \
  -H "Authorization: Bearer $TOKEN"
```

**Response `200`**

```json
{
    "data": {
        "id": "1d895e95f68b",
        "name": "Reporting bot",
        "scopes": [
            "stats:read",
            "campaigns:read"
        ],
        "expiresAt": 1804011332,
        "ip": "203.0.113.7"
    }
}
```

<a id="get-auth-scopes"></a>

### `GET /auth/scopes`

List all scopes with descriptions.

**Scope:** any valid token

**Request**

```bash
curl "$BASE/auth/scopes" \
  -H "Authorization: Bearer $TOKEN"
```

**Response `200`**

```json
{
    "data": {
        "campaigns:read": "List campaigns and read their full settings (includes campaign API and postback keys).",
        "campaigns:write": "Create, edit, rename, clone and delete campaigns and their saved statistics tables.",
        "stats:read": "Read statistics, dashboards and click logs.",
        "settings:read": "Read common settings: trafficback URL, timezone, table layouts.",
        "settings:write": "Change common settings.",
        "files:read": "List and read landing and safe page files.",
        "files:write": "Upload, edit and delete landing and safe page files. Uploaded PHP is executed by the tracker.",
        "system:read": "Read system status, logs, backup list, database summary and the API audit trail.",
        "system:write": "Change system settings, create/restore/delete backups, delete statistics, compact the database.",
        "*": "Everything above."
    }
}
```

<a id="get-meta-report-fields"></a>

### `GET /meta/report-fields`

Columns, dimensions, filter fields and operators accepted by reports and click logs.

**Scope:** any valid token

**Request**

```bash
curl "$BASE/meta/report-fields" \
  -H "Authorization: Bearer $TOKEN"
```

**Response `200`**

```json
{
    "data": {
        "filterOperators": [
            "=",
            "!=",
            "in",
            "not_in",
            "is_null",
            "is_not_null"
        ],
        "dashboard": {
            "columns": [
                "clicks",
                "uniques",
                "conversion",
                "revenue",
                "…"
            ],
            "filterFields": [
                "country",
                "os",
                "flow",
                "status",
                "…"
            ]
        },
        "statistics": {
            "groupBy": [
                "date",
                "country",
                "os",
                "flow",
                "landing",
                "…"
            ],
            "filterFields": [
                "country",
                "os",
                "flow",
                "landing",
                "status",
                "…"
            ]
        },
        "clicks": {
            "views": [
                "allowed",
                "blocked",
                "leads",
                "trafficback"
            ],
            "sortFields": [
                "time",
                "country",
                "status",
                "…"
            ],
            "maxPageSize": 5000
        },
        "customFields": "Any URL parameter captured with the click is addressable as \"param.<name>\" in filters, grouping and sorting."
    }
}
```

## Campaigns

<a id="get-campaigns"></a>

### `GET /campaigns`

List campaigns.

**Scope:** `campaigns:read`

**Request**

```bash
curl "$BASE/campaigns" \
  -H "Authorization: Bearer $TOKEN"
```

**Response `200`**

```json
{
    "data": [
        {
            "id": 5,
            "name": "Summer sale",
            "alias": "vq15ocv",
            "domains": [
                "shop.example.com"
            ]
        },
        {
            "id": 6,
            "name": "Winter test",
            "alias": "77w3l3v",
            "domains": []
        }
    ]
}
```

<a id="post-campaigns"></a>

### `POST /campaigns`

Create a campaign.

**Scope:** `campaigns:write`

Creates a campaign from the tracker defaults and, when `settings` is given, applies it like a PATCH. If the settings are rejected nothing is created.

**Request**

```bash
curl -X POST "$BASE/campaigns" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "name": "Summer sale",
    "settings": {
        "domains": [
            "shop.example.com"
        ]
    }
}'
```

**Response `201`**

```json
{
    "data": {
        "id": 5,
        "name": "Summer sale",
        "settings": {
            "domains": [
                "shop.example.com"
            ],
            "alias": "vq15ocv",
            "apikey": "9243A1F0-52C7-4E0B-9D11-6C2F0B7E4A10",
            "saveuserflow": false,
            "uniqueness": {
                "enabled": true,
                "method": "cookie_ip_ua",
                "ttl_hours": 48,
                "get_parameter": ""
            },
            "white": {
                "action": "error",
                "errorcodes": [
                    "404"
                ],
                "filters": {
                    "condition": "AND",
                    "rules": []
                }
            },
            "black": {
                "jsconnect": "redirect",
                "flows": [
                    {
                        "name": "Main",
                        "filters": [],
                        "distribution": "weighted",
                        "steps": [
                            {
                                "action": "redirect",
                                "folders": [],
                                "redirect": {
                                    "type": 302,
                                    "urls": [
                                        {
                                            "url": "https://offer.example/a?click={clickid}",
                                            "label": "offer.example",
                                            "weight": 75
                                        },
                                        {
                                            "url": "https://offer.example/b?click={clickid}",
                                            "label": "offer.example",
                                            "weight": 25
                                        }
                                    ]
                                }
                            }
                        ]
                    }
                ]
            },
            "postback": {
                "pbkey": {
                    "enabled": false,
                    "keys": []
                },
                "s2s": []
            },
            "…": "scripts, events, conversions, statistics — see GET /campaigns/{id} on your installation"
        }
    }
}
```

<a id="get-campaigns-id"></a>

### `GET /campaigns/{id}`

Get a campaign with its full settings.

**Scope:** `campaigns:read`

| Parameter | In | Type | Description |
|---|---|---|---|
| `id` | path | integer | Required. Campaign id. |

**Request**

```bash
curl "$BASE/campaigns/5" \
  -H "Authorization: Bearer $TOKEN"
```

**Response `200`**

```json
{
    "data": {
        "id": 5,
        "name": "Summer sale",
        "settings": {
            "domains": [
                "shop.example.com"
            ],
            "alias": "vq15ocv",
            "apikey": "9243A1F0-52C7-4E0B-9D11-6C2F0B7E4A10",
            "saveuserflow": false,
            "uniqueness": {
                "enabled": true,
                "method": "cookie_ip_ua",
                "ttl_hours": 48,
                "get_parameter": ""
            },
            "white": {
                "action": "error",
                "errorcodes": [
                    "404"
                ],
                "filters": {
                    "condition": "AND",
                    "rules": []
                }
            },
            "black": {
                "jsconnect": "redirect",
                "flows": [
                    {
                        "name": "Main",
                        "filters": [],
                        "distribution": "weighted",
                        "steps": [
                            {
                                "action": "redirect",
                                "folders": [],
                                "redirect": {
                                    "type": 302,
                                    "urls": [
                                        {
                                            "url": "https://offer.example/a?click={clickid}",
                                            "label": "offer.example",
                                            "weight": 75
                                        },
                                        {
                                            "url": "https://offer.example/b?click={clickid}",
                                            "label": "offer.example",
                                            "weight": 25
                                        }
                                    ]
                                }
                            }
                        ]
                    }
                ]
            },
            "postback": {
                "pbkey": {
                    "enabled": false,
                    "keys": []
                },
                "s2s": []
            },
            "…": "scripts, events, conversions, statistics — see GET /campaigns/{id} on your installation"
        }
    }
}
```

<a id="patch-campaigns-id"></a>

### `PATCH /campaigns/{id}`

Rename a campaign and/or change its settings.

**Scope:** `campaigns:write`

`settings` is a partial object merged into the stored settings: objects are merged key by key, **arrays are replaced as a whole** (send the complete `black.flows`, `domains`, `postback.s2s`, ...). The same validation as the admin panel editor applies. `statistics` accepts only `timezone`; saved tables and layouts have their own endpoints.

| Parameter | In | Type | Description |
|---|---|---|---|
| `id` | path | integer | Required. Campaign id. |

**Request**

```bash
curl -X PATCH "$BASE/campaigns/5" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "name": "Summer sale v2",
    "settings": {
        "uniqueness": {
            "enabled": true,
            "ttl_hours": 48
        },
        "black": {
            "flows": [
                {
                    "name": "FB traffic",
                    "filters": {
                        "condition": "AND",
                        "rules": [
                            {
                                "id": "urlparam",
                                "field": "urlparam",
                                "type": "string",
                                "input": "text",
                                "operator": "param_in",
                                "value": [
                                    "src",
                                    "fb,meta"
                                ]
                            }
                        ],
                        "valid": true
                    },
                    "distribution": "weighted",
                    "steps": [
                        {
                            "action": "redirect",
                            "redirect": {
                                "type": 302,
                                "urls": [
                                    {
                                        "url": "https://offer.example/a?click={clickid}",
                                        "weight": 3
                                    },
                                    {
                                        "url": "https://offer.example/b?click={clickid}",
                                        "weight": 1
                                    }
                                ]
                            }
                        }
                    ]
                },
                {
                    "name": "Everything else",
                    "filters": [],
                    "steps": [
                        {
                            "action": "folder",
                            "folders": [
                                {
                                    "name": "promo1",
                                    "weight": 100
                                }
                            ]
                        }
                    ]
                }
            ]
        },
        "postback": {
            "s2s": [
                {
                    "url": "https://network.example/postback?click={clickid}&status={status}&sum={payout}",
                    "method": "GET",
                    "statuses": [
                        "Lead",
                        "Purchase"
                    ],
                    "events": []
                }
            ]
        }
    }
}'
```

**Response `200`**

```json
{
    "data": {
        "id": 5,
        "name": "Summer sale v2",
        "settings": {
            "domains": [
                "shop.example.com"
            ],
            "alias": "vq15ocv",
            "apikey": "9243A1F0-52C7-4E0B-9D11-6C2F0B7E4A10",
            "saveuserflow": false,
            "uniqueness": {
                "enabled": true,
                "method": "cookie_ip_ua",
                "ttl_hours": 48,
                "get_parameter": ""
            },
            "white": {
                "action": "error",
                "errorcodes": [
                    "404"
                ],
                "filters": {
                    "condition": "AND",
                    "rules": []
                }
            },
            "black": {
                "jsconnect": "redirect",
                "flows": [
                    {
                        "name": "Main",
                        "filters": [],
                        "distribution": "weighted",
                        "steps": [
                            {
                                "action": "redirect",
                                "folders": [],
                                "redirect": {
                                    "type": 302,
                                    "urls": [
                                        {
                                            "url": "https://offer.example/a?click={clickid}",
                                            "label": "offer.example",
                                            "weight": 75
                                        },
                                        {
                                            "url": "https://offer.example/b?click={clickid}",
                                            "label": "offer.example",
                                            "weight": 25
                                        }
                                    ]
                                }
                            }
                        ]
                    }
                ]
            },
            "postback": {
                "pbkey": {
                    "enabled": false,
                    "keys": []
                },
                "s2s": []
            },
            "…": "scripts, events, conversions, statistics — see GET /campaigns/{id} on your installation"
        }
    }
}
```

<a id="delete-campaigns-id"></a>

### `DELETE /campaigns/{id}`

Delete a campaign together with its clicks and conversions.

**Scope:** `campaigns:write`

| Parameter | In | Type | Description |
|---|---|---|---|
| `id` | path | integer | Required. Campaign id. |

**Request**

```bash
curl -X DELETE "$BASE/campaigns/5" \
  -H "Authorization: Bearer $TOKEN"
```

**Response `204`** — no body

<a id="post-campaigns-id-clone"></a>

### `POST /campaigns/{id}/clone`

Clone a campaign.

**Scope:** `campaigns:write`

The clone starts without domains and with a new alias and a new API key.

| Parameter | In | Type | Description |
|---|---|---|---|
| `id` | path | integer | Required. Campaign id. |

**Request**

```bash
curl -X POST "$BASE/campaigns/5/clone" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "name": "Summer sale (copy)"
}'
```

**Response `201`**

```json
{
    "data": {
        "id": 7,
        "name": "Summer sale (copy)",
        "settings": {
            "domains": [
                "shop.example.com"
            ],
            "alias": "vq15ocv",
            "apikey": "9243A1F0-52C7-4E0B-9D11-6C2F0B7E4A10",
            "saveuserflow": false,
            "uniqueness": {
                "enabled": true,
                "method": "cookie_ip_ua",
                "ttl_hours": 48,
                "get_parameter": ""
            },
            "white": {
                "action": "error",
                "errorcodes": [
                    "404"
                ],
                "filters": {
                    "condition": "AND",
                    "rules": []
                }
            },
            "black": {
                "jsconnect": "redirect",
                "flows": [
                    {
                        "name": "Main",
                        "filters": [],
                        "distribution": "weighted",
                        "steps": [
                            {
                                "action": "redirect",
                                "folders": [],
                                "redirect": {
                                    "type": 302,
                                    "urls": [
                                        {
                                            "url": "https://offer.example/a?click={clickid}",
                                            "label": "offer.example",
                                            "weight": 75
                                        },
                                        {
                                            "url": "https://offer.example/b?click={clickid}",
                                            "label": "offer.example",
                                            "weight": 25
                                        }
                                    ]
                                }
                            }
                        ]
                    }
                ]
            },
            "postback": {
                "pbkey": {
                    "enabled": false,
                    "keys": []
                },
                "s2s": []
            },
            "…": "scripts, events, conversions, statistics — see GET /campaigns/{id} on your installation"
        }
    }
}
```

<a id="get-campaigns-id-postback-guide"></a>

### `GET /campaigns/{id}/postback-guide`

How to send postbacks to this campaign: URLs, parameters, statuses, response codes.

**Scope:** `campaigns:read`

Required scope: `campaigns:read`. Start here before connecting an affiliate network. Postbacks go to the tracker (`/api/postback.php`), not to this API. The answer lists the postback URL, ready URLs per status (repeat statuses are assigned automatically and have no URL), the `/join` and `/fund` shortcuts with their fixed statuses, and what each response code means. `{..._macro}` placeholders are replaced with the partner's own macros.

| Parameter | In | Type | Description |
|---|---|---|---|
| `id` | path | integer | Required. Campaign id. |

**Request**

```bash
curl "$BASE/campaigns/5/postback-guide" \
  -H "Authorization: Bearer $TOKEN"
```

**Response `200`**

```json
{
    "data": {
        "summary": "One click = one clickid. Pass {clickid} to the partner in the offer link, the partner sends it back in a postback with a status. Any status from this campaign catalog (name or alias) is accepted at /api/postback.php; /join and /fund are shortcuts with a fixed status.",
        "trackerHosts": [
            "tracker.example.com"
        ],
        "offerLink": {
            "macro": "{clickid}",
            "example": "https://offer.example/?sub1={clickid}",
            "note": "Put {clickid} into the partner parameter that the partner returns in its postback (sub1, subid, aff_sub, click_id...)."
        },
        "postbackUrl": "https://tracker.example.com/api/postback.php?clickid={clickid_macro}&status={status_macro}&payout={payout_macro}&currency=USD&tid={transaction_id_macro}",
        "methods": [
            "GET",
            "POST (form)"
        ],
        "parameters": [
            {
                "name": "clickid",
                "required": true,
                "description": "The {clickid} the tracker put into the offer link (the partner macro that returns it)."
            },
            {
                "name": "status",
                "required": true,
                "description": "Status name or alias from \"statuses\" below, case-insensitive. Unknown values are rejected."
            }
        ],
        "statuses": [
            {
                "name": "Lead",
                "send": [
                    "Lead",
                    "lead",
                    "pending",
                    "hold",
                    "reg"
                ],
                "per_click": "paid_repeats",
                "repeat": null,
                "exampleUrl": "https://tracker.example.com/api/postback.php?clickid={clickid_macro}&status=lead&payout={payout_macro}&currency=USD&tid={transaction_id_macro}"
            },
            {
                "name": "DepAttempt",
                "send": [
                    "DepAttempt",
                    "dep_attempt"
                ],
                "per_click": "unlimited",
                "repeat": null,
                "exampleUrl": "https://tracker.example.com/api/postback.php?clickid={clickid_macro}&status=dep_attempt&payout={payout_macro}&currency=USD&tid={transaction_id_macro}"
            },
            {
                "name": "Dep2",
                "send": [
                    "Dep2"
                ],
                "per_click": "paid_repeats",
                "repeat": {
                    "of": "Purchase",
                    "number": 2,
                    "and_later": false
                },
                "exampleUrl": null,
                "note": "Assigned automatically to conversion #2 of Purchase on the same click. Keep sending the Purchase status; do not send this one."
            }
        ],
        "perClickModes": {
            "once": "One conversion of the status per click; any repeat answers 409 status_limit.",
            "paid_repeats": "A repeat needs payout > 0 and a new transaction ID (default).",
            "unlimited": "Every postback is recorded, even without payout (deposit attempts)."
        },
        "shortUrls": [
            {
                "url": "https://tracker.example.com/join?ref={clickid_macro}",
                "status": "Lead",
                "note": "Fixed status: always records reg with payout 0. Any status= is ignored."
            },
            {
                "url": "https://tracker.example.com/fund?ref={clickid_macro}&sum={payout_macro}&order={transaction_id_macro}",
                "status": "Purchase",
                "note": "Fixed status: records dep (USD); order is the transaction ID. Any status= is ignored. Repeat deposits of a click go to Redeposit."
            }
        ],
        "responses": [
            {
                "http": 200,
                "code": "accepted",
                "meaning": "Recorded. \"status\" in the answer is the status it was recorded with (Dep2 for a 2nd Dep)."
            },
            {
                "http": 422,
                "code": "unknown_status",
                "meaning": "Status is not in the catalog: add it or an alias (POST /campaigns/{id}/conversion-statuses)."
            }
        ],
        "outgoingPostbackMacros": [
            "{clickid}",
            "{userid}",
            "{domain}",
            "{status}",
            "{payout}",
            "{currency}",
            "{c.<click parameter>}"
        ],
        "test": "Make a real click through the campaign, take its clickid from the click log (GET /campaigns/{id}/clicks) and open the postback URL with it. Partner \"test postbacks\" carry no real clickid and answer click_not_found.",
        "docs": "docs/ru/postback-guide.md (docs/en/postback-guide.md)"
    }
}
```

<a id="get-campaigns-id-conversion-statuses"></a>

### `GET /campaigns/{id}/conversion-statuses`

Conversion status catalog of a campaign.

**Scope:** `campaigns:read`

| Parameter | In | Type | Description |
|---|---|---|---|
| `id` | path | integer | Required. Campaign id. |

**Request**

```bash
curl "$BASE/campaigns/5/conversion-statuses" \
  -H "Authorization: Bearer $TOKEN"
```

**Response `200`**

```json
{
    "data": [
        {
            "name": "Lead",
            "aliases": [
                "lead",
                "pending",
                "hold"
            ],
            "builtIn": true,
            "repeat": null,
            "per_click": "paid_repeats",
            "revenue": true,
            "sets_click_status": true
        },
        {
            "name": "Dep",
            "aliases": [
                "dep",
                "deposit"
            ],
            "builtIn": false,
            "repeat": null,
            "per_click": "paid_repeats",
            "revenue": true,
            "sets_click_status": true
        },
        {
            "name": "Dep2",
            "aliases": [
                "redep"
            ],
            "builtIn": false,
            "repeat": {
                "of": "Dep",
                "number": 2,
                "and_later": false
            },
            "per_click": "paid_repeats",
            "revenue": true,
            "sets_click_status": true
        },
        {
            "name": "Dep3Plus",
            "aliases": [],
            "builtIn": false,
            "repeat": {
                "of": "Dep",
                "number": 3,
                "and_later": true
            },
            "per_click": "paid_repeats",
            "revenue": true,
            "sets_click_status": true
        },
        {
            "name": "DepAttempt",
            "aliases": [
                "dep_attempt"
            ],
            "builtIn": false,
            "repeat": null,
            "per_click": "unlimited",
            "revenue": false,
            "sets_click_status": false
        }
    ]
}
```

<a id="post-campaigns-id-conversion-statuses"></a>

### `POST /campaigns/{id}/conversion-statuses`

Add a custom conversion status.

**Scope:** `campaigns:write`

Required scope: `campaigns:write`. `per_click` sets how many conversions of the status one click may have. Adds a plain custom status (for example DepAttempt) or a repeat status (for example Dep2 = the 2nd Dep of a click). The same validation as the admin editor applies; a name that already exists returns 409.

| Parameter | In | Type | Description |
|---|---|---|---|
| `id` | path | integer | Required. Campaign id. |

**Request**

```bash
curl -X POST "$BASE/campaigns/5/conversion-statuses" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "name": "Dep2",
    "aliases": [
        "redep"
    ],
    "repeat": {
        "of": "Dep",
        "number": 2
    }
}'
```

**Response `201`**

```json
{
    "data": {
        "name": "Dep2",
        "aliases": [
            "redep"
        ],
        "builtIn": false,
        "repeat": {
            "of": "Dep",
            "number": 2,
            "and_later": false
        },
        "per_click": "paid_repeats",
        "revenue": true,
        "sets_click_status": true
    }
}
```

<a id="patch-campaigns-id-conversion-statuses-status"></a>

### `PATCH /campaigns/{id}/conversion-statuses/{status}`

Change aliases and/or the repeat rule of a status.

**Scope:** `campaigns:write`

Required scope: `campaigns:write`. `per_click` sets how many conversions of the status one click may have. The name is immutable. `repeat: null` removes the rule. Built-in statuses accept only `aliases`.

| Parameter | In | Type | Description |
|---|---|---|---|
| `id` | path | integer | Required. Campaign id. |
| `status` | path | string | Required. Conversion status name (case-insensitive, URL-encoded). |

**Request**

```bash
curl -X PATCH "$BASE/campaigns/5/conversion-statuses/Dep2" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "aliases": [
        "redep"
    ],
    "repeat": {
        "of": "Dep",
        "number": 2,
        "and_later": false
    }
}'
```

**Response `200`**

```json
{
    "data": {
        "name": "Dep2",
        "aliases": [
            "redep"
        ],
        "builtIn": false,
        "repeat": {
            "of": "Dep",
            "number": 2,
            "and_later": false
        },
        "per_click": "paid_repeats",
        "revenue": true,
        "sets_click_status": true
    }
}
```

<a id="delete-campaigns-id-conversion-statuses-status"></a>

### `DELETE /campaigns/{id}/conversion-statuses/{status}`

Delete a custom conversion status.

**Scope:** `campaigns:write`

Required scope: `campaigns:write`. Built-in statuses and base statuses that still have repeat statuses cannot be removed (422, the repeat statuses are listed in `details.statuses`). Conversion history and click snapshots keep the name; new postbacks with it are rejected as unknown. Check `GET …/usage` first.

| Parameter | In | Type | Description |
|---|---|---|---|
| `id` | path | integer | Required. Campaign id. |
| `status` | path | string | Required. Conversion status name (case-insensitive, URL-encoded). |

**Request**

```bash
curl -X DELETE "$BASE/campaigns/5/conversion-statuses/Dep2" \
  -H "Authorization: Bearer $TOKEN"
```

**Response `204`** — no body

<a id="get-campaigns-id-conversion-statuses-status-usage"></a>

### `GET /campaigns/{id}/conversion-statuses/{status}/usage`

Where a conversion status is used.

**Scope:** `campaigns:read`

| Parameter | In | Type | Description |
|---|---|---|---|
| `id` | path | integer | Required. Campaign id. |
| `status` | path | string | Required. Conversion status name or alias. |

**Request**

```bash
curl "$BASE/campaigns/5/conversion-statuses/Purchase/usage" \
  -H "Authorization: Bearer $TOKEN"
```

**Response `200`**

```json
{
    "data": {
        "status": "Purchase",
        "usages": [
            {
                "type": "s2s_postback",
                "index": 0
            },
            {
                "type": "statistics_table",
                "name": "Geo report"
            }
        ],
        "conversionHistoryRows": 20,
        "clicksWithCurrentStatus": 18
    }
}
```

<a id="get-campaigns-id-report-fields"></a>

### `GET /campaigns/{id}/report-fields`

Statistics columns available for this campaign.

**Scope:** `stats:read`

| Parameter | In | Type | Description |
|---|---|---|---|
| `id` | path | integer | Required. Campaign id. |

**Request**

```bash
curl "$BASE/campaigns/5/report-fields" \
  -H "Authorization: Bearer $TOKEN"
```

**Response `200`**

```json
{
    "data": {
        "columns": [
            {
                "field": "clicks"
            },
            {
                "field": "uniques"
            },
            {
                "field": "conversion"
            },
            {
                "field": "revenue"
            },
            {
                "field": "event.scroll_50.count",
                "title": "Scroll 50% — Count",
                "event_metric": true
            }
        ],
        "groupBy": [
            "date",
            "country",
            "isp",
            "lang",
            "os",
            "osver",
            "device",
            "brand",
            "model",
            "client",
            "clientver",
            "flow",
            "step",
            "landing"
        ],
        "filterFields": [
            "country",
            "lang",
            "os",
            "device",
            "flow",
            "step",
            "landing",
            "path",
            "status",
            "reason"
        ],
        "conversionStatuses": [
            "Lead",
            "Purchase",
            "Reject",
            "Trash"
        ],
        "timezone": "Europe/Moscow"
    }
}
```

## Statistics

<a id="get-statistics-campaigns"></a>

### `GET /statistics/campaigns`

Dashboard: totals per campaign for a period.

**Scope:** `stats:read`

| Parameter | In | Type | Description |
|---|---|---|---|
| `from` | query | string | Period start: YYYY-MM-DD, ISO 8601 date-time or Unix timestamp. Default: today. |
| `to` | query | string | Period end (inclusive), same formats. Default: today. |
| `timezone` | query | string | IANA timezone for calendar dates. Default: the campaign's (or common) statistics timezone. |
| `columns` | query | string | Comma-separated metrics. Default: the dashboard layout. |
| `filters` | query | string | URL-encoded JSON Filters object. |

**Request**

```bash
curl -G "$BASE/statistics/campaigns" \
  -H "Authorization: Bearer $TOKEN" \
  --data-urlencode 'from=2026-11-01' \
  --data-urlencode 'to=2026-11-30' \
  --data-urlencode 'columns=clicks,conversion,revenue,roi' \
  --data-urlencode 'filters={"rules":[{"field":"country","operator":"in","value":["US","DE"]}]}'
```

**Response `200`**

```json
{
    "data": [
        {
            "id": 5,
            "name": "Summer sale",
            "clicks": 400,
            "conversion": 40,
            "revenue": 500.0,
            "roi": 2400.0
        },
        {
            "id": 6,
            "name": "Winter test",
            "clicks": null,
            "conversion": null,
            "revenue": null,
            "roi": null
        }
    ],
    "meta": {
        "from": 1793480400,
        "to": 1796072399,
        "timezone": "Europe/Moscow",
        "columns": [
            "clicks",
            "conversion",
            "revenue",
            "roi"
        ]
    }
}
```

<a id="post-campaigns-id-statistics-query"></a>

### `POST /campaigns/{id}/statistics/query`

Run an ad-hoc report.

**Scope:** `stats:read`

Any combination of metrics, grouping levels and filters. Read-only despite being a POST.

| Parameter | In | Type | Description |
|---|---|---|---|
| `id` | path | integer | Required. Campaign id. |

**Request**

```bash
curl -X POST "$BASE/campaigns/5/statistics/query" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "from": "2026-11-01",
    "to": "2026-11-30",
    "timezone": "Europe/Moscow",
    "columns": [
        "clicks",
        "conversion",
        "revenue"
    ],
    "groupBy": [
        "country",
        "date"
    ],
    "filters": {
        "condition": "AND",
        "rules": [
            {
                "field": "country",
                "operator": "in",
                "value": [
                    "US",
                    "DE"
                ]
            },
            {
                "field": "param.utm_source",
                "operator": "=",
                "value": "fb"
            }
        ]
    },
    "orderBy": [
        {
            "field": "clicks",
            "dir": "desc"
        }
    ]
}'
```

**Response `200`**

```json
{
    "data": {
        "rows": [
            {
                "group": "DE",
                "clicks": 67,
                "conversion": 13,
                "revenue": 325.0,
                "children": [
                    {
                        "group": "2026-11-28",
                        "clicks": 30,
                        "conversion": 6,
                        "revenue": 150.0
                    },
                    {
                        "group": "2026-11-29",
                        "clicks": 37,
                        "conversion": 7,
                        "revenue": 175.0
                    }
                ]
            },
            {
                "group": "US",
                "clicks": 66,
                "conversion": 14,
                "revenue": 0.0
            }
        ],
        "totals": {
            "clicks": 133,
            "conversion": 27,
            "revenue": 325.0
        }
    },
    "meta": {
        "from": 1793480400,
        "to": 1796072399,
        "timezone": "Europe/Moscow",
        "groupBy": [
            "country",
            "date"
        ]
    }
}
```

<a id="get-campaigns-id-statistics-tables"></a>

### `GET /campaigns/{id}/statistics/tables`

List saved report tables.

**Scope:** `campaigns:read`

| Parameter | In | Type | Description |
|---|---|---|---|
| `id` | path | integer | Required. Campaign id. |

**Request**

```bash
curl "$BASE/campaigns/5/statistics/tables" \
  -H "Authorization: Bearer $TOKEN"
```

**Response `200`**

```json
{
    "data": [
        {
            "name": "Geo report",
            "columns": [
                {
                    "field": "clicks"
                },
                {
                    "field": "conversion"
                },
                {
                    "field": "revenue"
                },
                {
                    "field": "custom.rpc",
                    "title": "Revenue per click",
                    "formula": "revenue/clicks",
                    "format": "number",
                    "decimals": 3,
                    "custom": true
                }
            ],
            "groupBy": [
                "country"
            ],
            "filters": {
                "condition": "AND",
                "rules": [
                    {
                        "field": "os",
                        "operator": "!=",
                        "value": "Windows"
                    }
                ]
            },
            "orderBy": [
                {
                    "field": "clicks",
                    "dir": "desc"
                }
            ],
            "mvt": null
        }
    ]
}
```

<a id="post-campaigns-id-statistics-tables"></a>

### `POST /campaigns/{id}/statistics/tables`

Save a new report table.

**Scope:** `campaigns:write`

| Parameter | In | Type | Description |
|---|---|---|---|
| `id` | path | integer | Required. Campaign id. |

**Request**

```bash
curl -X POST "$BASE/campaigns/5/statistics/tables" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "name": "Geo report",
    "columns": [
        "clicks",
        "conversion",
        "revenue",
        {
            "field": "custom.rpc",
            "custom": true,
            "title": "Revenue per click",
            "formula": "revenue/clicks",
            "decimals": 3
        }
    ],
    "groupBy": [
        "country"
    ],
    "filters": {
        "condition": "AND",
        "rules": [
            {
                "field": "os",
                "operator": "!=",
                "value": "Windows"
            }
        ]
    },
    "orderBy": [
        {
            "field": "clicks",
            "dir": "desc"
        }
    ]
}'
```

**Response `201`**

```json
{
    "data": {
        "name": "Geo report",
        "columns": [
            {
                "field": "clicks"
            },
            {
                "field": "conversion"
            },
            {
                "field": "revenue"
            },
            {
                "field": "custom.rpc",
                "title": "Revenue per click",
                "formula": "revenue/clicks",
                "format": "number",
                "decimals": 3,
                "custom": true
            }
        ],
        "groupBy": [
            "country"
        ],
        "filters": {
            "condition": "AND",
            "rules": [
                {
                    "field": "os",
                    "operator": "!=",
                    "value": "Windows"
                }
            ]
        },
        "orderBy": [
            {
                "field": "clicks",
                "dir": "desc"
            }
        ],
        "mvt": null
    }
}
```

<a id="put-campaigns-id-statistics-tables-name"></a>

### `PUT /campaigns/{id}/statistics/tables/{name}`

Replace (and optionally rename) a saved table.

**Scope:** `campaigns:write`

| Parameter | In | Type | Description |
|---|---|---|---|
| `id` | path | integer | Required. Campaign id. |
| `name` | path | string | Required. Saved statistics table name (URL-encoded). |

**Request**

```bash
curl -X PUT "$BASE/campaigns/5/statistics/tables/Geo%20report" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "name": "Geo report v2",
    "columns": [
        "clicks",
        "conversion",
        "revenue",
        {
            "field": "custom.rpc",
            "custom": true,
            "title": "Revenue per click",
            "formula": "revenue/clicks",
            "decimals": 3
        }
    ],
    "groupBy": [
        "country",
        "os"
    ],
    "filters": {
        "condition": "AND",
        "rules": [
            {
                "field": "os",
                "operator": "!=",
                "value": "Windows"
            }
        ]
    },
    "orderBy": [
        {
            "field": "clicks",
            "dir": "desc"
        }
    ]
}'
```

**Response `200`**

```json
{
    "data": {
        "name": "Geo report v2",
        "columns": [
            {
                "field": "clicks"
            },
            {
                "field": "conversion"
            },
            {
                "field": "revenue"
            },
            {
                "field": "custom.rpc",
                "title": "Revenue per click",
                "formula": "revenue/clicks",
                "format": "number",
                "decimals": 3,
                "custom": true
            }
        ],
        "groupBy": [
            "country",
            "os"
        ],
        "filters": {
            "condition": "AND",
            "rules": [
                {
                    "field": "os",
                    "operator": "!=",
                    "value": "Windows"
                }
            ]
        },
        "orderBy": [
            {
                "field": "clicks",
                "dir": "desc"
            }
        ],
        "mvt": null
    }
}
```

<a id="delete-campaigns-id-statistics-tables-name"></a>

### `DELETE /campaigns/{id}/statistics/tables/{name}`

Delete a saved table.

**Scope:** `campaigns:write`

| Parameter | In | Type | Description |
|---|---|---|---|
| `id` | path | integer | Required. Campaign id. |
| `name` | path | string | Required. Saved statistics table name (URL-encoded). |

**Request**

```bash
curl -X DELETE "$BASE/campaigns/5/statistics/tables/Geo%20report" \
  -H "Authorization: Bearer $TOKEN"
```

**Response `204`** — no body

<a id="get-campaigns-id-statistics-tables-name-data"></a>

### `GET /campaigns/{id}/statistics/tables/{name}/data`

Run a saved table for a period.

**Scope:** `stats:read`

| Parameter | In | Type | Description |
|---|---|---|---|
| `id` | path | integer | Required. Campaign id. |
| `name` | path | string | Required. Saved statistics table name (URL-encoded). |
| `from` | query | string | Period start: YYYY-MM-DD, ISO 8601 date-time or Unix timestamp. Default: today. |
| `to` | query | string | Period end (inclusive), same formats. Default: today. |
| `timezone` | query | string | IANA timezone for calendar dates. Default: the campaign's (or common) statistics timezone. |

**Request**

```bash
curl -G "$BASE/campaigns/5/statistics/tables/Geo%20report/data" \
  -H "Authorization: Bearer $TOKEN" \
  --data-urlencode 'from=2026-11-01' \
  --data-urlencode 'to=2026-11-30'
```

**Response `200`**

```json
{
    "data": {
        "rows": [
            {
                "group": "DE",
                "clicks": 67,
                "conversion": 13,
                "revenue": 325.0,
                "custom.rpc": 4.851
            },
            {
                "group": "US",
                "clicks": 66,
                "conversion": 14,
                "revenue": 0.0,
                "custom.rpc": 0.0
            }
        ],
        "totals": {
            "clicks": 133,
            "conversion": 27,
            "revenue": 325.0,
            "custom.rpc": 2.444
        }
    },
    "meta": {
        "from": 1793480400,
        "to": 1796072399,
        "timezone": "Europe/Moscow",
        "groupBy": [
            "country"
        ]
    }
}
```

<a id="post-campaigns-id-statistics-tables-name-share"></a>

### `POST /campaigns/{id}/statistics/tables/{name}/share`

Copy a saved table to other campaigns.

**Scope:** `campaigns:write`

| Parameter | In | Type | Description |
|---|---|---|---|
| `id` | path | integer | Required. Campaign id. |
| `name` | path | string | Required. Saved statistics table name (URL-encoded). |

**Request**

```bash
curl -X POST "$BASE/campaigns/5/statistics/tables/Geo%20report/share" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "targetCampaignIds": [
        6,
        7
    ]
}'
```

**Response `200`**

```json
{
    "data": {
        "copiedTo": 2
    }
}
```

## Click logs

<a id="get-campaigns-id-clicks"></a>

### `GET /campaigns/{id}/clicks`

Click log of a campaign.

**Scope:** `stats:read`

| Parameter | In | Type | Description |
|---|---|---|---|
| `id` | path | integer | Required. Campaign id. |
| `view` | query | allowed \| blocked \| leads | Which log to read. Default: `allowed` |
| `from` | query | string | Period start: YYYY-MM-DD, ISO 8601 date-time or Unix timestamp. Default: today. |
| `to` | query | string | Period end (inclusive), same formats. Default: today. |
| `timezone` | query | string | IANA timezone for calendar dates. Default: the campaign's (or common) statistics timezone. |
| `page` | query | integer | Page number, starting at 1. Default: `1` |
| `size` | query | integer | Rows per page. Default: `100` |
| `sort` | query | string | A click column or param.<name>. Default: `time` |
| `dir` | query | asc \| desc | Sort direction. Default: `desc` |
| `filters` | query | string | URL-encoded JSON Filters object. |
| `search` | query | string | Substring of userid or clickid (allowed and leads views). |

**Request**

```bash
curl -G "$BASE/campaigns/5/clicks" \
  -H "Authorization: Bearer $TOKEN" \
  --data-urlencode 'view=leads' \
  --data-urlencode 'from=2026-11-01' \
  --data-urlencode 'to=2026-11-30' \
  --data-urlencode 'size=2' \
  --data-urlencode 'sort=time' \
  --data-urlencode 'dir=desc' \
  --data-urlencode 'filters={"rules":[{"field":"status","operator":"=","value":"Purchase"}]}'
```

**Response `200`**

```json
{
    "data": [
        {
            "id": 391,
            "campaign_id": 5,
            "time": 1796109282,
            "ip": "198.51.100.140",
            "country": "DE",
            "lang": "en",
            "os": "Android",
            "osver": 14,
            "device": "mobile",
            "brand": "Samsung",
            "model": "Galaxy S23",
            "isp": "Example ISP",
            "client": "Chrome",
            "clientver": 126,
            "ua": "Mozilla/5.0 (Linux; Android 14) …",
            "userid": "user90",
            "unique_hash": null,
            "unique_flags": 3,
            "clickid": "Slqprt95t4JJ5moSus18Yg",
            "flow": "Main",
            "path": [
                "promo1"
            ],
            "step": 0,
            "params": {
                "utm_source": "fb",
                "sub1": "c5"
            },
            "leaddata": null,
            "status": "Purchase",
            "cost": 0.05,
            "payout": 25
        }
    ],
    "meta": {
        "from": 1793480400,
        "to": 1796072399,
        "timezone": "Europe/Moscow",
        "view": "leads",
        "page": 1,
        "size": 2,
        "lastPage": 10
    }
}
```

<a id="get-trafficback-clicks"></a>

### `GET /trafficback/clicks`

Trafficback log (requests that matched no campaign).

**Scope:** `stats:read`

| Parameter | In | Type | Description |
|---|---|---|---|
| `from` | query | string | Period start: YYYY-MM-DD, ISO 8601 date-time or Unix timestamp. Default: today. |
| `to` | query | string | Period end (inclusive), same formats. Default: today. |
| `timezone` | query | string | IANA timezone for calendar dates. Default: the campaign's (or common) statistics timezone. |
| `page` | query | integer | Page number, starting at 1. Default: `1` |
| `size` | query | integer | Rows per page. Default: `100` |
| `sort` | query | string | A click column or param.<name>. Default: `time` |
| `dir` | query | asc \| desc | Sort direction. Default: `desc` |
| `filters` | query | string | URL-encoded JSON Filters object. |

**Request**

```bash
curl -G "$BASE/trafficback/clicks" \
  -H "Authorization: Bearer $TOKEN" \
  --data-urlencode 'from=2026-11-30' \
  --data-urlencode 'to=2026-11-30' \
  --data-urlencode 'size=1'
```

**Response `200`**

```json
{
    "data": [
        {
            "id": 11225,
            "time": 1796231755,
            "ip": "203.0.113.9",
            "country": "US",
            "lang": "en",
            "os": "Linux",
            "osver": 6.1,
            "device": "desktop",
            "brand": "",
            "model": "",
            "isp": "Example Hosting",
            "client": "curl",
            "clientver": 8.5,
            "ua": "curl/8.5.0",
            "params": []
        }
    ],
    "meta": {
        "from": 1793480400,
        "to": 1796072399,
        "timezone": "Europe/Moscow",
        "view": "trafficback",
        "page": 1,
        "size": 1,
        "lastPage": 88
    }
}
```

<a id="get-clicks-clickid"></a>

### `GET /clicks/{clickId}`

Get one click by its click id.

**Scope:** `stats:read`

| Parameter | In | Type | Description |
|---|---|---|---|
| `clickId` | path | string | Required. Click id, as passed to offers in {clickid}. |

**Request**

```bash
curl "$BASE/clicks/Slqprt95t4JJ5moSus18Yg" \
  -H "Authorization: Bearer $TOKEN"
```

**Response `200`**

```json
{
    "data": {
        "id": 391,
        "campaign_id": 5,
        "time": 1796109282,
        "ip": "198.51.100.140",
        "country": "DE",
        "lang": "en",
        "os": "Android",
        "osver": 14,
        "device": "mobile",
        "brand": "Samsung",
        "model": "Galaxy S23",
        "isp": "Example ISP",
        "client": "Chrome",
        "clientver": 126,
        "ua": "Mozilla/5.0 (Linux; Android 14) …",
        "userid": "user90",
        "unique_hash": null,
        "unique_flags": 3,
        "clickid": "Slqprt95t4JJ5moSus18Yg",
        "flow": "Main",
        "path": [
            "promo1"
        ],
        "step": 0,
        "params": {
            "utm_source": "fb",
            "sub1": "c5"
        },
        "leaddata": null,
        "status": "Purchase",
        "cost": 0.05,
        "payout": 25
    }
}
```

<a id="get-campaigns-id-click-layouts"></a>

### `GET /campaigns/{id}/click-layouts`

Column layouts and default filters the admin panel uses for click tables.

**Scope:** `campaigns:read`

| Parameter | In | Type | Description |
|---|---|---|---|
| `id` | path | integer | Required. Campaign id. |

**Request**

```bash
curl "$BASE/campaigns/5/click-layouts" \
  -H "Authorization: Bearer $TOKEN"
```

**Response `200`**

```json
{
    "data": {
        "allowed": {
            "columns": [
                {
                    "field": "time",
                    "width": -1
                },
                {
                    "field": "country",
                    "width": -1
                },
                {
                    "field": "flow",
                    "width": -1
                }
            ],
            "filters": null
        },
        "blocked": {
            "columns": [
                {
                    "field": "time",
                    "width": -1
                },
                {
                    "field": "reason",
                    "width": -1
                }
            ],
            "filters": {
                "condition": "AND",
                "rules": [
                    {
                        "field": "reason",
                        "operator": "=",
                        "value": "bot"
                    }
                ]
            }
        },
        "leads": {
            "columns": [
                {
                    "field": "time",
                    "width": -1
                },
                {
                    "field": "status",
                    "width": -1
                },
                {
                    "field": "payout",
                    "width": -1
                }
            ],
            "filters": null
        }
    }
}
```

<a id="put-campaigns-id-click-layouts-view"></a>

### `PUT /campaigns/{id}/click-layouts/{view}`

Set the admin panel layout of one click table.

**Scope:** `campaigns:write`

| Parameter | In | Type | Description |
|---|---|---|---|
| `id` | path | integer | Required. Campaign id. |
| `view` | path | allowed \| blocked \| leads | Required. Click table the layout belongs to. |

**Request**

```bash
curl -X PUT "$BASE/campaigns/5/click-layouts/blocked" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "columns": [
        "time",
        "ip",
        "country",
        "reason",
        "param.utm_source"
    ],
    "filters": {
        "rules": [
            {
                "field": "reason",
                "operator": "=",
                "value": "bot"
            }
        ]
    }
}'
```

**Response `200`**

```json
{
    "data": {
        "allowed": {
            "columns": [
                {
                    "field": "time",
                    "width": -1
                },
                {
                    "field": "country",
                    "width": -1
                },
                {
                    "field": "flow",
                    "width": -1
                }
            ],
            "filters": null
        },
        "blocked": {
            "columns": [
                {
                    "field": "time",
                    "width": -1
                },
                {
                    "field": "ip",
                    "width": -1
                },
                {
                    "field": "country",
                    "width": -1
                },
                {
                    "field": "reason",
                    "width": -1
                },
                {
                    "field": "param.utm_source",
                    "width": -1
                }
            ],
            "filters": {
                "condition": "AND",
                "rules": [
                    {
                        "field": "reason",
                        "operator": "=",
                        "value": "bot"
                    }
                ]
            }
        },
        "leads": {
            "columns": [
                {
                    "field": "time",
                    "width": -1
                },
                {
                    "field": "status",
                    "width": -1
                },
                {
                    "field": "payout",
                    "width": -1
                }
            ],
            "filters": null
        }
    }
}
```

## Settings

<a id="get-settings-common"></a>

### `GET /settings/common`

Common settings: trafficback URL, timezone, shared layouts.

**Scope:** `settings:read`

**Request**

```bash
curl "$BASE/settings/common" \
  -H "Authorization: Bearer $TOKEN"
```

**Response `200`**

```json
{
    "data": {
        "trafficBackUrl": "https://example.org/",
        "timezone": "Europe/Moscow",
        "layouts": {
            "dashboard": {
                "columns": [
                    {
                        "field": "clicks",
                        "width": 81
                    },
                    {
                        "field": "revenue",
                        "width": -1
                    },
                    {
                        "field": "roi",
                        "width": -1
                    }
                ],
                "filters": null
            },
            "trafficback": {
                "columns": [
                    {
                        "field": "time",
                        "width": -1
                    },
                    {
                        "field": "ip",
                        "width": -1
                    },
                    {
                        "field": "country",
                        "width": -1
                    }
                ],
                "filters": null
            }
        }
    }
}
```

<a id="patch-settings-common"></a>

### `PATCH /settings/common`

Change common settings.

**Scope:** `settings:write`

**Request**

```bash
curl -X PATCH "$BASE/settings/common" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "trafficBackUrl": "https://example.org/",
    "timezone": "Europe/Moscow",
    "layouts": {
        "dashboard": {
            "columns": [
                "clicks",
                "revenue",
                "roi"
            ]
        }
    }
}'
```

**Response `200`**

```json
{
    "data": {
        "trafficBackUrl": "https://example.org/",
        "timezone": "Europe/Moscow",
        "layouts": {
            "dashboard": {
                "columns": [
                    {
                        "field": "clicks",
                        "width": 81
                    },
                    {
                        "field": "revenue",
                        "width": -1
                    },
                    {
                        "field": "roi",
                        "width": -1
                    }
                ],
                "filters": null
            },
            "trafficback": {
                "columns": [
                    {
                        "field": "time",
                        "width": -1
                    },
                    {
                        "field": "ip",
                        "width": -1
                    },
                    {
                        "field": "country",
                        "width": -1
                    }
                ],
                "filters": null
            }
        }
    }
}
```

<a id="get-settings-system"></a>

### `GET /settings/system`

System settings with their revision.

**Scope:** `system:read`

`adminPassword` is write-only and always returned empty.

**Request**

```bash
curl "$BASE/settings/system" \
  -H "Authorization: Bearer $TOKEN"
```

**Response `200`**

```json
{
    "data": {
        "settings": {
            "adminPassword": "",
            "adminDomain": "",
            "adminIp": "",
            "adminPath": "admin",
            "dbConnection": "clicks.db",
            "backupDir": "backups",
            "useUTP": false,
            "debug": false,
            "timezone": "Europe/Moscow",
            "conversionAttribution": "click_time",
            "logRetentionDays": 14,
            "cachingDir": "caching",
            "plugins": {
                "currency": {
                    "items": []
                },
                "vpn": {
                    "mode": "any",
                    "items": []
                }
            }
        },
        "revision": 7,
        "plugins": {
            "currency": [],
            "vpn": []
        }
    }
}
```

<a id="put-settings-system"></a>

### `PUT /settings/system`

Change system settings.

**Scope:** `system:write`

**Request**

```bash
curl -X PUT "$BASE/settings/system" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "revision": 7,
    "settings": {
        "debug": false,
        "logRetentionDays": 14
    }
}'
```

**Response `200`**

```json
{
    "data": {
        "settings": {
            "adminPassword": "",
            "adminDomain": "",
            "adminIp": "",
            "adminPath": "admin",
            "dbConnection": "clicks.db",
            "backupDir": "backups",
            "useUTP": false,
            "debug": false,
            "timezone": "Europe/Moscow",
            "conversionAttribution": "click_time",
            "logRetentionDays": 14,
            "cachingDir": "caching",
            "plugins": {
                "currency": {
                    "items": []
                },
                "vpn": {
                    "mode": "any",
                    "items": []
                }
            }
        },
        "revision": 8
    }
}
```

## Landing and Safe Page files

<a id="get-files-type"></a>

### `GET /files/{type}`

List folders.

**Scope:** `files:read`

| Parameter | In | Type | Description |
|---|---|---|---|
| `type` | path | landings \| whites | Required. File area: offer landings or safe pages. |

**Request**

```bash
curl "$BASE/files/landings" \
  -H "Authorization: Bearer $TOKEN"
```

**Response `200`**

```json
{
    "data": [
        "promo1",
        "promo2"
    ]
}
```

<a id="post-files-type"></a>

### `POST /files/{type}`

Upload a ZIP archive as a new folder.

**Scope:** `files:write`

The archive must contain index.php or index.html at its root or inside a single top-level directory. Archives with unsafe paths or symbolic links are rejected; hidden files are skipped.

| Parameter | In | Type | Description |
|---|---|---|---|
| `type` | path | landings \| whites | Required. File area: offer landings or safe pages. |

**Request**

```bash
curl -X POST "$BASE/files/landings" \
  -H "Authorization: Bearer $TOKEN" \
  -F 'folder=promo1' \
  -F 'archive=@promo1.zip'
```

**Response `201`**

```json
{
    "data": {
        "folder": "promo1",
        "files": 12,
        "bytes": 184320
    }
}
```

<a id="get-files-type-folder"></a>

### `GET /files/{type}/{folder}`

File tree of a folder.

**Scope:** `files:read`

| Parameter | In | Type | Description |
|---|---|---|---|
| `type` | path | landings \| whites | Required. File area: offer landings or safe pages. |
| `folder` | path | string | Required. Folder name. |

**Request**

```bash
curl "$BASE/files/landings/promo1" \
  -H "Authorization: Bearer $TOKEN"
```

**Response `200`**

```json
{
    "data": [
        {
            "name": "css",
            "path": "css",
            "type": "directory",
            "children": [
                {
                    "name": "site.css",
                    "path": "css/site.css",
                    "type": "file",
                    "size": 2048,
                    "modifiedAt": 1796233207
                }
            ]
        },
        {
            "name": "index.html",
            "path": "index.html",
            "type": "file",
            "size": 5120,
            "modifiedAt": 1796233207
        }
    ],
    "meta": {
        "truncated": false
    }
}
```

<a id="delete-files-type-folder"></a>

### `DELETE /files/{type}/{folder}`

Delete a folder.

**Scope:** `files:write`

| Parameter | In | Type | Description |
|---|---|---|---|
| `type` | path | landings \| whites | Required. File area: offer landings or safe pages. |
| `folder` | path | string | Required. Folder name. |

**Request**

```bash
curl -X DELETE "$BASE/files/landings/promo1" \
  -H "Authorization: Bearer $TOKEN"
```

**Response `204`** — no body

<a id="get-files-type-folder-file"></a>

### `GET /files/{type}/{folder}/file`

Read a file.

**Scope:** `files:read`

| Parameter | In | Type | Description |
|---|---|---|---|
| `type` | path | landings \| whites | Required. File area: offer landings or safe pages. |
| `folder` | path | string | Required. Folder name. |
| `path` | query | string | Required. File path relative to the folder, forward slashes, no '..' and no dot-files. |

**Request**

```bash
curl -G "$BASE/files/landings/promo1/file" \
  -H "Authorization: Bearer $TOKEN" \
  --data-urlencode 'path=index.html'
```

**Response `200`**

```json
{
    "data": {
        "path": "index.html",
        "size": 27,
        "modifiedAt": 1796233207,
        "encoding": "utf-8",
        "content": "<h1>Hello, {clickid}</h1>\n"
    }
}
```

<a id="put-files-type-folder-file"></a>

### `PUT /files/{type}/{folder}/file`

Create or replace a file.

**Scope:** `files:write`

Required scope: `files:write`. Answers `201` when the file is created and `200` when an existing file is replaced.

| Parameter | In | Type | Description |
|---|---|---|---|
| `type` | path | landings \| whites | Required. File area: offer landings or safe pages. |
| `folder` | path | string | Required. Folder name. |
| `path` | query | string | Required. File path relative to the folder, forward slashes, no '..' and no dot-files. |

**Request**

```bash
curl -X PUT "$BASE/files/landings/promo1/file?path=js%2Fapp.js" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "content": "console.log('\''hello'\'');",
    "encoding": "utf-8"
}'
```

**Response `201`**

```json
{
    "data": {
        "path": "js/app.js",
        "size": 21
    }
}
```

<a id="delete-files-type-folder-file"></a>

### `DELETE /files/{type}/{folder}/file`

Delete a file or directory.

**Scope:** `files:write`

| Parameter | In | Type | Description |
|---|---|---|---|
| `type` | path | landings \| whites | Required. File area: offer landings or safe pages. |
| `folder` | path | string | Required. Folder name. |
| `path` | query | string | Required. File path relative to the folder, forward slashes, no '..' and no dot-files. |

**Request**

```bash
curl -X DELETE "$BASE/files/landings/promo1/file?path=js%2Fapp.js" \
  -H "Authorization: Bearer $TOKEN"
```

**Response `204`** — no body

<a id="post-files-type-folder-move"></a>

### `POST /files/{type}/{folder}/move`

Rename or move a file or directory inside the folder.

**Scope:** `files:write`

| Parameter | In | Type | Description |
|---|---|---|---|
| `type` | path | landings \| whites | Required. File area: offer landings or safe pages. |
| `folder` | path | string | Required. Folder name. |

**Request**

```bash
curl -X POST "$BASE/files/landings/promo1/move" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "from": "js/app.js",
    "to": "js/main.js"
}'
```

**Response `200`**

```json
{
    "data": {
        "from": "js/app.js",
        "to": "js/main.js"
    }
}
```

<a id="post-files-type-folder-directories"></a>

### `POST /files/{type}/{folder}/directories`

Create a directory.

**Scope:** `files:write`

| Parameter | In | Type | Description |
|---|---|---|---|
| `type` | path | landings \| whites | Required. File area: offer landings or safe pages. |
| `folder` | path | string | Required. Folder name. |

**Request**

```bash
curl -X POST "$BASE/files/landings/promo1/directories" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "path": "img/icons"
}'
```

**Response `201`**

```json
{
    "data": {
        "path": "img/icons"
    }
}
```

## System

<a id="get-system-status"></a>

### `GET /system/status`

Versions, disk, database, cache and log sizes.

**Scope:** `system:read`

| Parameter | In | Type | Description |
|---|---|---|---|
| `refresh` | query | boolean | Recalculate instead of using the 60-second cache. |

**Request**

```bash
curl "$BASE/system/status" \
  -H "Authorization: Bearer $TOKEN"
```

**Response `200`**

```json
{
    "data": {
        "version": {
            "tracker": "02.12.26",
            "managementApi": "1.0.0",
            "geoBases": "02.12.26",
            "php": "8.4.25",
            "sqlite": "3.40.1"
        },
        "resources": {
            "disk": {
                "freeBytes": 453775908864,
                "totalBytes": 1853945503744,
                "freePercent": 24.5,
                "level": "normal"
            },
            "database": {
                "bytes": 3919872,
                "available": true
            },
            "cache": {
                "bytes": 2141529,
                "available": true
            },
            "logs": {
                "bytes": 10659,
                "available": true
            },
            "generatedAt": 1796233238
        }
    }
}
```

<a id="get-system-logs"></a>

### `GET /system/logs`

Server or postback log, newest first.

**Scope:** `system:read`

| Parameter | In | Type | Description |
|---|---|---|---|
| `from` | query | string | YYYY-MM-DD. Default: today. Range: up to 31 days. |
| `to` | query | string | Last day, YYYY-MM-DD. Default: same as from. |
| `view` | query | server \| postbacks | Which log to read. Default: `server` |
| `levels` | query | string | Comma-separated: trace, info, warning, error. |
| `sources` | query | string | Comma-separated log sources to include. |
| `search` | query | string | Text to look for. |
| `cursor` | query | string | meta.nextCursor of the previous page. |
| `limit` | query | integer | Maximum number of entries to return. Default: `100` |

**Request**

```bash
curl -G "$BASE/system/logs" \
  -H "Authorization: Bearer $TOKEN" \
  --data-urlencode 'from=2026-12-01' \
  --data-urlencode 'to=2026-12-02' \
  --data-urlencode 'levels=warning,error' \
  --data-urlencode 'limit=2'
```

**Response `200`**

```json
{
    "data": [
        {
            "timestamp": "2026-12-02T20:53:36+03:00",
            "level": "warning",
            "source": "postback.incoming",
            "message": "Incoming postback rejected",
            "context": {
                "code": "missing_clickid"
            }
        }
    ],
    "meta": {
        "from": "2026-12-01",
        "to": "2026-12-02",
        "view": "server",
        "nextCursor": null,
        "countsByLevel": {
            "trace": 0,
            "info": 14,
            "warning": 1,
            "error": 0
        },
        "availableSources": [
            "auth",
            "database",
            "postback.incoming"
        ],
        "malformedLines": 0
    }
}
```

<a id="get-system-audit"></a>

### `GET /system/audit`

API audit trail: write calls and rejected authentications.

**Scope:** `system:read`

| Parameter | In | Type | Description |
|---|---|---|---|
| `limit` | query | integer | Maximum number of entries to return. Default: `100` |
| `before` | query | integer | Return entries with an id below this one (meta.nextBefore of the previous page). |
| `tokenId` | query | string | Only entries made with this token. |

**Request**

```bash
curl -G "$BASE/system/audit" \
  -H "Authorization: Bearer $TOKEN" \
  --data-urlencode 'limit=2'
```

**Response `200`**

```json
{
    "data": [
        {
            "id": 71,
            "time": 1796233238,
            "request_id": "99704e546f3b3e1f",
            "token_id": "1d895e95f68b",
            "ip": "203.0.113.7",
            "method": "PATCH",
            "path": "/campaigns/5",
            "status": 200,
            "detail": null
        },
        {
            "id": 70,
            "time": 1796233221,
            "request_id": "c5c33200c180641a",
            "token_id": null,
            "ip": "198.51.100.1",
            "method": "GET",
            "path": "/ping",
            "status": 401,
            "detail": "token rejected: invalid"
        }
    ],
    "meta": {
        "nextBefore": 70
    }
}
```

<a id="get-system-domain-check"></a>

### `GET /system/domain-check`

Check whether a domain points at this server.

**Scope:** `system:read`

| Parameter | In | Type | Description |
|---|---|---|---|
| `domain` | query | string | Required. Host name to check. |

**Request**

```bash
curl -G "$BASE/system/domain-check" \
  -H "Authorization: Bearer $TOKEN" \
  --data-urlencode 'domain=shop.example.com'
```

**Response `200`**

```json
{
    "data": {
        "domain": "shop.example.com",
        "wildcard": false,
        "resolves": true,
        "cloudflare": true,
        "ip": "104.21.0.10",
        "serverIp": "203.0.113.20"
    }
}
```

<a id="get-system-backups"></a>

### `GET /system/backups`

List backups and the latest backup operation.

**Scope:** `system:read`

**Request**

```bash
curl "$BASE/system/backups" \
  -H "Authorization: Bearer $TOKEN"
```

**Response `200`**

```json
{
    "data": [
        {
            "id": "greentds_2026-12-02_21-15-32_9c04d7.bak",
            "createdAt": "2026-12-02T21:15:32+03:00",
            "timestamp": 1796235332,
            "type": "manual",
            "mode": "quick",
            "includesDatabase": false,
            "version": "02.12.26",
            "size": 14392350,
            "valid": true,
            "error": ""
        }
    ],
    "meta": {
        "limits": {
            "full": 5,
            "quick": 5
        },
        "databaseBytes": 3919872,
        "operation": null
    }
}
```

<a id="post-system-backups"></a>

### `POST /system/backups`

Create a backup.

**Scope:** `system:write`

`quick` skips the click database. The call returns when the backup is finished; pass your own `operationId` to poll progress from another connection.

**Request**

```bash
curl -X POST "$BASE/system/backups" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "mode": "quick"
}'
```

**Response `201`**

```json
{
    "data": {
        "id": "greentds_2026-12-02_21-15-32_9c04d7.bak",
        "createdAt": "2026-12-02T21:15:32+03:00",
        "timestamp": 1796235332,
        "type": "manual",
        "mode": "quick",
        "includesDatabase": false,
        "version": "02.12.26",
        "size": 14392350,
        "valid": true,
        "error": ""
    }
}
```

<a id="get-system-backups-operations-operationid"></a>

### `GET /system/backups/operations/{operationId}`

Progress of a backup or restore operation.

**Scope:** `system:read`

| Parameter | In | Type | Description |
|---|---|---|---|
| `operationId` | path | string | Required. Operation id you passed when starting the backup or restore. |

**Request**

```bash
curl "$BASE/system/backups/operations/backup-2026-12-02-0001" \
  -H "Authorization: Bearer $TOKEN"
```

**Response `200`**

```json
{
    "data": {
        "id": "backup-2026-12-02-0001",
        "action": "create",
        "mode": "full",
        "status": "running",
        "stage": "database",
        "message": "Copying the database",
        "backupId": null,
        "error": "",
        "startedAt": 1796236645,
        "updatedAt": 1796236653
    }
}
```

<a id="delete-system-backups-backupid"></a>

### `DELETE /system/backups/{backupId}`

Delete a backup.

**Scope:** `system:write`

| Parameter | In | Type | Description |
|---|---|---|---|
| `backupId` | path | string | Required. Backup id from the backups list. |

**Request**

```bash
curl -X DELETE "$BASE/system/backups/greentds_2026-12-02_21-15-32_9c04d7.bak" \
  -H "Authorization: Bearer $TOKEN"
```

**Response `204`** — no body

<a id="post-system-backups-backupid-restore"></a>

### `POST /system/backups/{backupId}/restore`

Restore the whole system from a backup.

**Scope:** `system:write`

Replaces code, settings and (for full backups) the database. A safety backup of the current state is created first. API tokens are not part of backups and are not affected.

| Parameter | In | Type | Description |
|---|---|---|---|
| `backupId` | path | string | Required. Backup id from the backups list. |

**Request**

```bash
curl -X POST "$BASE/system/backups/greentds_2026-12-02_21-15-32_9c04d7.bak/restore" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "confirmation": "RESTORE"
}'
```

**Response `200`**

```json
{
    "data": {
        "restored": "greentds_2026-12-02_21-15-32_9c04d7.bak",
        "safetyBackup": {
            "id": "greentds_2026-12-02_21-41-03_ba5e9e.bak",
            "createdAt": "2026-12-02T21:15:32+03:00",
            "timestamp": 1796235332,
            "type": "pre_restore",
            "mode": "quick",
            "includesDatabase": false,
            "version": "02.12.26",
            "size": 14392350,
            "valid": true,
            "error": ""
        }
    }
}
```

<a id="get-system-database"></a>

### `GET /system/database`

Stored statistics per campaign and database size.

**Scope:** `system:read`

| Parameter | In | Type | Description |
|---|---|---|---|
| `from` | query | string | Period start: YYYY-MM-DD, ISO 8601 date-time or Unix timestamp. Default: today. |
| `to` | query | string | Period end (inclusive), same formats. Default: today. |
| `timezone` | query | string | IANA timezone for calendar dates. Default: the campaign's (or common) statistics timezone. |

**Request**

```bash
curl -G "$BASE/system/database" \
  -H "Authorization: Bearer $TOKEN" \
  --data-urlencode 'from=2026-01-01' \
  --data-urlencode 'to=2026-06-30'
```

**Response `200`**

```json
{
    "data": {
        "database": {
            "bytes": 3919872,
            "mainBytes": 3887104,
            "walBytes": 0,
            "shmBytes": 32768,
            "pageSize": 4096,
            "pageCount": 949,
            "freelistCount": 0,
            "reclaimableBytes": 0,
            "freeDiskBytes": 453761269760
        },
        "campaigns": [
            {
                "id": 5,
                "name": "Summer sale",
                "clicksTotal": 12400,
                "clicksRange": 9700,
                "blockedTotal": 1500,
                "blockedRange": 1200,
                "recordsTotal": 13900,
                "recordsRange": 10900,
                "oldest": 1767225600,
                "newest": 1796169068
            }
        ],
        "trafficback": {
            "recordsTotal": 11225,
            "recordsRange": 4300,
            "oldest": 1767225600,
            "newest": 1796231755
        },
        "recent": {
            "clicks": 3,
            "trafficback": 1,
            "total": 4,
            "since": 1796231455
        },
        "activeJob": null
    },
    "meta": {
        "from": 1767214800,
        "to": 1782853199,
        "timezone": "Europe/Moscow"
    }
}
```

<a id="post-system-database-cleanup-preview"></a>

### `POST /system/database/cleanup/preview`

Step 1 of deleting statistics: preview the selection.

**Scope:** `system:write`

Returns what would be deleted and a `previewToken` valid for 10 minutes and for this exact selection only.

**Request**

```bash
curl -X POST "$BASE/system/database/cleanup/preview" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "campaignIds": [
        5
    ],
    "includeTrafficback": false,
    "from": "2026-01-01",
    "to": "2026-06-30"
}'
```

**Response `200`**

```json
{
    "data": {
        "preview": {
            "campaigns": [
                {
                    "id": 5,
                    "name": "Summer sale"
                }
            ],
            "includeTrafficback": false,
            "start": 1767214800,
            "end": 1782853199,
            "counts": {
                "clicks": 9700,
                "blocked": 1200,
                "trafficback": 0,
                "total": 10900
            }
        },
        "previewToken": "5d0c…48 hex characters…9f1e",
        "expiresIn": 600
    }
}
```

<a id="post-system-database-cleanup"></a>

### `POST /system/database/cleanup`

Step 2: start the irreversible cleanup job.

**Scope:** `system:write`

Then call `/system/database/jobs/{jobId}/batch` until the status becomes `ready_to_compact`, and finish with `/system/database/compact`.

**Request**

```bash
curl -X POST "$BASE/system/database/cleanup" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "campaignIds": [
        5
    ],
    "includeTrafficback": false,
    "from": "2026-01-01",
    "to": "2026-06-30",
    "previewToken": "5d0c…48 hex characters…9f1e",
    "confirmation": "DELETE"
}'
```

**Response `201`**

```json
{
    "data": {
        "id": "0628b82895c3cdd93908cdfcac7195bc",
        "kind": "cleanup",
        "status": "deleting",
        "stage": "clicks",
        "campaignIds": [
            5
        ],
        "includeTrafficback": false,
        "start": 1767214800,
        "end": 1782853199,
        "initial": {
            "clicks": 9700,
            "blocked": 1200,
            "trafficback": 0,
            "total": 10900
        },
        "deleted": {
            "clicks": 0,
            "blocked": 0,
            "trafficback": 0,
            "total": 0
        }
    }
}
```

<a id="get-system-database-jobs-current"></a>

### `GET /system/database/jobs/current`

The cleanup or compaction job owned by this token.

**Scope:** `system:read`

**Request**

```bash
curl "$BASE/system/database/jobs/current" \
  -H "Authorization: Bearer $TOKEN"
```

**Response `200`**

```json
{
    "data": {
        "id": "0628b82895c3cdd93908cdfcac7195bc",
        "kind": "cleanup",
        "status": "deleting",
        "stage": "clicks",
        "campaignIds": [
            5
        ],
        "includeTrafficback": false,
        "start": 1767214800,
        "end": 1782853199,
        "initial": {
            "clicks": 9700,
            "blocked": 1200,
            "trafficback": 0,
            "total": 10900
        },
        "deleted": {
            "clicks": 1000,
            "blocked": 0,
            "trafficback": 0,
            "total": 1000
        }
    }
}
```

<a id="post-system-database-jobs-jobid-batch"></a>

### `POST /system/database/jobs/{jobId}/batch`

Delete the next batch of a cleanup job.

**Scope:** `system:write`

| Parameter | In | Type | Description |
|---|---|---|---|
| `jobId` | path | string | Required. Job id returned when the cleanup was started. |

**Request**

```bash
curl -X POST "$BASE/system/database/jobs/0628b82895c3cdd93908cdfcac7195bc/batch" \
  -H "Authorization: Bearer $TOKEN"
```

**Response `200`**

```json
{
    "data": {
        "id": "0628b82895c3cdd93908cdfcac7195bc",
        "kind": "cleanup",
        "status": "deleting",
        "stage": "clicks",
        "campaignIds": [
            5
        ],
        "includeTrafficback": false,
        "start": 1767214800,
        "end": 1782853199,
        "initial": {
            "clicks": 9700,
            "blocked": 1200,
            "trafficback": 0,
            "total": 10900
        },
        "deleted": {
            "clicks": 1000,
            "blocked": 0,
            "trafficback": 0,
            "total": 1000
        }
    }
}
```

<a id="post-system-database-jobs-jobid-cancel"></a>

### `POST /system/database/jobs/{jobId}/cancel`

Stop a cleanup job.

**Scope:** `system:write`

| Parameter | In | Type | Description |
|---|---|---|---|
| `jobId` | path | string | Required. Job id returned when the cleanup was started. |

**Request**

```bash
curl -X POST "$BASE/system/database/jobs/0628b82895c3cdd93908cdfcac7195bc/cancel" \
  -H "Authorization: Bearer $TOKEN"
```

**Response `200`**

```json
{
    "data": {
        "id": "0628b82895c3cdd93908cdfcac7195bc",
        "kind": "cleanup",
        "status": "cancelled",
        "stage": "clicks",
        "campaignIds": [
            5
        ],
        "includeTrafficback": false,
        "start": 1767214800,
        "end": 1782853199,
        "initial": {
            "clicks": 9700,
            "blocked": 1200,
            "trafficback": 0,
            "total": 10900
        },
        "deleted": {
            "clicks": 1000,
            "blocked": 0,
            "trafficback": 0,
            "total": 1000
        }
    }
}
```

<a id="post-system-database-compact"></a>

### `POST /system/database/compact`

Compact the database file.

**Scope:** `system:write`

**Request**

```bash
curl -X POST "$BASE/system/database/compact" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "jobId": "0628b82895c3cdd93908cdfcac7195bc"
}'
```

**Response `200`**

```json
{
    "data": {
        "id": "0628b82895c3cdd93908cdfcac7195bc",
        "kind": "cleanup",
        "status": "completed",
        "stage": "compact",
        "campaignIds": [
            5
        ],
        "includeTrafficback": false,
        "start": 1767214800,
        "end": 1782853199,
        "initial": {
            "clicks": 9700,
            "blocked": 1200,
            "trafficback": 0,
            "total": 10900
        },
        "deleted": {
            "clicks": 9700,
            "blocked": 1200,
            "trafficback": 0,
            "total": 10900
        }
    }
}
```
