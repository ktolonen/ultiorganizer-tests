<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use UltiorganizerHarness\Support\LegacyApp;

final class StatisticalFunctionsLibTest extends TestCase
{
    // Fixture: season='HRN2026' (type='outdoor'), series=100 (type='open'),
    // teams 300+301, uo_season_stats row, uo_series_stats row, uo_team_stats rows.

    protected function setUp(): void
    {
        LegacyApp::resetRequestState();
        LegacyApp::loadLibFilesUsingProfile(
            ['user.functions.php', 'game.functions.php', 'pool.functions.php', 'statistical.functions.php'],
            'database_only'
        );

        if (!isset($_SESSION)) {
            $_SESSION = [];
        }
        $_SESSION['uid'] = 'testuser';
        $_SESSION['userproperties']['userrole']['superadmin'] = true;
        // Prevent getSessionLocale() → GetDefaultLocale() (not loaded).
        $_SESSION['userproperties']['locale'] = 'en_US';

        global $serverConf;
        if (!isset($serverConf)) {
            $serverConf = [];
        }
        $serverConf['PersistentCacheEnabled'] = 'false';
    }

    protected function tearDown(): void
    {
        $this->removeSeededPlayerStats();
        unset($_SESSION['userproperties'], $_SESSION['uid']);
        LegacyApp::closeDatabaseConnection();
    }

    // DBQueryToValue/Array/Row/RowCount persistently cache by query string, and
    // $serverConf['PersistentCacheEnabled']='false' is not reliable in a
    // full-suite run, so seed-then-read tests flush explicitly.
    private static function flushQueryCaches(): void
    {
        foreach (['db_query_value', 'db_query_array', 'db_query_row', 'db_query_rowcount'] as $ns) {
            if (function_exists('CacheForgetPersistent')) {
                CacheForgetPersistent($ns);
            }
            if (function_exists('CacheForgetNamespace')) {
                CacheForgetNamespace($ns);
            }
        }
    }

    /**
     * uo_player_stats profile ids seeded by seedPlayerStats(), in the order the
     * three rows are written. uo_player_stats has PRIMARY KEY(player_id) and FKs
     * to uo_player and uo_player_profile, so each row reuses a fixture player and
     * gets its own throwaway profile.
     *
     *   profile 900 (player 800): goals 5, passes 1, callahans 2, games 2 → total 6
     *   profile 901 (player 801): goals 1, passes 4, callahans 1, games 4 → total 5
     *   profile 902 (player 802): goals 2, passes 2, callahans 3, games 6 → total 4
     *
     * Every ScoreboardAllTime sorting produces a different descending permutation
     * of these three, so an ordering assertion cannot pass under the wrong
     * ORDER BY:
     *
     *   total     [900, 901, 902]
     *   goal      [900, 902, 901]
     *   pass      [901, 902, 900]
     *   games     [902, 901, 900]
     *   callahan  [902, 900, 901]
     *
     * Keep them distinct when editing: games previously matched pass exactly,
     * which let the games test pass under a pass ORDER BY.
     */
    private const SEEDED_PROFILE_IDS = [900, 901, 902];

    private function seedPlayerStats(): void
    {
        foreach (self::SEEDED_PROFILE_IDS as $profileId) {
            DBQuery(sprintf(
                "INSERT INTO uo_player_profile (profile_id, firstname, lastname)
                 VALUES (%d, 'Stat', 'Profile%d')",
                $profileId,
                $profileId,
            ));
        }

        $rows = [
            // player_id, profile_id, team, games, goals, passes, callahans
            [800, 900, 300, 2, 5, 1, 2],
            [801, 901, 300, 4, 1, 4, 1],
            [802, 902, 301, 6, 2, 2, 3],
        ];
        foreach ($rows as [$playerId, $profileId, $team, $games, $goals, $passes, $callahans]) {
            DBQuery(sprintf(
                "INSERT INTO uo_player_stats
                    (player_id, profile_id, team, season, series, games, goals, passes, callahans)
                 VALUES (%d, %d, %d, 'HRN2026', 100, %d, %d, %d, %d)",
                $playerId,
                $profileId,
                $team,
                $games,
                $goals,
                $passes,
                $callahans,
            ));
        }

        self::flushQueryCaches();
    }

