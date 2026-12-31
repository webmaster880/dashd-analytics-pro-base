# DashD Analytics Pro Engine

DashD Analytics Pro Engine — WordPress-плагин для импорта, нормализации и визуализации аналитических данных (CSV/JSON) с интерактивным фронтендом, экспортом отчетов и расширенными интеграциями.

## Version Info

- Stable version: `11.10.8`
- Plugin file: `dashd-analytics-pro.php`
- PHP: `7.4+`
- WordPress: `6.4+`

---

## План развития

[PDF-отчёты и обновление данных из Excel](docs/pdf-excel-roadmap.md): тикеты,
зависимости, критерии готовности и порядок выполнения. Направление PDF (`PDF-01`–`PDF-04`)
выпущено в версии `11.10.8`; ручной конвейер обновления данных из Excel (`XLS-01`–`XLS-05`, `XLS-07a`)
выпущен в версии `11.10.9` (автоматический подхват `XLS-06` / `XLS-07b` отложен на фазу 2).

## Excel Import Pipeline (`Excel Import` tab)

Network administrators on the shared-data owner site (Multisite ID 1; HTTP 403 for non-owners)
can upload client `Fact Sheet Total <Q# YYYY>` `.xlsx` workbooks directly in **Analytics Pro Settings → Excel Import**:

- **Zero-dependency OOXML reader & security scanner** (`includes/services/class-dashd-xlsx-reader.php`, `class-dashd-excel-storage.php`): validates strictly the first worksheet (extra sheets ignored), stores uploads privately behind `.htaccess` + PHP 403 wrappers, and rejects macros (`.xlsm`/`.xls`, `vbaProject.bin`, XLM macrosheets), ActiveX, embedded objects, external links, XXE, and dangerous DDE/exfiltration formulas.
- **Read-only validation & change preview** (`class-dashd-excel-validator.php`, `class-dashd-excel-preview-service.php`): maps 4 active countries (`Azerbaijan` ignored) and 7 indicators to `table1`–`table3` with editable label aliases, computes deltas from prior Excel cumulative snapshots or DB sums, blocks duplicate no-op uploads, preserves original `record_date` on updates, and pins a SHA-256 `baseline_revision` to reject stale previews.
- **Atomic apply, safe rollback, history reset & Variant A source priority** (`class-dashd-excel-import-service.php`, `includes/sync-engine.php`): applies under `dashd_network_sync_lock()` in a SQL transaction, saves full before/after/cumulative snapshots in dedicated `dashd_excel_imports` (schema `11.1.0`), blocks rollback if newer edits conflict, supports manual history cleanup (`Keep last 10`, `Keep last 5`, `Delete rolled-back & failed`, `Clear all`), and allows pausing CSV/API sync per source while keeping existing Google Sheets URLs intact.

Run Excel regression tests with:

```sh
php bin/smoke-excel-validate.php
php bin/smoke-excel-preview.php
php bin/smoke-excel-apply-rollback.php
```

## A4 PDF Report Engine

`assets/widget-pdf-report.js` separates A4 Portrait report modeling and jsPDF
rendering from the live widget DOM. Charts are captured on a fixed-size light
offscreen print canvas so mobile and desktop exports produce identical A4 PDFs
without changing dark mode or mutating widget controls.

- Site-local `PDF Branding` adds optional `Report Brand Title` (removing the
  hardcoded report header) and a toggle for muted year-over-year / quarter-over-quarter
  percentage changes beneath country and `Total` values.
- Metadata above the chart shows Displayed Period (matching the active chart),
  Chart View and record-based `Last updated` (without a redundant Countries column).
- Tables use the matrix layout with a tinted `Total` column, no sparklines, and
  whole-block placement (below the chart on page 1 when it fits, or moved cleanly
  to page 2 with repeated headers on page 3+).
- Bundled static **Noto Sans** TTF fonts (`assets/vendors/fonts/`: `NotoSans`,
  `NotoSansArmenian`, `NotoSansGeorgian`, Regular + Bold, SIL OFL 1.1) are loaded
  lazily and cached in memory with mixed-script run routing for `en`, `uk`, `hy`,
  `ka` and `ro`.

Run database-free PDF regressions with:

```sh
node bin/smoke-pdf-report.js
```

## Widget Renderer Structure

`includes/widget-renderer.php` prepares widget settings and queues the boot
script. The `includes/widget/` partials separate the HTML view, widget
controller, chart/table rendering and PDF export. The PHP partials are included
inside the original per-widget JavaScript closure so translations, unique IDs,
AJAX previews and existing builder script loading keep their previous behavior.
They are not standalone JavaScript entry points. No saved widget changes are
required. Production is outside this Stage-only refactor.

Stage validation matched four normalized AJAX render snapshots against the
previous implementation. The Ukraine dashboard rendered seven charts and
downloaded a PDF without browser console errors.

PDF export now restores the widget after both preparation and capture failures.
The export button, original header nodes, legend styles and temporary capture
elements are restored in a `finally` block. A per-widget guard prevents
overlapping exports.

