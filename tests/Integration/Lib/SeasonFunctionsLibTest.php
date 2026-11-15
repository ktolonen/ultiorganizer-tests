<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use UltiorganizerHarness\Support\LegacyApp;

final class SeasonFunctionsLibTest extends TestCase
{
    protected function setUp(): void
    {
        LegacyApp::resetRequestState();
        LegacyApp::loadLibFileUsingProfile('season.functions.php', 'database_only');
        ClearSeasonRuntimeCache();
        $_SESSION['userproperties']['locale'] = 'en_GB.utf8';
    }

    protected function tearDown(): void
    {
        ClearSeasonRuntimeCache();
        LegacyApp::closeDatabaseConnection();
    }

    // --- SeasonSeries / SeasonPools (existing) ---

    public function testSeasonSeriesAndPoolsReadBaselineFixture(): void
    {
        $series = SeasonSeries('HRN2026', true);
        $pools = SeasonPools('HRN2026', true, true);

        $this->assertCount(1, $series);
        $this->assertSame('Open', $series[0]['name']);
        $this->assertCount(1, $pools);
        $this->assertSame('Pool A', $pools[0]['poolname']);
    }

    public function testSeasonSeriesAllIncludesFixtureSeries(): void
    {
        $all = SeasonSeries('HRN2026', false);
        $this->assertNotEmpty($all);
    }

    public function testSeasonPoolsWithoutFilters(): void
    {
        // No visible/valid filter → still just the fixture's one pool.
        $pools = SeasonPools('HRN2026', false, false);
        $this->assertCount(1, $pools);
        $this->assertSame('Pool A', $pools[0]['poolname']);
    }

    // --- SeasonTypes ---

    public function testSeasonTypesReturnsNonEmptyList(): void
    {
        $types = SeasonTypes();
        $this->assertIsArray($types);
        $this->assertNotEmpty($types);
        $this->assertContains('outdoor', $types);
    }

    // --- ClearSeasonRuntimeCache ---

    public function testClearSeasonRuntimeCacheClearsWithoutError(): void
    {
        SeasonInfo('HRN2026');
        ClearSeasonRuntimeCache();
        $this->assertSame('Harness Invitational 2026', SeasonInfo('HRN2026')['name']);
    }

    // --- CurrentSeason / CurrentSeasons ---

    public function testCurrentSeasonReturnsValueOrNull(): void
    {
        $result = CurrentSeason();
        $this->assertTrue($result === null || is_string($result));
    }

    public function testCurrentSeasonsReturnsArray(): void
    {
        // Fixture has exactly one iscurrent=1 season.
        $seasons = CurrentSeasons();
        $this->assertCount(1, $seasons);
        $this->assertSame('HRN2026', $seasons[0]['season_id']);
    }

    public function testCurrentSeasonNameReturnsString(): void
    {
        $this->assertSame('Harness Invitational 2026', CurrentSeasonName());
    }

    // --- SeasonName / Seasontype ---

    public function testSeasonNameReturnsFixtureSeasonName(): void
    {
        $name = SeasonName('HRN2026');
        $this->assertIsString($name);
        $this->assertNotEmpty($name);
    }

    public function testSeasontypeReturnsFixtureType(): void
    {
        // uo_season.type (event type: outdoor/indoor/...), distinct from uo_series.type
        // (division type: open/womens/...), which the fixture sets to 'outdoor'.
        $this->assertSame('outdoor', Seasontype('HRN2026'));
    }

    // --- SeasonInfo ---

    public function testSeasonInfoReturnsFixtureData(): void
    {
        $info = SeasonInfo('HRN2026');
        $this->assertIsArray($info);
        $this->assertSame('HRN2026', $info['season_id']);
    }

    public function testSeasonInfoReturnsFalseForMissingId(): void
    {
        $this->assertFalse((bool) SeasonInfo('NOSUCHSEASON9999'));
    }

    // --- IsSeasonPublicExternal / RequireSeasonPublicExternal / SeasonHomeTeamMode ---

    public function testIsSeasonPublicExternalReturnsBool(): void
    {
        // Fixture sets both public_event=1 and api_public=1 for HRN2026.
        $this->assertTrue(IsSeasonPublicExternal('HRN2026'));
    }

    public function testIsSeasonPublicExternalReturnsFalseForEmptyId(): void
    {
        $this->assertFalse(IsSeasonPublicExternal(''));
        $this->assertFalse(IsSeasonPublicExternal(null));
    }

    public function testIsSeasonPublicEventReturnsFalseForEmptyId(): void
    {
        $this->assertFalse(IsSeasonPublicEvent(''));
        $this->assertFalse(IsSeasonPublicEvent(null));
    }

    public function testSeasonHomeTeamModeReturnsInt(): void
    {
        // uo_season.hometeammode defaults to 0; the fixture never sets it.
        $this->assertSame(0, SeasonHomeTeamMode('HRN2026'));
    }

    // --- isEventReadonly / IsSeasonInMaintenance / CanBypassEventMaintenance ---

    public function testIsEventReadonlyReturnsFalseForFixtureSeason(): void
    {
        $this->assertFalse(isEventReadonly('HRN2026'));
    }

    public function testIsSeasonInMaintenanceReturnsBool(): void
    {
        // uo_season.maintenance_mode defaults to 0; the fixture never sets it.
        $this->assertFalse(IsSeasonInMaintenance('HRN2026'));
    }

    public function testIsSeasonInMaintenanceReturnsFalseForEmptyId(): void
    {
        $this->assertFalse(IsSeasonInMaintenance(''));
    }

    public function testSeasonHomeTeamModeReturnsZeroForUnknownId(): void
    {
        $this->assertSame(0, SeasonHomeTeamMode('NOSEASONXYZ9999'));
    }

    public function testCanBypassEventMaintenanceReturnsBool(): void
    {
        // setUp() only loads season.functions.php ('database_only'), so isSuperAdmin/
        // isSeasonAdmin (defined in user.functions.php) aren't even loaded → both
        // function_exists checks fail → false, regardless of session state.
        $this->assertFalse(CanBypassEventMaintenance('HRN2026'));
    }

    // --- MaintenanceSeasonFromView ---

    public function testMaintenanceSeasonFromViewReturnsEmptyForUnknownView(): void
    {
        // Returns "" (empty string) when no GET params and view not in currentSeasonViews
        $this->assertSame('', MaintenanceSeasonFromView('nonexistent_view_xyz'));
    }

    public function testMaintenanceSeasonFromViewWithSeasonGetParam(): void
    {
        $_GET['season'] = 'HRN2026';
        $result = MaintenanceSeasonFromView('pools');
        $this->assertTrue($result === null || is_string($result));
    }

    public function testMaintenanceSeasonFromViewWithPoolGetParam(): void
    {
        $_GET['pool'] = '200';
        $result = MaintenanceSeasonFromView('poolstatus');
        $this->assertTrue($result === null || is_string($result));
    }

    // --- MaintenanceSeasonFromTeam ---

    public function testMaintenanceSeasonFromTeamReturnsEmptyOrNullForMissingTeam(): void
    {
        $result = MaintenanceSeasonFromTeam(99999);
        $this->assertTrue($result === null || $result === '');
    }

    public function testMaintenanceSeasonFromTeamReturnsEmptyForZeroId(): void
    {
        // empty(0) === true → early return "" path.
        $this->assertSame('', MaintenanceSeasonFromTeam(0));
    }

    public function testMaintenanceSeasonFromTeamReturnsSeasonForFixtureTeam(): void
    {
        $result = MaintenanceSeasonFromTeam(300);
        $this->assertSame('HRN2026', $result);
    }

    // --- SeasonExists / SeasonNameExists ---

    public function testSeasonExistsReturnsTrueForFixtureSeason(): void
    {
        $this->assertTrue(SeasonExists('HRN2026'));
    }

    public function testSeasonExistsReturnsFalseForMissingSeason(): void
    {
        $this->assertFalse(SeasonExists('NOSUCHSEASON9999'));
    }

    public function testSeasonNameExistsReturnsTrueForFixtureName(): void
    {
        $name = DBQueryToValue("SELECT name FROM uo_season WHERE season_id='HRN2026'");
        $this->assertTrue(SeasonNameExists((string) $name));
    }

    public function testSeasonNameExistsReturnsFalseForMissingName(): void
    {
        $this->assertFalse(SeasonNameExists('No Such Season Name XYZXYZ9999'));
    }

    // --- Seasons / PublicExternalSeasons / SeasonsAllInfo / SeasonsByType / EnrollSeasons ---

    public function testSeasonsWithNoFilterReturnsResult(): void
    {
        $result = DBFetchAllAssoc(Seasons());
        $this->assertIsArray($result);
        $this->assertNotEmpty($result);
    }

    public function testSeasonsWithFilterReturnsResult(): void
    {
        $result = DBFetchAllAssoc(Seasons(['season.season_id' => 'HRN2026']));
        $this->assertCount(1, $result);
    }

    public function testPublicExternalSeasonsReturnsArray(): void
    {
        // Fixture's only season has public_event=1 and api_public=1.
        $result = PublicExternalSeasons();
        $this->assertCount(1, $result);
        $this->assertSame('HRN2026', $result[0]['season_id']);
    }

