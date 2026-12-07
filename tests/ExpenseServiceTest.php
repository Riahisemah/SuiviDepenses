<?php

declare(strict_types=1);

namespace SuiviDepenses\Tests;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use SuiviDepenses\Entity\CatalogueCategories;
use SuiviDepenses\Entity\Expense;
use SuiviDepenses\Exception\ExpenseNotFoundException;
use SuiviDepenses\Exception\StorageException;
use SuiviDepenses\Exception\ValidationException;
use SuiviDepenses\Repository\ExpenseRepository;
use SuiviDepenses\Service\ExpenseService;
use SuiviDepenses\Validator\RegleDepense;

/**
 * Tests unitaires du service applicatif et du référentiel local.
 *
 * Couvre l'ajout, la modification, la suppression, le recalcul des totaux
 * (RB-04) ainsi que le filtrage et les séries du graphique (US-01 à US-03).
 */
final class ExpenseServiceTest extends TestCase
{
    private string $filePath;

    protected function setUp(): void
    {
        $this->filePath = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'suividepenses_test_'
            . bin2hex(random_bytes(8))
            . '.json';
    }

    protected function tearDown(): void
    {
        if (is_file($this->filePath)) {
            unlink($this->filePath);
        }
    }

    public function testAddExpensePersistsAndReturnsExpense(): void
    {
        $service = $this->createService();
        $expense = $service->addExpense($this->expenseData('2024-03-10', 42.5));

        self::assertInstanceOf(Expense::class, $expense);
        self::assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $expense->getId()
        );
        self::assertFileExists($this->filePath);
        self::assertCount(1, $service->getExpenses());
    }

    public function testAddExpenseWithInvalidAmountIsRejectedAndNothingIsStored(): void
    {
        $service = $this->createService();

        try {
            $service->addExpense($this->expenseData('2024-03-10', 0));
            self::fail('Un montant nul aurait dû être rejeté.');
        } catch (ValidationException) {
            // Comportement attendu.
        }

        self::assertCount(0, $service->getExpenses());
    }

    public function testAddExpenseWithFutureDateIsRejected(): void
    {
        $service = $this->createService();

        $this->expectException(ValidationException::class);

        $service->addExpense($this->expenseData(
            (new DateTimeImmutable('+1 day'))->format('Y-m-d'),
            10.0
        ));
    }

    public function testUpdateExpenseChangesValues(): void
    {
        $service = $this->createService();
        $expense = $service->addExpense($this->expenseData('2024-03-10', 25.0));

        $updated = $service->updateExpense($expense->getId(), [
            'amount' => '30,25',
            'date' => '2024-03-11',
            'category' => 'Transport',
            'label' => 'Plein de carburant',
        ]);

        self::assertSame($expense->getId(), $updated->getId());
        self::assertEqualsWithDelta(30.25, $updated->getAmount(), 0.0001);
        self::assertSame('2024-03-11', $updated->getDate()->format('Y-m-d'));
        self::assertSame('Transport', $updated->getCategory());
        self::assertSame('Plein de carburant', $updated->getLabel());

        $reloaded = $service->getExpenses();
        self::assertCount(1, $reloaded);
        self::assertSame('Plein de carburant', $reloaded[0]->getLabel());
    }

    public function testUpdateUnknownExpenseThrows(): void
    {
        $service = $this->createService();

        $this->expectException(ExpenseNotFoundException::class);

        $service->updateExpense('00000000-0000-4000-8000-000000000000', $this->expenseData('2024-03-10', 10.0));
    }

    public function testDeleteExpenseRemovesItAndRecalculatesTotal(): void
    {
        $service = $this->createService();
        $first = $service->addExpense($this->expenseData('2024-01-10', 40.0));
        $service->addExpense($this->expenseData('2024-01-15', 10.0));

        self::assertEqualsWithDelta(50.0, $service->getTotalByMonth('2024-01'), 0.0001);

        $service->deleteExpense($first->getId());

        self::assertCount(1, $service->getExpenses());
        self::assertEqualsWithDelta(10.0, $service->getTotalByMonth('2024-01'), 0.0001);
    }

    public function testDeleteUnknownExpenseThrows(): void
    {
        $service = $this->createService();

        $this->expectException(ExpenseNotFoundException::class);

        $service->deleteExpense('00000000-0000-4000-8000-000000000000');
    }

    public function testGetTotalByMonthOnlySumsMatchingMonth(): void
    {
        $service = $this->createService();
        $service->addExpense($this->expenseData('2024-01-10', 40.0));
        $service->addExpense($this->expenseData('2024-01-31', 10.5));
        $service->addExpense($this->expenseData('2024-02-05', 99.0));

        self::assertEqualsWithDelta(50.5, $service->getTotalByMonth('2024-01'), 0.0001);
        self::assertEqualsWithDelta(99.0, $service->getTotalByMonth('2024-02'), 0.0001);
        self::assertEqualsWithDelta(0.0, $service->getTotalByMonth('2024-03'), 0.0001);
    }

    public function testGetTotalByCategoryGroupsAmounts(): void
    {
        $service = $this->createService();
        $service->addExpense($this->expenseData('2024-01-05', 30.0, 'Alimentation'));
        $service->addExpense($this->expenseData('2024-01-06', 20.0, 'Transport'));
        $service->addExpense($this->expenseData('2024-01-07', 5.0, 'Alimentation'));

        $totals = $service->getTotalByCategory('2024-01');

        self::assertCount(count(CatalogueCategories::CATEGORIES), $totals);
        self::assertEqualsWithDelta(35.0, $totals['Alimentation'], 0.0001);
        self::assertEqualsWithDelta(20.0, $totals['Transport'], 0.0001);
        self::assertEqualsWithDelta(0.0, $totals['Logement'], 0.0001);
    }

    public function testGetExpensesFiltersByMonthAndCategory(): void
    {
        $service = $this->createService();
        $service->addExpense($this->expenseData('2024-01-05', 30.0, 'Alimentation'));
        $service->addExpense($this->expenseData('2024-01-06', 20.0, 'Transport'));
        $service->addExpense($this->expenseData('2024-02-07', 15.0, 'Alimentation'));

        self::assertCount(2, $service->getExpenses(['month' => '2024-01']));

        $januaryFood = $service->getExpenses(['month' => '2024-01', 'category' => 'Alimentation']);
        self::assertCount(1, $januaryFood);
        self::assertSame('Alimentation', $januaryFood[0]->getCategory());

        self::assertCount(1, $service->getExpenses(['category' => 'Transport']));
    }

    public function testGetExpensesRejectsInvalidMonth(): void
    {
        $service = $this->createService();

        $this->expectException(ValidationException::class);

        $service->getExpenses(['month' => '2024-13']);
    }

    public function testGetExpensesRejectsInvalidCategory(): void
    {
        $service = $this->createService();

        $this->expectException(ValidationException::class);

        $service->getExpenses(['category' => 'Inconnue']);
    }

    public function testGetMonthlyTotalsReturnsChronologicalMonths(): void
    {
        $service = $this->createService();
        $currentMonth = new DateTimeImmutable('first day of this month');
        $previousMonth = $currentMonth->modify('-1 month');

        $service->addExpense($this->expenseData($currentMonth->format('Y-m-d'), 60.0));
        $service->addExpense($this->expenseData($previousMonth->format('Y-m-d'), 25.0));

        $totals = $service->getMonthlyTotals(6);
        $keys = array_keys($totals);

        self::assertCount(6, $totals);
        self::assertSame($previousMonth->format('Y-m'), $keys[4]);
        self::assertSame($currentMonth->format('Y-m'), $keys[5]);
        self::assertEqualsWithDelta(25.0, $totals[$previousMonth->format('Y-m')], 0.0001);
        self::assertEqualsWithDelta(60.0, $totals[$currentMonth->format('Y-m')], 0.0001);
    }

    public function testGetTotalByMonthRejectsInvalidFormat(): void
    {
        $service = $this->createService();

        $this->expectException(ValidationException::class);

        $service->getTotalByMonth('01-2024');
    }

    public function testTotalsAreRecalculatedAfterEachModification(): void
    {
        $service = $this->createService();
        $first = $service->addExpense($this->expenseData('2024-01-10', 50.0));
        $service->addExpense($this->expenseData('2024-01-20', 25.0));

        self::assertEqualsWithDelta(75.0, $service->getTotalByMonth('2024-01'), 0.0001);

        $service->updateExpense($first->getId(), [
            'amount' => 10.0,
            'date' => '2024-01-10',
            'category' => 'Alimentation',
            'label' => 'Correction',
        ]);

        self::assertEqualsWithDelta(35.0, $service->getTotalByMonth('2024-01'), 0.0001);
    }

    public function testExpensesArePersistedAcrossRepositoryInstances(): void
    {
        $this->createService()->addExpense($this->expenseData('2024-05-01', 19.99));

        $otherService = $this->createService();

        self::assertCount(1, $otherService->getExpenses());
        self::assertEqualsWithDelta(19.99, $otherService->getTotalByMonth('2024-05'), 0.0001);
    }

    public function testCorruptedStorageThrowsStorageException(): void
    {
        file_put_contents($this->filePath, '{ceci nest pas du json');

        $service = $this->createService();

        $this->expectException(StorageException::class);

        $service->getExpenses();
    }

    /**
     * Construit un service isolé sur le fichier temporaire du test.
     */
    private function createService(): ExpenseService
    {
        return new ExpenseService(
            new ExpenseRepository($this->filePath),
            new RegleDepense()
        );
    }

    /**
     * @return array{amount: float|int, date: string, category: string, label: string}
     */
    private function expenseData(
        string $date,
        float|int $amount,
        string $category = 'Alimentation',
        string $label = 'Dépense de test'
    ): array {
        return [
            'amount' => $amount,
            'date' => $date,
            'category' => $category,
            'label' => $label,
        ];
    }
}