Chart theme colors are set per instance. The widget observes dark-mode class
changes without modifying global Chart.js defaults or redrawing on unrelated
class changes.

### Browser regression smoke test

The Stage-only browser smoke test checks desktop and mobile chart rendering,
theme isolation, removal/remount and PDF download. Install Playwright and its
Chromium browser outside the repository, then run:

```bash
PLAYWRIGHT_MODULE=/absolute/path/to/node_modules/playwright \
  node bin/smoke-widget-browser.cjs https://ukraine.stage.eu4business-ebrdcreditline.wss-develope.uk/dashboard/
```

Use `PLAYWRIGHT_BROWSERS_PATH` if the browser is installed in a custom
directory. The test accepts only the Stage hostname and does not change site
content or settings.

On the development Mac, the reusable installation is outside the project:

```bash
PLAYWRIGHT_BROWSERS_PATH="$HOME/.codex/browser-tools/playwright-browsers" \
PLAYWRIGHT_MODULE="$HOME/.codex/browser-tools/node_modules/playwright" \
  node bin/smoke-widget-browser.cjs https://ukraine.stage.eu4business-ebrdcreditline.wss-develope.uk/dashboard/
```

Stage verification passed at 1440x900 and 393x851.

Widget lifecycle cleanup disconnects the theme observer, cancels scheduled
widget callbacks and destroys charts when a widget is removed. Reconnecting
the same element mounts it again. Shared network requests are not cancelled;
late responses from disposed instances are ignored.

## Shared Chart Configuration (Stage Candidate)

`includes/chart-configuration.php` owns chart defaults, preset colors, switch values,
period bounds and country ordering. Constructor presets, Elementor, Gutenberg,
YOOtheme and the frontend renderer consume these shared rules. Builder-specific
storage formats remain adapters; saved pages and widget settings are not rewritten.

- Existing shortcode attributes and legacy source fallback remain supported.
- Saved YOOtheme raw-HEX presets, text palettes and five color pickers retain their precedence.
- Empty Elementor switches remain off, while missing newer warning/negative-value switches retain their defaults.
- Gutenberg keeps its existing attribute names and legacy/custom palette modes.
- HEX colors accept 3, 4, 6 or 8 digits, with or without `#`; four-digit colors now reach the chart intact.
- YOOtheme native `rgb()`/`rgba()` picker values are converted to HEX before palette validation, preserving alpha and country order.
- Default country color bindings and custom palette country ordering are unchanged.
- Date formats remain raw until escaped for shortcode transport and validated by the renderer.
- Source publication, shared-data ownership, date formatting and analytical reads are not changed.

Stage interactive QA passed save/reopen cycles in YOOtheme Pro and Gutenberg for
custom and preset palettes, multiple indicators, switches, periods and date formats.
Elementor interactive QA is deferred: it is not installed on Stage and was not
installed for this test. See `docs/qa/chart-configuration-stage.md` for scope and limits.

Run database-free regressions with:

```sh
php bin/smoke-chart-configuration.php
php bin/smoke-chart-builders.php
php bin/smoke-yootheme.php
```

YOOtheme defaults now live in the PHP element definition and derive from the shared
module; checkbox and multiple-selection types remain native to YOOtheme.
Do not run a stable release build/push from this branch. Package this prerelease
with `./build.sh` without bump/publish options and deploy the runtime ZIP to Stage only.

## Shared Period Model (Stage Candidate)

`includes/period-model.php` owns annual/quarterly display rules independently of
WordPress and the database. Both data-reading methods use `DashD_Period_Model`
for range bounds, display periods, summation-quarter selection and latest-period
controls. SQL, authorization, source/indicator scoping, caching, record dates and
the public response format remain in the existing read adapter.

- A year with only Q4 is an annual value. If Q4 and other quarters are present,
  the available quarterly values are summed into the annual point.
- Without Q4, each available quarter remains a separate point, even for an older
  calendar year. Completion is inferred from available data, not the server date.
- Only authorized, selected source/indicator rows within the requested range
  determine display periods. Reversed range bounds are swapped as before.
- A range excluding Q4 displays separate quarters. A range including Q4 sums only
  values inside that range. Missing quarters are not synthesized.
- Zero and negative values retain their existing signed arithmetic. Presentation
  settings for hiding negatives/warnings are unchanged.
- Period discovery, history and single-period reads share the same annual rule.
  Existing cross-country/indicator grouping and zero-fill behavior are preserved;
  the model does not infer missing values or grant publication permissions.

Database-free checks: `php bin/smoke-period-model.php`.
Isolated SQL checks on Stage, using temporary tables only:

```sh
wp --path=/path/to/stage --url=https://stage.example.com --skip-plugins --skip-themes eval-file /private/checkout/bin/smoke-period-api.php
```

Developer tests remain outside the installed runtime ZIP. Architectural rationale
and Stage evidence are in `docs/adr/0002-shared-period-model.md` and
`docs/qa/period-model-stage.md`. No saved-widget or database migration is required.

