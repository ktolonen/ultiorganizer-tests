<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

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

        self::assertMatchesRegularExpression(
            '/<tr><td>1\.<\/td><td>Bea Blade<\/td><td>Ari Ace<\/td><td class=.center.>1<\/td><td class=.center.>0<\/td><td class=.center.>1<\/td><\/tr>/s',
            $teamCard,
        );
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
