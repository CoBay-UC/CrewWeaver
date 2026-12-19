<?php

declare(strict_types=1);

namespace CrewWeaver\Core;

class FileDownloadResponse extends Response
{
    /* ============================================================
     * PROTECTED VARIABLES
     * ============================================================ */
    protected string $_path;

    /* ============================================================
     * PUBLIC VARIABLES
     * ============================================================ */

    /* ============================================================
     * MAGIC METHODS
     * ============================================================ */
    public function __construct(string $path, string $filename, string $contentType)
    {
        $this->_path = $path;
        parent::__construct('', 200, [
            'Content-Type' => $contentType,
            'Content-Length' => (string) filesize($path),
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
            'Cache-Control' => 'private, no-store',
        ]);
        register_shutdown_function(static function () use ($path): void {
            if (is_file($path)) {
                unlink($path);
            }
        });
    }

    /* ============================================================
     * PROTECTED METHODS
     * ============================================================ */

    /* ============================================================
     * PUBLIC METHODS
     * ============================================================ */
    public function emit(): void
    {
        parent::emit();
        readfile($this->_path);
    }
}
