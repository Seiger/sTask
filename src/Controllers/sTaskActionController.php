<?php namespace Seiger\sTask\Controllers;

use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller as BaseController;
use Illuminate\Support\Facades\Log;
use Seiger\sTask\Contracts\TaskInterface;
use Seiger\sTask\Models\sTaskModel;
use Seiger\sTask\Models\sWorker as sWorker;
use Seiger\sTask\Services\TaskProgress;
use Seiger\sTask\Services\WorkerService;
use Seiger\sTask\Services\TaskUploadStorage;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * sTaskActionController - Controller for task management
 *
 * This controller handles the complete lifecycle of tasks from creation
 * to completion, providing RESTful endpoints for task management, progress tracking,
 * and file downloads. It serves as the primary interface between the frontend and
 * the background task processing system.
 * Run/upload actions require an authenticated manager with stask permission.
 * Uploads receive private owner/worker receipts; workers can opt into storage/uploads.
 *
 * Key Features:
 * - Task creation and initialization through worker resolution
 * - Asynchronous task execution with background worker launching
 * - Real-time progress tracking via filesystem-based snapshots
 * - File download handling for completed export tasks
 * - Comprehensive error handling and logging
 * - Support for multiple worker types
 *
 * API Endpoints:
 * - POST /stask/workers/{identifier}/run/{action} - Start a new task
 * - GET /stask/tasks/{id}/progress - Get task progress
 * - GET /stask/tasks/{id}/download - Download task result
 *
 * Task Lifecycle:
 * 1. Task creation via start() method
 * 2. Background worker launching for asynchronous execution
 * 3. Progress tracking through progress() method
 * 4. File download via download() method upon completion
 *
 * @package Seiger\sTask\Controllers
 * @author Seiger IT Team
 * @since 1.0.0
 */
