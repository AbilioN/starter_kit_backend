<?php

namespace Tests\Unit\DataTransfer;

use App\Application\DataTransfer\CellParser;
use App\Application\DataTransfer\InvalidCell;
use PHPUnit\Framework\TestCase;

/**
 * The cell parser is where "03/04" becomes March or April, so every
 * ambiguity it resolves is pinned here.
 */
class CellParserTest extends TestCase
{
    public function test_the_date_order_decides_what_a_slashed_date_means(): void
    {
        $this->assertSame('2026-04-03', (new CellParser(CellParser::DMY))->date('03/04/2026'));
        $this->assertSame('2026-03-04', (new CellParser(CellParser::MDY))->date('03/04/2026'));
        $this->assertSame('2026-03-04', (new CellParser(CellParser::YMD))->date('2026/03/04'));
    }

    public function test_iso_dates_ignore_the_order_because_nobody_writes_them_backwards(): void
    {
        $this->assertSame('2026-03-04', (new CellParser(CellParser::MDY))->date('2026-03-04'));
        $this->assertSame('2026-03-04', (new CellParser(CellParser::DMY))->date('2026-03-04T15:30:00'));
    }

    public function test_a_date_says_whether_it_carried_a_time(): void
    {
        $p = new CellParser(CellParser::DMY);

        $this->assertFalse($p->dateTime('15/03/2026')->hasTime);

        $withTime = $p->dateTime('15/03/2026 14:30');
        $this->assertTrue($withTime->hasTime);
        $this->assertSame('2026-03-15 14:30', $withTime->moment->format('Y-m-d H:i'));

        $this->assertSame('2026-03-15 14:05', $p->dateTime('15/03/2026 2:05 pm')->moment->format('Y-m-d H:i'));
    }

    public function test_an_excel_serial_number_is_a_date(): void
    {
        // 46085 is 2026-03-04 in Excel's 1900 system; .5 is noon.
        $this->assertSame('2026-03-04', (new CellParser)->date(46085));
        $this->assertSame('2026-03-04 12:00', (new CellParser)->dateTime(46085.5)->moment->format('Y-m-d H:i'));
    }

    public function test_impossible_dates_are_refused_not_rolled_over(): void
    {
        $this->expectException(InvalidCell::class);

        // PHP would happily read 31/02 as the 3rd of March.
        (new CellParser(CellParser::DMY))->date('31/02/2026');
    }

    public function test_the_decimal_separator_decides_what_a_number_means(): void
    {
        $this->assertSame('1234.5', (new CellParser(decimal: CellParser::COMMA))->decimal('1.234,5'));
        $this->assertSame('1234.5', (new CellParser(decimal: CellParser::DOT))->decimal('1,234.5'));
        $this->assertSame('1234.50', (new CellParser(decimal: CellParser::COMMA))->decimal('R$ 1.234,50'));
        $this->assertSame('12.5', (new CellParser(decimal: CellParser::COMMA))->decimal(12.5));
    }

    public function test_a_number_in_the_other_convention_is_refused_rather_than_misread(): void
    {
        $this->expectException(InvalidCell::class);

        (new CellParser(decimal: CellParser::COMMA))->decimal('1,234.5');
    }

    public function test_booleans_in_four_languages(): void
    {
        $p = new CellParser;

        foreach (['Sim', 'yes', 'X', 'oui', '1', 'Sí'] as $true) {
            $this->assertTrue($p->boolean($true), $true);
        }

        foreach (['Não', 'no', 'non', '0', 'nao'] as $false) {
            $this->assertFalse($p->boolean($false), $false);
        }
    }

    public function test_times_from_text_and_from_day_fractions(): void
    {
        $p = new CellParser;

        $this->assertSame('09:30', $p->time('9:30'));
        $this->assertSame('14:00', $p->time('14h00'));
        $this->assertSame('21:15', $p->time('9:15 PM'));
        $this->assertSame('12:00', $p->time(0.5));
        $this->assertSame('10:45', $p->time('1899-12-30T10:45:00'));
    }

    public function test_a_phone_number_typed_as_a_number_keeps_its_digits(): void
    {
        $this->assertSame('5511999999999', (new CellParser)->text(5511999999999.0));
    }

    public function test_blank_is_null_not_an_error(): void
    {
        $p = new CellParser;

        $this->assertNull($p->date('  '));
        $this->assertNull($p->integer(null));
        $this->assertNull($p->boolean(''));
    }
}
