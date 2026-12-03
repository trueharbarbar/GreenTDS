<?php

/**
 * Fixed texts for the generated API reference (docs/<lang>/api-reference.md).
 * The English wording of calls and parameters comes from code/api/v1/openapi.json;
 * the Russian one lives here. A test checks that every call is translated.
 */
return [
    'en' => [
        'labels' => [
            'title' => 'Management API — endpoint reference',
            'generated' => '> Generated from `code/api/v1/openapi.json` by `php tests/tools/build_api_reference.php`. Do not edit by hand.',
            'intro' => <<<'MD'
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
            MD,
            'contents' => 'Contents',
            'sections' => [
                'general' => 'General', 'campaigns' => 'Campaigns', 'statistics' => 'Statistics', 'clicks' => 'Click logs',
                'settings' => 'Settings', 'files' => 'Landing and Safe Page files', 'system' => 'System',
            ],
            'call' => 'Call', 'action' => 'What it does', 'scope' => 'Scope', 'anyToken' => 'any valid token',
            'parameter' => 'Parameter', 'where' => 'In', 'type' => 'Type', 'description' => 'Description',
            'in' => ['path' => 'path', 'query' => 'query'],
            'required' => 'Required.', 'default' => 'Default',
            'request' => 'Request', 'response' => 'Response', 'noBody' => 'no body',
        ],
        'operations' => [],
        'parameters' => [],
    ],
    'ru' => [
        'labels' => [
            'title' => 'Management API — справочник вызовов',
            'generated' => '> Сгенерировано из `code/api/v1/openapi.json` командой `php tests/tools/build_api_reference.php`. Вручную не править.',
            'intro' => <<<'MD'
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
            MD,
            'contents' => 'Содержание',
            'sections' => [
                'general' => 'Общее', 'campaigns' => 'Кампании', 'statistics' => 'Статистика', 'clicks' => 'Логи кликов',
                'settings' => 'Настройки', 'files' => 'Файлы лендингов и Safe Page', 'system' => 'Система',
            ],
            'call' => 'Вызов', 'action' => 'Что делает', 'scope' => 'Право', 'anyToken' => 'любой действующий токен',
            'parameter' => 'Параметр', 'where' => 'Где', 'type' => 'Тип', 'description' => 'Описание',
            'in' => ['path' => 'путь', 'query' => 'запрос'],
            'required' => 'Обязательный.', 'default' => 'По умолчанию',
            'request' => 'Запрос', 'response' => 'Ответ', 'noBody' => 'без тела',
        ],
        'operations' => [
            'GET /ping' => ['summary' => 'Проверка, что API работает'],
            'GET /auth/token' => ['summary' => 'Сведения о токене, которым сделан запрос'],
            'GET /auth/scopes' => ['summary' => 'Список всех прав с описаниями'],
            'GET /meta/report-fields' => ['summary' => 'Колонки, группировки, поля фильтров и операторы, которые принимают отчёты и логи кликов'],
            'GET /campaigns' => ['summary' => 'Список кампаний'],
            'POST /campaigns' => ['summary' => 'Создать кампанию', 'description' => 'Создаёт кампанию с настройками по умолчанию и, если передан `settings`, применяет его так же, как PATCH. Если настройки отклонены, кампания не создаётся.'],
            'GET /campaigns/{id}' => ['summary' => 'Кампания с полными настройками'],
            'PATCH /campaigns/{id}' => ['summary' => 'Переименовать кампанию и/или изменить её настройки', 'description' => '`settings` — частичный объект, который вливается в сохранённые настройки: объекты объединяются по ключам, **массивы заменяются целиком** (присылайте полные `black.flows`, `domains`, `postback.s2s` и т. д.). Действуют те же проверки, что в редакторе админки. В `statistics` меняется только `timezone`; у сохранённых таблиц и раскладок свои вызовы.'],
            'DELETE /campaigns/{id}' => ['summary' => 'Удалить кампанию вместе с её кликами и конверсиями'],
            'POST /campaigns/{id}/clone' => ['summary' => 'Клонировать кампанию', 'description' => 'Клон создаётся без доменов, с новым alias и новым API-ключом.'],
            'GET /campaigns/{id}/postback-guide' => ['summary' => 'Как слать постбэки в кампанию: адреса, параметры, статусы, коды ответов', 'description' => 'Начинайте отсюда перед подключением партнёрки. Постбэки идут не в этот API, а в сам трекер (`/api/postback.php`). Ответ содержит адрес постбэка, готовый адрес для каждого статуса (статусы повтора ставятся сами, адреса у них нет), короткие адреса `/join` и `/fund` с их фиксированными статусами и значение каждого кода ответа. Заглушки `{..._macro}` заменяются макросами партнёрки.'],
            'GET /campaigns/{id}/conversion-statuses' => ['summary' => 'Каталог статусов конверсий кампании'],
            'POST /campaigns/{id}/conversion-statuses' => ['summary' => 'Добавить свой статус конверсии', 'description' => 'Добавляет обычный статус (например, DepAttempt — попытка депозита) или статус повтора (например, Dep2 — второй Dep одного клика). `repeat.of` — базовый статус, `repeat.number` — какой по счёту (от 2), `repeat.and_later: true` — этот же статус и для всех следующих без своего правила. `per_click` — сколько конверсий этого статуса допускает один клик: `once` — одна, повтор отклоняется (`status_limit`); `paid_repeats` (по умолчанию) — повтор только с выплатой и новым transaction ID; `unlimited` — каждая, даже без выплаты (повтор того же transaction ID всё равно отклоняется). Проверки те же, что в редакторе админки; занятое имя — `409`.'],
            'PATCH /campaigns/{id}/conversion-statuses/{status}' => ['summary' => 'Изменить aliases и/или правило повтора статуса', 'description' => 'Имя статуса не меняется. `repeat: null` снимает правило, `per_click` меняет число конверсий на клик. У встроенных статусов меняются только `aliases`.'],
            'DELETE /campaigns/{id}/conversion-statuses/{status}' => ['summary' => 'Удалить свой статус конверсии', 'description' => 'Встроенные статусы и базовый статус, у которого ещё есть статусы повтора, не удаляются (`422`, статусы повтора — в `details.statuses`). История конверсий и снимки кликов сохраняют имя; новые postbacks с ним отклоняются как неизвестные. Перед удалением проверьте `GET …/usage`.'],
            'GET /campaigns/{id}/conversion-statuses/{status}/usage' => ['summary' => 'Где используется статус конверсии'],
            'GET /campaigns/{id}/report-fields' => ['summary' => 'Колонки статистики, доступные этой кампании'],
            'GET /statistics/campaigns' => ['summary' => 'Дашборд: итоги по каждой кампании за период'],
            'POST /campaigns/{id}/statistics/query' => ['summary' => 'Произвольный отчёт', 'description' => 'Любое сочетание метрик, уровней группировки и фильтров. Только чтение, хотя это POST.'],
            'GET /campaigns/{id}/statistics/tables' => ['summary' => 'Сохранённые таблицы отчётов'],
            'POST /campaigns/{id}/statistics/tables' => ['summary' => 'Сохранить новую таблицу отчёта'],
            'PUT /campaigns/{id}/statistics/tables/{name}' => ['summary' => 'Заменить (и при желании переименовать) сохранённую таблицу'],
            'DELETE /campaigns/{id}/statistics/tables/{name}' => ['summary' => 'Удалить сохранённую таблицу'],
            'GET /campaigns/{id}/statistics/tables/{name}/data' => ['summary' => 'Построить сохранённую таблицу за период'],
            'POST /campaigns/{id}/statistics/tables/{name}/share' => ['summary' => 'Скопировать сохранённую таблицу в другие кампании'],
            'GET /campaigns/{id}/clicks' => ['summary' => 'Лог кликов кампании'],
            'GET /trafficback/clicks' => ['summary' => 'Лог trafficback (запросы, не попавшие ни в одну кампанию)'],
            'GET /clicks/{clickId}' => ['summary' => 'Один клик по его clickid'],
            'GET /campaigns/{id}/click-layouts' => ['summary' => 'Раскладки колонок и фильтры по умолчанию, которые админка использует для таблиц кликов'],
            'PUT /campaigns/{id}/click-layouts/{view}' => ['summary' => 'Задать раскладку одной таблицы кликов в админке'],
            'GET /settings/common' => ['summary' => 'Общие настройки: trafficback URL, часовой пояс, общие раскладки'],
            'PATCH /settings/common' => ['summary' => 'Изменить общие настройки'],
            'GET /settings/system' => ['summary' => 'Системные настройки и их ревизия', 'description' => '`adminPassword` только записывается и всегда возвращается пустым.'],
            'PUT /settings/system' => ['summary' => 'Изменить системные настройки'],
            'GET /files/{type}' => ['summary' => 'Список папок'],
            'POST /files/{type}' => ['summary' => 'Загрузить ZIP-архив новой папкой', 'description' => 'В архиве должен быть index.php или index.html в корне либо внутри единственной папки верхнего уровня. Архивы с небезопасными путями или символическими ссылками отклоняются; скрытые файлы пропускаются.'],
            'GET /files/{type}/{folder}' => ['summary' => 'Дерево файлов папки'],
            'DELETE /files/{type}/{folder}' => ['summary' => 'Удалить папку'],
            'GET /files/{type}/{folder}/file' => ['summary' => 'Прочитать файл'],
            'PUT /files/{type}/{folder}/file' => ['summary' => 'Создать или заменить файл', 'description' => 'Отвечает `201`, если файл создан, и `200`, если заменён существующий.'],
            'DELETE /files/{type}/{folder}/file' => ['summary' => 'Удалить файл или каталог'],
            'POST /files/{type}/{folder}/move' => ['summary' => 'Переименовать или переместить файл или каталог внутри папки'],
            'POST /files/{type}/{folder}/directories' => ['summary' => 'Создать каталог'],
            'GET /system/status' => ['summary' => 'Версии, диск, размеры базы, кэша и логов'],
            'GET /system/logs' => ['summary' => 'Серверный лог или лог постбэков, сначала новые'],
            'GET /system/audit' => ['summary' => 'Журнал API: изменяющие вызовы и отклонённые авторизации'],
            'GET /system/domain-check' => ['summary' => 'Проверить, направлен ли домен на этот сервер'],
            'GET /system/backups' => ['summary' => 'Список бэкапов и последняя операция с ними'],
            'POST /system/backups' => ['summary' => 'Создать бэкап', 'description' => '`quick` не включает базу кликов. Вызов возвращается, когда бэкап готов; чтобы следить за ходом из другого соединения, передайте свой `operationId`.'],
            'GET /system/backups/operations/{operationId}' => ['summary' => 'Ход операции создания или восстановления бэкапа'],
            'DELETE /system/backups/{backupId}' => ['summary' => 'Удалить бэкап'],
            'POST /system/backups/{backupId}/restore' => ['summary' => 'Восстановить всю систему из бэкапа', 'description' => 'Заменяет код, настройки и (для полных бэкапов) базу. Сначала создаётся страховочный бэкап текущего состояния. Токены API в бэкапы не входят и не затрагиваются.'],
            'GET /system/database' => ['summary' => 'Объём сохранённой статистики по кампаниям и размер базы'],
            'POST /system/database/cleanup/preview' => ['summary' => 'Шаг 1 удаления статистики: предпросмотр выбора', 'description' => 'Возвращает, что будет удалено, и `previewToken`, действующий 10 минут и только для этого же выбора.'],
            'POST /system/database/cleanup' => ['summary' => 'Шаг 2: запустить необратимое удаление', 'description' => 'Затем вызывайте `/system/database/jobs/{jobId}/batch`, пока статус не станет `ready_to_compact`, и завершите вызовом `/system/database/compact`.'],
            'GET /system/database/jobs/current' => ['summary' => 'Задача очистки или сжатия, принадлежащая этому токену'],
            'POST /system/database/jobs/{jobId}/batch' => ['summary' => 'Удалить очередную порцию в задаче очистки'],
            'POST /system/database/jobs/{jobId}/cancel' => ['summary' => 'Остановить задачу очистки'],
            'POST /system/database/compact' => ['summary' => 'Сжать файл базы'],
        ],
        'parameters' => [
            'A click column or param.<name>.' => 'Колонка клика или param.<имя>.',
            'Campaign id.' => 'Идентификатор кампании.',
            'Comma-separated metrics. Default: the dashboard layout.' => 'Метрики через запятую. По умолчанию — раскладка дашборда.',
            'Comma-separated: trace, info, warning, error.' => 'Через запятую: trace, info, warning, error.',
            'File area: offer landings or safe pages.' => 'Раздел файлов: лендинги офферов или Safe Page.',
            "File path relative to the folder, forward slashes, no '..' and no dot-files." => "Путь к файлу относительно папки, через «/», без '..' и без имён с точки.",
            "IANA timezone for calendar dates. Default: the campaign's (or common) statistics timezone." => 'Часовой пояс IANA для календарных дат. По умолчанию — часовой пояс статистики кампании (или общий).',
            'Period end (inclusive), same formats. Default: today.' => 'Конец периода (включительно), те же форматы. По умолчанию — сегодня.',
            'Period start: YYYY-MM-DD, ISO 8601 date-time or Unix timestamp. Default: today.' => 'Начало периода: ГГГГ-ММ-ДД, дата-время ISO 8601 или Unix-время. По умолчанию — сегодня.',
            'Return entries with an id below this one (meta.nextBefore of the previous page).' => 'Вернуть записи с id меньше этого (meta.nextBefore предыдущей страницы).',
            'Saved statistics table name (URL-encoded).' => 'Название сохранённой таблицы (в URL-кодировке).',
            'Substring of userid or clickid (allowed and leads views).' => 'Подстрока userid или clickid (только виды allowed и leads).',
            'URL-encoded JSON Filters object.' => 'Объект фильтров в виде JSON-строки.',
            'YYYY-MM-DD. Default: today. Range: up to 31 days.' => 'ГГГГ-ММ-ДД. По умолчанию — сегодня. Диапазон — до 31 дня.',
            'Last day, YYYY-MM-DD. Default: same as from.' => 'Последний день, ГГГГ-ММ-ДД. По умолчанию — тот же, что from.',
            'Page number, starting at 1.' => 'Номер страницы, с 1.',
            'Rows per page.' => 'Строк на странице.',
            'Sort direction.' => 'Направление сортировки.',
            'Which log to read.' => 'Какой лог читать.',
            'Comma-separated log sources to include.' => 'Источники записей лога через запятую.',
            'Text to look for.' => 'Искомый текст.',
            'meta.nextCursor of the previous page.' => 'meta.nextCursor предыдущей страницы.',
            'Maximum number of entries to return.' => 'Сколько записей вернуть максимум.',
            'Only entries made with this token.' => 'Только записи этого токена.',
            'Host name to check.' => 'Проверяемый домен.',
            'Recalculate instead of using the 60-second cache.' => 'Пересчитать, не используя 60-секундный кэш.',
            'Conversion status name or alias.' => 'Название или alias статуса конверсии.',
            'Conversion status name (case-insensitive, URL-encoded).' => 'Название статуса конверсии (регистр не важен, в URL-кодировке).',
            'Click id, as passed to offers in {clickid}.' => 'Идентификатор клика — тот, что передаётся офферам в {clickid}.',
            'Folder name.' => 'Название папки.',
            'Click table the layout belongs to.' => 'Таблица кликов, к которой относится раскладка.',
            'Backup id from the backups list.' => 'Идентификатор бэкапа из списка бэкапов.',
            'Operation id you passed when starting the backup or restore.' => 'Идентификатор операции, который вы передали при запуске бэкапа или восстановления.',
            'Job id returned when the cleanup was started.' => 'Идентификатор задачи, полученный при запуске очистки.',
        ],
    ],
];