    private function removeSeededPlayerStats(): void
    {
        $ids = implode(',', self::SEEDED_PROFILE_IDS);
        DBQuery("DELETE FROM uo_player_stats WHERE profile_id IN ($ids)");
        DBQuery("DELETE FROM uo_player_profile WHERE profile_id IN ($ids)");
        self::flushQueryCaches();
    }

    /** @param array<int,array<string,mixed>> $rows */
    private static function profileOrder(array $rows): array
    {
        return array_map('intval', array_column($rows, 'profile_id'));
    }

    // --- IsSeasonStatsCalculated ---

    public function testIsSeasonStatsCalculatedReturnsTrueForFixtureSeason(): void
    {
        $this->assertTrue(IsSeasonStatsCalculated('HRN2026'));
    }

    public function testIsSeasonStatsCalculatedReturnsFalseForUnknownSeason(): void
    {
        $this->assertFalse(IsSeasonStatsCalculated('NOSUCHSEASON9999'));
    }

    // --- IsStatsDataAvailable ---

    public function testIsStatsDataAvailableReturnsTruthyWhenStatsExist(): void
    {
        // Fixture has a uo_season_stats row, so the SELECT 1 returns 1 (truthy).
        // assertNotNull was too weak — it would also pass on false/0/'' (stats absent).
        $this->assertEquals(1, IsStatsDataAvailable());
    }

    // --- DeleteSeasonStats ---

    public function testDeleteSeasonStatsOnNonExistentSeasonDoesNotThrow(): void
    {
        // Season has no stats rows — deletes 0 rows; permission guard passes (superadmin).
        DeleteSeasonStats('NOSUCHSTAT9999');
        $this->assertTrue(true);
    }

    // --- SeriesStatistics ---

    public function testSeriesStatisticsReturnsArrayForFixtureSeason(): void
    {
        $result = SeriesStatistics('HRN2026');
        $this->assertIsArray($result);
        $this->assertNotEmpty($result);
        $this->assertSame('100', (string) $result[0]['series_id']);
    }

    public function testSeriesStatisticsReturnsEmptyForUnknownSeason(): void
    {
        $result = SeriesStatistics('NOSEASONFOO');
        $this->assertIsArray($result);
        $this->assertCount(0, $result);
    }

    // --- SeriesStatisticsByType ---

    public function testSeriesStatisticsByTypeReturnsArrayForKnownTypes(): void
    {
        // Fixture series 100 (type='open') and season HRN2026 (type='outdoor') match, and
        // uo_series_stats has one precomputed row for series 100.
        $result = SeriesStatisticsByType('open', 'outdoor');
        $this->assertCount(1, $result);
        $this->assertSame('100', (string) $result[0]['series_id']);
        $this->assertSame('Open', $result[0]['seriesname']);
        $this->assertEquals(2, $result[0]['teams']);
        $this->assertEquals(2, $result[0]['games']);
        $this->assertEquals(4, $result[0]['players']);
        $this->assertEquals(26, $result[0]['goals_total']);
    }

    public function testSeriesStatisticsByTypeReturnsEmptyForUnknownTypes(): void
    {
        $result = SeriesStatisticsByType('nosuchtype', 'nosuchseasontype');
        $this->assertIsArray($result);
        $this->assertCount(0, $result);
    }

    // --- ALLSeriesStatistics ---

    public function testALLSeriesStatisticsReturnsArray(): void
    {
        $result = ALLSeriesStatistics();
        $this->assertIsArray($result);
        $this->assertNotEmpty($result);
    }

    // --- SeasonStatistics ---

    public function testSeasonStatisticsReturnsRowForFixtureSeason(): void
    {
        $row = SeasonStatistics('HRN2026');
        $this->assertIsArray($row);
        $this->assertSame('HRN2026', $row['season']);
    }

    public function testSeasonStatisticsReturnsFalseForUnknownSeason(): void
    {
        $this->assertFalse((bool) SeasonStatistics('NOSUCHSEASONFOO'));
    }

    // --- AllSeasonStatistics ---

