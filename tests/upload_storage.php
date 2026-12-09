<?php
// File/receipt security with synthetic task models and a fresh native temp directory only.
require __DIR__ . '/bootstrap.php';

use Seiger\sTask\Models\sTaskModel;
use Seiger\sTask\Services\TaskUploadStorage;

function storage_path($path = '') { return $GLOBALS['uploadStorageRoot'] . ($path === '' ? '' : '/' . $path); }
$temporary = sys_get_temp_dir() . '/stask-upload-test-' . bin2hex(random_bytes(8));
mkdir($temporary, 0700);
$GLOBALS['uploadStorageRoot'] = $temporary;
$uploads = new TaskUploadStorage();
$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    if (!$condition) { throw new RuntimeException($message); }
    $checks++;
};
$denied = static function (callable $action) use ($check, $temporary): void {
    try { $action(); } catch (RuntimeException $error) {
        $check(!str_contains($error->getMessage(), $temporary) && !str_contains($error->getMessage(), 'secret-contents'), 'Errors expose neither paths nor file contents.');
        return;
    }
    throw new RuntimeException('Unauthorized file access was accepted.');
};
$task = static function (string $id, int $number = 1, int $owner = 7, string $worker = 'csv'): sTaskModel {
    return (new sTaskModel())->forceFill(['id' => $number, 'started_by' => $owner, 'identifier' => $worker, 'meta' => ['upload_id' => $id]]);
};
try {
    foreach ([TaskUploadStorage::ROOT, TaskUploadStorage::LEGACY_ROOT] as $index => $root) {
        $directory = $uploads->directory($root);
        file_put_contents($directory . '/products.csv', "id;name\n1;Test\n");
        $receipt = $uploads->register('products.csv', $root, 7, 'csv');
        $check(preg_match('/^[a-f0-9]{48}$/', $receipt['upload_id']) === 1, 'The upload reference is opaque and random.');
        $uploads->assertOwner($receipt['upload_id'], 7, 'csv');
        $t = $task($receipt['upload_id'], $index + 1);
        $denied(fn () => $uploads->openForTask($t));
        $uploads->bind($receipt['upload_id'], $t);
        $uploads->bind($receipt['upload_id'], $t);
        $fh = $uploads->openForTask($t);
        $check(fgetcsv($fh, 0, ';', '"', '\\') === ['id', 'name'] && fgetcsv($fh, 0, ';', '"', '\\') === ['1', 'Test'], 'Both approved roots produce the original CSV stream.');
        // Replacing the pathname after opening cannot redirect this descriptor.
        rename($directory . '/products.csv', $directory . '/original.csv');
        file_put_contents($directory . '/products.csv', 'secret-contents');
        rewind($fh);
        $check(str_starts_with(stream_get_contents($fh), 'id;name'), 'Parsing keeps the verified descriptor instead of reopening the name.');
        fclose($fh);
        $denied(fn () => $uploads->openForTask($t));
        $denied(fn () => $uploads->assertOwner($receipt['upload_id'], 8, 'csv'));
        $denied(fn () => $uploads->assertOwner($receipt['upload_id'], 7, 'another-worker'));
        $denied(fn () => $uploads->bind($receipt['upload_id'], $task($receipt['upload_id'], 99)));
        $denied(fn () => $uploads->openForTask($task($receipt['upload_id'], $index + 1, 8)));
        $recordPath = $uploads->directory('stask/upload-records') . '/' . $receipt['upload_id'] . '.json';
        $record = json_decode(file_get_contents($recordPath), true);
        $record['created_at'] = time() - TaskUploadStorage::TTL - 1;
        file_put_contents($recordPath, json_encode($record));
        $denied(fn () => $uploads->assertOwner($receipt['upload_id'], 7, 'csv'));
    }
    $directory = $uploads->directory(TaskUploadStorage::ROOT);
    file_put_contents($temporary . '/secret.csv', 'secret-contents');
    mkdir($temporary . '/uploads-other');
    file_put_contents($temporary . '/uploads-other/secret.csv', 'secret-contents');
    foreach (['', '.', '..', '../secret.csv', '../../secret.csv', '..\\secret.csv', 'sub/../../secret.csv',
        $temporary . '/secret.csv', $temporary . '/uploads-other/secret.csv', 'C:\\secret.csv', 'C:secret.csv',
        '\\\\server\\share\\secret.csv', '//server/share/secret.csv', 'php://filter/resource=secret.csv', "bad\0.csv", "bad\n.csv"] as $name) {
        $denied(fn () => $uploads->register($name, TaskUploadStorage::ROOT, 7, 'csv'));
    }
    foreach ([null, [], ['id' => 'anything'], '', '../secret.csv', str_repeat('a', 47), str_repeat('a', 49)] as $id) {
        $denied(fn () => $uploads->assertOwner($id, 7, 'csv'));
    }
    $denied(fn () => $uploads->register('products.csv', '../uploads-other', 7, 'csv'));
    $denied(fn () => $uploads->register('products.csv', TaskUploadStorage::ROOT, 0, 'csv'));
    mkdir($directory . '/directory.csv');
    $denied(fn () => $uploads->register('directory.csv', TaskUploadStorage::ROOT, 7, 'csv'));
    file_put_contents($directory . '/empty.csv', '');
    $denied(fn () => $uploads->register('empty.csv', TaskUploadStorage::ROOT, 7, 'csv'));
    $large = fopen($directory . '/large.csv', 'wb');
    ftruncate($large, TaskUploadStorage::MAX_BYTES + 1);
    fclose($large);
    $denied(fn () => $uploads->register('large.csv', TaskUploadStorage::ROOT, 7, 'csv'));
    symlink($temporary . '/secret.csv', $directory . '/linked.csv');
    $denied(fn () => $uploads->register('linked.csv', TaskUploadStorage::ROOT, 7, 'csv'));
    symlink($directory . '/products.csv', $directory . '/internal-link.csv');
    $denied(fn () => $uploads->register('internal-link.csv', TaskUploadStorage::ROOT, 7, 'csv'));
    mkdir($temporary . '/linked-storage');
    symlink($directory, $temporary . '/linked-storage/uploads');
    $GLOBALS['uploadStorageRoot'] = $temporary . '/linked-storage';
    $denied(fn () => $uploads->directory(TaskUploadStorage::ROOT));
    $GLOBALS['uploadStorageRoot'] = $temporary;
    echo "Passed {$checks} upload storage checks (both roots; no site or database).\n";
} finally {
    // This tree was created above; do not follow symlinks during cleanup.
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($temporary, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) { $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname()); }
    rmdir($temporary);
}
