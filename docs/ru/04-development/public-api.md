# Фасад і PHP API

Канонічний service class — `Seiger\sTask\sTask`; facade — `Seiger\sTask\Facades\sTask`. Composer alias `sTask` також реєструється, але explicit import краще читається і зручніший для static analysis.

## Записи про завантаження та перехід каталогів

У 2.4 worker може перейти на `storage/uploads`, визначивши метод:

```php
public function uploadDirectory(): string { return 'uploads'; }
```

Worker-и без цього методу зберігають `storage/stask/uploads` для сумісності;
цей каталог завантажень позначений deprecated. Дозволені лише ці два фіксовані
каталоги. CSV-імпорт sCommerce переходить першим. Наявні файли не переміщуються.
Запуск і завантаження потребують manager-сесії з правом `stask`.
Завантаження до конкретної задачі також потребує права власності на неї.

Звичайне й завершене частинне завантаження повертають непрозорий `upload_id`
поряд із наявними полями імені файла. `TaskUploadStorage` зберігає власника,
worker, каталог, hash вмісту та час у приватному `storage/stask/upload-records`.
Сесії частинного завантаження відокремлені за менеджером і worker-ом.
Ліміт — 100 MB, строк дії запису — сім днів; завершення строку не видаляє файл.

Worker інтеграції перевіряє `assertOwner($id, $managerId, $workerId)` до створення
задачі, викликає `bind($id, $task)` до її commit і `openForTask($task)` під час
виконання, після чого закриває отриманий перевірений потік. Один запис належить
одній задачі. Власник, ID задачі й шлях джерела не беруться з клієнтських опцій.

Старі незареєстровані файли потребують повторного завантаження або явної
реєстрації довіреним серверним кодом:

```php
$uploads = new \Seiger\sTask\Services\TaskUploadStorage();
$receipt = $uploads->register('old.csv', 'stask/uploads', $managerId, $workerId);
// Передайте $receipt['upload_id'] методу створення задачі worker-а інтеграції.
```

Реєстрація приймає лише звичайний файл за іменем у межах дозволеного каталогу;
повні шляхи, traversal і symlink відхиляються. Перед парсингом потік звіряється
з дескриптором і збереженим hash. CSV-інтеграція sCommerce 1.5 потребує цього API.

## Heartbeat runner-а

`heartbeat(int $ttl = 3610): bool` перевіряє, чи запускався `stask:worker` протягом останніх `$ttl` секунд; межа включена. Відсутній, недоступний, прострочений або датований майбутнім marker повертає `false`. Від’ємний `$ttl` також повертає `false`.

`heartbeatStatus(int $ttl = 3610): array` повертає `available` (bool), `state` (`available`, `expired`, `missing`, `error`), `last_seen_at` (Unix timestamp або null) та `age_seconds` (int або null). Обидва методи лише читають стан і ніколи не створюють чи оновлюють файл.

```php
use Seiger\sTask\Facades\sTask;

$available = sTask::heartbeat();
$recent = sTask::heartbeat(180);
$status = sTask::heartbeatStatus();
```

На початку кожного запуску runner виконує `touch(storage_path('logs/sTask.heartbeat'))`, перед розкладом і чергою, навіть коли завдань немає. Каталог `core/storage/logs` повинен існувати: CLI потрібен запис, вебпроцесу — доступ до атрибутів файлу. Помилка запису логується, виконання черги продовжується. Публікація пакета не створює marker. При релізному деплої використовуйте спільний storage.

Heartbeat підтверджує недавній запуск, а не успішне виконання завдань чи те, що процес досі живий. Типовий поріг допускає затримку виявлення зупинки до 3610 секунд. Зовнішній lock, що не допускає запуск команди, не оновлює marker.

## Створення task

```php
public function create(
    string $identifier,
    string $action,
    array $data = [],
    string $priority = 'normal',
    ?int $userId = null,
): sTaskModel
```

