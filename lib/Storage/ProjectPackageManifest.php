<?php

declare(strict_types=1);

namespace CrewWeaver\Storage;

use CrewWeaver\Scheduling\ScheduleEngine;
use CrewWeaver\Scheduling\WorkingCalendar;
use DomainException;
use JsonException;

class ProjectPackageManifest
{
    /* ============================================================
     * PROTECTED VARIABLES
     * ============================================================ */
    protected const _MAX_SCHEDULE_DAYS = 36500;

    /* ============================================================
     * PUBLIC VARIABLES
     * ============================================================ */
    public const FILE = 'project.json';
    public const MAX_BYTES = 4 * 1024 * 1024;
    public const PRIORITIES = ['low', 'normal', 'high', 'critical'];
    public const TAG_FIELDS = ['name' => 80, 'slug' => 100, 'colour' => 'colour'];

    public const FIELDS = [
        'project' => [
            'title' => 'title', 'description' => '?text', 'priority' => self::PRIORITIES, 'colour' => 'colour',
            'status' => ['Planned', 'Active', 'On Hold', 'Completed', 'Cancelled'],
            'scheduling_mode' => ['calendar', 'working'], 'planned_start' => '?date', 'calculated_completion' => '?date',
            'target_completion' => '?date', 'actual_start' => '?date', 'actual_completion' => '?date',
            'progress' => 'percent', 'is_archived' => 'flag', 'archived_at' => '?timestamp',
            'created_at' => 'timestamp', 'updated_at' => 'timestamp',
        ],
        'tasks' => [
            'id' => 'reference', 'title' => 'title', 'description' => '?text',
            'status' => ['Not Started', 'Researching', 'In-Progress', 'Needs Outside Input', 'Needs Review', 'Done'],
            'priority' => self::PRIORITIES, 'scheduling_mode' => ['automatic', 'manual'], 'dates_locked' => 'flag',
            'planned_start' => '?date', 'calculated_finish' => '?date', 'manual_due_date' => '?date',
            'actual_start' => '?date', 'actual_completion' => '?date', 'estimated_duration_days' => 'duration',
            'progress' => 'percent', 'kanban_order' => 'decimal', 'created_at' => 'timestamp', 'updated_at' => 'timestamp',
        ],
        'milestones' => [
            'task_id' => 'reference', 'title' => 'title', 'description' => '?text', 'duration_days' => 'duration',
            'cumulative_offset_days' => 'unsigned', 'calculated_date' => '?date', 'is_completed' => 'flag',
            'actual_completion' => '?date', 'notes' => '?text', 'display_order' => 'signed',
            'created_at' => 'timestamp', 'updated_at' => 'timestamp',
        ],
        'comments' => [
            'id' => 'reference', 'task_id' => 'reference', 'body' => 'text', 'edited_at' => '?timestamp',
            'created_at' => 'timestamp', 'updated_at' => 'timestamp',
        ],
        'research' => [
            'id' => 'reference', 'task_id' => 'reference', 'type' => ['link', 'note', 'image', 'file'],
            'title' => 'title', 'url' => '?url', 'content' => '?text', 'description' => '?text', 'display_order' => 'signed',
            'created_at' => 'timestamp', 'updated_at' => 'timestamp',
        ],
        'dependencies' => [
            'predecessor_task_id' => 'reference', 'successor_task_id' => 'reference', 'lag_days' => 'lag',
        ],
        'attachments' => [
            'id' => 'reference', 'task_id' => 'reference', 'comment_id' => '?reference', 'research_item_id' => '?reference',
            'original_name' => 'filename', 'mime_type' => 160, 'size_bytes' => 'reference', 'description' => '?text',
            'created_at' => 'timestamp',
        ],
        'important_dates' => [
            'title' => 'title', 'description' => '?text', 'event_date' => 'date', 'event_time' => '?time',
            'end_date' => '?date', 'is_all_day' => 'flag', 'colour' => 'colour', 'icon' => 'icon',
            'priority' => self::PRIORITIES, 'show_countdown' => 'flag', 'is_active' => 'flag',
            'created_at' => 'timestamp', 'updated_at' => 'timestamp',
        ],
        'calendar' => [
            'timezone' => 'timezone', 'monday' => 'flag', 'tuesday' => 'flag', 'wednesday' => 'flag',
            'thursday' => 'flag', 'friday' => 'flag', 'saturday' => 'flag', 'sunday' => 'flag',
        ],
        'holidays' => ['holiday_date' => 'date', 'name' => 160],
        'project_tags' => self::TAG_FIELDS,
        'task_tags' => ['task_id' => 'reference'] + self::TAG_FIELDS,
    ];

