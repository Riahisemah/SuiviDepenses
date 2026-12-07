<?php

declare(strict_types=1);

namespace SuiviDepenses\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use SuiviDepenses\Entity\Expense;
use SuiviDepenses\Exception\ValidationException;
use SuiviDepenses\Validator\ExpenseValidator;

/**
 * Tests unitaires du service de validation (CMP-02, RB-01 à RB-03).
 */
final class ExpenseValidatorTest extends TestCase
{
    private ExpenseValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new ExpenseValidator();
    }

    public function testValidAmountWithFrenchCommaIsNormalized(): void
    {
        self::assertSame(12.5, $this->validator->validateAmount('12,50'));
    }

    public function testAmountWithThousandSeparatorsIsAccepted(): void
    {
        self::assertSame(1234.56, $this->validator->validateAmount('1 234,56'));
    }

    public function testZeroAmountIsRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->validator->validateAmount(0);
    }

    public function testNegativeAmountIsRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->validator->validateAmount(-10.5);
    }

    public function testNonNumericAmountIsRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->validator->validateAmount('beaucoup');
    }

    public function testTodayDateIsAccepted(): void
    {
        $today = (new DateTimeImmutable('today'))->format('Y-m-d');

        self::assertSame($today, $this->validator->validateDate($today)->format('Y-m-d'));
    }

    public function testPastDateIsAccepted(): void
    {
        self::assertSame('2024-01-15', $this->validator->validateDate('2024-01-15')->format('Y-m-d'));
    }

    public function testFutureDateIsRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->validator->validateDate((new DateTimeImmutable('+1 day'))->format('Y-m-d'));
    }

    public function testInvalidDateFormatIsRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->validator->validateDate('15/01/2024');
    }

    public function testImpossibleDateIsRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->validator->validateDate('2024-02-30');
    }

    public function testKnownCategoryIsAccepted(): void
    {
        $category = Expense::CATEGORIES[0];

        self::assertSame($category, $this->validator->validateCategory($category));
    }

    public function testUnknownCategoryIsRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->validator->validateCategory('Voyages intergalactiques');
    }

    public function testEmptyLabelIsRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->validator->validateLabel('   ');
    }

    public function testTooLongLabelIsRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->validator->validateLabel(str_repeat('a', 121));
    }

    public function testCompleteValidPayloadIsAccepted(): void
    {
        $this->validator->validate([
            'amount' => '49,90',
            'date' => '2024-06-01',
            'category' => 'Alimentation',
            'label' => 'Courses',
        ]);

        self::assertTrue(true);
    }

    public function testMissingFieldsAreRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->validator->validate(['amount' => '10']);
    }
}
