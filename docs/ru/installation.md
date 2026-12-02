# Установка на VPS

GreenTDS можно установить на чистый Debian/Ubuntu VPS через `install.sh`. Скрипт ставит nginx, PHP-FPM, HTTPS-сертификат, C-расширение MMDB для быстрого чтения геобаз и закрывает извне приватные файлы: SQLite БД, логи, временные файлы, настройки, MMDB базы и служебные файлы репозитория.

Для автоустановки выбирайте чистый сервер с Debian или Ubuntu без панели управления.

## Короткая команда

```bash
git clone https://github.com/trueharbarbar/GreenTDS.git
sudo bash GreenTDS/code/install.sh
```

Репозиторий приватный: перед `git clone` войдите в GitHub на сервере (`gh auth login`) или используйте персональный токен доступа.

Скрипт спросит основной домен, а в конце покажет адрес админки и сгенерированный пароль администратора (он выводится один раз). До выпуска сертификата он проверит, что DNS домена указывает на публичный IP этого VPS. Если домен ещё не привязан, установка остановится с сообщением, какой IP ожидался и какие IP сейчас резолвятся.

Полный сценарий установки проверен на чистых Ubuntu 22.04 и 24.04. Ошибка `sites-enabled: No such file or directory` на Ubuntu 22.04 означает, как правило, что структуру nginx уже заменила панель управления; актуальный установщик распознаёт распространённые панели и останавливается до изменений.

## Что делает автоустановщик

- ставит nginx, PHP 8.4 FPM/CLI, SQLite, curl, mbstring, zip/xml, APCu и certbot;
- включает APCu для PHP-FPM; DeviceDetector использует его для кэша regex-каталогов, а при недоступном APCu автоматически остаётся на PHP file cache;
- ставит `libmaxminddb` и PECL-расширение `maxminddb`;
- включает `maxminddb` для PHP CLI и FPM и проверяет загрузку расширения;
- скачивает `country.mmdb` и `asn.mmdb` из `sapics/ip-location-db` GitHub Releases в `bases/`;
- настраивает права на `db/`, `logs/`, `clientlogs/`, `tmp/`, `caching/`, `bases/`;
- создаёт nginx-конфиг и выпускает HTTPS-сертификат через certbot.

## Панели управления хостингом

Автоустановщик предназначен для чистого VPS и не должен использоваться поверх FastPanel, Plesk, cPanel/WHM, DirectAdmin, HestiaCP, VestaCP, aaPanel, ISPmanager, CyberPanel или CloudPanel. Такие панели сами управляют виртуальными хостами nginx/Apache, PHP-FPM, SSL-сертификатами и каталогами сайтов. Если поддерживаемая панель обнаружена, `install.sh` остановится до изменения серверной конфигурации.

GreenTDS работает на сервере с панелью, но сайт, PHP, rewrite, права, защиту приватных файлов и SSL нужно настраивать штатными средствами самой панели. Используйте отдельную инструкцию [Установка через панели управления](hosting-panels.md): в ней есть проверенные сценарии для FastPanel, HestiaCP, aaPanel, CloudPanel и CyberPanel, а также рекомендации для Plesk, cPanel/WHM, DirectAdmin, ISPmanager и VestaCP.

## Добавление доменов

Чтобы добавить домены к уже установленному инстансу без создания новой БД:

```bash
sudo bash GreenTDS/code/install.sh --add-domain
```

Скрипт спросит путь к существующей установке GreenTDS и домены через запятую:

```text
tds1.example.com,tds2.example.com,track.example.net
```

Каждый домен будет проверен по DNS, получит отдельный nginx-конфиг и HTTPS-сертификат, но будет указывать на тот же каталог GreenTDS и ту же SQLite базу.

## Обновление установки

Встроенного обновления в админке нет. Чтобы обновить установку до версии репозитория:

```bash
cd GreenTDS && git pull
sudo bash code/install.sh --update
```

Скрипт спросит каталог установки (или возьмёт его из `GREENTDS_APP_DIR`), обновит файлы приложения и админки по её текущему пути и перезапустит PHP-FPM. База, настройки, пароль, геобазы, логи и загруженные лендинги не затрагиваются.

## Переменные окружения

Для автоматизации можно передать значения без интерактивного ввода:

```bash
sudo GREENTDS_DOMAIN=tds.example.com bash GreenTDS/code/install.sh
```

Для batch-добавления доменов:

```bash
sudo GREENTDS_APP_DIR=/var/www/tds.example.com GREENTDS_DOMAINS=tds1.example.com,tds2.example.com bash GreenTDS/code/install.sh --add-domain
```

Поддерживаются переменные:

- `GREENTDS_DOMAIN` — основной домен для полной установки;
- `GREENTDS_DOMAINS` — домены через запятую для `--add-domain`;
- `GREENTDS_APP_DIR` — каталог установки или существующего инстанса;
- `GREENTDS_ADMIN_PASSWORD` — пароль администратора; по умолчанию генерируется и показывается в конце установки;
- `GREENTDS_REPO_ZIP` — URL ZIP-архива репозитория, если нужен нестандартный источник;
- `SKIP_SSL=1` — пропустить certbot в тестовом окружении.

## Защита приватных файлов

nginx-конфиг автоустановщика запрещает прямой доступ к:

- SQLite/data файлам: `.db`, `.sqlite`, `.sqlite3`, `.db-wal`, `.db-shm`;
- `settings.php`, `.env`, `.git`, SQL, log/cache/backup файлам;
- `db/`, `logs/`, `clientlogs/`, `tmp/`;
- `bases/*.mmdb`, `bases/*.phar`, `bases/*.txt`;
- `composer.json`, `composer.lock`, `phpunit.xml`, `agents.md`, `AGENTS.md`.

Публичные entrypoints, админские assets, JS assets, лендинги/вайты, thank-you assets и direct-load routing остаются доступными.

Установщик создаёт `settings.local.php` рядом с `settings.php`. Отдельное nginx-правило для него не добавляется: файл является PHP-скриптом, возвращает массив и не выводит содержимое при прямом запросе. Системные настройки далее меняются через кнопку **Settings** в админке.
