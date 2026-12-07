<?php

declare(strict_types=1);

namespace SuiviDepenses\Repository;

use JsonException;
use SuiviDepenses\Entity\Expense;
use SuiviDepenses\Exception\ExpenseNotFoundException;
use SuiviDepenses\Exception\StorageException;
use SuiviDepenses\Exception\ValidationException;

/**
 * Stockage local — composant CMP-05 de la note de conception.
 *
 * Persiste les dépenses dans un fichier JSON local (data/expenses.json),
 * conformément à la décision d'architecture « stockage local sur l'appareil ».
 * Aucune base de données externe ni connexion réseau n'est utilisée.
 */
final class ExpenseRepository
{
    /** Chemin absolu du fichier de stockage JSON. */
    private string $filePath;

    /**
     * @param string|null $filePath Chemin personnalisé (utile pour les tests).
     *                              Par défaut : <racine>/data/expenses.json.
     */
    public function __construct(?string $filePath = null)
    {
        $this->filePath = $filePath
            ?? dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'data' . DIRECTORY_SEPARATOR . 'expenses.json';
    }

    /**
     * Enregistre une nouvelle dépense.
     *
     * @throws StorageException Si l'identifiant existe déjà ou si l'écriture échoue.
     */
    public function save(Expense $expense): void
    {
        $rows = $this->readRows();

        foreach ($rows as $row) {
            if (($row['id'] ?? null) === $expense->getId()) {
                throw new StorageException('Une dépense avec cet identifiant existe déjà.');
            }
        }

        $rows[] = $expense->toArray();
        $this->writeRows($rows);
    }

    /**
     * Retourne toutes les dépenses, triées de la plus récente à la plus ancienne.
     *
     * @return list<Expense>
     *
     * @throws StorageException Si le stockage est illisible ou corrompu.
     */
    public function findAll(): array
    {
        $rows = $this->readRows();

        usort(
            $rows,
            static fn (array $left, array $right): int => strcmp(
                (string) ($right['date'] ?? ''),
                (string) ($left['date'] ?? '')
            )
        );

        try {
            return array_map(
                static fn (array $row): Expense => Expense::fromArray($row),
                $rows
            );
        } catch (ValidationException $exception) {
            throw new StorageException(
                'Le fichier de stockage contient une dépense invalide.',
                0,
                $exception
            );
        }
    }

    /**
     * Recherche une dépense par son identifiant.
     *
     * @return Expense|null La dépense trouvée, ou null si elle n'existe pas.
     *
     * @throws StorageException Si le stockage est illisible ou corrompu.
     */
    public function findById(string $id): ?Expense
    {
        $expense = null;

        foreach ($this->readRows() as $row) {
            if (($row['id'] ?? null) === $id) {
                try {
                    $expense = Expense::fromArray($row);
                } catch (ValidationException $exception) {
                    throw new StorageException(
                        'Le fichier de stockage contient une dépense invalide.',
                        0,
                        $exception
                    );
                }

                break;
            }
        }

        return $expense;
    }

    /**
     * Remplace une dépense existante.
     *
     * @throws ExpenseNotFoundException Si l'identifiant est inconnu.
     * @throws StorageException         Si l'écriture échoue.
     */
    public function update(Expense $expense): void
    {
        $rows = $this->readRows();
        $updated = false;

        foreach ($rows as $index => $row) {
            if (($row['id'] ?? null) === $expense->getId()) {
                $rows[$index] = $expense->toArray();
                $updated = true;
                break;
            }
        }

        if (!$updated) {
            throw new ExpenseNotFoundException('La dépense à modifier est introuvable.');
        }

        $this->writeRows($rows);
    }

    /**
     * Supprime une dépense par son identifiant.
     *
     * @throws ExpenseNotFoundException Si l'identifiant est inconnu.
     * @throws StorageException         Si l'écriture échoue.
     */
    public function delete(string $id): void
    {
        $rows = $this->readRows();
        $remaining = array_values(array_filter(
            $rows,
            static fn (array $row): bool => ($row['id'] ?? null) !== $id
        ));

        if (count($remaining) === count($rows)) {
            throw new ExpenseNotFoundException('La dépense à supprimer est introuvable.');
        }

        $this->writeRows($remaining);
    }

    /**
     * @return string Chemin du fichier de stockage utilisé.
     */
    public function getFilePath(): string
    {
        return $this->filePath;
    }

    /**
     * Lit et décode le fichier JSON.
     *
     * @return list<array<string, mixed>>
     *
     * @throws StorageException Si la lecture ou le décodage échoue.
     */
    private function readRows(): array
    {
        if (!is_file($this->filePath)) {
            return [];
        }

        $content = @file_get_contents($this->filePath);

        if ($content === false) {
            throw new StorageException('Impossible de lire le fichier de stockage local.');
        }

        if (trim($content) === '') {
            return [];
        }

        try {
            $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new StorageException('Le fichier de stockage local est corrompu (JSON invalide).', 0, $exception);
        }

        if (!is_array($decoded) || !array_is_list($decoded)) {
            throw new StorageException('Le fichier de stockage local doit contenir une liste de dépenses.');
        }

        $rows = [];

        foreach ($decoded as $row) {
            if (!is_array($row)) {
                throw new StorageException('Une entrée du fichier de stockage local est invalide.');
            }

            /** @var array<string, mixed> $row */
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Encode et écrit atomiquement la liste des dépenses.
     *
     * @param list<array<string, mixed>> $rows Lignes à persister.
     *
     * @throws StorageException Si la création du répertoire ou l'écriture échoue.
     */
    private function writeRows(array $rows): void
    {
        $directory = dirname($this->filePath);

        if (!is_dir($directory) && !@mkdir($directory, 0775, true) && !is_dir($directory)) {
            throw new StorageException('Impossible de créer le répertoire de stockage local.');
        }

        try {
            $payload = json_encode(
                $rows,
                JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );
        } catch (JsonException $exception) {
            throw new StorageException('Impossible d’encoder les dépenses en JSON.', 0, $exception);
        }

        $payload .= PHP_EOL;

        if (@file_put_contents($this->filePath, $payload, LOCK_EX) === false) {
            throw new StorageException('Impossible d’écrire le fichier de stockage local.');
        }
    }
}
