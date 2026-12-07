<?php

declare(strict_types=1);

namespace SuiviDepenses\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use SuiviDepenses\Entity\CatalogueCategories;
use SuiviDepenses\Exception\ValidationException;
use SuiviDepenses\Validator\RegleDepense;

/**
 * Tests unitaires de la classe métier RegleDepense (CMP-04, RB-01 à RB-03).
 */
final class RegleDepenseTest extends TestCase
{
    private RegleDepense $regle;

    protected function setUp(): void
    {
        $this->regle = new RegleDepense();
    }

    public function testValidAmountWithFrenchCommaIsNormalized(): void
    {
        self::assertSame(12.5, $this->regle->validerMontant('12,50'));
    }

    public function testAmountWithThousandSeparatorsIsAccepted(): void
    {
        self::assertSame(1234.56, $this->regle->validerMontant('1 234,56'));
    }

    public function testZeroAmountIsRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->regle->validerMontant(0);
    }

    public function testNegativeAmountIsRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->regle->validerMontant(-10.5);
    }

    public function testNonNumericAmountIsRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->regle->validerMontant('beaucoup');
    }

    public function testTodayDateIsAccepted(): void
    {
        $today = (new DateTimeImmutable('today'))->format('Y-m-d');

        self::assertSame($today, $this->regle->validerDate($today)->format('Y-m-d'));
    }

    public function testPastDateIsAccepted(): void
    {
        self::assertSame('2024-01-15', $this->regle->validerDate('2024-01-15')->format('Y-m-d'));
    }

    public function testFutureDateIsRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->regle->validerDate((new DateTimeImmutable('+1 day'))->format('Y-m-d'));
    }

    public function testInvalidDateFormatIsRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->regle->validerDate('15/01/2024');
    }

    public function testImpossibleDateIsRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->regle->validerDate('2024-02-30');
    }

    public function testKnownCategoryIsAccepted(): void
    {
        $category = CatalogueCategories::CATEGORIES[0];

        self::assertSame($category, $this->regle->validerCategorie($category));
    }

    public function testUnknownCategoryIsRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->regle->validerCategorie('Voyages intergalactiques');
    }

    public function testEmptyLabelIsRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->regle->validerLibelle('   ');
    }

    public function testTooLongLabelIsRejected(): void
    {
        $this->expectException(ValidationException::class);
        $this->regle->validerLibelle(str_repeat('a', 121));
    }

    public function testCompleteValidPayloadIsAccepted(): void
    {
        $this->regle->valider([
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
        $this->regle->valider(['amount' => '10']);
    }
}
