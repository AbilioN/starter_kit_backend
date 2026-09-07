<?php

namespace Tests\Unit\CustomFields;

use App\Domain\CustomFields\Types\CheckboxType;
use App\Domain\CustomFields\Types\DateType;
use App\Domain\CustomFields\Types\DecimalType;
use App\Domain\CustomFields\Types\IntegerType;
use App\Domain\CustomFields\Types\SelectType;
use App\Domain\CustomFields\Types\TextareaType;
use Tests\TestCase;

/**
 * The six types that joined `text`.
 *
 * No database: a field type is a pure translation between what MySQL stores
 * and what a person or an export reads, which is exactly the half worth
 * testing on the fast gate.
 */
class FieldTypesTest extends TestCase
{
    public function test_a_textarea_refuses_to_be_filterable(): void
    {
        // MySQL will not index a MEDIUMTEXT without a prefix length (error
        // 1170) and SQLite has no equivalent, so a type that claimed otherwise
        // would pass every test here and fail in production. The refusal lives
        // in the type so the planner never gets the chance.
        $type = new TextareaType();

        $this->assertFalse($type->canFilter());
        $this->assertFalse($type->columnSpec(true)->indexable);
        $this->assertSame('mediumtext', $type->columnSpec(true)->type);
    }

    public function test_a_textarea_costs_the_row_almost_nothing(): void
    {
        // 12 bytes rather than 760, because TEXT-family columns live off-page.
        // It is what makes a dozen note fields affordable.
        $this->assertSame(12, (new TextareaType())->columnSpec(false)->declaredBytes());
    }

    public function test_a_decimal_keeps_its_precision_as_a_string(): void
    {
        // The whole point of the type. MySQL hands DECIMAL back as a string so
        // nothing rounds it; casting to float here would discard the precision
        // the column exists for, and the export path reads this value.
        $machine = (new DecimalType())->toMachineValue('1234.5678');

        $this->assertIsString($machine);
        $this->assertSame('1234.5678', $machine);
    }

    public function test_a_decimal_reads_in_the_readers_own_notation(): void
    {
        $type = new DecimalType();

        $this->assertSame('1.234,5678', $type->toText('1234.5678', 'pt'));
        $this->assertSame('1,234.5678', $type->toText('1234.5678', 'en'));
        // Trailing zeros trimmed for reading; the stored value keeps them.
        $this->assertSame('12,5', $type->toText('12.5000', 'pt'));
    }

    public function test_an_integer_groups_for_reading(): void
    {
        $type = new IntegerType();

        $this->assertSame(12000, $type->toMachineValue('12000'));
        $this->assertSame('12.000', $type->toText('12000', 'pt'));
        $this->assertSame('12,000', $type->toText('12000', 'en'));
    }

    public function test_a_date_stores_iso_and_reads_in_local_order(): void
    {
        $type = new DateType();

        $this->assertSame('2026-09-12', $type->toMachineValue('2026-09-12'));
        $this->assertSame('12/09/2026', $type->toText('2026-09-12', 'pt'));
        $this->assertSame('09/12/2026', $type->toText('2026-09-12', 'en'));
    }

    public function test_a_date_accepts_what_a_driver_may_hand_back(): void
    {
        // A cast or a driver can return a DateTimeInterface rather than the
        // string MySQL holds; both must normalise to one shape.
        $this->assertSame(
            '2026-09-12',
            (new DateType())->toMachineValue(new \DateTimeImmutable('2026-09-12 14:30:00')),
        );
    }

    public function test_an_unanswered_checkbox_is_not_a_no(): void
    {
        // The distinction the type exists to keep: NULL means nobody answered,
        // which is not the same as answering no. Collapsing them would report
        // every unfilled record as a deliberate negative.
        $type = new CheckboxType();

        $this->assertNull($type->toMachineValue(null));
        $this->assertSame('', $type->toText(null, 'pt'));

        $this->assertFalse($type->toMachineValue('0'));
        $this->assertTrue($type->toMachineValue('1'));
    }

    public function test_a_checkbox_reads_in_the_locale_it_was_given(): void
    {
        // The locale ARGUMENT, not the app's ambient one: a template rendered
        // by a queue worker for a French recipient must not pick up whatever
        // the last job left behind.
        $type = new CheckboxType();

        $this->assertSame('Sim', $type->toText('1', 'pt'));
        $this->assertSame('Yes', $type->toText('1', 'en'));
        $this->assertSame('Non', $type->toText('0', 'fr'));
    }

    public function test_a_select_stores_the_key_and_shows_the_label(): void
    {
        $type = new SelectType();
        $items = ['options' => [
            ['key' => 'salao_nobre', 'labels' => ['pt' => 'Salão Nobre', 'en' => 'Main Hall']],
        ]];

        $this->assertSame('salao_nobre', $type->toMachineValue('salao_nobre'));
        $this->assertSame('Salão Nobre', $type->toText('salao_nobre', 'pt', $items));
        $this->assertSame('Main Hall', $type->toText('salao_nobre', 'en', $items));
    }

    public function test_a_select_reads_the_options_off_the_definition_row(): void
    {
        // The shape the PROJECTOR actually sends. Every other test in this
        // class hands `toText()` a bare `items` payload, which is why they all
        // passed while production rendered a raw key on every card, in every
        // assistant answer, in all four languages: FieldTypeInterface::toText
        // specifies "the definition row", ProjectCustomFieldsUseCase sends one,
        // and SelectType's own docblock claimed otherwise.
        $row = [
            'num' => 3,
            'column' => 'cf_3',
            'type' => 'select',
            'label' => 'Salão',
            'items' => ['options' => [
                ['key' => 'salao_nobre', 'labels' => ['pt' => 'Salão Nobre', 'en' => 'Main Hall']],
            ]],
        ];

        $this->assertSame('Salão Nobre', (new SelectType())->toText('salao_nobre', 'pt', $row));
        $this->assertSame('Main Hall', (new SelectType())->toText('salao_nobre', 'en', $row));
    }

    public function test_a_select_shows_the_key_when_its_option_was_deleted(): void
    {
        // A row quietly losing its value is worse than one showing a handle
        // somebody can look up. The options list is tenant-editable, so this
        // is a normal state rather than corruption.
        $this->assertSame(
            'salao_removido',
            (new SelectType())->toText('salao_removido', 'pt', ['options' => []]),
        );
    }

    public function test_a_select_falls_back_to_any_authored_label(): void
    {
        // Showing a label in the wrong language beats showing a raw key, which
        // means nothing to anyone.
        $items = ['options' => [['key' => 'a', 'labels' => ['en' => 'Only English']]]];

        $this->assertSame('Only English', (new SelectType())->toText('a', 'pt', $items));
    }

    public function test_a_select_key_column_is_short_on_purpose(): void
    {
        // 64 not 190: a key is a handle, and the readable form lives in the
        // options list beside it, per locale.
        $spec = (new SelectType())->columnSpec(true);

        $this->assertSame('varchar', $spec->type);
        $this->assertSame(64, $spec->length);
    }
}
