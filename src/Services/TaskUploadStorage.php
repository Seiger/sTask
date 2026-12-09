<?php namespace Seiger\sTask\Services;

use Seiger\sTask\Models\sTaskModel;

/**
 * Store server-owned upload receipts and open only the file assigned to a task.
 *
 * New workers use storage/uploads. storage/stask/uploads remains a deprecated
 * compatibility root. Receipts are private files, never request-supplied metadata.
 *
 * @since 2.4.0
 */
final class TaskUploadStorage
{
    public const ROOT = 'uploads';
    /** @deprecated Opt new workers into ROOT; retain existing files during migration. */
    public const LEGACY_ROOT = 'stask/uploads';
    public const MAX_BYTES = 100 * 1024 * 1024;
    public const TTL = 7 * 86400;
    private const ERROR = 'Upload is unavailable or not authorized. Upload the file again.';

    /**
     * Resolve a fixed storage directory, refusing symlink/junction escapes.
     *
     * @param string $relative One of the upload roots or private receipt/temp roots.
     * @return string Canonical directory; creation is limited to these fixed names.
     * @since 2.4.0
     */
    public function directory(string $relative): string
    {
        if (!in_array($relative, [self::ROOT, self::LEGACY_ROOT, 'stask/upload-records', 'stask/temp'], true)) {
            throw new \RuntimeException(self::ERROR);
        }
        $base = realpath(storage_path());
        if ($base === false) { throw new \RuntimeException(self::ERROR); }
        $path = $base;
        foreach (explode('/', $relative) as $part) {
            $path .= DIRECTORY_SEPARATOR . $part;
            if (is_link($path) || (file_exists($path) && !is_dir($path))) { throw new \RuntimeException(self::ERROR); }
            if (!is_dir($path) && !@mkdir($path, 0700) && !is_dir($path)) { throw new \RuntimeException(self::ERROR); }
            if (!$this->samePath(realpath($path), $path)) { throw new \RuntimeException(self::ERROR); }
        }
        return (string)realpath($path);
    }

    /**
     * Register an uploaded file, or explicitly adopt a trusted legacy upload.
     *
     * The caller supplies the authenticated manager and worker from server context.
     * Arbitrary paths and unregistered old files are never implicitly adopted.
     *
     * @return array{upload_id: string, filename: string} Opaque receipt and basename.
     * @since 2.4.0
     */
    public function register(string $filename, string $root, int $owner, string $worker, ?int $taskId = null): array
    {
        if ($owner < 1 || $worker === '') { throw new \RuntimeException(self::ERROR); }
        $fh = $this->openFile($root, $filename);
        try {
            $size = fstat($fh)['size'];
            if ($size < 1 || $size > self::MAX_BYTES) { throw new \RuntimeException(self::ERROR); }
            $hash = hash_init('sha256');
            if (hash_update_stream($hash, $fh) !== $size) { throw new \RuntimeException(self::ERROR); }
            $receipt = ['filename' => $filename, 'root' => $root, 'owner' => $owner, 'worker' => $worker,
                'task_id' => $taskId, 'created_at' => time(), 'size' => $size, 'sha256' => hash_final($hash)];
        } finally { fclose($fh); }
        $id = bin2hex(random_bytes(24));
        $record = $this->directory('stask/upload-records') . '/' . $id . '.json';
        $json = json_encode($receipt, JSON_THROW_ON_ERROR);
        $out = @fopen($record, 'xb');
        if ($out === false) { throw new \RuntimeException(self::ERROR); }
        try {
            if (!chmod($record, 0600) || fwrite($out, $json) !== strlen($json)) { throw new \RuntimeException(self::ERROR); }
        } finally { fclose($out); }
        return ['upload_id' => $id, 'filename' => $filename];
    }

    /** Validate receipt ownership before admitting a task. @since 2.4.0 */
    public function assertOwner(mixed $id, int $owner, string $worker): void
    {
        $this->record($id, $owner, $worker);
    }

    /** Bind the upload to one admitted task; repeat binding to that same task is safe. @since 2.4.0 */
    public function bind(mixed $id, sTaskModel $task): void
    {
        $this->record($id, (int)$task->started_by, $task->identifier, (int)$task->id, true);
    }