    public function testAllSeasonStatisticsReturnsArray(): void
    {
        $result = AllSeasonStatistics();
        $this->assertIsArray($result);
        $this->assertNotEmpty($result);
    }

    // --- SeasonTeamStatistics ---

    public function testSeasonTeamStatisticsReturnsArrayForFixtureSeason(): void
    {
        $result = SeasonTeamStatistics('HRN2026');
        $this->assertIsArray($result);
        $this->assertNotEmpty($result);
    }

    // --- TeamStatistics ---

    public function testTeamStatisticsReturnsArrayForFixtureTeam(): void
    {
        $result = TeamStatistics(300);
        $this->assertIsArray($result);
        $this->assertNotEmpty($result);
        $this->assertSame('300', (string) $result[0]['team_id']);
    }

    public function testTeamStatisticsReturnsEmptyForUnknownTeam(): void
    {
        $result = TeamStatistics(99999);
        $this->assertIsArray($result);
        $this->assertCount(0, $result);
    }

    // --- TeamStandings ---

    public function testTeamStandingsReturnsTeamsForFixtureSeasonAndType(): void
    {
        $result = TeamStandings('HRN2026', 'open');
        $this->assertIsArray($result);
        $this->assertNotEmpty($result);
    }

    // --- TeamStatisticsByName ---

    public function testTeamStatisticsByNameReturnsArrayForKnownName(): void
    {
        $result = TeamStatisticsByName('Helsinki Heat', 'open');
        $this->assertIsArray($result);
        $this->assertNotEmpty($result);
    }

    public function testTeamStatisticsByNameReturnsEmptyForUnknownName(): void
    {
        $result = TeamStatisticsByName('NoSuchTeamXYZ', 'open');
        $this->assertIsArray($result);
        $this->assertCount(0, $result);
    }

    // --- PlayerStatistics ---

    public function testPlayerStatisticsReturnsArrayForAnyProfileId(): void
    {
        // Fixture has no uo_player_stats rows at all (populated only by CalcPlayerStats,
        // which the later tests in this class run and clean back up).
        $result = PlayerStatistics(800);
        $this->assertSame([], $result);
    }

    // --- AlltimeScoreboard ---

    public function testAlltimeScoreboardReturnsArray(): void
    {
        // Reads uo_player_stats, which is empty in the fixture.
        $result = AlltimeScoreboard('HRN2026', 'open');
        $this->assertSame([], $result);
    }

    // --- ScoreboardAllTime branches ---

    public function testScoreboardAllTimeDefaultSortingReturnsArray(): void
    {
        // Reads uo_player_stats, which is empty in the fixture, regardless of filters/sorting.
        $result = ScoreboardAllTime(10);
        $this->assertSame([], $result);
    }

    public function testScoreboardAllTimeWithBothTypeFiltersReturnsArray(): void
    {
        $result = ScoreboardAllTime(10, 'outdoor', 'open');
        $this->assertSame([], $result);
    }

    public function testScoreboardAllTimeWithOnlySeasonTypeReturnsArray(): void
    {
        $result = ScoreboardAllTime(10, 'outdoor', '');
        $this->assertSame([], $result);
    }

    public function testScoreboardAllTimeWithOnlySeriesTypeReturnsArray(): void
    {
        $result = ScoreboardAllTime(10, '', 'open');
        $this->assertSame([], $result);
    }

    // ScoreboardAllTime sortings, against seeded uo_player_stats rows. Each
    // sorting yields a different permutation of profiles 900/901/902 (see
    // seedPlayerStats), so these pin the ORDER BY rather than the row count.

    public function testScoreboardAllTimeTotalSortingOrdersByGoalsPlusPasses(): void
    {
        $this->seedPlayerStats();

        $result = ScoreboardAllTime(5, '', '', '', 'total');
        $this->assertSame([900, 901, 902], self::profileOrder($result));
        $this->assertEquals(6, $result[0]['total']);
    }

    public function testScoreboardAllTimeGoalSortingOrdersByGoalsTotal(): void
    {
        $this->seedPlayerStats();

        $result = ScoreboardAllTime(5, '', '', '', 'goal');
        $this->assertSame([900, 902, 901], self::profileOrder($result));
        $this->assertEquals(5, $result[0]['goalstotal']);
    }