## What The Plugin Does

- Подключает несколько источников данных (Google Sheets CSV и REST API JSON).
- Синхронизирует и хранит данные в собственной реляционной схеме.
- Рендерит интерактивные графики (`bar`, `line`, `donut`) через `Chart.js`.
- Строит расширенную таблицу с динамикой (QoQ/YoY), спарклайнами и экспортом.
- Экспортирует отчеты в CSV/PDF с брендингом (логотип, watermark, подпись) и HTML-легендой с цветными плашками/флагами стран.
- Поддерживает gated download (email перед экспортом).
- Поддерживает интеграции с Gutenberg, Elementor, YOOtheme Pro.

---

## Переводы интерфейса

В `languages/` находятся общий шаблон `dashd-analytics-pro.pot` и пары `.po`/`.mo`
для `uk`, `hy`, `ka_GE` и `ro_RO`. В каждом словаре заполнены все строки актуального
шаблона. Названия продуктов, форматы и технические аббревиатуры сохраняются.
Названия стран и показателей из базы по-прежнему редактируются отдельно в Analytics Pro.

Для редактирования в Loco Translate выберите **Plugins → DashD Analytics Pro Engine**,
домен `dashd-analytics-pro` и нужный язык. Свои изменения храните в каталоге Custom
вне папки плагина. Пакет не заменяет настройки WPML на отдельных сайтах сети.

## Общие данные в Multisite

### Публикация источников

Начиная с 11.10.4 источники закрыты по умолчанию. На главном сайте администратор сети
отмечает **Public source** и нажимает **Save visibility** в Settings → Connected Sources.
Разрешение действует на всю сеть и относится ко всем показателям и записям источника.
Черновые и публичные показатели следует хранить в разных источниках.
Административный предпросмотр закрытых источников требует входа, прав управления
данными на сайте-владельце и отдельного nonce; простого входа на другой сайт недостаточно.
Оба API проверяют основной источник и каждый источник выбранных показателей до кеша.
Запрос с закрытым источником отклоняется целиком (403); некорректный выбор не подменяется
всем источником. При отзыве публикации сбрасывается сетевой кеш. Удалённый источник
не остаётся публичным из-за старых записей; повторное создание требует нового разрешения.
Политика `dashd_public_sources` хранится отдельно от импортируемых данных и привязана
к ID источника. Импорт данных сам по себе не публикует источник. Отзыв доступа не может
удалить данные, уже полученные посетителем или сохранённые во внешнем кеше.
`dashd_api_allow_unknown_source` больше не обходит проверку публикации.
После обновления существующей установки явно разрешите публикацию одобренных
источников: прежнее наличие источника или его записей больше не открывает доступ.
На наших Stage и Production для сохранения действующих графиков отдельно одобрены
`table1`, `table2`, `table3`; это настройка этих сетей, а не автоматическое правило миграции.

По умолчанию плагин использует локальные таблицы сайта. В сетевом режиме пять таблиц
аналитики (источники, страны, показатели, записи и снимки) находятся под отдельным
префиксом `{base_prefix}dashd_net_{network_id}_`. Все сайты сети читают этот набор;
лиды, PDF, язык и формат даты остаются настройками отдельных сайтов.
Источники, словари, сырые данные и синхронизацию настраивает администратор сети
в Analytics Pro на выбранном сайте-владельце. Массовая очистка в сетевом режиме отключена.

С 8 декабря 2026 года на Stage и Production управление общими данными перенесено
на главный сайт сети (ID 1). Ukraine (ID 2) остаётся первоначальным источником
общего набора, но больше не управляет им. Источники, Raw Data, словари, журналы
и расписание доступны администратору сети на главном сайте в Analytics Pro → Settings.
Существующие общие таблицы, ID, значения и даты записей при переносе не менялись;
расписание и настройки уведомлений синхронизации перенесены на главный сайт.
Ниже приведён пример первоначальной подготовки для ID 2, а не инструкция
повторного импорта или смены владельца существующего хранилища.

Команды выполняются через WP-CLI на выбранной установке Multisite с активным плагином,
например для Ukraine (ID 2). Перед переключением сделайте резервную копию БД и плагина:

```sh
wp eval-file /private/path/dashd-cli/bin/network-storage.php plan 2
wp eval-file /private/path/dashd-cli/bin/network-storage.php prepare 2
wp eval-file /private/path/dashd-cli/bin/network-storage.php enable 2
wp plugin activate dashd-analytics-pro --network
wp eval-file /private/path/dashd-source/bin/smoke-network-storage.php seed
```

`plan` сверяет справочники и ключи источников. `prepare` останавливается при конфликте
идентификаторов и копирует только набор владельца, сохраняя ID и `record_date`.
Режим переключается только командой `enable`; до неё сайты продолжают читать свои таблицы.
Рекомендуется выполнять копирование при остановленных записях в исходный набор.
План не переписывает страницы и шорткоды. Если идентификаторы не совпадают, их нужно
согласовать отдельно до включения режима.

