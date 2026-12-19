<?php

declare(strict_types=1);

namespace CrewWeaver\Models;

use CrewWeaver\Storage\ProjectPackageManifest;
use PDO;
use Throwable;

class ProjectTransferRepository
{
    /* ============================================================
     * PROTECTED VARIABLES
     * ============================================================ */
    protected PDO $_pdo;
    protected ActivityRepository $_activity;

    /* ============================================================
     * PUBLIC VARIABLES
     * ============================================================ */

    /* ============================================================
     * MAGIC METHODS
     * ============================================================ */
    public function __construct(PDO $pdo, ActivityRepository $activity)
    {
        $this->_pdo = $pdo;
        $this->_activity = $activity;
    }

    /* ============================================================
     * PROTECTED METHODS
     * ============================================================ */
    protected function _select(int $projectId, string $section, string $from, string $order, array $expressions = []): array
    {
        $fields = ProjectPackageManifest::FIELDS[$section];
        $columns = [];
        foreach (array_keys($fields) as $field) {
            $columns[] = ($expressions[$field] ?? "r.{$field}") . " AS {$field}";
        }
        $columns = array_merge($columns, array_diff_key($expressions, $fields));
        $statement = $this->_pdo->prepare('SELECT ' . implode(',', $columns) . " FROM {$from} ORDER BY {$order}");
        $statement->execute(['project' => $projectId]);
        return $statement->fetchAll();
    }

    protected function _insert(string $table, array $row): int
    {
        $columns = implode(',', array_keys($row));
        $parameters = ':' . implode(',:', array_keys($row));
        $this->_pdo->prepare("INSERT INTO {$table} ({$columns}) VALUES ({$parameters})")->execute($row);
        return (int) $this->_pdo->lastInsertId();
    }

    protected function _linkTags(array $data, int $projectId, array $tasks): void
    {
        $tag = $this->_pdo->prepare(
            'INSERT INTO tags (name,slug,colour) VALUES (:name,:slug,:colour) '
            . 'ON DUPLICATE KEY UPDATE id=LAST_INSERT_ID(id)'
        );
        foreach (['project_tags' => 'project_id', 'task_tags' => 'task_id'] as $table => $foreignKey) {
            $link = $this->_pdo->prepare(
                "INSERT INTO {$table} ({$foreignKey},tag_id) VALUES (:parent,:tag) ON DUPLICATE KEY UPDATE tag_id=VALUES(tag_id)"
            );
            foreach ($data[$table] as $row) {
                $tag->execute(array_intersect_key($row, ProjectPackageManifest::TAG_FIELDS));
                $link->execute([
                    'parent' => $table === 'project_tags' ? $projectId : $tasks[$row['task_id']],
                    'tag' => $this->_pdo->lastInsertId(),
                ]);
            }
        }
    }

    /* ============================================================
     * PUBLIC METHODS
     * ============================================================ */
    public function snapshot(int $projectId): ?array
    {
        $this->_pdo->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->_pdo->beginTransaction();
        try {
            $project = $this->_select($projectId, 'project', 'projects r WHERE r.id=:project', 'r.id')[0] ?? null;
            if ($project === null) {
                return null;
            }
            $data = ['format' => 'crewweaver-project', 'version' => 1, 'project' => $project];
            $data['tasks'] = $this->_select($projectId, 'tasks', 'tasks r WHERE r.project_id=:project', 'r.id');
            foreach (['milestones' => 'milestones', 'comments' => 'comments', 'research' => 'research_items'] as $section => $table) {
                $data[$section] = $this->_select(
                    $projectId, $section, "{$table} r JOIN tasks t ON t.id=r.task_id WHERE t.project_id=:project", 'r.id'
                );
            }
            $data['dependencies'] = $this->_select(
                $projectId, 'dependencies',
                'task_dependencies r JOIN tasks t ON t.id=r.predecessor_task_id '
                . 'JOIN tasks s ON s.id=r.successor_task_id AND s.project_id=t.project_id WHERE t.project_id=:project',
                'r.predecessor_task_id,r.successor_task_id'
            );
            $data['attachments'] = $this->_select(
                $projectId, 'attachments',
                'attachments r LEFT JOIN comments c ON c.id=r.comment_id LEFT JOIN research_items i ON i.id=r.research_item_id '
                . 'JOIN tasks t ON t.id=COALESCE(r.task_id,c.task_id,i.task_id) WHERE t.project_id=:project',
                'r.id',
                [
                    'task_id' => 't.id', 'comment_id' => 'IF(c.task_id=t.id,r.comment_id,NULL)',
                    'research_item_id' => 'IF(i.task_id=t.id,r.research_item_id,NULL)', 'storage_name' => 'r.storage_name',
                ]
            );
            $data['important_dates'] = $this->_select(
                $projectId, 'important_dates', "important_dates r WHERE r.scope_type='project' AND r.project_id=:project", 'r.id'
            );
            $data['calendar'] = $this->_select(
                $projectId, 'calendar', "scheduling_configurations r WHERE r.scope_type='project' AND r.scope_id=:project", 'r.id'
            )[0] ?? null;
            $data['holidays'] = $this->_select(
                $projectId, 'holidays', 'holidays r JOIN scheduling_configurations s ON s.id=r.scheduling_configuration_id '
                . "WHERE s.scope_type='project' AND s.scope_id=:project",
                'r.holiday_date'
            );
            $data['project_tags'] = $this->_select(
                $projectId, 'project_tags', 'tags r JOIN project_tags p ON p.tag_id=r.id WHERE p.project_id=:project', 'r.id'
            );
            $data['task_tags'] = $this->_select(
                $projectId, 'task_tags', 'tags r JOIN task_tags tt ON tt.tag_id=r.id JOIN tasks t ON t.id=tt.task_id WHERE t.project_id=:project',
                't.id,r.id', ['task_id' => 't.id']
            );
            return $data;
        } finally {
            $this->_pdo->rollBack();
        }
    }