    public function testScoreboardAllTimePassSortingOrdersByPassesTotal(): void
    {
        $this->seedPlayerStats();

        $result = ScoreboardAllTime(5, '', '', '', 'pass');
        $this->assertSame([901, 902, 900], self::profileOrder($result));
        $this->assertEquals(4, $result[0]['passestotal']);
    }

    public function testScoreboardAllTimeGamesSortingOrdersByGamesTotal(): void
    {
        $this->seedPlayerStats();

        // 902 leads on games while trailing on goals+passes, so this order is
        // reachable only through a games ORDER BY -- notably not through the
        // pass one, which leads with 901.
        $result = ScoreboardAllTime(5, '', '', '', 'games');
        $this->assertSame([902, 901, 900], self::profileOrder($result));
        $this->assertEquals(6, $result[0]['gamestotal']);
        $this->assertEquals(2, $result[2]['gamestotal']);
    }

    public function testScoreboardAllTimeCallahanSortingOrdersByCallahansTotal(): void
    {
        $this->seedPlayerStats();

        // Callahan ordering must differ from every other sorting: profile 902 has
        // the fewest goals+passes and the second-most games, so it can only lead
        // here if callahanstotal is what the query sorts on.
        $result = ScoreboardAllTime(5, '', '', '', 'callahan');
        $this->assertSame([902, 900, 901], self::profileOrder($result));
        $this->assertEquals(3, $result[0]['callahanstotal']);
        $this->assertEquals(2, $result[1]['callahanstotal']);
        $this->assertEquals(1, $result[2]['callahanstotal']);
    }

    public function testScoreboardAllTimeUnknownSortingFallsBackToTotalOrdering(): void
    {
        $this->seedPlayerStats();

        // Contrast against the callahan case above: an unrecognised sorting must
        // hit the default branch, not silently keep the previous ORDER BY.
        $this->assertSame(
            [900, 901, 902],
            self::profileOrder(ScoreboardAllTime(5, '', '', '', 'no-such-sorting')),
        );
        $this->assertSame(
            [902, 900, 901],
            self::profileOrder(ScoreboardAllTime(5, '', '', '', 'callahan')),
        );
    }

    public function testScoreboardAllTimeSumsCallahansAcrossRowsOfTheSameProfile(): void
    {
        // SUM(ps.callahans) grouped by profile: two rows sharing a profile must
        // aggregate, not report only one of them.
        $this->seedPlayerStats();
        DBQuery(
            "INSERT INTO uo_player_stats
                (player_id, profile_id, team, season, series, games, goals, passes, callahans)
             VALUES (803, 902, 301, 'HRN2026', 100, 1, 0, 0, 4)"
        );
        self::flushQueryCaches();

        $result = ScoreboardAllTime(5, '', '', '', 'callahan');
        $this->assertSame(902, (int) $result[0]['profile_id']);
        $this->assertEquals(7, $result[0]['callahanstotal']);

        DBQuery("DELETE FROM uo_player_stats WHERE player_id=803");
        self::flushQueryCaches();
    }

    public function testScoreboardAllTimeLimitCapsResultRows(): void
    {
        $this->seedPlayerStats();

        // Positive contrast: all three seeded profiles are visible without the cap.
        $this->assertCount(3, ScoreboardAllTime(5, '', '', '', 'callahan'));
        $this->assertSame([902], self::profileOrder(ScoreboardAllTime(1, '', '', '', 'callahan')));
    }

    public function testScoreboardAllTimeSeasonAndSeriesTypeFiltersMatchSeededRows(): void
    {
        $this->seedPlayerStats();

        // Seeded rows are in season HRN2026 (type 'outdoor') / series 100 (type
        // 'open'), so the matching filter keeps them and a non-matching one drops
        // them. The empty-result variants above only prove the query runs.
        $this->assertCount(3, ScoreboardAllTime(10, 'outdoor', 'open'));
        $this->assertSame([], ScoreboardAllTime(10, 'indoor', 'open'));
        $this->assertSame([], ScoreboardAllTime(10, 'outdoor', 'women'));
    }

