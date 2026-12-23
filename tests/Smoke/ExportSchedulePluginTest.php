<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use UltiorganizerHarness\Support\AdminHttp;
use UltiorganizerHarness\Support\LegacyApp;

final class ExportSchedulePluginTest extends TestCase
{
    use AdminHttp;

    private const URL = '/index.php?view=plugins/export_schedule';

    protected function setUp(): void
    {
        if (!is_file(LegacyApp::sutRoot() . '/plugins/export_schedule.php')) {
            $this->markTestSkipped('The SUT does not include the schedule export plugin.');
        }
    }

    public function testScheduleUsesThePoolDurationUnlessTheGameOverridesIt(): void
    {
        LegacyApp::resetRequestState();
        LegacyApp::loadLibFilesUsingProfile([], 'database_with_common');
        try {
            DBQuery("UPDATE uo_pool SET timeslot=75 WHERE pool_id=200");
            DBQuery("UPDATE uo_game SET timeslot=60 WHERE game_id=701");
            $url = self::URL . '&export=1&season=HRN2026';
            [$status] = self::request($url, 'GET', []);
            $this->assertStringContainsString(' 302 ', $status);

            [$status, $body] = self::request($url, 'GET', ['Cookie: ' . self::login()]);
            $this->assertStringContainsString(' 200 ', $status);
            $data = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
            $this->assertEquals([700 => 75, 701 => 60], array_column($data['games'], 'effectiveTimeslot', 'game_id'));
        } finally {
            DBQuery("UPDATE uo_game SET timeslot=NULL WHERE game_id=701");
            DBQuery("UPDATE uo_pool SET timeslot=NULL WHERE pool_id=200");
            LegacyApp::closeDatabaseConnection();
        }
    }

    public function testAdminDownloadsTheSelectedEventWithSeededPoolsAndFixtures(): void
    {
        $headers = ['Cookie: ' . self::login()];
        [, $form] = self::request(self::URL, 'GET', $headers);
        $this->assertStringContainsString("<option value='HRN2026'>Harness Invitational 2026</option>", $form);

        [$status, $body, $response] = self::request(self::URL . '&export=1&season=HRN2026', 'GET', $headers);
        $this->assertStringContainsString(' 200 ', $status);
        $this->assertContains('Content-Type: application/json; charset=UTF-8', $response);
        $this->assertContains('Content-Disposition: attachment; filename="schedule-data.json"', $response);
        $data = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
        $this->assertSame(1, $data['version']);
        $this->assertSame('HRN2026', $data['event']['season_id']);
        $this->assertEquals([500, 501], array_column($data['reservations'], 'id'));
        $this->assertEquals([100], array_column($data['divisions'], 'series_id'));
        $division = $data['divisions'][0];
        $this->assertSame(['Helsinki Heat', 'Tampere Tempest'], array_column($division['teams'], 'name'));
        $this->assertEquals([200], array_column($division['pools'], 'pool_id'));
        $this->assertEquals([300, 301], array_column($division['pools'][0]['entries'], 'team_id'));

        $games = array_column($data['games'], null, 'game_id');
        $this->assertEquals([700, 701], array_keys($games));
        $this->assertEquals(200, $games[700]['pool']);
        $this->assertSame('Round 1', $games[700]['gameName']);
        $this->assertEquals([15, 11], [$games[700]['homescore'], $games[700]['visitorscore']]);
        $this->assertEquals(501, $games[701]['reservation']);
        $this->assertNull($games[701]['homescore']);

        [$status, $body] = self::request(self::URL . '&export=1&season=UNKNOWN', 'GET', $headers);
        $this->assertStringContainsString(' 404 ', $status);
        $this->assertSame('Event not found', $body);
    }
}
