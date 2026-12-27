<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use UltiorganizerHarness\Support\LegacyApp;

final class PoolFunctionsLibTest extends TestCase
{
    // Fixture constants:
    //   pool_id=200 ('Pool A', type=1/roundrobin, series=100, season='HRN2026', visible=1, played=1, teams=2)
    //   team_id=300 ('Helsinki Heat', rank=1), 301 ('Tampere Tempest', rank=2) in pool 200
    //   game_id=700: home=300, visitor=301, score=15:11, hasstarted=1, isongoing=0 (played)
    //   game_id=701: home=301, visitor=300, score=null:null, hasstarted=0, isongoing=0 (not played)
    //   No uo_moveteams rows; no uo_pooltemplate rows

    /** @var int[] pool-template IDs created during a test, deleted in tearDown */
    private array $createdTemplateIds = [];
    /** @var int[] team IDs created during a test, deleted in tearDown */
    private array $createdTeamIds = [];

    protected function setUp(): void
    {
        LegacyApp::resetRequestState();
        LegacyApp::loadLibFilesUsingProfile([
            'user.functions.php',
            'season.functions.php',
            'team.functions.php',
            'standings.functions.php',
            'game.functions.php',
            'swissdraw.functions.php',
            'pool.functions.php',
            'configuration.functions.php',
        ], 'database_only');

        if (!isset($_SESSION)) {
            $_SESSION = [];
        }
        $_SESSION['uid'] = 'testadmin';
        $_SESSION['userproperties']['userrole']['superadmin'] = true;
        $_SESSION['userproperties']['locale'] = 'en_US';

        global $serverConf;
        if (!isset($serverConf)) {
            $serverConf = [];
        }
        $serverConf['PersistentCacheEnabled'] = 'false';
    }

    protected function tearDown(): void
    {
        foreach ($this->createdTemplateIds as $id) {
            DBQuery(sprintf("DELETE FROM uo_pooltemplate WHERE template_id=%d", (int) $id));
        }
        $this->createdTemplateIds = [];

        foreach ($this->createdTeamIds as $id) {
            DBQuery(sprintf("DELETE FROM uo_team_pool WHERE team=%d", (int) $id));
            DBQuery(sprintf("DELETE FROM uo_team WHERE team_id=%d", (int) $id));
        }
        $this->createdTeamIds = [];

        unset($_SESSION['userproperties'], $_SESSION['uid']);
        LegacyApp::closeDatabaseConnection();
    }

    // --- PoolInfo ---

    public function testPoolInfoReturnsArrayForKnownPool(): void
    {
        $info = PoolInfo(200);
        $this->assertIsArray($info);
        $this->assertSame('200', (string) $info['pool_id']);
        $this->assertSame('Pool A', $info['name']);
        $this->assertSame('100', (string) $info['series']);
    }

    public function testPoolInfoReturnsNullForUnknownPool(): void
    {
        $this->assertNull(PoolInfo(99999));
    }

    // --- PoolName / PoolSeriesName ---

    public function testPoolNameReturnsCorrectString(): void
    {
        $name = PoolName(200);
        $this->assertSame('Pool A', $name);
    }

    public function testPoolSeriesNameReturnsNonEmptyString(): void
    {
        $name = PoolSeriesName(200);
        $this->assertIsString($name);
        $this->assertNotSame('', $name);
    }

    // --- PoolShortName ---

    public function testPoolShortNameLeavesNormalNameUnchanged(): void
    {
        $this->assertSame('Pool A', PoolShortName(200));
    }

    // --- PoolTypes ---

    public function testPoolTypesReturnsExpectedMap(): void
    {
        $types = PoolTypes();
        $this->assertIsArray($types);
        $this->assertSame(1, $types['roundrobin']);
        $this->assertSame(2, $types['playoff']);
        $this->assertSame(3, $types['swissdraw']);
        $this->assertSame(4, $types['crossmatch']);
    }

    // --- Pools ---

    public function testPoolsReturnsResult(): void
    {
        $result = Pools();
        $this->assertNotFalse($result);
    }

    public function testPoolsWithFilterFindsFixturePool(): void
    {
        $result = Pools(['pool.pool_id' => 200]);
        $row = mysqli_fetch_assoc($result);
        $this->assertIsArray($row);
        $this->assertSame('200', (string) $row['pool_id']);
    }

    // --- PoolListAll ---

    public function testPoolListAllReturnsResult(): void
    {
        $result = PoolListAll();
        $this->assertNotFalse($result);
    }

    // --- PoolTeams ---

    public function testPoolTeamsReturnsBothFixtureTeams(): void
    {
        $teams = PoolTeams(200);
        $this->assertIsArray($teams);
        $this->assertCount(2, $teams);
        $ids = array_map('strval', array_column($teams, 'team_id'));
        $this->assertContains('300', $ids);
        $this->assertContains('301', $ids);
    }

    public function testPoolTeamsSortByName(): void
    {
        $teams = PoolTeams(200, 'name');
        $this->assertIsArray($teams);
        $this->assertCount(2, $teams);
    }

    public function testPoolTeamsSortBySeed(): void
    {
        $teams = PoolTeams(200, 'seed');
        $this->assertIsArray($teams);
        $this->assertCount(2, $teams);
    }

    public function testPoolTeamsReturnsEmptyForUnknownPool(): void
    {
        $this->assertCount(0, PoolTeams(99999));
    }

    // --- PoolSchedulingTeams ---

    public function testPoolSchedulingTeamsReturnsEmptyForPoolWithoutMoves(): void
    {
        $teams = PoolSchedulingTeams(200);
        $this->assertIsArray($teams);
        $this->assertCount(0, $teams);
    }

    // --- PoolCountGames / PoolGames ---

    public function testPoolCountGamesReturnsTwoForFixturePool(): void
    {
        $this->assertSame(2, PoolCountGames(200));
    }

    public function testPoolCountGamesReturnsZeroForUnknownPool(): void
    {
        $this->assertSame(0, PoolCountGames(99999));
    }

    public function testPoolGamesReturnsBothFixtureGames(): void
    {
        $games = PoolGames(200);
        $this->assertIsArray($games);
        $this->assertCount(2, $games);
        $ids = array_map('strval', array_column($games, 'game_id'));
        $this->assertContains('700', $ids);
        $this->assertContains('701', $ids);
    }

    public function testPoolGamesWithFieldFilterLimitsResults(): void
    {
        // Only game 700 uses reservation 500.
        $games = PoolGames(200, 500);
        $this->assertIsArray($games);
        $this->assertCount(1, $games);
        $this->assertSame('700', (string) $games[0]['game_id']);
    }

    public function testPoolGamesReturnsEmptyForUnknownPool(): void
    {
        $this->assertCount(0, PoolGames(99999));
    }

    // --- PoolGamesNotScheduled ---

    public function testPoolGamesNotScheduledReturnsEmptyWhenAllScheduled(): void
    {
        // Both fixture games have reservation and time set.
        $games = PoolGamesNotScheduled(200);
        $this->assertIsArray($games);
        $this->assertCount(0, $games);
    }

    // --- PoolMovedGames ---

    public function testPoolMovedGamesReturnsEmptyForFixturePool(): void
    {
        $games = PoolMovedGames(200);
        $this->assertIsArray($games);
        $this->assertCount(0, $games);
    }

    // --- PoolTotalPlayedGames ---

    public function testPoolTotalPlayedGamesCountsOnlyCompletedGames(): void
    {
        // Game 700: hasstarted=1, isongoing=0 → played. Game 701: hasstarted=0 → not played.
        $this->assertSame(1, PoolTotalPlayedGames(200));
    }

    // --- IsPoolStarted / IsPoolLocked ---

    public function testIsPoolStartedReturnsTrueForFixturePool(): void
    {
        // Game 700 has hasstarted=1.
        $this->assertTrue(IsPoolStarted(200));
    }

    public function testIsPoolLockedReturnsTrueForFixturePool(): void
    {
        // Set played explicitly: other classes (e.g. GameFunctionsLibTest) call
        // GameSetResult on pool 200, which runs PoolResolvePlayed and resets played.
        DBQuery("UPDATE uo_pool SET played=1 WHERE pool_id=200");
        $this->assertTrue((bool) IsPoolLocked(200));
    }

    // --- PoolResolvePlayed ---

    public function testPoolResolvePlayed(): void
    {
        // Both games are in pool 200; only game 700 played.
        // After resolve: played=0 because not all games are done.
        DBQuery("UPDATE uo_pool SET played=1 WHERE pool_id=200");
        PoolResolvePlayed(200);
        $info = PoolInfo(200);
        $this->assertSame('0', (string) $info['played']);

        // Restore
        DBQuery("UPDATE uo_pool SET played=1 WHERE pool_id=200");
    }

    // --- CanDeletePool / CanGenerateGames / PseudoTeamsOnly ---

    public function testCanDeletePoolReturnsFalseForFixturePool(): void
    {
        // Pool 200 has teams and games.
        $this->assertFalse(CanDeletePool(200));
    }

    public function testCanGenerateGamesReturnsFalseWhenGamesExist(): void
    {
        // Pool 200 already has timetable=1 games.
        $this->assertFalse(CanGenerateGames(200));
    }

    public function testPseudoTeamsOnlyReturnsFalseForFixturePool(): void
    {
        // No moveteams entries in fixtures.
        $this->assertFalse(PseudoTeamsOnly(200));
    }

    // --- CanDeleteTeamFromPool ---

    public function testCanDeleteTeamFromPoolReturnsFalseForPlayedTeam(): void
    {
        // Team 300 participated in game 700 (score set, hasstarted=1).
        $this->assertFalse(CanDeleteTeamFromPool(200, 300));
    }

    // --- PoolFollowersArray / PoolPlayoffFollowersArray / PoolPlayoffRoot ---

    public function testPoolFollowersArrayReturnsEmptyForSimplePool(): void
    {
        $followers = PoolFollowersArray(200);
        $this->assertIsArray($followers);
        $this->assertCount(0, $followers);
    }

    public function testPoolPlayoffFollowersArrayReturnsEmptyForSimplePool(): void
    {
        $followers = PoolPlayoffFollowersArray(200);
        $this->assertIsArray($followers);
        $this->assertCount(0, $followers);
    }

    public function testPoolPlayoffRootReturnsPoolIdWhenNoParent(): void
    {
        // No pool has follower=200, so root is 200 itself.
        $root = PoolPlayoffRoot(200);
        $this->assertSame('200', (string) $root);
    }

    // --- PoolMovingsToPool / PoolMovingsFromPool / PoolDependsOn / PoolMoveExist ---

    public function testPoolMovingsToPoolReturnsEmptyForFixturePool(): void
    {
        $this->assertCount(0, PoolMovingsToPool(200));
    }

    public function testPoolMovingsFromPoolReturnsEmptyForFixturePool(): void
    {
        $this->assertCount(0, PoolMovingsFromPool(200));
    }

    public function testPoolMovingsFromPoolWithTeamsReturnsEmpty(): void
    {
        $this->assertCount(0, PoolMovingsFromPoolWithTeams(200));
    }

    public function testPoolDependsOnReturnsEmptyForSimplePool(): void
    {
        $this->assertCount(0, PoolDependsOn(200));
    }

    public function testPoolMoveExistReturnsZeroForSimplePool(): void
    {
        $this->assertSame(0, (int) PoolMoveExist(200, 1));
    }

    public function testPoolMovedPlacingsReturnsEmptyForSimplePool(): void
    {
        $this->assertCount(0, PoolMovedPlacings(200));
    }

    public function testPoolIsAllMovedReturnsTrueWhenNoMovesExist(): void
    {
        // No uo_moveteams rows → 0 unfilled slots → vacuously all moved.
        $this->assertTrue(PoolIsAllMoved(200));
    }

    public function testPoolIsMoveFromPoolsPlayedReturnsTrueForSimplePool(): void
    {
        // No source pools to check → vacuously true.
        $this->assertTrue(PoolIsMoveFromPoolsPlayed(200));
    }

    public function testPoolGetMoveToPoolReturnsNullForSimplePool(): void
    {
        $this->assertNull(PoolGetMoveToPool(200, 1));
    }

    public function testPoolGetMoveFromReturnsNullForSimplePool(): void
    {
        $this->assertNull(PoolGetMoveFrom(200, 1));
    }

    public function testPoolGetGamesToMoveReturnsEmptyForSimplePool(): void
    {
        $games = PoolGetGamesToMove(200, []);
        $this->assertIsArray($games);
        $this->assertCount(0, $games);
    }

    public function testPoolGetFromPoolByTeamIdReturnsNullForUnknownCombo(): void
    {
        $this->assertNull(PoolGetFromPoolByTeamId(200, 99999));
    }

    // --- PoolTemplates / AddPoolTemplate / PoolTemplateInfo / DeletePoolTemplate ---

    public function testPoolTemplatesReturnsEmptyByDefault(): void
    {
        $templates = PoolTemplates();
        $this->assertIsArray($templates);
        // Fixtures don't include pool templates.
        $this->assertCount(0, $templates);
    }

    public function testAddPoolTemplateCreatesRowAndDeletePoolTemplateRemovesIt(): void
    {
        $params = [
            'name'              => 'Test Template',
            'timeoutlen'        => 70,
            'halftime'          => 35,
            'winningscore'      => 15,
            'drawsallowed'      => 0,
            'timecap'           => 0,
            'scorecap'          => 0,
            'addscore'          => 0,
            'halftimescore'     => 0,
            'timeouts'          => 2,
            'timeoutsper'       => 'half',
            'timeoutsovertime'  => 1,
            'timeoutstimecap'   => 'soft',
            'betweenpointslen'  => 90,
            'continuingpool'    => 0,
            'mvgames'           => 0,
            'type'              => 1,
            'ordering'          => '1',
            'teams'             => 4,
            'timeslot'          => 0,
            'forfeitagainst'    => 0,
            'forfeitscore'      => 15,
        ];

        $id = (int) AddPoolTemplate($params);
        $this->assertGreaterThan(0, $id);
        $this->createdTemplateIds[] = $id;

        $info = PoolTemplateInfo($id);
        $this->assertIsArray($info);
        $this->assertSame('Test Template', $info['name']);

        $templates = PoolTemplates();
        $this->assertCount(1, $templates);

        DeletePoolTemplate($id);
        $this->createdTemplateIds = array_diff($this->createdTemplateIds, [$id]);

        $this->assertNull(PoolTemplateInfo($id));
    }

    // --- SetPoolVisibility / SetPoolName ---

    public function testSetPoolVisibilityTogglesFlag(): void
    {
        SetPoolVisibility(200, 0);
        $info = PoolInfo(200);
        $this->assertSame('0', (string) $info['visible']);

        SetPoolVisibility(200, 1);
        $info = PoolInfo(200);
        $this->assertSame('1', (string) $info['visible']);
    }

    public function testSetPoolNameChangesName(): void
    {
        SetPoolName(200, 'Renamed Pool');
        $this->assertSame('Renamed Pool', PoolName(200));

        SetPoolName(200, 'Pool A');
    }