    public function testMarathonRanksArchivedAppearancesAndKeepsFirstAndLatestTeams(): void
    {
        DBTransactionBegin();
        try {
            $this->seedPlayerStats();
            $_SESSION = [];
            DBQuery("INSERT INTO uo_season (season_id, name, starttime, endtime, iscurrent, enrollopen,
                type, istournament, isinternational, isnationalteams, organizer, category, public_event, timezone)
                VALUES ('MAR2025', 'Marathon Archive', '2025-01-02', '2025-01-03', 0, 0,
                'indoor', 1, 0, 0, 'Harness', 'test', 1, 'Europe/Helsinki')");
            DBQuery("INSERT INTO uo_series (series_id, name, ordering, season, valid, type, color)
                VALUES (110, 'Mixed', 'A', 'MAR2025', 1, 'mixed', '336699')");
            DBQuery("INSERT INTO uo_team (team_id, name, valid, series)
                VALUES (310, 'Earlier Heat', 1, 110)");
            DBQuery("INSERT INTO uo_player (player_id, firstname, lastname, team, num)
                VALUES (810, 'Stat', 'Profile900', 310, 8)");
            DBQuery("INSERT INTO uo_player_profile (profile_id, firstname, lastname)
                VALUES (903, 'Stat', 'Profile903')");
            DBQuery("INSERT INTO uo_player_stats (player_id, profile_id, team, season, series, games) VALUES
                (810, 900, 310, 'MAR2025', 110, 4), (803, 903, 301, 'HRN2026', 100, 0)");

            $overall = MarathonAllTime(10);
            self::assertSame([900, 902, 901], self::profileOrder($overall));
            self::assertSame(['6', '6', '4'], array_column($overall, 'gamestotal'));
            self::assertSame([900], self::profileOrder(MarathonAllTime(1)));
            self::assertSame('Stat Profile900', $overall[0]['player_name']);
            self::assertSame(['Marathon Archive', 'Earlier Heat'], [$overall[0]['first_event'], $overall[0]['first_team']]);
            self::assertSame(['Harness Invitational 2026', 'Helsinki Heat'], [$overall[0]['last_event'], $overall[0]['last_team']]);

            $typed = MarathonAllTime(1, byType: true);
            self::assertSame([900, 902], self::profileOrder($typed));
            self::assertSame(['indoor', 'outdoor'], array_column($typed, 'season_type'));
            self::assertSame(['mixed', 'open'], array_column($typed, 'series_type'));
            self::assertSame(['4', '6'], array_column($typed, 'gamestotal'));
            self::assertSame(['Marathon Archive', 'Earlier Heat'], [$typed[0]['last_event'], $typed[0]['last_team']]);

            DBQuery("UPDATE uo_season SET public_event=0 WHERE season_id='MAR2025'");
            DBQuery("UPDATE uo_player_stats SET games=1 WHERE player_id=803");
            $public = MarathonAllTime(10);
            self::assertSame([902, 901, 900, 903], self::profileOrder($public));
            self::assertSame(['6', '4', '2', '1'], array_column($public, 'gamestotal'));
            self::assertSame(['Harness Invitational 2026', 'Helsinki Heat'], [$public[2]['first_event'], $public[2]['first_team']]);
            self::assertSame([902], self::profileOrder(MarathonAllTime(1, byType: true)));
        } finally {
            DBTransactionRollback();
            self::flushQueryCaches();
        }
    }

    // --- SeasonSpiritTopTeamsBySeriesType ---

    public function testSeasonSpiritTopTeamsBySeriesTypeReturnsArray(): void
    {
        // Reads uo_team_spirit_stats, which has no fixture rows.
        $result = SeasonSpiritTopTeamsBySeriesType('HRN2026', 'open', 3);
        $this->assertSame([], $result);
    }

    // --- SetTeamSeasonStanding ---

    public function testSetTeamSeasonStandingRunsWithoutError(): void
    {
        // Team 300 has existing uo_team_stats row; UPDATE is idempotent with same standing.
        SetTeamSeasonStanding(300, 1);
        $standing = (int) DBQueryToValue("SELECT standing FROM uo_team_stats WHERE team_id=300");
        $this->assertSame(1, $standing);
    }

    // --- CalcSeasonStats ---

    public function testCalcSeasonStatsRunsWithoutErrorOnFixtureSeason(): void
    {
        // Recalculates stats for HRN2026; values match fixture so update is idempotent.
        CalcSeasonStats('HRN2026');
        $this->assertTrue(IsSeasonStatsCalculated('HRN2026'));
    }

    // --- CalcPlayerStats ---

    public function testCalcPlayerStatsRunsWithoutErrorWhenPlayersHaveNoProfile(): void
    {
        // All fixture players have profile_id=NULL → function skips all, no DB writes.
        CalcPlayerStats('HRN2026');
        $this->assertTrue(true);
    }

    public function testCalcPlayerStatsWritesStatsForPlayerWithProfile(): void
    {
        // Give player 800 (Ari Ace, team 300, played game 700 in HRN2026) a profile_id
        // so CalcPlayerStats covers the INSERT/UPDATE path (lines 452-500).
        DBQuery("INSERT INTO uo_player_profile (email) VALUES ('ari.ace@calcstats.test')");
        $profileId = (int) DBQueryToValue("SELECT LAST_INSERT_ID()");
        DBQuery("UPDATE uo_player SET profile_id=$profileId WHERE player_id=800");
        try {
            CalcPlayerStats('HRN2026');
            $row = DBQueryToArray("SELECT player_id, games FROM uo_player_stats WHERE player_id=800");
            $this->assertCount(1, $row);
            $this->assertGreaterThan(0, (int) $row[0]['games']);
        } finally {
            DBQuery("DELETE FROM uo_player_stats WHERE player_id=800");
            DBQuery("UPDATE uo_player SET profile_id=NULL WHERE player_id=800");
            DBQuery("DELETE FROM uo_player_profile WHERE profile_id=$profileId");
        }
    }

    // --- CalcSeriesStats ---

    public function testCalcSeriesStatsRunsWithoutErrorOnFixtureSeason(): void
    {
        CalcSeriesStats('HRN2026');
        $result = SeriesStatistics('HRN2026');
        $this->assertNotEmpty($result);
    }

    public function testSeasonPlayedPlayerCountsCountsPlayersOfCompletedGamesPerDivision(): void
    {
        $this->assertSame([100 => 4], SeasonPlayedPlayerCounts('HRN2026'));
        $this->assertSame([], SeasonPlayedPlayerCounts('NO-SUCH-EVENT'));

        // A rostered player without a recorded game is not counted.
        DBQuery("INSERT INTO uo_player (player_id, firstname, lastname, team, num, accredited) VALUES (9810, 'Bench', 'Warmer', 300, 99, 1)");
        // Contrast: a player who played a later game of the same division is counted once.
        DBQuery("INSERT INTO uo_played (player, game, num, accredited, acknowledged, captain) VALUES (9810, 701, 99, 1, 1, 0), (800, 701, 8, 1, 1, 0)");
        self::flushCaches();
        try {
            $this->assertSame([100 => 5], SeasonPlayedPlayerCounts('HRN2026'));

            // An ongoing game has no result yet; its players only count through other games.
            DBQuery("UPDATE uo_game SET isongoing=1 WHERE game_id=701");
            self::flushCaches();
            $this->assertSame([100 => 4], SeasonPlayedPlayerCounts('HRN2026'));
            DBQuery("UPDATE uo_game SET isongoing=1 WHERE game_id=700");
            self::flushCaches();
            $this->assertSame([], SeasonPlayedPlayerCounts('HRN2026'));
        } finally {
            DBQuery("DELETE FROM uo_played WHERE game=701");
            DBQuery("DELETE FROM uo_player WHERE player_id=9810");
            DBQuery("UPDATE uo_game SET isongoing=0 WHERE game_id IN (700, 701)");
            self::flushCaches();
        }
    }

    public function testCalcSeriesStatsRecomputesPerDivisionFromCompletedGames(): void
    {
        // A second division with one completed 5-2 game, and fixture game 701
        // finished 3-3 (draw, ongoing excluded below).
        DBQuery("INSERT INTO uo_series (series_id, name, type, season, ordering) VALUES (191, 'Second Division', 'Open', 'HRN2026', 'B')");
        DBQuery("INSERT INTO uo_pool (pool_id, name, ordering, visible, continuingpool, placementpool, teams, mvgames, series, type, played)
                 VALUES (291, 'Second Pool', 'B', 0, 0, 0, 0, 0, 191, 1, 0)");
        DBQuery("INSERT INTO uo_game (game_id, hometeam, visitorteam, homescore, visitorscore, hasstarted, isongoing, valid)
                 VALUES (791, 300, 301, 5, 2, 1, 0, 1)");
        DBQuery("INSERT INTO uo_game_pool (game, pool, timetable) VALUES (791, 291, 1)");
        self::flushCaches();
        try {
            CalcSeriesStats('HRN2026');
            $rows = [];
            foreach (SeriesStatistics('HRN2026') as $row) {
                $rows[(int) $row['series_id']] = $row;
            }
            // The fixture row claimed 2 games; only game 700 is completed.
            $this->assertEquals([2, 1, 26, 1, 4], [$rows[100]['teams'], $rows[100]['games'], $rows[100]['goals_total'], $rows[100]['home_wins'], $rows[100]['players']]);
            $this->assertEquals([0, 1, 7, 1, 0], [$rows[191]['teams'], $rows[191]['games'], $rows[191]['goals_total'], $rows[191]['home_wins'], $rows[191]['players']]);

            // Finishing game 701 as a 3-3 draw adds a game and goals, but no home win.
            DBQuery("UPDATE uo_game SET hasstarted=1, homescore=3, visitorscore=3 WHERE game_id=701");
            self::flushCaches();
            CalcSeriesStats('HRN2026');
            $first = DBQueryToRow("SELECT games, goals_total, home_wins FROM uo_series_stats WHERE series_id=100");
            $this->assertEquals([2, 32, 1], [$first['games'], $first['goals_total'], $first['home_wins']]);

            // An ongoing game is left out again.
            DBQuery("UPDATE uo_game SET isongoing=1 WHERE game_id=701");
            self::flushCaches();
            CalcSeriesStats('HRN2026');
            $this->assertEquals(1, DBQueryToValue("SELECT games FROM uo_series_stats WHERE series_id=100"));
        } finally {
            DBQuery("DELETE FROM uo_series_stats WHERE series_id=191");
            DBQuery("UPDATE uo_series_stats SET teams=2, games=2, players=4, goals_total=26, home_wins=1 WHERE series_id=100");
            DBQuery("DELETE FROM uo_game_pool WHERE game=791");
            DBQuery("DELETE FROM uo_game WHERE game_id=791");
            DBQuery("DELETE FROM uo_pool WHERE pool_id=291");
            DBQuery("DELETE FROM uo_series WHERE series_id=191");
            DBQuery("UPDATE uo_game SET hasstarted=0, isongoing=0, homescore=NULL, visitorscore=NULL WHERE game_id=701");
            self::flushCaches();
        }
    }

    public function testCalcSeasonStatsStoresTheSumOfPlayedPlayersAcrossDivisions(): void
    {
        try {
            CalcSeasonStats('HRN2026');
            $row = DBQueryToRow("SELECT teams, games, players, goals_total, home_wins FROM uo_season_stats WHERE season='HRN2026'");
            $this->assertEquals([2, 1, 4, 26, 1], [$row['teams'], $row['games'], $row['players'], $row['goals_total'], $row['home_wins']]);
        } finally {
            DBQuery("UPDATE uo_season_stats SET teams=2, games=2, players=4, goals_total=26, home_wins=1 WHERE season='HRN2026'");
            self::flushCaches();
        }
    }

    private static function flushCaches(): void
    {
        foreach (['db_query_value', 'db_query_array', 'db_query_row', 'db_query_rowcount'] as $ns) {
            CacheForgetNamespace($ns);
        }
    }

    // --- CalcTeamStats ---

    public function testCalcTeamStatsRunsWithoutErrorOnFixtureSeason(): void
    {
        CalcTeamStats('HRN2026');
        $result = SeasonTeamStatistics('HRN2026');
        $this->assertNotEmpty($result);
    }
}
