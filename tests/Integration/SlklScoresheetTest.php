<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use UltiorganizerHarness\Support\LegacyApp;

final class SlklScoresheetTest extends TestCase
{
    protected function setUp(): void
    {
        LegacyApp::resetRequestState();
        LegacyApp::loadLibFilesUsingProfile(['game.functions.php'], 'database_with_common');
    }

    protected function tearDown(): void
    {
        LegacyApp::closeDatabaseConnection();
    }

    public function testRuleAAddsFortyMajorityCellsWithoutWideningThePrintedGrid(): void
    {
        require_once LegacyApp::sutRoot() . '/cust/slkl/pdfscoresheet.php';

        // Capture the cells sent to tFPDF before font encoding and compression.
        $pdf = new class extends PDF {
            public array $rows = [];
            private int $row = 0;

            public function Cell($w, $h = 0, $txt = '', $border = 0, $ln = 0, $align = '', $fill = false, $link = '')
            {
                $this->rows[$this->row][] = [$w, $txt];
            }

            public function Ln($h = null)
            {
                $this->row++;
            }
        };

        $withRatio = clone $pdf;
        $pdf->ScoreGrid();
        $withRatio->ScoreGrid(['opening' => 'F']);
        $plain = $pdf->rows;
        $mixed = $withRatio->rows;
        $this->assertCount(42, $mixed);
        $this->assertCount(6, $plain[1]);
        $this->assertSame([6, 'M/F'], $mixed[1][6]);
        $this->assertSame(100, array_sum(array_column($plain[1], 0)));
        $this->assertSame(100, array_sum(array_column($mixed[1], 0)));
        $points = array_slice($mixed, 2);
        $this->assertSame(str_repeat('FMMF', 10), implode('', array_map(static fn(array $row) => $row[7][1], $points)));
    }
}
