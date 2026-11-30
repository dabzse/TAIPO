<?php

namespace App\Service;

use PDO;
use Exception;
use App\Config;
use App\Exception\ProjectAlreadyExistsException;
use App\Exception\ProjectNotFoundException;

class ProjectService
{
    private PDO $pdo;

    public function __construct(PDO $pdo)
    {
        $this->pdo = $pdo;
    }

    public function getAllProjects(int $userId, bool $isInstructor): array
    {
        $prefix = Config::getTablePrefix();

        if ($isInstructor) {
            $stmt = $this->pdo->prepare("
                SELECT p.id, p.name, p.team_id, p.is_active, p.created_at, t.name as team_name
                FROM {$prefix}projects p
                LEFT JOIN {$prefix}teams t ON p.team_id = t.id
                ORDER BY p.name ASC
            ");
            $stmt->execute();
        } else {
            $stmt = $this->pdo->prepare("
                SELECT DISTINCT p.id, p.name, p.team_id, p.is_active, p.created_at, t.name as team_name
                FROM {$prefix}projects p
                LEFT JOIN {$prefix}team_users tu ON p.team_id = tu.team_id
                LEFT JOIN {$prefix}teams t ON p.team_id = t.id
                WHERE p.user_id = :user_id OR tu.user_id = :user_id
                ORDER BY p.name ASC
            ");
            $stmt->execute([':user_id' => $userId]);
        }

        $projects = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($projects as &$p) {
            $p['team_display_name'] = TeamService::getDisplayName($p['team_name'] ?? null);
        }
        return $projects;
    }

    public function getProjectMetrics(): array
    {
        $prefix = Config::getTablePrefix();
        $stmt = $this->pdo->query("SELECT project_name, COUNT(id) as total_tasks, SUM(CASE WHEN status = 'DONE' THEN 1 ELSE 0 END) as done_tasks, MAX(CASE WHEN status != 'DONE' AND status != 'SPRINT BACKLOG' THEN updated_at ELSE NULL END) as last_wip_update FROM {$prefix}tasks GROUP BY project_name");
        $metrics = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $metrics[$row['project_name']] = $row;
        }
        return $metrics;
    }

    public function createProject(string &$name, ?int $userId = null, ?int $teamId = null): int
    {
        $prefix = Config::getTablePrefix();
        $originalName = $name;
        $counter = 1;
        while (true) {
            $stmt = $this->pdo->prepare("SELECT id FROM {$prefix}projects WHERE name = :name");
            $stmt->execute([':name' => $name]);
            if (!$stmt->fetch()) {
                break;
            }
            $name = $originalName . ' (' . date('Y-m-d H:i') . ')';
            if ($counter > 1) {
                $name .= " $counter";
            }
            $counter++;
        }

        $prefix = Config::getTablePrefix();
        $stmt = $this->pdo->prepare("INSERT INTO {$prefix}projects (name, user_id, team_id) VALUES (:name, :user_id, :team_id)");
        $stmt->execute([':name' => $name, ':user_id' => $userId, ':team_id' => $teamId]);
        return (int) $this->pdo->lastInsertId();
    }

    public function setProjectTeam(int $projectId, ?int $teamId): void
    {
        $prefix = Config::getTablePrefix();
        $stmt = $this->pdo->prepare("UPDATE {$prefix}projects SET team_id = :team_id WHERE id = :id");
        $stmt->execute([':team_id' => $teamId, ':id' => $projectId]);
    }

    public function getProjectById(int $id): ?array
    {
        $prefix = Config::getTablePrefix();
        $stmt = $this->pdo->prepare("SELECT id, name, team_id, user_id, is_active FROM {$prefix}projects WHERE id = :id");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function updateProject(int $id, string $newName): void
    {
        $prefix = Config::getTablePrefix();
        // Check if new name exists for other project
        $stmt = $this->pdo->prepare("SELECT id FROM {$prefix}projects WHERE name = :name AND id != :id");
        $stmt->execute([':name' => $newName, ':id' => $id]);
        if ($stmt->fetch()) {
            throw new ProjectAlreadyExistsException("Project '{$newName}' already exists.");
        }

        $prefix = Config::getTablePrefix();
        $stmt = $this->pdo->prepare("UPDATE {$prefix}projects SET name = :name WHERE id = :id");
        $stmt->execute([':name' => $newName, ':id' => $id]);
    }

    // We need to handle the string-based foreign key in tasks table.
    // This is a bit tricky since we just migrated but the code still relies on project_name string.
    // For this refactor, we will support renaming tasks.project_name as well.
    public function renameProject(int $id, string $newName): void
    {
        $this->pdo->beginTransaction();
        try {
            $prefix = Config::getTablePrefix();
            // Get old name
            $stmt = $this->pdo->prepare("SELECT name FROM {$prefix}projects WHERE id = :id");
            $stmt->execute([':id' => $id]);
            $oldName = $stmt->fetchColumn();

            if (!$oldName) {
                throw new ProjectNotFoundException("Project not found.");
            }

            $prefix = Config::getTablePrefix();
            // Check duplicate
            $stmt = $this->pdo->prepare("SELECT id FROM {$prefix}projects WHERE name = :name AND id != :id");
            $stmt->execute([':name' => $newName, ':id' => $id]);
            if ($stmt->fetch()) {
                throw new ProjectAlreadyExistsException("Project '{$newName}' already exists.");
            }

            // Update project
            $prefix = Config::getTablePrefix();
        $stmt = $this->pdo->prepare("UPDATE {$prefix}projects SET name = :name WHERE id = :id");
            $stmt->execute([':name' => $newName, ':id' => $id]);

            $prefix = Config::getTablePrefix();
            // Update tasks
            $stmt = $this->pdo->prepare("UPDATE {$prefix}tasks SET project_name = :newName WHERE project_name = :oldName");
            $stmt->execute([':newName' => $newName, ':oldName' => $oldName]);

            // Update user last active project
            $stmt = $this->pdo->prepare("UPDATE {$prefix}users SET last_active_project = :newName WHERE last_active_project = :oldName");
            $stmt->execute([':newName' => $newName, ':oldName' => $oldName]);

            $this->pdo->commit();
        } catch (Exception $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function deleteProject(int $id): void
    {
        $this->pdo->beginTransaction();
        try {
            $prefix = Config::getTablePrefix();
            // Get name to delete tasks
            $stmt = $this->pdo->prepare("SELECT name FROM {$prefix}projects WHERE id = :id");
            $stmt->execute([':id' => $id]);
            $name = $stmt->fetchColumn();

            if (!$name) {
                throw new ProjectNotFoundException("Project not found.");
            }

            if ($name) {
                $prefix = Config::getTablePrefix();
                // Delete tasks
                $stmt = $this->pdo->prepare("DELETE FROM {$prefix}tasks WHERE project_name = :name");
                $stmt->execute([':name' => $name]);
            }

            $prefix = Config::getTablePrefix();
            // Delete project
            $stmt = $this->pdo->prepare("DELETE FROM {$prefix}projects WHERE id = :id");
            $stmt->execute([':id' => $id]);

            // Clear user last active project if it matches
            $stmt = $this->pdo->prepare("UPDATE {$prefix}users SET last_active_project = NULL WHERE last_active_project = :name");
            $stmt->execute([':name' => $name]);

            $this->pdo->commit();
        } catch (Exception $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    public function toggleProjectActivity(int $projectId, bool $isActive): void
    {
        $prefix = Config::getTablePrefix();
        $stmt = $this->pdo->prepare("UPDATE {$prefix}projects SET is_active = :is_active WHERE id = :id");
        $stmt->execute([':is_active' => $isActive ? 1 : 0, ':id' => $projectId]);
    }
}