class sTaskActionController extends BaseController
{
    /**
     * Start a task for a given worker identifier and action.
     *
     * This method creates a new task and attempts to launch it asynchronously.
     * It resolves the worker from the database, creates the task with proper
     * initialization, and launches the background worker to process the task.
     *
     * This method accepts ALL request parameters and passes them as options to the
     * worker task, providing maximum flexibility for third-party developers.
     * Manager middleware and the explicit stask permission protect admission.
     *
     * The method handles:
     * - Worker resolution and validation
     * - Task creation with all request parameters as options
     * - Asynchronous worker launching (exec/shell_exec or fallback)
     * - Error handling and logging
     *
     * Route: POST /stask/workers/{identifier}/run/{action}
     *
     * @param string $identifier The worker identifier (e.g., 's_products_listing_cache')
     * @param string $action The action to perform (e.g., 'make')
     * @return JsonResponse JSON response with task ID and status
     *
     * @example
     * // Run products listing cache
     * POST /stask/workers/s_products_listing_cache/run/make
     * Body: {"force": true}
     *
     * @example
     * // Custom worker with parameters
     * POST /stask/workers/custom_worker/run/sync
     * Body: {"api_key": "xxx", "endpoint": "https://api.example.com", "settings": {...}}
     */
    public function run(string $identifier, string $action): JsonResponse
    {
        $this->uploadActor();
        try {
            // Get options from request - can be direct fields or nested under 'options' key
            $options = request()->input('options', request()->all());
            
            // Remove system fields that shouldn't be in options
            unset($options['_token'], $options['options']);
            
            $worker = $this->resolveWorkerOrFail($identifier);
            $task = $worker->createTask($action, $options);

            // Send response IMMEDIATELY, then launch worker
            $response = response()->json(['success' => true, 'id' => (int)$task->id, 'message' => 'Task created successfully']);

            if ($task && Carbon::parse($task->created_at) <= Carbon::now()) {
                // Try to send response quickly and continue execution
                if (function_exists('fastcgi_finish_request')) {
                    // Strategy: send headers and content, close connection, then execute worker

                    // Set headers to prevent buffering
                    //header('Connection: close');
                    //header('Content-Length: ' . ob_get_length());

                    // Send response
                    $response->send();

                    // Flush all output buffers
                    //if (ob_get_level() > 0) {
                    //    ob_end_flush();
                    //}
                    //flush();

                    // Close FastCGI connection
                    fastcgi_finish_request();

                    // Allow script to continue even if client disconnects
                    ignore_user_abort(true);
                    set_time_limit(0);

                    // NOW execute worker (client connection is closed)
                    $this->launchTaskWorker();

                    exit();
                } else {
                    // No fastcgi_finish_request - fallback to normal execution
                    $this->launchTaskWorker();
                }
            }

            return $response;
        } catch (AccessDeniedHttpException $e) {
            return response()->json(['success' => false, 'message' => 'Access denied'], 403);
        } catch (\Throwable $e) {
            Log::warning('sTaskActionController launch failed: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => $e->getMessage()]);
        }
    }

    /**
     * Get task progress snapshot from filesystem-based tracking.
     *
     * This method retrieves the current progress state for a task from the TaskProgress
     * filesystem-based tracking system. It provides real-time updates on task status,
     * progress percentage, processing statistics, and current messages.
     *
     * The method handles:
     * - Progress file existence validation
     * - JSON data parsing and validation
     * - Error state detection and reporting
     * - Comprehensive error handling and logging
     *
     * The optional include_log query flag can disable log history when a caller
     * only needs the lightweight progress snapshot.
     *
     * Route: GET /stask/task/{id}/progress
     *
     * @param int $id The task ID to get progress for
     * @return JsonResponse JSON response with progress data or error information
     */
    public function progress(int $id): JsonResponse
    {
        try {
            // Check if ID is valid
            if ($id <= 0) {
                return response()->json([
                    'success' => false,
                    'code' => 400,
                    'error' => 'Invalid task ID',
                    'id' => $id,
                    'status' => 'error',
                    'message' => 'Task ID must be greater than 0'
                ], 400);
            }

            // Read current progress state from log file
            $data = TaskProgress::readProgress($id);

            if ($data === null) {
                return response()->json([
                    'success' => false,
                    'code' => 404,
                    'error' => 'Progress file not found',
                    'id' => $id,
                    'status' => 'not_found',
                    'message' => 'Progress tracking not available'
                ], 404);
            }

            // Skip log history for lightweight progress-only dashboard watchers.
            if (trim((string)($data['eta'] ?? '')) === '—') {
                $task = sTaskModel::query()->find($id);
                $progress = max(0, min(100, (int)($data['progress'] ?? 0)));

                if ($task?->isRunning() && $task->start_at && $progress > 0 && $progress < 100) {
                    $elapsed = max(0, $task->start_at->diffInSeconds(now()));
                    $seconds = (int)round(($elapsed / $progress) * (100 - $progress));
                    $data['eta'] = $seconds > 0 ? niceEta((float)$seconds) : '—';
                }
            }

            $data['log_lines'] = request()->boolean('include_log', true)
                ? TaskProgress::readLog($id, 50)
                : [];

            return response()->json(array_merge([
                'success' => true,
                'code' => 200,
            ], $data));
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            Log::channel('stask')->warning('Task not found', [
                'id' => $id,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'code' => 404,
                'error' => 'Task not found',
                'id' => $id,
                'status' => 'not_found',
                'message' => 'Task with ID ' . $id . ' does not exist'
            ], 404);
        } catch (\Throwable $e) {
            Log::channel('stask')->error('Failed to get task progress', [
                'id' => $id,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'code' => 500,
                'error' => 'Failed to get progress',
                'id' => $id,
                'status' => 'error',
                'progress' => 0,
                'message' => 'Failed to get progress'
            ], 500);
        }
    }

    /**
     * Download exported file for completed task.
     *
     * This method serves exported files as downloadable responses for tasks that have
     * completed successfully. It validates task completion status, checks file existence,
     * generates appropriate filenames, and returns the file with proper MIME types.
     *
     * The method handles:
     * - Task completion status validation
     * - File existence and accessibility checks
     * - Dynamic filename generation with timestamps
     * - MIME type detection and proper headers
     * - Error handling for missing or inaccessible files
     *
     * Route: GET /stask/tasks/{id}/download
     *
     * @param int $id The task ID to download the result file for
     * @return \Symfony\Component\HttpFoundation\BinaryFileResponse|JsonResponse File download response or error JSON
     */
    public function download(int $id)
    {
        try {
            $task = sTaskModel::findOrFail($id);

            // Check if task is finished
            if ((int)$task->status !== sTaskModel::TASK_STATUS_FINISHED) {
                return response()->json([
                    'success' => false,
                    'code' => 400,
                    'error' => 'Task not completed',
                    'message' => 'Task must be completed before downloading'
                ], 400);
            }

            // Check if result file exists
            if (!$task->result || !is_file($task->result)) {
                return response()->json([
                    'success' => false,
                    'code' => 404,
                    'error' => 'Export file not found',
                    'message' => 'Export file is not available'
                ], 404);
            }

            // Return file download response
            $filename = basename($task->result);
            return response()->download(
                $task->result,
                $filename,
                [
                    'Content-Type' => $this->getMimeType(pathinfo($filename, PATHINFO_EXTENSION)),
                    'Content-Disposition' => 'attachment; filename="' . $filename . '"'
                ]
            );
        } catch (\Throwable $e) {
            Log::channel('stask')->error('Failed to download task file', [
                'task_id' => $id,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'code' => 500,
                'error' => 'Download failed',
                'message' => 'Failed to download file'
            ], 500);
        }
    }

    /**
     * Upload file for task processing.
     *
     * This method handles file uploads for tasks that require input files,
     * such as CSV import operations. It validates the uploaded file, stores it
     * in a secure location, and returns the file information for task processing.
     * The task must belong to the authenticated manager. Its upload receipt and
     * metadata are assigned together; the chosen directory comes from worker code.
     *
     * The method handles:
     * - File validation (type, size, security)
     * - Secure file storage in task-specific directories
     * - File metadata extraction and storage
     * - Error handling for invalid or malicious files
     * - Support for chunked uploads for large files
     *
     * Route: POST /stask/tasks/{id}/upload
     *
     * @param int $id The task ID to associate the uploaded file with
     * @return JsonResponse JSON response with file information or error details
     */
    public function upload(int $id): JsonResponse
    {
        $actor = $this->uploadActor();
        try {
            $task = sTaskModel::findOrFail($id);
            if ((int)$task->started_by !== $actor) {
                return response()->json(['success' => false, 'message' => 'Access denied'], 403);
            }

            // Check if task is in correct status for file upload
            if ((int)$task->status !== sTaskModel::TASK_STATUS_QUEUED &&
                (int)$task->status !== sTaskModel::TASK_STATUS_PREPARING) {
                return response()->json([
                    'success' => false,
                    'code' => 400,
                    'error' => 'Invalid task status',
                    'message' => 'Task must be queued or preparing to accept file uploads'
                ], 400);
            }

            // Validate file upload
            if (!request()->hasFile('file')) {
                return response()->json([
                    'success' => false,
                    'code' => 400,
                    'error' => 'No file uploaded',
                    'message' => 'Please select a file to upload'
                ], 400);
            }

            $file = request()->file('file');

            // Get file size before moving
            $fileSize = $file->getSize();

            // Validate file size (max 50MB)
            $maxSize = 50 * 1024 * 1024; // 50MB
            if ($fileSize > $maxSize) {
                return response()->json([
                    'success' => false,
                    'code' => 400,
                    'error' => 'File too large',
                    'message' => 'File size must not exceed 50MB'
                ], 400);
            }

            // Get allowed extensions from worker settings
            $allowedExtensions = $this->getWorkerAllowedExtensions($task->identifier);
            $extension = strtolower($file->getClientOriginalExtension());
            if (!in_array($extension, $allowedExtensions)) {
                return response()->json([
                    'success' => false,
                    'code' => 400,
                    'error' => 'Invalid file type',
                    'message' => 'Allowed file types: ' . implode(', ', $allowedExtensions)
                ], 400);
            }

            // Create upload directory
            $uploadDir = (new TaskUploadStorage())->directory($this->workerUploadRoot($task->identifier));
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0755, true);
            }

            // Generate unique filename with task ID prefix
            $filename = 'task_' . $id . '_' . bin2hex(random_bytes(16)) . '.' . $extension;
            $filePath = $uploadDir . '/' . $filename;

            // Store the file
            $file->move($uploadDir, $filename);
            chmod($filePath, 0600);
            $upload = (new TaskUploadStorage())->register($filename, $this->workerUploadRoot($task->identifier), $actor, $task->identifier, (int)$task->id);

            // Update task with file information
            $task->update([
                'meta' => array_merge($task->meta ?? [], [
                    'upload_id' => $upload['upload_id'],
                    'filename' => $filename,
                    'uploaded_file' => $filePath,
                    'original_filename' => $file->getClientOriginalName(),
                    'file_size' => $fileSize,
                    'uploaded_at' => now()->toISOString()
                ])
            ]);

            return response()->json([
                'success' => true,
                'code' => 200,
                'message' => 'File uploaded successfully',
                'result' => $filename,
                'upload_id' => $upload['upload_id'],
                'original_filename' => $file->getClientOriginalName(),
                'file_size' => $fileSize,
                'file_path' => $filePath
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            Log::channel('stask')->warning('Task not found for upload', [
                'id' => $id,
                'error' => $e->getMessage()
            ]);

            return response()->json([
                'success' => false,
                'code' => 404,
                'error' => 'Task not found',
                'message' => 'Task with ID ' . $id . ' does not exist'
            ], 404);
        } catch (\Throwable $e) {
            Log::channel('stask')->error('Failed to upload file for task', [
                'task_id' => $id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'code' => 500,
                'error' => 'Upload failed',
                'message' => 'Failed to upload file'
            ], 500);
        }
    }

    /**
     * Upload file for worker processing.
     *
     * This method handles file uploads for workers that require input files,
     * such as CSV import operations. It validates the uploaded file, stores it
     * in a secure location, and returns the file information for worker processing.
     * Returns an opaque upload_id owned by the manager and worker. Workers opt
     * into storage/uploads through uploadDirectory(); the legacy default is deprecated.
     *
     * The method handles:
     * - File validation (type, size, security)
     * - Secure file storage in worker-specific directories
     * - File metadata extraction and storage
     * - Error handling for invalid or malicious files
     * - Support for chunked uploads for large files
     *
     * Route: POST /stask/workers/{identifier}/upload
     *
     * @param string $identifier The worker identifier
     * @return JsonResponse JSON response with file information or error details
     */
    public function uploadFile(string $identifier): JsonResponse
    {
        $actor = $this->uploadActor();
        try {
            // Validate worker exists and is active
            $worker = sWorker::query()->active()->where('identifier', $identifier)->first();
            if (!$worker) {
                return response()->json([
                    'success' => false,
                    'code' => 404,
                    'error' => 'Worker not found',
                    'message' => 'Worker with identifier "' . $identifier . '" not found or inactive'
                ], 404);
            }

            // Check if this is a chunked upload
            $isChunkedUpload = request()->has('chunk_index') && request()->has('total_chunks');

            if ($isChunkedUpload) {
                return $this->handleChunkedUpload($identifier);
            }

            // Validate file upload
            if (!request()->hasFile('file')) {
                return response()->json([
                    'success' => false,
                    'code' => 400,
                    'error' => 'No file uploaded',
                    'message' => 'Please select a file to upload'
                ], 400);
            }

            $file = request()->file('file');

            // Get file size before moving
            $fileSize = $file->getSize();

            // Validate file size (max 50MB)
            $maxSize = 50 * 1024 * 1024; // 50MB
            if ($fileSize > $maxSize) {
                return response()->json([
                    'success' => false,
                    'code' => 400,
                    'error' => 'File too large',
                    'message' => 'File size must not exceed 50MB'
                ], 400);
            }

            // Get allowed extensions from worker settings
            $allowedExtensions = $this->getWorkerAllowedExtensions($identifier);
            $extension = strtolower($file->getClientOriginalExtension());
            if (!in_array($extension, $allowedExtensions)) {
                return response()->json([
                    'success' => false,
                    'code' => 400,
                    'error' => 'Invalid file type',
                    'message' => 'Allowed file types: ' . implode(', ', $allowedExtensions)
                ], 400);
            }

            // Create upload directory
            $uploadRoot = $this->workerUploadRoot($identifier);
            $uploadDir = (new TaskUploadStorage())->directory($uploadRoot);
            if (!is_dir($uploadDir)) {
                mkdir($uploadDir, 0755, true);
            }

            // Generate unique filename with identifier prefix
            $filename = 'upload_' . bin2hex(random_bytes(16)) . '.' . $extension;
            $filePath = $uploadDir . '/' . $filename;

            // Store the file
            $file->move($uploadDir, $filename);
            chmod($filePath, 0600);
            $upload = (new TaskUploadStorage())->register($filename, $uploadRoot, $actor, $identifier);

            return response()->json([
                'success' => true,
                'code' => 200,
                'message' => 'File uploaded successfully',
                'result' => $filename,
                'upload_id' => $upload['upload_id'],
                'original_filename' => $file->getClientOriginalName(),
                'file_size' => $fileSize,
                'file_path' => $filePath
            ]);
        } catch (\Throwable $e) {
            Log::channel('stask')->error('Failed to upload file for worker', [
                'identifier' => $identifier,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'code' => 500,
                'error' => 'Upload failed',
                'message' => 'Failed to upload file'
            ], 500);
        }
    }

    /**
     * Get MIME type for file extension.
     *
     * This utility method maps file extensions to their corresponding MIME types
     * for proper HTTP response headers. It supports common file types used in
     * task exports and falls back to 'application/octet-stream' for unknown types.
     *
     * Supported file types:
     * - CSV files (text/csv)
     * - Excel files (xlsx, xls)
     * - JSON files (application/json)
     * - XML files (application/xml)
     * - Text files (text/plain)
     * - ZIP archives (application/zip)
     *
     * @param string $extension The file extension (without leading dot)
     * @return string The corresponding MIME type
     */
    protected function getMimeType(string $extension): string
    {
        $mimeTypes = [
            'csv' => 'text/csv',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'xls' => 'application/vnd.ms-excel',
            'json' => 'application/json',
            'xml' => 'application/xml',
            'txt' => 'text/plain',
            'zip' => 'application/zip',
        ];

        return $mimeTypes[strtolower($extension)] ?? 'application/octet-stream';
    }

    /**
     * Resolve active worker instance by identifier using database lookup.
     *
     * This method retrieves an active worker from the database by its identifier,
     * validates the worker class exists, instantiates it, and ensures it
     * implements the TaskInterface. It provides comprehensive error handling
     * for missing, inactive, or invalid workers.
     *
     * The resolution process:
     * 1. Queries sWorker table for active worker with matching identifier
     * 2. Validates the worker class exists and is loadable
     * 3. Instantiates the worker class via service container
     * 4. Verifies the instance implements TaskInterface
     * 5. Returns the validated worker instance
     *
     * @param string $identifier The worker identifier to resolve
     * @return \Seiger\sTask\Contracts\TaskInterface The resolved worker instance
     * @throws \InvalidArgumentException If worker not found or inactive
     * @throws \RuntimeException If worker class not found or invalid
     */
    protected function resolveWorkerOrFail(string $identifier): TaskInterface
    {
        $worker = sWorker::query()->active()->where('identifier', $identifier)->first();

        if (!$worker) {
            throw new \InvalidArgumentException(__('sTask::global.worker_not_found_or_inactive', ['identifier' => $identifier]));
        }

        $className = $worker->class ?? null;
        if (!$className || !class_exists($className)) {
            throw new \RuntimeException(__('sTask::global.worker_class_not_found', ['className' => $className]));
        }

        $instance = app()->make($className);
        if (!$instance instanceof TaskInterface) {
            throw new \RuntimeException(__('sTask::global.worker_must_implement_TaskInterface', ['className' => $className]));
        }

        return $instance;
    }

    /**
     * Get server upload limits.
     *
     * Returns information about server configuration limits for file uploads,
     * including maximum file size, chunk size, and single upload limit.
     *
     * Route: GET /stask/server-limits
     *
     * @return JsonResponse JSON response with server limits
     *
     * @example
     * Response:
     * {
     *   "maxFileSize": 104857600,    // 100 MB
     *   "chunkSize": 1048576,        // 1 MB
     *   "singleUploadLimit": 2097152 // 2 MB
     * }
     */
    public function serverLimits(): JsonResponse
    {
        return response()->json([
            'maxFileSize' => 100 * 1024 * 1024,     // 100 MB
            'chunkSize' => 1024 * 1024,             // 1 MB
            'singleUploadLimit' => 2 * 1024 * 1024, // 2 MB
        ]);
    }

    /**
     * Launch TaskWorker command in background for asynchronous task processing.
     *
     * This method attempts to execute the stask:worker Artisan command
     * in the background using exec() or shell_exec() if available.
     *
     * If background execution is not available, tasks will be processed
     * by the scheduled cron job instead. No error logging is performed
     * for missing exec functions as this is expected behavior in
     * restricted hosting environments.
     *
     * @return void
     */
    protected function launchTaskWorker(): void
    {
        try {
            if (!(new \Seiger\sTask\Services\QueueWakeup())->shouldLaunch()) {
                return;
            }
            $artisanPath = EVO_CORE_PATH . 'artisan';

            // Try exec for true async execution (best option)
            if (function_exists('exec') && !in_array('exec', explode(',', ini_get('disable_functions')))) {
                $command = "php \"{$artisanPath}\" stask:worker > /dev/null 2>&1 &";
                exec($command);
                return;
            }

            // Try shell_exec for true async execution (second best)
            if (function_exists('shell_exec') && !in_array('shell_exec', explode(',', ini_get('disable_functions')))) {
                $command = "php \"{$artisanPath}\" stask:worker > /dev/null 2>&1 &";
                shell_exec($command);
                return;
            }

            // No exec functions - execute directly
            // Response has already been sent via fastcgi_finish_request() in run()
            try {
                $console = app('Console');
                $console->call('stask:worker');
            } catch (\Throwable $e) {
                // Silent fail - cron will handle task execution
            }
        } catch (\Throwable $e) {
            // Silent fail - cron will handle task execution
        }
    }

    /**
     * Assemble only this manager's worker upload, with bounded numeric chunk indices.
     * Final files receive the same receipt and directory policy as regular uploads.
     *
     * @param string $identifier Worker identifier
     * @return JsonResponse
     */
    private function handleChunkedUpload(string $identifier): JsonResponse
    {
        try {
            $actor = $this->uploadActor();
            $chunkInput = request()->input('chunk_index');
            $totalInput = request()->input('total_chunks');
            $chunkIndex = is_int($chunkInput) || is_string($chunkInput)
                ? filter_var($chunkInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0, 'max_range' => 999]]) : false;
            $totalChunks = is_int($totalInput) || is_string($totalInput)
                ? filter_var($totalInput, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 1000]]) : false;
            $sessionId = request()->input('session_id');
            $originalFilename = request()->input('original_filename');
            if ($chunkIndex === false || $totalChunks === false || $chunkIndex >= $totalChunks
                || !is_string($sessionId) || !preg_match('/\A[a-zA-Z0-9_-]{1,128}\z/D', $sessionId)
                || !is_string($originalFilename)) { throw new \RuntimeException('Invalid upload chunks'); }

            if (!request()->hasFile('file')) {
                return response()->json([
                    'success' => false,
                    'code' => 400,
                    'error' => 'No file chunk uploaded',
                    'message' => 'Please upload a file chunk'
                ], 400);
            }

            $file = request()->file('file');
            if (!$file->isValid() || $file->getSize() > 2 * 1024 * 1024) { throw new \RuntimeException('Invalid upload chunk'); }

            // Get allowed extensions from worker settings
            $allowedExtensions = $this->getWorkerAllowedExtensions($identifier);
            $extension = strtolower(pathinfo($originalFilename, PATHINFO_EXTENSION));
            if (!in_array($extension, $allowedExtensions)) {
                return response()->json([
                    'success' => false,
                    'code' => 400,
                    'error' => 'Invalid file type',
                    'message' => 'Allowed file types: ' . implode(', ', $allowedExtensions)
                ], 400);
            }

            // Create temporary directory for chunks
            $uploads = new TaskUploadStorage();
            $tempRoot = $uploads->directory('stask/temp');
            $tempDir = $tempRoot . '/' . hash('sha256', $actor . ':' . $identifier . ':' . $sessionId);
            if (is_link($tempDir)) { throw new \RuntimeException('Invalid upload chunks'); }
            if (!is_dir($tempDir)) {
                mkdir($tempDir, 0700, true);
            }
            if (str_replace('\\', '/', (string)realpath($tempDir)) !== str_replace('\\', '/', $tempDir)) { throw new \RuntimeException('Invalid upload chunks'); }

            // Store chunk
            $chunkFilename = 'chunk_' . $chunkIndex;
            if (is_link($tempDir . '/' . $chunkFilename)) { throw new \RuntimeException('Invalid upload chunk'); }
            $file->move($tempDir, $chunkFilename);

            // If this is the last chunk, combine all chunks
            if ($chunkIndex === $totalChunks - 1) {
                $finalFilename = 'upload_' . bin2hex(random_bytes(16)) . '.' . $extension;
                $uploadRoot = $this->workerUploadRoot($identifier);
                $uploadDir = $uploads->directory($uploadRoot);
                $finalPath = $uploadDir . '/' . $finalFilename;

                // Ensure upload directory exists
                if (!is_dir($uploadDir)) {
                    mkdir($uploadDir, 0755, true);
                }

                // Combine chunks
                $bytes = 0;
                for ($i = 0; $i < $totalChunks; $i++) {
                    $chunkPath = $tempDir . '/chunk_' . $i;
                    if (is_link($chunkPath) || !is_file($chunkPath)) { throw new \RuntimeException('Incomplete upload'); }
                    $bytes += filesize($chunkPath);
                    if ($bytes > TaskUploadStorage::MAX_BYTES) { throw new \RuntimeException('Upload too large'); }
                }
                $finalFile = fopen($finalPath, 'xb');
                if (!$finalFile) { throw new \RuntimeException('Upload failed'); }
                chmod($finalPath, 0600);
                try {
                    for ($i = 0; $i < $totalChunks; $i++) {
                        $chunkPath = $tempDir . '/chunk_' . $i;
                        $chunkData = file_get_contents($chunkPath);
                        if ($chunkData === false || fwrite($finalFile, $chunkData) !== strlen($chunkData)) { throw new \RuntimeException('Upload failed'); }
                    }
                } finally { fclose($finalFile); }
                $upload = $uploads->register($finalFilename, $uploadRoot, $actor, $identifier);
                for ($i = 0; $i < $totalChunks; $i++) { unlink($tempDir . '/chunk_' . $i); }

                // Clean up temp directory
                rmdir($tempDir);

                return response()->json([
                    'success' => true,
                    'code' => 200,
                    'message' => 'File uploaded successfully',
                    'filename' => $finalFilename,
                    'upload_id' => $upload['upload_id'],
                    'file_path' => $finalPath
                ]);
            }

            return response()->json([
                'success' => true,
                'code' => 200,
                'message' => 'Chunk uploaded successfully',
                'chunk_index' => $chunkIndex,
                'total_chunks' => $totalChunks
            ]);
        } catch (\Throwable $e) {
            Log::channel('stask')->error('Failed to handle chunked upload', [
                'identifier' => $identifier,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            return response()->json([
                'success' => false,
                'code' => 500,
                'error' => 'Chunked upload failed',
                'message' => 'Failed to handle chunked upload'
            ], 500);
        }
    }

    /**
     * Get allowed file extensions from worker settings
     *
     * @param string $identifier Worker identifier
     * @return array Allowed file extensions
     */
    private function getWorkerAllowedExtensions(string $identifier): array
    {
        try {
            $worker = app(WorkerService::class)->resolveWorker($identifier);
            $settings = $worker->settings();

            return $settings['allowed_extensions'] ?? ['csv'];
        } catch (Exception $e) {
            Log::warning("Failed to get worker settings for {$identifier}: " . $e->getMessage());
            return ['csv']; // Fallback to CSV
        }
    }

    /** Require a real manager and stask permission before task or filesystem access. @since 2.4.0 */
    private function uploadActor(): int
    {
        $actor = (int)evo()->getLoginUserID('mgr');
        if ($actor < 1 || !evo()->hasPermission('stask', 'mgr')) { throw new AccessDeniedHttpException('Access denied'); }
        return $actor;
    }

    /**
     * Let workers opt into the new upload root without breaking legacy path readers.
     *
     * @return string Fixed root selected by server code, never a request parameter.
     * @since 2.4.0
     */
    private function workerUploadRoot(string $identifier): string
    {
        $worker = app(WorkerService::class)->resolveWorker($identifier);
        return method_exists($worker, 'uploadDirectory') ? $worker->uploadDirectory() : TaskUploadStorage::LEGACY_ROOT;
    }
}
