<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use UltiorganizerHarness\Support\LegacyApp;

final class ScoringPairsPageTest extends TestCase
{
    public function testStatisticsAndTeamCardExposeScoringPairsNavigationAndUnprofiledPair(): void
    {
        $statistics = self::getPage('view=statistics&list=playerpairsall');
        $this->assertStringContainsString('view=statistics&amp;list=playerpairsall', $statistics);

        $teamCard = self::getPage('view=teamcard&team=300');
        $this->assertStringContainsString('&#8594;', $teamCard);
        $this->assertStringContainsString('Ari Ace', $teamCard);
        $this->assertStringContainsString('Bea Blade', $teamCard);
        $this->assertStringNotContainsString('view=playercard&amp;profile=800', $teamCard);
        $this->assertStringNotContainsString('view=playercard&amp;profile=801', $teamCard);

        LegacyApp::loadLibFilesUsingProfile([], 'pool_stack');
        $games = self::sharedGamesCell($teamCard);
        self::assertStringContainsString(
            "<tr><td>1.</td><td>Bea Blade</td><td>Ari Ace</td>$games"
                . "<td class='center'>1</td><td class='center'>0</td><td class='center'>1</td></tr>",
            $teamCard,
        );
    }

    public function testArchivedRankingsPopulateClubAndStatisticsPages(): void
    {
        LegacyApp::resetRequestState();
        LegacyApp::loadLibFilesUsingProfile(['user.functions.php', 'game.functions.php'], 'pool_stack');
        $GLOBALS['serverConf'] = GetSimpleServerConf();
        $_SESSION['userproperties']['userrole']['superadmin'] = true;
        try {
            DBQuery("INSERT INTO uo_club (club_id, name) VALUES (910, 'Heat Club'), (911, 'Other Club')");
            DBQuery("UPDATE uo_team SET club=team_id+610 WHERE team_id IN (300,301)");
            DBQuery("INSERT INTO uo_player_profile (profile_id, firstname, lastname)
                VALUES (910, 'Ari', 'Ace'), (911, 'Bea', 'Blade'), (912, 'Timo', 'Twist'), (913, 'Other', 'Player')");
            DBQuery("UPDATE uo_player SET profile_id=player_id+110 WHERE player_id BETWEEN 800 AND 803");
            CalcPlayerStats('HRN2026');
            self::flushCaches();

            $url = 'view=clubcard&club=910&list=';
            $pairs = self::getPage($url . 'playerpairsall');
            self::assertStringContainsString('profile=911', $pairs);
            self::assertStringContainsString('profile=910', $pairs);
            $games = self::sharedGamesCell($pairs);
            self::assertStringContainsString(
                "Harness Invitational 2026 / Helsinki Heat</td>$games<td class='center'>1</td><td class='center'>0</td><td class='center'>1</td>",
                $pairs,
            );
            self::assertStringNotContainsString('profile=912', $pairs);
            $other = self::getPage('view=clubcard&club=911&list=playerpairsall');
            self::assertStringContainsString('profile=912', $other);
            $games = self::sharedGamesCell($other);
            self::assertStringContainsString(
                "Tampere Tempest</td>$games<td class='center'>1</td><td class='center'>1</td><td class='center'>2</td>",
                $other,
            );
            $leaders = self::getPage($url . 'playerscoresall');
            self::assertStringContainsString('profile=910', $leaders);
            self::assertStringNotContainsString('profile=912', $leaders);

            $statistics = self::getPage('view=statistics&list=playerpairsall');
            preg_match_all("~<table class='statistics-table'.*?</table>~s", $statistics, $tables);
            self::assertCount(2, $tables[0]); // Overall and the fixture's single event/division type.
            foreach ($tables[0] as $table) {
                self::assertStringContainsString("<th class='center'>GP</th><th class='center'>A &#8594; B</th>", $table);
                self::assertStringContainsString(
                    "Tampere Tempest</td><td class='center'>1</td><td class='center'>1</td>"
                        . "<td class='center'>1</td><td class='center'>2</td></tr>",
                    $table,
                );
            }

            DBQuery("UPDATE uo_season SET iscurrent=0 WHERE season_id='HRN2026'");
            DBQuery("UPDATE uo_player_stats SET games=5 WHERE player_id=800");
            self::flushCaches();
            $history = self::getPage($url . 'playerpairsall');
            self::assertSame(self::pairTable($pairs), self::pairTable($history));

            $marathon = self::getPage('view=statistics&list=marathon');
            self::assertStringContainsString('view=statistics&amp;list=marathon', $marathon);
            preg_match_all("~<table class='statistics-table'.*?</table>~s", $marathon, $tables);
            self::assertCount(2, $tables[0]);
            foreach ($tables[0] as $table) {
                self::assertStringContainsString("<th class='center'>GP</th>", $table);
                self::assertStringContainsString(
                    "<tr><td>1.</td><td class='left'><a href='?view=playercard&amp;profile=910'>Ari Ace</a></td>"
                        . "<td class='left'>Harness Invitational 2026 / Helsinki Heat</td>"
                        . "<td class='left'>Harness Invitational 2026 / Helsinki Heat</td><td class='center'>5</td></tr>",
                    $table,
                );
            }
        } finally {
            DBQuery("UPDATE uo_season SET iscurrent=1 WHERE season_id='HRN2026'");
            DBQuery("DELETE FROM uo_player_stats WHERE player_id BETWEEN 800 AND 803");
            DBQuery("UPDATE uo_player SET profile_id=NULL WHERE player_id BETWEEN 800 AND 803");
            DBQuery("DELETE FROM uo_player_profile WHERE profile_id BETWEEN 910 AND 913");
            DBQuery("UPDATE uo_team SET club=NULL WHERE team_id IN (300,301)");
            DBQuery("DELETE FROM uo_club WHERE club_id IN (910,911)");
            unset($_SESSION['userproperties']);
            self::flushCaches();
            LegacyApp::closeDatabaseConnection();
        }
    }

    private static function sharedGamesCell(string $html): string
    {
        if (!function_exists('ScoringPairSharedGamesSql')) {
            return '';
        }

        self::assertStringContainsString(
            "<th class='center'>GP</th><th class='center'>A &#8594; B</th>",
            self::pairTable($html),
        );
        return "<td class='center'>1</td>";
    }

    private static function pairTable(string $html): string
    {
        self::assertSame(1, preg_match("~<table class='statistics-table'.*?</table>~s", $html, $matches));
        return $matches[0];
    }

    private static function flushCaches(): void
    {
        foreach (['db_query_value', 'db_query_array', 'db_query_row', 'db_query_rowcount'] as $ns) {
            CacheForgetPersistent($ns);
            CacheForgetNamespace($ns);
        }
    }

    private static function getPage(string $query): string
    {
        $baseUrl = getenv('UO_BASE_URL') ?: 'http://127.0.0.1';
        $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 20]]);
        $body = file_get_contents($baseUrl . '/index.php?' . $query, false, $context);
        self::assertStringContainsString(' 200 ', $http_response_header[0] ?? '');
        self::assertIsString($body);
        return $body;
    }
}
