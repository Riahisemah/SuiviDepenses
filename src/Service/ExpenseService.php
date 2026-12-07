<?php

declare(strict_types=1);

namespace SuiviDepenses\Service;

use DateTimeImmutable;
use SuiviDepenses\Entity\Expense;
use SuiviDepenses\Entity\FiltreDepenses;
use SuiviDepenses\Exception\ExpenseNotFoundException;
use SuiviDepenses\Exception\ValidationException;
use SuiviDepenses\Repository\ExpenseRepository;
use SuiviDepenses\Validator\RegleDepense;

/**
 * Service applicatif — orchestre les composants de la note de conception.
 *
 * - CMP-02 « Liste des dépenses » : filtrage et consultation ;
 * - CMP-03 « Moteur de calcul » : délègue au {@see Totalisateur} ;
 * - CMP-04 « Validation métier » : délègue à {@see RegleDepense} ;
 * - CMP-05 « Stockage local » : s'appuie sur {@see ExpenseRepository}.
 *
 * Les totaux sont recalculés à la volée depuis le référentiel local à chaque
 * consultation : RB-04 est donc satisfaite après chaque ajout, modification ou
 * suppression, sans cache intermédiaire à invalider.
 */
final class ExpenseService
{
    private readonly Totalisateur $totalisateur;

    /**
     * @param ExpenseRepository $repository   Stockage local (CMP-05).
     * @param RegleDepense      $regle        Validation métier (CMP-04).
     * @param Totalisateur|null $totalisateur  Moteur de calcul (CMP-03), construit si absent.
     */
    public function __construct(
        private readonly ExpenseRepository $repository,
        private readonly RegleDepense $regle,
        ?Totalisateur $totalisateur = null
    ) {
        $this->totalisateur = $totalisateur ?? new Totalisateur($repository);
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
            $this->regle->validerMontant($data['amount'] ?? null),
            $this->regle->validerDate($data['date'] ?? null),
            $this->regle->validerCategorie($data['category'] ?? null),
            $this->regle->validerLibelle($data['label'] ?? null)
        );

        $this->repository->save($expense);

        return $expense;
    }

    /**
     * Valide puis met à jour une dépense existante (UC-04).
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

        $expense->setAmount($this->regle->validerMontant($data['amount'] ?? null));
        $expense->setDate($this->regle->validerDate($data['date'] ?? null));
        $expense->setCategory($this->regle->validerCategorie($data['category'] ?? null));
        $expense->setLabel($this->regle->validerLibelle($data['label'] ?? null));

        $this->repository->update($expense);

        return $expense;
    }

    /**
     * Supprime une dépense existante (UC-05).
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
     * Le filtrage s'appuie sur la classe métier {@see FiltreDepenses} et
     * s'applique sur le jeu local courant.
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
            $month = (string) $month;
        } else {
            $month = null;
        }

        if ($category !== null && $category !== '') {
            $category = $this->regle->validerCategorie($category);
        } else {
            $category = null;
        }

        $filtre = new FiltreDepenses($month, $category);

        return array_values(array_filter(
            $this->repository->findAll(),
            static fn (Expense $expense): bool => $filtre->correspond($expense)
        ));
    }

    /**
     * Calcule le total des dépenses pour un mois donné (US-03 / UC-06).
     *
     * @param string $month Mois au format AAAA-MM.
     *
     * @return float Total arrondi à deux décimales.
     *
     * @throws ValidationException Si le mois est mal formé.
     */
    public function getTotalByMonth(string $month): float
    {
        return $this->totalisateur->calculerMensuel($month);
    }

    /**
     * Calcule le total des dépenses par catégorie (US-03 / UC-06).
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
        return $this->totalisateur->calculerParCategorie($month);
    }

    /**
     * Construit les séries mensuelles du graphique (CMP-06).
     *
     * @param int $months Nombre de mois à retourner, mois courant inclus (1 à 36).
     *
     * @return array<string, float> Totaux indexés par mois AAAA-MM, ordre chronologique.
     *
     * @throws ValidationException Si le nombre de mois est hors bornes.
     */
    public function getMonthlyTotals(int $months = 6): array
    {
        return $this->totalisateur->calculerSeriesMensuelles($months);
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
        return $this->totalisateur->listerMoisDisponibles();
    }

    /**
     * @throws ValidationException Si le mois n'est pas au format AAAA-MM.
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