    /* ============================================================
     * MAGIC METHODS
     * ============================================================ */

    /* ============================================================
     * PROTECTED METHODS
     * ============================================================ */
    protected function _date(mixed $value): bool
    {
        return is_string($value) && preg_match('/^([1-9][0-9]{3})-([0-9]{2})-([0-9]{2})$/D', $value, $parts)
            && checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]);
    }

    protected function _field(mixed $value, array|int|string $type): bool
    {
        if (is_array($type)) {
            return in_array($value, $type, true);
        }
        if (is_int($type)) {
            return is_string($value) && mb_strlen($value) <= $type;
        }
        if (str_starts_with($type, '?')) {
            return $value === null || $this->_field($value, substr($type, 1));
        }
        $time = '/^(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]$/D';
        return match ($type) {
            'flag' => $value === 0 || $value === 1,
            'reference' => is_int($value) && $value > 0,
            'percent' => is_int($value) && $value >= 0 && $value <= 100,
            'duration' => is_int($value) && $value >= 0 && $value <= self::_MAX_SCHEDULE_DAYS,
            'unsigned' => is_int($value) && $value >= 0 && $value <= 4294967295,
            'lag' => is_int($value) && abs($value) <= self::_MAX_SCHEDULE_DAYS,
            'signed' => is_int($value) && $value >= -2147483648 && $value <= 2147483647,
            'date' => $this->_date($value),
            'time' => is_string($value) && preg_match($time, $value) === 1,
            'timestamp' => is_string($value) && strlen($value) === 19 && $value[10] === ' '
                && $this->_date(substr($value, 0, 10)) && preg_match($time, substr($value, 11)) === 1,
            'decimal' => is_string($value) && preg_match('/^-?[0-9]{1,12}(?:\.[0-9]{1,6})?$/D', $value) === 1,
            'title' => is_string($value) && trim($value) !== '' && mb_strlen($value) <= 240,
            'text' => is_string($value),
            'colour' => is_string($value) && preg_match('/^#[0-9a-f]{6}$/iD', $value) === 1,
            'icon' => is_string($value) && preg_match('/^[a-z0-9-]{1,80}$/D', $value) === 1,
            'timezone' => is_string($value) && in_array($value, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true),
            'filename' => is_string($value) && trim($value) !== '' && mb_strlen($value) <= 255
                && !str_contains($value, '/') && !str_contains($value, '\\') && !preg_match('/[\x00-\x1F\x7F]/', $value),
            'url' => is_string($value) && ($value === '' || (strlen($value) <= 2048
                && filter_var($value, FILTER_VALIDATE_URL) !== false
                && in_array(strtolower((string) parse_url($value, PHP_URL_SCHEME)), ['http', 'https'], true))),
        };
    }

    protected function _row(mixed $row, string $section): void
    {
        $fields = self::FIELDS[$section];
        if (!is_array($row) || count($row) !== count($fields)) {
            throw new DomainException("Invalid project.json record in {$section}.");
        }
        foreach ($fields as $field => $type) {
            if (!array_key_exists($field, $row) || !$this->_field($row[$field], $type)) {
                throw new DomainException("Invalid project.json field {$section}.{$field}.");
            }
        }
    }

    protected function _validateReferences(array $data): void
    {
        $references = [];
        foreach (['tasks', 'comments', 'research', 'attachments'] as $section) {
            foreach ($data[$section] as $row) {
                $id = $row['id'];
                if (isset($references[$section][$id])) {
                    throw new DomainException("Duplicate project.json reference in {$section}.");
                }
                $references[$section][$id] = $row['task_id'] ?? true;
            }
        }
        foreach (['milestones', 'comments', 'research', 'attachments', 'task_tags'] as $section) {
            foreach ($data[$section] as $row) {
                if (!isset($references['tasks'][$row['task_id']])) {
                    throw new DomainException("Unknown task reference in {$section}.");
                }
            }
        }
        $durations = [];
        foreach ($data['milestones'] as $milestone) {
            $task = $milestone['task_id'];
            $durations[$task] = ($durations[$task] ?? 0) + $milestone['duration_days'];
            if ($durations[$task] > self::_MAX_SCHEDULE_DAYS) {
                throw new DomainException('The combined milestone durations on a task exceed the transfer limit.');
            }
        }
        foreach ($data['attachments'] as $row) {
            foreach (['comment_id' => 'comments', 'research_item_id' => 'research'] as $key => $section) {
                if ($row[$key] !== null && ($references[$section][$row[$key]] ?? null) !== $row['task_id']) {
                    throw new DomainException('An attachment refers to a comment or research item on a different task.');
                }
            }
        }
        $dependencies = [];
        foreach ($data['dependencies'] as $row) {
            $edge = $row['predecessor_task_id'] . ':' . $row['successor_task_id'];
            if (isset($dependencies[$edge])) {
                throw new DomainException('Duplicate task dependency in project.json.');
            }
            $dependencies[$edge] = true;
        }
        (new ScheduleEngine(new WorkingCalendar()))->assertAcyclic(array_keys($references['tasks'] ?? []), $data['dependencies']);
    }

    /* ============================================================
     * PUBLIC METHODS
     * ============================================================ */
    public static function entry(int $id): string
    {
        return 'files/' . $id;
    }

    public function decode(string $json): array
    {
        try {
            $data = json_decode($json, true, 12, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new DomainException('project.json is not valid JSON.');
        }
        if (!is_array($data) || ($data['format'] ?? null) !== 'crewweaver-project' || ($data['version'] ?? null) !== 1) {
            throw new DomainException('This CrewWeaver project ZIP format or version is unsupported.');
        }
        if (count($data) !== count(self::FIELDS) + 2) {
            throw new DomainException('project.json does not have the expected sections.');
        }
        foreach (array_keys(self::FIELDS) as $section) {
            if ($section === 'project' || $section === 'calendar') {
                if ($section === 'calendar' && array_key_exists($section, $data) && $data[$section] === null) {
                    continue;
                }
                $this->_row($data[$section] ?? null, $section);
                continue;
            }
            $rows = $data[$section] ?? null;
            if (!is_array($rows) || !array_is_list($rows)) {
                throw new DomainException("Invalid project.json section {$section}.");
            }
            foreach ($rows as $row) {
                $this->_row($row, $section);
            }
        }
        if ($data['calendar'] === null && $data['holidays'] !== []) {
            throw new DomainException('Project holidays require a project calendar.');
        }
        if ($data['calendar'] !== null && $data['project']['scheduling_mode'] === 'working'
            && !in_array(1, $data['calendar'], true)) {
            throw new DomainException('A working-day project calendar requires at least one working day.');
        }
        if (count(array_unique(array_column($data['holidays'], 'holiday_date'))) !== count($data['holidays'])) {
            throw new DomainException('Duplicate project holidays in project.json.');
        }
        foreach ($data['important_dates'] as $date) {
            if ($date['end_date'] !== null && $date['end_date'] < $date['event_date']) {
                throw new DomainException('An Important Date ends before it starts.');
            }
        }
        $this->_validateReferences($data);
        return $data;
    }
}