    public function testSeasonsAllInfoReturnsArray(): void
    {
        // Fixture has exactly 1 season.
        $this->assertCount(1, SeasonsAllInfo());
    }

    public function testSeasonsByTypeReturnsArray(): void
    {
        // uo_season.type is 'outdoor' in the fixture, not 'open' (that's the series
        // type); 'open' matches no season.
        $this->assertSame([], SeasonsByType('open'));
        $this->assertCount(1, SeasonsByType('outdoor'));
    }

    public function testEnrollSeasonsReturnsArray(): void
    {
        // Fixture's season has enrollopen=0.
        $this->assertSame([], EnrollSeasons());
    }

    // --- SeasonAllPlayers / SeasonMissingPlayerProfilesCount ---

    public function testSeasonAllPlayersReturnsArray(): void
    {
        // Fixture has 4 players across the season's 2 teams.
        $this->assertCount(4, SeasonAllPlayers('HRN2026'));
    }

    public function testSeasonReservationsAndMissingProfilesReadFixtureState(): void
    {
        $reservations = SeasonReservations('HRN2026');
        $this->assertCount(2, $reservations);
        $this->assertSame('Harness Field Complex', $reservations[0]['name']);
        $this->assertSame(4, (int) SeasonMissingPlayerProfilesCount('HRN2026'));
    }

    // --- SeasonTeams ---

    public function testSeasonTeamsReturnsFixtureTeams(): void
    {
        $teams = SeasonTeams('HRN2026');
        $this->assertIsArray($teams);
        $this->assertCount(2, $teams);
    }

    public function testSeasonTeamsIncludingInvalidReturnsAll(): void
    {
        // Fixture has exactly 2 teams in this season.
        $this->assertCount(2, SeasonTeams('HRN2026', false));
    }

    // --- SeasonReservationgroups / SeasonReservationLocations ---

    public function testSeasonReservationgroupsReturnsArray(): void
    {
        // Both fixture reservations (500, 501) share one reservationgroup.
        $result = SeasonReservationgroups('HRN2026');
        $this->assertCount(1, $result);
        $this->assertSame('Harness Invitational 2026', $result[0]['reservationgroup']);
    }