После подготовки автосинхронизация и уведомления синхронизации выключены.
После проверки включите прежнее расписание владельца в Settings → Data Sources & Raw Data.
Уведомления общего импорта используют настройки сайта-владельца и включаются сетевой
опцией `dashd_network_sync_notifications` со значением `1`.
Планировщик запускает синхронизацию только на владельце; блокировка БД исключает
одновременный автоматический и ручной запуск. Кеш данных сбрасывается для всей сети.
Даты общего набора интерпретируются в часовом поясе владельца.
Схема общих таблиц фиксируется при подготовке: будущие изменения схемы потребуют
отдельной сетевой миграции.

Откат: `wp eval-file /private/path/dashd-cli/bin/network-storage.php disable 2`.
Это возвращает чтение и запись в локальные таблицы без удаления общей копии.
Изменения, сделанные в общем наборе, при откате не копируются обратно в локальные таблицы.

## Core Features

- Data connectors: `CSV` / `JSON`, методы `GET` / `POST`, кастомные headers.
- Formula engine: вычисляемые индикаторы, кросс-страна расчеты, time-shift (`::-1Y`, `::-1Q`).
- Data quality: детекция аномалий при синке, логирование.
- При синхронизации `record_date` хранит локальное время WordPress, когда значение `val`
  впервые получено или действительно изменилось. Повторная загрузка того же значения
  не переписывает запись и не увеличивает `Updated` в журнале и Telegram-отчёте.
  `New` и `Updated` учитывают также записанные изменения расчётных индикаторов.
  Для записей, созданных до перехода с `DATE` на `DATETIME`, прежняя дата сохраняется,
  а неизвестное историческое время отображается как `00:00:00`.
  Подпись `Last updated` показывает самую позднюю сохранённую дату `record_date`
  среди данных выбранных показателей и периода графика. При выборе страны используется
  дата её данных; повторная синхронизация без изменений `val` подпись не меняет.
- Admin UX: конструктор шорткодов, inline-редактирование raw data, импорт/экспорт словарей и raw data, унифицированные action-кнопки с защитой от конфликтов сторонних admin CSS и hover/focus states.
- PDF branding: SVG/PNG logo, ширина логотипа, watermark, footer signature.
- Localization: словари переводов (EN/UK/HY/RO/KA).
- Dark mode support: адаптация цветов графиков при переключении темы.
- Запросы периодов и данных для одинаковых виджетов объединяются в браузере и кратковременно кешируются (30 секунд); быстрые изменения периода объединяются, а смена типа графика использует уже загруженные данные. При ошибке или HTTP 429 вместо пустого графика показывается сообщение и кнопка повтора. Лимит публичного API работает в фиксированном окне, возвращает `Retry-After` и не учитывает ответы из серверного кеша.

### Last Updated: формат даты

Дата под графиком относится к фактической первичной загрузке или изменению значений,
а не к запуску синхронизации. Для графика с несколькими записями берётся самая поздняя
дата среди вошедших в него данных; учитываются выбранные показатели, источник,
диапазон периодов и страна. Годовая точка учитывает даты всех суммируемых кварталов.
При отсутствии записей или известной даты выводится `--`. Для старых записей с датой
без времени используется сохранённая дата с `00:00:00`; точное историческое время
не восстанавливается. Время запуска синхронизации по-прежнему доступно в журнале.

В `Analytics Pro → Settings → Display` можно настроить подпись `Last updated` для всех
виджетов (включая конструктор, YOOtheme Pro, Elementor и Gutenberg) и PDF-отчетов.
Выберите готовый формат или `Custom format` и введите шаблон WordPress/PHP.
Предпросмотр обновляется при вводе; для применения нажмите `Save date format`.
Поле `Month name` задаёт регистр полного (`F`) и сокращённого (`M`) названия месяца:
`As in the page language` сохраняет правила языка, `Lowercase` выводит `october` / `oct`.
День недели и буквальный текст шаблона сохраняют свой регистр.

В конструкторе, YOOtheme Pro, Elementor и Gutenberg доступны отдельные поля
`Last updated: date format` и `Month name` для каждого графика. Пустой шаблон и
`Use Settings > Display` наследуют общие настройки. Например:

```text
[dashd_widget indicators="table1:1" last_update_format="d F Y" last_update_month_case="lowercase"]
```

Для даты 21 октября 2026 года на английской странице подпись будет
`Last updated: 21 october 2026`. Значение `last_update_month_case="locale"` сохранит
`October`, даже если в общих настройках включён строчный регистр. Без новых параметров
существующие графики продолжают использовать общую настройку. PDF использует тот же формат.

| Шаблон | Пример для 1 октября 2026, 14:30 (EN) |
| --- | --- |
| `d.m.Y H:i` | `01.10.2026 14:30` (по умолчанию) |
| `d.m.Y` | `01.10.2026` |
| `j F Y` | `1 October 2026` |
| `d F Y` | `01 October 2026` |
| `j M Y` | `1 Oct 2026` |
| `F j, Y` | `October 1, 2026` |
| `Y-m-d` | `2026-10-01` |
| `j F Y, H:i` | `1 October 2026, 14:30` |

