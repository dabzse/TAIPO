<?php

namespace App\Controller;

use App\Service\TeamService;
use App\Config;
use Exception;

class TeamController
{
    private TeamService $teamService;

    public function __construct(TeamService $teamService)
    {
        $this->teamService = $teamService;
    }

    private function requireAuth(): int
    {
        if (empty($_SESSION['user_id'])) {
            header(Config::APP_JSON, true, 401);
            echo json_encode(['success' => false, 'error' => 'Authentication required.']);
            exit;
        }
        return (int)$_SESSION['user_id'];
    }

    private function isInstructor(): bool
    {
        return !empty($_SESSION['is_instructor']);
    }

    private function isTeamMember(int $teamId, int $userId): bool
    {
        if ($this->isInstructor()) {
            return true;
        }
        try {
            return $this->teamService->getUserRoleInTeam($userId, $teamId) !== null;
        } catch (Exception $e) {
            return false;
        }
    }

    public function handleListTeams(): void
    {
        $currentUserId = $this->requireAuth();
        header(Config::APP_JSON);
        try {
            if ($this->isInstructor()) {
                $teams = $this->teamService->listTeams();
            } else {
                $teams = $this->teamService->listUserTeams($currentUserId);
            }
            echo json_encode(['success' => true, 'data' => $teams]);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
    }

    public function handleCreateTeam(): void
    {
        $currentUserId = $this->requireAuth();
        $name = trim($_POST['name'] ?? '');
        if (!$name) {
            header(Config::APP_JSON, true, 400);
            echo json_encode(['success' => false, 'error' => 'Team name is required.']);
            return;
        }

        try {
            $id = $this->teamService->createTeam($name);

            // If a student creates the team, automatically assign them as Product Owner
            if (!$this->isInstructor()) {
                $poRoleId = 3;
                try {
                    $roles = $this->teamService->listRoles();
                    foreach ($roles as $r) {
                        if ($r['name'] === 'Product Owner') {
                            $poRoleId = (int)$r['id'];
                            break;
                        }
                    }
                } catch (Exception $e) {
                    // fallback to 3
                }
                $this->teamService->assignUserToTeam($id, $currentUserId, $poRoleId);
            }

            header(Config::APP_JSON);
            echo json_encode(['success' => true, 'team_id' => $id]);
        } catch (Exception $e) {
            header(Config::APP_JSON, true, 500);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
    }

    public function handleUpdateTeam(): void
    {
        $currentUserId = $this->requireAuth();
        $teamId = (int)($_POST['team_id'] ?? 0);
        $name = trim($_POST['name'] ?? '');

        if (!$teamId || !$name) {
            header(Config::APP_JSON, true, 400);
            echo json_encode(['success' => false, 'error' => 'Team ID and new name are required.']);
            return;
        }

        if (!$this->isTeamMember($teamId, $currentUserId)) {
            header(Config::APP_JSON, true, 403);
            echo json_encode(['success' => false, 'error' => 'Unauthorized. You can only update your own team.']);
            return;
        }

        $settings = isset($_POST['settings']) && is_array($_POST['settings']) ? $_POST['settings'] : [];
        if (isset($_POST['settings']) && is_string($_POST['settings'])) {
            $settings = json_decode($_POST['settings'], true) ?: [];
        }

        try {
            $this->teamService->updateTeam($teamId, $name, $settings);
            header(Config::APP_JSON);
            echo json_encode(['success' => true]);
        } catch (Exception $e) {
            header(Config::APP_JSON, true, 500);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
    }

    public function handleListRoles(): void
    {
        $this->requireAuth();
        header(Config::APP_JSON);
        try {
            $roles = $this->teamService->listRoles();
            echo json_encode(['success' => true, 'data' => $roles]);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
    }

    public function handleAssignUser(): void
    {
        $currentUserId = $this->requireAuth();
        $teamId = (int)($_POST['team_id'] ?? 0);
        $userId = (int)($_POST['user_id'] ?? 0);
        $username = trim($_POST['username'] ?? '');
        $roleId = (int)($_POST['role_id'] ?? 0);

        if (!$teamId || (!$userId && !$username) || !$roleId) {
            header(Config::APP_JSON, true, 400);
            echo json_encode(['success' => false, 'error' => 'Team ID, User ID or Username, and Role ID are required.']);
            return;
        }

        if (!$this->isTeamMember($teamId, $currentUserId)) {
            header(Config::APP_JSON, true, 403);
            echo json_encode(['success' => false, 'error' => 'Unauthorized. You can only assign members to your own team.']);
            return;
        }

        try {
            if (!$userId && $username) {
                $userId = $this->teamService->getUserIdByUsername($username);
                if (!$userId) {
                    throw new \InvalidArgumentException("User not found with username: $username");
                }
            } elseif ($userId) {
                if (!$this->teamService->userExists($userId)) {
                    throw new \InvalidArgumentException("User not found with ID: $userId");
                }
            }

            if (!$userId) {
                throw new \InvalidArgumentException("Either User ID or Username is required");
            }

            $this->teamService->assignUserToTeam($teamId, $userId, $roleId);
            header(Config::APP_JSON);
            echo json_encode(['success' => true]);
        } catch (\InvalidArgumentException $e) {
            header(Config::APP_JSON, true, 400);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        } catch (Exception $e) {
            header(Config::APP_JSON, true, 500);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
    }

    public function handleListTeamUsers(): void
    {
        $currentUserId = $this->requireAuth();
        $teamId = (int)($_GET['team_id'] ?? 0);

        if (!$teamId) {
            header(Config::APP_JSON, true, 400);
            echo json_encode(['success' => false, 'error' => 'Team ID is required.']);
            return;
        }

        if (!$this->isTeamMember($teamId, $currentUserId)) {
            header(Config::APP_JSON, true, 403);
            echo json_encode(['success' => false, 'error' => 'Unauthorized. You can only view members of your own team.']);
            return;
        }

        header(Config::APP_JSON);
        try {
            $users = $this->teamService->listTeamUsers($teamId);
            echo json_encode(['success' => true, 'data' => $users]);
        } catch (Exception $e) {
            http_response_code(500);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
    }

    public function handleRemoveUser(): void
    {
        $currentUserId = $this->requireAuth();
        $teamId = (int)($_POST['team_id'] ?? 0);
        $userId = (int)($_POST['user_id'] ?? 0);

        if (!$teamId || !$userId) {
            header(Config::APP_JSON, true, 400);
            echo json_encode(['success' => false, 'error' => 'Team ID and User ID are required.']);
            return;
        }

        // Allow if instructor, if user is removing themselves, or if user is a member of the team
        if (!$this->isTeamMember($teamId, $currentUserId)) {
            header(Config::APP_JSON, true, 403);
            echo json_encode(['success' => false, 'error' => 'Unauthorized. You can only remove members from your own team.']);
            return;
        }

        try {
            $this->teamService->removeUserFromTeam($teamId, $userId);
            header(Config::APP_JSON);
            echo json_encode(['success' => true]);
        } catch (Exception $e) {
            header(Config::APP_JSON, true, 500);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
    }

    public function handleUpdateUserRole(): void
    {
        $currentUserId = $this->requireAuth();
        $teamId = (int)($_POST['team_id'] ?? 0);
        $userId = (int)($_POST['user_id'] ?? 0);
        $roleId = (int)($_POST['role_id'] ?? 0);

        if (!$teamId || !$userId || !$roleId) {
            header(Config::APP_JSON, true, 400);
            echo json_encode(['success' => false, 'error' => 'Team ID, User ID, and Role ID are required.']);
            return;
        }

        if (!$this->isTeamMember($teamId, $currentUserId)) {
            header(Config::APP_JSON, true, 403);
            echo json_encode(['success' => false, 'error' => 'Unauthorized. You can only update roles in your own team.']);
            return;
        }

        try {
            $this->teamService->updateUserRole($teamId, $userId, $roleId);
            header(Config::APP_JSON);
            echo json_encode(['success' => true]);
        } catch (Exception $e) {
            header(Config::APP_JSON, true, 500);
            echo json_encode(['success' => false, 'error' => $e->getMessage()]);
        }
    }
}
