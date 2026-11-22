<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use UltiorganizerHarness\Support\LegacyApp;

/**
 * Page-level guards added to the admin and result pages:
 *
 * - admin/addreservation.php refuses a reservation that does not end after it starts.
 * - admin/reservations.php saves the transfer-time matrix posted as one packed
 *   `movetimes` field, and refuses (with a warning) an incomplete one.
 * - admin/seasonmoves.php warns when a deleted move's scheduling name is still used by a game.
 * - admin/seasonstandings.php does not confirm moves into a swiss round.
 * - user/addresult.php warns when a playoff game is saved as a draw.
 * - admin/addseasonteams.php and admin/addseasonpools.php open from a division alone.
 *
 * Assertions use DB state and the page's `class='warning'` markup, never
 * translated text, because `config-overrides` renders in fi_FI.
 */
final class AdminWorkflowGuardsTest extends TestCase
{
    private const SWISS_POOL = 9210;
    private const TARGET_POOL = 9211;

    private string $cookie = '';

    protected function setUp(): void
    {
        LegacyApp::resetRequestState();
        LegacyApp::loadLibFilesUsingProfile([], 'database_with_common');
        self::flushQueryCaches();
        $this->cookie = self::login();
    }

    protected function tearDown(): void
    {
        DBQuery("DELETE FROM uo_reservation WHERE fieldname='99'");
        DBQuery("DELETE FROM uo_movingtime WHERE season='HRN2026'");
        DBQuery("UPDATE uo_game SET scheduling_name_home=NULL, scheduling_name_visitor=NULL WHERE game_id IN (700, 701)");
        DBQuery("DELETE FROM uo_moveteams WHERE frompool=200 OR topool IN (" . self::SWISS_POOL . ", " . self::TARGET_POOL . ")");
        DBQuery("DELETE FROM uo_scheduling_name WHERE name IN ('Winner of Used', 'Pending Swiss', 'Pending Plain')");
        DBQuery("DELETE FROM uo_team_pool WHERE pool IN (" . self::SWISS_POOL . ", " . self::TARGET_POOL . ")");
        DBQuery("DELETE FROM uo_pool WHERE pool_id IN (" . self::SWISS_POOL . ", " . self::TARGET_POOL . ")");
        DBQuery("UPDATE uo_pool SET type=1 WHERE pool_id=200");
        DBQuery("UPDATE uo_game SET homescore=15, visitorscore=11 WHERE game_id=700");
        self::flushQueryCaches();
        LegacyApp::closeDatabaseConnection();
    }

    // --- addreservation ---

    public function testReservationEndingBeforeItStartsIsRefused(): void
    {
        [, $body] = $this->post('/index.php?view=admin/addreservation&season=HRN2026', self::reservationInput('11:00', '10:00'));

        $this->assertSame(0, self::reservationCount());
        $this->assertStringContainsString("class='warning'", $body);
    }

    public function testReservationEndingWhenItStartsIsRefused(): void
    {
        $this->post('/index.php?view=admin/addreservation&season=HRN2026', self::reservationInput('10:00', '10:00'));

        $this->assertSame(0, self::reservationCount());
    }

    public function testReservationEndingAfterItStartsIsSaved(): void
    {
        [, $body] = $this->post('/index.php?view=admin/addreservation&season=HRN2026', self::reservationInput('10:00', '11:30'));

        $this->assertSame(1, self::reservationCount());
        $this->assertStringNotContainsString("class='warning'", $body);
    }

    // --- transfer times ---

    public function testPackedTransferTimeMatrixIsSaved(): void
    {
        $this->post('/index.php?view=admin/reservations&season=HRN2026&group=all', self::movetimesInput('0,7;3,0'));

        $this->assertSame([[400, '1', 400, '2', 7], [400, '2', 400, '1', 3]], self::movingTimes());
    }

    public function testUnpackedTransferTimeMatrixIsStillAccepted(): void
    {
        $input = self::movetimesInput('') + ['move' => [[0, 4], [5, 0]]];
        $this->post('/index.php?view=admin/reservations&season=HRN2026&group=all', $input);

        $this->assertSame([[400, '1', 400, '2', 4], [400, '2', 400, '1', 5]], self::movingTimes());
    }

