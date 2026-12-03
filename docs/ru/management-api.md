# Management API

> Постбэки партнёрок идут не в Management API, а в сам трекер (`/api/postback.php`). Памятка по кампании — `GET /campaigns/{id}/postback-guide`, инструкция — [Как подключить партнёрку](postback-guide.md).

Management API — отдельный модуль (`code/api/v1/`), через который трекером можно управлять удалённо: всё, что делается в админ-панели, доступно HTTP-запросами. Кампании, статистика с любыми фильтрами, логи кликов, настройки, файлы лендингов, бэкапы и обслуживание базы.

Модуль не дублирует логику трекера: настройки кампаний проходят те же нормализаторы и проверки, что и редактор в админке, а отчёты строятся тем же кодом, что и страница статистики.

Полный список вызовов с примерами запросов и ответов — в [справочнике](api-reference.md); тот же справочник с адресом вашей установки открывается в админке по ссылке **API**. Машиночитаемое описание всех вызовов — [`code/api/v1/openapi.json`](../../code/api/v1/openapi.json) (OpenAPI 3.1; его же отдаёт сам API по адресу `GET /api/v1/openapi.json`).

## Содержание

- [Включение](#включение)
- [Токены и права](#токены-и-права)
- [Формат запросов и ответов](#формат-запросов-и-ответов)
- [Кампании](#кампании)
- [Статистика](#статистика)
- [Логи кликов](#логи-кликов)
- [Настройки](#настройки)
- [Файлы лендингов и Safe Page](#файлы-лендингов-и-safe-page)
- [Система: статус, логи, бэкапы, очистка базы](#система-статус-логи-бэкапы-очистка-базы)
- [Безопасность](#безопасность)
- [Конфигурация модуля](#конфигурация-модуля)
- [Чего в API нет](#чего-в-api-нет)
- [Для разработчиков: связь с админкой](#для-разработчиков-связь-с-админкой)

## Включение

Пока не выпущен ни один токен, API выключен: любой запрос к `/api/v1/` получает обычный `404 Not Found`. Чтобы включить его, достаточно выпустить токен (см. ниже).

### Маршрутизация веб-сервера

Весь API обслуживает один файл — `api/v1/index.php`. Веб-сервер должен отправлять на него всё, что начинается с `/api/v1/`.

**nginx** (установщик `install.sh` и Docker-конфигурация добавляют это правило сами):

```nginx
location ^~ /api/v1/ {
    include fastcgi_params;
    fastcgi_param SCRIPT_FILENAME $document_root/api/v1/index.php;
    fastcgi_pass unix:/var/run/php/php8.4-fpm.sock;   # ваш адрес PHP-FPM
}
```

**Apache** — правило уже лежит в `api/v1/.htaccess`, нужен включённый `mod_rewrite`.

**Без изменения конфигурации** работает запасная форма адреса — маршрут передаётся параметром:

```
/api/v1/index.php?route=/campaigns/5
```

## Токены и права

Токены выпускаются **только из консоли сервера**. HTTP-вызова, который создаёт токен или расширяет его права, нет намеренно.

```bash
# из каталога code/ (в Docker: docker exec -u www-data greentds-php ...)
php api/v1/bin/token.php scopes                     # список прав
php api/v1/bin/token.php create --name="Отчёты" --scopes=stats:read,campaigns:read
php api/v1/bin/token.php create --name="Полный доступ" --scopes='*' --ips=203.0.113.7 --expires-days=90
php api/v1/bin/token.php list                       # токены, права, когда и откуда использовались
php api/v1/bin/token.php revoke --id=1d895e95f68b   # отозвать
```

Токен показывается один раз при создании. На сервере хранится только его SHA-256, восстановить токен нельзя — только выпустить новый.

Параметры `create`:

| Параметр | Назначение |
|---|---|
| `--name` | название для списка и журнала |
| `--scopes` | права через запятую |
| `--ips` | необязательный список адресов или подсетей (`203.0.113.7,10.0.0.0/8`), с которых токен принимается |
| `--expires-days` | необязательный срок действия в днях |

### Права (scopes)

| Право | Что разрешает |
|---|---|
| `campaigns:read` | список кампаний и их полные настройки (включая API-ключ кампании и ключи постбэков) |
| `campaigns:write` | создание, правка, переименование, клонирование, удаление кампаний; сохранённые таблицы статистики |
| `stats:read` | статистика, дашборд, логи кликов |
| `settings:read` | общие настройки: trafficback, часовой пояс, раскладки таблиц |
| `settings:write` | изменение общих настроек |
| `files:read` | список и чтение файлов лендингов и Safe Page |
| `files:write` | загрузка, правка и удаление файлов. **Загруженный PHP исполняется трекером — это право равно доступу к серверу** |
| `system:read` | статус системы, логи, список бэкапов, сводка по базе, журнал API |
| `system:write` | системные настройки, создание/восстановление/удаление бэкапов, удаление статистики, сжатие базы |
| `*` | всё перечисленное |

Право на запись включает чтение той же области. Выдавайте токену минимум необходимого: боту для отчётов достаточно `stats:read`.

## Формат запросов и ответов

- Базовый адрес: `https://<домен трекера>/api/v1`.
- Заголовок авторизации: `Authorization: Bearer gtds_...` (или `X-Api-Key: gtds_...`). В адресе запроса токен не принимается.
- Тело запроса — JSON с заголовком `Content-Type: application/json`.
- Успешный ответ: `{"data": ..., "meta": {...}}`. Ошибка: `{"error": {"code", "message", "details"}, "requestId": "..."}`.
- `requestId` дублируется в заголовке `X-Request-Id` и попадает в журнал — по нему находится запись на сервере.

| Код | Когда |
|---|---|
| `200`, `201`, `204` | успех (204 — без тела) |
| `400` | некорректный JSON или адрес |
| `401` | нет токена, токен неверен, отозван или истёк |
| `403` | у токена нет нужного права (`insufficient_scope`), адрес не разрешён (`ip_not_allowed`) или запрос не по HTTPS (`https_required`) |
| `404` | объекта или вызова не существует |
| `409` | конфликт: имя занято, устаревшая ревизия настроек, операция уже идёт |
| `413` | тело или файл больше лимита |
| `422` | ошибка в данных; `details.field` называет поле |
| `429` | превышен лимит запросов или слишком много неудачных авторизаций; смотрите `Retry-After` |

Периоды во всех отчётах задаются параметрами `from`, `to` (включительно) и необязательным `timezone`. Границы принимаются как дата `2026-11-30` (целые сутки в указанном часовом поясе), как дата-время ISO 8601 или как Unix-время. Без параметров берётся сегодняшний день в часовом поясе кампании.

Быстрая проверка:

```bash
export GTDS=https://tracker.example.com/api/v1
export TOKEN=gtds_...
curl -H "Authorization: Bearer $TOKEN" $GTDS/ping
curl -H "Authorization: Bearer $TOKEN" $GTDS/auth/token      # что это за токен и какие у него права
```

## Кампании

| Вызов | Действие |
|---|---|
| `GET /campaigns` | список: id, название, alias, домены |
| `POST /campaigns` | создать (`name`, необязательный `settings`) |
| `GET /campaigns/{id}` | кампания с полными настройками |
| `PATCH /campaigns/{id}` | переименовать и/или изменить настройки |
| `DELETE /campaigns/{id}` | удалить вместе с кликами и конверсиями |
| `POST /campaigns/{id}/clone` | клонировать (`name`); клон получает новый alias и новый API-ключ, домены не копируются |
| `GET /campaigns/{id}/conversion-statuses` | каталог статусов конверсий: aliases, `per_click`, правило повтора |
| `POST /campaigns/{id}/conversion-statuses` | добавить статус (`name`, `aliases`, `per_click`, `repeat`) |
| `PATCH /campaigns/{id}/conversion-statuses/{status}` | изменить `aliases`, `per_click`, `repeat` (имя не меняется) |
| `DELETE /campaigns/{id}/conversion-statuses/{status}` | удалить свой статус |
| `GET /campaigns/{id}/conversion-statuses/{status}/usage` | где используется статус конверсии |

### Как работает изменение настроек

В `settings` передаётся **только то, что меняется**. Правило слияния такое же, как у редактора в админке:

- объекты объединяются по ключам — непереданные поля сохраняют значение;
- **массивы заменяются целиком** — `domains`, `black.flows`, `postback.s2s`, `conversions.statuses` нужно присылать полностью.

Структуру настроек удобнее всего взять из `GET /campaigns/{id}`. Разделы: `domains`, `alias`, `apikey`, `saveuserflow`, `uniqueness`, `white` (Safe Page и фильтры), `black` (flows, шаги, JS-проверки), `scripts`, `events`, `conversions`, `postback`, `statistics`.

```bash
# домены и уникальность
curl -X PATCH $GTDS/campaigns/5 -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -d '{
  "name": "Лето 2026",
  "settings": {
    "domains": ["shop.example.com", "*.promo.example.com"],
    "uniqueness": {"enabled": true, "ttl_hours": 48}
  }
}'

# воронка: один шаг с двумя офферами 75/25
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

Что проверяется при сохранении:

- неизвестные разделы настроек отклоняются;
- домены и alias — формат и пересечения с другими кампаниями (`domain_rejected`);
- уникальность, события, статусы конверсий, постбэки, шаги воронок и MVT-тесты — теми же правилами, что в админке (например, нельзя удалить встроенный статус или сослаться в постбэке на несуществующий);
- папки лендингов в шагах потоков и папки Safe Page должны быть уже загружены — иначе поток вёл бы в никуда;
- в конце настройки пробно загружаются моделью трекера: если он не смог бы их прочитать, изменение не сохраняется.

Отклонённый запрос ничего не меняет. Если `POST /campaigns` с `settings` не прошёл проверку, кампания не создаётся.

В разделе `statistics` через `PATCH` меняется только `timezone`. Сохранённые таблицы и раскладки колонок правятся отдельными вызовами — см. ниже.

## Статистика

| Вызов | Действие |
|---|---|
| `POST /campaigns/{id}/statistics/query` | произвольный отчёт: любые метрики, группировки, фильтры |
| `GET /campaigns/{id}/report-fields` | какие метрики и группировки доступны этой кампании |
| `GET /statistics/campaigns` | дашборд: итоги по каждой кампании за период |
| `GET /campaigns/{id}/statistics/tables` | сохранённые таблицы отчётов |
| `POST /campaigns/{id}/statistics/tables` | сохранить новую таблицу |
| `PUT /campaigns/{id}/statistics/tables/{name}` | заменить (и при желании переименовать) таблицу |
| `DELETE /campaigns/{id}/statistics/tables/{name}` | удалить таблицу |
| `GET /campaigns/{id}/statistics/tables/{name}/data` | построить сохранённую таблицу за период |
| `POST /campaigns/{id}/statistics/tables/{name}/share` | скопировать таблицу в другие кампании (`targetCampaignIds`) |
| `GET /meta/report-fields` | общий справочник полей, фильтров и операторов |

### Произвольный отчёт

```bash
curl -X POST $GTDS/campaigns/5/statistics/query -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -d '{
  "from": "2026-11-01", "to": "2026-11-30", "timezone": "Europe/Moscow",
  "columns": ["clicks", "uniques", "conversion", "revenue", "costs", "profit", "roi",
    {"field": "custom.rpc", "custom": true, "title": "Доход на клик", "formula": "revenue/clicks", "decimals": 3},
    {"field": "status.deps", "status_metric": true, "title": "Депозиты", "status": "Purchase", "calculation": "count"}],
  "groupBy": ["date", "country"],
  "filters": {"condition": "AND", "rules": [
    {"field": "country", "operator": "in", "value": ["US", "DE"]},
    {"field": "param.utm_source", "operator": "=", "value": "fb"},
    {"field": "os", "operator": "!=", "value": "Windows"}]},
  "orderBy": [{"field": "clicks", "dir": "desc"}]
}'
```

Ответ — дерево по уровням группировки и общие итоги:

```json
{"data": {
  "rows": [
    {"group": "2026-11-28", "clicks": 97, "revenue": 50.0, "children": [
      {"group": "US", "clicks": 60, "revenue": 50.0},
      {"group": "DE", "clicks": 37, "revenue": 0.0}]}],
  "totals": {"clicks": 400, "revenue": 500.0}},
 "meta": {"from": 1795824000, "to": 1796169599, "timezone": "Europe/Moscow", "groupBy": ["date", "country"]}}
```

- **Метрики** (`columns`): встроенные — `clicks`, `uniques`, `flow_uniques`, `uniques_ratio`, `conversion`, `cra`, `purchase`, `hold`, `reject`, `trash`, `revenue`, `costs`, `profit`, `roi`, `epc`, `uepc`, `cpc`, `ucpc`, `cpa`, `ec`; метрики событий кампании (`event.scroll_50.count`, `performance.lcp.p75` и т. п.); свои формулы (`custom: true`) и счётчики статусов (`status_metric: true`).
- **Группировки** (`groupBy`, до 6 уровней): `date`, `country`, `isp`, `lang`, `os`, `osver`, `device`, `brand`, `model`, `client`, `clientver`, `flow`, `step`, `landing`, любой параметр клика как `param.<имя>`, а также `mvt` вместе с объектом `mvt` (flow, step, landing, tests).
- **Фильтры** (`filters`): список условий, объединённых одним `AND` или `OR`. Операторы: `=`, `!=`, `in`, `not_in`, `is_null`, `is_not_null`. Поля — колонки клика или `param.<имя>`.

Неизвестная метрика, группировка, поле фильтра или оператор — это ошибка `422`, а не «проигнорировано»: отчёт без применённого фильтра вы не получите незаметно.

## Логи кликов

| Вызов | Действие |
|---|---|
| `GET /campaigns/{id}/clicks` | клики кампании; `view` = `allowed` (по умолчанию), `blocked`, `leads` |
| `GET /trafficback/clicks` | запросы, не попавшие ни в одну кампанию |
| `GET /clicks/{clickId}` | один клик по его clickid |
| `GET /campaigns/{id}/click-layouts` | раскладки колонок и фильтры по умолчанию, которые использует админка |
| `PUT /campaigns/{id}/click-layouts/{view}` | задать раскладку (`columns`, `filters`) |

Параметры списков: `from`, `to`, `timezone`, `page`, `size` (до 5000, по умолчанию 100), `sort` (колонка или `param.<имя>`), `dir` (`asc`/`desc`), `search` (подстрока userid или clickid; только `allowed` и `leads`), `filters` (тот же объект фильтров, JSON в параметре запроса).

```bash
curl -G $GTDS/campaigns/5/clicks -H "Authorization: Bearer $TOKEN" \
  --data-urlencode 'view=leads' --data-urlencode 'from=2026-11-01' --data-urlencode 'to=2026-11-30' \
  --data-urlencode 'size=500' --data-urlencode 'sort=time' --data-urlencode 'dir=asc' \
  --data-urlencode 'filters={"rules":[{"field":"status","operator":"=","value":"Purchase"}]}'
```

В `meta` приходят `page`, `size` и `lastPage`. Параметры URL, пришедшие с кликом, лежат в поле `params` каждой записи.

## Настройки

| Вызов | Действие |
|---|---|
| `GET /settings/common` | trafficback URL, часовой пояс статистики, раскладки дашборда и таблицы trafficback |
| `PATCH /settings/common` | изменить `trafficBackUrl`, `timezone`, `layouts.dashboard`, `layouts.trafficback` |
| `GET /settings/system` | системные настройки и их `revision` |
| `PUT /settings/system` | изменить системные настройки |

Системные настройки сохраняются с защитой от одновременной правки: в запросе передаётся `revision` из последнего `GET`; если настройки успели измениться, придёт `409 revision_conflict` с актуальной ревизией.

```bash
curl -X PUT $GTDS/settings/system -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"revision": 7, "settings": {"debug": false, "logRetentionDays": 14}}'
```

Пароль админки (`adminPassword`) только записывается: в ответах он всегда пустой, а пустое значение при сохранении оставляет текущий пароль.

## Файлы лендингов и Safe Page

`{type}` — `landings` (лендинги и прелендинги) или `whites` (Safe Page).

| Вызов | Действие |
|---|---|
| `GET /files/{type}` | список папок |
| `POST /files/{type}` | загрузить ZIP новой папкой (`multipart/form-data`: `folder`, `archive`) |
| `GET /files/{type}/{folder}` | дерево файлов |
| `DELETE /files/{type}/{folder}` | удалить папку |
| `GET /files/{type}/{folder}/file?path=...` | прочитать файл |
| `PUT /files/{type}/{folder}/file?path=...` | создать или заменить файл (`content`, `encoding`: `utf-8` или `base64`) |
| `DELETE /files/{type}/{folder}/file?path=...` | удалить файл или каталог |
| `POST /files/{type}/{folder}/move` | переименовать или переместить (`from`, `to`) |
| `POST /files/{type}/{folder}/directories` | создать каталог (`path`) |

```bash
curl -X POST $GTDS/files/landings -H "Authorization: Bearer $TOKEN" -F folder=promo1 -F archive=@promo1.zip
```

Требования к архиву те же, что в админке: `index.php` или `index.html` в корне либо внутри единственной папки верхнего уровня. Дополнительно API отклоняет архивы с путями вида `../`, с символическими ссылками и архивы, которые распаковываются больше лимита; скрытые файлы и `__MACOSX` пропускаются. Архив сначала распаковывается во временную папку и появляется на месте только целиком.

Пути в `path` — относительные, через `/`. Запрещены `..`, абсолютные пути и имена, начинающиеся с точки (`.htaccess`, `.user.ini`). Символические ссылки, ведущие за пределы папки, не открываются.

## Система: статус, логи, бэкапы, очистка базы

| Вызов | Действие |
|---|---|
| `GET /system/status` | версии, свободное место, размеры базы, кэша и логов |
| `GET /system/logs` | серверный лог или лог постбэков (`view=postbacks`), фильтры `levels`, `sources`, `search`, постранично через `cursor` |
| `GET /system/audit` | журнал API: все изменяющие вызовы и отклонённые авторизации |
| `GET /system/domain-check?domain=...` | смотрит ли домен на этот сервер |
| `GET /system/backups` | список бэкапов |
| `POST /system/backups` | создать бэкап (`mode`: `full` или `quick` — без базы кликов) |
| `DELETE /system/backups/{backupId}` | удалить бэкап |
| `POST /system/backups/{backupId}/restore` | восстановить систему из бэкапа (нужно `"confirmation": "RESTORE"`) |
| `GET /system/backups/operations/{operationId}` | ход операции |
| `GET /system/database` | сколько статистики хранится по кампаниям, размер базы |
| `POST /system/database/cleanup/preview` | шаг 1 удаления статистики: что будет удалено |
| `POST /system/database/cleanup` | шаг 2: запустить удаление |
| `POST /system/database/jobs/{jobId}/batch` | удалить очередную порцию |
| `POST /system/database/jobs/{jobId}/cancel` | остановить |
| `POST /system/database/compact` | сжать файл базы |
| `GET /system/database/jobs/current` | текущая задача этого токена |

### Удаление статистики

Удаление необратимо, поэтому оно двухшаговое, как в админке:

```bash
SEL='"campaignIds":[5],"includeTrafficback":false,"from":"2026-01-01","to":"2026-06-30"'

# 1. предпросмотр: сколько записей попадёт под удаление + одноразовый previewToken на 10 минут
curl -X POST $GTDS/system/database/cleanup/preview -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -d "{$SEL}"

# 2. запуск — с тем же выбором, токеном предпросмотра и подтверждением
curl -X POST $GTDS/system/database/cleanup -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d "{$SEL,\"previewToken\":\"...\",\"confirmation\":\"DELETE\"}"

# 3. повторять, пока status = "deleting"
curl -X POST $GTDS/system/database/jobs/<jobId>/batch -H "Authorization: Bearer $TOKEN"

# 4. когда status = "ready_to_compact" — вернуть место на диске
curl -X POST $GTDS/system/database/compact -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' -d '{"jobId":"<jobId>"}'
```

Токен предпросмотра привязан к точному выбору кампаний и дат: если между шагами что-то изменить, запуск будет отклонён (`409 preview_mismatch`).

## Безопасность

- **Выключен по умолчанию.** Без выпущенных токенов модуль отвечает `404`.
- **Токены** — 256 бит случайности; на сервере хранится только хеш. Выпуск и отзыв — только из консоли сервера. Можно ограничить токен правами, адресами и сроком действия.
- **Код трекера не загружается до проверки токена.** Неавторизованный запрос работает только с самим модулем.
- **Только HTTPS.** Запрос по HTTP принимается лишь с локальных и частных адресов. Токен в адресе запроса не принимается (он бы осел в логах).
- **Лимиты.** 300 запросов в минуту на токен; 10 неудачных авторизаций с одного адреса за 5 минут блокируют дальнейшие *неудачные* попытки (`429`). Запрос с верным токеном блокировка не задевает — иначе посторонний за тем же NAT или прокси мог бы отключить вам API.
- **Журнал.** Каждый изменяющий вызов (в том числе отклонённый из-за нехватки прав) и каждая неудачная авторизация записываются: время, токен, адрес, метод, путь, код ответа. Тела запросов и сами токены не записываются. Срок хранения — 90 дней.
- **Данные проверяются строго.** Лишние поля, неизвестные фильтры и колонки — ошибка. Значения фильтров передаются в SQL только параметрами.
- **Файлы.** Выход за пределы папки лендинга невозможен: проверяются сегменты пути и итоговый путь после раскрытия символических ссылок.
- **Ошибки.** Клиент видит код и понятное сообщение; подробности внутренних сбоев пишутся только в серверный лог с `requestId`.
- **Хранилище токенов** — файл `tmp/mgmtapi.db`. Каталог `tmp/` не отдаётся по HTTP и не входит в бэкапы и обновления, поэтому восстановление старого бэкапа не «оживит» отозванный токен. При переносе на другой сервер токены нужно выпустить заново.
- **CORS** не включён: из браузера со стороннего сайта API не вызывается. Он предназначен для серверных клиентов.

Рекомендации: отдельный токен на каждую интеграцию, минимальные права, `--ips` и `--expires-days` для токенов с `files:write`, `system:write` и `*`.

## Конфигурация модуля

Значения по умолчанию — в `api/v1/config.php`. Чтобы изменить их, создайте рядом `config.local.php` (он не отслеживается Git и не перезаписывается обновлениями) и верните только нужные ключи:

```php
<?php
return [
    'allowedHosts' => ['tracker.example.com'],      // отвечать только на этом домене
    'trustedProxies' => ['172.18.0.1'],             // прокси, чьим заголовкам с адресом клиента можно верить
    'rateLimit' => ['requestsPerMinute' => 600],
];
```

| Ключ | По умолчанию | Назначение |
|---|---|---|
| `enabled` | `true` | главный выключатель; `false` — всегда `404` |
| `requireHttps` | `true` | принимать с внешних адресов только HTTPS |
| `allowedHosts` | `[]` | домены, на которых API отвечает; пусто — на любом домене трекера |
| `trustedProxies` | `[]` | адреса или подсети обратных прокси (Cloudflare Tunnel, балансировщик). Только от них принимаются `CF-Connecting-IP` и `X-Forwarded-For` |
| `rateLimit.requestsPerMinute` | `300` | лимит на токен |
| `rateLimit.authFailures` / `authFailureWindow` | `10` / `300` | порог и окно блокировки неудачных авторизаций |
| `maxBodyBytes` | 2 МБ | предел тела JSON-запроса |
| `upload.maxArchiveBytes` / `maxExtractedBytes` / `maxEntries` | 100 МБ / 500 МБ / 20000 | пределы загружаемого архива |
| `maxFileBytes` | 5 МБ | предел одного файла при чтении и записи |
| `auditRetentionDays` | `90` | срок хранения журнала |

**Если трекер стоит за прокси** (Cloudflare Tunnel, Docker с пробросом порта), обязательно укажите его адрес в `trustedProxies`. Иначе все клиенты будут выглядеть как один адрес прокси, и привязка токенов к IP работать не будет.

## Чего в API нет

- **Выпуск токенов** — только из консоли (см. [Токены и права](#токены-и-права)).
- **Приём трафика и конверсий** — это отдельные публичные адреса, см. [API и endpoints](api-and-endpoints.md).

## Для разработчиков: связь с админкой

Модуль использует функции двух файлов админки — `campeditor.php` и `clmnseditor.php`. Чтобы их можно было подключать как библиотеку, обработчик запроса в каждом из них обёрнут в функцию (`campeditor_handle_request`, `clmnseditor_handle_request`) и вызывается только при прямом обращении к файлу.

Если при доработке админки вернуть код обработчика на верхний уровень файла, API не станет выполнять его вслепую: каждый запрос получит `503` с сообщением, какой файл несовместим. Остальной трекер и админка при этом работают как обычно.
