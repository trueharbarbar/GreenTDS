[English version](README.en.md)

# GreenTDS

GreenTDS — TDS для маршрутизации трафика по правилам кампаний. Проект включает движок фильтрации и распределения трафика, SQLite-хранилище, админ-панель, статистику, click logs, postback-обработку и несколько режимов интеграции.

## Что это за продукт

Система принимает входящий трафик и для каждого запроса решает, что нужно отдать пользователю:

- Safe Page для нежелательного или отфильтрованного трафика
- offer funnel для целевого трафика
- trafficback, если кампания не найдена или не подходит

Ключевые возможности:

- кампании с привязкой по доменам
- Safe Page и offer-funnel логика
- multi-step funnels и flows
- equal, weighted и Thompson Sampling distribution
- JS bot detection
- S2S postbacks
- статистика, custom tables и click views
- JS Connect и PHP Connect

## Быстрый старт

### Автоустановка на VPS

Для чистого Debian/Ubuntu VPS можно использовать автоустановщик:

```bash
git clone https://github.com/trueharbarbar/GreenTDS.git
sudo bash GreenTDS/code/install.sh
```

Репозиторий приватный: перед `git clone` войдите в GitHub на сервере (`gh auth login`) или используйте персональный токен доступа.

Скрипт спросит домен, проверит DNS-привязку к VPS, поставит nginx/PHP/HTTPS, C-расширение MMDB и скачает геобазы из `sapics/ip-location-db`.

Автоустановщик предназначен для чистого VPS без панели управления хостингом. Если обнаружена FastPanel, Plesk, cPanel/WHM, DirectAdmin, HestiaCP, VestaCP, aaPanel, ISPmanager, CyberPanel или CloudPanel, скрипт остановится до изменения конфигурации сервера. Для такого сервера используйте отдельную инструкцию [Установка через панели управления](docs/ru/hosting-panels.md).

Чтобы добавить к уже установленному инстансу несколько новых доменов:

```bash
sudo bash GreenTDS/code/install.sh --add-domain
```

Домены можно вводить через запятую: `tds1.example.com,tds2.example.com`.

Подробнее: [Установка на VPS](docs/ru/installation.md).

### Ручная установка

1. Скопируйте содержимое каталога `code/` в document root сайта.
2. Откройте `settings.php` и задайте как минимум:
   - `adminPassword`
   - `dbConnection`
   - `debug` (`false` для production)
   - `adminDomain` при необходимости
   - `adminIp` при необходимости: один или несколько IP через запятую
3. Убедитесь, что PHP может писать в:
   - `db/`
   - `logs/`
   - `caching/`
4. Откройте `/admin/`.
5. Создайте кампанию, добавьте домены, настройте Safe Page и Flows, сохраните.

### Запуск в Docker

```bash
git clone https://github.com/trueharbarbar/GreenTDS.git
cd GreenTDS
docker compose up -d --build
docker compose logs php        # здесь показан сгенерированный пароль админки
```

При первом запуске контейнер сам создаёт рабочие каталоги, генерирует пароль админки (он также сохраняется в `code/tmp/admin-credentials.txt`) и скачивает геобазы; дальше он раз в час обновляет курсы валют и раз в месяц — геобазы. Свой пароль можно задать заранее: `GREENTDS_ADMIN_PASSWORD=... docker compose up -d --build`.

Трекер слушает `127.0.0.1:2777`; домен и HTTPS подключаются перед ним — обратным прокси или туннелем. Админка открывается по адресу `/admin/`.

### Обновление

Встроенного обновления нет — установка обновляется из этого репозитория. В Docker код подключён из каталога репозитория, поэтому достаточно `git pull` (и `docker compose up -d --build`, если менялись файлы в `docker/`). На VPS выполните `git pull` и запустите `sudo bash GreenTDS/code/install.sh --update`: скрипт спросит каталог установки и обновит файлы приложения, не трогая базу, настройки, пароль, геобазы и загруженные лендинги.

## Основные точки входа

- `code/index.php` — основной runtime entry point
- `code/js/index.php` — JS Connect
- `code/api/phpconnect.php` — PHP Connect API
- `code/api/postback.php` — входящие постбэки
- `code/api/v1/` — Management API: удалённое управление трекером по токенам ([документация](docs/ru/management-api.md), [справочник вызовов](docs/ru/api-reference.md))
- `code/send.php` — отправка лид-форм
- `code/next.php` — переходы по шагам воронки
- `code/admin/` — админ-панель

## Структура репозитория

- `code/` — самостоятельный дистрибутив GreenTDS; для развёртывания нужен только этот каталог;
- `docs/` — пользовательская документация RU/EN, скриншоты и OpenAPI;
- `tests/` — engine, application, browser/load tests и диагностические инструменты;
- `temp/` — локальные временные и IDE-файлы, которые не входят в дистрибутив.

## Где читать полную документацию

Полная двуязычная документация находится в репозитории:

- [Русская документация](docs/ru/index.md)
- [English documentation](docs/en/index.md)

Рекомендуемый порядок чтения:

1. [Обзор продукта](docs/ru/overview.md)
2. [Как это работает](docs/ru/how-it-works.md)
3. [Вход в админку](docs/ru/admin-login.md)
4. [Кампании и настройки](docs/ru/campaign-settings.md)
5. [Статистика](docs/ru/statistics.md)
