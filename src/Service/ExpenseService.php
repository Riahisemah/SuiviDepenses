<?php

declare(strict_types=1);

namespace SuiviDepenses\Service;

use DateTimeImmutable;
use SuiviDepenses\Entity\Expense;
use SuiviDepenses\Exception\ExpenseNotFoundException;
use SuiviDepenses\Exception\ValidationException;
use SuiviDepenses\Repository\ExpenseRepository;
use SuiviDepenses\Validator\ExpenseValidator;

/**
 * Service applicatif — composants CMP-02, CMP-03 et CMP-05 de la note de conception.
 *
 * Orchestre la validation, l'écriture locale et le calcul des synthèses.
 * Les totaux sont recalculés à la volée depuis le référentiel local à chaque
 * consultation : RB-04 est donc satisfaite après chaque ajout, modification ou
 * suppression, sans cache intermédiaire à invalider.
 */
final class ExpenseService
{
    /**
     * @param ExpenseRepository $repository Référentiel local (CMP-04).
     * @param ExpenseValidator  $validator  Service de validation (CMP-02).
     */
    public function __construct(
        private readonly ExpenseRepository $repository,
        private readonly ExpenseValidator $validator
    ) {
    }

    /**
     * Valide puis enregistre une nouvelle dépense (US-01 / UC-01).
     *
     * @param array<string, mixed> $data Données brutes : amount, date, category, label.
     *
     * @return Expense La dépense créée (identifiant UUID généré).
     *
     * @throws ValidationException Si une règle RB-01 à RB-03 n'est pas respectée.
     */
    public function addExpense(array $data): Expense
    {
        $expense = new Expense(
            $this->generateUuid(),
            $this->validator->validateAmount($data['amount'] ?? null),
            $this->validator->validateDate($data['date'] ?? null),
            $this->validator->validateCategory($data['category'] ?? null),
            $this->validator->validateLabel($data['label'] ?? null)
        );

        $this->repository->save($expense);

        return $expense;
    }

    /**
     * Valide puis met à jour une dépense existante (US-03 / UC-04).
     *
     * @param string               $id   Identifiant de la dépense à modifier.
     * @param array<string, mixed> $data Nouvelles données : amount, date, category, label.
     *
     * @return Expense La dépense mise à jour.
     *
     * @throws ExpenseNotFoundException Si l'identifiant est inconnu.
     * @throws ValidationException      Si une règle RB-01 à RB-03 n'est pas respectée.
     */
    public function updateExpense(string $id, array $data): Expense
    {
        $expense = $this->repository->findById($id);

        if ($expense === null) {
            throw new ExpenseNotFoundException('La dépense à modifier est introuvable.');
        }

        $expense->setAmount($this->validator->validateAmount($data['amount'] ?? null));
        $expense->setDate($this->validator->validateDate($data['date'] ?? null));
        $expense->setCategory($this->validator->validateCategory($data['category'] ?? null));
        $expense->setLabel($this->validator->validateLabel($data['label'] ?? null));

        $this->repository->update($expense);

        return $expense;
    }

    /**
     * Supprime une dépense existante (US-03 / UC-05).
     *
     * @param string $id Identifiant de la dépense à supprimer.
     *
     * @throws ExpenseNotFoundException Si l'identifiant est inconnu.
     */
    public function deleteExpense(string $id): void
    {
        $this->repository->delete($id);
    }

    /**
     * Retourne les dépenses filtrées (US-02 / UC-03).
     *
     * Les filtres s'appliquent côté consultation sur le jeu local courant,
     * conformément à l'hypothèse de la note de conception.
     *
     * @param array{month?: string|null, category?: string|null} $filters
     *        `month` au format AAAA-MM et/ou `category` de la liste prédéfinie.
     *
     * @return list<Expense>
     *
     * @throws ValidationException Si un filtre est mal formé.
     */
    public function getExpenses(array $filters = []): array
    {
        $month = $filters['month'] ?? null;
        $category = $filters['category'] ?? null;

        if ($month !== null && $month !== '') {
            $this->assertValidMonth((string) $month);
        }

        if ($category !== null && $category !== '') {
            $this->validator->validateCategory($category);
        }

        return array_values(array_filter(
            $this->repository->findAll(),
            static function (Expense $expense) use ($month, $category): bool {
                if (is_string($month) && $month !== '' && $expense->getDate()->format('Y-m') !== $month) {
                    return false;
                }

                if (is_string($category) && $category !== '' && $expense->getCategory() !== $category) {
                    return false;
                }

                return true;
            }
        ));
    }

