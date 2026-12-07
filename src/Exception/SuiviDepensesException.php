<?php

declare(strict_types=1);

namespace SuiviDepenses\Exception;

use RuntimeException;

/**
 * Exception racine de l'application SuiviDépenses.
 *
 * Toutes les erreurs applicatives explicites héritent de cette classe afin de
 * pouvoir être interceptées de manière ciblée par l'interface web.
 */
class SuiviDepensesException extends RuntimeException
{
}