Пустой шаблон или пункт `WordPress date and time settings` использует настройки даты
и времени WordPress. `j` означает день без ведущего нуля, `d` с нулём, `F` полное
название месяца, `M` сокращённое, `Y` год, `H:i` часы и минуты. Символы буквального
текста экранируются обратной косой чертой, например `Y-m-d\TH:i`. При вводе в поля
аддонов экранирование сохраняется автоматически; в написанном вручную шорткоде
обратную косую черту можно передать как `&#92;`, например `last_update_format="Y-m-d&#92;TH:i"`.

Часовой пояс берётся из WordPress. Предпросмотр использует язык админки, а графики
язык страницы при установленном соответствующем языковом пакете WordPress
(иначе сохраняется текущая локаль запроса). PDF использует уже отформатированную
подпись виджета. Общие настройки хранятся в `dashd_last_update_format` и
`dashd_last_update_month_case`; сохранение очищает
кэш данных плагина. Пустая или некорректная дата синхронизации отображается как `--`.
Шаблон ограничен 100 байтами; HTML, управляющие символы и незавершённое экранирование
не допускаются. Проверки форматирования можно запустить командой
`php bin/smoke-date-format.php` из репозитория разработки или передать путь к WordPress
первым аргументом. Проверка использует ядро WordPress без загрузки сайта и записи в БД.
Проверка выбора даты из записей запускается через
`wp --skip-plugins --skip-themes eval-file /private/path/dashd-source/bin/smoke-widget-update-date.php`:
она создаёт только временные таблицы текущего соединения и не меняет рабочие данные.
API сохраняет поле `last_sync` для совместимости (теперь это отформатированная дата
изменения данных), также возвращает `last_updated_at` и `last_updated_by_country`.

---

## Installation And Upgrade

1. Скопируйте папку плагина в `wp-content/plugins/dashd-analytics-pro-base`.
2. Активируйте плагин в админке WordPress.
3. При обновлениях БД используйте стандартный апгрейд плагина (миграции запускаются автоматически).
4. После крупных обновлений рекомендуется очистить кэш сайта/CDN.

---

## Data Sources

### CSV (Google Sheets style)

Ожидаемая матрица:

- Row 1: пусто, затем страны.
- Row 2: пусто, затем годы.
- Row 3: пусто, затем кварталы (`Q1..Q4`).
- Row 4+: индикатор + значения.

### JSON (REST API)

```json
[
  {
    "indicator": "Revenue",
    "country": "Ukraine",
    "year": 2024,
    "quarter": "Q1",
    "value": 1500.5
  }
]
```

### Raw Data Period Model

Графики интерпретируют raw data по гибридной annual/quarterly модели:

- Если для года есть `Q4`, год считается завершенным.
- Для завершенного года график показывает одну годовую точку (`2025`, `2024` и т.д.).
- Если в завершенном году есть несколько квартальных строк, годовое значение считается как сумма доступных кварталов этого года.
- Если для года нет `Q4`, год считается незавершенным и график показывает каждый доступный квартал отдельно (`Q1 2026`, `Q2 2026` и т.д.).
- Для годов, где хранится только `Q4`, значение `Q4` считается итоговым годовым значением.

### Negative Values And Data Quality Warnings

Отрицательные значения raw data не блокируются, потому что некоторые текущие данные могут требовать подтверждения у data owner.
Плагин обрабатывает их как soft warning:

- в админке Raw Data строки с `value < 0` подсвечиваются и получают бейдж `Needs review`;
- в ручном вводе raw data отрицательное значение сохраняется, но показывает предупреждение;
- на frontend-графиках отрицательные точки/столбцы получают warning-обводку и tooltip;
- если выбран `Donut`, но в наборе есть отрицательные значения, график автоматически показывается как `Bar`;
- если выбран `Log`, но в наборе есть отрицательные значения, шкала автоматически показывается как `Linear`.

Frontend-предупреждения можно отключить для конкретного виджета через shortcode-атрибут
`show_data_warnings="false"` или соответствующий переключатель в Admin Constructor,
Elementor, Gutenberg и YOOtheme Pro. При отключении скрываются warning-бейджи,
warning-обводки, tooltip-предупреждения и fallback-уведомления. Защитный fallback
для режимов `Donut`/`Log` при отрицательных значениях остается активным.

Параметр `show_negative_values="false"` исключает отрицательные значения из
графика, подробной таблицы и выгрузок CSV/PDF конкретного виджета. Такие
значения не участвуют в суммах; в таблице вместо них остается пустая ячейка.
Записи в Raw Data и ответ API не изменяются. По умолчанию значения отображаются.
Этот параметр не зависит от `show_data_warnings` и доступен в Admin Constructor,
Elementor, Gutenberg и YOOtheme Pro.

### Calculated Indicator Formula Rules

Формулы для расчетных индикаторов задаются в формате:

