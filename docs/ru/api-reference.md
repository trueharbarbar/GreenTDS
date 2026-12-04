# Management API — справочник вызовов

> Сгенерировано из `code/api/v1/openapi.json` командой `php tests/tools/build_api_reference.php`. Вручную не править.

Все вызовы Management API GreenTDS с готовым примером запроса и образцом ответа. Про включение, токены, права и правила изменения настроек — в [руководстве по Management API](management-api.md).

**Общие правила**

- Базовый адрес: `https://<домен трекера>/api/v1`. Без настройки маршрутизации — `https://<домен трекера>/api/v1/index.php?route=<путь>`.
- Авторизация: заголовок `Authorization: Bearer gtds_...` в каждом запросе. Токены создаются на сервере: `php api/v1/bin/token.php create --name=... --scopes=...`.
- Тело запроса — JSON (`Content-Type: application/json`); исключение — загрузка архива, там `multipart/form-data`.
- Успех: `{"data": ..., "meta": {...}}`. Ошибка: `{"error": {"code": "...", "message": "...", "details": {...}}, "requestId": "..."}`.
- Коды: `200`/`201` успех, `204` успех без тела, `400` некорректный запрос, `401` нет действующего токена, `403` нет права / адрес не разрешён / не HTTPS, `404` не найдено, `409` конфликт, `413` слишком большой запрос, `422` ошибка в данных (поле названо в `details.field`), `429` превышен лимит (см. `Retry-After`).
- Периоды: `from` и `to` (включительно) принимают `ГГГГ-ММ-ДД`, дату-время ISO 8601 или Unix-время; `timezone` — название часового пояса IANA. Без них берётся сегодняшний день.
- Фильтры: `{"condition": "AND"|"OR", "rules": [{"field", "operator", "value"}]}`, операторы `=`, `!=`, `in`, `not_in`, `is_null`, `is_not_null`. Любой параметр URL, пришедший с кликом, доступен как `param.<имя>`. В `GET`-вызовах объект передаётся JSON-строкой в параметре `filters`.
- **Постбэки партнёрок идут не в этот API**, а в сам трекер: `https://<домен трекера>/api/postback.php?clickid=...&status=...`. Готовые адреса для каждого статуса кампании, параметры и значения кодов ответа отдаёт `GET /campaigns/{id}/postback-guide`; простым языком — в [инструкции по постбэкам](postback-guide.md).
- Настройки кампании (`PATCH /campaigns/{id}`): объекты объединяются по ключам, массивы заменяются целиком.
- Фильтры потоков и Safe Page внутри настроек кампании записываются в формате редактора кампании: `{"condition": "AND"|"OR", "rules": [{"id", "field", "type": "string", "input": "text", "operator", "value"}], "valid": true}`. Идентификаторы правил: `os`, `osver`, `device`, `bot`, `brand`, `model`, `client`, `clientver`, `country`, `lang`, `useragent`, `isp`, `referer`, `domain`, `host`, `vpntor`, `ipbase`, `urlparam`, `uniqueness`. Операторы: `in`, `not_in`, `contains`, `not_contains`, `equal`, `not_equal`, `less_or_equal`, `greater_or_equal`; для `urlparam` — `param_in`, `param_not_in`, `param_exists`, `param_not_exists` со значением `"value": ["<параметр>", "<значения через запятую>"]`. Потоки перебираются сверху вниз: посетителя получает первый, чьи фильтры совпали; поток без фильтров подходит всем. Запрос, подпавший под фильтры Safe Page, получает Safe Page.

В примерах ниже предполагается:

```bash
export BASE=https://tracker.example.com/api/v1
export TOKEN=gtds_...
```

## Содержание

### Общее

