<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use UltiorganizerHarness\Support\LegacyApp;

final class PlayerFunctionsLibTest extends TestCase
{
    // Fixture: player 800 ('Ari Ace', team=300, num=8, accredited=1, profile_id=NULL),
    // game 700 (hometeam=300 vs visitorteam=301, homescore=15/visitorscore=11, hasstarted=1),
    // uo_played (800,700,num=8), uo_goal: player 800 scored once and assisted once in game 700.

    private ?int $testPlayerId    = null;
    private ?int $testProfileId   = null;
    /** Second player with no profile, used for SetPlayerProfile new-profile path. */
    private ?int $testPlayerId2   = null;

    protected function setUp(): void
    {
        LegacyApp::resetRequestState();
        LegacyApp::loadLibFilesUsingProfile(
            ['user.functions.php', 'player.functions.php'],
            'database_only'
        );

        if (!isset($_SESSION)) {
            $_SESSION = [];
        }
        $_SESSION['uid'] = 'testuser';
        $_SESSION['userproperties']['userrole']['superadmin'] = true;
        $_SESSION['userproperties']['locale'] = 'en_US';

        global $serverConf;
        if (!isset($serverConf)) {
            $serverConf = [];
        }
        $serverConf['PersistentCacheEnabled'] = 'false';

        // Insert test profile with enough fields for FindExistingPlayerProfileId tests.
        DBQuery("INSERT INTO uo_player_profile (firstname, lastname, accreditation_id, email, birthdate, num)
                 VALUES ('Pekka', 'Probe', 'TEST-ACCRID-999', 'pekka@probe.example', '1990-01-15', 7)");
        $this->testProfileId = (int) DBQueryToValue("SELECT LAST_INSERT_ID()");

        // Insert test player linked to the profile.
        DBQuery(sprintf(
            "INSERT INTO uo_player (firstname, lastname, team, num, accreditation_id, accredited, profile_id)
             VALUES ('Pekka', 'Probe', 300, 7, 'TEST-ACCRID-999', 1, %d)",
            $this->testProfileId
        ));
        $this->testPlayerId = (int) DBQueryToValue("SELECT LAST_INSERT_ID()");

        // Player without a profile, used for new-profile INSERT paths.
        DBQuery("INSERT INTO uo_player (firstname, lastname, team, num, accredited, profile_id)
                 VALUES ('BrandNew', 'Player', 300, 5, 1, NULL)");
        $this->testPlayerId2 = (int) DBQueryToValue("SELECT LAST_INSERT_ID()");
    }

    protected function tearDown(): void
    {
        if ($this->testPlayerId2 !== null) {
            $profileId2 = (int) DBQueryToValue(sprintf(
                "SELECT profile_id FROM uo_player WHERE player_id=%d", $this->testPlayerId2
            ));
            if ($profileId2 > 0) {
                DBQuery(sprintf("DELETE FROM uo_urls WHERE owner='player' AND owner_id=%d", $profileId2));
                DBQuery(sprintf("DELETE FROM uo_player_profile WHERE profile_id=%d", $profileId2));
            }
            DBQuery(sprintf("DELETE FROM uo_player WHERE player_id=%d", $this->testPlayerId2));
            $this->testPlayerId2 = null;
        }
        if ($this->testProfileId !== null) {
            DBQuery(sprintf("DELETE FROM uo_urls WHERE owner='player' AND owner_id=%d", $this->testProfileId));
        }
        if ($this->testPlayerId !== null) {
            DBQuery(sprintf("DELETE FROM uo_player WHERE player_id=%d", $this->testPlayerId));
        }
        if ($this->testProfileId !== null) {
            DBQuery(sprintf("DELETE FROM uo_player_profile WHERE profile_id=%d", $this->testProfileId));
        }
        unset($_SESSION['userproperties'], $_SESSION['uid']);
        LegacyApp::closeDatabaseConnection();
    }

    // --- NormalizedPlayerNumberSql ---

    public function testNormalizedPlayerNumberSqlReturnsNullForEmptyString(): void
    {
        $this->assertSame('NULL', NormalizedPlayerNumberSql(''));
    }

    public function testNormalizedPlayerNumberSqlReturnsNullForWhitespaceOnly(): void
    {
        $this->assertSame('NULL', NormalizedPlayerNumberSql('  '));
    }

    public function testNormalizedPlayerNumberSqlReturnsNullForNull(): void
    {
        $this->assertSame('NULL', NormalizedPlayerNumberSql(null));
    }

    public function testNormalizedPlayerNumberSqlReturnsNullForNonNumericString(): void
    {
        $this->assertSame('NULL', NormalizedPlayerNumberSql('abc'));
    }

    public function testNormalizedPlayerNumberSqlReturnsNullForNegativeNumber(): void
    {
        $this->assertSame('NULL', NormalizedPlayerNumberSql('-1'));
    }

    public function testNormalizedPlayerNumberSqlReturnsNullForNumberAboveMaxRange(): void
    {
        $this->assertSame('NULL', NormalizedPlayerNumberSql('100'));
    }

    public function testNormalizedPlayerNumberSqlReturnsStringForValidNumber(): void
    {
        $this->assertSame('42', NormalizedPlayerNumberSql('42'));
    }

    public function testNormalizedPlayerNumberSqlReturnsZeroString(): void
    {
        $this->assertSame('0', NormalizedPlayerNumberSql(0));
    }

    public function testNormalizedPlayerNumberSqlTrimsAndConvertsValidNumber(): void
    {
        $this->assertSame('5', NormalizedPlayerNumberSql(' 5 '));
    }

    // --- SetPlayerProfileDefaultNumberIfEmpty ---

    public function testSetPlayerProfileDefaultNumberIfEmptyReturnsFalseForEmptyProfileId(): void
    {
        $this->assertFalse(SetPlayerProfileDefaultNumberIfEmpty(0, 5));
    }

    public function testSetPlayerProfileDefaultNumberIfEmptyReturnsFalseForZeroNumber(): void
    {
        $this->assertFalse(SetPlayerProfileDefaultNumberIfEmpty($this->testProfileId, 0));
    }

    public function testSetPlayerProfileDefaultNumberIfEmptyUpdatesWhenNumberNotSet(): void
    {
        // testProfile currently has num=7. Set it to NULL first so the update can fire.
        DBQuery(sprintf("UPDATE uo_player_profile SET num=NULL WHERE profile_id=%d", $this->testProfileId));
        SetPlayerProfileDefaultNumberIfEmpty($this->testProfileId, 88);
        $num = (int) DBQueryToValue(sprintf(
            "SELECT num FROM uo_player_profile WHERE profile_id=%d", $this->testProfileId
        ));
        $this->assertSame(88, $num);
    }

    // --- PlayerInfo ---

    public function testPlayerInfoReturnsRowForFixturePlayer(): void
    {
        $info = PlayerInfo(800);
        $this->assertIsArray($info);
        $this->assertSame('800', (string) $info['player_id']);
        $this->assertSame('Ari', $info['firstname']);
        $this->assertSame('Ace', $info['lastname']);
    }

    public function testPlayerInfoReturnsFalseForUnknownPlayer(): void
    {
        $this->assertFalse((bool) PlayerInfo(99999));
    }

    // --- PlayerName ---

    public function testPlayerNameReturnsFullNameForFixturePlayer(): void
    {
        $this->assertSame('Ari Ace', PlayerName(800));
    }

    public function testPlayerNameReturnsEmptyStringForUnknownPlayer(): void
    {
        $this->assertSame('', PlayerName(99999));
    }

    // --- PlayerProfile ---

    public function testPlayerProfileReturnsRowForTestProfile(): void
    {
        $profile = PlayerProfile($this->testProfileId);
        $this->assertIsArray($profile);
        $this->assertSame('Pekka', $profile['firstname']);
        $this->assertSame('Probe', $profile['lastname']);
    }

    public function testPlayerProfileReturnsFalseForUnknownProfile(): void
    {
        $this->assertFalse((bool) PlayerProfile(99999));
    }

    // --- PlayerLatestId ---

    public function testPlayerLatestIdReturnsPlayerIdForTestProfile(): void
    {
        $latest = (int) PlayerLatestId($this->testProfileId);
        $this->assertSame($this->testPlayerId, $latest);
    }

    public function testPlayerLatestIdReturnsNegativeOneForEmptyProfileId(): void
    {
        $this->assertSame(-1, (int) PlayerLatestId(0));
    }

    // --- PlayerListAll ---

    public function testPlayerListAllReturnsResourceWithAccreditedPlayers(): void
    {
        $result = PlayerListAll();
        $this->assertNotFalse($result);
        $rows = mysqli_fetch_all($result, MYSQLI_ASSOC);
        $ids = array_column($rows, 'player_id');
        $this->assertContains((string) $this->testPlayerId, $ids);
    }

    public function testPlayerListAllWithLastnameFilterNarrowsResults(): void
    {
        $result = PlayerListAll('Probe');
        $this->assertNotFalse($result);
        $rows = mysqli_fetch_all($result, MYSQLI_ASSOC);
        foreach ($rows as $row) {
            $this->assertStringStartsWith('P', strtoupper($row['lastname']));
        }
    }

    // --- PlayerListAllArray ---

    public function testPlayerListAllArrayReturnsArrayOfAccreditedPlayers(): void
    {
        $players = PlayerListAllArray();
        $this->assertIsArray($players);
        $this->assertNotEmpty($players);
    }

    // --- SeasonPlayersMissingNumbers ---

    public function testSeasonPlayersMissingNumbersReturnsArray(): void
    {
        $result = SeasonPlayersMissingNumbers('HRN2026');
        $this->assertSame([], $result);
    }

    // --- SeasonPlayersDuplicateNumbers ---

    public function testSeasonPlayersDuplicateNumbersReturnsArray(): void
    {
        $result = SeasonPlayersDuplicateNumbers('HRN2026');
        $this->assertSame([], $result);
    }

    // --- SearchPlayerProfiles ---

    public function testSearchPlayerProfilesReturnsArrayForEmptySearch(): void
    {
        $result = SearchPlayerProfiles('', '');
        $this->assertIsArray($result);
        $this->assertNotEmpty($result);
    }

    public function testSearchPlayerProfilesFindsTestProfileByName(): void
    {
        $result = SearchPlayerProfiles('Pekka', 'Probe');
        $this->assertIsArray($result);
        $profileIds = array_column($result, 'profile_id');
        $this->assertContains((string) $this->testProfileId, $profileIds);
    }

    public function testSearchPlayerProfilesWithIncludeEmailReturnsEmailColumn(): void
    {
        $result = SearchPlayerProfiles('Pekka', 'Probe', true);
        $this->assertIsArray($result);
        $this->assertNotEmpty($result);
        $this->assertArrayHasKey('email', $result[0]);
    }

    // --- PlayerInfoByAccrId ---

    public function testPlayerInfoByAccrIdReturnsFalseForUnknownAccrId(): void
    {
        $result = PlayerInfoByAccrId('NO-SUCH-ACCRID', 100);
        $this->assertFalse((bool) $result);
    }

    // --- Players ---

    public function testPlayersReturnsResourceForDefaultParameters(): void
    {
        $result = Players();
        $this->assertNotFalse($result);
    }

    // --- PlayerNumber ---

    public function testPlayerNumberReturnsGameNumberFromUoPlayedForFixturePlayer(): void
    {
        // uo_played (800, 700, num=8) → game number is 8
        $this->assertSame(8, PlayerNumber(800, 700));
    }

    public function testPlayerNumberFallsBackToDefaultNumWhenNoUoPlayedRow(): void
    {
        // Player 800 has no uo_played row for game 701 → falls back to player.num=8
        $this->assertSame(8, PlayerNumber(800, 701));
    }

    public function testPlayerNumberReturnsNegativeOneForUnknownPlayer(): void
    {
        $this->assertSame(-1, PlayerNumber(99999, 700));
    }

    // --- PlayerSeasonGames ---

    public function testPlayerSeasonGamesReturnsGamesWithScoringActivity(): void
    {
        // Player 800 scored and assisted in game 700.
        $games = PlayerSeasonGames(800, 'HRN2026');
        $this->assertIsArray($games);
        $ids = array_column($games, 'game_id');
        $this->assertContains('700', $ids);
    }

    // --- PlayerSeasonPlayedGames ---

    public function testPlayerSeasonPlayedGamesReturnsCountForFixturePlayer(): void
    {
        $count = (int) PlayerSeasonPlayedGames(800, 'HRN2026');
        $this->assertGreaterThanOrEqual(1, $count);
    }

    // --- PlayerSeasonTeamPlayedGames ---

    public function testPlayerSeasonTeamPlayedGamesReturnsCountForFixturePlayer(): void
    {
        $count = (int) PlayerSeasonTeamPlayedGames(800, 300, 'HRN2026');
        $this->assertGreaterThanOrEqual(0, $count);
    }

    // --- PlayerSeasonPasses ---

    public function testPlayerSeasonPassesReturnsCountForFixturePlayer(): void
    {
        // Player 800 assisted goal 3 in game 700.
        $passes = (int) PlayerSeasonPasses(800, 'HRN2026');
        $this->assertSame(1, $passes);
    }

    // --- PlayerSeasonGoals ---

    public function testPlayerSeasonGoalsReturnsCountForFixturePlayer(): void
    {
        // Player 800 scored goal 1 in game 700.
        $goals = (int) PlayerSeasonGoals(800, 'HRN2026');
        $this->assertSame(1, $goals);
    }

    // --- PlayerSeasonDefenses ---

    public function testPlayerSeasonDefensesReturnsZeroForFixturePlayer(): void
    {
        $defenses = (int) PlayerSeasonDefenses(800, 'HRN2026');
        $this->assertSame(0, $defenses);
    }

    // --- PlayerSeasonCallahanGoals ---

    public function testPlayerSeasonCallahanGoalsCountsOnlyCallahanGoals(): void
    {
        // Both players scored exactly one goal in game 700, but only 801's is a
        // callahan. Asserting both pins the iscallahan=1 filter: a query that
        // dropped it would report 1 for each.
        $this->assertSame(1, (int) PlayerSeasonCallahanGoals(801, 'HRN2026'));
        $this->assertSame(0, (int) PlayerSeasonCallahanGoals(800, 'HRN2026'));
    }

    // --- PlayerSeasonWins ---

    public function testPlayerSeasonWinsReturnsWinCountForFixturePlayer(): void
    {
        // Game 700: team 300 won 15-11; player 800 was on team 300.
        $wins = (int) PlayerSeasonWins(800, 300, 'HRN2026');
        $this->assertSame(1, $wins);
    }

    // --- SeasonPlayerStatRows ---

    public function testSeasonPlayerStatRowsAgreesWithPerPlayerHelpers(): void
    {
        // The grouped season aggregates must report exactly what the per-player
        // helpers report; this is the contract CalcPlayerStats() relies on.
        $rows = SeasonPlayerStatRows('HRN2026');

        $this->assertArrayHasKey(800, $rows);
        $this->assertSame((int) PlayerSeasonPlayedGames(800, 'HRN2026'), $rows[800]['games']);
        $this->assertSame((int) PlayerSeasonGoals(800, 'HRN2026'), $rows[800]['goals']);
        $this->assertSame((int) PlayerSeasonPasses(800, 'HRN2026'), $rows[800]['passes']);
        $this->assertSame((int) PlayerSeasonCallahanGoals(800, 'HRN2026'), $rows[800]['callahans']);
        $this->assertSame((int) PlayerSeasonWins(800, 300, 'HRN2026'), $rows[800]['wins']);
    }

    public function testSeasonPlayerStatRowsSeparatesCallahanGoalsFromGoals(): void
    {
        // Both players scored exactly one goal in game 700, but only 801's is a
        // callahan. A single pass that lost the iscallahan filter would report
        // a callahan for 800 as well.
        $rows = SeasonPlayerStatRows('HRN2026');

        $this->assertSame(1, $rows[800]['goals']);
        $this->assertSame(0, $rows[800]['callahans']);
        $this->assertSame(1, $rows[801]['goals']);
        $this->assertSame(1, $rows[801]['callahans']);
    }

    public function testSeasonPlayerStatRowsReadsDefensesOnlyWhenRequested(): void
    {
        $rows = SeasonPlayerStatRows('HRN2026');
        $this->assertSame(0, $rows[800]['defenses']);

        $withDefenses = SeasonPlayerStatRows('HRN2026', true);
        $this->assertSame((int) PlayerSeasonDefenses(800, 'HRN2026'), $withDefenses[800]['defenses']);
    }

    public function testSeasonPlayerStatRowsKeepsSeasonPlayersWithoutGames(): void
    {
        // The player added in setUp() belongs to team 300 but has no played
        // rows, so it must still appear with zero counts and its team details.
        $rows = SeasonPlayerStatRows('HRN2026');

        $this->assertArrayHasKey($this->testPlayerId, $rows);
        $this->assertSame(0, $rows[$this->testPlayerId]['games']);
        $this->assertSame(0, $rows[$this->testPlayerId]['wins']);
        $this->assertSame(300, (int) $rows[$this->testPlayerId]['team']);
        $this->assertSame($this->testProfileId, (int) $rows[$this->testPlayerId]['profile_id']);
    }

    // --- PlayerGameEvents ---

    public function testPlayerGameEventsReturnsScoringEventsForFixturePlayer(): void
    {
        // Player 800 scored goal 1 and assisted goal 3 in game 700.
        $events = PlayerGameEvents(800, 700);
        $this->assertIsArray($events);
        $this->assertCount(2, $events);
    }

    public function testPlayerGameEventsReturnsEmptyForPlayerWithNoEvents(): void
    {
        $events = PlayerGameEvents(99999, 700);
        $this->assertIsArray($events);
        $this->assertCount(0, $events);
    }

    // --- FindExistingPlayerProfileId ---

    public function testFindExistingPlayerProfileIdReturnsZeroForNonArrayInput(): void
    {
        $this->assertSame(0, FindExistingPlayerProfileId('notanarray'));
    }

    public function testFindExistingPlayerProfileIdReturnsZeroForEmptyArray(): void
    {
        $this->assertSame(0, FindExistingPlayerProfileId([]));
    }

    public function testFindExistingPlayerProfileIdMatchesByAccreditationId(): void
    {
        $result = FindExistingPlayerProfileId(['accreditation_id' => 'TEST-ACCRID-999']);
        $this->assertSame($this->testProfileId, $result);
    }

    public function testFindExistingPlayerProfileIdMatchesByEmailAndName(): void
    {
        $result = FindExistingPlayerProfileId([
            'firstname'  => 'Pekka',
            'lastname'   => 'Probe',
            'email'      => 'pekka@probe.example',
        ]);
        $this->assertSame($this->testProfileId, $result);
    }

    public function testFindExistingPlayerProfileIdMatchesByNameAndBirthdate(): void
    {
        $result = FindExistingPlayerProfileId([
            'firstname' => 'Pekka',
            'lastname'  => 'Probe',
            'birthdate' => '1990-01-15',
        ]);
        $this->assertSame($this->testProfileId, $result);
    }

    public function testFindExistingPlayerProfileIdReturnsZeroForNoMatch(): void
    {
        $result = FindExistingPlayerProfileId([
            'firstname'  => 'Nobody',
            'lastname'   => 'Nowhere',
            'email'      => 'nobody@nowhere.example',
        ]);
        $this->assertSame(0, $result);
    }

    // --- SetPlayerNumber ---

    public function testSetPlayerNumberUpdatesNumberForTestPlayer(): void
    {
        SetPlayerNumber($this->testPlayerId, 55);
        $num = (int) DBQueryToValue(sprintf(
            "SELECT num FROM uo_player WHERE player_id=%d", $this->testPlayerId
        ));
        $this->assertSame(55, $num);
    }

    public function testSetPlayerNumberSetsNullForInvalidNumber(): void
    {
        SetPlayerNumber($this->testPlayerId, 'bad');
        $result = DBQueryToValue(sprintf(
            "SELECT num FROM uo_player WHERE player_id=%d", $this->testPlayerId
        ));
        $this->assertNull($result);
    }

    // --- SetPlayer ---

    public function testSetPlayerUpdatesPlayerFields(): void
    {
        SetPlayer($this->testPlayerId, 33, 'Updated', 'Probe', 'NEW-ACCRID', $this->testProfileId);
        $info = PlayerInfo($this->testPlayerId);
        $this->assertSame('Updated', $info['firstname']);
        $this->assertSame('33', (string) $info['num']);
    }

    // --- SetPlayerProfile ---

    public function testSetPlayerProfileUpdatesExistingProfile(): void
    {
        $profile = [
            'accreditation_id' => 'TEST-ACCRID-999',
            'firstname' => 'PekkaUpdated',
            'lastname' => 'Probe',
            'num' => '7',
            'email' => 'pekka@probe.example',
            'nickname' => '',
            'gender' => '',
            'info' => '',
            'national_id' => '',
            'birthdate' => '1990-01-15',
            'birthplace' => '',
            'nationality' => '',
            'throwing_hand' => '',
            'height' => '',
            'weight' => '',
            'position' => '',
            'story' => '',
            'achievements' => '',
            'public' => '1',
        ];
        SetPlayerProfile(300, $this->testPlayerId, $profile);
        $updated = PlayerProfile($this->testProfileId);
        $this->assertSame('PekkaUpdated', $updated['firstname']);
    }

    // --- Private profile fields of shared profiles ---

    /** Adds a player in team 301 linked to the test profile, so the profile is shared outside team 300. */
    private function addOutsiderOnTestProfile(): int
    {
        DBQuery(sprintf(
            "INSERT INTO uo_player (firstname, lastname, team, num, accredited, profile_id)
             VALUES ('Outside', 'Sharer', 301, 41, 1, %d)",
            $this->testProfileId
        ));
        return (int) DBQueryToValue("SELECT LAST_INSERT_ID()");
    }

    private function sharedProfileInput(string $public): array
    {
        return [
            'accreditation_id' => 'TEST-ACCRID-999',
            'firstname' => 'Pekka',
            'lastname' => 'Probe',
            'num' => '7',
            'email' => 'attacker@evil.example',
            'nickname' => 'Pete',
            'gender' => '',
            'info' => 'overwritten info',
            'national_id' => 'NAT-NEW',
            'birthdate' => '2001-02-03',
            'birthplace' => '',
            'nationality' => '',
            'throwing_hand' => '',
            'height' => '',
            'weight' => '',
            'position' => '',
            'story' => '',
            'achievements' => '',
            'public' => $public,
        ];
    }

    public function testPrivateProfileRightForTeamAdminEndsWhenProfileIsSharedOutsideTheirTeams(): void
    {
        unset($_SESSION['userproperties']['userrole']['superadmin']);
        $_SESSION['userproperties']['userrole']['teamadmin'] = [300 => 1];
        $outsider = null;
        try {
            $this->assertTrue(hasEditPlayerProfileRight($this->testPlayerId));
            $this->assertTrue(hasEditPlayerProfilePrivateRight($this->testPlayerId));

            $outsider = $this->addOutsiderOnTestProfile();
            // The plain right stays; only the private-field right is withdrawn.
            $this->assertTrue(hasEditPlayerProfileRight($this->testPlayerId));
            $this->assertFalse(hasEditPlayerProfilePrivateRight($this->testPlayerId));

            // Admin of both teams covers every player on the profile again.
            $_SESSION['userproperties']['userrole']['teamadmin'] = [300 => 1, 301 => 1];
            $this->assertTrue(hasEditPlayerProfilePrivateRight($this->testPlayerId));
        } finally {
            if ($outsider !== null) {
                DBQuery(sprintf("DELETE FROM uo_player WHERE player_id=%d", $outsider));
            }
        }
    }

    public function testPrivateProfileRightKeptByHigherRolesOnSharedProfile(): void
    {
        $outsider = $this->addOutsiderOnTestProfile();
        try {
            // superadmin (set in setUp)
            $this->assertTrue(hasEditPlayerProfilePrivateRight($this->testPlayerId));

            unset($_SESSION['userproperties']['userrole']['superadmin']);
            $this->assertFalse(hasEditPlayerProfilePrivateRight($this->testPlayerId));

            $_SESSION['userproperties']['userrole']['seasonadmin'] = ['HRN2026' => 1];
            $this->assertTrue(hasEditPlayerProfilePrivateRight($this->testPlayerId));
            unset($_SESSION['userproperties']['userrole']['seasonadmin']);

            $_SESSION['userproperties']['userrole']['seriesadmin'] = [100 => 1];
            $this->assertTrue(hasEditPlayerProfilePrivateRight($this->testPlayerId));
            unset($_SESSION['userproperties']['userrole']['seriesadmin']);

            $_SESSION['userproperties']['userrole']['playeradmin'] = [$this->testProfileId => 1];
            $this->assertTrue(hasEditPlayerProfilePrivateRight($this->testPlayerId));
            unset($_SESSION['userproperties']['userrole']['playeradmin']);

            $this->assertFalse(hasEditPlayerProfilePrivateRight($this->testPlayerId));
        } finally {
            DBQuery(sprintf("DELETE FROM uo_player WHERE player_id=%d", $outsider));
        }
    }

    public function testPrivateProfileRightChecksTheGivenProfileInsteadOfThePlayersOwn(): void
    {
        unset($_SESSION['userproperties']['userrole']['superadmin']);
        $_SESSION['userproperties']['userrole']['teamadmin'] = [300 => 1];
        $outsider = $this->addOutsiderOnTestProfile();
        try {
            // Player 2 has no profile, so on its own the right is granted.
            $this->assertTrue(hasEditPlayerProfilePrivateRight($this->testPlayerId2));
            // Linking it to the shared profile is what must be refused.
            $this->assertFalse(hasEditPlayerProfilePrivateRight($this->testPlayerId2, $this->testProfileId));
        } finally {
            DBQuery(sprintf("DELETE FROM uo_player WHERE player_id=%d", $outsider));
        }
    }

    public function testSetPlayerProfileKeepsPrivateFieldsOfSharedProfileForTeamAdmin(): void
    {
        DBQuery(sprintf(
            "UPDATE uo_player_profile SET info='stored info', national_id='NAT-OLD', public='birthdate|nickname'
             WHERE profile_id=%d",
            $this->testProfileId
        ));
        $outsider = $this->addOutsiderOnTestProfile();
        unset($_SESSION['userproperties']['userrole']['superadmin']);
        $_SESSION['userproperties']['userrole']['teamadmin'] = [300 => 1];
        try {
            // The input drops the stored birthdate publicity flag and asks for a new one on 'nickname'.
            SetPlayerProfile(300, $this->testPlayerId, $this->sharedProfileInput('nickname'));
            $stored = PlayerProfile($this->testProfileId);
            // Private fields are untouched.
            $this->assertSame('pekka@probe.example', $stored['email']);
            $this->assertSame('stored info', $stored['info']);
            $this->assertSame('NAT-OLD', $stored['national_id']);
            $this->assertStringStartsWith('1990-01-15', (string) $stored['birthdate']);
            // Birthdate publicity is kept from storage; the rest comes from the input.
            $this->assertSame('nickname|birthdate', $stored['public']);
            // Public fields still update.
            $this->assertSame('Pete', $stored['nickname']);

            // The input may not switch birthdate publicity on either.
            DBQuery(sprintf("UPDATE uo_player_profile SET public='' WHERE profile_id=%d", $this->testProfileId));
            SetPlayerProfile(300, $this->testPlayerId, $this->sharedProfileInput('birthdate|nickname'));
            $this->assertSame('nickname', PlayerProfile($this->testProfileId)['public']);
        } finally {
            DBQuery(sprintf("DELETE FROM uo_player WHERE player_id=%d", $outsider));
        }
    }

    public function testSetPlayerProfileWritesPrivateFieldsWhenProfileIsNotShared(): void
    {
        unset($_SESSION['userproperties']['userrole']['superadmin']);
        $_SESSION['userproperties']['userrole']['teamadmin'] = [300 => 1];
        SetPlayerProfile(300, $this->testPlayerId, $this->sharedProfileInput('birthdate'));
        $stored = PlayerProfile($this->testProfileId);
        $this->assertSame('attacker@evil.example', $stored['email']);
        $this->assertSame('overwritten info', $stored['info']);
        $this->assertSame('NAT-NEW', $stored['national_id']);
        $this->assertStringStartsWith('2001-02-03', (string) $stored['birthdate']);
        $this->assertSame('birthdate', $stored['public']);
    }

    public function testSetPlayerProfileWritesPrivateFieldsOfSharedProfileForSeasonAdmin(): void
    {
        $outsider = $this->addOutsiderOnTestProfile();
        unset($_SESSION['userproperties']['userrole']['superadmin']);
        $_SESSION['userproperties']['userrole']['seasonadmin'] = ['HRN2026' => 1];
        try {
            SetPlayerProfile(300, $this->testPlayerId, $this->sharedProfileInput('birthdate'));
            $stored = PlayerProfile($this->testProfileId);
            $this->assertSame('attacker@evil.example', $stored['email']);
            $this->assertStringStartsWith('2001-02-03', (string) $stored['birthdate']);
        } finally {
            DBQuery(sprintf("DELETE FROM uo_player WHERE player_id=%d", $outsider));
        }
    }

    // --- UpdatePlayerProfile ---

    public function testUpdatePlayerProfileUpdatesNamesAndNumber(): void
    {
        UpdatePlayerProfile($this->testProfileId, 'NewFirst', 'NewLast', 99);
        $profile = PlayerProfile($this->testProfileId);
        $this->assertSame('NewFirst', $profile['firstname']);
        $this->assertSame('NewLast', $profile['lastname']);
        $this->assertSame('99', (string) $profile['num']);
    }

    // --- AddPlayerProfileUrl + RemovePlayerProfileUrl ---

    public function testAddPlayerProfileUrlInsertsUrlRow(): void
    {
        $before = (int) DBQueryToValue(sprintf(
            "SELECT COUNT(*) FROM uo_urls WHERE owner='player' AND owner_id=%d", $this->testProfileId
        ));
        AddPlayerProfileUrl($this->testPlayerId, 'website', 'https://example.com', 'My Site');
        $after = (int) DBQueryToValue(sprintf(
            "SELECT COUNT(*) FROM uo_urls WHERE owner='player' AND owner_id=%d", $this->testProfileId
        ));
        $this->assertSame($before + 1, $after);
    }

    public function testRemovePlayerProfileUrlDeletesUrlRow(): void
    {
        AddPlayerProfileUrl($this->testPlayerId, 'website', 'https://example.com', 'My Site');
        $urlId = (int) DBQueryToValue(sprintf(
            "SELECT url_id FROM uo_urls WHERE owner='player' AND owner_id=%d LIMIT 1", $this->testProfileId
        ));
        RemovePlayerProfileUrl($this->testPlayerId, $urlId);
        $count = (int) DBQueryToValue(sprintf(
            "SELECT COUNT(*) FROM uo_urls WHERE url_id=%d", $urlId
        ));
        $this->assertSame(0, $count);
    }

    // --- SetPlayerProfileImage ---

    public function testSetPlayerProfileImageSetsImageFilenameInProfile(): void
    {
        SetPlayerProfileImage($this->testPlayerId, 'testimage.jpg');
        $profile = PlayerProfile($this->testProfileId);
        $this->assertSame('testimage.jpg', $profile['profile_image']);
    }

    // --- RemovePlayerProfileImage ---

    public function testRemovePlayerProfileImageIsNoOpWhenNoImageSet(): void
    {
        // testProfile has no profile_image → function returns without touching files.
        RemovePlayerProfileImage($this->testPlayerId);
        $profile = PlayerProfile($this->testProfileId);
        $this->assertNull($profile['profile_image']);
    }

    public function testRemovePlayerProfileImageClearsImageAndUpdatesDb(): void
    {
        SetPlayerProfileImage($this->testPlayerId, 'remove_me.jpg');
        RemovePlayerProfileImage($this->testPlayerId);
        $profile = PlayerProfile($this->testProfileId);
        $this->assertNull($profile['profile_image']);
    }

    // --- FindExistingPlayerProfileId (additional branches) ---

    public function testFindExistingPlayerProfileIdMatchesByEmailNameAndBirthdate(): void
    {
        // Covers the emailNameBirthdateCondition path (email+name+birthdate together).
        $result = FindExistingPlayerProfileId([
            'firstname'  => 'Pekka',
            'lastname'   => 'Probe',
            'email'      => 'pekka@probe.example',
            'birthdate'  => '1990-01-15',
        ]);
        $this->assertSame($this->testProfileId, $result);
    }

    public function testFindExistingPlayerProfileIdReturnsZeroForNameBirthdateNoMatch(): void
    {
        // Covers the final return 0 when name+birthdate present but no matching profile.
        $result = FindExistingPlayerProfileId([
            'firstname' => 'Nobody',
            'lastname'  => 'Nowhere',
            'birthdate' => '1900-01-01',
        ]);
        $this->assertSame(0, $result);
    }

    // --- PlayerNumber (else branch) ---

    public function testPlayerNumberReturnsNegativeOneForPlayerWithNullNum(): void
    {
        // A player with num=NULL and no uo_played row triggers the else { return -1 } branch.
        DBQuery("INSERT INTO uo_player (firstname, lastname, team, num, accredited, profile_id)
                 VALUES ('TmpNull', 'Player', 300, NULL, 1, NULL)");
        $tmpId = (int) DBQueryToValue("SELECT LAST_INSERT_ID()");
        try {
            $this->assertSame(-1, PlayerNumber($tmpId, 700));
        } finally {
            DBQuery(sprintf("DELETE FROM uo_player WHERE player_id=%d", $tmpId));
        }
    }

    // --- SetPlayerProfile (new-profile INSERT path) ---

    public function testSetPlayerProfileCreatesNewProfileForPlayerWithoutOne(): void
    {
        $profile = [
            'accreditation_id' => '',
            'firstname'        => 'BrandNew',
            'lastname'         => 'Player',
            'num'              => '',
            'email'            => 'brandnew@player.example',
            'nickname'         => '',
            'gender'           => '',
            'info'             => '',
            'national_id'      => '',
            'birthdate'        => '1995-06-15',
            'birthplace'       => '',
            'nationality'      => '',
            'throwing_hand'    => '',
            'height'           => '',
            'weight'           => '',
            'position'         => '',
            'story'            => '',
            'achievements'     => '',
            'public'           => '1',
        ];
        SetPlayerProfile(300, $this->testPlayerId2, $profile);
        $updated = PlayerInfo($this->testPlayerId2);
        $this->assertGreaterThan(0, (int) $updated['profile_id']);
    }

    // --- CreatePlayerProfile ---

    public function testCreatePlayerProfileCreatesNewProfileForPlayerWithoutOne(): void
    {
        CreatePlayerProfile($this->testPlayerId2);
        $updated = PlayerInfo($this->testPlayerId2);
        $this->assertGreaterThan(0, (int) $updated['profile_id']);
    }

    // --- PlayersToCsv ---

    public function testPlayersToCsvReturnsStringWithFixtureSeasonData(): void
    {
        // Includes the 4 fixture players plus the 2 disposable players setUp() inserts every
        // test (Pekka Probe num=7, BrandNew Player num=5), ordered by team name then lastname.
        // Blade is the only "1" in the Callahans column (fixture goal 3), so this pins the
        // column to the per-player count rather than to a table of zeroes.
        $csv = PlayersToCsv('HRN2026', ',');
        $this->assertSame(
            '"FirstName","LastName","Jersey","TeamName","TeamAbbreviation","Club","Division","Country","Games","Assists","Goals","Callahans","Total"' . "\n" .
            '"Ari","Ace","8","Helsinki Heat","HEAT",,"Open","Finland","1","1","1","0","2"' . "\n" .
            '"Bea","Blade","12","Helsinki Heat","HEAT",,"Open","Finland","1","1","1","1","2"' . "\n" .
            '"BrandNew","Player","5","Helsinki Heat","HEAT",,"Open","Finland",,"0","0","0","0"' . "\n" .
            '"Pekka","Probe","7","Helsinki Heat","HEAT",,"Open","Finland",,"0","0","0","0"' . "\n" .
            '"Nia","North","14","Tampere Tempest","TEMP",,"Open","Finland","1","1","1","0","2"' . "\n" .
            '"Timo","Twist","7","Tampere Tempest","TEMP",,"Open","Finland","1","1","1","0","2"' . "\n",
            $csv,
        );
    }

    // --- UploadPlayerImage ---

    public function testUploadPlayerImageRejectsOversizeFile(): void
    {
        $_FILES['picture'] = ['name' => 'big.jpg', 'type' => 'image/jpeg', 'tmp_name' => '/tmp/big', 'error' => 0, 'size' => 6 * 1024 * 1024];
        try {
            $result = UploadPlayerImage(800);
            $this->assertStringContainsString('too large', strtolower(strip_tags($result)));
        } finally {
            unset($_FILES['picture']);
        }
    }

    public function testUploadPlayerImageRejectsNonImageType(): void
    {
        $_FILES['picture'] = ['name' => 'x.txt', 'type' => 'text/plain', 'tmp_name' => '/tmp/x', 'error' => 0, 'size' => 100];
        try {
            $result = UploadPlayerImage(800);
            $this->assertStringContainsString('not supported', strtolower(strip_tags($result)));
        } finally {
            unset($_FILES['picture']);
        }
    }

    // --- PlayerLatestId (season filter) ---

    public function testPlayerLatestIdLimitsLookupToTheGivenSeason(): void
    {
        $this->assertSame($this->testPlayerId, (int) PlayerLatestId($this->testProfileId, 'HRN2026'));
        // Contrast: the profile has no player in another event.
        $this->assertNull(PlayerLatestId($this->testProfileId, 'NO-SUCH-SEASON'));
    }

    // --- FindExistingPlayerProfileId (conflicting matches) ---

    public function testFindExistingPlayerProfileIdRefusesWhenAccreditationAndEmailNameMatchDifferentProfiles(): void
    {
        DBQuery("INSERT INTO uo_player_profile (firstname, lastname, email) VALUES ('Quentin', 'Quirk', 'quentin@quirk.example')");
        $otherProfileId = (int) DBQueryToValue("SELECT LAST_INSERT_ID()");
        try {
            $this->assertSame(
                $this->testProfileId,
                FindExistingPlayerProfileId(['accreditation_id' => 'TEST-ACCRID-999']),
                'precondition: the accreditation id alone resolves to the first profile'
            );
            $this->assertSame(
                $otherProfileId,
                FindExistingPlayerProfileId([
                    'firstname' => 'Quentin',
                    'lastname'  => 'Quirk',
                    'email'     => 'quentin@quirk.example',
                ]),
                'precondition: email and name alone resolve to the second profile'
            );

            $this->assertSame(0, FindExistingPlayerProfileId([
                'accreditation_id' => 'TEST-ACCRID-999',
                'firstname'        => 'Quentin',
                'lastname'         => 'Quirk',
                'email'            => 'quentin@quirk.example',
            ]));
        } finally {
            DBQuery(sprintf("DELETE FROM uo_player_profile WHERE profile_id=%d", $otherProfileId));
        }
    }

    // --- CreatePlayerProfile / SetPlayerProfile reuse an existing profile ---

    public function testCreatePlayerProfileLinksExistingProfileMatchingAccreditationId(): void
    {
        DBQuery(sprintf(
            "UPDATE uo_player SET accreditation_id='TEST-ACCRID-999' WHERE player_id=%d",
            $this->testPlayerId2
        ));
        $profilesBefore = (int) DBQueryToValue("SELECT COUNT(*) FROM uo_player_profile");

        CreatePlayerProfile($this->testPlayerId2);

        $this->assertEquals($this->testProfileId, PlayerInfo($this->testPlayerId2)['profile_id']);
        $this->assertEquals($profilesBefore, DBQueryToValue("SELECT COUNT(*) FROM uo_player_profile"));
    }

    public function testSetPlayerProfileLinksExistingProfileMatchingAccreditationId(): void
    {
        $profile = [
            'accreditation_id' => 'TEST-ACCRID-999',
            'firstname'        => 'Pekka',
            'lastname'         => 'Probe',
            'num'              => '7',
            'email'            => 'pekka@probe.example',
            'nickname'         => '',
            'gender'           => '',
            'info'             => '',
            'national_id'      => '',
            'birthdate'        => '1990-01-15',
            'birthplace'       => '',
            'nationality'      => '',
            'throwing_hand'    => '',
            'height'           => '',
            'weight'           => '',
            'position'         => '',
            'story'            => '',
            'achievements'     => '',
            'public'           => '1',
        ];
        $profilesBefore = (int) DBQueryToValue("SELECT COUNT(*) FROM uo_player_profile");

        SetPlayerProfile(300, $this->testPlayerId2, $profile);

        $this->assertEquals($this->testProfileId, PlayerInfo($this->testPlayerId2)['profile_id']);
        $this->assertEquals($profilesBefore, DBQueryToValue("SELECT COUNT(*) FROM uo_player_profile"));
    }

    // --- SeasonPlayerInfos / SeasonPlayerTeamPlayedGames ---

    public function testSeasonPlayerInfosKeysEveryPlayerOfTheSeasonByPlayerId(): void
    {
        $infos = SeasonPlayerInfos('HRN2026');

        $this->assertArrayHasKey(800, $infos);
        $this->assertSame('Ari Ace', $infos[800]['name']);
        $this->assertSame('Helsinki Heat', $infos[800]['teamname']);
        $this->assertEquals(8, $infos[800]['num']);
        $this->assertNull($infos[800]['email'], 'player 800 has no profile row');
        $this->assertSame('Tampere Tempest', $infos[802]['teamname']);
        // The disposable player is linked to a profile, so the profile columns come through.
        $this->assertSame('pekka@probe.example', $infos[$this->testPlayerId]['email']);
        // Contrast: nothing comes back for an unknown event.
        $this->assertSame([], SeasonPlayerInfos('NO-SUCH-SEASON'));
    }

    public function testSeasonPlayerTeamPlayedGamesCountsPlayedGamesPerPlayer(): void
    {
        $games = SeasonPlayerTeamPlayedGames('HRN2026');

        foreach ([800, 801, 802, 803] as $playerId) {
            $this->assertSame(1, $games[$playerId], "player $playerId played game 700 for their own team");
        }
        $this->assertArrayNotHasKey($this->testPlayerId, $games, 'a player without played games is absent');
        $this->assertSame([], SeasonPlayerTeamPlayedGames('NO-SUCH-SEASON'));
    }
}