```text
Operand [operator Operand]
```

Где `operator` может быть только один из: `+`, `-`, `*`, `/`.

`Operand`:

```text
IndicatorID[:CountryID][:Offset]
```

Правила:

- `IndicatorID` — обязателен, только число `1..999999`.
- `CountryID` — опционален, только число `1..999999`.
- `Offset` — опционален, формат `+N` / `-N` / `N` + единица:
  - `Y` (годы), диапазон: `-30..30`
  - `Q` (кварталы), диапазон: `-120..120`
- Пробелы допускаются в вводе, но при сохранении удаляются.
- Длина всей формулы ограничена.
- Если формула не проходит валидацию, индикатор не активируется как calculated.

Валидные примеры:

- `5`
- `5::-1Y`
- `5:2:-1Q`
- `5::-1Y+7`
- `12:4:2Q/8:4`

Невалидные примеры:

- `abc`
- `5+`
- `5:::+1Y`
- `5::200Q` (слишком большой сдвиг по кварталам)
- `5::40Y` (слишком большой сдвиг по годам)

---

## Shortcode

```text
[dashd_widget indicators="table1:5,table1:7,table1:9" mode="line" scale="linear" colors="#1e87f0,#3e95cd,#7ebae6" gated="true"]
```

Parameters:

- `indicators` — список индикаторов через запятую (формат `source_key:indicator_id`), можно выбрать несколько.
- `table` — legacy fallback source key (используется для обратной совместимости).
- `mode` — `bar | line | donut`.
- `scale` — `linear | logarithmic`.
- `colors` — HEX-палитра через запятую.
- `palette_mode` — `legacy | preset | custom`. В `custom` цвет №1 соответствует первой стране в `country_order`, цвет №2 — второй и т.д. Шорткоды без этого параметра сохраняют прежнее назначение цветов.
- `gated` — `true | false` (email-gate для CSV/PDF).
- `show_view_toggle` — `true | false`, показать/скрыть переключатель `Bar / Line / Donut`.
- `show_scale_toggle` — `true | false`, показать/скрыть переключатель `Lin / Log`.
- `show_periods` — `true | false`, показать/скрыть выбор года/квартала.
- `show_data_warnings` — `true | false`, показать/скрыть frontend-предупреждения об отрицательных/некорректных значениях.
- `show_negative_values` — `true | false`, включить/исключить отрицательные значения из графика, таблицы и выгрузок (по умолчанию `true`).
- `period_start` — необязательная нижняя граница периода в формате `YYYY-QN`, например `2021-Q1`.
- `period_end` — необязательная верхняя граница периода в формате `YYYY-QN`, например `2026-Q1`.
- `bar_orientation` — `horizontal | vertical`.
- `bar_stacked` — `true | false`, stacked или grouped bar.
- `country_order` — ручная сортировка стран через запятую.
- `weight` — толщина линий (default: `3`).
- `height` — высота графика (default: `420px`).

В конструкторе и редакторах Elementor, Gutenberg и YOOtheme Pro выберите
`DashD Default` для фиксированных цветов стран: Ukraine — `#7FD3F7`,
Armenia — `#BEE00F`, Moldova — `#AF9BE2`, Georgia — `#336DFF`.
Эта привязка учитывает переводы названий из справочника и не зависит от сортировки.
Она также применяется к старым графикам с сохранённой стандартной палитрой.
Другие пресеты сохраняют своё оформление. Выберите
`Custom Palette`, чтобы открыть ручной ввод цветов. Укажите страны в
`Country Display Order` в нужном порядке и задайте цвета в том же порядке.
Например, при `country_order="Ukraine, Moldova, Georgia"` палитра
`colors="#336DFF,#AF9BE2,#BEE00F"` назначит эти цвета Украине, Молдове и
Грузии соответственно. Выбор пресета не меняет уже введённые ручные цвета:
они снова применятся при возврате к `Custom Palette`. Старые виджеты без
`palette_mode` продолжают работать с прежними сохранёнными нестандартными цветами.

---

## FAQ

**Данные обновились во внешнем источнике, но не на графике.**

Запустите manual sync в Dashboard плагина или дождитесь cron-синхронизации.

**Как перевести названия стран и индикаторов?**

Используйте вкладки `Countries Translation` / `Indicators Translation` или CSV-экспорт/импорт словарей.

В `Countries Translation` можно дополнительно указать `Flag URL` для страны.
Если ссылка заполнена, frontend-легенда покажет флаг без обводки в круглой маске рядом с названием страны
на цветной плашке, соответствующей цвету серии графика.
Если ссылка не задана, используется обычная круглая цветовая метка на такой же плашке.

Настройки диапазона периода (`period_start` / `period_end`) доступны не только в shortcode,
но и в Admin Constructor, Elementor widget, Gutenberg block и YOOtheme Pro element.

**Почему gated download отклоняет email?**

Проверяется валидность email, honeypot и домен (включая MX/A проверки).

**Почему PDF не повторяет темную тему сайта?**