| Вызов | Что делает | Право |
|---|---|---|
| [`GET /ping`](#get-ping) | Проверка, что API работает | любой действующий токен |
| [`GET /auth/token`](#get-auth-token) | Сведения о токене, которым сделан запрос | любой действующий токен |
| [`GET /auth/scopes`](#get-auth-scopes) | Список всех прав с описаниями | любой действующий токен |
| [`GET /meta/report-fields`](#get-meta-report-fields) | Колонки, группировки, поля фильтров и операторы, которые принимают отчёты и логи кликов | любой действующий токен |

### Кампании

| Вызов | Что делает | Право |
|---|---|---|
| [`GET /campaigns`](#get-campaigns) | Список кампаний | `campaigns:read` |
| [`POST /campaigns`](#post-campaigns) | Создать кампанию | `campaigns:write` |
| [`GET /campaigns/{id}`](#get-campaigns-id) | Кампания с полными настройками | `campaigns:read` |
| [`PATCH /campaigns/{id}`](#patch-campaigns-id) | Переименовать кампанию и/или изменить её настройки | `campaigns:write` |
| [`DELETE /campaigns/{id}`](#delete-campaigns-id) | Удалить кампанию вместе с её кликами и конверсиями | `campaigns:write` |
| [`POST /campaigns/{id}/clone`](#post-campaigns-id-clone) | Клонировать кампанию | `campaigns:write` |
| [`GET /campaigns/{id}/postback-guide`](#get-campaigns-id-postback-guide) | Как слать постбэки в кампанию: адреса, параметры, статусы, коды ответов | `campaigns:read` |
| [`GET /campaigns/{id}/conversion-statuses`](#get-campaigns-id-conversion-statuses) | Каталог статусов конверсий кампании | `campaigns:read` |
| [`POST /campaigns/{id}/conversion-statuses`](#post-campaigns-id-conversion-statuses) | Добавить свой статус конверсии | `campaigns:write` |
| [`PATCH /campaigns/{id}/conversion-statuses/{status}`](#patch-campaigns-id-conversion-statuses-status) | Изменить aliases и/или правило повтора статуса | `campaigns:write` |
| [`DELETE /campaigns/{id}/conversion-statuses/{status}`](#delete-campaigns-id-conversion-statuses-status) | Удалить свой статус конверсии | `campaigns:write` |
| [`GET /campaigns/{id}/conversion-statuses/{status}/usage`](#get-campaigns-id-conversion-statuses-status-usage) | Где используется статус конверсии | `campaigns:read` |
| [`GET /campaigns/{id}/report-fields`](#get-campaigns-id-report-fields) | Колонки статистики, доступные этой кампании | `stats:read` |

### Статистика

| Вызов | Что делает | Право |
|---|---|---|
| [`GET /statistics/campaigns`](#get-statistics-campaigns) | Дашборд: итоги по каждой кампании за период | `stats:read` |
| [`POST /campaigns/{id}/statistics/query`](#post-campaigns-id-statistics-query) | Произвольный отчёт | `stats:read` |
| [`GET /campaigns/{id}/statistics/tables`](#get-campaigns-id-statistics-tables) | Сохранённые таблицы отчётов | `campaigns:read` |
| [`POST /campaigns/{id}/statistics/tables`](#post-campaigns-id-statistics-tables) | Сохранить новую таблицу отчёта | `campaigns:write` |
| [`PUT /campaigns/{id}/statistics/tables/{name}`](#put-campaigns-id-statistics-tables-name) | Заменить (и при желании переименовать) сохранённую таблицу | `campaigns:write` |
| [`DELETE /campaigns/{id}/statistics/tables/{name}`](#delete-campaigns-id-statistics-tables-name) | Удалить сохранённую таблицу | `campaigns:write` |
| [`GET /campaigns/{id}/statistics/tables/{name}/data`](#get-campaigns-id-statistics-tables-name-data) | Построить сохранённую таблицу за период | `stats:read` |
| [`POST /campaigns/{id}/statistics/tables/{name}/share`](#post-campaigns-id-statistics-tables-name-share) | Скопировать сохранённую таблицу в другие кампании | `campaigns:write` |

### Логи кликов

| Вызов | Что делает | Право |
|---|---|---|
| [`GET /campaigns/{id}/clicks`](#get-campaigns-id-clicks) | Лог кликов кампании | `stats:read` |
| [`GET /trafficback/clicks`](#get-trafficback-clicks) | Лог trafficback (запросы, не попавшие ни в одну кампанию) | `stats:read` |
| [`GET /clicks/{clickId}`](#get-clicks-clickid) | Один клик по его clickid | `stats:read` |
| [`GET /campaigns/{id}/click-layouts`](#get-campaigns-id-click-layouts) | Раскладки колонок и фильтры по умолчанию, которые админка использует для таблиц кликов | `campaigns:read` |
| [`PUT /campaigns/{id}/click-layouts/{view}`](#put-campaigns-id-click-layouts-view) | Задать раскладку одной таблицы кликов в админке | `campaigns:write` |

### Настройки

| Вызов | Что делает | Право |
|---|---|---|
| [`GET /settings/common`](#get-settings-common) | Общие настройки: trafficback URL, часовой пояс, общие раскладки | `settings:read` |
| [`PATCH /settings/common`](#patch-settings-common) | Изменить общие настройки | `settings:write` |
| [`GET /settings/system`](#get-settings-system) | Системные настройки и их ревизия | `system:read` |
| [`PUT /settings/system`](#put-settings-system) | Изменить системные настройки | `system:write` |

### Файлы лендингов и Safe Page

| Вызов | Что делает | Право |
|---|---|---|
| [`GET /files/{type}`](#get-files-type) | Список папок | `files:read` |
| [`POST /files/{type}`](#post-files-type) | Загрузить ZIP-архив новой папкой | `files:write` |
| [`GET /files/{type}/{folder}`](#get-files-type-folder) | Дерево файлов папки | `files:read` |
| [`DELETE /files/{type}/{folder}`](#delete-files-type-folder) | Удалить папку | `files:write` |
| [`GET /files/{type}/{folder}/file`](#get-files-type-folder-file) | Прочитать файл | `files:read` |
| [`PUT /files/{type}/{folder}/file`](#put-files-type-folder-file) | Создать или заменить файл | `files:write` |
| [`DELETE /files/{type}/{folder}/file`](#delete-files-type-folder-file) | Удалить файл или каталог | `files:write` |
| [`POST /files/{type}/{folder}/move`](#post-files-type-folder-move) | Переименовать или переместить файл или каталог внутри папки | `files:write` |
| [`POST /files/{type}/{folder}/directories`](#post-files-type-folder-directories) | Создать каталог | `files:write` |

### Система

| Вызов | Что делает | Право |
|---|---|---|
| [`GET /system/status`](#get-system-status) | Версии, диск, размеры базы, кэша и логов | `system:read` |
| [`GET /system/logs`](#get-system-logs) | Серверный лог или лог постбэков, сначала новые | `system:read` |
| [`GET /system/audit`](#get-system-audit) | Журнал API: изменяющие вызовы и отклонённые авторизации | `system:read` |
| [`GET /system/domain-check`](#get-system-domain-check) | Проверить, направлен ли домен на этот сервер | `system:read` |
| [`GET /system/backups`](#get-system-backups) | Список бэкапов и последняя операция с ними | `system:read` |
| [`POST /system/backups`](#post-system-backups) | Создать бэкап | `system:write` |
| [`GET /system/backups/operations/{operationId}`](#get-system-backups-operations-operationid) | Ход операции создания или восстановления бэкапа | `system:read` |
| [`DELETE /system/backups/{backupId}`](#delete-system-backups-backupid) | Удалить бэкап | `system:write` |
| [`POST /system/backups/{backupId}/restore`](#post-system-backups-backupid-restore) | Восстановить всю систему из бэкапа | `system:write` |
| [`GET /system/database`](#get-system-database) | Объём сохранённой статистики по кампаниям и размер базы | `system:read` |
| [`POST /system/database/cleanup/preview`](#post-system-database-cleanup-preview) | Шаг 1 удаления статистики: предпросмотр выбора | `system:write` |
| [`POST /system/database/cleanup`](#post-system-database-cleanup) | Шаг 2: запустить необратимое удаление | `system:write` |
| [`GET /system/database/jobs/current`](#get-system-database-jobs-current) | Задача очистки или сжатия, принадлежащая этому токену | `system:read` |
| [`POST /system/database/jobs/{jobId}/batch`](#post-system-database-jobs-jobid-batch) | Удалить очередную порцию в задаче очистки | `system:write` |
| [`POST /system/database/jobs/{jobId}/cancel`](#post-system-database-jobs-jobid-cancel) | Остановить задачу очистки | `system:write` |
| [`POST /system/database/compact`](#post-system-database-compact) | Сжать файл базы | `system:write` |

## Общее

<a id="get-ping"></a>

### `GET /ping`

Проверка, что API работает.

**Право:** любой действующий токен

**Запрос**

```bash
curl "$BASE/ping" \
  -H "Authorization: Bearer $TOKEN"
```

**Ответ `200`**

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

Сведения о токене, которым сделан запрос.

**Право:** любой действующий токен

**Запрос**

```bash
curl "$BASE/auth/token" \
  -H "Authorization: Bearer $TOKEN"
```

**Ответ `200`**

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

Список всех прав с описаниями.

**Право:** любой действующий токен

**Запрос**

```bash
curl "$BASE/auth/scopes" \
  -H "Authorization: Bearer $TOKEN"
```

**Ответ `200`**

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

Колонки, группировки, поля фильтров и операторы, которые принимают отчёты и логи кликов.

**Право:** любой действующий токен

**Запрос**

```bash
curl "$BASE/meta/report-fields" \
  -H "Authorization: Bearer $TOKEN"
```

**Ответ `200`**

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

## Кампании

<a id="get-campaigns"></a>

### `GET /campaigns`

Список кампаний.

**Право:** `campaigns:read`

**Запрос**

```bash
curl "$BASE/campaigns" \
  -H "Authorization: Bearer $TOKEN"
```

**Ответ `200`**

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

Создать кампанию.

**Право:** `campaigns:write`

Создаёт кампанию с настройками по умолчанию и, если передан `settings`, применяет его так же, как PATCH. Если настройки отклонены, кампания не создаётся.

**Запрос**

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

**Ответ `201`**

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

Кампания с полными настройками.

**Право:** `campaigns:read`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `id` | путь | integer | Обязательный. Идентификатор кампании. |

**Запрос**

```bash
curl "$BASE/campaigns/5" \
  -H "Authorization: Bearer $TOKEN"
```

**Ответ `200`**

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

Переименовать кампанию и/или изменить её настройки.

**Право:** `campaigns:write`

`settings` — частичный объект, который вливается в сохранённые настройки: объекты объединяются по ключам, **массивы заменяются целиком** (присылайте полные `black.flows`, `domains`, `postback.s2s` и т. д.). Действуют те же проверки, что в редакторе админки. В `statistics` меняется только `timezone`; у сохранённых таблиц и раскладок свои вызовы.

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `id` | путь | integer | Обязательный. Идентификатор кампании. |

**Запрос**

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

**Ответ `200`**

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

Удалить кампанию вместе с её кликами и конверсиями.

**Право:** `campaigns:write`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `id` | путь | integer | Обязательный. Идентификатор кампании. |

**Запрос**

```bash
curl -X DELETE "$BASE/campaigns/5" \
  -H "Authorization: Bearer $TOKEN"
```

**Ответ `204`** — без тела

<a id="post-campaigns-id-clone"></a>

### `POST /campaigns/{id}/clone`

Клонировать кампанию.

**Право:** `campaigns:write`

Клон создаётся без доменов, с новым alias и новым API-ключом.

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `id` | путь | integer | Обязательный. Идентификатор кампании. |

**Запрос**

```bash
curl -X POST "$BASE/campaigns/5/clone" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "name": "Summer sale (copy)"
}'
```

**Ответ `201`**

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

Как слать постбэки в кампанию: адреса, параметры, статусы, коды ответов.

**Право:** `campaigns:read`

Начинайте отсюда перед подключением партнёрки. Постбэки идут не в этот API, а в сам трекер (`/api/postback.php`). Ответ содержит адрес постбэка, готовый адрес для каждого статуса (статусы повтора ставятся сами, адреса у них нет), короткие адреса `/join` и `/fund` с их фиксированными статусами и значение каждого кода ответа. Заглушки `{..._macro}` заменяются макросами партнёрки.

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `id` | путь | integer | Обязательный. Идентификатор кампании. |

**Запрос**

```bash
curl "$BASE/campaigns/5/postback-guide" \
  -H "Authorization: Bearer $TOKEN"
```

**Ответ `200`**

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

Каталог статусов конверсий кампании.

**Право:** `campaigns:read`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `id` | путь | integer | Обязательный. Идентификатор кампании. |

**Запрос**

```bash
curl "$BASE/campaigns/5/conversion-statuses" \
  -H "Authorization: Bearer $TOKEN"
```

**Ответ `200`**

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

Добавить свой статус конверсии.

**Право:** `campaigns:write`

Добавляет обычный статус (например, DepAttempt — попытка депозита) или статус повтора (например, Dep2 — второй Dep одного клика). `repeat.of` — базовый статус, `repeat.number` — какой по счёту (от 2), `repeat.and_later: true` — этот же статус и для всех следующих без своего правила. `per_click` — сколько конверсий этого статуса допускает один клик: `once` — одна, повтор отклоняется (`status_limit`); `paid_repeats` (по умолчанию) — повтор только с выплатой и новым transaction ID; `unlimited` — каждая, даже без выплаты (повтор того же transaction ID всё равно отклоняется). Проверки те же, что в редакторе админки; занятое имя — `409`.

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `id` | путь | integer | Обязательный. Идентификатор кампании. |

**Запрос**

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

**Ответ `201`**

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

Изменить aliases и/или правило повтора статуса.

**Право:** `campaigns:write`

Имя статуса не меняется. `repeat: null` снимает правило, `per_click` меняет число конверсий на клик. У встроенных статусов меняются только `aliases`.

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `id` | путь | integer | Обязательный. Идентификатор кампании. |
| `status` | путь | string | Обязательный. Название статуса конверсии (регистр не важен, в URL-кодировке). |

**Запрос**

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

**Ответ `200`**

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

Удалить свой статус конверсии.

**Право:** `campaigns:write`

Встроенные статусы и базовый статус, у которого ещё есть статусы повтора, не удаляются (`422`, статусы повтора — в `details.statuses`). История конверсий и снимки кликов сохраняют имя; новые postbacks с ним отклоняются как неизвестные. Перед удалением проверьте `GET …/usage`.

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `id` | путь | integer | Обязательный. Идентификатор кампании. |
| `status` | путь | string | Обязательный. Название статуса конверсии (регистр не важен, в URL-кодировке). |

**Запрос**

```bash
curl -X DELETE "$BASE/campaigns/5/conversion-statuses/Dep2" \
  -H "Authorization: Bearer $TOKEN"
```

**Ответ `204`** — без тела

<a id="get-campaigns-id-conversion-statuses-status-usage"></a>

### `GET /campaigns/{id}/conversion-statuses/{status}/usage`

Где используется статус конверсии.

**Право:** `campaigns:read`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `id` | путь | integer | Обязательный. Идентификатор кампании. |
| `status` | путь | string | Обязательный. Название или alias статуса конверсии. |

**Запрос**

```bash
curl "$BASE/campaigns/5/conversion-statuses/Purchase/usage" \
  -H "Authorization: Bearer $TOKEN"
```

**Ответ `200`**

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

Колонки статистики, доступные этой кампании.

**Право:** `stats:read`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `id` | путь | integer | Обязательный. Идентификатор кампании. |

**Запрос**

```bash
curl "$BASE/campaigns/5/report-fields" \
  -H "Authorization: Bearer $TOKEN"
```

**Ответ `200`**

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

## Статистика

<a id="get-statistics-campaigns"></a>

### `GET /statistics/campaigns`

Дашборд: итоги по каждой кампании за период.

**Право:** `stats:read`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `from` | запрос | string | Начало периода: ГГГГ-ММ-ДД, дата-время ISO 8601 или Unix-время. По умолчанию — сегодня. |
| `to` | запрос | string | Конец периода (включительно), те же форматы. По умолчанию — сегодня. |
| `timezone` | запрос | string | Часовой пояс IANA для календарных дат. По умолчанию — часовой пояс статистики кампании (или общий). |
| `columns` | запрос | string | Метрики через запятую. По умолчанию — раскладка дашборда. |
| `filters` | запрос | string | Объект фильтров в виде JSON-строки. |

**Запрос**

```bash
curl -G "$BASE/statistics/campaigns" \
  -H "Authorization: Bearer $TOKEN" \
  --data-urlencode 'from=2026-11-01' \
  --data-urlencode 'to=2026-11-30' \
  --data-urlencode 'columns=clicks,conversion,revenue,roi' \
  --data-urlencode 'filters={"rules":[{"field":"country","operator":"in","value":["US","DE"]}]}'
```

**Ответ `200`**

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

Произвольный отчёт.

**Право:** `stats:read`

Любое сочетание метрик, уровней группировки и фильтров. Только чтение, хотя это POST.

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `id` | путь | integer | Обязательный. Идентификатор кампании. |

**Запрос**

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

**Ответ `200`**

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

Сохранённые таблицы отчётов.

**Право:** `campaigns:read`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `id` | путь | integer | Обязательный. Идентификатор кампании. |

**Запрос**

```bash
curl "$BASE/campaigns/5/statistics/tables" \
  -H "Authorization: Bearer $TOKEN"
```

**Ответ `200`**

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

Сохранить новую таблицу отчёта.

**Право:** `campaigns:write`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `id` | путь | integer | Обязательный. Идентификатор кампании. |

**Запрос**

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

**Ответ `201`**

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

Заменить (и при желании переименовать) сохранённую таблицу.

**Право:** `campaigns:write`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `id` | путь | integer | Обязательный. Идентификатор кампании. |
| `name` | путь | string | Обязательный. Название сохранённой таблицы (в URL-кодировке). |

**Запрос**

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

**Ответ `200`**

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

Удалить сохранённую таблицу.

**Право:** `campaigns:write`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `id` | путь | integer | Обязательный. Идентификатор кампании. |
| `name` | путь | string | Обязательный. Название сохранённой таблицы (в URL-кодировке). |

**Запрос**

```bash
curl -X DELETE "$BASE/campaigns/5/statistics/tables/Geo%20report" \
  -H "Authorization: Bearer $TOKEN"
```

**Ответ `204`** — без тела

<a id="get-campaigns-id-statistics-tables-name-data"></a>

### `GET /campaigns/{id}/statistics/tables/{name}/data`

Построить сохранённую таблицу за период.

**Право:** `stats:read`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `id` | путь | integer | Обязательный. Идентификатор кампании. |
| `name` | путь | string | Обязательный. Название сохранённой таблицы (в URL-кодировке). |
| `from` | запрос | string | Начало периода: ГГГГ-ММ-ДД, дата-время ISO 8601 или Unix-время. По умолчанию — сегодня. |
| `to` | запрос | string | Конец периода (включительно), те же форматы. По умолчанию — сегодня. |
| `timezone` | запрос | string | Часовой пояс IANA для календарных дат. По умолчанию — часовой пояс статистики кампании (или общий). |

**Запрос**

```bash
curl -G "$BASE/campaigns/5/statistics/tables/Geo%20report/data" \
  -H "Authorization: Bearer $TOKEN" \
  --data-urlencode 'from=2026-11-01' \
  --data-urlencode 'to=2026-11-30'
```

**Ответ `200`**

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

Скопировать сохранённую таблицу в другие кампании.

**Право:** `campaigns:write`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `id` | путь | integer | Обязательный. Идентификатор кампании. |
| `name` | путь | string | Обязательный. Название сохранённой таблицы (в URL-кодировке). |

**Запрос**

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

**Ответ `200`**

```json
{
    "data": {
        "copiedTo": 2
    }
}
```

## Логи кликов

<a id="get-campaigns-id-clicks"></a>

### `GET /campaigns/{id}/clicks`

Лог кликов кампании.

**Право:** `stats:read`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `id` | путь | integer | Обязательный. Идентификатор кампании. |
| `view` | запрос | allowed \| blocked \| leads | Какой лог читать. По умолчанию: `allowed` |
| `from` | запрос | string | Начало периода: ГГГГ-ММ-ДД, дата-время ISO 8601 или Unix-время. По умолчанию — сегодня. |
| `to` | запрос | string | Конец периода (включительно), те же форматы. По умолчанию — сегодня. |
| `timezone` | запрос | string | Часовой пояс IANA для календарных дат. По умолчанию — часовой пояс статистики кампании (или общий). |
| `page` | запрос | integer | Номер страницы, с 1. По умолчанию: `1` |
| `size` | запрос | integer | Строк на странице. По умолчанию: `100` |
| `sort` | запрос | string | Колонка клика или param.<имя>. По умолчанию: `time` |
| `dir` | запрос | asc \| desc | Направление сортировки. По умолчанию: `desc` |
| `filters` | запрос | string | Объект фильтров в виде JSON-строки. |
| `search` | запрос | string | Подстрока userid или clickid (только виды allowed и leads). |

**Запрос**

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

**Ответ `200`**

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

Лог trafficback (запросы, не попавшие ни в одну кампанию).

**Право:** `stats:read`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `from` | запрос | string | Начало периода: ГГГГ-ММ-ДД, дата-время ISO 8601 или Unix-время. По умолчанию — сегодня. |
| `to` | запрос | string | Конец периода (включительно), те же форматы. По умолчанию — сегодня. |
| `timezone` | запрос | string | Часовой пояс IANA для календарных дат. По умолчанию — часовой пояс статистики кампании (или общий). |
| `page` | запрос | integer | Номер страницы, с 1. По умолчанию: `1` |
| `size` | запрос | integer | Строк на странице. По умолчанию: `100` |
| `sort` | запрос | string | Колонка клика или param.<имя>. По умолчанию: `time` |
| `dir` | запрос | asc \| desc | Направление сортировки. По умолчанию: `desc` |
| `filters` | запрос | string | Объект фильтров в виде JSON-строки. |

**Запрос**

```bash
curl -G "$BASE/trafficback/clicks" \
  -H "Authorization: Bearer $TOKEN" \
  --data-urlencode 'from=2026-11-30' \
  --data-urlencode 'to=2026-11-30' \
  --data-urlencode 'size=1'
```

**Ответ `200`**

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

Один клик по его clickid.

**Право:** `stats:read`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `clickId` | путь | string | Обязательный. Идентификатор клика — тот, что передаётся офферам в {clickid}. |

**Запрос**

```bash
curl "$BASE/clicks/Slqprt95t4JJ5moSus18Yg" \
  -H "Authorization: Bearer $TOKEN"
```

**Ответ `200`**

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

Раскладки колонок и фильтры по умолчанию, которые админка использует для таблиц кликов.

**Право:** `campaigns:read`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `id` | путь | integer | Обязательный. Идентификатор кампании. |

**Запрос**

```bash
curl "$BASE/campaigns/5/click-layouts" \
  -H "Authorization: Bearer $TOKEN"
```

**Ответ `200`**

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

Задать раскладку одной таблицы кликов в админке.

**Право:** `campaigns:write`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `id` | путь | integer | Обязательный. Идентификатор кампании. |
| `view` | путь | allowed \| blocked \| leads | Обязательный. Таблица кликов, к которой относится раскладка. |

**Запрос**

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

**Ответ `200`**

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

## Настройки

<a id="get-settings-common"></a>

### `GET /settings/common`

Общие настройки: trafficback URL, часовой пояс, общие раскладки.

**Право:** `settings:read`

**Запрос**

```bash
curl "$BASE/settings/common" \
  -H "Authorization: Bearer $TOKEN"
```

**Ответ `200`**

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

Изменить общие настройки.

**Право:** `settings:write`

**Запрос**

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

**Ответ `200`**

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

Системные настройки и их ревизия.

**Право:** `system:read`

`adminPassword` только записывается и всегда возвращается пустым.

**Запрос**

```bash
curl "$BASE/settings/system" \
  -H "Authorization: Bearer $TOKEN"
```

**Ответ `200`**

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

Изменить системные настройки.

**Право:** `system:write`

**Запрос**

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

**Ответ `200`**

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

## Файлы лендингов и Safe Page

<a id="get-files-type"></a>

### `GET /files/{type}`

Список папок.

**Право:** `files:read`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `type` | путь | landings \| whites | Обязательный. Раздел файлов: лендинги офферов или Safe Page. |

**Запрос**

```bash
curl "$BASE/files/landings" \
  -H "Authorization: Bearer $TOKEN"
```

**Ответ `200`**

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

Загрузить ZIP-архив новой папкой.

**Право:** `files:write`

В архиве должен быть index.php или index.html в корне либо внутри единственной папки верхнего уровня. Архивы с небезопасными путями или символическими ссылками отклоняются; скрытые файлы пропускаются.

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `type` | путь | landings \| whites | Обязательный. Раздел файлов: лендинги офферов или Safe Page. |

**Запрос**

```bash
curl -X POST "$BASE/files/landings" \
  -H "Authorization: Bearer $TOKEN" \
  -F 'folder=promo1' \
  -F 'archive=@promo1.zip'
```

**Ответ `201`**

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

Дерево файлов папки.

**Право:** `files:read`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `type` | путь | landings \| whites | Обязательный. Раздел файлов: лендинги офферов или Safe Page. |
| `folder` | путь | string | Обязательный. Название папки. |

**Запрос**

```bash
curl "$BASE/files/landings/promo1" \
  -H "Authorization: Bearer $TOKEN"
```

**Ответ `200`**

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

Удалить папку.

**Право:** `files:write`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `type` | путь | landings \| whites | Обязательный. Раздел файлов: лендинги офферов или Safe Page. |
| `folder` | путь | string | Обязательный. Название папки. |

**Запрос**

```bash
curl -X DELETE "$BASE/files/landings/promo1" \
  -H "Authorization: Bearer $TOKEN"
```

**Ответ `204`** — без тела

<a id="get-files-type-folder-file"></a>

### `GET /files/{type}/{folder}/file`

Прочитать файл.

**Право:** `files:read`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `type` | путь | landings \| whites | Обязательный. Раздел файлов: лендинги офферов или Safe Page. |
| `folder` | путь | string | Обязательный. Название папки. |
| `path` | запрос | string | Обязательный. Путь к файлу относительно папки, через «/», без '..' и без имён с точки. |

**Запрос**

```bash
curl -G "$BASE/files/landings/promo1/file" \
  -H "Authorization: Bearer $TOKEN" \
  --data-urlencode 'path=index.html'
```

**Ответ `200`**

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

Создать или заменить файл.

**Право:** `files:write`

Отвечает `201`, если файл создан, и `200`, если заменён существующий.

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `type` | путь | landings \| whites | Обязательный. Раздел файлов: лендинги офферов или Safe Page. |
| `folder` | путь | string | Обязательный. Название папки. |
| `path` | запрос | string | Обязательный. Путь к файлу относительно папки, через «/», без '..' и без имён с точки. |

**Запрос**

```bash
curl -X PUT "$BASE/files/landings/promo1/file?path=js%2Fapp.js" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "content": "console.log('\''hello'\'');",
    "encoding": "utf-8"
}'
```

**Ответ `201`**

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

Удалить файл или каталог.

**Право:** `files:write`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `type` | путь | landings \| whites | Обязательный. Раздел файлов: лендинги офферов или Safe Page. |
| `folder` | путь | string | Обязательный. Название папки. |
| `path` | запрос | string | Обязательный. Путь к файлу относительно папки, через «/», без '..' и без имён с точки. |

**Запрос**

```bash
curl -X DELETE "$BASE/files/landings/promo1/file?path=js%2Fapp.js" \
  -H "Authorization: Bearer $TOKEN"
```

**Ответ `204`** — без тела

<a id="post-files-type-folder-move"></a>

### `POST /files/{type}/{folder}/move`

Переименовать или переместить файл или каталог внутри папки.

**Право:** `files:write`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `type` | путь | landings \| whites | Обязательный. Раздел файлов: лендинги офферов или Safe Page. |
| `folder` | путь | string | Обязательный. Название папки. |

**Запрос**

```bash
curl -X POST "$BASE/files/landings/promo1/move" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "from": "js/app.js",
    "to": "js/main.js"
}'
```

**Ответ `200`**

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

Создать каталог.

**Право:** `files:write`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `type` | путь | landings \| whites | Обязательный. Раздел файлов: лендинги офферов или Safe Page. |
| `folder` | путь | string | Обязательный. Название папки. |

**Запрос**

```bash
curl -X POST "$BASE/files/landings/promo1/directories" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "path": "img/icons"
}'
```

**Ответ `201`**

```json
{
    "data": {
        "path": "img/icons"
    }
}
```

## Система

<a id="get-system-status"></a>

### `GET /system/status`

Версии, диск, размеры базы, кэша и логов.

**Право:** `system:read`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `refresh` | запрос | boolean | Пересчитать, не используя 60-секундный кэш. |

**Запрос**

```bash
curl "$BASE/system/status" \
  -H "Authorization: Bearer $TOKEN"
```

**Ответ `200`**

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

Серверный лог или лог постбэков, сначала новые.

**Право:** `system:read`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `from` | запрос | string | ГГГГ-ММ-ДД. По умолчанию — сегодня. Диапазон — до 31 дня. |
| `to` | запрос | string | Последний день, ГГГГ-ММ-ДД. По умолчанию — тот же, что from. |
| `view` | запрос | server \| postbacks | Какой лог читать. По умолчанию: `server` |
| `levels` | запрос | string | Через запятую: trace, info, warning, error. |
| `sources` | запрос | string | Источники записей лога через запятую. |
| `search` | запрос | string | Искомый текст. |
| `cursor` | запрос | string | meta.nextCursor предыдущей страницы. |
| `limit` | запрос | integer | Сколько записей вернуть максимум. По умолчанию: `100` |

**Запрос**

```bash
curl -G "$BASE/system/logs" \
  -H "Authorization: Bearer $TOKEN" \
  --data-urlencode 'from=2026-12-01' \
  --data-urlencode 'to=2026-12-02' \
  --data-urlencode 'levels=warning,error' \
  --data-urlencode 'limit=2'
```

**Ответ `200`**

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

Журнал API: изменяющие вызовы и отклонённые авторизации.

**Право:** `system:read`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `limit` | запрос | integer | Сколько записей вернуть максимум. По умолчанию: `100` |
| `before` | запрос | integer | Вернуть записи с id меньше этого (meta.nextBefore предыдущей страницы). |
| `tokenId` | запрос | string | Только записи этого токена. |

**Запрос**

```bash
curl -G "$BASE/system/audit" \
  -H "Authorization: Bearer $TOKEN" \
  --data-urlencode 'limit=2'
```

**Ответ `200`**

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

Проверить, направлен ли домен на этот сервер.

**Право:** `system:read`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `domain` | запрос | string | Обязательный. Проверяемый домен. |

**Запрос**

```bash
curl -G "$BASE/system/domain-check" \
  -H "Authorization: Bearer $TOKEN" \
  --data-urlencode 'domain=shop.example.com'
```

**Ответ `200`**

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

Список бэкапов и последняя операция с ними.

**Право:** `system:read`

**Запрос**

```bash
curl "$BASE/system/backups" \
  -H "Authorization: Bearer $TOKEN"
```

**Ответ `200`**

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

Создать бэкап.

**Право:** `system:write`

`quick` не включает базу кликов. Вызов возвращается, когда бэкап готов; чтобы следить за ходом из другого соединения, передайте свой `operationId`.

**Запрос**

```bash
curl -X POST "$BASE/system/backups" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "mode": "quick"
}'
```

**Ответ `201`**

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

Ход операции создания или восстановления бэкапа.

**Право:** `system:read`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `operationId` | путь | string | Обязательный. Идентификатор операции, который вы передали при запуске бэкапа или восстановления. |

**Запрос**

```bash
curl "$BASE/system/backups/operations/backup-2026-12-02-0001" \
  -H "Authorization: Bearer $TOKEN"
```

**Ответ `200`**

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

Удалить бэкап.

**Право:** `system:write`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `backupId` | путь | string | Обязательный. Идентификатор бэкапа из списка бэкапов. |

**Запрос**

```bash
curl -X DELETE "$BASE/system/backups/greentds_2026-12-02_21-15-32_9c04d7.bak" \
  -H "Authorization: Bearer $TOKEN"
```

**Ответ `204`** — без тела

<a id="post-system-backups-backupid-restore"></a>

### `POST /system/backups/{backupId}/restore`

Восстановить всю систему из бэкапа.

**Право:** `system:write`

Заменяет код, настройки и (для полных бэкапов) базу. Сначала создаётся страховочный бэкап текущего состояния. Токены API в бэкапы не входят и не затрагиваются.

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `backupId` | путь | string | Обязательный. Идентификатор бэкапа из списка бэкапов. |

**Запрос**

```bash
curl -X POST "$BASE/system/backups/greentds_2026-12-02_21-15-32_9c04d7.bak/restore" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "confirmation": "RESTORE"
}'
```

**Ответ `200`**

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

Объём сохранённой статистики по кампаниям и размер базы.

**Право:** `system:read`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `from` | запрос | string | Начало периода: ГГГГ-ММ-ДД, дата-время ISO 8601 или Unix-время. По умолчанию — сегодня. |
| `to` | запрос | string | Конец периода (включительно), те же форматы. По умолчанию — сегодня. |
| `timezone` | запрос | string | Часовой пояс IANA для календарных дат. По умолчанию — часовой пояс статистики кампании (или общий). |

**Запрос**

```bash
curl -G "$BASE/system/database" \
  -H "Authorization: Bearer $TOKEN" \
  --data-urlencode 'from=2026-01-01' \
  --data-urlencode 'to=2026-06-30'
```

**Ответ `200`**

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

Шаг 1 удаления статистики: предпросмотр выбора.

**Право:** `system:write`

Возвращает, что будет удалено, и `previewToken`, действующий 10 минут и только для этого же выбора.

**Запрос**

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

**Ответ `200`**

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

Шаг 2: запустить необратимое удаление.

**Право:** `system:write`

Затем вызывайте `/system/database/jobs/{jobId}/batch`, пока статус не станет `ready_to_compact`, и завершите вызовом `/system/database/compact`.

**Запрос**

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

**Ответ `201`**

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

Задача очистки или сжатия, принадлежащая этому токену.

**Право:** `system:read`

**Запрос**

```bash
curl "$BASE/system/database/jobs/current" \
  -H "Authorization: Bearer $TOKEN"
```

**Ответ `200`**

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

Удалить очередную порцию в задаче очистки.

**Право:** `system:write`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `jobId` | путь | string | Обязательный. Идентификатор задачи, полученный при запуске очистки. |

**Запрос**

```bash
curl -X POST "$BASE/system/database/jobs/0628b82895c3cdd93908cdfcac7195bc/batch" \
  -H "Authorization: Bearer $TOKEN"
```

**Ответ `200`**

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

Остановить задачу очистки.

**Право:** `system:write`

| Параметр | Где | Тип | Описание |
|---|---|---|---|
| `jobId` | путь | string | Обязательный. Идентификатор задачи, полученный при запуске очистки. |

**Запрос**

```bash
curl -X POST "$BASE/system/database/jobs/0628b82895c3cdd93908cdfcac7195bc/cancel" \
  -H "Authorization: Bearer $TOKEN"
```

**Ответ `200`**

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

Сжать файл базы.

**Право:** `system:write`

**Запрос**

```bash
curl -X POST "$BASE/system/database/compact" \
  -H "Authorization: Bearer $TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "jobId": "0628b82895c3cdd93908cdfcac7195bc"
}'
```

**Ответ `200`**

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
