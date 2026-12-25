<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use UltiorganizerHarness\Support\LegacyApp;

final class ScoringPairsIntegrationTest extends TestCase
{
    protected function setUp(): void
    {
        LegacyApp::resetRequestState();
        LegacyApp::loadLibFilesUsingProfile(['user.functions.php', 'game.functions.php'], 'season_stack');
        $GLOBALS['serverConf'] = GetSimpleServerConf();
        $_SESSION = [];
        DBTransactionBegin();
        $GLOBALS['uo_persistent_cache_bypass'] = true;
    }

    protected function tearDown(): void
    {
        DBTransactionRollback();
        unset($GLOBALS['uo_persistent_cache_bypass']);
        LegacyApp::closeDatabaseConnection();
    }

    private function calculateStats(): void
    {
        $_SESSION['userproperties']['userrole']['superadmin'] = true;
        try {
            CalcPlayerStats('HRN2026');
        } finally {
            unset($_SESSION['userproperties']);
        }
    }

    public function testRosterCountsKeepIdOrderAndExcludeGoalsForTheWrongSide(): void
    {
        $sql = ScoringPairCountsSql([301], false, true);
        $expected = [['a_id' => '802', 'b_id' => '803', 'a_to_b' => '1', 'b_to_a' => '1', 'total' => '2']];
        self::assertSame($expected, DBQueryToArrayUncached($sql));
        DBQuery("INSERT INTO uo_goal (game, num, assist, scorer, ishomegoal, iscallahan)
            VALUES (700, 5, 802, 803, 1, 0)");
        self::assertSame($expected, DBQueryToArrayUncached($sql));
        DBQuery('UPDATE uo_goal SET ishomegoal=0 WHERE game=700 AND num=5');
        self::assertSame('3', DBQueryToArrayUncached($sql)[0]['total']);
    }

    public function testAssistOrderingMovesTheProfileWithItsPlayerAndPreservesTies(): void
    {
        $pair = [
            'a_id' => 800, 'b_id' => 801, 'a_name' => 'Ari', 'b_name' => 'Bea',
            'a_profile' => null, 'b_profile' => 911, 'a_to_b' => 1, 'b_to_a' => 2, 'total' => 3,
        ];
        self::assertSame([
            'a_id' => 801, 'b_id' => 800, 'a_name' => 'Bea', 'b_name' => 'Ari',
            'a_profile' => 911, 'b_profile' => null, 'a_to_b' => 2, 'b_to_a' => 1, 'total' => 3,
        ], ScoringPairByAssists($pair));
        $pair['b_to_a'] = 1;
        $pair['total'] = 2;
        self::assertSame($pair, ScoringPairByAssists($pair));
    }

    public function testTableDistinguishesProfileIdsFromRosterIdsAndEscapesNames(): void
    {
        $pair = [
            'a_id' => 800, 'b_id' => 801, 'a_name' => 'A & B', 'b_name' => '<Bea>',
            'a_to_b' => 2, 'b_to_a' => 1, 'total' => 3,
        ];
        $html = ScoringPairsTable([$pair, $pair + ['a_profile' => 910, 'b_profile' => null]]);
        self::assertStringContainsString("<th class='center'>A &#8594; B</th><th class='center'>B &#8594; A</th>", $html);
        self::assertStringContainsString("<td>1.</td><td><a href='?view=playercard&amp;profile=800'>A &amp; B</a></td>"
            . "<td><a href='?view=playercard&amp;profile=801'>&lt;Bea&gt;</a></td>", $html);
        self::assertStringContainsString("<td>2.</td><td><a href='?view=playercard&amp;profile=910'>A &amp; B</a></td>"
            . "<td>&lt;Bea&gt;</td><td class='center'>2</td><td class='center'>1</td><td class='center'>3</td>", $html);
    }

    public function testProfilePairsCombineDirectionsWithinVisibleTeamsAndTypes(): void
    {
        DBQuery("INSERT INTO uo_player_profile (profile_id, firstname, lastname)
            VALUES (910, 'Ari', 'Ace'), (911, 'Bea', 'Blade')");
        DBQuery("UPDATE uo_player SET profile_id=player_id+110 WHERE player_id IN (800,801)");
        // Goal 1 is 801 to 800. Goal 3 is a Callahan with a recorded assist.
        DBQuery("INSERT INTO uo_goal (game, num, assist, scorer, ishomegoal, iscallahan) VALUES
            (700, 5, 800, 801, 1, 0), (700, 6, 801, 800, 1, 0), (700, 7, NULL, 801, 1, 0)");
        self::assertSame(3, (int) TeamScoringPairs(300)[0]['total']);
        self::assertSame([], ScoringPairsAllTime(10));
        $this->calculateStats();
        $all = ScoringPairsAllTime(10);
        self::assertCount(1, $all);
        self::assertSame(911, (int) $all[0]['a_id']);
        self::assertSame(910, (int) $all[0]['b_id']);
        self::assertSame('Bea Blade', $all[0]['a_name']);
        self::assertSame('Ari Ace', $all[0]['b_name']);
        self::assertSame(2, (int) $all[0]['a_to_b']);
        self::assertSame(1, (int) $all[0]['b_to_a']);
        self::assertSame(3, (int) $all[0]['total']);
        self::assertSame([], ScoringPairsAllTime(0));
        self::assertSame([], ScoringPairsAllTime(-1));
        self::assertSame($all, ScoringPairsAllTime(10, [300]));
        self::assertSame([], ScoringPairsAllTime(10, [301]));
        $typed = ScoringPairsAllTime(1, [], true);
        self::assertCount(1, $typed);
        self::assertSame('outdoor', $typed[0]['season_type']);
        self::assertSame('open', $typed[0]['series_type']);
        self::assertSame(3, (int) $typed[0]['total']);

        self::assertSame(911, (int) $typed[0]['a_id']);
        $team = TeamScoringPairs(300);
        self::assertCount(1, $team);
        self::assertSame(911, (int) $team[0]['a_profile']);
        self::assertSame(910, (int) $team[0]['b_profile']);
        DBQuery("INSERT INTO uo_goal (game, num, assist, scorer, ishomegoal, iscallahan)
            VALUES (700, 8, 800, 801, 1, 0)");
        self::assertSame(4, (int) TeamScoringPairs(300)[0]['total']);
        self::assertSame($all, ScoringPairsAllTime(10));
        self::assertSame($all, ScoringPairsAllTime(10, [300]));
        $this->calculateStats();
        $tie = ScoringPairsAllTime(10)[0];
        self::assertSame(910, (int) $tie['a_id']);
        self::assertSame(2, (int) $tie['a_to_b']);
        self::assertSame(2, (int) $tie['b_to_a']);
        DBQuery("INSERT INTO uo_goal (game, num, assist, scorer, ishomegoal, iscallahan)
            VALUES (700, 9, 800, 801, 1, 0)");
        $this->calculateStats();
        $lead = ScoringPairsAllTime(10)[0];
        self::assertSame(910, (int) $lead['a_id']);
        self::assertSame(3, (int) $lead['a_to_b']);
        self::assertSame(2, (int) $lead['b_to_a']);

        DBQuery("UPDATE uo_season SET public_event=0 WHERE season_id='HRN2026'");
        self::assertSame([], ScoringPairsAllTime(10));
        self::assertSame([], TeamScoringPairs(300));
    }

    public function testSameProfilesAcrossEventsKeepOnlySelectedClubTeamsAndLatestGame(): void
    {
        DBQuery("INSERT INTO uo_player_profile (profile_id, firstname, lastname)
            VALUES (910, 'Ari', 'Ace'), (911, 'Bea', 'Blade')");
        DBQuery("UPDATE uo_player SET profile_id=player_id+110 WHERE player_id IN (800,801)");
        // Earlier event with the same pair on another roster, assisting in the opposite direction.
        DBQuery("INSERT INTO uo_season (season_id, name, starttime, endtime, iscurrent, enrollopen, type,
            istournament, isinternational, isnationalteams, organizer, category, showspiritpoints,
            use_season_points, hide_time_on_scoresheet, event_readonly, api_public, public_event, timezone, spiritmode)
            VALUES ('OLD', 'Earlier Cup', '2025-06-01', '2025-06-02', 0, 0, 'outdoor',
            1, 0, 0, 'Org', 'test', 0, 0, 0, 0, 0, 1, 'Europe/Helsinki', 1003)");
        DBQuery("INSERT INTO uo_series (series_id, name, ordering, season, valid, type, color)
            VALUES (110, 'Open', 'A', 'OLD', 1, 'open', '336699')");
        DBQuery("INSERT INTO uo_team (team_id, name, valid, series)
            VALUES (310, 'Earlier Heat', 1, 110), (320, 'Other Club', 1, 110)");
        DBQuery("INSERT INTO uo_player (player_id, firstname, lastname, team, num, profile_id) VALUES
            (810, 'Ari', 'Ace', 310, 8, 910), (811, 'Bea', 'Blade', 310, 12, 911),
            (820, 'Ari', 'Ace', 320, 8, 910), (821, 'Bea', 'Blade', 320, 12, 911)");
        DBQuery("INSERT INTO uo_player_stats (player_id, profile_id, team, season, series, games) VALUES
            (810, 910, 310, 'OLD', 110, 1), (811, 911, 310, 'OLD', 110, 1),
            (820, 910, 320, 'OLD', 110, 1), (821, 911, 320, 'OLD', 110, 1)");
        DBQuery("INSERT INTO uo_scoring_pair_stats (assist, scorer, connections, last_time, last_game) VALUES
            (810, 811, 3, '2025-06-01', 710), (821, 820, 4, '2025-06-02', 720)");
        $this->calculateStats();

        $all = ScoringPairsAllTime(100);
        self::assertCount(1, $all);
        self::assertSame('911', $all[0]['a_id']);
        self::assertSame(['5', '3', '8'], [$all[0]['a_to_b'], $all[0]['b_to_a'], $all[0]['total']]);
        $club = ScoringPairsAllTime(100, [300, 310]);
        self::assertCount(1, $club);
        self::assertSame('910', $club[0]['a_id']);
        self::assertSame(['3', '1', '4'], [$club[0]['a_to_b'], $club[0]['b_to_a'], $club[0]['total']]);
        self::assertSame('Helsinki Heat', $club[0]['team_name']);
        self::assertSame('Other Club', ScoringPairsAllTime(100, [320])[0]['team_name']);
        self::assertSame('1', TeamScoringPairs(300)[0]['total']);

        DBQuery("UPDATE uo_season SET public_event=0 WHERE season_id='OLD'");
        self::assertSame('1', ScoringPairsAllTime(100)[0]['total']);
        self::assertSame('1', ScoringPairsAllTime(100, [300, 310])[0]['total']);
    }

    public function testRecalculationAndUndoRemoveOldConnections(): void
    {
        DBQuery("INSERT INTO uo_player_profile (profile_id, firstname, lastname)
            VALUES (910, 'Ari', 'Ace'), (911, 'Bea', 'Blade')");
        DBQuery("UPDATE uo_player SET profile_id=player_id+110 WHERE player_id IN (800,801)");
        $this->calculateStats();
        self::assertSame(1, (int) ScoringPairsAllTime(10)[0]['total']);
        DBQuery('UPDATE uo_goal SET assist=NULL WHERE game=700 AND num=1');
        self::assertSame([], TeamScoringPairs(300));
        self::assertSame(1, (int) ScoringPairsAllTime(10)[0]['total']);
        $this->calculateStats();
        self::assertSame([], ScoringPairsAllTime(10));
        DBQuery('UPDATE uo_goal SET assist=801 WHERE game=700 AND num=1');
        $this->calculateStats();
        self::assertSame(1, (int) ScoringPairsAllTime(10, [300])[0]['total']);
        $_SESSION['userproperties']['userrole']['superadmin'] = true;
        DeleteSeasonStats('HRN2026');
        unset($_SESSION['userproperties']);
        self::assertSame([], ScoringPairsAllTime(10, [300]));
        self::assertSame(1, (int) TeamScoringPairs(300)[0]['total']);
    }

    public function testEventPairsIncludeUnprofiledPlayersOnlyInCompletedGames(): void
    {
        $pairs = TeamScoringPairs(300);
        self::assertCount(1, $pairs);
        self::assertSame(801, (int) $pairs[0]['a_id']);
        self::assertSame(800, (int) $pairs[0]['b_id']);
        self::assertNull($pairs[0]['a_profile']);
        self::assertNull($pairs[0]['b_profile']);
        self::assertSame(1, (int) $pairs[0]['a_to_b']);
        self::assertSame(0, (int) $pairs[0]['b_to_a']);
        self::assertSame(1, (int) $pairs[0]['total']);
        DBQuery('UPDATE uo_game SET isongoing=1 WHERE game_id=700');
        self::assertSame([], TeamScoringPairs(300));
    }

    public function testClearedResultGoalsAreExcludedFromTeamAndArchivedPairs(): void
    {
        DBQuery("INSERT INTO uo_player_profile (profile_id, firstname, lastname)
            VALUES (910, 'Ari', 'Ace'), (911, 'Bea', 'Blade')");
        DBQuery("UPDATE uo_player SET profile_id=player_id+110 WHERE player_id IN (800,801)");
        $this->calculateStats();
        self::assertSame(1, (int) ScoringPairsAllTime(10)[0]['total']);
        self::assertSame(1, (int) TeamScoringPairs(300)[0]['total']);

        DBQuery("UPDATE uo_game SET hasstarted=0, isongoing=0 WHERE game_id=700");
        self::assertSame([], TeamScoringPairs(300));
        $this->calculateStats();
        self::assertSame([], ScoringPairsAllTime(10));

        DBQuery("UPDATE uo_game SET hasstarted=1 WHERE game_id=700");
        $this->calculateStats();
        self::assertSame(1, (int) ScoringPairsAllTime(10)[0]['total']);
    }
}