    public function testIncompleteTransferTimeMatrixIsNotSavedAndWarns(): void
    {
        [, $before] = $this->post('/index.php?view=admin/reservations&season=HRN2026&group=all', ['search' => '1']);
        [, $body] = $this->post('/index.php?view=admin/reservations&season=HRN2026&group=all', self::movetimesInput('0,7'));

        $this->assertSame([], self::movingTimes());
        $this->assertGreaterThan(substr_count($before, "class='warning'"), substr_count($body, "class='warning'"));
    }

    // --- seasonmoves ---

    public function testDeletingAMoveWhoseNameGamesStillUseWarnsWithThatName(): void
    {
        $this->createPool(self::TARGET_POOL, 1, 0);
        $schedulingId = $this->addMove(200, 1, self::TARGET_POOL, 'Winner of Used');
        DBQuery("UPDATE uo_game SET scheduling_name_home=$schedulingId WHERE game_id=701");
        self::flushQueryCaches();

        [, $body] = $this->post(
            '/index.php?view=admin/seasonmoves&season=HRN2026',
            ['remove_x' => '1', 'hiddenDeleteId' => '200:1:' . self::TARGET_POOL],
        );

        $this->assertSame(0, (int) DBQueryToValueUncached("SELECT COUNT(*) FROM uo_moveteams WHERE frompool=200 AND fromplacing=1"));
        $this->assertMatchesRegularExpression("/<p class='warning'>[^<]*Winner of Used[^<]*<\\/p>/", $body);
    }

    public function testDeletingAMoveNoGameUsesDoesNotWarnAboutItsName(): void
    {
        $this->createPool(self::TARGET_POOL, 1, 0);
        $this->addMove(200, 1, self::TARGET_POOL, 'Winner of Used');

        [, $body] = $this->post(
            '/index.php?view=admin/seasonmoves&season=HRN2026',
            ['remove_x' => '1', 'hiddenDeleteId' => '200:1:' . self::TARGET_POOL],
        );

        $this->assertSame(0, (int) DBQueryToValueUncached("SELECT COUNT(*) FROM uo_moveteams WHERE frompool=200 AND fromplacing=1"));
        $this->assertStringNotContainsString('Winner of Used', $body);
    }

    // --- seasonstandings: confirming moves ---

    public function testConfirmMovesIsRefusedForASwissRoundButRunsForAPlainPool(): void
    {
        $this->createPool(self::SWISS_POOL, 3, 1);
        $this->createPool(self::TARGET_POOL, 1, 0);
        $this->addMove(200, 1, self::SWISS_POOL, 'Pending Swiss');
        $this->addMove(200, 2, self::TARGET_POOL, 'Pending Plain');
        $moved = static fn(int $pool): int => (int) DBQueryToValueUncached("SELECT COUNT(*) FROM uo_moveteams WHERE topool=$pool AND ismoved=1");

        // The confirm button posts the receiving pool. Contrast: the plain pool executes its move.
        $this->post('/index.php?view=admin/seasonstandings&season=HRN2026&series=100', ['confirmMoves' => '1', 'PoolId' => (string) self::SWISS_POOL]);
        $this->assertSame(0, $moved(self::SWISS_POOL), 'the swiss round is paired on Manage moves');
        $this->post('/index.php?view=admin/seasonstandings&season=HRN2026&series=100', ['confirmMoves' => '1', 'PoolId' => (string) self::TARGET_POOL]);
        $this->assertSame(1, $moved(self::TARGET_POOL), 'the plain pool receives its team');
    }

    // --- addresult: draw in a playoff ---

    public function testDrawInAPlayoffPoolWarnsButRoundRobinDoesNot(): void
    {
        [, $roundRobin] = $this->post('/index.php?view=user/addresult&game=700', ['save' => '1', 'home' => '9', 'away' => '9']);
        $this->assertSame(9, (int) DBQueryToValueUncached("SELECT homescore FROM uo_game WHERE game_id=700"));
        $baseline = substr_count($roundRobin, "class='warning'");

        DBQuery("UPDATE uo_pool SET type=2 WHERE pool_id=200");
        self::flushQueryCaches();
        [, $playoff] = $this->post('/index.php?view=user/addresult&game=700', ['save' => '1', 'home' => '9', 'away' => '9']);
        $this->assertSame($baseline + 1, substr_count($playoff, "class='warning'"));

        // A decided playoff game does not warn.
        [, $decided] = $this->post('/index.php?view=user/addresult&game=700', ['save' => '1', 'home' => '10', 'away' => '9']);
        $this->assertSame($baseline, substr_count($decided, "class='warning'"));
    }

