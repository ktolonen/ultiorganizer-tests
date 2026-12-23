<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use UltiorganizerHarness\Support\AdminHttp;
use UltiorganizerHarness\Support\LegacyApp;

final class SpiritkeeperPageTest extends TestCase
{
    use AdminHttp;

    public function testBackLinkMovesAboveTheFormAfterSaving(): void
    {
        $path = '/spiritkeeper/index.php?view=editgame&game=700&team=300';
        $headers = ['Cookie: ' . self::login()];
        $back = "href='?view=teamgames&season=HRN2026&team=300'";
        $form = "<form action='?view=editgame&game=700&team=300'";
        [, $body] = self::request($path, 'GET', $headers);
        $this->assertSame(1, substr_count($body, $back));
        $this->assertStringContainsString($form, $body);
        $this->assertGreaterThan(strpos($body, $form), strpos($body, $back));

        LegacyApp::resetRequestState();
        LegacyApp::loadLibFilesUsingProfile([], 'database_with_common');
        try {
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
            [, $body] = self::request($path, 'POST', $headers, http_build_query([
                'save' => '1', 'viscat1009' => 2, 'viscat1010' => 2, 'viscat1011' => 2, 'viscat1012' => 2, 'viscat1013' => 2,
            ]));
            $this->assertStringContainsString('mobile-notice--success', $body);
            $this->assertSame(1, substr_count($body, $back));
            $this->assertStringContainsString($form, $body);
            $this->assertLessThan(strpos($body, $form), strpos($body, $back));
            $this->assertSame('10', DBQueryToValueUncached("SELECT SUM(value) FROM uo_spirit_score WHERE game_id=700 AND team_id=301"));
        } finally {
            DBQuery("DELETE FROM uo_spirit_score WHERE game_id=700 AND team_id=301");
            LegacyApp::closeDatabaseConnection();
        }
    }
}
