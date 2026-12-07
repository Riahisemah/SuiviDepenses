<?php

declare(strict_types=1);

namespace SuiviDepenses\Exception;

/**
 * Levée lorsqu'une dépense demandée n'existe pas dans le référentiel local.
 */
final class ExpenseNotFoundException extends SuiviDepensesException
{
}