    // --- poolmoves ---

    public function testPoolMovesDeleteWarnsWithTheNameGamesStillUseInBothPoolLayouts(): void
    {
        $this->createPool(self::TARGET_POOL, 1, 0);
        // Pool type 1 posts "from:placing"; the other layouts post "from,placing" pairs joined by ":".
        foreach ([[1, '200:1'], [2, '200,1']] as [$type, $id]) {
            DBQuery("UPDATE uo_pool SET type=$type WHERE pool_id=200");
            $schedulingId = $this->addMove(200, 1, self::TARGET_POOL, 'Winner of Used');
            DBQuery("UPDATE uo_game SET scheduling_name_home=$schedulingId WHERE game_id=701");
            self::flushQueryCaches();

            [, $body] = $this->post(
                '/index.php?view=admin/poolmoves&season=HRN2026&series=100&pool=200',
                ['remove_x' => '1', 'hiddenDeleteId' => $id, 'backurl' => ''],
            );

            $this->assertSame(0, (int) DBQueryToValueUncached("SELECT COUNT(*) FROM uo_moveteams WHERE frompool=200 AND fromplacing=1"), "type $type");
            $this->assertMatchesRegularExpression("/<p class='warning'>[^<]*Winner of Used[^<]*<\\/p>/", $body, "type $type");

            // Contrast: once no game uses the name, deleting a move does not warn about it.
            DBQuery("UPDATE uo_game SET scheduling_name_home=NULL WHERE game_id=701");
            $this->addMove(200, 1, self::TARGET_POOL, 'Winner of Used');
            [, $body] = $this->post(
                '/index.php?view=admin/poolmoves&season=HRN2026&series=100&pool=200',
                ['remove_x' => '1', 'hiddenDeleteId' => $id, 'backurl' => ''],
            );
            $this->assertSame(0, (int) DBQueryToValueUncached("SELECT COUNT(*) FROM uo_moveteams WHERE frompool=200 AND fromplacing=1"), "type $type");
            $this->assertStringNotContainsString('Winner of Used', $body, "type $type");
            DBQuery("DELETE FROM uo_scheduling_name WHERE name='Winner of Used'");
        }
    }

    // --- add forms from a division ---

    public function testAddTeamAndAddPoolFormsOpenFromADivision(): void
    {
        [$status, $body] = self::request('/index.php?view=admin/addseasonteams&series=100', 'GET', ['Cookie: ' . $this->cookie]);
        $this->assertStringContainsString(' 200 ', $status);
        $this->assertStringContainsString("name='name'", $body);

        [$status, $body] = self::request('/index.php?view=admin/addseasonpools&series=100', 'GET', ['Cookie: ' . $this->cookie]);
        $this->assertStringContainsString(' 200 ', $status);
        $this->assertStringContainsString("name='name'", $body);
    }

    public function testAddFormsRedirectWhenTheDivisionIsUnknown(): void
    {
        foreach (['addseasonteams', 'addseasonpools'] as $page) {
            [$status, , $headers] = self::request("/index.php?view=admin/$page&series=999999", 'GET', ['Cookie: ' . $this->cookie]);
            $this->assertStringContainsString(' 302 ', $status, $page);
            $this->assertStringContainsString('view=admin/seasons', implode("\n", $headers), $page);
        }
    }

    // --- helpers ---

    /** @return array<string, string> */
    private static function reservationInput(string $start, string $end): array
    {
        return [
            'save' => '1', 'id' => '0', 'location' => '400', 'locationName' => 'Harness Field Complex',
            'fieldname' => '99', 'reservationgroup' => 'Guard Group', 'date' => '05.06.2026',
            'starttime' => $start, 'endtime' => $end, 'resseason' => 'HRN2026',
        ];
    }

    private static function reservationCount(): int
    {
        return (int) DBQueryToValueUncached("SELECT COUNT(*) FROM uo_reservation WHERE fieldname='99'");
    }

    /** @return array<string, mixed> */
    private static function movetimesInput(string $packed): array
    {
        return [
            'change_times' => '1',
            'loc' => ['400', '400'],
            'field' => ['1', '2'],
            'movetimes' => $packed,
        ];
    }