    /**
     * Calcule le total des dépenses pour un mois donné (US-02 / UC-02).
     *
     * @param string $month Mois au format AAAA-MM.
     *
     * @return float Total arrondi à deux décimales.
     *
     * @throws ValidationException Si le mois est mal formé.
     */
    public function getTotalByMonth(string $month): float
    {
        $this->assertValidMonth($month);

        $total = 0.0;

        foreach ($this->getExpenses(['month' => $month]) as $expense) {
            $total += $expense->getAmount();
        }

        return round($total, 2);
    }

    /**
     * Calcule le total des dépenses par catégorie (US-02 / UC-02).
     *
     * @param string|null $month Mois AAAA-MM à filtrer, ou null pour toutes les périodes.
     *
     * @return array<string, float> Total par catégorie (toutes les catégories
     *                              prédéfinies sont présentes, à 0.0 si non utilisées).
     *
     * @throws ValidationException Si le mois est mal formé.
     */
    public function getTotalByCategory(?string $month = null): array
    {
        $filters = [];

        if ($month !== null && $month !== '') {
            $this->assertValidMonth($month);
            $filters['month'] = $month;
        }

        /** @var array<string, float> $totals */
        $totals = array_fill_keys(Expense::CATEGORIES, 0.0);

        foreach ($this->getExpenses($filters) as $expense) {
            $totals[$expense->getCategory()] += $expense->getAmount();
        }

        return array_map(
            static fn (float $total): float => round($total, 2),
            $totals
        );
    }

    /**
     * Construit les séries mensuelles du graphique (CMP-05).
     *
     * @param int $months Nombre de mois à retourner, mois courant inclus (1 à 36).
     *
     * @return array<string, float> Totaux indexés par mois AAAA-MM, ordre chronologique.
     *
     * @throws ValidationException Si le nombre de mois est hors bornes.
     */
    public function getMonthlyTotals(int $months = 6): array
    {
        if ($months < 1 || $months > 36) {
            throw new ValidationException('Le nombre de mois doit être compris entre 1 et 36.');
        }

        $cursor = (new DateTimeImmutable('first day of this month'))->modify(sprintf('-%d months', $months - 1));

        /** @var array<string, float> $totals */
        $totals = [];

        for ($index = 0; $index < $months; $index++) {
            $totals[$cursor->format('Y-m')] = 0.0;
            $cursor = $cursor->modify('+1 month');
        }

        foreach ($this->repository->findAll() as $expense) {
            $key = $expense->getDate()->format('Y-m');

            if (array_key_exists($key, $totals)) {
                $totals[$key] += $expense->getAmount();
            }
        }

        return array_map(
            static fn (float $total): float => round($total, 2),
            $totals
        );
    }

    /**
     * Liste les mois disposant de dépenses, du plus récent au plus ancien.
     *
     * Le mois courant est toujours inclus pour permettre la saisie.
     *
     * @return list<string> Mois au format AAAA-MM.
     */
    public function getAvailableMonths(): array
    {
        /** @var array<string, true> $months */
        $months = [];

        foreach ($this->repository->findAll() as $expense) {
            $months[$expense->getDate()->format('Y-m')] = true;
        }

        $months[(new DateTimeImmutable('now'))->format('Y-m')] = true;

        $available = array_keys($months);
        rsort($available);

        return array_values($available);
    }

    /**
     * @throws ValidationException Si le mois n'est pas au format AAAA-MM ou est impossible.
     */
    private function assertValidMonth(string $month): void
    {
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) !== 1) {
            throw new ValidationException('Le mois doit être au format AAAA-MM.');
        }
    }

    /**
     * Génère un identifiant UUID v4 conforme (RFC 4122).
     */
    private function generateUuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0F) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
