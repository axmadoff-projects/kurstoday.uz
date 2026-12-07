# kurstoday.uz

Курсы валют банков Узбекистана: курс ЦБ, покупка и продажа по банкам, лучший курс подсвечен. Языки: узбекский (`/`) и русский (`/ru/`).

## Как устроено

- PHP 8.1+, без сборки и без базы данных. Нужны расширения `curl`, `dom`, `mbstring`.
- `cron/update.php` забирает курсы и пишет `storage/rates.json`. Если источник не ответил, остаются прошлые данные.
  - Курс ЦБ: официальный JSON `cbu.uz/uz/arkhiv-kursov-valyut/json/`.
  - Курсы банков: страница `bank.uz/currency` (блоки `#best_USD`, `#best_EUR` и т. д.).
- `index.php` + `app/page.php` рендерят страницу из `storage/rates.json`. `.htaccess` отдаёт `/ru/` и закрывает служебные папки.

## Cron (FASTPANEL → Планировщик)

Каждые 30 минут, от пользователя сайта:

```
*/30 * * * * /opt/php83/bin/php /var/www/fixupapplian_usr/data/www/kurstoday.uz/cron/update.php
```

Путь к PHP зависит от версии, выбранной для сайта в FASTPANEL.

## Деплой

Пуш в `main` → GitHub Actions: lint и тесты, затем `rsync` на VPS и первое обновление курсов. Нужны секреты организации: `VPS_HOST`, `VPS_SSH_KEY`, опционально `VPS_USER` (по умолчанию root) и `VPS_PORT` (по умолчанию 22).

## Локально

```
php tests/run.php     # тесты парсеров и страницы, без сети
php cron/update.php   # загрузить реальные курсы
php -S 127.0.0.1:8000 # открыть http://127.0.0.1:8000/
```