    /** @return list<array{0: int, 1: string, 2: int, 3: string, 4: int}> */
    private static function movingTimes(): array
    {
        $rows = [];
        foreach (DBQueryToArray("SELECT fromlocation, fromfield, tolocation, tofield, time FROM uo_movingtime WHERE season='HRN2026' ORDER BY fromfield, tofield") as $row) {
            $rows[] = [(int) $row['fromlocation'], (string) $row['fromfield'], (int) $row['tolocation'], (string) $row['tofield'], (int) $row['time']];
        }
        // Self-moves (same field to same field) are stored too; only the cross-field rows matter here.
        return array_values(array_filter($rows, static fn(array $r): bool => $r[1] !== $r[3]));
    }

    private function createPool(int $poolId, int $type, int $continuing): void
    {
        DBQuery(sprintf(
            "INSERT INTO uo_pool (pool_id, name, ordering, visible, continuingpool, placementpool, teams, mvgames,
                timeoutlen, halftime, winningscore, played, timeouts, timeoutsper, timeoutsovertime, timeoutstimecap,
                betweenpointslen, series, type, color, forfeitscore, forfeitagainst, drawsallowed)
             SELECT %d, 'Guard Pool %d', '5', visible, %d, placementpool, teams, mvgames,
                timeoutlen, halftime, winningscore, 0, timeouts, timeoutsper, timeoutsovertime, timeoutstimecap,
                betweenpointslen, series, %d, color, forfeitscore, forfeitagainst, drawsallowed
             FROM uo_pool WHERE pool_id=200",
            $poolId,
            $poolId,
            $continuing,
            $type,
        ));
        self::flushQueryCaches();
    }

    private function addMove(int $fromPool, int $fromPlacing, int $toPool, string $name): int
    {
        DBQuery(sprintf("INSERT INTO uo_scheduling_name (name) VALUES ('%s')", DBEscapeString($name)));
        $schedulingId = (int) DBQueryToValueUncached("SELECT LAST_INSERT_ID()");
        DBQuery(sprintf(
            "INSERT INTO uo_moveteams (frompool, fromplacing, topool, torank, ismoved, scheduling_id) VALUES (%d, %d, %d, %d, 0, %d)",
            $fromPool,
            $fromPlacing,
            $toPool,
            $fromPlacing,
            $schedulingId,
        ));
        self::flushQueryCaches();
        return $schedulingId;
    }

    /** @return array{0: string, 1: string} */
    private function post(string $path, array $fields): array
    {
        self::flushQueryCaches();
        [$status, $body] = self::request(
            $path,
            'POST',
            ['Cookie: ' . $this->cookie, 'Content-Type: application/x-www-form-urlencoded'],
            http_build_query($fields),
        );
        self::flushQueryCaches();
        return [$status, $body];
    }

    private static function flushQueryCaches(): void
    {
        foreach (['db_query_value', 'db_query_array', 'db_query_row', 'db_query_rowcount', 'pool_info', 'pool_moved_placings'] as $ns) {
            CacheForgetPersistent($ns);
            CacheForgetNamespace($ns);
        }
    }

    private static function login(): string
    {
        [$status, , $headers] = self::request(
            '/index.php?view=frontpage',
            'POST',
            ['Content-Type: application/x-www-form-urlencoded'],
            http_build_query(['myusername' => 'admin', 'mypassword' => 'harness-admin']),
        );
        $cookies = [];
        foreach ($headers as $header) {
            if (preg_match('/^Set-Cookie:\s*([^=;]+)=([^;]*)/i', $header, $m)) {
                $cookies[$m[1]] = $m[1] . '=' . $m[2];
            }
        }
        self::assertNotEmpty($cookies, 'login set no cookie: ' . $status);
        return implode('; ', $cookies);
    }

    /** @return array{0: string, 1: string, 2: array<int, string>} */
    private static function request(string $path, string $method, array $headers, string $content = ''): array
    {
        $baseUrl = getenv('UO_BASE_URL') ?: 'http://127.0.0.1';
        $context = stream_context_create([
            'http' => [
                'method' => $method,
                'header' => implode("\r\n", $headers),
                'content' => $content,
                'ignore_errors' => true,
                'follow_location' => 0,
                'timeout' => 20,
            ],
        ]);
        $body = file_get_contents($baseUrl . $path, false, $context);
        $responseHeaders = $http_response_header ?? [];
        return [$responseHeaders[0] ?? '', (string) $body, $responseHeaders];
    }
}