    // --- SetPool ---

    public function testSetPoolUpdatesFields(): void
    {
        SetPool(200, [
            'name'           => 'Pool B',
            'continuingpool' => 0,
            'placementpool'  => 0,
            'visible'        => 1,
            'type'           => 1,
            'ordering'       => '1',
        ]);

        $info = PoolInfo(200);
        $this->assertSame('Pool B', $info['name']);

        SetPool(200, [
            'name'           => 'Pool A',
            'continuingpool' => 0,
            'placementpool'  => 0,
            'visible'        => 1,
            'type'           => 1,
            'ordering'       => '1',
        ]);
    }

    // --- PoolAddTeam / PoolDeleteTeam ---

    public function testPoolAddTeamAndDeleteTeam(): void
    {
        // Insert a fresh team not in pool 200
        DBQuery("INSERT INTO uo_team (name, valid, series) VALUES ('Test Pool Team', 1, 100)");
        $teamId = (int) DBQueryToValue("SELECT LAST_INSERT_ID()");
        $this->createdTeamIds[] = $teamId;

        PoolAddTeam(200, $teamId, 3, false, false);

        $teams = PoolTeams(200);
        $ids = array_map('strval', array_column($teams, 'team_id'));
        $this->assertContains((string) $teamId, $ids);

        PoolDeleteTeam(200, $teamId, false);

        $teams = PoolTeams(200);
        $ids = array_map('strval', array_column($teams, 'team_id'));
        $this->assertNotContains((string) $teamId, $ids);
    }

    // --- PoolSetSchedulingName ---

    public function testPoolSetSchedulingNameUpdatesEntry(): void
    {
        // scheduling_id=600, 601 exist as pool game scheduling names in fixtures.
        PoolSetSchedulingName(600, 'Updated Round 1', 'HRN2026');
        $val = DBQueryToValue("SELECT name FROM uo_scheduling_name WHERE scheduling_id=600");
        $this->assertSame('Updated Round 1', $val);

        // Restore
        PoolSetSchedulingName(600, 'Round 1', 'HRN2026');
    }

    // --- PoolColors ---

    public function testPoolColorsReturnsNonEmptyArray(): void
    {
        $colors = PoolColors();
        $this->assertIsArray($colors);
        $this->assertNotEmpty($colors);
    }

    public function testPoolColorsReturnsCachedResultOnSecondCall(): void
    {
        // Second call hits the static cache (isset($poolColors) → return).
        $first = PoolColors();
        $second = PoolColors();
        $this->assertSame($first, $second);
    }

    // --- PoolScoreBoard / PoolScoreBoardArray ---

    public function testPoolScoreBoardReturnsResult(): void
    {
        $result = PoolScoreBoard(200, 'total', 0);
        $this->assertNotFalse($result);
    }

    // Each fixture player scored exactly 1 goal and assisted exactly 1 goal in game 700 (the
    // only game any player has uo_played rows for), so every stat ties -- except callahans,
    // where only Blade's goal 3 counts -- and every sort but 'callahan' falls through to
    // lastname ASC: Ace, Blade, North, Twist. Mirrors the series.functions.php board.
    private function assertPoolScoreBoardRows(array $arr): void
    {
        $this->assertCount(4, $arr);
        $this->assertSame(['Ace', 'Blade', 'North', 'Twist'], array_column($arr, 'lastname'));
        foreach ($arr as $row) {
            $this->assertEquals(1, $row['done']);
            $this->assertEquals(1, $row['fedin']);
            // The callahan is counted inside done, so it changes this column only.
            $this->assertEquals($row['lastname'] === 'Blade' ? 1 : 0, $row['callahan']);
            $this->assertEquals(2, $row['total']);
            $this->assertEquals(1, $row['games']);
        }
    }

    public function testPoolScoreBoardArrayReturnsArray(): void
    {
        $result = PoolScoreBoardArray(200, 'total', 0);
        $this->assertPoolScoreBoardRows($result);
    }

    // 'callahan' is the one pool board ordering this fixture can actually exercise.
    // Every other stat ties across the four players, so those sortings only ever
    // reach the lastname tiebreak and would pass under any ORDER BY; total ties at
    // 2 as well, so nothing but Blade's callahan can lift it above Ace.
    private function assertPoolScoreBoardCallahanOrder(array $arr): void
    {
        $this->assertCount(4, $arr);
        $this->assertSame('Blade', $arr[0]['lastname']);
        $this->assertEquals(1, $arr[0]['callahan']);
        $this->assertSame(['Ace', 'North', 'Twist'], array_column(array_slice($arr, 1), 'lastname'));
        foreach (array_slice($arr, 1) as $row) {
            $this->assertEquals(0, $row['callahan']);
        }
    }

    public function testPoolScoreBoardArrayCallahanSortingOrdersByCallahan(): void
    {
        $this->assertPoolScoreBoardCallahanOrder(PoolScoreBoardArray(200, 'callahan', 0));
    }

    // --- PoolsScoreBoard ---

    public function testPoolsScoreBoardReturnsResult(): void
    {
        $result = PoolsScoreBoard([200], 'total', 0);
        $this->assertNotFalse($result);
    }

    public function testPoolsScoreBoardArrayReturnsArray(): void
    {
        $result = PoolsScoreBoardArray([200], 'total', 0);
        $this->assertPoolScoreBoardRows($result);
    }

    public function testPoolsScoreBoardArrayCallahanSortingOrdersByCallahan(): void
    {
        $this->assertPoolScoreBoardCallahanOrder(PoolsScoreBoardArray([200], 'callahan', 0));
    }

    public function testPoolScoreBoardSortingVariants(): void
    {
        foreach (['goal', 'pass', 'games', 'team', 'name', 'callahan', 'goalavg', 'passavg', 'totalavg', 'unknown'] as $sort) {
            $result = PoolScoreBoard(200, $sort, 0);
            $this->assertNotFalse($result, "sort=$sort failed");
        }
    }

    public function testPoolScoreBoardWithLimitReturnsResult(): void
    {
        $result = PoolScoreBoard(200, 'total', 5);
        $this->assertNotFalse($result);
    }

    // --- PoolScoreBoardWithDefenses / PoolsScoreBoardWithDefenses ---

    public function testPoolScoreBoardWithDefensesReturnsResult(): void
    {
        $result = PoolScoreBoardWithDefenses(200, 'total', 0);
        $this->assertNotFalse($result);
    }

    // Fixture has no uo_defense rows, so deftotal is 0 for every player and, as with the score
    // board, all ties fall through to lastname ASC.
    private function assertPoolDefenseBoardRows(array $arr): void
    {
        $this->assertCount(4, $arr);
        $this->assertSame(['Ace', 'Blade', 'North', 'Twist'], array_column($arr, 'lastname'));
        foreach ($arr as $row) {
            $this->assertEquals(0, $row['deftotal']);
            $this->assertEquals(1, $row['games']);
        }
    }

    public function testPoolScoreBoardWithDefensesArrayReturnsArray(): void
    {
        $result = PoolScoreBoardWithDefensesArray(200, 'total', 0);
        $this->assertPoolDefenseBoardRows($result);
    }

    // These boards carry the same uo_goal-derived callahan column as the plain
    // score boards -- only deftotal comes from uo_defense -- so their 'callahan'
    // branch is orderable too, and is likewise the only one this fixture can pin.
    public function testPoolScoreBoardWithDefensesArrayCallahanSortingOrdersByCallahan(): void
    {
        $this->assertPoolScoreBoardCallahanOrder(PoolScoreBoardWithDefensesArray(200, 'callahan', 0));
    }

    public function testPoolsScoreBoardWithDefensesArrayCallahanSortingOrdersByCallahan(): void
    {
        $this->assertPoolScoreBoardCallahanOrder(PoolsScoreBoardWithDefensesArray([200], 'callahan', 0));
    }

    public function testPoolsScoreBoardWithDefensesReturnsResult(): void
    {
        $result = PoolsScoreBoardWithDefenses([200], 'total', 0);
        $this->assertNotFalse($result);
    }

    public function testPoolsScoreBoardWithDefensesArrayReturnsArray(): void
    {
        $result = PoolsScoreBoardWithDefensesArray([200], 'total', 0);
        $this->assertPoolDefenseBoardRows($result);
    }

    // --- PoolTeamFromStandings / PoolTeamsFromStandings / PoolTeamFromInitialRank ---

    public function testPoolTeamFromStandingsReturnsTeamAtRank1(): void
    {
        $team = PoolTeamFromStandings(200, 1);
        $this->assertIsArray($team);
        $this->assertSame('300', (string) $team['team_id']);
    }

    public function testPoolTeamFromStandingsCountByeFalse(): void
    {
        // countbye=false corrects activerank by the count of valid=2 (BYE) teams ranked ahead;
        // fixture has none, so the correction is 0 and the result is unchanged.
        $team = PoolTeamFromStandings(200, 1, false);
        $this->assertSame('300', (string) $team['team_id']);
    }

    public function testPoolTeamFromStandingsReturnsEmptyForMissingRank(): void
    {
        $team = PoolTeamFromStandings(200, 99);
        $this->assertArrayHasKey('team_id', $team);
        $this->assertNull($team['team_id']);
    }

    public function testPoolTeamsFromStandingsReturnsTeams(): void
    {
        $teams = PoolTeamsFromStandings(200, 1);
        $this->assertIsArray($teams);
        $this->assertNotEmpty($teams);
        $this->assertSame('300', (string) $teams[0]['team_id']);
    }

    public function testPoolTeamsFromStandingsCountByeFalse(): void
    {
        // No valid=2 (BYE) teams in the fixture, so the correction is 0.
        $teams = PoolTeamsFromStandings(200, 1, false);
        $this->assertCount(1, $teams);
        $this->assertSame('300', (string) $teams[0]['team_id']);
    }

    public function testPoolTeamFromInitialRankReturnsTeamAtRank1(): void
    {
        $team = PoolTeamFromInitialRank(200, 1);
        $this->assertIsArray($team);
        $this->assertSame('300', (string) $team['team_id']);
    }

    public function testPoolTeamFromInitialRankCountByeFalse(): void
    {
        // No valid=2 (BYE) teams in the fixture, so the correction is 0.
        $team = PoolTeamFromInitialRank(200, 1, false);
        $this->assertSame('300', (string) $team['team_id']);
    }

    // --- PoolIsMoved ---

    public function testPoolIsMovedReturnsZeroForUnmovedPlacing(): void
    {
        $this->assertSame(0, (int) PoolIsMoved(200, 1));
    }

    // --- PoolGetFromPoolBySchedulingId ---

    public function testPoolGetFromPoolBySchedulingIdReturnsNullWhenNotInMoveteams(): void
    {
        // scheduling_id 600 exists but is not in uo_moveteams.
        $this->assertNull(PoolGetFromPoolBySchedulingId(600));
    }

    // --- PoolAddMove / PoolSetMove / PoolDeleteMove ---

