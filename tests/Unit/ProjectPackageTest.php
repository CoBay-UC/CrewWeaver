<?php

declare(strict_types=1);

namespace CrewWeaver\Tests\Unit;

use CrewWeaver\Models\ProjectTransferRepository;
use CrewWeaver\Storage\ProjectPackage;
use CrewWeaver\Storage\ProjectPackageManifest;
use CrewWeaver\Storage\UploadStorage;
use DomainException;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\Attributes\Before;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use ZipArchive;

class ProjectPackageTest extends TestCase
{
    /* ============================================================
     * PROTECTED VARIABLES
     * ============================================================ */
    protected string $_directory;
    protected UploadStorage $_storage;
    protected const _SOURCE_NAME = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    protected const _FILE = "Prototype notes.\n";
    protected const _DESTINATION = ['team_id' => 8, 'sub_team_id' => 13];

    /* ============================================================
     * PUBLIC VARIABLES
     * ============================================================ */

    /* ============================================================
     * MAGIC METHODS
     * ============================================================ */

    /* ============================================================
     * PROTECTED METHODS
     * ============================================================ */
    #[Before]
    protected function _prepareStorage(): void
    {
        $this->_directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'cw-package-' . bin2hex(random_bytes(8));
        mkdir($this->_directory);
        $this->_storage = new UploadStorage($this->_directory, 1024);
        file_put_contents($this->_storage->path(self::_SOURCE_NAME), self::_FILE);
    }

    #[After]
    protected function _removeStorage(): void
    {
        foreach (glob($this->_directory . DIRECTORY_SEPARATOR . '*') as $path) {
            unlink($path);
        }
        rmdir($this->_directory);
    }

    protected function _snapshot(): array
    {
        $timestamps = ['created_at' => '2027-01-01 08:00:00', 'updated_at' => '2027-01-03 09:00:00'];
        $dates = ['planned_start' => '2027-01-01', 'actual_start' => '2027-01-02', 'actual_completion' => null];
        return [
            'format' => 'crewweaver-project',
            'version' => 1,
            'project' => [
                'title' => 'Standalone prototype', 'description' => 'Prototype description', 'priority' => 'high',
                'colour' => '#4f46e5', 'status' => 'Active', 'scheduling_mode' => 'calendar',
                'calculated_completion' => '2027-01-05', 'target_completion' => null,
                'progress' => 50, 'is_archived' => 0, 'archived_at' => null,
            ] + $dates + $timestamps,
            'tasks' => [[
                'id' => 9, 'title' => 'Build prototype', 'description' => null, 'status' => 'In-Progress', 'priority' => 'high',
                'scheduling_mode' => 'manual', 'dates_locked' => 1, 'calculated_finish' => '2027-01-05',
                'manual_due_date' => null, 'estimated_duration_days' => 4, 'progress' => 50, 'kanban_order' => '750.000000',
            ] + $dates + $timestamps],
            'comments' => [['id' => 11, 'task_id' => 9, 'body' => 'Fixture comment', 'edited_at' => null] + $timestamps],
            'attachments' => [[
                'id' => 14, 'task_id' => 9, 'comment_id' => 11, 'research_item_id' => null,
                'original_name' => 'prototype notes.txt', 'mime_type' => 'text/plain', 'size_bytes' => strlen(self::_FILE),
                'description' => null, 'created_at' => $timestamps['created_at'], 'storage_name' => self::_SOURCE_NAME,
            ]],
            'milestones' => [], 'research' => [], 'dependencies' => [], 'important_dates' => [],
            'calendar' => null, 'holidays' => [], 'project_tags' => [], 'task_tags' => [],
        ];
    }

    /* ============================================================
     * PUBLIC METHODS
     * ============================================================ */
    public function testZipRoundTripKeepsAttachmentBytesAndReferencesWithoutStorageIdentifiers(): void
    {
        $repository = $this->createMock(ProjectTransferRepository::class);
        $repository->expects(self::once())->method('snapshot')->with(12)->willReturn($this->_snapshot());
        $repository->expects(self::once())->method('import')->willReturnCallback(function (array $data, array $files, array $scope): int {
            self::assertSame(self::_DESTINATION, $scope);
            self::assertSame(11, $data['attachments'][0]['comment_id']);
            self::assertSame('750.000000', $data['tasks'][0]['kanban_order']);
            self::assertSame(1, $data['tasks'][0]['dates_locked']);
            self::assertArrayNotHasKey('team_id', $data['project']);
            self::assertArrayNotHasKey('storage_name', $data['attachments'][0]);
            self::assertNotSame(self::_SOURCE_NAME, $files[14]['storage_name']);
            self::assertSame(self::_FILE, file_get_contents($this->_storage->path($files[14]['storage_name'])));
            return 42;
        });
        $transfer = new ProjectPackage($repository, new ProjectPackageManifest(), $this->_storage);
        $path = $transfer->export(12);
        self::assertNotNull($path);
        try {
            self::assertSame(42, $transfer->import($path, self::_DESTINATION, 2, '127.0.0.1'));
        } finally {
            unlink($path);
        }
    }

    public function testUnlistedZipEntryIsRejectedBeforePersistence(): void
    {
        $repository = $this->createMock(ProjectTransferRepository::class);
        $repository->method('snapshot')->willReturn($this->_snapshot());
        $repository->expects(self::never())->method('import');
        $transfer = new ProjectPackage($repository, new ProjectPackageManifest(), $this->_storage);
        $path = $transfer->export(12);
        self::assertNotNull($path);
        try {
            $zip = new ZipArchive();
            self::assertTrue($zip->open($path));
            $zip->addFromString('files/unlisted', 'unexpected');
            self::assertTrue($zip->close());
            $this->expectException(DomainException::class);
            $this->expectExceptionMessage('entries do not match');
            $transfer->import($path, self::_DESTINATION, 2, '127.0.0.1');
        } finally {
            unlink($path);
            self::assertSame([$this->_storage->path(self::_SOURCE_NAME)], glob($this->_directory . DIRECTORY_SEPARATOR . '*'));
        }
    }

    public function testPersistenceFailureRemovesStagedFiles(): void
    {
        $repository = $this->createMock(ProjectTransferRepository::class);
        $repository->method('snapshot')->willReturn($this->_snapshot());
        $repository->expects(self::once())->method('import')->willThrowException(new RuntimeException('Persistence failed.'));
        $transfer = new ProjectPackage($repository, new ProjectPackageManifest(), $this->_storage);
        $path = $transfer->export(12);
        self::assertNotNull($path);
        try {
            $this->expectExceptionMessage('Persistence failed.');
            $transfer->import($path, self::_DESTINATION, 2, '127.0.0.1');
        } finally {
            unlink($path);
            self::assertSame([$this->_storage->path(self::_SOURCE_NAME)], glob($this->_directory . DIRECTORY_SEPARATOR . '*'));
        }
    }

    public function testManifestRejectsCyclicDependencies(): void
    {
        $data = $this->_snapshot();
        unset($data['attachments'][0]['storage_name']);
        $data['tasks'][] = ['id' => 10] + $data['tasks'][0];
        $data['dependencies'] = [
            ['predecessor_task_id' => 9, 'successor_task_id' => 10, 'lag_days' => 0],
            ['predecessor_task_id' => 10, 'successor_task_id' => 9, 'lag_days' => 0],
        ];
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('dependency cycle');
        (new ProjectPackageManifest())->decode(json_encode($data, JSON_THROW_ON_ERROR));
    }
}