PDF рендерится на белом фоне намеренно для читаемости и печати.
При экспорте PDF легенда графика дорисовывается в итоговый canvas после `html2canvas`.
Это не зависит от интерактивной или canvas-легенды Chart.js, поэтому сохраняет цветные плашки
даже если обычная легенда скрыта на странице или не попадает в DOM-снимок.
Для отчетов с таблицей легенда вставляется сразу после блока графика, а таблица сдвигается ниже.

---

## Public API Endpoints

Frontend AJAX:

- `wp_ajax_get_dashd_modern_data` (+ `nopriv`)
- `wp_ajax_get_dashd_periods_split` (+ `nopriv`)
- `wp_ajax_dashd_capture_lead` (+ `nopriv`)

Admin/AJAX:

- `wp_ajax_dashd_update_raw_value`
- `admin_post_dashd_manual_sync`
- `admin_post_dashd_export_csv`
- `admin_post_dashd_import_csv`
- `admin_post_dashd_export_raw_data`
- `admin_post_dashd_import_raw_data`
- `admin_post_dashd_export_leads`

---

## Integrations

- Gutenberg block
- Elementor widget
- YOOtheme Pro custom element

---

## GitHub Auto Updates (WP Admin)

Плагин поддерживает уведомления о новой версии в админке WordPress и обновление из интерфейса через GitHub Releases.

По умолчанию используется репозиторий:

- `webmaster880/dashd-analytics-pro-base`

Для production рекомендуется явно задать параметры в `wp-config.php`:

```php
define('DASHD_GITHUB_REPO', 'webmaster880/dashd-analytics-pro-base');
define('DASHD_GITHUB_BRANCH', 'main');
define('DASHD_GITHUB_TOKEN', 'ghp_xxx'); // optional for private repo
```

Notes:

- Для публичного репозитория токен не обязателен (но снижает риск rate-limit).
- Для приватного репозитория токен обязателен.
- Токен должен иметь как минимум read-доступ к репозиторию (Fine-grained PAT: repository `Contents: Read`).
- Для корректного auto-update релиз должен содержать ZIP-asset плагина (рекомендуемый формат: `dashd-analytics-pro-vX.Y.Z.zip`).

### Update-check cache TTL (12-24h)

Кнопка `Check updates now` проверяет WordPress.org и GitHub, обходя кэш проверки.
После проверки она показывает установленную версию DashD, последний GitHub-релиз,
наличие новой версии DashD и общее число доступных обновлений плагинов.
Если новых версий нет, это явно указано. Ошибки HTTP, сети и некорректные ответы
больше не отображаются как успешная проверка. Результат хранится 10 минут отдельно
для текущего администратора; в Multisite ссылка ведёт к плагинам сети.
Проверка не устанавливает обновления и не удаляет общий кэш обновлений других плагинов.

В Multisite DashD также обрабатывает событие `wp_update_plugins` на том подсайте,
где активирован. Это позволяет проверять GitHub даже при отсутствии стандартного
обработчика WordPress на подсайте. Проверка сохраняет TTL GitHub, результаты других
плагинов и время последней проверки WordPress.org. Внешний cron должен обходить сайты
сети с `--url`; запуск только главного сайта не загрузит плагин, активный лишь на подсайте.

При `DISABLE_WP_CRON=true` необходим работающий внешний планировщик. После переноса
сайта проверьте путь WordPress в серверном cron. Для отдельной проверки плагинов
можно запускать раз в 5 минут следующую команду от системного пользователя сайта:

```bash
wp --path=/path/to/wordpress --url=https://subsite.example.com eval-file /private/path/dashd-cli/bin/run-plugin-update-cron.php
```

Укажите фактическое имя каталога плагина и PHP той же версии, что использует сайт.
В Multisite выбирайте сайт, где активен DashD, чтобы загрузился его GitHub updater.
Скрипт выполняет только просроченный `wp_update_plugins` (обычно дважды в сутки),
регистрирует отсутствующий в контексте подсайта обработчик и сохраняет обычный TTL GitHub.
Другие задачи WP-Cron и автоматическая установка обновлений этим скриптом не запускаются.
Он не заменяет полный cron сайта; вывод и ошибки следует сохранять в журнал сервера.

Регрессионная проверка updater: `php bin/smoke-github-updater.php` (не обращается к сети или БД).

Теперь TTL кэша проверки GitHub release можно настраивать:

- через админку: `Analytics Pro → Settings` (dropdown `12h..24h` в header actions + `Save TTL`);
- через `wp-config.php`:

```php
define('DASHD_GITHUB_UPDATER_CACHE_TTL_HOURS', 24);
```

- через фильтры:

```php
add_filter('dashd_github_updater_cache_ttl_hours', function ($hours) {
    return 18; // 12..24
});

add_filter('dashd_github_updater_cache_ttl', function ($seconds, $hours) {
    return 24 * HOUR_IN_SECONDS; // 12h..24h
}, 10, 2);
```

Важно: итоговое значение всегда ограничивается диапазоном `12..24` часов.

