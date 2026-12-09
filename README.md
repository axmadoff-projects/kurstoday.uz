# kurstoday.uz

Курсы валют банков Узбекистана: курс ЦБ, покупка и продажа по банкам, лучший курс подсвечен. Языки: узбекский (`/`) и русский (`/ru/`).

## Как устроено

- PHP 8.3, без сборки и без базы данных. На сервере nginx + PHP-FPM: правила закрытия служебных папок и адрес /ru/ прописаны в nginx (kurstoday.uz.includes), `.htaccess` там не действует. Нужны расширения `curl`, `dom`, `mbstring`.
- `cron/update.php` забирает курсы и пишет `storage/rates.json`. Если источник не ответил, остаются прошлые данные.
  - Курс ЦБ: официальный JSON `cbu.uz/uz/arkhiv-kursov-valyut/json/`.
  - Курсы банков: страница `bank.uz/currency` (блоки `#best_USD`, `#best_EUR` и т. д.).
- `index.php` + `app/page.php` рендерят страницу из `storage/rates.json`. `.htaccess` отдаёт `/ru/` и закрывает служебные папки.

## Cron

Ставится автоматически при каждом деплое: строка с меткой `# kurstoday-rates` в crontab пользователя сайта, раз в 30 минут. Лог: `storage/cron.log`. Проверить на сервере: `crontab -u kurstoday_usr -l`.

## Деплой

Пуш в `main` → GitHub Actions: lint и тесты, затем `rsync` на VPS и первое обновление курсов. Нужны секреты организации: `VPS_HOST`, `VPS_SSH_KEY`, опционально `VPS_USER` (по умолчанию root) и `VPS_PORT` (по умолчанию 22).

## Локально

```
php tests/run.php     # тесты парсеров и страницы, без сети
php cron/update.php   # загрузить реальные курсы
php -S 127.0.0.1:8000 # открыть http://127.0.0.1:8000/
```