    /**
     * Return a locked, verified CSV stream for the persisted task, never a request path.
     *
     * @return resource Caller must close the stream; no path is reopened during parsing.
     * @since 2.4.0
     */
    public function openForTask(sTaskModel $task, string $extension = 'csv')
    {
        $receipt = $this->record($task->meta['upload_id'] ?? null, (int)$task->started_by, $task->identifier, (int)$task->id);
        if (strtolower(pathinfo($receipt['filename'], PATHINFO_EXTENSION)) !== $extension) { throw new \RuntimeException(self::ERROR); }
        $fh = $this->openFile($receipt['root'], $receipt['filename']);
        try {
            $hash = hash_init('sha256');
            if (hash_update_stream($hash, $fh) !== $receipt['size']) { throw new \RuntimeException(self::ERROR); }
            if (fstat($fh)['size'] !== $receipt['size'] || !hash_equals($receipt['sha256'], hash_final($hash))) {
                throw new \RuntimeException(self::ERROR);
            }
            rewind($fh);
            return $fh;
        } catch (\Throwable $error) { fclose($fh); throw $error; }
    }

    /**
     * Read or claim a receipt under a file lock; task IDs cannot be reassigned.
     *
     * @return array<string, mixed> Trusted server record; rejected input never appears in errors.
     * @since 2.4.0
     */
    private function record(mixed $id, int $owner, string $worker, ?int $taskId = null, bool $bind = false): array
    {
        if (!is_string($id) || !preg_match('/\A[a-f0-9]{48}\z/D', $id) || $owner < 1 || ($taskId !== null && $taskId < 1)) {
            throw new \RuntimeException(self::ERROR);
        }
        $path = $this->directory('stask/upload-records') . '/' . $id . '.json';
        if (is_link($path) || !is_file($path)) { throw new \RuntimeException(self::ERROR); }
        $fh = @fopen($path, 'r+b');
        if ($fh === false) { throw new \RuntimeException(self::ERROR); }
        try {
            if (!flock($fh, LOCK_EX)) { throw new \RuntimeException(self::ERROR); }
            $receipt = json_decode(stream_get_contents($fh), true);
            if (!is_array($receipt) || ($receipt['owner'] ?? null) !== $owner || ($receipt['worker'] ?? null) !== $worker
                || ($receipt['created_at'] ?? 0) < time() - self::TTL
                || ($taskId !== null && ($receipt['task_id'] ?? null) !== $taskId && (!$bind || ($receipt['task_id'] ?? null) !== null))) {
                throw new \RuntimeException(self::ERROR);
            }
            if ($bind && ($receipt['task_id'] ?? null) === null) {
                $receipt['task_id'] = $taskId;
                $json = json_encode($receipt, JSON_THROW_ON_ERROR);
                rewind($fh);
                if (!ftruncate($fh, 0) || fwrite($fh, $json) !== strlen($json) || !fflush($fh)) { throw new \RuntimeException(self::ERROR); }
            }
            return $receipt;
        } finally { fclose($fh); }
    }

    /** Open one basename inside an approved root and verify the actual descriptor. @return resource @since 2.4.0 */
    private function openFile(string $root, string $filename)
    {
        if (!in_array($root, [self::ROOT, self::LEGACY_ROOT], true) || $filename === ''
            || preg_match('/[\x00-\x1f\x7f\\\\\/:]/', $filename) || in_array($filename, ['.', '..'], true)) {
            throw new \RuntimeException(self::ERROR);
        }
        $directory = $this->directory($root);
        $path = $directory . DIRECTORY_SEPARATOR . $filename;
        clearstatcache(true, $path);
        $stat = @lstat($path);
        if (!$stat || ($stat['mode'] & 0170000) !== 0100000 || !$this->samePath(realpath($path), $path)) { throw new \RuntimeException(self::ERROR); }
        $fh = @fopen($path, 'rb');
        if ($fh === false) { throw new \RuntimeException(self::ERROR); }
        $opened = fstat($fh);
        if (!flock($fh, LOCK_SH) || $opened['dev'] !== $stat['dev'] || $opened['ino'] !== $stat['ino']
            || ($opened['mode'] & 0170000) !== 0100000) {
            fclose($fh);
            throw new \RuntimeException(self::ERROR);
        }
        return $fh;
    }

    /** Compare canonical platform paths without treating Linux filenames as case-insensitive. @since 2.4.0 */
    private function samePath(string|false $actual, string $expected): bool
    {
        if ($actual === false) { return false; }
        $actual = str_replace('\\', '/', $actual);
        $expected = str_replace('\\', '/', $expected);
        return DIRECTORY_SEPARATOR === '\\' ? strcasecmp($actual, $expected) === 0 : $actual === $expected;
    }
}