```php
use Seiger\sTask\Facades\sTask;

$task = sTask::create(
    'catalog_sync',
    'sync_stock',
    ['shop_id' => 7, 'dry_run' => false],
    'normal',
    evo()->getLoginUserID() ?: null,
);
```

Метод нормалізує associative meta рекурсивним сортуванням і повертає active duplicate, якщо identifier/action/meta уже збігаються. Новий record: queued, progress 0, attempts 0, max_attempts 3.

Priority існує в PHP/schema для compatibility та queue ordering у `getPendingTasks()`, але не показується в актуальних manager table columns/filters.

## Виконання одного task

```php
public function execute(sTaskModel $task): bool
```

Метод записує start metrics, ставить running, resolve-ить worker через `WorkerService`, викликає action і фіналізує task, якщо worker цього не зробив. Exception переводить task у failed і повертає `false`.

Викликайте `execute()` лише в контрольованому CLI/queue context. Manager flow і scheduler використовують `stask:worker`.

## Черга

```php
public function getPendingTasks(int $limit = 10): Collection
public function processPendingTasks(?int $batchSize = null): int
```

`getPendingTasks()` читає status `10`, сортує priority high → normal → low, потім `created_at`. На відміну від CLI `TaskWorker`, цей метод не фільтрує future `start_at`; не використовуйте його для scheduler semantics без додаткової умови.

`processPendingTasks()` послідовно викликає `execute()` і повертає кількість successful tasks.

## Статистика і metrics

```php
public function getStats(): array
public function getPerformanceMetrics(int $hours = 24): array
public function getWorkerStats(?string $identifier = null, int $hours = 24): array
public function getPerformanceAlerts(): array
```

`getStats()` повертає counts pending/running/completed/failed/total і workers. Performance API частково placeholder: duration/memory aggregation з task records ще не реалізована.

## Worker registry

```php
public function discoverWorkers(): array
public function registerWorker(string $className): ?sWorker
public function cleanOrphanedWorkers(): int
public function getWorkers(bool $activeOnly = false): Collection
public function getWorker(string $identifier): ?sWorker
public function activateWorker(string $identifier): bool
public function deactivateWorker(string $identifier): bool
```

Discovery працює по Composer classmap. Після додавання класу:

```bash
composer dump-autoload
php artisan package:discover
```

або натисніть refresh registry в UI. Пам’ятайте: нові records створюються inactive.

## Worker cache

```php
public function getCacheStats(): array
public function clearWorkerCache(?string $identifier = null): void
```

`WorkerService` має in-memory cache і Laravel cache entries з prefix `stask_worker_`. Очищайте конкретний identifier після зміни settings/class або весь cache після registry refresh/deploy.

## Очищення history

```php
public function cleanOldTasks(int $days = 30): int
```

Видаляє тільки finished tasks (`status = 80`) зі `finished_at` старшим cutoff. Failed, queued, running, supervisor state і progress files цим методом не очищаються.

## sTaskModel

Корисні scopes і methods:

```php
sTaskModel::queued();
sTaskModel::preparing();
sTaskModel::running();
sTaskModel::finished();
sTaskModel::failed();
sTaskModel::incomplete();
sTaskModel::byIdentifier('catalog_sync');
sTaskModel::byAction('make');

$task->markAsRunning();
$task->markAsFinished('Done');
$task->markAsFailed('Reason');
$task->updateProgress(50, 'Half complete');
$task->canRetry();
$task->isFinished();
$task->isRunning();
$task->isPending();
```

`markAsRunning()` перезаписує `start_at = now()` та збільшує attempts. `markAsFinished()` ставить progress 100. `markAsFailed()` не ставить progress 100.

## Meta і result

Модель cast-ить `meta` і `result` як arrays, а `start_at`/`finished_at` як datetimes. Передавайте JSON-compatible values. Не кладіть Eloquent models, resources, closures або secrets.

Для downloadable result `BaseWorker::markFinished()` може отримати string path, але model cast `result => array` і HTTP download logic мають власні очікування. Перевіряйте concrete worker contract і endpoint тестом; не вважайте будь-який довільний path автоматично доступним.
