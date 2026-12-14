# Технический паспорт AUTOREMHUB
Статус: черновик, этап 01 в работе. Снимок ad0e8516ef6633bd338a85a4073b9a220af1c959.
## Инвентаризация
751 Git blob, 123 каталога; дерево не усечено. api 614, front 100, docs 16, e2e 9, deploy 5, прочие 7.
Backend: Laravel 13, PHP 8.4, Sanctum 4.3; PostgreSQL 15 (заявленная конфигурация). Frontend: Vue 3, Vite, Node 24, версия пакета 0.48.3. Источник: api/composer.json, front/package.json, START_HERE.md, конфигурация проекта. Версия архива в START_HERE.md отличается от версии frontend; требуется сверка.
| Каталог | Файлов |
|---|---:|
| api/app/Models | 58 |
| api/app/Services | 98 |
| api/app/Policies | 2 |
| api/app/Http/Controllers | 27 |
| api/database/migrations | 60 |
| api/tests/Feature | 67 |
| api/tests/Unit | 13 |
| front/src/features | 45 |
| front/tests | 6 |
Количество файлов не равно количеству классов, тестов или endpoints.
## Предварительная архитектура
Vue SPA -> Laravel REST API / Sanctum -> сервисы и модели -> PostgreSQL. Внешние контуры: ЭДО, электронная подпись, файловое хранение (контракты и провайдеры предстоит проверить). CI/CD: .github/workflows/deploy.yml, deploy/.
## Домены по именам моделей и frontend features
- Организации, tenant, пользователи, станции.
- Транспорт, контакты, история обслуживания.
- RepairRequest, RequestWork, RequestPart, RequestApproval, RequestEvent, RequestStatusPeriod.
- WorkOrder, Invoice, RequestDocument, EdoDocument, VehicleAcceptanceAct.
- Warehouse, StockDocument, StockMovement, PartMovement, Supplier.
- Каталоги работ, запчастей, норм времени, регламентов.
- Чаты, вложения, уведомления, диагностика, рекомендации.
Frontend features: auth, catalogs, developer, reports, requests, vehicles, warehouse.
## Оставшиеся задачи
- [x] Зафиксировать снимок.
- [x] Инвентаризировать дерево и основные каталоги.
- [ ] Полный реестр зависимостей и версий lock-файлов.
- [ ] Реестр API с middleware, контроллерами и политиками.
- [ ] Проверенная архитектурная схема и связи доменов.
- [ ] Реестр внешних интеграций и конфигураций.
## Ограничения
Статический анализ. Тесты не запускались, production и БД не проверены. Названия моделей не доказывают фактические связи или корректность авторизации. Не публиковать чувствительные детали безопасности в публичном репозитории.