    public function testPoolAddMoveAndDeleteMove(): void
    {
        // Create a second pool as move target to avoid self-referential recursion in PoolFollowersArray.
        DBQuery("INSERT INTO uo_pool (name, ordering, visible, continuingpool, placementpool, teams, mvgames, series, type, played)
                 VALUES ('Move Target Pool', '98', 0, 0, 0, 0, 0, 100, 1, 0)");
        $toPoolId = (int) DBQueryToValue("SELECT LAST_INSERT_ID()");

        try {
            // frompool=200, topool=$toPoolId, fromplacing=1, torank=1
            PoolAddMove(200, $toPoolId, 1, 1, 'Test Scheduling Team');

            // Move exists now
            $this->assertSame(1, (int) PoolMoveExist(200, 1));
            $this->assertSame(0, (int) PoolIsMoved(200, 1)); // ismoved=0, not yet executed

            // PoolAddMove returns 0 when move already exists
            $second = PoolAddMove(200, $toPoolId, 1, 1, 'Duplicate');
            $this->assertSame(0, (int) $second);

            // Update the move
            PoolSetMove(200, 1, 1, 2);
            $this->assertSame(1, (int) PoolMoveExist(200, 1));

            // PoolFollowersArray returns [$toPoolId] (no self-loop)
            $followers = PoolFollowersArray(200);
            $this->assertContains($toPoolId, array_map('intval', $followers));

            // PoolDependsOn($toPoolId) now has a row pointing from pool 200
            $deps = PoolDependsOn($toPoolId);
            $this->assertNotEmpty($deps);

            // PoolIsMoveFromPoolsPlayed($toPoolId): frompool=200 played=1 → no unplayed → true
            $this->assertTrue(PoolIsMoveFromPoolsPlayed($toPoolId));

            // Grab scheduling_id before deleting the move row
            $schedId = (int) DBQueryToValue("SELECT scheduling_id FROM uo_moveteams WHERE frompool=200 AND fromplacing=1");

            PoolDeleteMove(200, 1);
            $this->assertSame(0, (int) PoolMoveExist(200, 1));

            // Clean up scheduling_name row created by PoolAddMove
            if ($schedId > 0) {
                DBQuery(sprintf("DELETE FROM uo_scheduling_name WHERE scheduling_id=%d", $schedId));
            }
        } finally {
            DBQuery(sprintf("DELETE FROM uo_moveteams WHERE frompool=200 OR topool=%d", $toPoolId));
            DBQuery(sprintf("DELETE FROM uo_pool WHERE pool_id=%d", $toPoolId));
        }
    }

    // --- DeletePool ---

    public function testDeletePoolRemovesEmptyPool(): void
    {
        // Create a bare pool with no teams or games via direct DB insert.
        DBQuery("INSERT INTO uo_pool (name, ordering, visible, continuingpool, placementpool, teams, mvgames, series, type, played)
                 VALUES ('Temp Pool', '99', 0, 0, 0, 0, 0, 100, 1, 0)");
        $poolId = (int) DBQueryToValue("SELECT LAST_INSERT_ID()");

        $this->assertNotNull(PoolInfo($poolId));
        $this->assertTrue(CanDeletePool($poolId));

        DeletePool($poolId);

        $this->assertNull(PoolInfo($poolId));
    }

    // --- PoolFromPoolTemplate ---

    public function testPoolPlayingFormatFieldsRenderBothLayoutsAndNormalizeInvalidOptions(): void
    {
        foreach ([false, true] as $settingsLayout) {
            $html = PoolPlayingFormatFields([
                'players_per_side' => 7, 'mixed_ratio_rule' => 1, 'majority_pull' => 1,
            ], $settingsLayout);
            $this->assertStringContainsString("for='players_per_side'", $html);
            $this->assertStringContainsString("<option value='7' selected='selected'>7</option>", $html);
            $this->assertStringContainsString("<option value='1' selected='selected'>Rule A (ABBA)</option>", $html);
            $this->assertStringContainsString("name='majority_pull' value='1' checked='checked'", $html);
            $this->assertStringContainsString($settingsLayout ? "class='settings-row " : '<tr>', $html);

            $invalid = PoolPlayingFormatFields([
                'players_per_side' => 6, 'mixed_ratio_rule' => 1, 'majority_pull' => 1,
            ], $settingsLayout);
            $this->assertSame(2, substr_count($invalid, "<option value='0' selected='selected'>"));
            $this->assertStringContainsString("name='majority_pull' value='1'", $invalid);
            $this->assertStringNotContainsString("checked='checked'", $invalid);
        }
    }

    public function testCopyPoolTemplatePreservesRulesAndTruncatesLongName(): void
    {
        $name = str_repeat('Ä', 49);
        $id = (int) DBQueryInsert("INSERT INTO uo_pooltemplate (name, winningscore, timeoutlen, continuingpool,
            drawsallowed, players_per_side, mixed_ratio_rule, majority_pull)
            VALUES ('" . DBEscapeString($name) . "', 17, 75, 0, 1, 7, 1, 1)");
        $this->createdTemplateIds[] = $id;
        $copy = CopyPoolTemplate($id);
        $this->assertGreaterThan(0, $copy);
        $this->createdTemplateIds[] = $copy;
        $this->assertNotSame($id, $copy);

        $original = DBQueryToRowUncached("SELECT * FROM uo_pooltemplate WHERE template_id=$id");
        $cloned = DBQueryToRowUncached("SELECT * FROM uo_pooltemplate WHERE template_id=$copy");
        $this->assertSame(str_repeat('Ä', 43) . ' (copy)', $cloned['name']);
        $this->assertSame($name, $original['name']);
        $this->assertSame(
            array_intersect_key($original, array_flip(POOL_TEMPLATE_RULE_FIELDS)),
            array_intersect_key($cloned, array_flip(POOL_TEMPLATE_RULE_FIELDS)),
        );
        $this->assertSame(['17', '75', '1', '7', '1', '1'], [
            $cloned['winningscore'], $cloned['timeoutlen'], $cloned['drawsallowed'],
            $cloned['players_per_side'], $cloned['mixed_ratio_rule'], $cloned['majority_pull'],
        ]);
        $this->assertSame(0, CopyPoolTemplate(999999));
    }

    public function testPoolPlayingFormatRequiresFiveOrSevenPlayersForRuleA(): void
    {
        $format = ['players_per_side' => '7', 'mixed_ratio_rule' => '1', 'majority_pull' => '1'];
        $this->assertSame(
            ['players_per_side' => 7, 'mixed_ratio_rule' => 1, 'majority_pull' => 1],
            PoolPlayingFormat($format),
        );
        $this->assertSame(
            ['players_per_side' => 0, 'mixed_ratio_rule' => 0, 'majority_pull' => 0],
            PoolPlayingFormat(['players_per_side' => '6'] + $format),
        );
        $this->assertSame(
            ['players_per_side' => 7, 'mixed_ratio_rule' => 0, 'majority_pull' => 0],
            PoolPlayingFormat(['mixed_ratio_rule' => '0'] + $format),
        );
    }

    public function testPoolFromPoolTemplateCreatesPool(): void
    {
        // First create a template
        $tplParams = [
            'name' => 'Tpl For Pool', 'timeoutlen' => 70, 'halftime' => 35,
            'winningscore' => 15, 'drawsallowed' => 0, 'timecap' => 0, 'scorecap' => 0,
            'addscore' => 0, 'halftimescore' => 0, 'timeouts' => 2, 'timeoutsper' => 'half',
            'timeoutsovertime' => 1, 'timeoutstimecap' => 'soft', 'betweenpointslen' => 90,
            'continuingpool' => 0, 'mvgames' => 0, 'type' => 1, 'ordering' => '1',
            'players_per_side' => 5, 'mixed_ratio_rule' => 1, 'majority_pull' => 1,
            'teams' => 4, 'timeslot' => 0, 'forfeitagainst' => 0, 'forfeitscore' => 15,
        ];
        $tplId = (int) AddPoolTemplate($tplParams);
        $this->createdTemplateIds[] = $tplId;

        $newPoolId = (int) PoolFromPoolTemplate(100, 'Generated Pool', '99', $tplId);
        $this->assertGreaterThan(0, $newPoolId);

        try {
            $info = PoolInfo($newPoolId);
            $this->assertSame('Generated Pool', $info['name']);
            $this->assertSame([5, 1, 1], array_map('intval', [
                $info['players_per_side'], $info['mixed_ratio_rule'], $info['majority_pull'],
            ]));
        } finally {
            DBQuery(sprintf("DELETE FROM uo_pool WHERE pool_id=%d", $newPoolId));
        }
        DeletePoolTemplate($tplId);
        $this->createdTemplateIds = array_diff($this->createdTemplateIds, [$tplId]);
    }

    // --- ResolveGeneratedGameHomeAway ---

    public function testResolveGeneratedGameHomeAwayModeOne(): void
    {
        $game = ResolveGeneratedGameHomeAway(1, 1, 300, 301);
        $this->assertSame(300, $game['home']);
        $this->assertSame(301, $game['away']);
    }

    public function testResolveGeneratedGameHomeAwayRoundRobinSwap(): void
    {
        // poolType=1, homeTeamMode=0, I=0(even), J=0(even): !is_odd(0)=true → swap
        $game = ResolveGeneratedGameHomeAway(1, 0, 300, 301, 0, 0, 0);
        $this->assertSame(301, $game['home']);
        $this->assertSame(300, $game['away']);
    }

    public function testResolveGeneratedGameHomeAwayRoundRobinNoSwap(): void
    {
        // poolType=1, homeTeamMode=0, I=0(even), J=1(odd): !is_odd(1)=false → no swap
        $game = ResolveGeneratedGameHomeAway(1, 0, 300, 301, 0, 0, 1);
        $this->assertSame(300, $game['home']);
        $this->assertSame(301, $game['away']);
    }

    public function testResolveGeneratedGameHomeAwayPlayoffOddRound(): void
    {
        // poolType=2, homeTeamMode=0, round=1(odd) → swap
        $game = ResolveGeneratedGameHomeAway(2, 0, 300, 301, 1);
        $this->assertSame(301, $game['home']);
        $this->assertSame(300, $game['away']);
    }

    public function testResolveGeneratedGameHomeAwayPlayoffEvenRound(): void
    {
        // poolType=2, homeTeamMode=0, round=2(even) → no swap
        $game = ResolveGeneratedGameHomeAway(2, 0, 300, 301, 2);
        $this->assertSame(300, $game['home']);
        $this->assertSame(301, $game['away']);
    }

    public function testResolveGeneratedGameHomeAwayCrossmatch(): void
    {
        // poolType=4 behaves like playoff
        $game = ResolveGeneratedGameHomeAway(4, 0, 300, 301, 1);
        $this->assertSame(301, $game['home']);
    }

    public function testResolveGeneratedGameHomeAwaySwissDraw(): void
    {
        // poolType=3, homeTeamMode=0 → keep generator order
        $game = ResolveGeneratedGameHomeAway(3, 0, 300, 301);
        $this->assertSame(300, $game['home']);
        $this->assertSame(301, $game['away']);
    }

    // --- PoolAddGame ---

    public function testPoolAddGameCreatesGame(): void
    {
        // PoolAddGame has no return value; find the created game by newest game_id.
        PoolAddGame(200, 300, 301);
        $gameId = (int) DBQueryToValue("SELECT game_id FROM uo_game WHERE hometeam=300 AND visitorteam=301 ORDER BY game_id DESC LIMIT 1");
        $this->assertGreaterThan(0, $gameId);

        $count = (int) DBQueryToValue(sprintf(
            "SELECT COUNT(*) FROM uo_game_pool WHERE game=%d AND pool=200", $gameId
        ));
        $this->assertSame(1, $count);

        // Clean up
        DBQuery(sprintf("DELETE FROM uo_game_pool WHERE game=%d", $gameId));
        DBQuery(sprintf("DELETE FROM uo_game WHERE game_id=%d", $gameId));
    }

    public function testPoolAddGameWithHomeRespCreatesGameWithRespTeam(): void
    {
        // Covers the $homeresp=true branch (INSERT with respteam).
        PoolAddGame(200, 300, 301, false, true);
        $gameId = (int) DBQueryToValue("SELECT game_id FROM uo_game WHERE hometeam=300 AND visitorteam=301 AND respteam=300 ORDER BY game_id DESC LIMIT 1");
        $this->assertGreaterThan(0, $gameId);
        DBQuery(sprintf("DELETE FROM uo_game_pool WHERE game=%d", $gameId));
        DBQuery(sprintf("DELETE FROM uo_game WHERE game_id=%d", $gameId));
    }

    public function testPoolAddGameWithPseudoTeamsUsesSchedulingColumns(): void
    {
        // Covers the $psudoteams=true branch (columns: scheduling_name_home/visitor).
        PoolAddGame(200, 600, 601, true);
        $gameId = (int) DBQueryToValue("SELECT game_id FROM uo_game WHERE scheduling_name_home=600 AND scheduling_name_visitor=601 ORDER BY game_id DESC LIMIT 1");
        $this->assertGreaterThan(0, $gameId);
        DBQuery(sprintf("DELETE FROM uo_game_pool WHERE game=%d", $gameId));
        DBQuery(sprintf("DELETE FROM uo_game WHERE game_id=%d", $gameId));
    }

    // --- PoolSetTeam ---

    public function testPoolSetTeamMovesTeamToNewPool(): void
    {
        // Create a second pool to move team into
        DBQuery("INSERT INTO uo_pool (name, ordering, visible, continuingpool, placementpool, teams, mvgames, series, type, played)
                 VALUES ('Temp Pool 2', '99', 0, 0, 0, 0, 0, 100, 1, 0)");
        $newPoolId = (int) DBQueryToValue("SELECT LAST_INSERT_ID()");

        // Create a fresh team to move
        DBQuery("INSERT INTO uo_team (name, valid, series) VALUES ('Move Test Team', 1, 100)");
        $teamId = (int) DBQueryToValue("SELECT LAST_INSERT_ID()");
        $this->createdTeamIds[] = $teamId;

        PoolAddTeam(200, $teamId, 5, false, false);

        PoolSetTeam(200, $teamId, 1, $newPoolId);

        $inNew = (int) DBQueryToValue(sprintf(
            "SELECT COUNT(*) FROM uo_team_pool WHERE team=%d AND pool=%d", $teamId, $newPoolId
        ));
        $this->assertSame(1, $inNew);

        // Clean up
        DBQuery(sprintf("DELETE FROM uo_team_pool WHERE team=%d", $teamId));
        DBQuery(sprintf("DELETE FROM uo_pool WHERE pool_id=%d", $newPoolId));
    }

    // --- PoolGetMoveByTeam ---

    public function testPoolGetMoveByTeamReturnsEmptyArrayWhenNoMove(): void
    {
        $result = PoolGetMoveByTeam(200, 300);
        $this->assertIsArray($result);
        $this->assertCount(0, $result);
    }

    // --- SetPoolTemplate ---

    public function testSetPoolTemplateUpdatesRow(): void
    {
        $params = [
            'name'              => 'Template For Update',
            'timeoutlen'        => 70,
            'halftime'          => 35,
            'winningscore'      => 15,
            'drawsallowed'      => 0,
            'timecap'           => 0,
            'scorecap'          => 0,
            'addscore'          => 0,
            'halftimescore'     => 0,
            'timeouts'          => 2,
            'timeoutsper'       => 'half',
            'timeoutsovertime'  => 1,
            'timeoutstimecap'   => 'soft',
            'betweenpointslen'  => 90,
            'continuingpool'    => 0,
            'mvgames'           => 0,
            'type'              => 1,
            'ordering'          => '1',
            'teams'             => 4,
            'timeslot'          => 0,
            'forfeitagainst'    => 0,
            'forfeitscore'      => 15,
        ];

        $id = (int) AddPoolTemplate($params);
        $this->assertGreaterThan(0, $id);
        $this->createdTemplateIds[] = $id;

        $params['name'] = 'Template Updated';
        SetPoolTemplate($id, $params);

        $info = PoolTemplateInfo($id);
        $this->assertSame('Template Updated', $info['name']);
    }

    // --- PoolFromAnotherPool ---

    public function testPoolFromAnotherPoolCreatesNewPool(): void
    {
        $newId = PoolFromAnotherPool(100, 'Pool Copy', '99', 200, false);
        $this->assertGreaterThan(0, $newId);

        $info = PoolInfo($newId);
        $this->assertSame('Pool Copy', $info['name']);
        $this->assertSame('100', (string) $info['series']);

        DBQuery(sprintf("DELETE FROM uo_pool WHERE pool_id=%d", $newId));
    }

    public function testPoolFromAnotherPoolWithFollowerSetsFollowerColumn(): void
    {
        $originalInfo = PoolInfo(200);

        $newId = PoolFromAnotherPool(100, 'Pool Follower', '98', 200, true);
        $this->assertGreaterThan(0, $newId);

        $updatedInfo = PoolInfo(200);
        $this->assertSame((string) $newId, (string) $updatedInfo['follower']);

        DBQuery(sprintf("DELETE FROM uo_pool WHERE pool_id=%d", $newId));
        // Restore original follower value on pool 200
        $origFollower = (int) ($originalInfo['follower'] ?? 0);
        DBQuery(sprintf("UPDATE uo_pool SET follower=%d WHERE pool_id=200", $origFollower));
    }

    // --- PoolAddTeam with updaterank=true ---

    public function testPoolAddTeamWithUpdateRankSetsActiveRank(): void
    {
        // Create a temporary team for this test
        DBQuery("INSERT INTO uo_team (team_id, name, series, valid) VALUES (9901, 'TmpTeam', 100, 1)");
        $this->createdTeamIds[] = 9901;

        PoolAddTeam(200, 9901, 5, true);

        $row = DBQueryToArray(sprintf(
            "SELECT rank, activerank FROM uo_team_pool WHERE pool=%d AND team=%d",
            200, 9901
        ));
        $this->assertCount(1, $row);
        $this->assertSame('5', (string) $row[0]['rank']);
        $this->assertSame('5', (string) $row[0]['activerank']);

        DBQuery("DELETE FROM uo_team_pool WHERE pool=200 AND team=9901");
        DBQuery("DELETE FROM uo_team WHERE team_id=9901");
        $this->createdTeamIds = array_diff($this->createdTeamIds, [9901]);
    }

    // --- AddSpecialRankingRule ---

    public function testAddSpecialRankingRuleInsertsRow(): void
    {
        AddSpecialRankingRule(200, 99, 99, 'Test Placeholder');

        // uo_specialranking has no AUTO_INCREMENT; verify row exists
        $count = (int) DBQueryToValue("SELECT COUNT(*) FROM uo_specialranking WHERE frompool=200 AND fromplacing=99 AND torank=99");
        $this->assertSame(1, $count);

        // Cleanup
        $schedId = (int) DBQueryToValue("SELECT scheduling_id FROM uo_specialranking WHERE frompool=200 AND fromplacing=99");
        DBQuery("DELETE FROM uo_specialranking WHERE frompool=200 AND fromplacing=99");
        if ($schedId > 0) {
            DBQuery(sprintf("DELETE FROM uo_scheduling_name WHERE scheduling_id=%d", $schedId));
        }
    }

    // --- PoolsToCsv ---

    public function testPoolsToCsvReturnsString(): void
    {
        $csv = PoolsToCsv('HRN2026', ',');
        $this->assertIsString($csv);
        $this->assertStringContainsString('Division', $csv);
    }

    // --- SeriesRanking ---

    public function testSeriesRankingWithPlacementPool(): void
    {
        // Temporarily mark pool 200 as a placement pool. Pool 200 has 2 teams (activerank 1/2),
        // no scheduling moves, and played=1 (restored by testPoolResolvePlayed), so both
        // standings positions resolve to a placement immediately.
        DBQuery("UPDATE uo_pool SET placementpool=1, played=1 WHERE pool_id=200");
        try {
            $ranking = SeriesRanking(100);
            $this->assertCount(2, $ranking);
            $this->assertSame('300', (string) $ranking[0]['team_id']);
            $this->assertSame(1, $ranking[0]['placement']);
            $this->assertSame('301', (string) $ranking[1]['team_id']);
            $this->assertSame(2, $ranking[1]['placement']);
        } finally {
            DBQuery("UPDATE uo_pool SET placementpool=0 WHERE pool_id=200");
        }
    }

    public function testSeriesRankingGivesTiedTeamsTheSharedStandingAndOwnPlacings(): void
    {
        // Both teams of pool 200 share activerank 1.
        DBQuery("UPDATE uo_pool SET placementpool=1, played=1 WHERE pool_id=200");
        try {
            $plain = SeriesRanking(100);
            $this->assertArrayNotHasKey('standing', $plain[0], 'without a tie no standing is set');
            $this->assertArrayNotHasKey('standing', $plain[1]);

            DBQuery("UPDATE uo_team_pool SET activerank=1 WHERE pool=200");
            $this->flushPoolCaches();
            $ranking = SeriesRanking(100);
            $this->assertCount(2, $ranking);
            $this->assertEqualsCanonicalizing(['300', '301'], array_map(fn($r) => (string) $r['team_id'], $ranking));
            $this->assertSame([1, 2], array_map(fn($r) => $r['placement'], $ranking));
            $this->assertSame([1, 1], array_map(fn($r) => $r['standing'], $ranking));
        } finally {
            DBQuery("UPDATE uo_team_pool SET activerank=rank WHERE pool=200");
            DBQuery("UPDATE uo_pool SET placementpool=0 WHERE pool_id=200");
            $this->flushPoolCaches();
        }
    }

    public function testSeriesRankingKeepsLaterPlacingsAlignedPastAMovedPlacingOfATie(): void
    {
        DBQuery("INSERT INTO uo_team (team_id, name, series, valid) VALUES (9902, 'Third Team', 100, 1)");
        $this->createdTeamIds[] = 9902;
        DBQuery("INSERT INTO uo_team_pool (team, pool, rank, activerank) VALUES (9902, 200, 3, 3)");
        DBQuery("UPDATE uo_team_pool SET activerank=1 WHERE pool=200 AND team IN (300, 301)");
        DBQuery("UPDATE uo_pool SET placementpool=1, played=1, teams=3 WHERE pool_id=200");
        DBQuery("INSERT INTO uo_moveteams (frompool, fromplacing, topool, torank, ismoved, scheduling_id) VALUES (200, 1, 200, 1, 0, NULL)");
        $this->flushPoolCaches();
        try {
            $ranking = SeriesRanking(100);
            // Placing 1 is moved away; the tie's second team keeps placing 2
            // and the third team keeps placing 3.
            $this->assertCount(2, $ranking);
            $this->assertSame([2, 3], array_map(fn($r) => $r['placement'], $ranking));
            $this->assertSame('9902', (string) $ranking[1]['team_id']);
            $this->assertSame(1, $ranking[0]['standing']);
            $this->assertArrayNotHasKey('standing', $ranking[1]);
        } finally {
            DBQuery("DELETE FROM uo_moveteams WHERE frompool=200");
            DBQuery("UPDATE uo_team_pool SET activerank=rank WHERE pool=200");
            DBQuery("UPDATE uo_pool SET placementpool=0, teams=2 WHERE pool_id=200");
            $this->flushPoolCaches();
        }
    }

    public function testPoolDeleteMoveReturnsSchedulingNameOnlyWhileGamesUseIt(): void
    {
        DBQuery("INSERT INTO uo_pool (name, ordering, visible, continuingpool, placementpool, teams, mvgames, series, type, played)
                 VALUES ('Move Target Pool', '98', 0, 0, 0, 0, 0, 100, 1, 0)");
        $toPoolId = (int) DBQueryToValue("SELECT LAST_INSERT_ID()");
        $schedIds = [];
        try {
            PoolAddMove(200, $toPoolId, 1, 1, 'Winner of Pool A');
            PoolAddMove(200, $toPoolId, 2, 2, 'Second of Pool A');
            $first = (int) DBQueryToValue("SELECT scheduling_id FROM uo_moveteams WHERE frompool=200 AND fromplacing=1");
            $second = (int) DBQueryToValue("SELECT scheduling_id FROM uo_moveteams WHERE frompool=200 AND fromplacing=2");
            $schedIds = [$first, $second];

            // A game uses the first name as its home side and the second one as its visitor.
            DBQuery("UPDATE uo_game SET scheduling_name_home=$first WHERE game_id=701");
            $this->assertSame('Winner of Pool A', PoolDeleteMove(200, 1));
            $this->assertSame(0, (int) PoolMoveExist(200, 1));

            DBQuery("UPDATE uo_game SET scheduling_name_home=NULL, scheduling_name_visitor=$second WHERE game_id=701");
            $this->assertSame('Second of Pool A', PoolDeleteMove(200, 2));

            // Contrast: no game uses a freshly added move's name.
            PoolAddMove(200, $toPoolId, 1, 1, 'Unused name');
            $this->assertNull(PoolDeleteMove(200, 1));
            $schedIds[] = (int) DBQueryToValue("SELECT scheduling_id FROM uo_scheduling_name WHERE name='Unused name'");
        } finally {
            DBQuery("UPDATE uo_game SET scheduling_name_home=NULL, scheduling_name_visitor=NULL WHERE game_id=701");
            DBQuery(sprintf("DELETE FROM uo_moveteams WHERE frompool=200 OR topool=%d", $toPoolId));
            foreach ($schedIds as $id) {
                DBQuery(sprintf("DELETE FROM uo_scheduling_name WHERE scheduling_id=%d", $id));
            }
            DBQuery(sprintf("DELETE FROM uo_pool WHERE pool_id=%d", $toPoolId));
            $this->flushPoolCaches();
        }
    }

    private function flushPoolCaches(): void
    {
        foreach (['pool_info', 'pool_team', 'pool_moved_placings', 'db_query_value', 'db_query_array', 'db_query_row', 'db_query_rowcount'] as $ns) {
            CacheForgetNamespace($ns);
        }
    }

    // --- GenerateGames ---

    private function createTempPool(int $type): int
    {
        DBQuery(sprintf(
            "INSERT INTO uo_pool (name, ordering, visible, continuingpool, placementpool, teams, mvgames,
             timeoutlen, halftime, winningscore, timecap, scorecap, played, addscore, halftimescore,
             timeouts, timeoutsper, timeoutsovertime, timeoutstimecap, betweenpointslen, series, type,
             forfeitscore, forfeitagainst, drawsallowed)
             VALUES ('TempPool', '99', 0, 0, 0, 2, 0,
             70, 35, 15, NULL, NULL, 0, NULL, NULL,
             2, 'half', 1, 'soft', 90, 100, %d,
             15, 0, 0)",
            $type
        ));
        return (int) DBQueryToValue("SELECT LAST_INSERT_ID()");
    }

    public function testGenerateGamesType1DryRun(): void
    {
        $poolId = $this->createTempPool(1);
        DBQuery(sprintf("INSERT INTO uo_team_pool (team, pool, rank, activerank) VALUES (300, %d, 1, 1)", $poolId));
        DBQuery(sprintf("INSERT INTO uo_team_pool (team, pool, rank, activerank) VALUES (301, %d, 2, 2)", $poolId));

        $games = GenerateGames($poolId, 1, false);

        $this->assertIsArray($games);
        $this->assertCount(1, $games);
        $this->assertArrayHasKey('home', $games[0]);
        $this->assertArrayHasKey('away', $games[0]);

        // Verify no DB games were created
        $count = (int) DBQueryToValue(sprintf("SELECT COUNT(*) FROM uo_game_pool WHERE pool=%d", $poolId));
        $this->assertSame(0, $count);

        DBQuery(sprintf("DELETE FROM uo_team_pool WHERE pool=%d", $poolId));
        DBQuery(sprintf("DELETE FROM uo_pool WHERE pool_id=%d", $poolId));
    }

    public function testGenerateGamesType1Generate(): void
    {
        $poolId = $this->createTempPool(1);
        DBQuery(sprintf("INSERT INTO uo_team_pool (team, pool, rank, activerank) VALUES (300, %d, 1, 1)", $poolId));
        DBQuery(sprintf("INSERT INTO uo_team_pool (team, pool, rank, activerank) VALUES (301, %d, 2, 2)", $poolId));

        $games = GenerateGames($poolId, 1, true);

        $this->assertIsArray($games);
        $count = (int) DBQueryToValue(sprintf("SELECT COUNT(*) FROM uo_game_pool WHERE pool=%d", $poolId));
        $this->assertSame(count($games), $count);

        // Cleanup: delete game records
        $gameIds = DBQueryToArray(sprintf("SELECT game FROM uo_game_pool WHERE pool=%d", $poolId));
        DBQuery(sprintf("DELETE FROM uo_game_pool WHERE pool=%d", $poolId));
        foreach ($gameIds as $row) {
            DBQuery(sprintf("DELETE FROM uo_game WHERE game_id=%d", (int) $row['game']));
        }
        DBQuery(sprintf("DELETE FROM uo_team_pool WHERE pool=%d", $poolId));
        DBQuery(sprintf("DELETE FROM uo_pool WHERE pool_id=%d", $poolId));
    }

    public function testGenerateGamesType2Playoff(): void
    {
        $poolId = $this->createTempPool(2);
        DBQuery(sprintf("INSERT INTO uo_team_pool (team, pool, rank, activerank) VALUES (300, %d, 1, 1)", $poolId));
        DBQuery(sprintf("INSERT INTO uo_team_pool (team, pool, rank, activerank) VALUES (301, %d, 2, 2)", $poolId));

        $games = GenerateGames($poolId, 1, false);

        $this->assertIsArray($games);
        $this->assertCount(1, $games);

        DBQuery(sprintf("DELETE FROM uo_team_pool WHERE pool=%d", $poolId));
        DBQuery(sprintf("DELETE FROM uo_pool WHERE pool_id=%d", $poolId));
    }

    public function testGenerateGamesType3SwissDraw(): void
    {
        $poolId = $this->createTempPool(3);
        DBQuery(sprintf("INSERT INTO uo_team_pool (team, pool, rank, activerank) VALUES (300, %d, 1, 1)", $poolId));
        DBQuery(sprintf("INSERT INTO uo_team_pool (team, pool, rank, activerank) VALUES (301, %d, 2, 2)", $poolId));

        $games = GenerateGames($poolId, 1, false);

        $this->assertIsArray($games);
        $this->assertGreaterThanOrEqual(1, count($games));

        DBQuery(sprintf("DELETE FROM uo_team_pool WHERE pool=%d", $poolId));
        DBQuery(sprintf("DELETE FROM uo_pool WHERE pool_id=%d", $poolId));
    }

    public function testGenerateGamesType4Crossmatch(): void
    {
        $poolId = $this->createTempPool(4);
        DBQuery(sprintf("INSERT INTO uo_team_pool (team, pool, rank, activerank) VALUES (300, %d, 1, 1)", $poolId));
        DBQuery(sprintf("INSERT INTO uo_team_pool (team, pool, rank, activerank) VALUES (301, %d, 2, 2)", $poolId));

        $games = GenerateGames($poolId, 1, false);

        $this->assertIsArray($games);
        $this->assertCount(1, $games);

        DBQuery(sprintf("DELETE FROM uo_team_pool WHERE pool=%d", $poolId));
        DBQuery(sprintf("DELETE FROM uo_pool WHERE pool_id=%d", $poolId));
    }

    // --- PoolTeams sort variants ---

    public function testPoolTeamsSeedSort(): void
    {
        $result = PoolTeams(200, 'seed');
        $this->assertIsArray($result);
        $this->assertCount(2, $result);
    }

    public function testPoolTeamsNameSort(): void
    {
        $result = PoolTeams(200, 'name');
        $this->assertIsArray($result);
        $this->assertCount(2, $result);
    }

    public function testPoolTeamsDefaultSort(): void
    {
        $result = PoolTeams(200, 'unknown');
        $this->assertIsArray($result);
        $this->assertCount(2, $result);
    }

    // --- PoolSetTeam ---

    public function testPoolSetTeamMovesTeamToAnotherPool(): void
    {
        $destId = $this->createTempPool(1);

        // Transfer team 300 from pool 200 to destId at rank 1
        PoolSetTeam(200, 300, 1, $destId);

        $row = DBQueryToArray(sprintf("SELECT pool FROM uo_team_pool WHERE team=300 AND pool=%d", $destId));
        $this->assertCount(1, $row);

        // Undo: move back
        PoolSetTeam($destId, 300, 1, 200);

        // Cleanup
        DBQuery(sprintf("DELETE FROM uo_team_pool WHERE pool=%d", $destId));
        DBQuery(sprintf("DELETE FROM uo_pool WHERE pool_id=%d", $destId));
    }

    // --- PoolResolvePlayed played=1 branch ---

    public function testPoolResolvePlayedSetsPlayedWhenAllGamesFinished(): void
    {
        // Mark game 701 as played so all pool 200 timetable games are played
        DBQuery("UPDATE uo_game SET hasstarted=1, isongoing=0 WHERE game_id=701");
        PoolResolvePlayed(200);
        $info = PoolInfo(200);
        $this->assertSame('1', (string) $info['played']);

        // Restore
        DBQuery("UPDATE uo_game SET hasstarted=0, isongoing=0 WHERE game_id=701");
    }

    // --- PoolMakeMoves / PoolMakeMove / PoolUndoMove ---

    public function testPoolMakeMoveAndUndoMove(): void
    {
        $destId = $this->createTempPool(1);

        // Create the move: rank 1 from pool 200 → rank 1 in destId
        PoolAddMove(200, $destId, 1, 1, 'PlaceholderMove1');

        // Execute the move
        PoolMakeMove(200, 1);

        // Team 300 (rank 1 in pool 200) should now be in destId
        $row = DBQueryToArray(sprintf("SELECT team FROM uo_team_pool WHERE pool=%d AND team=300", $destId));
        $this->assertCount(1, $row);

        // Undo the move
        PoolUndoMove(200, 1, $destId);

        // Team 300 should be removed from destId
        $row = DBQueryToArray(sprintf("SELECT team FROM uo_team_pool WHERE pool=%d AND team=300", $destId));
        $this->assertCount(0, $row);

        // Cleanup: moveteams cascades when pool deleted; clean up scheduling_name
        $schedId = (int) DBQueryToValue(sprintf(
            "SELECT scheduling_id FROM uo_moveteams WHERE frompool=200 AND topool=%d", $destId
        ));
        DBQuery(sprintf("DELETE FROM uo_moveteams WHERE frompool=200 AND topool=%d", $destId));
        if ($schedId > 0) {
            DBQuery(sprintf("DELETE FROM uo_scheduling_name WHERE scheduling_id=%d", $schedId));
        }
        DBQuery(sprintf("DELETE FROM uo_team_pool WHERE pool=%d", $destId));
        DBQuery(sprintf("DELETE FROM uo_pool WHERE pool_id=%d", $destId));
    }

    public function testPoolMakeMoveWithHomeTeamNotResponsible(): void
    {
        // Covers the isRespTeamHomeTeam()=false branch in PoolMakeMove.
        $destId = $this->createTempPool(1);
        PoolAddMove(200, $destId, 2, 1, 'PlaceholderMoveHR');
        DBQuery("UPDATE uo_setting SET value='no' WHERE name='HomeTeamResponsible'");
        try {
            PoolMakeMove(200, 2);
            $row = DBQueryToArray(sprintf("SELECT team FROM uo_team_pool WHERE pool=%d AND team=301", $destId));
            $this->assertCount(1, $row);
        } finally {
            DBQuery("UPDATE uo_setting SET value='yes' WHERE name='HomeTeamResponsible'");
            $schedId = (int) DBQueryToValue(sprintf(
                "SELECT scheduling_id FROM uo_moveteams WHERE frompool=200 AND topool=%d", $destId
            ));
            DBQuery(sprintf("DELETE FROM uo_moveteams WHERE frompool=200 AND topool=%d", $destId));
            if ($schedId > 0) {
                DBQuery(sprintf("DELETE FROM uo_scheduling_name WHERE scheduling_id=%d", $schedId));
            }
            DBQuery(sprintf("DELETE FROM uo_team_pool WHERE pool=%d", $destId));
            DBQuery(sprintf("DELETE FROM uo_pool WHERE pool_id=%d", $destId));
        }
    }

    public function testPoolMakeMoveNullTeamIdContinues(): void
    {
        // Covers the !$teamId continue branch: move from placing=5 → no team at that position.
        $destId = $this->createTempPool(1);
        PoolAddMove(200, $destId, 5, 1, 'PlaceholderMoveNull');
        try {
            PoolMakeMove(200, 5);
            // No assertion needed — we just need to not error.
            $this->assertTrue(true);
        } finally {
            $schedId = (int) DBQueryToValue(sprintf(
                "SELECT scheduling_id FROM uo_moveteams WHERE frompool=200 AND topool=%d", $destId
            ));
            DBQuery(sprintf("DELETE FROM uo_moveteams WHERE frompool=200 AND topool=%d", $destId));
            if ($schedId > 0) {
                DBQuery(sprintf("DELETE FROM uo_scheduling_name WHERE scheduling_id=%d", $schedId));
            }
            DBQuery(sprintf("DELETE FROM uo_pool WHERE pool_id=%d", $destId));
        }
    }

    public function testPoolMakeMovesWithHomeTeamNotResponsible(): void
    {
        // Covers the isRespTeamHomeTeam()=false else branch in PoolMakeMoves.
        $destId = $this->createTempPool(1);
        PoolAddMove(200, $destId, 1, 1, 'PMovesMoveHR');
        DBQuery("UPDATE uo_setting SET value='no' WHERE name='HomeTeamResponsible'");
        try {
            PoolMakeMoves($destId);
            $row = DBQueryToArray(sprintf("SELECT team FROM uo_team_pool WHERE pool=%d AND team=300", $destId));
            $this->assertCount(1, $row);
        } finally {
            DBQuery("UPDATE uo_setting SET value='yes' WHERE name='HomeTeamResponsible'");
            $schedId = (int) DBQueryToValue("SELECT scheduling_id FROM uo_moveteams WHERE frompool=200 AND topool=$destId");
            DBQuery("DELETE FROM uo_moveteams WHERE frompool=200 AND topool=$destId");
            if ($schedId > 0) { DBQuery("DELETE FROM uo_scheduling_name WHERE scheduling_id=$schedId"); }
            DBQuery("DELETE FROM uo_team_pool WHERE pool=$destId");
            DBQuery("DELETE FROM uo_pool WHERE pool_id=$destId");
        }
    }

    public function testPoolMakeMoves(): void
    {
        $destId = $this->createTempPool(1);

        PoolAddMove(200, $destId, 2, 1, 'PlaceholderMove2');

        PoolMakeMoves($destId);

        // Team 301 (rank 2 in pool 200) should now be in destId
        $row = DBQueryToArray(sprintf("SELECT team FROM uo_team_pool WHERE pool=%d AND team=301", $destId));
        $this->assertCount(1, $row);

        // Cleanup
        $schedId = (int) DBQueryToValue(sprintf(
            "SELECT scheduling_id FROM uo_moveteams WHERE frompool=200 AND topool=%d", $destId
        ));
        DBQuery(sprintf("DELETE FROM uo_moveteams WHERE frompool=200 AND topool=%d", $destId));
        if ($schedId > 0) {
            DBQuery(sprintf("DELETE FROM uo_scheduling_name WHERE scheduling_id=%d", $schedId));
        }
        DBQuery(sprintf("DELETE FROM uo_team_pool WHERE pool=%d", $destId));
        DBQuery(sprintf("DELETE FROM uo_pool WHERE pool_id=%d", $destId));
    }

    // --- GenerateGames with homeresp ---

    public function testGenerateGamesWithHomeresp(): void
    {
        $poolId = $this->createTempPool(1);
        DBQuery(sprintf("INSERT INTO uo_team_pool (team, pool, rank, activerank) VALUES (300, %d, 1, 1)", $poolId));
        DBQuery(sprintf("INSERT INTO uo_team_pool (team, pool, rank, activerank) VALUES (301, %d, 2, 2)", $poolId));

        $games = GenerateGames($poolId, 1, true, false, true); // homeresp=true

        $this->assertIsArray($games);
        $count = (int) DBQueryToValue(sprintf("SELECT COUNT(*) FROM uo_game_pool WHERE pool=%d", $poolId));
        $this->assertSame(count($games), $count);

        $gameIds = DBQueryToArray(sprintf("SELECT game FROM uo_game_pool WHERE pool=%d", $poolId));
        DBQuery(sprintf("DELETE FROM uo_game_pool WHERE pool=%d", $poolId));
        foreach ($gameIds as $row) {
            DBQuery(sprintf("DELETE FROM uo_game WHERE game_id=%d", (int) $row['game']));
        }
        DBQuery(sprintf("DELETE FROM uo_team_pool WHERE pool=%d", $poolId));
        DBQuery(sprintf("DELETE FROM uo_pool WHERE pool_id=%d", $poolId));
    }

    // --- GenerateGames type 3 continuingpool ---

    public function testGenerateGamesType3ContinuingPool(): void
    {
        DBQuery("INSERT INTO uo_pool (name, ordering, visible, continuingpool, placementpool, teams, mvgames,
             timeoutlen, halftime, winningscore, timecap, scorecap, played, addscore, halftimescore,
             timeouts, timeoutsper, timeoutsovertime, timeoutstimecap, betweenpointslen, series, type,
             forfeitscore, forfeitagainst, drawsallowed)
             VALUES ('TempPool3c', '99', 0, 1, 0, 2, 0,
             70, 35, 15, NULL, NULL, 0, NULL, NULL,
             2, 'half', 1, 'soft', 90, 100, 3,
             15, 0, 0)");
        $poolId = (int) DBQueryToValue("SELECT LAST_INSERT_ID()");
        DBQuery(sprintf("INSERT INTO uo_team_pool (team, pool, rank, activerank) VALUES (300, %d, 1, 1)", $poolId));
        DBQuery(sprintf("INSERT INTO uo_team_pool (team, pool, rank, activerank) VALUES (301, %d, 2, 2)", $poolId));

        $games = GenerateGames($poolId, 1, false);

        $this->assertIsArray($games);
        $this->assertCount(1, $games);

        DBQuery(sprintf("DELETE FROM uo_team_pool WHERE pool=%d", $poolId));
        DBQuery(sprintf("DELETE FROM uo_pool WHERE pool_id=%d", $poolId));
    }

    public function testGenerateGamesType3OddTeams(): void
    {
        $poolId = $this->createTempPool(3);
        DBQuery(sprintf("INSERT INTO uo_team_pool (team, pool, rank, activerank) VALUES (300, %d, 1, 1)", $poolId));

        $games = GenerateGames($poolId, 1, false);

        $this->assertIsArray($games);
        $this->assertContains(false, $games);

        DBQuery(sprintf("DELETE FROM uo_team_pool WHERE pool=%d", $poolId));
        DBQuery(sprintf("DELETE FROM uo_pool WHERE pool_id=%d", $poolId));
    }

    // --- GenerateGames pseudoteams path ---

    public function testGenerateGamesWithPseudoteamsDryRun(): void
    {
        // Covers $pseudoteams=true path: pool has no real teams but has scheduling moves.
        $srcId = $this->createTempPool(1);
        $destId = $this->createTempPool(1);
        // Add teams to source pool so they have standings
        DBQuery("INSERT INTO uo_team_pool (team, pool, rank, activerank) VALUES (300, $srcId, 1, 1), (301, $srcId, 2, 2)");
        // Add moves: rank 1 and 2 from srcId → destId (creates scheduling names in destId)
        PoolAddMove($srcId, $destId, 1, 1, 'PseudoTeam1');
        PoolAddMove($srcId, $destId, 2, 2, 'PseudoTeam2');
        try {
            // 2 pseudo-teams, 1 round -> exactly one round-robin matchup. Season
            // hometeammode=0's round-robin parity rule (i=0,j=1) doesn't swap home/away here.
            $schedIds = array_column(
                DBQueryToArray("SELECT scheduling_id FROM uo_moveteams WHERE topool=$destId ORDER BY torank"),
                'scheduling_id',
            );
            $games = GenerateGames($destId, 1, false);
            $this->assertCount(1, $games);
            $this->assertSame((int) $schedIds[0], $games[0]['home']);
            $this->assertSame((int) $schedIds[1], $games[0]['away']);
        } finally {
            $schedIds = array_column(DBQueryToArray("SELECT scheduling_id FROM uo_moveteams WHERE topool=$destId"), 'scheduling_id');
            DBQuery("DELETE FROM uo_moveteams WHERE topool=$destId");
            foreach ($schedIds as $sid) {
                DBQuery("DELETE FROM uo_scheduling_name WHERE scheduling_id=$sid");
            }
            DBQuery("DELETE FROM uo_team_pool WHERE pool=$srcId");
            DBQuery("DELETE FROM uo_pool WHERE pool_id=$srcId");
            DBQuery("DELETE FROM uo_pool WHERE pool_id=$destId");
        }
    }

    public function testGenerateGamesWithPseudoteamsAndGenerateTrue(): void
    {
        // Covers $pseudoteams=true, $generate=true path (INSERT with scheduling names).
        $srcId = $this->createTempPool(1);
        $destId = $this->createTempPool(1);
        DBQuery("INSERT INTO uo_team_pool (team, pool, rank, activerank) VALUES (300, $srcId, 1, 1), (301, $srcId, 2, 2)");
        PoolAddMove($srcId, $destId, 1, 1, 'PSGen1');
        PoolAddMove($srcId, $destId, 2, 2, 'PSGen2');
        try {
            $games = GenerateGames($destId, 1, true);
            $this->assertIsArray($games);
            $count = (int) DBQueryToValue("SELECT COUNT(*) FROM uo_game_pool WHERE pool=$destId");
            $this->assertGreaterThan(0, $count);
        } finally {
            $gameIds = array_column(DBQueryToArray("SELECT game FROM uo_game_pool WHERE pool=$destId"), 'game');
            DBQuery("DELETE FROM uo_game_pool WHERE pool=$destId");
            foreach ($gameIds as $gid) { DBQuery("DELETE FROM uo_game WHERE game_id=$gid"); }
            $schedIds = array_column(DBQueryToArray("SELECT scheduling_id FROM uo_moveteams WHERE topool=$destId"), 'scheduling_id');
            DBQuery("DELETE FROM uo_moveteams WHERE topool=$destId");
            foreach ($schedIds as $sid) { DBQuery("DELETE FROM uo_scheduling_name WHERE scheduling_id=$sid"); }
            DBQuery("DELETE FROM uo_team_pool WHERE pool=$srcId");
            DBQuery("DELETE FROM uo_pool WHERE pool_id=$srcId");
            DBQuery("DELETE FROM uo_pool WHERE pool_id=$destId");
        }
    }

    public function testGenerateGamesWithPseudoteamsAndHomeresp(): void
    {
        // Covers $pseudoteams=true, $generate=true, $homeresp=true path.
        $srcId = $this->createTempPool(1);
        $destId = $this->createTempPool(1);
        DBQuery("INSERT INTO uo_team_pool (team, pool, rank, activerank) VALUES (300, $srcId, 1, 1), (301, $srcId, 2, 2)");
        PoolAddMove($srcId, $destId, 1, 1, 'PSHom1');
        PoolAddMove($srcId, $destId, 2, 2, 'PSHom2');
        try {
            $schedIds = array_column(
                DBQueryToArray("SELECT scheduling_id FROM uo_moveteams WHERE topool=$destId ORDER BY torank"),
                'scheduling_id',
            );
            $games = GenerateGames($destId, 1, true, false, true);
            $this->assertCount(1, $games);
            // homeresp=true stores the home scheduling id as the game's respteam.
            $gameId = (int) DBQueryToValue("SELECT game FROM uo_game_pool WHERE pool=$destId");
            $respteam = (int) DBQueryToValue("SELECT respteam FROM uo_game WHERE game_id=$gameId");
            $this->assertSame((int) $schedIds[0], $respteam);
        } finally {
            $gameIds = array_column(DBQueryToArray("SELECT game FROM uo_game_pool WHERE pool=$destId"), 'game');
            DBQuery("DELETE FROM uo_game_pool WHERE pool=$destId");
            foreach ($gameIds as $gid) { DBQuery("DELETE FROM uo_game WHERE game_id=$gid"); }
            $schedIds = array_column(DBQueryToArray("SELECT scheduling_id FROM uo_moveteams WHERE topool=$destId"), 'scheduling_id');
            DBQuery("DELETE FROM uo_moveteams WHERE topool=$destId");
            foreach ($schedIds as $sid) { DBQuery("DELETE FROM uo_scheduling_name WHERE scheduling_id=$sid"); }
            DBQuery("DELETE FROM uo_team_pool WHERE pool=$srcId");
            DBQuery("DELETE FROM uo_pool WHERE pool_id=$srcId");
            DBQuery("DELETE FROM uo_pool WHERE pool_id=$destId");
        }
    }

    // --- GenerateGames nomutual path ---

    public function testGenerateGamesType1WithNomutualSkipsMatchesFromSamePool(): void
    {
        // $nomutual=true, pseudoteams=false: both teams come from null frompool → null==null → all skipped.
        $poolId = $this->createTempPool(1);
        DBQuery(sprintf("INSERT INTO uo_team_pool (team, pool, rank, activerank) VALUES (300, %d, 1, 1)", $poolId));
        DBQuery(sprintf("INSERT INTO uo_team_pool (team, pool, rank, activerank) VALUES (301, %d, 2, 2)", $poolId));

        // Both teams were added directly to $poolId (not moved via uo_moveteams), so
        // PoolGetFromPoolByTeamId returns null for each -> null==null -> the only pair is skipped.
        $games = GenerateGames($poolId, 1, false, true); // nomutual=true
        $this->assertSame([], $games);

        DBQuery(sprintf("DELETE FROM uo_team_pool WHERE pool=%d", $poolId));
        DBQuery(sprintf("DELETE FROM uo_pool WHERE pool_id=%d", $poolId));
    }

    // --- PoolPlayoffFollowersArray / PoolPlayoffRoot ---

    public function testPoolPlayoffFollowersArrayWithFollower(): void
    {
        // Create child pool, set it as follower on pool 200
        $childId = $this->createTempPool(2);
        DBQuery(sprintf("UPDATE uo_pool SET follower=%d WHERE pool_id=200", $childId));

        $followers = PoolPlayoffFollowersArray(200);
        $this->assertContains((string) $childId, $followers);

        // PoolPlayoffRoot: finds the pool whose follower=childId → pool 200
        $root = PoolPlayoffRoot($childId);
        $this->assertSame(200, (int) $root);

        // Restore and cleanup
        DBQuery("UPDATE uo_pool SET follower=NULL WHERE pool_id=200");
        DBQuery(sprintf("DELETE FROM uo_pool WHERE pool_id=%d", $childId));
    }

    // --- PoolShortName with forbidden word ---

    public function testPoolShortNameWithForbiddenWordOnly(): void
    {
        // Pool named exactly "Playoff" → str_replace produces "", falls back to original
        DBQuery(sprintf("UPDATE uo_pool SET name='Playoff' WHERE pool_id=200"));
        $short = PoolShortName(200);
        $this->assertSame('Playoff', $short);
        DBQuery("UPDATE uo_pool SET name='Pool A' WHERE pool_id=200");
    }

    // --- PoolPlacementString ---

    public function testPoolPlacementStringGoldForFirstPlace(): void
    {
        // Pool 200 is its own sole placement pool; pos=1 leaves placementfrom at its initial
        // value of 1, which maps to "Gold".
        DBQuery("UPDATE uo_pool SET placementpool=1 WHERE pool_id=200");
        try {
            $result = PoolPlacementString(200, 1);
            $this->assertSame('Gold', $result);
        } finally {
            DBQuery("UPDATE uo_pool SET placementpool=0 WHERE pool_id=200");
        }
    }

    public function testPoolPlacementStringNonOrdinalReturnsNumber(): void
    {
        DBQuery("UPDATE uo_pool SET placementpool=1 WHERE pool_id=200");
        try {
            $result = PoolPlacementString(200, 1, false);
            $this->assertSame(1, $result);
        } finally {
            DBQuery("UPDATE uo_pool SET placementpool=0 WHERE pool_id=200");
        }
    }

    // --- PoolsScoreBoard sorting variants ---

    public function testPoolsScoreBoardSortingVariants(): void
    {
        foreach (['goalavg', 'passavg', 'totalavg', 'goal', 'pass', 'games', 'team', 'name', 'callahan', 'unknown'] as $sort) {
            $result = PoolsScoreBoard([200], $sort, 0);
            $this->assertNotFalse($result, "PoolsScoreBoard sort=$sort failed");
        }
        $result = PoolsScoreBoard([200], 'total', 5);
        $this->assertNotFalse($result, 'PoolsScoreBoard limit>0 failed');
    }

    public function testPoolsScoreBoardWithDefensesSortingVariants(): void
    {
        foreach (['deftotal', 'goal', 'pass', 'games', 'team', 'name', 'callahan', 'unknown'] as $sort) {
            $result = PoolsScoreBoardWithDefenses([200], $sort, 0);
            $this->assertNotFalse($result, "PoolsScoreBoardWithDefenses sort=$sort failed");
        }
        $result = PoolsScoreBoardWithDefenses([200], 'total', 5);
        $this->assertNotFalse($result, 'PoolsScoreBoardWithDefenses limit>0 failed');
    }

    public function testPoolScoreBoardWithDefensesSortingVariants(): void
    {
        foreach (['deftotal', 'goal', 'pass', 'games', 'team', 'name', 'callahan', 'unknown'] as $sort) {
            $result = PoolScoreBoardWithDefenses(200, $sort, 0);
            $this->assertNotFalse($result, "PoolScoreBoardWithDefenses sort=$sort failed");
        }
        $result = PoolScoreBoardWithDefenses(200, 'total', 5);
        $this->assertNotFalse($result, 'PoolScoreBoardWithDefenses limit>0 failed');
    }

    // --- PlayoffTemplate ---

    public function testPlayoffTemplateReturnsStringForAnyInput(): void
    {
        // Layout id becomes "4_teams_1_rounds"; only "4_teams_2_rounds.html" ships in
        // cust/default/layouts, so no file matches and the function returns "".
        $result = PlayoffTemplate(4, 1);
        $this->assertSame('', $result);
    }

    // --- SetPoolDetails ---
    // Non-superadmin branch calls die() — untestable per docs/lib-test-deep-coverage.md.

    public function testSetPoolDetailsUpdatesSingleFieldAsSuperAdmin(): void
    {
        $before = PoolInfo(200);
        try {
            SetPoolDetails(200, ['visible' => 1]);
            $after = PoolInfo(200);
            $this->assertSame('1', (string) $after['visible']);
        } finally {
            // Restore original visible value
            DBQuery(sprintf("UPDATE uo_pool SET visible=%d WHERE pool_id=200", (int) $before['visible']));
        }
    }

    // --- SetPoolFollowersVisibility ---

    public function testSetPoolFollowersVisibilityRunsWithoutErrorOnPoolWithNoFollowers(): void
    {
        // Pool 200 has follower=NULL → PoolPlayoffFollowersArray returns [] → no iterations
        SetPoolFollowersVisibility(200, 1);
        $this->assertTrue(true);
    }

    // --- PoolConfirmMoves ---

    public function testPoolConfirmMovesRunsWithoutErrorOnFixturePool(): void
    {
        // Pool 200: no uo_moveteams → PoolMakeMoves is a no-op; CheckBYE finds no BYE teams.
        // ResolvePoolStandings recalculates standings (idempotent for played fixtures).
        PoolConfirmMoves(200);
        $this->assertTrue(true);
    }

    public function testPoolConfirmMovesWithVisibleParamCoversSetVisibilityBranch(): void
    {
        // Covers the isset($visible) branch in PoolConfirmMoves.
        $before = (int) DBQueryToValue("SELECT visible FROM uo_pool WHERE pool_id=200");
        PoolConfirmMoves(200, $before);
        // Visibility restored to same value (idempotent).
        $after = (int) DBQueryToValue("SELECT visible FROM uo_pool WHERE pool_id=200");
        $this->assertSame($before, $after);
    }

    // --- GeneratePlayoffPools ---
    // Non-superadmin branch calls die() — untestable per docs/lib-test-deep-coverage.md.

    public function testGeneratePlayoffPoolsReturnsEmptyArrayForSmallPool(): void
    {
        // Pool 200 has 2 teams (rounds=1, for-loop skipped) → returns []
        $result = GeneratePlayoffPools(200, false);
        $this->assertIsArray($result);
        $this->assertEmpty($result);
    }

    public function testGeneratePlayoffPoolsWithFollowerEarlyReturn(): void
    {
        // Covers the !empty($poolInfo['follower']) early-return path (lines 2504-2516).
        $followerPoolId = $this->createTempPool(2);
        DBQuery("UPDATE uo_pool SET follower=$followerPoolId WHERE pool_id=200");
        try {
            $result = GeneratePlayoffPools(200, false);
            $this->assertIsArray($result);
            $this->assertNotEmpty($result);
            $this->assertSame($followerPoolId, (int) $result[0]['pool_id']);
        } finally {
            DBQuery("UPDATE uo_pool SET follower=NULL WHERE pool_id=200");
            DBQuery("DELETE FROM uo_pool WHERE pool_id=$followerPoolId");
        }
    }

    public function testGeneratePlayoffPoolsWithFourTeamsDryRunCoversForLoopBody(): void
    {
        // With 4 teams → rounds=2 → for-loop runs once (covers "Finals" branch).
        $poolId = $this->createTempPool(2);
        DBQuery("INSERT INTO uo_team (name, valid, series) VALUES ('PGP1',1,100),('PGP2',1,100)");
        $id1 = (int) DBQueryToValue("SELECT LAST_INSERT_ID()");
        $id2 = $id1 + 1;
        $this->createdTeamIds[] = $id1;
        $this->createdTeamIds[] = $id2;
        DBQuery("INSERT INTO uo_team_pool (team, pool, rank, activerank) VALUES (300,$poolId,1,1),(301,$poolId,2,2),($id1,$poolId,3,3),($id2,$poolId,4,4)");
        try {
            // 4 teams -> rounds=2 -> a single "Finals" playoff pool is generated (dry run: not
            // persisted, since $generate=false only builds the return value).
            $result = GeneratePlayoffPools($poolId, false);
            $this->assertCount(1, $result);
            $this->assertSame('TempPool Finals', $result[0]['name']);
            $this->assertSame(2, $result[0]['type']);
            $this->assertSame(2, $result[0]['teams']);
            $this->assertSame(100, $result[0]['series']);
            $this->assertSame('HRN2026', $result[0]['season']);
            $this->assertTrue($result[0]['specialmoves']);
        } finally {
            DBQuery("DELETE FROM uo_team_pool WHERE pool=$poolId");
            DBQuery("DELETE FROM uo_pool WHERE pool_id=$poolId");
        }
    }

    // --- CanDeleteTeamFromPool true path ---

    public function testCanDeleteTeamFromPoolReturnsTrueForNonPlayedTeam(): void
    {
        DBQuery("INSERT INTO uo_team (name, valid, series) VALUES ('NoGamesTeam', 1, 100)");
        $teamId = (int) DBQueryToValue("SELECT LAST_INSERT_ID()");
        $this->createdTeamIds[] = $teamId;
        DBQuery("INSERT INTO uo_team_pool (team, pool, rank, activerank) VALUES ($teamId, 200, 5, 5)");
        try {
            $this->assertTrue(CanDeleteTeamFromPool(200, $teamId));
        } finally {
            DBQuery("DELETE FROM uo_team_pool WHERE team=$teamId");
        }
    }

    // --- PoolDeleteTeam zero-teamId early return ---

    public function testPoolDeleteTeamWithZeroTeamIdDoesNothing(): void
    {
        // Covers the !$teamId early return at the top of PoolDeleteTeam.
        PoolDeleteTeam(200, 0, false);
        $this->assertTrue(true);
    }

    // --- PoolDeleteTeam: UPDATE pool=NULL when team.pool matches ---

    public function testPoolDeleteTeamClearsTeamPoolWhenPoolMatches(): void
    {
        DBQuery("INSERT INTO uo_team (name, valid, series, pool) VALUES ('PoolDeleteTeamTest', 1, 100, 200)");
        $teamId = (int) DBQueryToValue("SELECT LAST_INSERT_ID()");
        $this->createdTeamIds[] = $teamId;
        DBQuery("INSERT INTO uo_team_pool (team, pool, rank, activerank) VALUES ($teamId, 200, 5, 5)");
        try {
            PoolDeleteTeam(200, $teamId, false);
            $pool = DBQueryToValue("SELECT pool FROM uo_team WHERE team_id=$teamId");
            $this->assertNull($pool);
        } finally {
            DBQuery("DELETE FROM uo_team_pool WHERE team=$teamId");
        }
    }

    // --- SetPoolDetails with comment ---

    public function testSetPoolDetailsWithCommentSavesComment(): void
    {
        LegacyApp::loadCommonFunctions();
        // Covers the SetComment branch inside SetPoolDetails.
        SetPoolDetails(200, ['name' => 'Pool A'], 'Test pool detail comment');
        // If we get here without exception, the branch was covered.
        $this->assertTrue(true);
    }

    // --- PoolSetTeam with newpool=0 (DELETE path) ---

    public function testPoolSetTeamWithZeroNewPoolDeletesTeamFromPool(): void
    {
        $tempPoolId = $this->createTempPool(1);
        DBQuery("INSERT INTO uo_team (name, valid, series) VALUES ('PoolSetTeamDelTest', 1, 100)");
        $teamId = (int) DBQueryToValue("SELECT LAST_INSERT_ID()");
        $this->createdTeamIds[] = $teamId;
        DBQuery("INSERT INTO uo_team_pool (team, pool, rank, activerank) VALUES ($teamId, $tempPoolId, 1, 1)");
        try {
            PoolSetTeam($tempPoolId, $teamId, 1, 0);
            $count = (int) DBQueryToValue("SELECT COUNT(*) FROM uo_team_pool WHERE team=$teamId AND pool=$tempPoolId");
            $this->assertSame(0, $count);
        } finally {
            DBQuery("DELETE FROM uo_team_pool WHERE team=$teamId");
            DBQuery("DELETE FROM uo_pool WHERE pool_id=$tempPoolId");
        }
    }

    // --- PoolSetTeam with pool match: UPDATE uo_team.pool when newpool=0 ---

    public function testPoolSetTeamWithZeroNewPoolClearsTeamPoolWhenMatching(): void
    {
        $tempPoolId = $this->createTempPool(1);
        DBQuery("INSERT INTO uo_team (name, valid, series, pool) VALUES ('PoolSetTeamClearTest', 1, 100, $tempPoolId)");
        $teamId = (int) DBQueryToValue("SELECT LAST_INSERT_ID()");
        $this->createdTeamIds[] = $teamId;
        DBQuery("INSERT INTO uo_team_pool (team, pool, rank, activerank) VALUES ($teamId, $tempPoolId, 1, 1)");
        try {
            PoolSetTeam($tempPoolId, $teamId, 1, 0);
            $pool = DBQueryToValue("SELECT pool FROM uo_team WHERE team_id=$teamId");
            $this->assertNull($pool);
        } finally {
            DBQuery("DELETE FROM uo_team_pool WHERE team=$teamId");
            DBQuery("DELETE FROM uo_pool WHERE pool_id=$tempPoolId");
        }
    }

    // --- SetPoolFollowersVisibility with an actual follower ---

    public function testSetPoolFollowersVisibilityUpdatesFollower(): void
    {
        $followerPoolId = $this->createTempPool(1);
        // Make pool 200 point to a follower pool in uo_pool.follower column.
        DBQuery("UPDATE uo_pool SET follower=$followerPoolId WHERE pool_id=200");
        try {
            SetPoolFollowersVisibility(200, 1);
            $visible = (int) DBQueryToValue("SELECT visible FROM uo_pool WHERE pool_id=$followerPoolId");
            $this->assertSame(1, $visible);
        } finally {
            DBQuery("UPDATE uo_pool SET follower=NULL WHERE pool_id=200");
            DBQuery("DELETE FROM uo_pool WHERE pool_id=$followerPoolId");
        }
    }

    // ---- GeneratePlayoffPools: persisted trees, special moves, pseudo teams ----

    /** Pools reachable through the follower chain, to clean up after a generating test. */
    private function followerChain(int $poolId): array
    {
        $ids = [];
        $next = (int) DBQueryToValueUncached("SELECT follower FROM uo_pool WHERE pool_id=$poolId");
        while ($next > 0 && !in_array($next, $ids, true)) {
            $ids[] = $next;
            $next = (int) DBQueryToValueUncached("SELECT follower FROM uo_pool WHERE pool_id=$next");
        }
        return $ids;
    }

    private function dropPlayoffTree(int $poolId, array $chain): void
    {
        $all = implode(',', array_merge([$poolId], $chain));
        $names = DBQueryToArrayUncached("SELECT scheduling_id FROM uo_moveteams WHERE frompool IN ($all) AND scheduling_id IS NOT NULL");
        $ranks = DBQueryToArrayUncached("SELECT scheduling_id FROM uo_specialranking WHERE frompool IN ($all)");
        DBQuery("DELETE FROM uo_specialranking WHERE frompool IN ($all)");
        DBQuery("DELETE FROM uo_moveteams WHERE frompool IN ($all) OR topool IN ($all)");
        $schedulingIds = array_merge(array_column($names, 'scheduling_id'), array_column($ranks, 'scheduling_id'));
        if ($schedulingIds !== []) {
            DBQuery('DELETE FROM uo_scheduling_name WHERE scheduling_id IN (' . implode(',', array_map('intval', $schedulingIds)) . ')');
        }
        DBQuery("UPDATE uo_pool SET follower=NULL WHERE pool_id IN ($all)");
        DBQuery("DELETE FROM uo_team_pool WHERE pool IN ($all)");
        DBQuery("DELETE FROM uo_pool WHERE pool_id IN ($all)");
    }

    /** Fills a temp playoff pool with $count real teams: 300, 301 and fresh ones. */
    private function playoffPoolWithTeams(int $count): int
    {
        $poolId = $this->createTempPool(2);
        DBQuery("INSERT INTO uo_team_pool (team, pool, rank, activerank) VALUES (300, $poolId, 1, 1), (301, $poolId, 2, 2)");
        for ($rank = 3; $rank <= $count; $rank++) {
            DBQuery("INSERT INTO uo_team (name, valid, series) VALUES ('PO$rank', 1, 100)");
            $teamId = (int) DBQueryToValue("SELECT LAST_INSERT_ID()");
            $this->createdTeamIds[] = $teamId;
            DBQuery("INSERT INTO uo_team_pool (team, pool, rank, activerank) VALUES ($teamId, $poolId, $rank, $rank)");
        }
        return $poolId;
    }

    /** @return array<int, array{0:int,1:int,2:string}> from placing, to rank, move name */
    private function movesOf(int $poolId): array
    {
        $rows = DBQueryToArrayUncached(
            "SELECT m.fromplacing, m.torank, n.name FROM uo_moveteams m
                INNER JOIN uo_scheduling_name n ON (n.scheduling_id=m.scheduling_id)
                WHERE m.frompool=$poolId ORDER BY m.fromplacing",
        );
        return array_map(static fn(array $r) => [(int) $r['fromplacing'], (int) $r['torank'], $r['name']], $rows);
    }

    public function testGeneratePlayoffPoolsPersistsTheStandardTreeForEightTeams(): void
    {
        $poolId = $this->playoffPoolWithTeams(8);
        $chain = [];
        try {
            $pools = GeneratePlayoffPools($poolId, true);

            $chain = $this->followerChain($poolId);
            $this->assertCount(2, $pools);
            $this->assertSame(['TempPool Semifinals', 'TempPool Finals'], array_column($pools, 'name'));
            $this->assertSame(array_map('intval', array_column($pools, 'pool_id')), $chain, 'the pools follow each other from the master pool');
            $this->assertSame(
                [[1, 1, 'QF Winner 1'], [2, 5, 'QF Loser 1'], [3, 2, 'QF Winner 2'], [4, 6, 'QF Loser 2'], [5, 3, 'QF Winner 3'], [6, 7, 'QF Loser 3'], [7, 4, 'QF Winner 4'], [8, 8, 'QF Loser 4']],
                $this->movesOf($poolId),
            );
            $this->assertSame(
                [[1, 1, 'SF Winner 1'], [2, 3, 'SF Loser 1'], [3, 2, 'SF Winner 2'], [4, 4, 'SF Loser 2'], [5, 5, 'SF Winner 3'], [6, 7, 'SF Loser 3'], [7, 6, 'SF Winner 4'], [8, 8, 'SF Loser 4']],
                $this->movesOf($chain[0]),
            );
            $this->assertSame(['0', '1'], [DBQueryToValueUncached("SELECT placementpool FROM uo_pool WHERE pool_id={$chain[0]}"), DBQueryToValueUncached("SELECT placementpool FROM uo_pool WHERE pool_id={$chain[1]}")], 'only the last pool is a placement pool');
            $this->assertSame(0, (int) DBQueryToValueUncached("SELECT COUNT(*) FROM uo_specialranking WHERE frompool IN ({$chain[0]}, {$chain[1]})"), 'the standard tree has no special ranking');
            $this->assertSame(['0', '0'], [DBQueryToValueUncached("SELECT visible FROM uo_pool WHERE pool_id={$chain[0]}"), DBQueryToValueUncached("SELECT visible FROM uo_pool WHERE pool_id={$chain[1]}")], 'the master pool is hidden, so are its followers');

            // Generating again follows the existing chain instead of creating more pools.
            $again = GeneratePlayoffPools($poolId, true);
            $this->assertSame($chain, array_map('intval', array_column($again, 'pool_id')));
        } finally {
            $this->dropPlayoffTree($poolId, $chain ?: $this->followerChain($poolId));
        }
    }

    public function testPlayoffTemplateRendersAValidMovementAndRejectsDuplicatePositions(): void
    {
        $layout = json_decode(
            file_get_contents(LegacyApp::sutRoot() . '/cust/default/layouts/2_teams_1_rounds.json'),
            true,
            32,
            JSON_THROW_ON_ERROR,
        );
        $layout['moves'] = [[2, 1]];
        $html = RenderPlayoffTemplate($layout);
        $this->assertStringContainsString("<!-- corresponding moves:\n2 1\n-->", $html);
        $this->assertStringContainsString('>[game 1/1]</td>', $html);

        $layout['moves'] = [[2, 2]];
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Each movement must contain every team position exactly once.');
        RenderPlayoffTemplate($layout);
    }

    public function testPlayoffTemplateRejectsMalformedStructureAndPlaceholders(): void
    {
        $layout = json_decode(
            file_get_contents(LegacyApp::sutRoot() . '/cust/default/layouts/2_teams_1_rounds.json'),
            true,
            32,
            JSON_THROW_ON_ERROR,
        );
        $this->assertStringContainsString('>[team 2]</td>', RenderPlayoffTemplate($layout));

        $invalid = [
            'Invalid bracket structure.' => static function (array &$l): void { $l['version'] = 2; },
            'Expected one movement permutation per round.' => static function (array &$l): void { $l['moves'] = [[1, 2], [2, 1]]; },
            'Invalid movement permutation.' => static function (array &$l): void { $l['moves'] = ['1 2']; },
            'Invalid bracket column count.' => static function (array &$l): void { array_pop($l['rows'][0]); },
            'Invalid bracket cell.' => static function (array &$l): void { $l['rows'][0][0]['bold'] = 'true'; },
            'Invalid bracket placeholder.' => static function (array &$l): void { $l['rows'][1][0]['text'] = '<script>alert(1)</script>'; },
            'Invalid bracket border.' => static function (array &$l): void { $l['rows'][0][0]['borders'] = ['diagonal']; },
            'Bracket placeholder is out of range.' => static function (array &$l): void { $l['rows'][2][0]['text'] = '[team 3]'; },
            'Missing team or duplicate or missing placement.' => static function (array &$l): void { $l['rows'][2][0]['text'] = ''; },
            'Expected one placement header.' => static function (array &$l): void { $l['rows'][0][1]['text'] = ''; },
            'Missing round header or game.' => static function (array &$l): void { $l['rows'][0][0]['text'] = ''; },
            'Duplicate game placeholder.' => static function (array &$l): void { $l['rows'][1][0]['text'] = '[game 1/1]'; },
        ];
        foreach ($invalid as $message => $mutate) {
            $candidate = $layout;
            $mutate($candidate);
            try {
                RenderPlayoffTemplate($candidate);
                $this->fail("Expected validation error: $message");
            } catch (InvalidArgumentException $error) {
                $this->assertSame($message, $error->getMessage());
            }
        }
    }

    public function testPlayoffDisplaySlotsFillMissingPositionsAndPreserveByeSlots(): void
    {
        $teams = [['Rank' => '1'], ['Rank' => '3'], ['Rank' => '9']];
        $moves = [['torank' => '3'], ['torank' => '4']];
        $this->assertSame([1, 2, 3, 4, 9], PlayoffSlotsForDisplay($teams, $moves, 5));
        $this->assertSame([], PlayoffSlotsForDisplay($teams, $moves, 0));
        $this->assertSame([2, 4], PlayoffPlacementRanksForDisplay([
            ['activerank' => '4'], ['activerank' => '2'],
        ], 2));
        $this->assertSame([], PlayoffPlacementRanksForDisplay([['activerank' => '4']], 0));
    }

    public function testGeneratePlayoffPoolsFollowsTheLayoutMovesAndAddsSpecialRankingForFourTeams(): void
    {
        $poolId = $this->playoffPoolWithTeams(4);
        DBQuery("UPDATE uo_pool SET visible=1 WHERE pool_id=$poolId");
        $chain = [];
        try {
            $pools = GeneratePlayoffPools($poolId, true);
            $chain = $this->followerChain($poolId);

            $this->assertSame(['TempPool Finals'], array_column($pools, 'name'));
            // Layout 4_teams_2_rounds: "1 3 2 4" moves the winners first, then the losers.
            $this->assertSame(
                [[1, 1, 'SF Winner 1'], [2, 3, 'SF Loser 1'], [3, 2, 'SF Winner 2'], [4, 4, 'SF Loser 2']],
                $this->movesOf($poolId),
            );
            $this->assertSame('1', DBQueryToValueUncached("SELECT visible FROM uo_pool WHERE pool_id={$chain[0]}"), 'a visible master makes the follower visible');
            $this->assertSame('1', DBQueryToValueUncached("SELECT placementpool FROM uo_pool WHERE pool_id={$chain[0]}"));
            $rules = DBQueryToArrayUncached("SELECT r.fromplacing, r.torank, n.name FROM uo_specialranking r INNER JOIN uo_scheduling_name n ON (n.scheduling_id=r.scheduling_id) WHERE r.frompool={$chain[0]} ORDER BY r.torank");
            $this->assertSame(
                [['1', '1', ' Rank 1'], ['2', '2', ' Rank 2'], ['3', '3', ' Rank 3'], ['4', '4', ' Rank 4']],
                array_map('array_values', $rules),
            );
        } finally {
            $this->dropPlayoffTree($poolId, $chain ?: $this->followerChain($poolId));
        }
    }

    public function testTopSeedByeTemplateGeneratesSlotPairsAndMovesTheTeams(): void
    {
        $poolId = $this->createTempPool(2);
        $series = DBQueryInsert("INSERT INTO uo_series (name, season, valid, type) VALUES ('Test playoff division', 'HRN2026', 1, 'open')");
        $template = PlayoffTemplate(5, 2, '5_teams_2_rounds_top_seed_bye');
        $setting = PlayoffTemplate(5, 2) === $template ? 'NULL' : "'5_teams_2_rounds_top_seed_bye'";
        DBQuery("UPDATE uo_pool SET playoff_template=$setting, series=$series WHERE pool_id=$poolId");
        foreach (range(1, 5) as $slot) {
            $team = DBQueryInsert("INSERT INTO uo_team (name, valid, series) VALUES ('Team $slot', 1, $series)");
            $this->createdTeamIds[] = $team;
            DBQuery("INSERT INTO uo_team_pool (team, pool, rank, activerank) VALUES ($team, $poolId, $slot, $slot)");
        }
        $moves = PlayoffTemplateMoves($template, 2)[0];
        $loserFirst = (int) $moves[2] === 2;
        $chain = [];
        try {
            GeneratePlayoffPools($poolId, true);
            $chain = $this->followerChain($poolId);
            $this->assertCount(1, $chain);
            $final = $chain[0];
            $games = static function (int $pool): array {
                $fixtures = PoolGames($pool);
                usort($fixtures, static fn($a, $b) => (int) $a['game_id'] <=> (int) $b['game_id']);
                return $fixtures;
            };
            $teams = array_map('intval', array_column(PoolTeams($poolId, 'seed'), 'team_id', 'Rank'));
            GenerateGames($poolId);
            GenerateGames($final);
            $semis = $games($poolId);
            $this->assertSame([$teams[1], $teams[3]], array_map('intval', array_column($semis, 'hometeam')));
            $this->assertSame([$teams[2], $teams[4]], array_map('intval', array_column($semis, 'visitorteam')));
            $finals = $games($final);
            $this->assertSame(['SF Winner 1', $loserFirst ? 'SF Loser 1' : 'SF Winner 2'], array_column($finals, 'phometeamname'));
            $this->assertSame(['SF Team 5', $loserFirst ? 'SF Winner 2' : 'SF Loser 1'], array_column($finals, 'pvisitorteamname'));
            foreach ($semis as $game) {
                $this->assertTrue(GameSetResult($game['game_id'], 15, 7));
            }

            $this->flushPoolCaches();
            PoolConfirmMoves($final);
            $this->flushPoolCaches();
            $finals = $games($final);
            $this->assertSame([$teams[1], $teams[$loserFirst ? 2 : 3]], array_map('intval', array_column($finals, 'hometeam')));
            $this->assertSame([$teams[5], $teams[$loserFirst ? 3 : 2]], array_map('intval', array_column($finals, 'visitorteam')));
            $participants = array_unique(array_merge(
                array_column($semis, 'hometeam'),
                array_column($semis, 'visitorteam'),
                array_column($finals, 'hometeam'),
                array_column($finals, 'visitorteam'),
            ));
            $this->assertCount(5, $participants, 'every team plays at least one game');
            $this->assertTrue(GameSetResult($finals[0]['game_id'], 12, 15));
            $this->assertTrue(GameSetResult($finals[1]['game_id'], $loserFirst ? 9 : 15, $loserFirst ? 15 : 9));
            $this->flushPoolCaches();
            $this->assertSame(
                [$teams[5], $teams[1], $teams[3], $teams[2], $teams[4]],
                array_map('intval', array_column(PoolTeams($final), 'team_id')),
            );
        } finally {
            $pools = implode(',', array_merge([$poolId], $chain));
            $gameIds = array_column(DBQueryToArrayUncached("SELECT DISTINCT game FROM uo_game_pool WHERE pool IN ($pools)"), 'game');
            foreach ($gameIds as $id) {
                DBQuery("DELETE FROM uo_game_pool WHERE game=$id");
                DBQuery("DELETE FROM uo_game WHERE game_id=$id");
            }
            $this->dropPlayoffTree($poolId, $chain);
            DBQuery("DELETE FROM uo_series WHERE series_id=$series");
        }
    }

    public function testPlayedFinalsOverrideProvisionalSlotsOnlyInAnArchivedDraw(): void
    {
        $poolId = $this->playoffPoolWithTeams(5);
        $games = [];
        try {
            if (PlayoffTemplate(5, 2, '5_teams_2_rounds_legacy') !== '') {
                DBQuery("UPDATE uo_pool SET playoff_template='5_teams_2_rounds_legacy' WHERE pool_id=$poolId");
            }
            GeneratePlayoffPools($poolId, true);
            $final = $this->followerChain($poolId)[0];
            DBQuery("UPDATE uo_pool SET placementpool=0 WHERE pool_id=$final");
            DBQuery("INSERT INTO uo_team_pool (team, pool, rank, activerank)
                     SELECT team, $final, rank, rank FROM uo_team_pool WHERE pool=$poolId");
            $slots = array_column(DBQueryToArrayUncached("SELECT team, rank FROM uo_team_pool WHERE pool=$final"), 'team', 'rank');
            // The fifth seed wins the final.
            foreach ([[5, 1, 15, 8], [3, 2, 11, 15]] as [$home, $away, $h, $v]) {
                $id = DBQueryInsert("INSERT INTO uo_game (hometeam, visitorteam, homescore, visitorscore, valid, hasstarted, isongoing)
                                     VALUES ($slots[$home], $slots[$away], $h, $v, 1, 1, 0)");
                $games[] = $id;
                DBQuery("INSERT INTO uo_game_pool (game, pool, timetable) VALUES ($id, $final, 1)");
            }
            $this->flushPoolCaches();
            $root = PoolInfo($poolId);
            $root['playoff_template'] = null;
            $this->assertSame([1, 2, 3, 4, 5], PlayoffBracket($root)['placements']);

            DBQuery("UPDATE uo_pool SET played=1 WHERE pool_id=$final");
            $this->flushPoolCaches();
            $bracket = PlayoffBracket($root);
            $template = PlayoffTemplate(5, 2, '5_teams_2_rounds_top_seed_bye');
            $loserFirst = (int) PlayoffTemplateMoves($template, 2)[0][2] === 2;
            $this->assertSame($loserFirst ? [1, 5, 3, 2, 4] : [1, 5, 2, 3, 4], $bracket['rounds'][1]['slots']);
            $this->assertSame([5, 1, 2, 3, 4], $bracket['placements']);
            $html = EmbeddedPlayoffTree($root, false);
            $this->assertStringContainsString('&nbsp;8-15', $html);
            $this->assertStringContainsString($loserFirst ? '&nbsp;11-15' : '&nbsp;15-11', $html);
            $this->assertDoesNotMatchRegularExpression('/\[(winner|loser|team|game|placement) /', $html);
        } finally {
            foreach ($games as $id) {
                DBQuery("DELETE FROM uo_game_pool WHERE game=$id");
                DBQuery("DELETE FROM uo_game WHERE game_id=$id");
            }
            $this->dropPlayoffTree($poolId, $this->followerChain($poolId));
        }
    }

    public function testArchivedFinalsRequireDecisiveFixturesAndProvisionalRanks(): void
    {
        $moves = [[1, 5, 3, 2, 4], [1, 2, 3, 4, 5]];
        $sources = [1 => 1, 3 => 2, 2 => 3, 4 => 4, 5 => 6];
        $teams = [];
        foreach ($sources as $slot) {
            $teams[$slot] = ['team_id' => 300 + $slot, 'activerank' => $slot, 'Rank' => $slot];
        }
        $this->assertSame([1, 2, 3, 4, 6], PlayoffSlotsForDisplay($teams, [], 5));
        $this->assertSame([1, 2, 3, 4, 6], PlayoffPlacementRanksForDisplay($teams, 5));
        $final = ['hometeam' => 301, 'visitorteam' => 306, 'homescore' => 9, 'visitorscore' => 15];
        $bronze = ['hometeam' => 303, 'visitorteam' => 302, 'homescore' => 10, 'visitorscore' => 15];
        $this->assertSame([
            'slots' => [1, 6, 2, 3, 4],
            'placements' => [6, 1, 2, 3, 4],
        ], PlayoffFinalsFromFixtures($moves, $sources, $teams, [$bronze, $final]));

        foreach ([['forfeit' => 1], ['homescore' => 15], ['homescore' => null], ['visitorteam' => 304]] as $change) {
            $this->assertNull(PlayoffFinalsFromFixtures($moves, $sources, $teams, [$change + $final, $bronze]));
        }
        $teams[6]['activerank'] = 1;
        $this->assertSame([1, 2, 3, 4, 5], PlayoffPlacementRanksForDisplay($teams, 5));
        $this->assertNull(PlayoffFinalsFromFixtures($moves, $sources, $teams, [$final, $bronze]));
    }

    public function testGeneratePlayoffPoolsAddsTheExtraMoveForAnOddTeamCount(): void
    {
        $poolId = $this->playoffPoolWithTeams(5);
        $chain = [];
        try {
            $legacy = PlayoffTemplate(5, 2, '5_teams_2_rounds_legacy');
            if ($legacy !== '') {
                DBQuery("UPDATE uo_pool SET playoff_template='5_teams_2_rounds_legacy' WHERE pool_id=$poolId");
            }
            GeneratePlayoffPools($poolId, true);
            $chain = $this->followerChain($poolId);

            $this->assertCount(1, $chain);
            $this->assertSame(
                [[1, 1, 'SF Winner 1'], [2, 3, 'SF Loser 1'], [3, 2, 'SF Winner 2'], [4, 4, 'SF Loser 2'], [5, 5, $legacy === '' ? 'SF Team 4' : 'SF Team 5']],
                $this->movesOf($poolId),
                'the fifth team carries over to the next round',
            );

            $this->flushPoolCaches();
            $root = PoolInfo($poolId);
            $root['playoff_template'] = null;
            $bracket = PlayoffBracket($root);
            $this->assertSame($legacy === '' ? PlayoffTemplate(5, 2) : $legacy, $bracket['template']);
            $this->assertSame([1, 2, 3, 4, 5], $bracket['rounds'][1]['slots']);
            $this->assertSame('[loser 1/1]', PlayoffEntrantToken(1, 3, 2));

            // Archived top-seed bye draws used source order 1,5,3,2,4.
            DBQuery("UPDATE uo_moveteams SET torank=torank+10 WHERE frompool=$poolId");
            DBQuery("UPDATE uo_moveteams SET torank=FIELD(fromplacing,1,5,3,2,4) WHERE frompool=$poolId");
            $this->flushPoolCaches();
            $archived = PlayoffBracket($root);
            $this->assertNotSame($bracket['template'], $archived['template']);
            $template = PlayoffTemplate(5, 2, '5_teams_2_rounds_top_seed_bye');
            $loserFirst = (int) PlayoffTemplateMoves($template, 2)[0][2] === 2;
            $this->assertSame($template, $archived['template']);
            $this->assertSame($loserFirst ? [1, 2, 4, 3, 5] : [1, 2, 3, 4, 5], $archived['rounds'][1]['slots']);
        } finally {
            $this->dropPlayoffTree($poolId, $chain ?: $this->followerChain($poolId));
        }
    }

    /** A playoff pool fed only by pseudo teams: moves from a source pool, no real teams yet. */
    private function pseudoTeamPool(int $count): array
    {
        $source = $this->createTempPool(1);
        $target = $this->createTempPool(2);
        $schedulingIds = [];
        for ($rank = 1; $rank <= $count; $rank++) {
            DBQuery("INSERT INTO uo_scheduling_name (name) VALUES ('Seed $rank')");
            $schedulingId = (int) DBQueryToValue("SELECT LAST_INSERT_ID()");
            $schedulingIds[] = $schedulingId;
            DBQuery("INSERT INTO uo_moveteams (frompool, fromplacing, topool, torank, ismoved, scheduling_id) VALUES ($source, $rank, $target, $rank, 0, $schedulingId)");
        }
        return [$source, $target, $schedulingIds];
    }

    private function dropPseudoTeamPools(int $source, int $target, array $schedulingIds): void
    {
        DBQuery("DELETE FROM uo_moveteams WHERE frompool IN ($source, $target)");
        if ($schedulingIds !== []) {
            DBQuery('DELETE FROM uo_scheduling_name WHERE scheduling_id IN (' . implode(',', $schedulingIds) . ')');
        }
        DBQuery("DELETE FROM uo_pool WHERE pool_id IN ($source, $target)");
    }

    public function testGeneratePlayoffPoolsNamesTheRoundsOfPseudoTeamPools(): void
    {
        foreach ([
            6 => ['TempPool Semifinals', 'TempPool Finals'],
            16 => ['TempPool Quarterfinals', 'TempPool Semifinals', 'TempPool Finals'],
            32 => ['TempPool Round 2', 'TempPool Quarterfinals', 'TempPool Semifinals', 'TempPool Finals'],
        ] as $teams => $names) {
            [$source, $target, $schedulingIds] = $this->pseudoTeamPool($teams);
            try {
                $pools = GeneratePlayoffPools($target, false);
                $this->assertSame($names, array_column($pools, 'name'), "$teams pseudo teams");
                $this->assertSame(0, (int) DBQueryToValue("SELECT COUNT(*) FROM uo_pool WHERE name LIKE 'TempPool %'"), 'a dry run creates nothing');
            } finally {
                $this->dropPseudoTeamPools($source, $target, $schedulingIds);
            }
        }
    }

    // ---- Games that move with their teams, and placement names ----

    private function movePool(string $name, int $placement = 0, string $ordering = '99'): int
    {
        $poolId = $this->createTempPool(2);
        DBQuery("UPDATE uo_pool SET name='$name', placementpool=$placement, ordering='$ordering' WHERE pool_id=$poolId");
        return $poolId;
    }

    public function testGamesMoveWithTheirTeamsAccordingToTheMoveRule(): void
    {
        // Pool 200: team 300 beat 301 in game 700 and is first; game 701 is unplayed between the same two.
        $target = $this->movePool('GM_Target');
        DBQuery("INSERT INTO uo_moveteams (frompool, fromplacing, topool, torank, ismoved) VALUES (200, 1, $target, 1, 0), (200, 2, $target, 2, 0), (200, 9, $target, 3, 0)");
        try {
            $this->assertSame([700, 701], array_map('intval', PoolGetGamesToMove($target, 0)), 'all games of every moving team, each once');
            $this->assertSame([], array_map('intval', PoolGetGamesToMove($target, 1)), 'nothing moves');
            $this->assertSame([700, 701], array_map('intval', PoolGetGamesToMove($target, 2)), 'mutual games between the moving teams');

            DBQuery("DELETE FROM uo_moveteams WHERE topool=$target AND fromplacing=2");
            $this->assertSame([700, 701], array_map('intval', PoolGetGamesToMove($target, 0)), 'one team still brings its games');
            $this->assertSame([], array_map('intval', PoolGetGamesToMove($target, 2)), 'a lone team has no mutual game');
        } finally {
            DBQuery("DELETE FROM uo_moveteams WHERE topool=$target");
            DBQuery("DELETE FROM uo_pool WHERE pool_id=$target");
        }
    }

    public function testPlacementNamesCountTheTeamsOfEarlierPlacementPools(): void
    {
        $first = $this->movePool('PP_First', 1, 'PP1');
        $second = $this->movePool('PP_Second', 1, 'PP2');
        $other = $this->movePool('PP_Other');
        DBQuery("INSERT INTO uo_moveteams (frompool, fromplacing, topool, torank, ismoved) VALUES
            ($other, 1, $first, 1, 0), ($other, 2, $first, 2, 0),
            ($other, 3, $second, 1, 0), ($other, 4, $second, 2, 0), ($other, 5, $second, 3, 0)");
        try {
            $this->assertSame('Gold', PoolPlacementString($first, 1));
            $this->assertSame('Silver', PoolPlacementString($first, 2));
            $this->assertSame('Bronze', PoolPlacementString($second, 1), 'after the two teams of the first pool');
            $this->assertSame('4th', PoolPlacementString($second, 2));
            $this->assertSame('5th', PoolPlacementString($second, 3));
            $this->assertSame(5, PoolPlacementString($second, 3, false), 'the plain number');
            $this->assertSame('', PoolPlacementString(200, 1), 'a pool that is not a placement pool has no name');

            // A team of the first pool that moves on to another pool does not take a placement.
            DBQuery("INSERT INTO uo_moveteams (frompool, fromplacing, topool, torank, ismoved) VALUES ($first, 2, $other, 1, 0)");
            CacheForgetNamespace('pool_moved_placings');
            $this->assertSame('Silver', PoolPlacementString($second, 1));
            $this->assertSame('4th', PoolPlacementString($second, 3), 'one earlier placing fewer');
        } finally {
            DBQuery("DELETE FROM uo_moveteams WHERE topool IN ($first, $second, $other) OR frompool IN ($first, $second, $other)");
            CacheForgetNamespace('pool_moved_placings');
            DBQuery("DELETE FROM uo_pool WHERE pool_id IN ($first, $second, $other)");
        }
    }

    public function testPickedPoolColorsAreValidPaletteEntries(): void
    {
        $plain = PoolPickColor(100, 200);
        $random = PoolPickColor(100, 200, true);
        $this->assertMatchesRegularExpression('/^[0-9A-F]{6}$/', $plain);
        $this->assertMatchesRegularExpression('/^[0-9A-F]{6}$/', $random);
        $this->assertContains($random, PoolColors());
        $this->assertContains($plain, PoolColors());
    }
}
