<?php

declare(strict_types=1);

namespace CrewWeaver\Storage;

use CrewWeaver\Models\ProjectTransferRepository;
use DomainException;
use RuntimeException;
use Throwable;
use ZipArchive;

class ProjectPackage
{
    /* ============================================================
     * PROTECTED VARIABLES
     * ============================================================ */
    protected ProjectTransferRepository $_projects;
    protected ProjectPackageManifest $_manifest;
    protected UploadStorage $_storage;

    /* ============================================================
     * PUBLIC VARIABLES
     * ============================================================ */
    public const MAX_BYTES = 128 * 1024 * 1024;
    public const MAX_ENTRIES = 10001;

    /* ============================================================
     * MAGIC METHODS
     * ============================================================ */
    public function __construct(ProjectTransferRepository $projects, ProjectPackageManifest $manifest, UploadStorage $storage)
    {
        $this->_projects = $projects;
        $this->_manifest = $manifest;
        $this->_storage = $storage;
    }

    /* ============================================================
     * PROTECTED METHODS
     * ============================================================ */
    protected function _entries(ZipArchive $zip): array
    {
        if ($zip->numFiles === 0 || $zip->numFiles > self::MAX_ENTRIES) {
            throw new DomainException('The project ZIP has an invalid number of entries.');
        }
        $entries = [];
        $bytes = 0;
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $entry = $zip->statIndex($index, ZipArchive::FL_UNCHANGED);
            if ($entry === false || $entry['size'] < 0 || $entry['size'] > self::MAX_BYTES
                || isset($entries[$entry['name']]) || ($entry['encryption_method'] ?? 0) !== 0) {
                throw new DomainException('The project ZIP contains an invalid, encrypted or duplicate entry.');
            }
            if ($zip->getExternalAttributesIndex($index, $system, $attributes) && $system === ZipArchive::OPSYS_UNIX
                && !in_array(($attributes >> 16) & 0170000, [0, 0100000], true)) {
                throw new DomainException('The project ZIP contains an entry that is not a regular file.');
            }
            $bytes += $entry['size'];
            if ($bytes > self::MAX_BYTES) {
                throw new DomainException('The unpacked project ZIP exceeds 128 MiB.');
            }
            $entries[$entry['name']] = $entry;
        }
        return $entries;
    }

    protected function _readManifest(ZipArchive $zip, array $entries): array
    {
        $manifest = $entries[ProjectPackageManifest::FILE] ?? null;
        if ($manifest === null || $manifest['size'] < 1 || $manifest['size'] > ProjectPackageManifest::MAX_BYTES) {
            throw new DomainException('The ZIP must contain a project.json manifest of at most 4 MiB.');
        }
        $json = @$zip->getFromIndex($manifest['index'], $manifest['size']);
        if ($json === false || strlen($json) !== $manifest['size']
            || hash('crc32b', $json) !== sprintf('%08x', $manifest['crc'])) {
            throw new DomainException('The project.json manifest could not be read.');
        }
        $data = $this->_manifest->decode($json);
        if (count($entries) !== count($data['attachments']) + 1) {
            throw new DomainException('The project ZIP entries do not match its attachment manifest.');
        }
        foreach ($data['attachments'] as $file) {
            $entry = $entries[ProjectPackageManifest::entry($file['id'])] ?? null;
            if ($entry === null || $entry['size'] !== $file['size_bytes']) {
                throw new DomainException('A project attachment is missing or has the wrong size.');
            }
        }
        return $data;
    }

    /* ============================================================
     * PUBLIC METHODS
     * ============================================================ */
    public function export(int $projectId): ?string
    {
        $data = $this->_projects->snapshot($projectId);
        if ($data === null) {
            return null;
        }
        if (count($data['attachments']) >= self::MAX_ENTRIES) {
            throw new DomainException('The project has too many attachments for a ZIP transfer.');
        }
        $paths = [];
        $size = 0;
        foreach ($data['attachments'] as &$file) {
            $source = $this->_storage->path($file['storage_name']);
            unset($file['storage_name']);
            if (!is_file($source) || @filesize($source) !== $file['size_bytes']) {
                throw new DomainException('A stored project attachment is missing or incomplete. Export was stopped.');
            }
            $paths[ProjectPackageManifest::entry($file['id'])] = $source;
            $size += $file['size_bytes'];
        }
        unset($file);
        $json = json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (strlen($json) > ProjectPackageManifest::MAX_BYTES || $size + strlen($json) > self::MAX_BYTES) {
            throw new DomainException('The project exceeds the ZIP transfer size limits.');
        }
        $path = tempnam(sys_get_temp_dir(), 'cw-project-');
        if ($path === false) {
            throw new RuntimeException('Could not allocate a project export file.');
        }
        try {
            $zip = new ZipArchive();
            if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Could not create the project ZIP.');
            }
            if (!$zip->addFromString(ProjectPackageManifest::FILE, $json)) {
                throw new RuntimeException('Could not add project.json to the ZIP.');
            }
            foreach ($paths as $entry => $source) {
                if (!$zip->addFile($source, $entry)) {
                    throw new DomainException('A stored project attachment could not be added to the ZIP.');
                }
            }
            if (!@$zip->close()) {
                throw new DomainException('The project ZIP could not be completed. Retry the export.');
            }
            if (filesize($path) > self::MAX_BYTES) {
                throw new DomainException('The compressed project ZIP exceeds 128 MiB.');
            }
            return $path;
        } catch (Throwable $exception) {
            unset($zip);
            unlink($path);
            throw $exception;
        }
    }

    public function import(string $path, array $scope, int $actorId, string $ip): int
    {
        if (!is_file($path) || filesize($path) > self::MAX_BYTES) {
            throw new DomainException('Select a project ZIP of at most 128 MiB.');
        }
        $zip = new ZipArchive();
        if (@$zip->open($path, ZipArchive::RDONLY | ZipArchive::CHECKCONS) !== true) {
            throw new DomainException('The upload is not a readable ZIP archive.');
        }
        $stored = [];
        try {
            $entries = $this->_entries($zip);
            $data = $this->_readManifest($zip, $entries);
            foreach ($data['attachments'] as $file) {
                $entry = $entries[ProjectPackageManifest::entry($file['id'])];
                $stream = @$zip->getStreamIndex($entry['index']);
                if ($stream === false) {
                    throw new DomainException('A project attachment could not be read.');
                }
                try {
                    $blob = $this->_storage->restore($stream, $file['size_bytes']);
                    $stored[$file['id']] = $blob;
                    if (hash_file('crc32b', $this->_storage->path($blob['storage_name'])) !== sprintf('%08x', $entry['crc'])) {
                        throw new DomainException('A project attachment is corrupt.');
                    }
                } finally {
                    fclose($stream);
                }
            }
            return $this->_projects->import($data, $stored, $scope, $actorId, $ip);
        } catch (Throwable $exception) {
            foreach ($stored as $blob) {
                try {
                    $this->_storage->remove($blob['storage_name']);
                } catch (Throwable $cleanupError) {
                    error_log('Could not remove an uncommitted project attachment: ' . $cleanupError->getMessage());
                }
            }
            throw $exception;
        } finally {
            $zip->close();
        }
    }
}