    public function testSeasonReservationgroupsOrdersByEarliestStarttimeNotName(): void
    {
        // 'Zulu Group' starts before the fixture group (10:00) and 'Alpha Group'
        // starts after it, so alphabetical order (Alpha, Harness, Zulu) and
        // chronological order (Zulu, Harness, Alpha) disagree. This pins the
        // `ORDER BY MIN(pr.starttime), pr.reservationgroup` behavior added in #82.
        try {
            DBQuery("INSERT INTO uo_reservation (location, fieldname, reservationgroup, starttime, endtime, season, date)
                VALUES (400, '1', 'Zulu Group', '2026-06-01 08:00:00', '2026-06-01 09:00:00', 'HRN2026', '2026-06-01 00:00:00')");
            DBQuery("INSERT INTO uo_reservation (location, fieldname, reservationgroup, starttime, endtime, season, date)
                VALUES (400, '1', 'Alpha Group', '2026-06-01 20:00:00', '2026-06-01 21:00:00', 'HRN2026', '2026-06-01 00:00:00')");

            $groups = array_column(SeasonReservationgroups('HRN2026'), 'reservationgroup');

            $this->assertSame(['Zulu Group', 'Harness Invitational 2026', 'Alpha Group'], $groups);
        } finally {
            DBQuery("DELETE FROM uo_reservation WHERE reservationgroup IN ('Zulu Group', 'Alpha Group')");
        }
    }

    public function testSeasonReservationLocationsReturnsArray(): void
    {
        // DISTINCT is over (location, name, fieldname); the two fixture reservations
        // share a location but have different fieldnames ('1' and '2') → 2 rows.
        $result = SeasonReservationLocations('HRN2026');
        $this->assertCount(2, $result);
        $this->assertSame('1', $result[0]['fieldname']);
        $this->assertSame('2', $result[1]['fieldname']);
    }

    public function testSeasonReservationLocationsWithGroupReturnsArray(): void
    {
        // 'field' matches no fixture reservationgroup (which is
        // 'Harness Invitational 2026') → only exercises the group-filter branch.
        $this->assertSame([], SeasonReservationLocations('HRN2026', 'field'));
    }

    // --- SeasonGamesNotScheduled / SeasonAllGames ---

    public function testSeasonGamesNotScheduledReturnsArray(): void
    {
        // Both fixture games have a time and a reservation, so neither is "unscheduled".
        $this->assertSame([], SeasonGamesNotScheduled('HRN2026'));
    }

    public function testSeasonAllGamesReturnsArray(): void
    {
        // Fixture has exactly 2 games (700, 701) in this season.
        $this->assertCount(2, SeasonAllGames('HRN2026'));
    }

    // --- SeasonTeamAdmins / SeasonAccreditationAdmins / SeasonGameAdmins / SeasonSpiritAdmins / SeasonAdmins
    //     These die() without isSuperAdmin or editseason right — require loginAsAdmin ---

    public function testSeasonAdminListingFunctionsAsSuperAdmin(): void
    {
        // Fixture's only uo_userproperties row is ('admin','userrole','superadmin') —
        // no 'teamadmin:'/'accradmin:'/'gameadmin:'/'spiritadmin:'/'seasonadmin:'
        // entries — so every one of these role-listing queries is empty.
        LegacyApp::loadUserFunctions();
        LegacyApp::loginAsAdmin();
        try {
            $this->assertSame([], SeasonTeamAdmins('HRN2026'));
            $this->assertSame([], SeasonTeamAdmins('HRN2026', true));
            $this->assertSame([], SeasonAccreditationAdmins('HRN2026'));
            $this->assertSame([], SeasonAccreditationAdmins('HRN2026', true));
            $this->assertSame([], SeasonGameAdmins('HRN2026'));
            $this->assertSame([], SeasonSpiritAdmins('HRN2026'));
            $this->assertSame([], SeasonAdmins('HRN2026'));
        } finally {
            $_SESSION = [];
        }
    }

    // --- CanDeleteSeason ---

    public function testCanDeleteSeasonReturnsFalseWhenSeriesExist(): void
    {
        $this->assertFalse(CanDeleteSeason('HRN2026'));
    }

    // --- Admin: SetEventReadonly, AddSeason, SetSeason, SetSeasonSpiritSettings, DeleteSeason ---

    public function testSetEventReadonlyTogglesFlag(): void
    {
        LegacyApp::loadUserFunctions();
        LegacyApp::loginAsAdmin();
        try {
            SetEventReadonly('HRN2026');
            ClearSeasonRuntimeCache();
            $this->assertTrue(isEventReadonly('HRN2026'));
        } finally {
            DBQuery("UPDATE uo_season SET event_readonly=0 WHERE season_id='HRN2026'");
            ClearSeasonRuntimeCache();
            $_SESSION = [];
        }
    }

    private static function minimalSeasonParams(string $name): array
    {
        return [
            'name' => $name,
            'type' => 'outdoor',
            'istournament' => 0,
            'isinternational' => 0,
            'organizer' => '',
            'category' => '',
            'isnationalteams' => 0,
            'starttime' => '2030-01-01',
            'endtime' => '2030-12-31',
            'iscurrent' => 0,
            'enrollopen' => 0,
            'enroll_deadline' => '2030-01-01 00:00:00',
            'spiritmode' => 0,
            'showspiritpoints' => 0,
            'showspiritcomments' => 0,
            'showspiritpointsonlyoncomplete' => 0,
            'lockteamspiritonsubmit' => 0,
            'use_season_points' => 0,
            'hide_time_on_scoresheet' => 0,
            'hometeammode' => 0,
            'event_readonly' => 0,
            'maintenance_mode' => 0,
            'api_public' => 0,
            'showgamecomments' => 0,
            'anonymous_scorekeeping' => 0,
            'scorekeeping_app' => 0,
            'require_accreditation' => 0,
            'timezone' => 'Europe/Helsinki',
        ];
    }

    // --- ScorekeepingAppAllowed / CanSetUpScorekeepingApp ---

    private const APP_USER = 'skapp-user';

    public function testScorekeepingAppAllowedFollowsTheEventSetting(): void
    {
        if (!function_exists('ScorekeepingAppAllowed')) {
            $this->markTestSkipped('The SUT has no scorekeeping_app event setting.');
        }
        try {
            // The fixture leaves the setting at its default, off.
            $this->assertFalse(ScorekeepingAppAllowed('HRN2026', null));
            $this->assertFalse(ScorekeepingAppAllowed('HRN2026', 'admin'));

            DBQuery("UPDATE uo_season SET scorekeeping_app=1 WHERE season_id='HRN2026'");
            $this->assertTrue(ScorekeepingAppAllowed('HRN2026', null), 'admin-issued token');
            $this->assertTrue(ScorekeepingAppAllowed('HRN2026', 'admin'), 'superadmin');
            $this->assertFalse(ScorekeepingAppAllowed('HRN2026', self::APP_USER));
            DBQuery("INSERT INTO uo_userproperties (userid, name, value) VALUES ('" . self::APP_USER . "', 'userrole', 'seasonadmin:OTHER2026')");
            $this->assertFalse(ScorekeepingAppAllowed('HRN2026', self::APP_USER), 'admin of another event');
            DBQuery("INSERT INTO uo_userproperties (userid, name, value) VALUES ('" . self::APP_USER . "', 'userrole', 'seasonadmin:HRN2026')");
            $this->assertTrue(ScorekeepingAppAllowed('HRN2026', self::APP_USER));

            DBQuery("UPDATE uo_season SET scorekeeping_app=2 WHERE season_id='HRN2026'");
            $this->assertTrue(ScorekeepingAppAllowed('HRN2026', 'nobody'));
            $this->assertFalse(ScorekeepingAppAllowed('NOSEASONXYZ9999', null));
        } finally {
            DBQuery("DELETE FROM uo_userproperties WHERE userid='" . self::APP_USER . "'");
            DBQuery("UPDATE uo_season SET scorekeeping_app=0 WHERE season_id='HRN2026'");
        }
    }

    public function testCanSetUpScorekeepingAppNeedsACurrentEventThatAdmitsTheUser(): void
    {
        if (!function_exists('CanSetUpScorekeepingApp')) {
            $this->markTestSkipped('The SUT has no scorekeeping_app event setting.');
        }
        LegacyApp::loadUserFunctions();
        DBQuery("INSERT INTO uo_users (userid, name) VALUES ('" . self::APP_USER . "', 'App User')");
        try {
            $this->assertFalse(CanSetUpScorekeepingApp(), 'anonymous');

            SetUserSessionData(self::APP_USER);
            $this->assertFalse(CanSetUpScorekeepingApp(), 'off');

            DBQuery("UPDATE uo_season SET scorekeeping_app=1 WHERE season_id='HRN2026'");
            ClearSeasonRuntimeCache();
            $this->assertFalse(CanSetUpScorekeepingApp(), 'event admins, not one');
            DBQuery("INSERT INTO uo_userproperties (userid, name, value) VALUES ('" . self::APP_USER . "', 'userrole', 'seasonadmin:HRN2026')");
            SetUserSessionData(self::APP_USER);
            $this->assertTrue(CanSetUpScorekeepingApp(), 'event admins, is one');

            DBQuery("DELETE FROM uo_userproperties WHERE userid='" . self::APP_USER . "'");
            SetUserSessionData(self::APP_USER);
            DBQuery("UPDATE uo_season SET scorekeeping_app=2 WHERE season_id='HRN2026'");
            ClearSeasonRuntimeCache();
            $this->assertTrue(CanSetUpScorekeepingApp(), 'all logged-in users');

            DBQuery("UPDATE uo_season SET iscurrent=0 WHERE season_id='HRN2026'");
            ClearSeasonRuntimeCache();
            $this->assertFalse(CanSetUpScorekeepingApp(), 'not a current event');
        } finally {
            DBQuery("UPDATE uo_season SET iscurrent=1, scorekeeping_app=0 WHERE season_id='HRN2026'");
            DBQuery("DELETE FROM uo_userproperties WHERE userid='" . self::APP_USER . "'");
            DBQuery("DELETE FROM uo_users WHERE userid='" . self::APP_USER . "'");
        }
    }

    public function testAddSetDeleteSeasonRoundTrip(): void
    {
        LegacyApp::loadUserFunctions();
        LegacyApp::loginAsAdmin();
        $newId = 'TST' . substr(uniqid(), -7); // max 10 chars
        try {
            $params = self::minimalSeasonParams('Test Harness Season');
            AddSeason($newId, $params);
            $this->assertTrue(SeasonExists($newId));

            $params['name'] = 'Updated Harness Season';
            SetSeason($newId, $params);
            ClearSeasonRuntimeCache();
            $this->assertSame('Updated Harness Season', SeasonInfo($newId)['name']);

            $this->assertTrue(CanDeleteSeason($newId));
            DeleteSeason($newId);
            $this->assertFalse(SeasonExists($newId));
            $newId = null;
        } finally {
            if ($newId !== null) {
                DBQuery("DELETE FROM uo_season WHERE season_id='" . DBEscapeString($newId) . "'");
            }
            ClearSeasonRuntimeCache();
            $_SESSION = [];
        }
    }

    public function testAddSeasonPersistsShowgamecommentsFlag(): void
    {
        LegacyApp::loadUserFunctions();
        LegacyApp::loginAsAdmin();
        $newId = 'TST' . substr(uniqid(), -7);
        try {
            $params = self::minimalSeasonParams('Game Comments Season');
            $params['showgamecomments'] = 1;
            AddSeason($newId, $params);
            ClearSeasonRuntimeCache();
            $this->assertEquals(1, SeasonInfo($newId)['showgamecomments']);

            $params['showgamecomments'] = 0;
            SetSeason($newId, $params);
            ClearSeasonRuntimeCache();
            $this->assertEquals(0, SeasonInfo($newId)['showgamecomments']);
        } finally {
            if (SeasonExists($newId)) {
                DeleteSeason($newId);
            }
            ClearSeasonRuntimeCache();
            $_SESSION = [];
        }
    }

    public function testAddSeasonRefusesDuplicateSeasonIdAndKeepsTheExistingEvent(): void
    {
        LegacyApp::loadUserFunctions();
        LegacyApp::loginAsAdmin();
        try {
            $this->assertFalse(AddSeason('HRN2026', self::minimalSeasonParams('Imposter')));

            ClearSeasonRuntimeCache();
            $this->assertSame('Harness Invitational 2026', SeasonInfo('HRN2026')['name']);
            // Contrast: a fresh id is accepted by the same call.
            $newId = 'TST' . substr(uniqid(), -7);
            try {
                $this->assertNotFalse(AddSeason($newId, self::minimalSeasonParams('Fresh')));
                $this->assertTrue(SeasonExists($newId));
            } finally {
                if (SeasonExists($newId)) {
                    DeleteSeason($newId);
                }
            }
        } finally {
            ClearSeasonRuntimeCache();
            $_SESSION = [];
        }
    }

    public function testDeleteSeasonWithDataReturnsFalseForUnknownSeason(): void
    {
        LegacyApp::loadUserFunctions();
        LegacyApp::loginAsAdmin();
        try {
            $this->assertFalse(DeleteSeasonWithData('NO-SUCH-SEASON'));
            $this->assertTrue(SeasonExists('HRN2026'));
        } finally {
            $_SESSION = [];
        }
    }

    public function testAddSeasonPersistsRequireAccreditationFlag(): void
    {
        LegacyApp::loadUserFunctions();
        LegacyApp::loginAsAdmin();
        $newId = 'TST' . substr(uniqid(), -7);
        try {
            $params = self::minimalSeasonParams('Accreditation Season');
            $params['require_accreditation'] = 1;
            AddSeason($newId, $params);
            ClearSeasonRuntimeCache();
            $this->assertEquals(1, SeasonInfo($newId)['require_accreditation']);

            $params['require_accreditation'] = 0;
            SetSeason($newId, $params);
            ClearSeasonRuntimeCache();
            $this->assertEquals(0, SeasonInfo($newId)['require_accreditation']);
        } finally {
            if (SeasonExists($newId)) {
                DeleteSeason($newId);
            }
            ClearSeasonRuntimeCache();
            $_SESSION = [];
        }
    }

    public function testSetSeasonSpiritSettingsRunsWithoutError(): void
    {
        LegacyApp::loadUserFunctions();
        LegacyApp::loginAsAdmin();
        $newId = 'TST' . substr(uniqid(), -7);
        try {
            AddSeason($newId, self::minimalSeasonParams('Spirit Test Season'));
            SetSeasonSpiritSettings($newId, [
                'spirit_enabled' => 1,
                'spirit_public' => 0,
            ]);
            $this->assertTrue(SeasonExists($newId));
        } finally {
            if (SeasonExists($newId)) {
                DeleteSeason($newId);
            }
            ClearSeasonRuntimeCache();
            $_SESSION = [];
        }
    }

    public function testSetSeasonSpiritSettingsPersistsShowspiritcommentstoteamsFlag(): void
    {
        // testSetSeasonSpiritSettingsRunsWithoutError above passes
        // spirit_enabled/spirit_public, neither of which SetSeasonSpiritSettings
        // reads (its real keys are spiritmode/showspiritpoints/showspiritcomments/
        // showspiritcommentstoteams/showspiritpointsonlyoncomplete/
        // lockteamspiritonsubmit) — so that test never pins a persisted value.
        // This one uses the real keys and asserts the round trip both ways.
        LegacyApp::loadUserFunctions();
        LegacyApp::loginAsAdmin();
        $newId = 'TST' . substr(uniqid(), -7);
        try {
            AddSeason($newId, self::minimalSeasonParams('Spirit Comments Season'));

            SetSeasonSpiritSettings($newId, [
                'spiritmode' => 1003,
                'showspiritpoints' => 1,
                'showspiritcomments' => 1,
                'showspiritcommentstoteams' => 1,
                'showspiritpointsonlyoncomplete' => 0,
                'lockteamspiritonsubmit' => 0,
            ]);
            ClearSeasonRuntimeCache();
            $this->assertEquals(1, SeasonInfo($newId)['showspiritcommentstoteams']);

            SetSeasonSpiritSettings($newId, [
                'spiritmode' => 1003,
                'showspiritpoints' => 1,
                'showspiritcomments' => 1,
                'showspiritcommentstoteams' => 0,
                'showspiritpointsonlyoncomplete' => 0,
                'lockteamspiritonsubmit' => 0,
            ]);
            ClearSeasonRuntimeCache();
            $this->assertEquals(0, SeasonInfo($newId)['showspiritcommentstoteams']);
        } finally {
            if (SeasonExists($newId)) {
                DeleteSeason($newId);
            }
            ClearSeasonRuntimeCache();
            $_SESSION = [];
        }
    }

    // ---- Access-guard DENY decisions ----
    //
    // The guard wrappers (RequireSeasonPublicExternal / EnforcePrivateEventAccessForView /
    // EnforceSoftMaintenanceForView) end their deny path in exit()/header(), which cannot
    // be asserted in-process without terminating PHPUnit. The security-relevant decision,
    // however, lives in the boolean predicates the guards branch on. These tests pin the
    // DENY decision for a genuinely private event, so a regression that stopped blocking
    // access would fail here even though the exit() shell is untestable in-process.

    private const PRIVATE_SEASON = 'PRIV2026';

    private function insertPrivateSeason(): void
    {
        // public_event and api_public both 0 → not published on public pages or externally.
        DBQuery(
            "INSERT INTO uo_season (season_id, name, starttime, endtime, iscurrent, enrollopen,
                type, istournament, isinternational, isnationalteams, organizer, category,
                showspiritpoints, use_season_points, hide_time_on_scoresheet, event_readonly,
                api_public, timezone, spiritmode)
             VALUES ('" . self::PRIVATE_SEASON . "', 'Private Event', '2026-06-01 09:00:00',
                '2026-06-02 18:00:00', 0, 0, 'outdoor', 1, 0, 0, 'Org', 'test',
                0, 0, 0, 0, 0, 'Europe/Helsinki', 1003)"
        );
        ClearSeasonRuntimeCache();
    }

    private function dropPrivateSeason(): void
    {
        DBQuery("DELETE FROM uo_season WHERE season_id='" . self::PRIVATE_SEASON . "'");
        ClearSeasonRuntimeCache();
    }

    public function testIsSeasonPublicExternalIsFalseForPrivateEvent(): void
    {
        $this->insertPrivateSeason();
        try {
            // Anchor: the row really exists and is genuinely private, otherwise a false
            // result below would be meaningless (SeasonInfo is null for a missing season).
            $info = SeasonInfo(self::PRIVATE_SEASON);
            $this->assertIsArray($info);
            $this->assertEmpty($info['public_event']);
            $this->assertEmpty($info['api_public']);

            // The deny decision behind RequireSeasonPublicExternal.
            $this->assertFalse(IsSeasonPublicExternal(self::PRIVATE_SEASON));
            // Contrast: the published fixture season is allowed.
            $this->assertTrue(IsSeasonPublicExternal('HRN2026'));
        } finally {
            $this->dropPrivateSeason();
        }
    }

    public function testIsSeasonPublicEventIsFalseForPrivateEvent(): void
    {
        $this->insertPrivateSeason();
        try {
            $this->assertFalse(IsSeasonPublicEvent(self::PRIVATE_SEASON));
            $this->assertTrue(IsSeasonPublicEvent('HRN2026'));
        } finally {
            $this->dropPrivateSeason();
        }
    }

    public function testCanAccessSeasonDeniesAnonymousUserForPrivateEvent(): void
    {
        // The deny decision behind EnforcePrivateEventAccessForView's redirect+exit.
        $this->insertPrivateSeason();
        $_SESSION = [];
        try {
            // Anchor: the row exists and is private (a false result for a missing season
            // would be a false pass — the same latent flaw this pass is meant to remove).
            $this->assertIsArray(SeasonInfo(self::PRIVATE_SEASON));

            // Privacy contrast for the SAME anonymous user: private → deny, public → allow.
            // This proves the gate discriminates on privacy, not that access is hardwired off.
            $this->assertFalse(CanAccessSeason(self::PRIVATE_SEASON));
            $this->assertTrue(CanAccessSeason('HRN2026'));
        } finally {
            $this->dropPrivateSeason();
        }
    }

    private function withScopedUser(string $userid, string $role, callable $body): void
    {
        LegacyApp::loadUserFunctions();
        DBQuery(sprintf(
            "INSERT INTO uo_userproperties (userid, name, value) VALUES ('%s', 'userrole', '%s')",
            DBEscapeString($userid),
            DBEscapeString($role)
        ));
        $_SESSION = ['uid' => $userid, 'userproperties' => ['locale' => 'en_GB.utf8']];
        try {
            $body();
        } finally {
            DBQuery(sprintf("DELETE FROM uo_userproperties WHERE userid='%s'", DBEscapeString($userid)));
            $_SESSION = [];
        }
    }

    public function testCanAccessSeasonAllowsUserHoldingARoleInThePrivateEventOnly(): void
    {
        $this->insertPrivateSeason();
        try {
            $this->withScopedUser('ctest_scoped', 'seasonadmin:' . self::PRIVATE_SEASON, function () {
                $this->assertTrue(CanAccessSeason(self::PRIVATE_SEASON));
            });
            // Contrast: a logged-in user with a role in another event gets no access.
            $this->withScopedUser('ctest_other', 'seasonadmin:HRN2026', function () {
                $this->assertFalse(CanAccessSeason(self::PRIVATE_SEASON));
            });
        } finally {
            $this->dropPrivateSeason();
        }
    }

    public function testFilterAccessibleSeasonsKeepsPublicEventsAndTheUsersOwnPrivateOnes(): void
    {
        $this->insertPrivateSeason();
        $rows = [['season_id' => 'HRN2026'], ['season_id' => self::PRIVATE_SEASON], ['season_id' => '']];
        try {
            $_SESSION = [];
            $this->assertSame(
                ['HRN2026', ''],
                array_column(FilterAccessibleSeasons($rows), 'season_id'),
                'anonymous: public events and rows without an event id'
            );

            $this->withScopedUser('ctest_scoped', 'seasonadmin:' . self::PRIVATE_SEASON, function () use ($rows) {
                $this->assertSame(
                    ['HRN2026', self::PRIVATE_SEASON, ''],
                    array_column(FilterAccessibleSeasons($rows), 'season_id')
                );
            });

            LegacyApp::loadUserFunctions();
            LegacyApp::loginAsAdmin();
            $this->assertSame(
                ['HRN2026', self::PRIVATE_SEASON, ''],
                array_column(FilterAccessibleSeasons($rows), 'season_id'),
                'superadmin sees everything'
            );
        } finally {
            $this->dropPrivateSeason();
            $_SESSION = [];
        }
    }

    public function testAccessibleSeasonIdListSqlFollowsWhatTheViewerMayAccess(): void
    {
        $this->insertPrivateSeason();
        try {
            $_SESSION = [];
            $anonymous = AccessibleSeasonIdListSql();
            $this->assertStringContainsString("'HRN2026'", $anonymous);
            $this->assertStringNotContainsString(self::PRIVATE_SEASON, $anonymous);

            $this->withScopedUser('ctest_scoped', 'seasonadmin:' . self::PRIVATE_SEASON, function () {
                $list = AccessibleSeasonIdListSql();
                $this->assertStringContainsString("'HRN2026'", $list);
                $this->assertStringContainsString("'" . self::PRIVATE_SEASON . "'", $list);
            });

            LegacyApp::loadUserFunctions();
            LegacyApp::loginAsAdmin();
            $this->assertStringContainsString("'" . self::PRIVATE_SEASON . "'", AccessibleSeasonIdListSql());
        } finally {
            $this->dropPrivateSeason();
            $_SESSION = [];
        }
    }

    public function testCanAccessSeasonAllowsSuperAdminForPrivateEvent(): void
    {
        // A superadmin bypasses the private-event gate (allow branch of the same decision).
        $this->insertPrivateSeason();
        LegacyApp::loadUserFunctions();
        LegacyApp::loginAsAdmin();
        try {
            $this->assertTrue(CanAccessSeason(self::PRIVATE_SEASON));
        } finally {
            $this->dropPrivateSeason();
            $_SESSION = [];
        }
    }

    // ---- RequireSeasonPublicExternal ----

    public function testRequireSeasonPublicExternalReturnsEarlyForPublicSeason(): void
    {
        // HRN2026 has api_public=1 and public_event=1 → IsSeasonPublicExternal returns true → early return
        RequireSeasonPublicExternal('HRN2026');
        $this->assertTrue(true);
    }

    // ---- EnforceSoftMaintenanceForView ----

    public function testEnforceSoftMaintenanceForViewReturnsEarlyForEmptyView(): void
    {
        EnforceSoftMaintenanceForView('');
        $this->assertTrue(true);
    }

    public function testEnforceSoftMaintenanceForViewReturnsEarlyForIndexView(): void
    {
        EnforceSoftMaintenanceForView('index');
        $this->assertTrue(true);
    }

    public function testEnforceSoftMaintenanceForViewReturnsEarlyForAdminView(): void
    {
        EnforceSoftMaintenanceForView('admin/seasons');
        $this->assertTrue(true);
    }

    public function testEnforceSoftMaintenanceForViewReturnsEarlyForUserView(): void
    {
        EnforceSoftMaintenanceForView('user/profile');
        $this->assertTrue(true);
    }

    public function testEnforceSoftMaintenanceForViewReturnsEarlyForLoginView(): void
    {
        EnforceSoftMaintenanceForView('login');
        $this->assertTrue(true);
    }

    public function testEnforceSoftMaintenanceForViewReturnsEarlyForLogoutView(): void
    {
        EnforceSoftMaintenanceForView('logout');
        $this->assertTrue(true);
    }

    public function testEnforceSoftMaintenanceForViewCompletesForNonMaintenancePage(): void
    {
        // Non-special view with no season GET param and SoftMaintenanceMode not loaded
        // → returns without die() since no season in maintenance
        $_GET = [];
        EnforceSoftMaintenanceForView('frontpage');
        $this->assertTrue(true);
    }

    // ---- EnforcePrivateEventAccessForView ----

    public function testEnforcePrivateEventAccessForViewReturnsEarlyForEmptyView(): void
    {
        EnforcePrivateEventAccessForView('');
        $this->assertTrue(true);
    }

    public function testEnforcePrivateEventAccessForViewReturnsEarlyForIndexView(): void
    {
        EnforcePrivateEventAccessForView('index');
        $this->assertTrue(true);
    }

    public function testEnforcePrivateEventAccessForViewReturnsEarlyForFrontpage(): void
    {
        EnforcePrivateEventAccessForView('frontpage');
        $this->assertTrue(true);
    }

    public function testEnforcePrivateEventAccessForViewReturnsEarlyForAdminView(): void
    {
        EnforcePrivateEventAccessForView('admin/pools');
        $this->assertTrue(true);
    }

    public function testEnforcePrivateEventAccessForViewReturnsForPublicSeasonPage(): void
    {
        // With no team1 in GET and no season GET param, seasonId is empty → CanAccessSeason skipped
        $_GET = [];
        EnforcePrivateEventAccessForView('pool');
        $this->assertTrue(true);
    }

    // ---- CanAccessSeason ----

    public function testCanAccessSeasonReturnsTrueForEmptyId(): void
    {
        $this->assertTrue(CanAccessSeason(''));
    }

    public function testCanAccessSeasonReturnsTrueForPublicSeason(): void
    {
        // HRN2026 has public_event=1 → IsSeasonPublicEvent returns true
        $this->assertTrue(CanAccessSeason('HRN2026'));
    }

    public function testCanAccessSeasonReturnsTrueForSuperAdmin(): void
    {
        LegacyApp::loadUserFunctions();
        LegacyApp::loginAsAdmin();
        try {
            // HRN2026 is already public_event but also superadmin → covers the isSuperAdmin path
            // Use a non-public season to force isSuperAdmin check
            $this->assertTrue(CanAccessSeason('NONEXISTENT_SEASON_999'));
        } finally {
            $_SESSION = [];
        }
    }

    // ---- EnrollSeasons ----

    public function testEnrollSeasonsReturnsEmptyForNonExistentSource(): void
    {
        // EnrollSeasons() takes no parameters; PHP silently ignores the extra args
        // passed here. Same as the no-arg call: fixture's season has enrollopen=0.
        $result = EnrollSeasons([], 'HRN2026');
        $this->assertSame([], $result);
    }

    // ---- CurrentSeason ----

    public function testCurrentSeasonReturnsConfiguredSeason(): void
    {
        $result = CurrentSeason();
        $this->assertSame('HRN2026', $result);
    }

    public function testCurrentSeasonReturnsSelSeasonWhenSetAndAccessible(): void
    {
        // Covers the isset(selseason) && CanAccessSeason(selseason) → return selseason path.
        $_SESSION['userproperties']['selseason'] = 'HRN2026';
        try {
            $this->assertSame('HRN2026', CurrentSeason());
        } finally {
            unset($_SESSION['userproperties']['selseason']);
        }
    }

    public function testCurrentSeasonReturnsEmptyWhenNoCurrentSeasons(): void
    {
        // Covers the CurrentSeasons() empty → return "" path.
        DBQuery("UPDATE uo_season SET iscurrent=0 WHERE season_id='HRN2026'");
        ClearSeasonRuntimeCache();
        try {
            $result = CurrentSeason();
            $this->assertSame('', $result);
        } finally {
            DBQuery("UPDATE uo_season SET iscurrent=1 WHERE season_id='HRN2026'");
            ClearSeasonRuntimeCache();
        }
    }

    // ---- CurrentSeasonName ----

    public function testCurrentSeasonNameReturnsNameViaSelSeason(): void
    {
        $_SESSION['userproperties']['selseason'] = 'HRN2026';
        try {
            $name = CurrentSeasonName();
            $this->assertIsString($name);
            $this->assertNotEmpty($name);
        } finally {
            unset($_SESSION['userproperties']['selseason']);
        }
    }

    // ---- SeasonName / Seasontype ----

    public function testSeasonNameReturnsEmptyForUnknownId(): void
    {
        $this->assertSame('', SeasonName('NOSEASONXYZ9999'));
    }

    public function testSeasontypeReturnsEmptyForUnknownId(): void
    {
        $this->assertSame('', Seasontype('NOSEASONXYZ9999'));
    }

    // ---- CanBypassEventMaintenance ----

    public function testCanBypassEventMaintenanceReturnsTrueForSuperAdmin(): void
    {
        LegacyApp::loadUserFunctions();
        LegacyApp::loginAsAdmin();
        try {
            $this->assertTrue(CanBypassEventMaintenance('HRN2026'));
        } finally {
            $_SESSION = [];
        }
    }

    // ---- EnrollSeasons ----

    public function testEnrollSeasonsIncludesSeasonWithEnrollOpenSet(): void
    {
        // Temporarily set enrollopen=1 on HRN2026 so the foreach body runs.
        DBQuery("UPDATE uo_season SET enrollopen=1 WHERE season_id='HRN2026'");
        ClearSeasonRuntimeCache();
        try {
            $result = EnrollSeasons();
            $this->assertIsArray($result);
            $this->assertArrayHasKey('HRN2026', $result);
        } finally {
            DBQuery("UPDATE uo_season SET enrollopen=0 WHERE season_id='HRN2026'");
            ClearSeasonRuntimeCache();
        }
    }

    // ---- CanAccessSeason ----

    public function testCanAccessSeasonReturnsFalseWhenNotPublicAndNoSession(): void
    {
        // No superadmin, no session uid, non-public season → return false path.
        // Insert a private season via raw SQL (no user.functions.php needed).
        $tmpId = 'TST' . substr(uniqid(), -7);
        DBQuery("INSERT INTO uo_season (season_id, name, starttime, endtime, iscurrent, enrollopen, type,
                  istournament, isinternational, isnationalteams, organizer, category, showspiritpoints,
                  use_season_points, hide_time_on_scoresheet, event_readonly, api_public, timezone, spiritmode,
                  public_event)
                 VALUES ('$tmpId', 'Private Test', '2030-01-01', '2030-12-31', 0, 0, 'outdoor',
                  0, 0, 0, '', '', 0, 0, 0, 0, 0, 'UTC', 0, 0)");
        unset($_SESSION['uid'], $_SESSION['userproperties']['userrole']);
        ClearSeasonRuntimeCache();
        try {
            $result = CanAccessSeason($tmpId);
            $this->assertFalse($result);
        } finally {
            DBQuery("DELETE FROM uo_season WHERE season_id='" . DBEscapeString($tmpId) . "'");
            ClearSeasonRuntimeCache();
            $_SESSION['userproperties']['locale'] = 'en_GB.utf8';
        }
    }

    // ---- SeasonReservations group filter ----

    public function testSeasonReservationsWithGroupFilterReturnsFilteredResults(): void
    {
        // Passing a specific group triggers the $group != 'all' branch (line 683).
        $reservations = SeasonReservations('HRN2026', 'nonexistent_group');
        $this->assertIsArray($reservations);
        $this->assertCount(0, $reservations);
    }

    // ---- AddSeason duplicate guard ----

    public function testAddSeasonReturnsFalseForExistingSeasonId(): void
    {
        // SeasonExists check at the top of AddSeason returns false for duplicate.
        LegacyApp::loadUserFunctions();
        LegacyApp::loginAsAdmin();
        try {
            $result = AddSeason('HRN2026', self::minimalSeasonParams('Duplicate'));
            $this->assertFalse($result);
        } finally {
            $_SESSION = [];
            ClearSeasonRuntimeCache();
        }
    }

    // ---- AddSeason with comment ----

    public function testAddSeasonWithCommentCallsSetComment(): void
    {
        LegacyApp::loadUserFunctions();
        LegacyApp::loginAsAdmin();
        $newId = 'TST' . substr(uniqid(), -7);
        try {
            $result = AddSeason($newId, self::minimalSeasonParams('Commented Season'), 'test comment');
            $this->assertTrue((bool) $result);
        } finally {
            if (SeasonExists($newId)) {
                DeleteSeason($newId);
            }
            ClearSeasonRuntimeCache();
            $_SESSION = [];
        }
    }

    // ---- SetSeason with comment ----

    public function testSetSeasonWithCommentCallsSetComment(): void
    {
        LegacyApp::loadUserFunctions();
        LegacyApp::loginAsAdmin();
        $newId = 'TST' . substr(uniqid(), -7);
        try {
            AddSeason($newId, self::minimalSeasonParams('Pre-comment Season'));
            $params = self::minimalSeasonParams('Updated With Comment');
            $params['public_event'] = 0;
            $result = SetSeason($newId, $params, 'update comment');
            $this->assertTrue((bool) $result);
        } finally {
            if (SeasonExists($newId)) {
                DeleteSeason($newId);
            }
            ClearSeasonRuntimeCache();
            $_SESSION = [];
        }
    }

    // ---- SetSeasonSpiritSettings without rights ----

    public function testSetSeasonSpiritSettingsReturnsFalseWithoutRights(): void
    {
        unset($_SESSION['uid'], $_SESSION['userproperties']['userrole']);
        $result = SetSeasonSpiritSettings('HRN2026', [
            'spiritmode'                   => 0,
            'showspiritpoints'             => 0,
            'showspiritcomments'           => 0,
            'showspiritpointsonlyoncomplete' => 0,
            'lockteamspiritonsubmit'       => 0,
        ]);
        $this->assertFalse($result);
        $_SESSION['userproperties']['locale'] = 'en_GB.utf8';
    }

    // ---- EnrollSeasons skips private seasons ----

    public function testEnrollSeasonsSkipsPrivateSeasonWhenNotLoggedIn(): void
    {
        // Private season with enrollopen=1 is skipped because CanAccessSeason returns false.
        $tmpId = 'TST' . substr(uniqid(), -7);
        DBQuery("INSERT INTO uo_season (season_id, name, starttime, endtime, iscurrent, enrollopen, type,
                  istournament, isinternational, isnationalteams, organizer, category, showspiritpoints,
                  use_season_points, hide_time_on_scoresheet, event_readonly, api_public, timezone, spiritmode,
                  public_event)
                 VALUES ('$tmpId', 'Private Enroll', '2030-01-01', '2030-12-31', 0, 1, 'outdoor',
                  0, 0, 0, '', '', 0, 0, 0, 0, 0, 'UTC', 0, 0)");
        unset($_SESSION['uid'], $_SESSION['userproperties']['userrole']);
        ClearSeasonRuntimeCache();
        try {
            $result = EnrollSeasons();
            $this->assertIsArray($result);
            $this->assertArrayNotHasKey($tmpId, $result);
        } finally {
            DBQuery("DELETE FROM uo_season WHERE season_id='" . DBEscapeString($tmpId) . "'");
            ClearSeasonRuntimeCache();
            $_SESSION['userproperties']['locale'] = 'en_GB.utf8';
        }
    }

    // ---- SeasonBannerHTML ----

    public function testSeasonBannerHTMLReturnsEmptyForEmptySeasonId(): void
    {
        $this->assertSame('', SeasonBannerHTML(''));
    }

    public function testSeasonBannerHTMLReturnsEmptyWhenNoBannerImageSet(): void
    {
        // Fixture's HRN2026 has banner_image NULL.
        $this->assertSame('', SeasonBannerHTML('HRN2026'));
    }

    public function testSeasonBannerHTMLReturnsEmptyWhenFileMissingFromDisk(): void
    {
        DBQuery("UPDATE uo_season SET banner_image='missing.jpg' WHERE season_id='HRN2026'");
        ClearSeasonRuntimeCache();
        try {
            $this->assertSame('', SeasonBannerHTML('HRN2026'));
        } finally {
            DBQuery("UPDATE uo_season SET banner_image=NULL WHERE season_id='HRN2026'");
            ClearSeasonRuntimeCache();
        }
    }

    public function testSeasonBannerHTMLRendersImgTagWhenFileExists(): void
    {
        $bannerDir = LegacyApp::sutRoot() . '/images/uploads/banners';
        if (!is_dir($bannerDir)) {
            mkdir($bannerDir, 0775, true);
        }
        $filename = 'test-banner-' . uniqid() . '.jpg';
        file_put_contents("$bannerDir/$filename", 'fake image bytes');

        DBQuery("UPDATE uo_season SET banner_image='" . DBEscapeString($filename) . "' WHERE season_id='HRN2026'");
        ClearSeasonRuntimeCache();
        try {
            $html = SeasonBannerHTML('HRN2026');
            $this->assertStringStartsWith("<img class='eventbanner'", $html);
            $this->assertStringContainsString("images/uploads/banners/$filename", $html);
            $this->assertStringContainsString("alt='Harness Invitational 2026'", $html);
        } finally {
            @unlink("$bannerDir/$filename");
            DBQuery("UPDATE uo_season SET banner_image=NULL WHERE season_id='HRN2026'");
            ClearSeasonRuntimeCache();
        }
    }

    // ---- UploadSeasonBanner ----
    //
    // is_uploaded_file() only returns true for a file the SAPI itself recorded as part
    // of a genuine multipart upload; a CLI PHPUnit process never populates that list, so
    // every branch past this check (size/type validation, ImageSizeError, ConvertToJpeg,
    // the success path) is structurally unreachable in-process. Only the guard-rejection
    // branch below is coverable; see the catalog triage notes for this file.

    public function testUploadSeasonBannerRejectsWhenNoUploadedFilePresent(): void
    {
        LegacyApp::loadUserFunctions();
        LegacyApp::loginAsAdmin();
        try {
            $result = UploadSeasonBanner('HRN2026', ['tmp_name' => '', 'type' => '', 'size' => 0]);
            $this->assertStringContainsString('No image selected', $result);
        } finally {
            $_SESSION = [];
        }
    }

    // ---- RemoveSeasonBanner ----
    //
    // The early return for a season with no banner_image is already exercised via
    // DeleteSeason()'s call to RemoveSeasonBanner(); these deepen the admin-rights-granted
    // path with an actual stored file present.

    public function testRemoveSeasonBannerDeletesFileAndClearsColumn(): void
    {
        LegacyApp::loadUserFunctions();
        LegacyApp::loginAsAdmin();

        $bannerDir = LegacyApp::sutRoot() . '/images/uploads/banners';
        if (!is_dir($bannerDir)) {
            mkdir($bannerDir, 0775, true);
        }
        $filename = 'test-remove-' . uniqid() . '.jpg';
        $filePath = "$bannerDir/$filename";
        file_put_contents($filePath, 'fake image bytes');
        DBQuery("UPDATE uo_season SET banner_image='" . DBEscapeString($filename) . "' WHERE season_id='HRN2026'");
        ClearSeasonRuntimeCache();

        try {
            $this->assertSame($filename, SeasonInfo('HRN2026')['banner_image']);
            RemoveSeasonBanner('HRN2026');
            $this->assertFileDoesNotExist($filePath);
            $this->assertNull(SeasonInfo('HRN2026')['banner_image']);
        } finally {
            @unlink($filePath);
            DBQuery("UPDATE uo_season SET banner_image=NULL WHERE season_id='HRN2026'");
            ClearSeasonRuntimeCache();
            $_SESSION = [];
        }
    }

    public function testRemoveSeasonBannerSkipsUnlinkWhenFileAlreadyMissingFromDisk(): void
    {
        LegacyApp::loadUserFunctions();
        LegacyApp::loginAsAdmin();
        DBQuery("UPDATE uo_season SET banner_image='already-gone.jpg' WHERE season_id='HRN2026'");
        ClearSeasonRuntimeCache();
        try {
            $this->assertSame('already-gone.jpg', SeasonInfo('HRN2026')['banner_image']);
            RemoveSeasonBanner('HRN2026');
            $this->assertNull(SeasonInfo('HRN2026')['banner_image']);
        } finally {
            DBQuery("UPDATE uo_season SET banner_image=NULL WHERE season_id='HRN2026'");
            ClearSeasonRuntimeCache();
            $_SESSION = [];
        }
    }

    public function testDeleteSeasonWithDataRemovesArchivedStatsAndEventAccess(): void
    {
        LegacyApp::loadLibFilesUsingProfile(['statistical.functions.php'], 'database_only');
        LegacyApp::loginAsAdmin();
        DBQuery("INSERT INTO uo_season (season_id, name) VALUES ('SIMT01', 'Simulated test')");
        DBQuery("INSERT INTO uo_series (series_id, season, name, valid) VALUES (99100, 'SIMT01', 'Open', 1)");
        DBQuery("INSERT INTO uo_club (club_id, name) VALUES (99600, 'Club A')");
        DBQuery("INSERT INTO uo_team (team_id, series, name, valid, club) VALUES (99300, 99100, 'Team A', 1, 99600)");
        DBQuery("INSERT INTO uo_player_profile (profile_id, firstname) VALUES (99700, 'Player 1')");
        DBQuery("INSERT INTO uo_player (player_id, team, profile_id, firstname) VALUES (99800, 99300, 99700, 'Player 1')");
        DBQuery("INSERT INTO uo_season_stats (season) VALUES ('SIMT01')");
        DBQuery("INSERT INTO uo_series_stats (series_id, season) VALUES (99100, 'SIMT01')");
        DBQuery("INSERT INTO uo_userproperties (userid, name, value) VALUES ('admin', 'userrole', 'teamadmin:99300')");
        DBQuery("INSERT INTO uo_userproperties (userid, name, value) VALUES ('admin', 'editseason', 'SIMT01')");
        DBQuery("INSERT INTO uo_userproperties (userid, name, value) VALUES ('admin', 'userrole', 'playeradmin:99700')");
        DBQuery("INSERT INTO uo_userproperties (userid, name, value)
            VALUES ('admin', 'poolselector', 'season:SIMT01'), ('admin', 'poolselector', 'series:99100'),
            ('admin', 'poolselector', 'team:99300')");
        DBQuery("INSERT INTO uo_accreditationlog (player, team, userid, source, value) VALUES (99800, 99300, 'admin', 'test', 1)");
        DBQuery("INSERT INTO uo_api_token (token_hash, scope_type, scope_id)
            VALUES ('" . str_repeat('e', 64) . "', 'season', 'SIMT01')");
        DBQuery("INSERT INTO uo_comment (type, id, comment) VALUES (1, 'SIMT01', 'Event'), (2, '99100', 'Division')");
        DBQuery("INSERT INTO uo_urls (owner, owner_id, name, url)
            VALUES ('ultiorganizer', 'SIMT01', 'Event', 'https://example.com/'), ('team', '99300', 'Team', 'https://example.com/'),
            ('player', '99700', 'Player', 'https://example.com/'), ('club', '99600', 'Club', 'https://example.com/')");
        $bannerDir = LegacyApp::sutRoot() . '/images/uploads/banners';
        if (!is_dir($bannerDir)) {
            mkdir($bannerDir, 0775, true);
        }
        $banner = 'test-simt01-' . uniqid() . '.jpg';
        file_put_contents("$bannerDir/$banner", 'fake image bytes');
        DBQuery("UPDATE uo_season SET banner_image='$banner' WHERE season_id='SIMT01'");
        $teamDir = LegacyApp::sutRoot() . '/images/uploads/teams/99300';
        mkdir("$teamDir/thumbs", 0775, true);
        file_put_contents("$teamDir/team.jpg", 'fake image bytes');
        file_put_contents("$teamDir/thumbs/team.jpg", 'fake image bytes');
        $playerDir = LegacyApp::sutRoot() . '/images/uploads/players/99700';
        mkdir("$playerDir/thumbs", 0775, true);
        file_put_contents("$playerDir/player.jpg", 'fake image bytes');
        file_put_contents("$playerDir/thumbs/player.jpg", 'fake image bytes');
        // The location's only reservation is in the deleted event, but HRN2026 has transfer times for it.
        DBQuery("INSERT INTO uo_location (id, name) VALUES (99500, 'Field A')");
        DBQuery("INSERT INTO uo_reservation (location, season) VALUES (99500, 'SIMT01')");
        DBQuery("INSERT INTO uo_movingtime (season, fromlocation, fromfield, tolocation, tofield)
            VALUES ('HRN2026', 99500, '1', 99500, '2')");
        SetUserSessionData('admin');
        ClearSeasonRuntimeCache();

        try {
            $this->assertTrue(DeleteSeasonWithData('SIMT01'));
            $this->assertFalse(SeasonExists('SIMT01'));
            $this->assertEquals(0, DBQueryToValue("SELECT COUNT(*) FROM uo_season_stats WHERE season='SIMT01'"));
            $this->assertEquals(0, DBQueryToValue("SELECT COUNT(*) FROM uo_series_stats WHERE season='SIMT01'"));
            $this->assertEquals(0, DBQueryToValue("SELECT COUNT(*) FROM uo_userproperties
                WHERE (name='userrole' AND value='teamadmin:99300') OR (name='editseason' AND value='SIMT01')"));
            $this->assertArrayNotHasKey(99300, $_SESSION['userproperties']['userrole']['teamadmin'] ?? []);
            $this->assertArrayNotHasKey('SIMT01', $_SESSION['userproperties']['editseason'] ?? []);
            $this->assertEquals(0, DBQueryToValue("SELECT COUNT(*) FROM uo_api_token
                WHERE scope_type='season' AND scope_id='SIMT01'"));
            $this->assertFileDoesNotExist("$bannerDir/$banner");
            $this->assertDirectoryDoesNotExist($teamDir);
            $this->assertEquals(1, DBQueryToValue("SELECT COUNT(*) FROM uo_location WHERE id=99500"));
            $this->assertEquals(0, DBQueryToValue("SELECT COUNT(*) FROM uo_comment
                WHERE (type=1 AND id='SIMT01') OR (type=2 AND id='99100')"));
            $this->assertEquals(0, DBQueryToValue("SELECT COUNT(*) FROM uo_urls
                WHERE (owner='ultiorganizer' AND owner_id='SIMT01') OR (owner='team' AND owner_id='99300')
                OR (owner='player' AND owner_id='99700') OR (owner='club' AND owner_id='99600')"));
            $this->assertEquals(0, DBQueryToValue("SELECT COUNT(*) FROM uo_player_profile WHERE profile_id=99700"));
            $this->assertEquals(0, DBQueryToValue("SELECT COUNT(*) FROM uo_club WHERE club_id=99600"));
            $this->assertDirectoryDoesNotExist($playerDir);
            $this->assertEquals(0, DBQueryToValue("SELECT COUNT(*) FROM uo_accreditationlog WHERE player=99800 OR team=99300"));
            $this->assertEquals(0, DBQueryToValue("SELECT COUNT(*) FROM uo_userproperties WHERE value='playeradmin:99700'"));
            $this->assertEquals(0, DBQueryToValue("SELECT COUNT(*) FROM uo_userproperties WHERE name='poolselector'
                AND value IN ('season:SIMT01', 'series:99100', 'team:99300')"));
        } finally {
            @unlink("$bannerDir/$banner");
            @unlink("$teamDir/thumbs/team.jpg");
            @unlink("$teamDir/team.jpg");
            @rmdir("$teamDir/thumbs");
            @rmdir($teamDir);
            DBQuery("DELETE FROM uo_movingtime WHERE fromlocation=99500");
            DBQuery("DELETE FROM uo_reservation WHERE location=99500");
            DBQuery("DELETE FROM uo_location WHERE id=99500");
            DBQuery("DELETE FROM uo_comment WHERE (type=1 AND id='SIMT01') OR (type=2 AND id='99100')");
            DBQuery("DELETE FROM uo_urls WHERE (owner='ultiorganizer' AND owner_id='SIMT01') OR (owner='team' AND owner_id='99300')
                OR (owner='player' AND owner_id='99700') OR (owner='club' AND owner_id='99600')");
            @unlink("$playerDir/thumbs/player.jpg");
            @unlink("$playerDir/player.jpg");
            @rmdir("$playerDir/thumbs");
            @rmdir($playerDir);
            DBQuery("DELETE FROM uo_player WHERE player_id=99800");
            DBQuery("DELETE FROM uo_accreditationlog WHERE player=99800 OR team=99300");
            DBQuery("DELETE FROM uo_userproperties WHERE value='playeradmin:99700'");
            DBQuery("DELETE FROM uo_userproperties WHERE name='poolselector'
                AND value IN ('season:SIMT01', 'series:99100', 'team:99300')");
            DBQuery("DELETE FROM uo_player_profile WHERE profile_id=99700");
            DBQuery("DELETE FROM uo_api_token WHERE scope_type='season' AND scope_id='SIMT01'");
            DBQuery("DELETE FROM uo_userproperties WHERE (name='userrole' AND value='teamadmin:99300')
                OR (name='editseason' AND value='SIMT01')");
            DBQuery("DELETE FROM uo_series_stats WHERE season='SIMT01'");
            DBQuery("DELETE FROM uo_season_stats WHERE season='SIMT01'");
            DBQuery("DELETE FROM uo_team WHERE team_id=99300");
            DBQuery("DELETE FROM uo_club WHERE club_id=99600");
            DBQuery("DELETE FROM uo_series WHERE series_id=99100");
            DBQuery("DELETE FROM uo_season WHERE season_id='SIMT01'");
            ClearSeasonRuntimeCache();
            $_SESSION = [];
        }
    }

    public function testDeleteSeasonWithDataKeepsGamesOwnedByAnotherEvent(): void
    {
        LegacyApp::loadLibFilesUsingProfile(['statistical.functions.php'], 'database_only');
        LegacyApp::loginAsAdmin();
        DBQuery("INSERT INTO uo_season (season_id, name) VALUES ('SIMT02', 'Simulated test')");
        DBQuery("INSERT INTO uo_series (series_id, season, name, valid) VALUES (99101, 'SIMT02', 'Open', 1)");
        DBQuery("INSERT INTO uo_pool (pool_id, series, name, visible, continuingpool, played)
            VALUES (99201, 99101, 'Pool A', 1, 0, 0)");
        // Game 700 is owned by HRN2026 and only carried over into the deleted event's pool.
        DBQuery("INSERT INTO uo_game_pool (game, pool, timetable) VALUES (700, 99201, 0)");
        ClearSeasonRuntimeCache();

        try {
            $this->assertTrue(DeleteSeasonWithData('SIMT02'));
            $this->assertEquals(1, DBQueryToValue("SELECT COUNT(*) FROM uo_game WHERE game_id=700"));
            $this->assertEquals(1, DBQueryToValue("SELECT COUNT(*) FROM uo_game_pool
                WHERE game=700 AND pool=200 AND timetable=1"));
            $this->assertEquals(0, DBQueryToValue("SELECT COUNT(*) FROM uo_game_pool WHERE pool=99201"));
        } finally {
            DBQuery("DELETE FROM uo_game_pool WHERE pool=99201");
            DBQuery("DELETE FROM uo_pool WHERE pool_id=99201");
            DBQuery("DELETE FROM uo_series WHERE series_id=99101");
            DBQuery("DELETE FROM uo_season WHERE season_id='SIMT02'");
            ClearSeasonRuntimeCache();
            $_SESSION = [];
        }
    }

    public function testDeleteSeasonWithDataRefusesWhenAnotherEventsGameUsesItsTeam(): void
    {
        LegacyApp::loadLibFilesUsingProfile(['statistical.functions.php'], 'database_only');
        LegacyApp::loginAsAdmin();
        DBQuery("INSERT INTO uo_season (season_id, name) VALUES ('SIMT03', 'Simulated test')");
        DBQuery("INSERT INTO uo_series (series_id, season, name, valid) VALUES (99103, 'SIMT03', 'Open', 1)");
        DBQuery("INSERT INTO uo_team (team_id, series, name, valid) VALUES (99303, 99103, 'Team A', 1)");
        $respTeam = DBQueryToValue("SELECT respteam FROM uo_game WHERE game_id=701");
        // Game 701 is owned by HRN2026 but, as after a move between events, uses the team.
        DBQuery("UPDATE uo_game SET respteam=99303 WHERE game_id=701");
        ClearSeasonRuntimeCache();

        try {
            $this->assertFalse(DeleteSeasonWithData('SIMT03'));
            $this->assertTrue(SeasonExists('SIMT03'));
            $this->assertEquals(1, DBQueryToValue("SELECT COUNT(*) FROM uo_team WHERE team_id=99303"));
        } finally {
            DBQuery("UPDATE uo_game SET respteam=" . ($respTeam === null ? "NULL" : (int) $respTeam) . " WHERE game_id=701");
            DBQuery("DELETE FROM uo_team WHERE team_id=99303");
            DBQuery("DELETE FROM uo_series WHERE series_id=99103");
            DBQuery("DELETE FROM uo_season WHERE season_id='SIMT03'");
            ClearSeasonRuntimeCache();
            $_SESSION = [];
        }
    }

    public function testDeleteSeasonWithDataKeepsSchedulingNameUsedAsAnotherEventsRespTeam(): void
    {
        LegacyApp::loadLibFilesUsingProfile(['statistical.functions.php'], 'database_only');
        LegacyApp::loginAsAdmin();
        DBQuery("INSERT INTO uo_season (season_id, name) VALUES ('SIMT04', 'Simulated test')");
        DBQuery("INSERT INTO uo_series (series_id, season, name, valid) VALUES (99104, 'SIMT04', 'Open', 1)");
        DBQuery("INSERT INTO uo_pool (pool_id, series, name, visible, continuingpool, played)
            VALUES (99204, 99104, 'Pool A', 1, 0, 0), (99205, 99104, 'Final', 1, 1, 0)");
        DBQuery("INSERT INTO uo_team (team_id, series, name, valid) VALUES (99304, 99104, 'Team A', 1)");
        DBQuery("INSERT INTO uo_scheduling_name (scheduling_id, name) VALUES (99304, 'Winner A')");
        DBQuery("INSERT INTO uo_moveteams (frompool, topool, fromplacing, torank, scheduling_id)
            VALUES (99204, 99205, 1, 1, 99304)");
        $game = DBQueryToRow("SELECT hometeam, respteam FROM uo_game WHERE game_id=701");
        // Game 701 is owned by HRN2026 and, with no home team, its respteam is the
        // scheduling name 99304, numerically equal to the deleted event's team.
        DBQuery("UPDATE uo_game SET hometeam=NULL, respteam=99304 WHERE game_id=701");
        ClearSeasonRuntimeCache();

        try {
            $this->assertTrue(DeleteSeasonWithData('SIMT04'));
            $this->assertEquals(1, DBQueryToValue("SELECT COUNT(*) FROM uo_scheduling_name WHERE scheduling_id=99304"));
        } finally {
            $nullable = fn($v) => $v === null ? "NULL" : (int) $v;
            DBQuery("UPDATE uo_game SET hometeam=" . $nullable($game['hometeam']) . ",
                respteam=" . $nullable($game['respteam']) . " WHERE game_id=701");
            DBQuery("DELETE FROM uo_moveteams WHERE frompool=99204");
            DBQuery("DELETE FROM uo_scheduling_name WHERE scheduling_id=99304");
            DBQuery("DELETE FROM uo_team WHERE team_id=99304");
            DBQuery("DELETE FROM uo_pool WHERE pool_id IN (99204, 99205)");
            DBQuery("DELETE FROM uo_series WHERE series_id=99104");
            DBQuery("DELETE FROM uo_season WHERE season_id='SIMT04'");
            ClearSeasonRuntimeCache();
            $_SESSION = [];
        }
    }

    // ---- Failure handling around the writes ----

    public function testAddSeasonTreatsADuplicateKeyRaceAsFalseAndRethrowsOtherFailures(): void
    {
        LegacyApp::loadUserFunctions();
        LegacyApp::loginAsAdmin();
        $newId = 'TST' . substr(uniqid(), -7);
        try {
            // A concurrent insert that wins between SeasonExists() and the INSERT.
            DBQuery("CREATE TRIGGER trg_season_race BEFORE INSERT ON uo_season FOR EACH ROW SIGNAL SQLSTATE '23000' SET MYSQL_ERRNO=1062, MESSAGE_TEXT='Duplicate entry'");
            $this->assertFalse(AddSeason($newId, self::minimalSeasonParams('Raced')));
            DBQuery("DROP TRIGGER trg_season_race");

            DBQuery("CREATE TRIGGER trg_season_fail BEFORE INSERT ON uo_season FOR EACH ROW SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO=1644, MESSAGE_TEXT='Disk on fire'");
            try {
                AddSeason($newId, self::minimalSeasonParams('Failing'));
                $this->fail('another database failure must not be reported as a duplicate');
            } catch (mysqli_sql_exception $e) {
                $this->assertSame(1644, $e->getCode());
            }
            DBQuery("DROP TRIGGER trg_season_fail");

            $this->assertFalse(SeasonExists($newId), 'nothing was stored');
            $this->assertNotFalse(AddSeason($newId, self::minimalSeasonParams('Fine')), 'contrast: without the trigger it is stored');
            $this->assertTrue(SeasonExists($newId));
        } finally {
            DBQuery("DROP TRIGGER IF EXISTS trg_season_race");
            DBQuery("DROP TRIGGER IF EXISTS trg_season_fail");
            DBQuery("DELETE FROM uo_season WHERE season_id='$newId'");
            ClearSeasonRuntimeCache();
            $_SESSION = [];
        }
    }

    public function testDeleteSeasonWithDataRollsBackEverythingWhenAStatementFails(): void
    {
        LegacyApp::loadLibFilesUsingProfile(['statistical.functions.php'], 'database_only');
        LegacyApp::loginAsAdmin();
        DBQuery("INSERT INTO uo_season (season_id, name) VALUES ('SIMT02', 'Rollback test')");
        DBQuery("INSERT INTO uo_series (series_id, season, name, valid) VALUES (99101, 'SIMT02', 'Open', 1)");
        DBQuery("INSERT INTO uo_reservation (id, location, fieldname, reservationgroup, starttime, endtime, season) VALUES (99501, 400, '9', 'G', '2026-06-01 10:00:00', '2026-06-01 11:00:00', 'SIMT02')");
        $before = DBShouldThrowExceptions();
        try {
            // The season row is the last thing deleted, so everything before it has to be undone.
            DBQuery("CREATE TRIGGER trg_season_del BEFORE DELETE ON uo_season FOR EACH ROW SIGNAL SQLSTATE '45000' SET MYSQL_ERRNO=1644, MESSAGE_TEXT='Cannot delete'");
            try {
                DeleteSeasonWithData('SIMT02');
                $this->fail('the failure must surface');
            } catch (mysqli_sql_exception $e) {
                $this->assertSame(1644, $e->getCode());
            }
            $this->assertSame($before, DBShouldThrowExceptions(), 'the exception mode is restored');
            $this->assertSame(1, (int) DBQueryToValueUncached("SELECT COUNT(*) FROM uo_series WHERE series_id=99101"), 'the series is still there');
            $this->assertSame(1, (int) DBQueryToValueUncached("SELECT COUNT(*) FROM uo_reservation WHERE id=99501"), 'the reservation is still there');
            $this->assertSame(1, (int) DBQueryToValueUncached("SELECT COUNT(*) FROM uo_season WHERE season_id='SIMT02'"));

            DBQuery("DROP TRIGGER trg_season_del");
            $this->assertTrue(DeleteSeasonWithData('SIMT02'), 'contrast: without the trigger the delete goes through');
            $this->assertSame(0, (int) DBQueryToValueUncached("SELECT COUNT(*) FROM uo_series WHERE series_id=99101"));
        } finally {
            DBQuery("DROP TRIGGER IF EXISTS trg_season_del");
            DBQuery("DELETE FROM uo_reservation WHERE id=99501");
            DBQuery("DELETE FROM uo_series WHERE series_id=99101");
            DBQuery("DELETE FROM uo_season WHERE season_id='SIMT02'");
            ClearSeasonRuntimeCache();
            $_SESSION = [];
        }
    }
}