### How To Create `DASHD_GITHUB_TOKEN` (step-by-step)

1. Open GitHub web UI:
   - `https://github.com/settings/personal-access-tokens`
2. Click `Fine-grained tokens` → `Generate new token`.
3. Set token name (e.g. `dashd-prod-updates`) and expiration.
4. In `Resource owner`, choose your account/org where the repo lives.
5. In `Repository access`, select:
   - `Only select repositories` → choose `dashd-analytics-pro-base`.
6. In `Permissions`, set:
   - `Repository permissions` → `Contents: Read`.
7. Generate token and copy it once (GitHub will not show it again).
8. Add it to `wp-config.php`:

```php
define('DASHD_GITHUB_TOKEN', 'github_pat_xxxxxxxxx');
```

9. In WordPress admin open:
   - `Analytics Pro → Settings` and click `Check updates now`.

### Is token required for a public repository?

Short answer: **No, not required**, but **recommended**.

- Public repo:
  - works without token;
  - may hit stricter GitHub API rate limits.
- Private repo:
  - token is required to read release metadata and download package.

---

## Release Build

Исходники разрабатываются вне локального веб-каталога:
`/Users/yuraw/Documents/Clients/NoblesMedia/EBRD/develope plugins/dashd-analytics-pro-base`.
На сервер устанавливается только runtime ZIP: основной PHP-файл, `includes/`,
`assets/`, `languages/`, README и CHANGELOG. Сборка использует список разрешённых
корневых элементов и проверяет состав архива. Ссылки в разрешённых исходных
элементах запрещены. Git, токены, резервные файлы редакторов, `bin/`, тесты и
`build.sh` в устанавливаемый ZIP не входят.

Сборщик также создаёт отдельный `dashd-analytics-pro-cli-vVERSION.zip`:
он содержит только `network-storage.php` и `run-plugin-update-cron.php` с инструкцией.
Этот пакет НЕ устанавливается как плагин. Размещайте его вне всех веб-каталогов,
например в `/var/www/vhosts/example.com/dashd-tools/stage/VERSION/dashd-cli/`.
Команды запускаются через WP-CLI с явными `--path` и `--url`.
Тестовые команды остаются в локальном репозитории; для серверных проверок используйте
изолированную копию исходников вне веб-каталогов, не публикуя её как плагин.

При переходе со старой установки недостаточно копирования поверх файлов:
после резервного копирования замените весь каталог плагина чистым runtime-пакетом.
Это удаляет ранее доставленные инструменты разработки. На веб-сервере рекомендуется
дополнительно запрещать доступ к прежним путям `bin/` и `build.sh` для каждого домена
Multisite. Все PHP-инструменты в исходниках ограничены CLI.
Обновлятор принимает только asset `dashd-analytics-pro-vVERSION.zip` нужной версии:
он не устанавливает GitHub source ZIP, CLI ZIP или произвольный первый архив релиза.
Если runtime asset отсутствует, проверка обновления возвращает понятную ошибку.

В проекте используются:

- `bin/bump-version.php` — bump версии в header + `DASHD_VERSION`.
- `build.sh` — сборка ZIP архива в `../dashd-archive`.

Commands:

```bash
chmod +x build.sh
./build.sh
./build.sh patch
./build.sh minor
./build.sh major
./build.sh patch --comment "mobile fixes"
./build.sh minor --yes --comment "release notes short tag"
./build.sh patch --yes --publish-release --comment "release + github asset"
```

Build options:

- `patch|minor|major` — повышает версию (`bin/bump-version.php`) перед сборкой.
- `--comment "text"` — добавляет текст к commit message после `Release vX.Y.Z - ...`.
- `--yes` — пропускает интерактивное подтверждение перед релизным commit.
- `--publish-release` — после сборки создает/обновляет GitHub Release:
  - создает тег `vX.Y.Z` (если отсутствует),
  - пушит тег в `origin`,
  - создает release (`gh release create`) или обновляет ZIP asset (`gh release upload --clobber`).

Build behavior (when bump type is provided):

- выполняется `git add -A`;
- создается release commit в формате `Release vX.Y.Z` (с optional comment);
- автоматически выполняется `git push` текущей ветки в `origin`;
- создается ZIP архив в `../dashd-archive`;
- в конце печатается цветная строка финального статуса с версией и timestamp.

Additional requirements for `--publish-release`:

- установлен и авторизован GitHub CLI (`gh auth login`);
- запуск с bump-уровнем (`patch|minor|major`);
- наличие прав push/tag/release для удаленного репозитория.

Output archive pattern:

```text
dashd-analytics-pro-vX.Y.Z.zip
```

---

## Changelog

Full changelog is maintained in:

- `CHANGELOG.md`

Latest release: `11.10.8`
---

## Notes

- Для production рекомендуется включить server/page cache и отдельный мониторинг sync-задач.
- Если на сайте используется aggressive minify/combine, после обновления плагина делайте cache purge.

---

© 2026 DashD Analytics Team. All rights reserved.