    public function import(array $data, array $stored, array $scope, int $actorId, string $ip): int
    {
        $this->_pdo->beginTransaction();
        try {
            $projectId = $this->_insert('projects', $data['project'] + $scope + [
                'created_by' => $actorId,
            ]);
            $tasks = [];
            foreach ($data['tasks'] as $task) {
                $ref = $task['id'];
                unset($task['id']);
                $tasks[$ref] = $this->_insert('tasks', $task + ['project_id' => $projectId, 'created_by' => $actorId]);
            }
            $related = [];
            foreach (['milestones' => 'milestones', 'comments' => 'comments', 'research' => 'research_items'] as $section => $table) {
                foreach ($data[$section] as $row) {
                    $ref = $row['id'] ?? null;
                    unset($row['id']);
                    $row['task_id'] = $tasks[$row['task_id']];
                    $newId = $this->_insert($table, $row);
                    if ($ref !== null) {
                        $related[$section][$ref] = $newId;
                    }
                }
            }
            foreach ($data['dependencies'] as $dependency) {
                $dependency['predecessor_task_id'] = $tasks[$dependency['predecessor_task_id']];
                $dependency['successor_task_id'] = $tasks[$dependency['successor_task_id']];
                $this->_insert('task_dependencies', $dependency);
            }
            foreach ($data['attachments'] as $file) {
                $blob = $stored[$file['id']];
                unset($file['id']);
                $file['task_id'] = $tasks[$file['task_id']];
                $file['comment_id'] = $related['comments'][$file['comment_id']] ?? null;
                $file['research_item_id'] = $related['research'][$file['research_item_id']] ?? null;
                $file['mime_type'] = $blob['mime_type'];
                $this->_insert('attachments', $file + ['storage_name' => $blob['storage_name']]);
            }
            foreach ($data['important_dates'] as $date) {
                $this->_insert('important_dates', $date + $scope + [
                    'scope_type' => 'project', 'project_id' => $projectId, 'created_by' => $actorId,
                ]);
            }
            if ($data['calendar'] !== null) {
                $calendarId = $this->_insert('scheduling_configurations', $data['calendar'] + [
                    'scope_type' => 'project', 'scope_id' => $projectId,
                ]);
                foreach ($data['holidays'] as $holiday) {
                    $this->_insert('holidays', $holiday + ['scheduling_configuration_id' => $calendarId]);
                }
            }
            $this->_linkTags($data, $projectId, $tasks);
            $this->_activity->log($actorId, 'project.imported', 'project', $projectId, $scope + ['project_id' => $projectId], null, [
                'title' => $data['project']['title'], 'tasks' => count($tasks), 'attachments' => count($stored),
            ], $ip);
            $this->_pdo->commit();
            return $projectId;
        } catch (Throwable $exception) {
            if ($this->_pdo->inTransaction()) {
                $this->_pdo->rollBack();
            }
            throw $exception;
        }
    }
}
