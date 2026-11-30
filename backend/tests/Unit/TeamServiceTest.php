<?php

namespace Tests\Unit;

use PDO;
use App\Configuration\DatabaseConfig;
use App\Service\TeamService;
use PHPUnit\Framework\TestCase;

class TeamServiceTest extends TestCase
{
    private PDO $pdo;
    private TeamService $teamService;

    protected function setUp(): void
    {
        parent::setUp();

        $_ENV['TABLE_PREFIX'] = '';

        $this->pdo = new PDO('sqlite::memory:');
        $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $config = DatabaseConfig::get();
        foreach ($config['pragma'] as $key => $value) {
            $this->pdo->exec("PRAGMA $key = $value");
        }
        foreach ($config['schema'] as $sql) {
            $this->pdo->exec($sql);
        }

        $this->pdo->exec("INSERT INTO roles (id, name, description) VALUES (1, 'Instructor', 'Instructor role')");
        $this->pdo->exec("INSERT INTO roles (id, name, description) VALUES (2, 'Developer', 'Developer role')");
        $this->pdo->exec("INSERT INTO roles (id, name, description) VALUES (3, 'Product Owner', 'PO role')");

        $this->pdo->exec("INSERT INTO users (id, username, password_hash) VALUES (1, 'student1', 'hash')");
        $this->pdo->exec("INSERT INTO users (id, username, password_hash) VALUES (2, 'student2', 'hash')");

        $this->teamService = new TeamService($this->pdo);
    }

    public function testGetDisplayNameStripsDisambiguator(): void
    {
        $this->assertSame('Alpha', TeamService::getDisplayName('Alpha'));
        $this->assertSame('Alpha', TeamService::getDisplayName('Alpha #2'));
        $this->assertSame('Alpha', TeamService::getDisplayName('Alpha #12345'));
        $this->assertSame('', TeamService::getDisplayName(''));
        $this->assertSame('', TeamService::getDisplayName(null));
    }

    public function testCreateTeamReturnsId(): void
    {
        $id = $this->teamService->createTeam('Alpha');
        $this->assertGreaterThan(0, $id);

        $teams = $this->teamService->listTeams();
        $this->assertCount(1, $teams);
        $this->assertSame('Alpha', $teams[0]['name']);
        $this->assertSame('Alpha', $teams[0]['display_name']);
    }

    public function testCreateDuplicateTeamDisambiguatesInBackground(): void
    {
        $id1 = $this->teamService->createTeam('Alpha');
        $id2 = $this->teamService->createTeam('Alpha');
        $id3 = $this->teamService->createTeam('Alpha');

        $this->assertGreaterThan(0, $id1);
        $this->assertGreaterThan(0, $id2);
        $this->assertGreaterThan(0, $id3);

        $teams = $this->teamService->listTeams();
        $this->assertCount(3, $teams);

        $names = array_column($teams, 'name');
        $displayNames = array_column($teams, 'display_name');

        $this->assertContains('Alpha', $names);
        $this->assertContains('Alpha #2', $names);
        $this->assertContains('Alpha #3', $names);

        foreach ($displayNames as $dn) {
            $this->assertSame('Alpha', $dn);
        }
    }

    public function testUpdateTeamDisambiguatesIfCollision(): void
    {
        $this->teamService->createTeam('Alpha');
        $id2 = $this->teamService->createTeam('Beta');

        // Renaming Beta to Alpha should auto-disambiguate to Alpha #2
        $this->teamService->updateTeam($id2, 'Alpha');

        $teams = $this->teamService->listTeams();
        $names = array_column($teams, 'name');
        $this->assertContains('Alpha', $names);
        $this->assertContains('Alpha #2', $names);
    }

    public function testListUserTeamsReturnsOnlyUserTeamsWithDisplayName(): void
    {
        $t1 = $this->teamService->createTeam('Alpha');
        $t2 = $this->teamService->createTeam('Beta');

        $this->teamService->assignUserToTeam($t1, 1, 3); // User 1 in Team 1
        $this->teamService->assignUserToTeam($t2, 2, 2); // User 2 in Team 2

        $user1Teams = $this->teamService->listUserTeams(1);
        $this->assertCount(1, $user1Teams);
        $this->assertSame($t1, (int)$user1Teams[0]['id']);
        $this->assertSame('Alpha', $user1Teams[0]['name']);
        $this->assertSame('Alpha', $user1Teams[0]['display_name']);
        $this->assertSame('Product Owner', $user1Teams[0]['role_name']);

        $user2Teams = $this->teamService->listUserTeams(2);
        $this->assertCount(1, $user2Teams);
        $this->assertSame($t2, (int)$user2Teams[0]['id']);
        $this->assertSame('Beta', $user2Teams[0]['name']);
        $this->assertSame('Beta', $user2Teams[0]['display_name']);
        $this->assertSame('Developer', $user2Teams[0]['role_name']);
    }
}
